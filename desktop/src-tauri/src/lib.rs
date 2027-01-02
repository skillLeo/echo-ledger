//! EchoLedger desktop. Tray app: dual-channel capture, live captions overlay, dictation, auto mode, uploads.

pub mod account;
pub mod ai_feedback;
pub mod app_feedback;
mod actions;
pub mod activity;
pub mod after_call;
pub mod after_call_card;
pub mod app_life;
pub mod app_menu;
pub mod assist;
pub mod audio;
pub mod call_guard;
pub mod call_prefs;
pub mod call_rules;
mod commands;
pub mod deep_link;
pub mod detect;
pub mod device_report;
pub mod diagnostics;
pub mod dictation;
pub mod error;
pub mod error_reports;
pub mod files;
pub mod hearing;
pub mod help;
pub mod identity;
pub mod lifecycle;
pub mod lock;
pub mod mac_check;
pub mod madad;
mod main_thread;
pub mod material;
pub mod native_feel;
pub mod native_menu;
pub mod dock;
pub mod taskbar;
pub mod thumbs;
pub mod my_account;
pub mod net;
pub mod notifications;
pub mod of_each;
pub mod overlay;
pub mod owner;
pub mod page_life;
pub mod panics;
pub mod pending;
pub mod people;
pub mod playback_cache;
pub mod permissions;
pub mod plan;
pub mod privacy;
pub mod projects;
pub mod read_only;
pub mod readiness;
pub mod recording_window;
pub mod recovered;
pub mod receipts;
pub mod recovery;
pub mod refusal;
pub mod said_yes;
pub mod screens;
pub mod secret_copy;
pub mod sentence;
pub mod settings;
pub mod sidebar;
pub mod sign_outs;
pub mod share_sheet;
pub mod sharing;
pub mod shortcuts;
pub mod skipped;
pub mod sound_length;
pub mod package;
pub mod package_check;
pub mod smoke;
pub mod start_log;
pub mod stall;
pub mod storage;
pub mod spaces;
pub mod stt;
pub mod title_click;
pub mod translate;
pub mod tray;
pub mod ui_flags;
pub mod words;
pub mod updates;
pub mod whatsapp;
pub mod win_check;
pub mod wintitle;
pub mod server_notice;

use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Mutex, MutexGuard};
use std::time::Instant;

use tauri::{Manager, RunEvent, WindowEvent};
use tauri_plugin_autostart::MacosLauncher;

use error::{AppError, AppResult};
use net::api::ApiClient;
use net::keychain::{MemoryStore, TokenStore};
use net::models::ServerConfig;
use net::sync::{LibraryCache, paths};
use settings::Settings;

/// Which sign-in a config read is for (`AppState::read_for`): the server and the sign-in's id when the read started.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ReadFor {
    server_url: Option<String>,
    sign_in: Option<String>,
}

pub struct AppState {
    pub data_dir: PathBuf,
    settings: Mutex<Settings>,
    pub token: Mutex<Option<String>>,
    pub token_store: Box<dyn TokenStore>,
    pub server_config: Mutex<Option<ServerConfig>>,
    /// The interface flags last announced as `ui:flags` (contract 2.0.0-a).
    pub ui_announced: ui_flags::Announced,
    /// The start's config read has ended (answered, failed or nobody signed in), or a config came: the flags are heard
    /// (`ui_flags::UiFlags::heard`).
    pub flags_heard: AtomicBool,
    /// The Live Assist session that runs, if any.
    pub assist: assist::Registry,
    /// The recording a Live Assist session from a prep saves without the after-call card (its `client_ref`).
    pub assist_auto_saved: of_each::OfEach<()>,
    pub capture: audio::CaptureController,
    pub live: stt::LiveCaptions,
    /// The recording's one live stream (PILL-05): captions and Live Assist subscribe; `live` carries its sockets.
    pub stream: stt::shared::SharedStream,
    pub dictation_live: stt::LiveCaptions,
    pub captions: Mutex<stt::captions::CaptionBuffer>,
    pub dictation_text: Mutex<Vec<String>>,
    pub dictation: Mutex<Option<audio::MicStream>>,
    pub dictation_stop_requested: AtomicBool,
    /// The dictation box's cancels, which a start or a finish still waiting checks (PILL-06).
    pub dictation_cancels: dictation::Cancels,
    /// The sign-in the dictation that runs began in (`sign_in_number`): its text is that person's.
    pub dictation_sign_in: std::sync::atomic::AtomicU64,
    pub auto_started: AtomicBool,
    /// How many automatic starts wait for the computer to open its sound now: the end of the call ends them too.
    pub opening_by_itself: actions::StartsByItself,
    pub recording_started_at: Mutex<Option<Instant>>,
    pub library: tokio::sync::Mutex<LibraryCache>,
    pub upload_notify: tokio::sync::Notify,
    pub queue_lock: Mutex<()>,
    pub shortcut_errors: Mutex<Vec<(shortcuts::Action, String)>>,
    /// Auto-mode detection: last observation for the explainer, call/ask trackers, open unknown-app chips.
    pub detect: detect::DetectState,
    /// The one HTTP client, rebuilt only when server URL, pins or token change (A6.DR15).
    api_cache: net::api::ApiClientCache,
    /// Set by a `403 budget_exceeded`; cleared by the next config fetch (`AppStatus.budget`).
    pub budget_blocked: AtomicBool,
    /// The server holds the upload queue for now (v1.6, P2.7): maintenance, or this version refused.
    pub upload_hold: Mutex<Option<server_notice::UploadHold>>,
    /// Where a captions server session belongs while a recording runs and stops (A5.1).
    pub session_link: Mutex<pending::SessionLink>,
    /// The recording pill is hidden by the user; the recording continues (A3.3).
    pub pill_hidden: AtomicBool,
    /// Captions were on when the recording was paused, so resume reopens them (sockets close on pause, A5.3).
    pub captions_on_resume: AtomicBool,
    /// The after-call window (the call choice): the card, the one confirmation or the grouped card, and what Undo needs.
    pub after_call: Mutex<after_call::Surfaces>,
    /// The choice made on the pill's menu for the running recording (its client_ref): no card when it ends.
    pub call_choice: of_each::OfEach<after_call::CallChoice>,
    /// "Recording this call · Don't record" beside the pill: the recording it is for and when it started.
    pub start_banner: Mutex<Option<(String, Instant)>>,
    /// Coach's "Help on every call automatically": the month whose Live Assist minutes are used.
    pub auto_help_budget: Mutex<actions::AutoHelpBudget>,
    /// The current recording's microphone is Bluetooth (v1.5): the pill says "Accuracy is lower with Bluetooth mics".
    pub bluetooth_mic: AtomicBool,
    /// The once-a-second `recording:state` task is running.
    pub ticker_running: AtomicBool,
    /// A voice note is being saved for a call that starts (one recording at a time): the pill stays up for the call and
    /// hears nothing in between.
    pub recording_switch: AtomicBool,
    /// The call (its client_ref) whose captions start once the voice note it took over is kept; cleared when the
    /// person turns captions on or off meanwhile.
    pub captions_for_call: Mutex<Option<String>>,
    /// The voice notes calls took over that are still being kept (each one's client_ref, and its keeping once it runs),
    /// registered when its capture is detached: Quit waits for them, and a new recording leaves their caption turns.
    pub note_saves: Mutex<Vec<(String, Option<tauri::async_runtime::JoinHandle<()>>)>>,
    /// A test recording (B5) is running.
    pub capture_test: AtomicBool,
    /// App lock (B16): locked at start when the lock is on.
    pub lock: lock::Lock,
    /// The recording of the last OS notification, opened when that notification brings the app forward (B18).
    pub notified: Mutex<Option<(String, Instant)>>,
    /// The language chip of the running recording (its client_ref and the choice, none = automatic), set on the pill.
    pub recording_language: of_each::OfEach<Option<String>>,
    /// The language they were heard to speak in the running recording (its client_ref), until our user picks one.
    pub heard_language: Mutex<Option<(String, String)>>,
    /// The chip changes of the running recording (its client_ref and the marks), sent with the upload (v1.2).
    pub recording_language_marks: of_each::OfEach<Vec<net::models::LanguageMarkDto>>,
    /// Caller names (since v1.2): who the running recording is with (its client reference and the caller).
    pub recording_caller: of_each::OfEach<net::models::CallerDto>,
    /// Screen moments (v1.5): the capture beside a call recording, the key that seals stored screens, what the plan
    /// and the server said.
    pub screens: screens::Screens,
    /// A browser sign-in waiting for its `echoledger://signed-in` link (v1.5), in memory only.
    pub browser_sign_in: Mutex<Option<account::BrowserSignIn>>,
    /// A new email's sign-up between its code and its name (v1.6), in memory only.
    pub pending_sign_up: Mutex<Option<account::PendingSignUp>>,
    /// The sign-in each recording of this run started in, kept until its decision is stored: whose it is is told from
    /// it as the decision is stored (`owner::recording_owner`).
    pub recording_sign_ins: owner::RecordingSignIns,
    /// The recordings started from the "Record?" chip, or with everybody's yes: the person's own act, so no call rule, Don't
    /// record or short call deletes it (decisions 28 and 29); it still stops by itself.
    pub chip_recording: of_each::OfEach<()>,
    /// The offer of a rule on a confirmation now, for the sign-in it was made for, until it is answered, undone, no
    /// longer on screen or its time is over (contract 2.0.0-x).
    pub rule_offer: Mutex<crate::call_prefs::OfferSlot>,
    /// The account's choices waiting to be sent: one run at a time, none before a 429's time is over (2.0.0-x).
    pub prefs_drain: crate::call_prefs::Drain,
    /// The server said who this computer is signed in as (or that it has no accounts) this run.
    pub owner_checked: AtomicBool,
    /// One sign-in at a time (`adopt_registration`), from reading the token before to its mark gone: the mark's entries
    /// follow the keychain's writes in the same order, and no update of the mark is lost.
    pub sign_in_lock: tokio::sync::Mutex<()>,
    /// A sign-in ended here: its server is told now (`sign_outs`).
    pub sign_outs_wake: tokio::sync::Notify,
    /// Held while a round of the upload worker runs.
    pub upload_round: tokio::sync::Mutex<()>,
    /// What is left of a sign-in a crash cut short (`owner::cut_short`): one the start could not finish is finished by
    /// the upload worker first (nothing is sent until then) or by the next sign-in before it begins; a token to forget is
    /// forgotten as the keychain is read (`load_token`).
    pub cut_short: Mutex<owner::CutShort>,
    /// The key store answered when it was asked for the sign-in at the start (`load_token`): there is one, or surely none.
    sign_in_read: AtomicBool,
    /// The sign-in's number this run, moved on by every sign-in and sign-out under the queue lock (what was asked for
    /// in one sign-in is told from what a later one asks, [`owner::SignIn`]), and the account each that ended was.
    sign_ins: owner::SignIns,
    /// Signed updates from the server (v1.5): the status, the one running job, the update ready to install.
    pub updates: updates::Updates,
    /// What the system does not let the running recording use, and what it holds without it (Phase 1B).
    pub recording_missing: Mutex<Vec<permissions::Missing>>,
    /// Record here (a project's page, projects_v2): the project the next recording to start goes into, in place of the
    /// default one, once; [`actions::recording_project`] takes it.
    pub record_into: Mutex<Option<audio::IntoProject>>,
    /// Which permissions were granted last time, and what the person has not been told is gone yet (Phase 1B).
    pub permission_memory: Mutex<permissions::Memory>,
    /// Whether the running call recording records the other side (`actions::check_system_side`).
    pub system_watch: Mutex<audio::health::SystemWatch>,
    /// Whether the call's app runs its sound output, for the system-side check's "Can't hear your computer's sound": read
    /// by the detection loop from the trees it reads anyway (only while the check needs it), never on the ticker.
    pub system_playing: std::sync::atomic::AtomicBool,
    /// What went wrong with the last recording's capture, for Copy diagnostics.
    pub last_capture_notes: Mutex<Vec<String>>,
    /// The devices of the running recording: a channel without one, or news of a change (Phase 1B).
    pub device_status: Mutex<audio::devices::DeviceStatus>,
    /// The last Mac check of this run (Phase 1B).
    pub mac_check: Mutex<Option<mac_check::CheckReport>>,
    /// The last Ready check (Phase 1C), what had broken at it, and the wake-up for a check now.
    pub ready: Mutex<Option<readiness::ReadyReport>>,
    pub ready_watch: Mutex<readiness::ReadyWatch>,
    pub ready_wake: tokio::sync::Notify,
    /// Recordings whose transcript the person asked to be told about ("Notify me when ready", Phase 1C).
    pub notify_ready: Mutex<std::collections::HashSet<String>>,
    /// The person's storage as the server last said it (contract 2.0.0-al), read with the config every minute.
    pub storage: Mutex<storage::StorageSlot>,
    /// The last time recordings held for full storage were sent again without knowing the room (an older server).
    pub storage_blind_try: Mutex<Option<Instant>>,
    /// When the last storage notification went out: a click on it (bringing the app forward) opens Free up space.
    pub storage_notified: Mutex<Option<Instant>>,
}

impl AppState {
    /// `keychain`: the app identifier whose keychain items it uses (`net::secrets::Names::of`), so a build with another
    /// identifier never reads the installed app's; none for the smoke test's state, with nothing that reads the keychain.
    fn load(data_dir: PathBuf, keychain: Option<&str>) -> Self {
        let mut settings = Settings::load(&data_dir.join("settings.json"));
        // A sign-in a crash cut short between keeping its token and handing its queue over: finished before anything
        // records, queues or sends, as a sign-in whose account is not read yet.
        let cut_short = Self::finish_cut_short(&data_dir, &mut settings);
        error_reports::set_allowed(settings.error_reports);
        // One keychain item for the token and the screens key on a Mac, so an update asks for the password once.
        let (token_store, screen_keys): (Box<dyn TokenStore>, Box<dyn screens::store::KeySource>) = match keychain {
            Some(identifier) => net::secrets::system(identifier),
            None => (Box::new(MemoryStore::default()), Box::new(smoke::NoKeys)),
        };
        // The token is read by `load_token`, once this state is managed: the keychain may wait on its prompt (a build
        // without a Developer ID), and nothing that asks for the state may find it missing meanwhile.
        let token = None;
        // While a sign-in that a crash cut short waits to be finished, the list may be another person's: it is read anew.
        let library = if cut_short == owner::CutShort::Nothing { LibraryCache::load(&paths::library(&data_dir)) } else { LibraryCache::default() };
        // Until the key store says it (`settle_app_lock`).
        let settings_locked = settings.app_lock;
        // Another copy of EchoLedger (an update, another signature) asks for its permissions afresh: macOS may not have
        // carried them over although its privacy call still says yes.
        let stored = permissions::Memory::load(&permissions::Memory::path(&data_dir));
        let permission_memory = stored.for_identity(&permissions::identity());
        if permission_memory != stored {
            eprintln!("[echoledger] permissions: another copy of EchoLedger than last time; what was granted is asked again");
            permission_memory.save(&permissions::Memory::path(&data_dir));
        }
        Self {
            data_dir,
            settings: Mutex::new(settings),
            token: Mutex::new(token),
            token_store,
            server_config: Mutex::new(None),
            ui_announced: ui_flags::Announced::default(),
            flags_heard: AtomicBool::new(false),
            assist: assist::Registry::default(),
            assist_auto_saved: Default::default(),
            capture: audio::CaptureController::default(),
            live: stt::LiveCaptions::default(),
            stream: stt::shared::SharedStream::default(),
            dictation_live: stt::LiveCaptions::default(),
            captions: Mutex::new(stt::captions::CaptionBuffer::default()),
            dictation_text: Mutex::new(Vec::new()),
            dictation: Mutex::new(None),
            dictation_stop_requested: AtomicBool::new(false),
            dictation_cancels: dictation::Cancels::default(),
            dictation_sign_in: Default::default(),
            auto_started: AtomicBool::new(false),
            opening_by_itself: actions::StartsByItself::default(),
            recording_started_at: Mutex::new(None),
            library: tokio::sync::Mutex::new(library),
            upload_notify: tokio::sync::Notify::new(),
            queue_lock: Mutex::new(()),
            shortcut_errors: Mutex::new(Vec::new()),
            detect: detect::DetectState::default(),
            api_cache: net::api::ApiClientCache::default(),
            budget_blocked: AtomicBool::new(false),
            upload_hold: Mutex::new(None),
            session_link: Mutex::new(pending::SessionLink::default()),
            pill_hidden: AtomicBool::new(false),
            captions_on_resume: AtomicBool::new(false),
            after_call: Mutex::new(after_call::Surfaces::default()),
            call_choice: Default::default(),
            start_banner: Mutex::new(None),
            auto_help_budget: Mutex::new(actions::AutoHelpBudget::default()),
            bluetooth_mic: AtomicBool::new(false),
            ticker_running: AtomicBool::new(false),
            recording_switch: AtomicBool::new(false),
            captions_for_call: Mutex::new(None),
            note_saves: Mutex::new(Vec::new()),
            capture_test: AtomicBool::new(false),
            lock: lock::Lock::new(settings_locked),
            notified: Mutex::new(None),
            recording_language: Default::default(),
            heard_language: Mutex::new(None),
            recording_language_marks: Default::default(),
            recording_caller: Default::default(),
            screens: screens::Screens::new(Box::new(screens::platform::Native), screen_keys),
            browser_sign_in: Mutex::new(None),
            pending_sign_up: Mutex::new(None),
            recording_sign_ins: owner::RecordingSignIns::default(),
            chip_recording: Default::default(),
            rule_offer: Mutex::new(crate::call_prefs::OfferSlot::default()),
            prefs_drain: crate::call_prefs::Drain::default(),
            owner_checked: AtomicBool::new(false),
            sign_in_lock: tokio::sync::Mutex::new(()),
            sign_outs_wake: tokio::sync::Notify::new(),
            upload_round: tokio::sync::Mutex::new(()),
            cut_short: Mutex::new(cut_short),
            sign_in_read: AtomicBool::new(false),
            sign_ins: owner::SignIns::default(),
            updates: updates::Updates::default(),
            recording_missing: Mutex::new(Vec::new()),
            record_into: Mutex::new(None),
            permission_memory: Mutex::new(permission_memory),
            system_watch: Mutex::new(audio::health::SystemWatch::default()),
            system_playing: std::sync::atomic::AtomicBool::new(false),
            last_capture_notes: Mutex::new(Vec::new()),
            device_status: Mutex::new(audio::devices::DeviceStatus::default()),
            mac_check: Mutex::new(None),
            ready: Mutex::new(None),
            ready_watch: Mutex::new(readiness::ReadyWatch::default()),
            ready_wake: tokio::sync::Notify::new(),
            notify_ready: Mutex::new(std::collections::HashSet::new()),
            storage: Mutex::new(storage::StorageSlot::default()),
            storage_blind_try: Mutex::new(None),
            storage_notified: Mutex::new(None),
        }
    }

    /// Reads the account's token from the keychain (it may wait on the keychain's prompt): right after the state is
    /// managed, in the setup.
    pub fn load_token(&self) {
        // A sign-in a crash cut short whose token may be for another server than the settings name, or whose mark can't
        // be read: that token is forgotten, never used, and the person signs in again (`owner::CutShort::Forget`).
        if *self.lock_cut_short() == owner::CutShort::Forget {
            match self.token_store.forget().map_err(AppError::Keychain).and_then(|()| owner::forgotten(&self.data_dir)) {
                Ok(()) => {
                    *self.lock_cut_short() = owner::CutShort::Nothing;
                    self.sign_in_read.store(true, Ordering::SeqCst);
                }
                Err(e) => eprintln!("[echoledger] the token of a sign-in cut short is not used, and forgotten at the next start: {e}"),
            }
            return;
        }
        let token = self.token_store.load();
        self.sign_in_read.store(token.is_ok(), Ordering::SeqCst);
        let token = token.unwrap_or_else(|e| {
            eprintln!("[echoledger] keychain unavailable: {e}");
            None
        });
        *self.token.lock().unwrap_or_else(|p| p.into_inner()) = token;
    }

    /// Locked or not, once the key store was read for the first time (`load_token`): as it says there.
    pub fn settle_app_lock(&self) {
        if self.token.lock().unwrap_or_else(|p| p.into_inner()).is_none() {
            return self.without_a_sign_in();
        }
        let shut = match self.token_store.app_lock() {
            // The sign-in there came without it: an older version's since, perhaps somebody else's. Nobody is signed in.
            Ok(None) if self.lock_is_lost() => match self.token_store.sign_out(sign_outs::of(self)) {
                Ok(()) => {
                    *self.token.lock().unwrap_or_else(|p| p.into_inner()) = None;
                    self.sign_outs_wake.notify_one();
                    return self.without_a_sign_in();
                }
                Err(e) => {
                    eprintln!("[echoledger] the app lock is gone, and the sign-in could not be taken away with it: {e}");
                    self.lock.know(None);
                    true
                }
            },
            Ok(lock) => self.take_in(lock).is_some_and(|lock| lock.on),
            // Nobody knows: it is shut, whatever the files say. The computer's own check or a new sign-in opens it.
            Err(e) => {
                eprintln!("[echoledger] the app lock could not be read: {e}");
                true
            }
        };
        self.lock.set_locked(shut);
    }

    /// Nobody is signed in at the start: there is nothing to lock away, and the sign-in page must be reached. The lock belongs
    /// to a sign-in, so one that lies there without it, left behind or put there since with a PIN of somebody else's choice,
    /// never gets into the next one. Nor does a list of recordings (an older version leaves one for whoever comes next).
    fn without_a_sign_in(&self) {
        self.lock.set_locked(false);
        // Only where that is certain: a key store that could not be read may hold the sign-in and its lock.
        if !self.sign_in_read.load(Ordering::SeqCst) {
            return;
        }
        let files = [paths::app_lock(&self.data_dir), paths::app_lock_kept(&self.data_dir)];
        if self.settings().app_lock || files.iter().any(|file| file.exists()) || self.token_store.app_lock().is_ok_and(|lock| lock.is_some()) {
            self.forget_app_lock();
        }
        self.lock.know(None);
        if let Ok(mut library) = self.library.try_lock() {
            *library = LibraryCache::default();
        }
        let _ = std::fs::remove_file(paths::library(&self.data_dir));
    }

    /// The lock goes: its sign-in has ended, or another person's took its place. The key store's goes only after that sign-in,
    /// which may still be there when it could not be read at the start: never a sign-in without its lock. One that refuses now
    /// keeps nobody from the sign-in page, and goes at the next start.
    pub fn forget_app_lock(&self) {
        let gone = if self.token.lock().unwrap_or_else(|p| p.into_inner()).is_some() {
            Ok(()) // Somebody else is signed in by now.
        } else {
            let still_there = self.token_store.load().ok().flatten();
            // The token of a sign-in cut short may be another server's than the settings name: no server hears of that one.
            let named = still_there.filter(|_| *self.lock_cut_short() != owner::CutShort::Forget);
            self.token_store.sign_out(named.and_then(|key| sign_outs::with_key(self, key)))
        };
        self.note_lock(false);
        if let Err(e) = gone.and_then(|()| self.token_store.set_app_lock(None)) {
            eprintln!("[echoledger] the app lock stays in the key store: {e}");
        }
        self.sign_outs_wake.notify_one();
        self.lock.know(None);
        let _ = std::fs::remove_file(paths::app_lock(&self.data_dir));
        if self.settings().app_lock
            && let Err(e) = self.update_settings(|s| s.app_lock = false)
        {
            eprintln!("[echoledger] the settings still say that the app lock is on: {e}");
        }
        self.lock.attempts.lock().unwrap_or_else(|p| p.into_inner()).succeed();
        self.lock.set_locked(false);
    }

    /// The PIN of a version before 2.4.1, in its file.
    fn pin_of_before(&self) -> Option<String> {
        lock::LockFile::load(&paths::app_lock(&self.data_dir)).pin_hash.filter(|hash| !hash.is_empty())
    }

    /// Where the key store names no lock: whether there was one all the same, which a file of our own says. (The settings
    /// alone say nothing: until 2.4.0 our guide told who forgot the PIN to delete its file, and "on" stayed there.)
    fn lock_is_lost(&self) -> bool {
        paths::app_lock_kept(&self.data_dir).exists()
    }

    /// Noted once the key store has the lock, and taken back before it goes there: cut short in between it is only noted
    /// again at the next start, and a lock never looks lost that is there or that somebody turned off.
    fn note_lock(&self, on: bool) {
        let file = paths::app_lock_kept(&self.data_dir);
        let noted = if on { std::fs::write(&file, "{}") } else { std::fs::remove_file(&file).or_else(|e| if e.kind() == std::io::ErrorKind::NotFound { Ok(()) } else { Err(e) }) };
        if let Err(e) = noted {
            eprintln!("[echoledger] whether there is an app lock could not be noted: {e}");
        }
    }

    /// The lock the key store named the first time it was read in this run, and it counts from here on. A file that somebody
    /// deleted or changed opens nothing. The PIN of a version before 2.4.1, in its file, is taken in now and only now.
    fn take_in(&self, lock: Option<lock::AppLock>) -> Option<lock::AppLock> {
        let file = paths::app_lock(&self.data_dir);
        let of_before = lock.is_none().then(|| self.pin_of_before()).flatten();
        let lock = match of_before.map(|pin_hash| lock::AppLock { pin_hash, on: self.settings().app_lock }) {
            None => lock,
            Some(of_before) => {
                let taken = self.token_store.set_app_lock(Some(of_before.clone()));
                if let Err(e) = taken {
                    // It counts all the same, and waits in its file for the next start.
                    eprintln!("[echoledger] the app lock's PIN stays in its file: {e}");
                    self.lock.know(Some(of_before.clone()));
                    return Some(of_before);
                }
                Some(of_before)
            }
        };
        let _ = std::fs::remove_file(&file);
        self.lock.know(lock.clone());
        let on = lock.as_ref().is_some_and(|lock| lock.on);
        self.note_lock(on);
        if self.settings().app_lock != on
            && let Err(e) = self.update_settings(|s| s.app_lock = on)
        {
            eprintln!("[echoledger] the settings do not say whether the app lock is on: {e}");
        }
        lock
    }

    /// The app lock of this run, none without a PIN or without a sign-in. One that could not be read at the start is asked for
    /// again.
    pub fn app_lock(&self) -> Result<Option<lock::AppLock>, String> {
        if let Some(known) = self.lock.known() {
            return Ok(known);
        }
        let here = self.token.lock().unwrap_or_else(|p| p.into_inner()).clone();
        if here.is_none() {
            return Ok(None);
        }
        let lock = self.token_store.app_lock()?;
        // Whoever took the lock away took the sign-in with it: unless that is the one read at the start, nothing opens, and
        // no file counts. Nor where a lock is lost (`settle_app_lock`).
        if self.token_store.load() != Ok(here) || (lock.is_none() && self.lock_is_lost()) {
            self.lock.know(lock.clone());
            return Ok(lock);
        }
        // It was shut at the start only because nobody knew: there is none, or it is off.
        let lock = self.take_in(lock);
        if !lock.as_ref().is_some_and(|lock| lock.on) {
            self.lock.set_locked(false);
        }
        Ok(lock)
    }

    /// In the key store first: what it does not take is not changed.
    pub fn set_app_lock(&self, lock: Option<lock::AppLock>) -> Result<(), String> {
        let on = lock.as_ref().is_some_and(|lock| lock.on);
        let noted = paths::app_lock_kept(&self.data_dir).exists();
        if !on {
            self.note_lock(false);
        }
        let kept = self.token_store.set_app_lock(lock.clone());
        // Refused: noted as before. The key store has what it had, perhaps nothing (`take_in`: a PIN that stays in its file).
        self.note_lock(if kept.is_ok() { on } else { noted });
        kept?;
        self.lock.know(lock);
        Ok(())
    }

    pub fn settings(&self) -> Settings {
        self.lock_settings().clone()
    }

    fn lock_cut_short(&self) -> MutexGuard<'_, owner::CutShort> {
        self.cut_short.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// A sign-in a crash cut short, as the start finds it (`owner::cut_short`): one whose token is for the server the
    /// settings name is finished now, the settings taking its pins and a fresh id. What is left: one that could not be
    /// finished, or a token to forget.
    fn finish_cut_short(data_dir: &Path, settings: &mut Settings) -> owner::CutShort {
        let found = owner::cut_short(data_dir, settings.server_url.as_deref());
        let owner::CutShort::Finish { pins } = &found else { return found };
        let server = settings.server_url.clone();
        let path = data_dir.join("settings.json");
        let finished = owner::finish_cut_short(data_dir, server.as_deref(), || {
            settings.pins = pins.clone();
            settings.sign_in_id = Some(uuid::Uuid::new_v4().to_string());
            Ok(settings.save(&path)?)
        });
        match finished {
            Ok(()) => owner::CutShort::Nothing,
            Err(e) => {
                eprintln!("[echoledger] a sign-in cut short is finished later, nothing is sent until then: {e}");
                found
            }
        }
    }

    /// A sign-in a crash cut short that the start could not finish, finished now (the caller holds the queue lock). True
    /// when nothing is left to finish (a token to forget was never read: nothing of it goes).
    pub fn finish_cut_short_locked(&self) -> bool {
        let owner::CutShort::Finish { pins } = self.lock_cut_short().clone() else { return true };
        let server = self.lock_settings().server_url.clone();
        let renew = || {
            self.update_settings(|s| {
                s.pins = pins;
                s.sign_in_id = Some(uuid::Uuid::new_v4().to_string());
            })
            .map(|_| ())
        };
        match owner::finish_cut_short(&self.data_dir, server.as_deref(), renew) {
            Ok(()) => {
                *self.lock_cut_short() = owner::CutShort::Nothing;
                true
            }
            Err(e) => {
                eprintln!("[echoledger] a sign-in cut short is still not finished: {e}");
                false
            }
        }
    }

    /// A sign-in was handed over: its token replaced whatever a sign-in cut short left in the keychain.
    pub fn cut_short_replaced(&self) {
        *self.lock_cut_short() = owner::CutShort::Nothing;
    }

    /// A look at a few settings without copying them all (the screen-share safety net reads two of them several times
    /// a second). `f` must not reach the settings again.
    pub fn settings_with<T>(&self, f: impl FnOnce(&Settings) -> T) -> T {
        f(&self.lock_settings())
    }

    /// The language of a recording: its chip when one was chosen on the pill, else the app's transcription language
    /// (none: the server uses the client's or the console default).
    pub fn recording_language(&self, client_ref: &str) -> Option<String> {
        self.recording_language.of(client_ref).unwrap_or_else(|| self.lock_settings().transcription_language.clone())
    }

    /// The language they were heard to speak in a recording. Our user has said nothing about it since.
    pub fn heard_language(&self, client_ref: &str) -> Option<String> {
        self.heard_language.lock().unwrap_or_else(|p| p.into_inner()).as_ref().filter(|(of, _)| of == client_ref).map(|(_, language)| language.clone())
    }

    /// The language a recording is in now, for all that hears it or shows it while it runs: the heard one, else
    /// [`Self::recording_language`]. Its transcript goes by that one and by the marks.
    pub fn call_language(&self, client_ref: &str) -> Option<String> {
        self.heard_language(client_ref).or_else(|| self.recording_language(client_ref))
    }

    fn lock_settings(&self) -> MutexGuard<'_, Settings> {
        self.settings.lock().unwrap_or_else(|p| p.into_inner())
    }

    pub fn update_settings(&self, f: impl FnOnce(&mut Settings)) -> AppResult<Settings> {
        let mut guard = self.lock_settings();
        f(&mut guard);
        // Send error reports follows every change, from Settings or an imported file.
        error_reports::set_allowed(guard.error_reports);
        guard.save(&self.data_dir.join("settings.json"))?;
        Ok(guard.clone())
    }

    /// This install's id (v1.6, P3): the kept one, else made now from the machine's id and the data folder (a random
    /// one without a machine id) and kept.
    pub fn install_id(&self) -> String {
        if let Some(id) = self.settings().install_id.filter(|id| identity::is_install_id(id)) {
            return id;
        }
        let id = identity::machine_id().map(|m| identity::install_id_of(&m, &self.data_dir)).unwrap_or_else(identity::random_install_id);
        if let Err(e) = self.update_settings(|s| s.install_id = Some(id.clone())) {
            eprintln!("[echoledger] the install id could not be kept: {e}");
        }
        id
    }

    /// A sign-in saved (adopt_registration): the server, its pins and this device, and a fresh id for this sign-in, so
    /// nothing the window kept for an earlier one is read as this one's.
    pub fn note_sign_in(&self, server_url: &str, pins: &[String], device_id: &str, device_name: &str) -> AppResult<Settings> {
        self.update_settings(|s| {
            s.server_url = Some(server_url.to_string());
            s.pins = pins.to_vec();
            s.device_id = Some(device_id.to_string());
            s.device_name = Some(device_name.to_string());
            s.sign_in_id = Some(uuid::Uuid::new_v4().to_string());
        })
    }

    /// Signed out (unpair): this device and the sign-in's id are forgotten (the server stays, for the next sign-in).
    pub fn note_sign_out(&self) -> AppResult<Settings> {
        self.update_settings(|s| {
            s.device_id = None;
            s.device_name = None;
            s.sign_in_id = None;
        })
    }

    /// This sign-in's id (AppStatus.signIn), none while signed out. A sign-in kept from before 2.0.0-p gets one now.
    pub fn sign_in_id(&self) -> Option<String> {
        if !self.is_paired() {
            return None;
        }
        if let Some(id) = self.settings().sign_in_id {
            return Some(id);
        }
        let id = uuid::Uuid::new_v4().to_string();
        // Only where none is set by now: an id a sign-in has just noted is never replaced.
        match self.update_settings(|s| {
            s.sign_in_id.get_or_insert(id);
        }) {
            Ok(settings) => settings.sign_in_id,
            // Not kept: none (the window keeps nothing for this sign-in rather than something for any).
            Err(e) => {
                eprintln!("[echoledger] the sign-in id could not be kept: {e}");
                None
            }
        }
    }

    pub fn is_paired(&self) -> bool {
        self.token.lock().map(|t| t.is_some()).unwrap_or(false) && self.lock_settings().server_url.is_some()
    }

    /// What this computer allowed before that macOS now calls "not asked" (D-120); nothing off a Mac.
    pub fn permissions_allowed_before(&self, now: &permissions::Permissions) -> Vec<permissions::Kind> {
        if !cfg!(target_os = "macos") {
            return Vec::new();
        }
        let can_tell = permissions::can_tell_not_asked();
        self.permission_memory_now().allowed_before(now, can_tell)
    }

    /// Whether Screen Recording still waits for a reopen although EchoLedger was reopened since it was allowed.
    pub fn screen_reopen_did_not_apply(&self, now: &permissions::Permissions) -> bool {
        self.permission_memory_now().reopen_did_not_apply(now, permissions::this_run())
    }

    /// A copy of what is remembered about the permissions, the lock let go at once: nothing is ever called while it is
    /// held, and a caller that locks it again (a struct literal's later field, say) can never wait on itself.
    pub fn permission_memory_now(&self) -> permissions::Memory {
        self.permission_memory.lock().unwrap_or_else(|p| p.into_inner()).clone()
    }

    /// What a real look at system audio found (a recording's other side, a short tap): kept, and said by
    /// [`AppState::permissions_now`] from now on.
    pub fn system_audio_checked(&self, result: Option<Result<(), String>>) {
        let mut memory = self.permission_memory.lock().unwrap_or_else(|p| p.into_inner());
        let next = memory.with_system_audio(result);
        if next != *memory {
            next.save(&permissions::Memory::path(&self.data_dir));
            *memory = next;
        }
    }

    /// What the system allows now, taken into the memory of what was granted (a permission that went is said once).
    /// System audio that did not record although the privacy call allows it counts as off (`Memory::overlay`).
    pub fn permissions_now(&self) -> permissions::Permissions {
        self.take_permissions(permissions::read())
    }

    /// The same before a start, which waits for nothing without a limit: none when the computer does not say it in time.
    pub fn permissions_in_time(&self) -> Option<permissions::Permissions> {
        audio::in_time::allowed(permissions::read).map(|read| self.take_permissions(read))
    }

    fn take_permissions(&self, read: permissions::Permissions) -> permissions::Permissions {
        let now = self.permission_memory_now().overlay(read);
        if cfg!(target_os = "macos") {
            let screens_wanted = self.lock_settings().screen_moments;
            let (can_tell, run) = (permissions::can_tell_not_asked(), permissions::this_run());
            // Held only to take in what the system says (pure) and keep it: no other call made under it.
            let mut memory = self.permission_memory.lock().unwrap_or_else(|p| p.into_inner());
            let next = memory.observe(&now, screens_wanted, can_tell).note_reopen(&now, run);
            if next != *memory {
                next.save(&permissions::Memory::path(&self.data_dir));
                *memory = next;
            }
        }
        now
    }

    /// The account queued work without an owner belongs to (v1.5, see `owner`).
    pub fn owner(&self) -> Option<owner::Owner> {
        owner::current(&self.data_dir, self.lock_settings().server_url.as_deref())
    }

    /// The API client and the sign-in it is (its number and account), read together under the queue lock (a sign-in
    /// or sign-out changes them under it): what a token asked with this client is granted to.
    pub fn api_signed_in(&self) -> AppResult<(ApiClient, owner::SignIn)> {
        let _guard = self.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        self.api_signed_in_locked()
    }

    /// [`Self::api_signed_in`] for a caller that holds the queue lock already: the upload worker reads the queues in the
    /// same step, so what it sends, whose it is and the token it goes with all belong to one sign-in.
    pub fn api_signed_in_locked(&self) -> AppResult<(ApiClient, owner::SignIn)> {
        Ok((self.api()?, self.signed_in_locked()))
    }

    /// The sign-in here now, read under the queue lock.
    pub fn signed_in_now(&self) -> owner::SignIn {
        let _guard = self.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        self.signed_in_locked()
    }

    /// The sign-in here now; the caller holds the queue lock. Signed in while a token is in place: after a sign-out the
    /// account is still named (`account.json` is kept until the next sign-in), but nobody is signed in.
    pub fn signed_in_locked(&self) -> owner::SignIn {
        let signed_in = self.token.lock().unwrap_or_else(|p| p.into_inner()).is_some();
        owner::SignIn { number: self.sign_in_number(), signed_in, owner: self.owner() }
    }

    /// The sign-in's number now (a key asked for in an earlier one is not asked for: `translate::asking_in`).
    pub fn sign_in_number(&self) -> u64 {
        self.sign_ins.number()
    }

    /// The sign-in here ends (a sign-out, or a sign-in that replaces it) as `ended_as`, the account it was, read before
    /// anything of the next one is in place; the caller holds the queue lock.
    pub fn end_sign_in(&self, ended_as: Option<owner::Owner>) {
        self.sign_ins.end(ended_as);
    }

    /// The account sign-in `number` was as it ended this run (as far as known then); none while it is the one here.
    pub fn ended_as(&self, number: u64) -> Option<owner::Owner> {
        self.sign_ins.ended_as(number)
    }

    /// The sign-in a sign-in that could not be taken over leaves (`before`, the settings as they were): its server,
    /// pins, device and sign-in id again, nothing else touched.
    /// An error when settings.json could not be written back (they are the sign-in before's in memory all the same).
    pub fn restore_sign_in(&self, before: &Settings) -> AppResult<()> {
        let restored = self.update_settings(|s| s.keep_sign_in_of(before));
        if let Err(e) = &restored {
            eprintln!("[echoledger] the sign-in before could not be kept on disk: {e}");
        }
        restored.map(|_| ())
    }

    pub fn api(&self) -> AppResult<ApiClient> {
        let settings = self.settings();
        let url = settings.server_url.ok_or(AppError::NotPaired)?;
        let token = self.token.lock().unwrap().clone().ok_or(AppError::NotPaired)?;
        self.api_cache.get(&url, &settings.pins, &token)
    }

    /// Which sign-in a config read is for (`apply_config`): the server and the sign-in's id when the read started.
    pub fn read_for(&self) -> ReadFor {
        let settings = self.settings();
        ReadFor { server_url: settings.server_url, sign_in: settings.sign_in_id }
    }

    /// Stores a freshly fetched server config, read for `read_for`: the pins follow the server's list
    /// (`net::pinning::follow_server`: an empty list ends pinning, a new set rotates them, a list with no readable pin
    /// keeps them), never onto a sign-in that came after the read started; and a budget block lifts (the config's
    /// `usage` is authoritative again).
    pub fn apply_config(&self, config: ServerConfig, read_for: &ReadFor) {
        let stored = self.settings().pins;
        if net::pinning::follow_server(&stored, config.pins.as_deref()) != stored && self.read_for() == *read_for {
            // Checked again under the settings' lock: a sign-in noted meanwhile keeps its own pins.
            let _ = self.update_settings(|s| {
                if s.server_url == read_for.server_url && s.sign_in_id == read_for.sign_in {
                    s.pins = net::pinning::follow_server(&s.pins, config.pins.as_deref());
                }
            });
        }
        self.budget_blocked.store(false, std::sync::atomic::Ordering::SeqCst);
        self.screens.note_config(&config);
        // The config is never refused, so it says whether the queue still waits: in maintenance or refused it holds
        // again, otherwise a hold from an earlier answer is over.
        *self.upload_hold.lock().unwrap_or_else(|p| p.into_inner()) = server_notice::hold_from_config(&config, std::time::Instant::now());
        // The assistant's name in the core's own lines (V23-34): the flag as the menus read it (`ui_flags::cached`).
        words::follow_names(config.ui().is_on("ca_names"));
        // Windows 10: whether a recording of their voice follows the call app's device (a switch the server can turn off).
        audio::sound_route::set_allowed(ui_flags::on_unless_off(config.ui_flags.as_ref(), audio::sound_route::FLAG));
        *self.server_config.lock().unwrap_or_else(|p| p.into_inner()) = Some(config);
        self.flags_heard.store(true, std::sync::atomic::Ordering::SeqCst);
    }

    /// Notes an answer that holds the queue (maintenance, a refused version); true when it was one.
    pub fn note_hold(&self, e: &error::AppError) -> bool {
        let Some(hold) = server_notice::hold_from_error(e, std::time::Instant::now()) else { return false };
        *self.upload_hold.lock().unwrap_or_else(|p| p.into_inner()) = Some(hold);
        true
    }

    /// Whether the upload queue waits now (the server is in maintenance or refuses this version).
    pub fn uploads_held(&self) -> bool {
        self.upload_hold.lock().unwrap_or_else(|p| p.into_inner()).is_some_and(|h| h.active(std::time::Instant::now()))
    }

    /// What the main window shows at its top (v1.6, P2.7).
    pub fn server_notices(&self) -> server_notice::ServerNotices {
        let config = self.server_config.lock().unwrap_or_else(|p| p.into_inner());
        let hold = *self.upload_hold.lock().unwrap_or_else(|p| p.into_inner());
        server_notice::notices(config.as_ref(), hold.as_ref(), std::time::Instant::now())
    }

    /// What the workspace's plan and the person's role allow, from the last server config (v1.5).
    pub fn plan_info(&self) -> plan::PlanInfo {
        let config = self.server_config.lock().unwrap_or_else(|p| p.into_inner());
        plan::PlanInfo::from_config(config.as_ref(), self.screens.in_plan())
    }

    /// A viewer's computer records nothing (v1.5): the sentence the app shows instead, or none when it may record.
    pub fn viewer_refusal(&self) -> Option<String> {
        let info = self.plan_info();
        (!info.can_record()).then(|| account::viewer_sentence(info.workspace.as_deref()))
    }

    /// True when the last server config says the server speaks the v1.1 contract.
    pub fn server_is_v1_1(&self) -> bool {
        self.server_config.lock().unwrap_or_else(|p| p.into_inner()).as_ref().is_some_and(ServerConfig::is_v1_1)
    }

    /// Caption channel policy from the last server config ("both" | "client_only" | "off").
    pub fn server_caption_channels(&self) -> String {
        self.server_config.lock().unwrap().as_ref().map(|c| c.captions.channels.clone()).filter(|c| !c.is_empty()).unwrap_or_else(|| "both".into())
    }
}

#[cfg_attr(mobile, tauri::mobile_entry_point)]
pub fn run() {
    // Before every other hook. A debug build goes on after a panic, so that it can be looked at.
    if !cfg!(debug_assertions) {
        panics::end_the_app();
    }
    // A test build says which switches it has on by itself, first of all; any other build says nothing.
    if let Some(line) = ui_flags::test_build_line(ui_flags::TEST_BUILD) {
        eprintln!("[echoledger] {line}");
    }
    // Explicit crypto provider before any TLS use (reqwest/websocket would otherwise disagree).
    let _ = rustls::crypto::ring::default_provider().install_default();

    // The smoke test runs beside a running EchoLedger instead of handing itself over to it.
    let smoke_dir = smoke::requested(std::env::args(), std::env::var(smoke::ENV).ok()).then(smoke::begin);
    // Error reports (error_reports.rs): a panic from here on is reported while Send error reports is on, in a build with
    // a DSN, never in the smoke test. Kept for as long as the app runs.
    let _reports = error_reports::init(smoke_dir.is_some());
    // Started at login (the autostart value, or a package's StartupTask): no window, and on a Mac the focus stays with the
    // app in front.
    let autostart = package::started_at_login(&std::env::args().collect::<Vec<_>>());
    let mut builder = tauri::Builder::default();
    if smoke_dir.is_none() {
        builder = builder.plugin(tauri_plugin_single_instance::init(|app, argv, _cwd| actions::show_main_from_outside(app, &argv))); // must be first
    }
    // The menu bar of a Mac while EchoLedger is in front: ⌘, ⌘W ⌘Q and the Edit keys. Windows has no app menu: its windows
    // would grow a menu bar.
    #[cfg(target_os = "macos")]
    {
        builder = builder.menu(app_menu::build).activate_ignoring_other_apps(app_life::takes_focus_at_launch(autostart, smoke_dir.is_some()));
    }
    // A page whose process ended (Windows: `page_life::watch`).
    #[cfg(target_os = "macos")]
    {
        builder = builder.on_web_content_process_terminate(|page| {
            if let Some(window) = page.app_handle().get_webview_window(page.label()) {
                page_life::ended(window);
            }
        });
    }
    let app = builder
        .plugin(shortcuts::plugin())
        .plugin(tauri_plugin_autostart::init(MacosLauncher::LaunchAgent, Some(vec!["--autostart"])))
        .plugin(tauri_plugin_notification::init())
        .plugin(tauri_plugin_positioner::init())
        .plugin(tauri_plugin_store::Builder::new().build())
        .plugin(tauri_plugin_opener::init())
        .plugin(tauri_plugin_clipboard_manager::init())
        .plugin(tauri_plugin_updater::Builder::new().build())
        .manage(overlay::HitRegions::default())
        // Before any window is built: every window registers with it and gets its capture flag from it.
        .manage(privacy::Privacy::new())
        .manage(lifecycle::WindowLifecycle::default())
        .manage(shortcuts::Bindings::default())
        .manage(stt::captions::CaptionHub::default())
        .setup(move |app| {
            // No window tabs on a Mac (FIX-05): macOS would add Show Tab Bar and Show All Tabs to the View menu.
            #[cfg(target_os = "macos")]
            app_menu::no_window_tabs();
            let smoke_test = smoke_dir.is_some();
            let data_dir = match smoke_dir {
                Some(dir) => dir,
                None => app.path().app_data_dir()?,
            };
            std::fs::create_dir_all(paths::recordings(&data_dir))?;
            app.manage(AppState::load(data_dir, (!smoke_test).then_some(app.config().identifier.as_str())));
            // Managed first, then the keychain (it may wait on its prompt): a second launch meanwhile finds the state.
            app.state::<AppState>().load_token();
            app.state::<AppState>().settle_app_lock();
            // The core's own words in the window's language as last kept (D-252): the tray, the Dock and the Jump List
            // speak it from the start, before the window sends it again.
            if let Some(kept) = words::load(&app.state::<AppState>().data_dir) {
                words::set(kept);
            }
            let handle = app.handle().clone();
            // Nobody is signed in (any more): nothing that was shown to the last person stays.
            if !app.state::<AppState>().is_paired() {
                after_call_card::clear_everything_shown(&handle);
            }
            // Before anything can record: what the last run knew of a call that was read only.
            read_only::app::set_up(&handle);
            // The smoke test opens the windows and quits (smoke.rs): nothing below this runs in it.
            if smoke_test {
                tray::create(&handle)?;
                overlay::spawn_clickthrough_poll(handle.clone());
                // As the app itself runs (`app_life`).
                #[cfg(target_os = "macos")]
                app.set_activation_policy(tauri::ActivationPolicy::Regular);
                if smoke::share_check_requested(std::env::args()) {
                    smoke::drive_share_check(handle);
                } else if smoke::tests_call_window() {
                    overlay::call::follow_flag(&handle, false);
                    smoke::drive_call_window(handle);
                } else if let Some(out) = crate::package_check::requested(std::env::args(), std::env::var(crate::package_check::OUT_ENV).ok()) {
                    // The Microsoft Store's package, checked from inside (CI's MSIX job: package_check.rs).
                    package_check::drive(handle, out);
                } else {
                    smoke::drive(handle);
                }
                return Ok(());
            }
            // Get ready's voice notes a crash or a forced quit left behind are deleted (nothing of a note stays).
            tauri::async_runtime::spawn_blocking(|| assist::voice_note::sweep_leftovers(&std::env::temp_dir()));
            let settings = app.state::<AppState>().settings();
            // Without a Developer ID macOS may forget permissions at an update: looked at every start (Phase 1B).
            app.state::<AppState>().permissions_now();
            // Another copy of EchoLedger (the first start after an update): system audio looked at for real once, when it
            // was allowed before (`Memory::wants_probe`).
            if cfg!(target_os = "macos") && app.state::<AppState>().permission_memory_now().wants_probe() {
                let verifying = handle.clone();
                tauri::async_runtime::spawn(async move { commands::verify_system_audio(&verifying).await });
            }
            // An update downloaded by the last run installs now, before anything records (v1.5).
            updates::install_kept(&handle);

            tray::create(&handle)?;
            // FIX-11: the menu bar icon as the settings say (shown or not), and the Dock's number.
            tray::follow_settings(&handle);
            // FIX-12 (Windows): the Jump List's Tasks and Open with, the tray tip once after install; a start from the
            // Jump List runs its task, a start with audio files (Open with) imports them.
            taskbar::register(&handle);
            #[cfg(windows)]
            taskbar::tray_tip_once(&handle);
            let args: Vec<String> = std::env::args().collect();
            taskbar::run_jump_task(&handle, &args);
            dock::opened(&handle, taskbar::opened_files(&args));
            // C9: no window is built here. The main window and the overlays are built when first needed
            // (lifecycle.rs), so an idle app (in the Dock and the menu bar, or the notification area) runs no web view.
            audio::platform::set_preferred_mic(settings.input_device.clone());
            overlay::spawn_clickthrough_poll(handle.clone());
            // The call window, when it is on at the start already (a test build); the server's flags follow (`ui_flags::announce`).
            overlay::call::follow_flag(&handle, ui_flags::cached(&app.state::<AppState>()).is_on(overlay::call::FLAG));
            // No pill is left from before with nothing recording.
            actions::close_orphan_pill(&handle);
            // Nor a call's toast in the Action Centre that nothing answers now (Windows).
            after_call_card::clear_left_over(&handle);
            let errors = shortcuts::register_all(&handle, &settings.shortcuts);
            *app.state::<AppState>().shortcut_errors.lock().unwrap() = errors;
            detect::spawn_auto_mode(handle.clone());
            readiness::spawn(handle.clone());
            actions::spawn_upload_worker(handle.clone());
            sign_outs::spawn(handle.clone());
            actions::restore_pending(&handle);
            // Recordings cut short by a crash or a forced quit come back as "Recovered recording" (since v1.3) and
            // follow "After a call"; encoding takes a moment, so it runs beside the start-up.
            let recovering = handle.clone();
            std::thread::spawn(move || {
                let state = recovering.state::<AppState>();
                let left = recovery::written_lately(&state.data_dir, chrono::Utc::now());
                let recovery = recovery::recover(&state.data_dir, chrono::Utc::now(), &state.queue_lock);
                if !recovery.recovered.is_empty() {
                    actions::after_recovery(&recovering, &recovery.cut_short);
                }
                // An update installed during a call starts the app seconds after that recording's last sound: such a one
                // comes back a minute later, not only at the next start.
                if left.is_empty() {
                    return;
                }
                std::thread::sleep(recovery::LOOK_AGAIN_AFTER);
                let again = recovery::recover_left(&state.data_dir, &left, || state.capture.info().map(|i| i.client_ref), chrono::Utc::now(), &state.queue_lock);
                if !again.recovered.is_empty() {
                    actions::after_recovery(&recovering, &again.cut_short);
                }
            });
            commands::spawn_idle_lock(handle.clone());
            actions::spawn_activity_poll(handle.clone());
            updates::spawn_quiet_checks(handle.clone());
            // Screen-share privacy (v1.8.1): the 5 s read-back (Windows), the safety net (Mac), the automatic Share Check.
            #[cfg(windows)]
            privacy::spawn_recheck(handle.clone());
            #[cfg(target_os = "macos")]
            privacy::watch::spawn(handle.clone());
            // Windows: the sharing bars, for what follows a share (PARITY 34); nothing leaves the screen there.
            #[cfg(windows)]
            privacy::watch::spawn_windows(handle.clone());
            // Screen Recording's kept answer is asked again when EchoLedger comes to the front (back from System Settings).
            #[cfg(target_os = "macos")]
            permissions::macos::watch_activation();
            privacy::check::spawn_auto(handle.clone());
            // The main window shows in screen shares again by itself when its hide is over (v2.0).
            privacy::spawn_main_hide_timer(handle.clone());
            privacy::spawn_call_watch(handle.clone());
            assist::stop::spawn_watch(handle.clone());
            assist::spawn_speech(handle.clone());
            // The record of the call for the new call window follows its switch from here on (madad).
            madad::follow_flag(&handle, ui_flags::cached(&app.state::<AppState>()).is_on(madad::FLAG));
            // Newer sharing-bar patterns, when the server has them: in a task of their own, once a day.
            privacy::bars::spawn_refresh(handle.clone());
            detect::web_calls::spawn_refresh(handle.clone());

            // Fetch server config (caption policy, pins rotation) and the library in the background.
            let startup = handle.clone();
            tauri::async_runtime::spawn(async move {
                let state = startup.state::<AppState>();
                let read_for = state.read_for();
                if let Ok(api) = state.api() {
                    if let Ok(config) = api.config().await {
                        state.apply_config(config, &read_for);
                        // The tray follows the role too: a viewer's menu has no recording lines.
                        actions::emit_status(&startup);
                    }
                    // Heard however the read went: the window stops waiting for the server's flags (ui_flags::heard).
                    ui_flags::heard(&startup);
                    let _ = commands::refresh_library_inner(&startup).await;
                    state.upload_notify.notify_one(); // send what is still queued from the last run
                    // The read above failed (no network yet, right after a login): again soon, not in a minute.
                    actions::config_again_soon(&startup).await;
                } else {
                    // Nobody signed in: no flags to wait for.
                    ui_flags::heard(&startup);
                }
            });

            // A normal Mac app for the whole run (`app_life`): in the Dock with its dot, ⌘Tab and Force Quit, quit from the
            // Dock with a running recording kept first.
            #[cfg(target_os = "macos")]
            app.set_activation_policy(tauri::ActivationPolicy::Regular);
            if !autostart {
                tray::show_main(&handle);
            }
            // Started by an echoledger://open or echoledger://signed-in link (Windows passes it on the command line, since
            // v1.5). A sign-in link that starts the app finds no sign-in waiting (its verifier was in the memory of the
            // run that opened the browser) and says so.
            actions::handle_links(&handle, &std::env::args().collect::<Vec<_>>());
            // Started: a second launch or a reopen that came during the start-up is answered now.
            actions::started(&handle);
            Ok(())
        })
        .on_window_event(|window, event| {
            // The smoke test's trail (`stall`): which window event the main thread is in.
            let noted = stall::begin_with(|| format!("window {} {}", window.label(), stall::event_name(event)));
            on_window_event(window, event);
            stall::end(noted);
        })
        // The smoke test's trail (`stall`): each command, the thread that received it and when it returned there.
        .invoke_handler(stall::traced(tauri::generate_handler![
            commands::app_status,
            overlay::call::call_window,
            overlay::call::call_facts,
            overlay::call::call_goal,
            overlay::call::call_goal_set,
            overlay::call::call_share,
            said_yes::gate::call_yes,
            commands::privacy_status,
            commands::share_check_run,
            commands::share_check_drawn,
            commands::share_check_card,
            commands::share_check_answer,
            commands::privacy_show_in_shares,
            commands::privacy_concealed,
            commands::privacy_hide_all,
            commands::privacy_hide_again,
            commands::privacy_set_hidden,
            commands::privacy_open_check,
            commands::privacy_open_share_settings,
            commands::privacy_share_windows,
            commands::pill_share_window,
            commands::privacy_diagnostics,
            commands::privacy_move_to_other_display,
            commands::privacy_main_hide,
            commands::caption_probe_painted,
            commands::privacy_main_show,
            commands::privacy_window_share,
            commands::privacy_window_share_set,
            commands::share_notice_dismiss,
            commands::private_calls_notice_dismiss,
            commands::privacy_share_tip_once,
            commands::translate_apps,
            commands::translate_status,
            commands::live_translate_status,
            commands::diagnostic_report,
            commands::diagnostic_report_copy,
            commands::translate_start,
            commands::translate_stop,
            commands::translate_toggle_lock,
            madad::madad_follow,
            madad::madad_command,
            read_only::app::read_only,
            madad::after::madad_after,
            madad::after::madad_answer,
            madad::after::madad_pick,
            madad::after::madad_picked,
            madad::after::madad_before,
            madad::after::madad_where,
            madad::after::madad_where_set,
            madad::after::madad_which,
            madad::after::madad_who,
            madad::after::madad_people,
            madad::after::madad_person_new,
            madad::names::madad_name_add,
            madad::after::madad_open_recording,
            madad::after::madad_open_file,
            madad::what_now::madad_what_now,
            madad::what_now::madad_page_open,
            madad::madad_captions,
            madad::madad_voice,
            madad::filing::madad_filing,
            madad::filing::madad_file_now,
            madad::madad_hears_older,
            madad::languages::madad_languages,
            madad::languages::madad_languages_set,
            madad::hear::madad_hear_ready,
            madad::hear::madad_hear,
            madad::hear::madad_hear_stop,
            madad::hear::madad_headset,
            madad::hear::madad_headsets,
            madad::share_card::madad_card,
            madad::share_card::madad_card_link,
            madad::share_card::madad_card_take_back,
            madad::share_card::madad_card_share,
            commands::window_appearance,
            title_click::title_double_click,
            native_menu::native_menu_popup,
            recording_window::recording_window_open,
            dock::dock_activity_set,
            wintitle::window_titlebar,
            app_menu::app_menu_set,
            commands::set_window_theme,
            commands::pair_device,
            commands::sign_in_password,
            commands::sign_in_browser,
            commands::auth_options,
            commands::auth_start,
            commands::auth_code_send,
            commands::auth_code_verify,
            commands::auth_sign_up,
            commands::entitlements_get,
            commands::transcription_key_set,
            commands::transcription_key_delete,
            commands::groq_console_open,
            commands::upgrade_request_create,
            commands::plan_change_preview,
            commands::plan_change_request,
            commands::plan_change_cancel,
            commands::promo_code_check,
            commands::upgrade_request_latest,
            commands::help_guides,
            commands::help_guide,
            commands::help_whats_new,
            commands::support_send,
            commands::last_device_report,
            commands::upgrade_receipt_pick,
            commands::upgrade_request_proof,
            commands::upgrade_request_proof_data,
            commands::upgrade_request_proof_delete,
            commands::upgrade_request_proof_file,
            commands::upgrade_request_paid,
            commands::upgrade_request_cancel,
            commands::device_rename,
            commands::auth_page_open,
            commands::sign_in_browser_cancel,
            commands::unpair,
            commands::account_get,
            commands::account_call,
            commands::retention_preview,
            commands::account_avatar_choose,
            commands::account_avatar_image,
            commands::account_recovery_codes_save,
            commands::account_recovery_codes_copy,
            commands::account_sign_out_everywhere,
            commands::account_delete,
            commands::account_export_status,
            commands::account_export_open,
            commands::server_page_open,
            commands::update_status,
            commands::update_check,
            commands::update_install,
            commands::get_settings,
            commands::update_settings,
            commands::set_shortcut,
            commands::reset_shortcuts,
            commands::shortcut_defaults,
            commands::subscribe_captions,
            commands::overlay_set_hit_regions,
            commands::overlay_drag,
            commands::overlay_resize,
            commands::overlay_reset_place,
            commands::floating_size,
            commands::floating_state,
            commands::floating_tab_rect,
            commands::toggle_captions,
            commands::start_recording,
            commands::stop_recording,
            commands::toggle_voice_note,
            commands::toggle_mic_note,
            commands::record_now,
            commands::record_offered,
            commands::record_into,
            commands::client_archive,
            commands::notification_test,
            commands::notification_send,
            commands::notify_when_ready,
            commands::hide_captions,
            commands::dictation_cancel,
            commands::retry_captions,
            commands::see_plans,
            commands::mic_users,
            commands::mic_last_not_recorded,
            commands::quit_and_reopen,
            commands::app_quit,
            commands::ui_flags,
            commands::trash_keep_hours,
            commands::after_call_notice_answer,
            commands::ui_classic_set,
            commands::ui_design_set,
            commands::assist_preps_list,
            commands::assist_prep_save,
            commands::assist_prep_delete,
            commands::assist_prep_documents_add,
            commands::assist_prep_document_remove,
            commands::assist_prep_get,
            commands::assist_prep_add_text,
            commands::assist_prep_add_file,
            commands::assist_prep_add_data,
            commands::assist_prep_add_saved,
            commands::assist_prep_item_change,
            commands::assist_prep_item_delete,
            commands::assist_prep_prepare,
            commands::assist_prep_correct,
            commands::assist_prep_own_answer,
            commands::assist_prep_set_fields,
            commands::assist_prep_pick_files,
            commands::assist_library_list,
            commands::assist_library_save,
            commands::assist_library_delete,
            commands::assist_answer_language,
            commands::assist_answer_language_set,
            commands::voice_note_start,
            commands::assist_setup_check,
            commands::assist_setup_check_start,
            commands::assist_setup_check_stop,
            commands::assist_headphones_shown,
            commands::voice_note_send,
            commands::voice_note_words,
            commands::voice_note_cancel,
            commands::assist_schedule,
            commands::assist_start,
            commands::assist_start_replacing,
            commands::assist_keep_running,
            commands::assist_end,
            commands::assist_send,
            commands::assist_practice,
            commands::assist_practice_voice,
            commands::assist_practice_language,
            commands::assist_phone_view,
            commands::assist_set,
            commands::assist_feedback,
            commands::assist_shown,
            commands::assist_card_hide,
            commands::assist_keyboard,
            commands::assist_card_show,
            commands::screen_help_state,
            commands::screen_help_set,
            commands::screen_help_windows,
            commands::screen_help_pick,
            commands::screen_help_pick_system,
            commands::screen_help_look,
            commands::screen_help_drop_look,
            commands::screen_help_again,
            commands::screen_help_keep,
            commands::screen_help_default,
            commands::screen_help_default_set,
            commands::screen_help_folder_connect,
            commands::screen_help_folder_forget,
            commands::screen_help_search,
            commands::screen_help_pin,
            commands::screen_help_preview,
            commands::screen_help_apply,
            commands::screen_help_undo,
            commands::screen_help_plans,
            commands::assist_open,
            commands::assist_state,
            commands::ask_answer,
            commands::ask_hold,
            commands::ask_undo,
            commands::import_voice_notes,
            commands::import_pick,
            commands::save_audio,
            commands::playable_audio,
            commands::save_audio_downloads,
            commands::whatsapp_open,
            commands::whatsapp_share_voice,
            commands::copy_last_minutes,
            commands::library_list,
            commands::library_refresh,
            commands::session_detail,
            commands::transcript_detail,
            commands::delete_session,
            commands::list_clients,
            commands::upload_list,
            commands::upload_retry,
            commands::upload_discard,
            commands::upload_claim_state,
            commands::upload_claim,
            commands::upload_claim_keep_waiting,
            commands::pause_recording,
            commands::resume_recording,
            commands::mark_moment,
            commands::tag_last_mark,
            commands::undo_mark,
            commands::marker_tags,
            commands::unsure_markers,
            commands::input_devices,
            commands::test_capture,
            commands::permissions_status,
            commands::permission_request,
            commands::permission_notice_dismiss,
            commands::open_privacy_settings,
            commands::capture_retry_system,
            commands::ready_check,
            commands::ready_last,
            commands::ready_fix,
            commands::mac_check_run,
            commands::error_report,
            commands::mac_check_last,
            commands::mac_check_copy,
            commands::mac_check_send,
            commands::search_library,
            commands::transcript_edit,
            commands::transcript_replace,
            commands::transcript_restore,
            commands::transcript_revisions,
            commands::speakers_rename,
            commands::export_transcript,
            commands::export_for_ai,
            commands::lock_status,
            commands::lock_now,
            commands::lock_touch,
            commands::lock_unlock_os,
            commands::lock_unlock_pin,
            commands::lock_prove,
            commands::lock_set_pin,
            commands::lock_forgotten,
            commands::security_overview,
            commands::device_revoke,
            commands::bin_list,
            commands::session_restore,
            commands::bin_erase,
            commands::storage_info,
            commands::storage_space,
            commands::storage_open_free_up,
            commands::storage_get_more_open,
            commands::storage_addons,
            commands::after_call_refused,
            commands::storage_free_up,
            commands::session_audio_restore,
            commands::activity_list,
            commands::activity_group_list,
            commands::activity_groups,
            commands::activity_read,
            commands::activity_retry_all,
            commands::badge_get,
            commands::settings_export,
            commands::settings_import,
            commands::session_organise,
            commands::sessions_bulk,
            commands::sessions_export,
            commands::session_transcribe,
            commands::sessions_transcribe,
            commands::sessions_transcribe_estimate,
            commands::client_create,
            commands::session_opened,
            commands::session_unopen,
            commands::call_rules_get,
            commands::auto_record_set,
            commands::call_rules_settings_set,
            commands::call_rule_save,
            commands::call_rule_update,
            commands::call_rule_delete,
            commands::call_rule_offer,
            commands::core_words_set,
            commands::call_offers_reset,
            commands::sessions_opened,
            commands::sessions_unopened,
            commands::lists_get,
            commands::list_create,
            commands::list_update,
            commands::list_delete,
            commands::list_restore,
            commands::lists_defaults,
            commands::lists_order,
            commands::views_get,
            commands::view_create,
            commands::view_update,
            commands::view_delete,
            commands::views_order,
            commands::library_views_version,
            commands::client_update,
            commands::client_delete,
            commands::library_views,
            commands::library_folder,
            commands::client_rules,
            commands::client_rule_add,
            commands::client_rule_delete,
            commands::share_link_create,
            commands::shares_of,
            commands::send_to_teammate,
            commands::sent_of,
            commands::project_members,
            commands::stop_sharing,
            commands::shared_with_me,
            commands::shared_save,
            commands::shared_remove,
            commands::request_link_create,
            commands::request_links,
            commands::request_link_revoke,
            commands::request_link_update,
            commands::request_submissions,
            commands::request_submission,
            commands::request_submission_move,
            commands::request_submission_part_remove,
            commands::request_submission_part_restore,
            commands::request_submission_delete,
            commands::request_submission_zip,
            commands::message_link_open,
            commands::links_resolve,
            commands::link_open,
            commands::screens_status,
            commands::screens_pause,
            commands::screens_capture_now,
            commands::screens_set_automatic,
            commands::screens_permission,
            commands::session_screens,
            commands::client_screens,
            commands::screen_delete,
            commands::screen_image,
            commands::meeting_pack,
            commands::share_create,
            commands::share_list,
            commands::share_revoke,
            commands::vocabulary_add,
            commands::vocabulary_replace_add,
            commands::transcript_suggestion,
            commands::client_workspace,
            commands::client_brief_save,
            commands::client_brief_refresh,
            commands::client_memory_add,
            commands::client_memory_update,
            commands::client_memory_delete,
            people::people_list,
            people::person_call_page,
            people::person_get,
            people::person_label,
            people::person_speak,
            people::person_speak_set,
            people::person_where,
            people::person_where_set,
            people::person_rules,
            people::person_rule_read,
            people::person_rule_save,
            people::person_rule_delete,
            people::person_try,
            people::person_try_rate,
            people::person_text_add,
            people::person_page_picture,
            people::old_calls,
            people::old_calls_read,
            people::old_calls_stop,
            people::old_calls_voice,
            people::fact_answer,
            people::topic_answer,
            commands::client_files_pick,
            commands::client_file_upload,
            commands::client_instructions_add,
            commands::client_file_delete,
            commands::client_ask,
            commands::ai_feedback,
            commands::app_feedback,
            commands::support_contact,
            commands::support_whatsapp_open,
            commands::client_bundle,
            commands::session_notes,
            commands::session_notes_write,
            commands::dictation_history,
            commands::dictation_history_clear,
            commands::cancel_recording,
            commands::set_pill_hidden,
            commands::pill_check,
            commands::pill_drag,
            commands::pill_hide_from_shares,
            commands::pill_moved,
            commands::recording_state,
            commands::pending_list,
            commands::pending_keep,
            commands::pending_keep_audio,
            commands::pending_discard,
            commands::pending_rename,
            commands::pending_assign_client,
            commands::pending_set_language,
            commands::session_retranscribe,
            commands::session_improve,
            commands::session_improve_job,
            commands::session_improve_cancel,
            commands::session_versions,
            commands::session_use_version,
            commands::transcript_views,
            commands::transcript_views_make,
            commands::set_recording_language,
            commands::pending_open,
            commands::after_call_state,
            commands::saved_undo,
            commands::after_call_discard,
            commands::after_call_discard_undo,
            commands::call_card_answer,
            commands::call_undo,
            commands::call_card_hover,
            commands::call_undo_hover,
            commands::call_card_fit,
            commands::assist_card_fit,
            commands::call_done_transcribe,
            commands::call_always,
            commands::call_group_close,
            commands::call_choice,
            commands::pill_expanded,
            commands::pill_material,
            commands::pill_controls,
            commands::pill_anchor,
            commands::pending_delete,
            commands::pending_delete_undo,
            commands::skipped_list,
            commands::recovered_sessions,
            commands::skipped_restore,
            commands::window_ready,
            commands::main_view_get,
            commands::main_view_set,
        ]))
        .build(tauri::generate_context!())
        .expect("error while building EchoLedger");
    // The Dock's Quit and the system's keep a running recording first (`app_life`): taught to the application delegate
    // once it exists and before the app runs, also in the smoke test, which fails without it.
    #[cfg(target_os = "macos")]
    if !app_life::mac::answer_quits_from_outside(app.handle()) {
        eprintln!("[echoledger] a quit from the Dock would not keep a running recording first");
    }
    // FIX-11: the Dock icon's menu, taught to the delegate the same way.
    #[cfg(target_os = "macos")]
    if !dock::mac::install(app.handle()) {
        eprintln!("[echoledger] the Dock icon has no menu of EchoLedger's");
    }
    // Its menu bar menu opens over another app's full-screen window (`spaces`).
    #[cfg(target_os = "macos")]
    spaces::mac::install();
    // Windows: logging out, restarting and shutting down keep a running recording first (`app_life::win`), as on a Mac.
    #[cfg(windows)]
    if !app_life::win::answer_session_end(app.handle()) {
        eprintln!("[echoledger] logging out of Windows would not keep a running recording first");
    }

    app.run(|handle, event| {
        // macOS hands an echoledger://open or echoledger://signed-in link to the running app as an opened URL (Info.plist
        // registers the scheme).
        #[cfg(target_os = "macos")]
        if let RunEvent::Opened { urls, .. } = &event {
            // Audio files opened with EchoLedger (Finder's Open With, a drop on the Dock icon) are imported (FIX-11).
            dock::opened(handle, dock::opened_files(urls));
            let links: Vec<String> = urls.iter().filter(|u| u.scheme() != "file").map(|u| u.to_string()).collect();
            actions::handle_links(handle, &links);
        }
        // A click on the Dock icon, or opening the app again from Finder, Launchpad or Spotlight, starts no second copy on
        // a Mac (the single-instance plugin hears nothing): macOS sends this copy a reopen, which opens or focuses the
        // main window as a second launch does on Windows. Its `has_visible_windows` counts the overlays (the dictation box
        // is on screen while its shortcut is bound), so it says nothing about the main window and is not asked.
        #[cfg(target_os = "macos")]
        if let RunEvent::Reopen { .. } = &event {
            actions::show_main_from_outside(handle, &[]);
        }
        // Quitting: recovery codes copied a moment ago leave the clipboard with the app.
        if let RunEvent::Exit = &event {
            secret_copy::clear_now_on_main_thread(handle);
            madad::app_ends();
            error_reports::flush();
        }
        if let RunEvent::ExitRequested { code, api, .. } = &event {
            // The last window closed (no code): EchoLedger keeps running. A Quit (app.exit) or the updater's restart exits.
            if app_life::keep_running(*code) {
                api.prevent_exit();
            }
        }
        let _ = handle;
    });
}

/// What the windows' events do (`on_window_event`).
fn on_window_event(window: &tauri::Window, event: &WindowEvent) {
    overlay::call::window_event(window, event);
    match event {
        // C9: closing the main window destroys it (the app keeps running: in the Dock and the menu bar of a Mac, the
        // notification area of Windows, see `ExitRequested`); the next open builds a new one on the same page
        // (main_view_get).
        // FIX-12: on Windows "When I close the window" decides (keep, said the first time, or quit); a Mac's red button
        // always keeps EchoLedger running.
        #[cfg(windows)]
        WindowEvent::CloseRequested { api, .. } if window.label() == lifecycle::MAIN => {
            if taskbar::main_close_requested(window.app_handle()) {
                lifecycle::main_closing(window.app_handle());
            } else {
                api.prevent_close();
            }
        }
        #[cfg(not(windows))]
        WindowEvent::CloseRequested { .. } if window.label() == lifecycle::MAIN => lifecycle::main_closing(window.app_handle()),
        // A window attached to the pill (or the pill) got another scale, its size with it: put in order again (PILL-06).
        WindowEvent::ScaleFactorChanged { .. } if window.label() == overlay::PILL || overlay::ATTACHED.contains(&window.label()) => overlay::restack_later(window.app_handle()),
        // A recording's window in front, or not: while one is, the menu bar's commands on the main window's chosen
        // recordings wait (native_menu::picked).
        WindowEvent::Focused(on) => {
            recording_window::focused(window.label(), *on);
            if *on && window.label() == lifecycle::MAIN {
                page_life::main_in_front(window);
            }
        }
        WindowEvent::Destroyed => {
            recording_window::focused(window.label(), false);
            privacy::destroyed(window.app_handle(), window.label());
            lifecycle::on_destroyed(window.app_handle(), window.label());
            // Get ready's voice note and Check my setup belong to the main window's page: they stop with that window (the
            // note's file deleted).
            if window.label() == lifecycle::MAIN {
                assist::voice_note::cancel();
                assist::setup_check::stop(None);
            }
            // Live Translate's window went, however: its capture and its keys go with it (off the main thread).
            if window.label() == translate::WINDOW {
                // Its number now, while no newer window can exist yet: a quick Start after Stop keeps its session.
                let gone = translate::window_generation();
                let app = window.app_handle().clone();
                tauri::async_runtime::spawn_blocking(move || translate::window_gone(&app, gone));
            }
        }
        // Files dropped on the main window are heard by its page, which opens the import sheet (one client and
        // language for the batch), so nothing is imported here.
        _ => {}
    }
}
