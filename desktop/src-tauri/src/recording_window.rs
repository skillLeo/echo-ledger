//! A recording in a window of its own (the row menu's "Open in new window", the desktop only). One window per recording,
//! labelled `recording-<id>`: opening one that is open brings it to the front. Its page shows what the main window's
//! recording page shows, so it is built as the main window's kind (`privacy::Kind::Main`, through `privacy::window` like
//! every window): left out of screen shares by the main window's choice, put away with it. It closes when EchoLedger
//! locks and at sign-out, so nothing of a recording stays on the screen behind a lock; at most [`MAX_OPEN`] are open.

use std::sync::Mutex;

use tauri::{AppHandle, Manager, Runtime, WebviewUrl, WebviewWindowBuilder};

use crate::error::{AppError, AppResult};

/// The labels of recordings' windows start with this; the id follows.
pub const PREFIX: &str = "recording-";
/// The most recordings open in windows of their own at once.
pub const MAX_OPEN: usize = 8;

/// The window's label for a recording's id, or none for an id that can't be one (pure): 1 to 64 letters, digits, `-`
/// and `_` (a server's id or a recording's own reference), so the label is one Tauri takes and never names a path.
pub fn label_for(id: &str) -> Option<String> {
    let fits = !id.is_empty() && id.len() <= 64 && id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_');
    fits.then(|| format!("{PREFIX}{id}"))
}

/// The recording a window shows, from its label (pure); none for any other window.
pub fn id_of(label: &str) -> Option<&str> {
    label.strip_prefix(PREFIX).filter(|id| label_for(id).is_some())
}

/// Whether a window is a recording's own (pure).
pub fn is_label(label: &str) -> bool {
    id_of(label).is_some()
}

/// The recordings' windows open now.
fn open_labels<R: Runtime>(app: &AppHandle<R>) -> Vec<String> {
    app.webview_windows().into_keys().filter(|label| is_label(label)).collect()
}

/// What opening a recording's window does (pure): bring its window to the front, refuse past [`MAX_OPEN`], or build it.
#[derive(Debug, PartialEq, Eq)]
pub enum Open {
    Front,
    Full,
    Build,
}

pub fn what_to_do(already_open: bool, open_now: usize) -> Open {
    if already_open {
        Open::Front
    } else if open_now >= MAX_OPEN {
        Open::Full
    } else {
        Open::Build
    }
}

/// Opens a recording in a window of its own, or brings its window to the front. Not while EchoLedger is locked.
#[tauri::command]
pub async fn recording_window_open(app: AppHandle, id: String) -> AppResult<()> {
    crate::commands::ensure_unlocked(&app.state::<crate::AppState>())?;
    let Some(label) = label_for(&id) else {
        return Err(AppError::msg("That recording can't open in a window of its own."));
    };
    let existing = app.get_webview_window(&label);
    match what_to_do(existing.is_some(), open_labels(&app).len()) {
        Open::Front => {
            let Some(window) = existing else { return Ok(()) };
            // On the main thread, as privacy::reconcile, so a share that starts meanwhile never falls between the question
            // and the show. A window a reason keeps off the screen stays off (privacy brings it back when the reason
            // ends); the page says why.
            let (tx, rx) = tokio::sync::oneshot::channel();
            let handle = app.clone();
            app.run_on_main_thread(move || {
                let off = crate::privacy::off_now(&handle, window.label());
                if !off {
                    let _ = window.unminimize();
                    let _ = window.show();
                    let _ = window.set_focus();
                }
                let _ = tx.send(off);
            })
            .map_err(|e| AppError::msg(format!("The window did not come to the front: {e}")))?;
            if rx.await.unwrap_or(false) {
                Err(kept_off(&app))
            } else {
                Ok(())
            }
        }
        Open::Full => Err(AppError::coded(
            "recording_windows_full",
            serde_json::json!({ "text": format!("At most {MAX_OPEN} recordings open in windows of their own. Close one first."), "max": MAX_OPEN }),
        )),
        Open::Build => {
            // On a blocking thread, as the main window's build (lifecycle::spawn_build): it waits for the main thread.
            let (handle, built) = (app.clone(), label.clone());
            tauri::async_runtime::spawn_blocking(move || build(&handle, &built)).await.map_err(|e| AppError::msg(format!("The window did not open: {e}")))??;
            // Built while a reason keeps it off the screen, privacy put it away at once (privacy::built): the page says why.
            if crate::privacy::off_now(&app, &label) {
                Err(kept_off(&app))
            } else {
                Ok(())
            }
        }
    }
}

/// Why a recording's window stays off the screen, for the page: EchoLedger's windows hidden by the person, else a
/// whole-screen share.
fn kept_off(app: &AppHandle) -> AppError {
    let hidden = app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.reasons().contains(&crate::privacy::HideReason::Person));
    away_notice(hidden)
}

/// The notice for a recording's window kept off the screen (pure): `why` is "hidden" (the person's Hide EchoLedger
/// windows) or "share" (a whole-screen share); the page words it from that.
pub fn away_notice(hidden: bool) -> AppError {
    let (why, text) = if hidden {
        ("hidden", "EchoLedger's windows are hidden. This recording's window comes back when you show them.")
    } else {
        ("share", "This recording's window stays off the screen while you share your whole screen. It comes back when the share ends.")
    };
    AppError::coded("recording_window_away", serde_json::json!({ "text": text, "why": why }))
}

fn build(app: &AppHandle, label: &str) -> AppResult<()> {
    let builder = crate::smoke::isolate(WebviewWindowBuilder::new(app, label, WebviewUrl::App("index.html".into())))
        .title("EchoLedger")
        .inner_size(960.0, 720.0)
        .min_inner_size(560.0, 420.0)
        .center()
        .focused(true);
    let window = crate::privacy::window(app, builder, label, crate::privacy::Kind::Main, |b| b)?;
    // FIX-10: no browser keys, autofill or password saving, as in the main window.
    crate::native_feel::quiet_browser(&window);
    Ok(())
}

/// The recording's window in front now, if one is (its `WindowEvent::Focused`).
static IN_FRONT: Mutex<Option<String>> = Mutex::new(None);

/// A window came to the front or left it (`lib.rs` `on_window_event`); a recording's window is remembered while it is
/// in front, and forgotten when it leaves it or closes.
pub fn focused(label: &str, on: bool) {
    let Ok(mut front) = IN_FRONT.lock() else { return };
    if on && is_label(label) {
        *front = Some(label.to_owned());
    } else if front.as_deref() == Some(label) || (on && !is_label(label)) {
        *front = None;
    }
}

/// Whether a recording's window is in front.
pub fn in_front() -> bool {
    IN_FRONT.lock().map(|front| front.is_some()).unwrap_or(false)
}

/// Whether a menu bar command works on the main window's chosen recordings (pure): the Recording menu's, and the File
/// menu's Rename, Share, Export and Print. With a recording's window in front the Mac's menu bar would run them in the
/// main window, on other recordings than the one in front, so they are left alone then (`native_menu::picked`).
pub fn works_on_the_chosen(action: &str) -> bool {
    action.starts_with("recording.")
        || matches!(action, "file.rename" | "file.share" | "file.copyLink" | "file.shareWithPeople" | "file.sendToWhatsApp" | "file.export" | "file.printTranscript")
}

/// Closes every recording's window: EchoLedger locked, or signed out.
pub fn close_all<R: Runtime>(app: &AppHandle<R>) {
    for label in open_labels(app) {
        if let Some(window) = app.get_webview_window(&label) {
            let _ = window.destroy();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_recording_s_id_makes_its_window_s_label_and_back() {
        assert_eq!(label_for("8f14e45f-ceea-467f-a0e6-1e2b3c4d5e6f").as_deref(), Some("recording-8f14e45f-ceea-467f-a0e6-1e2b3c4d5e6f"));
        assert_eq!(label_for("local_42").as_deref(), Some("recording-local_42"));
        assert_eq!(id_of("recording-local_42"), Some("local_42"));
        assert!(is_label("recording-abc"));
        for other in ["main", "assist", "recording-", "recordings-abc", "recording-../x", "recording-a b"] {
            assert!(!is_label(other), "{other}");
        }
    }

    #[test]
    fn an_id_that_can_t_be_one_makes_no_window() {
        let long = "a".repeat(65);
        for bad in ["", "../../etc", "a/b", "a b", "a:b", "ä", long.as_str(), "id\n"] {
            assert_eq!(label_for(bad), None, "{bad:?}");
        }
        assert!(label_for(&"a".repeat(64)).is_some());
    }

    #[test]
    fn an_open_recording_comes_to_the_front_and_at_most_eight_are_open() {
        assert_eq!(what_to_do(true, MAX_OPEN), Open::Front, "its own window, even with every one open");
        assert_eq!(what_to_do(false, 0), Open::Build);
        assert_eq!(what_to_do(false, MAX_OPEN - 1), Open::Build);
        assert_eq!(what_to_do(false, MAX_OPEN), Open::Full);
    }

    #[test]
    fn its_window_is_built_through_the_privacy_service_as_the_main_window_s_kind() {
        let source = include_str!("recording_window.rs");
        let build = &source[source.find("fn build(").unwrap()..];
        let build = &build[..build.find("\n}\n").unwrap()];
        assert!(build.contains("crate::privacy::window(app, builder, label, crate::privacy::Kind::Main, |b| b)"), "{build}");
        assert!(build.contains("crate::native_feel::quiet_browser(&window)"));
        assert!(!build.contains("content_protected"), "the privacy service sets its capture flag");
    }

    #[test]
    fn its_windows_close_when_echoledger_locks_and_at_sign_out() {
        let commands = include_str!("commands.rs");
        let lock = &commands[commands.find("fn emit_lock(").unwrap()..];
        let lock = &lock[..lock.find("\n}\n").unwrap()];
        assert!(lock.contains("if status.locked") && lock.contains("crate::recording_window::close_all(app)"), "{lock}");
        let unpair = &commands[commands.find("pub async fn unpair(").unwrap()..];
        let unpair = &unpair[..unpair.find("forget_whatsapp_shares").unwrap()];
        assert!(unpair.contains("crate::recording_window::close_all(&app)"), "first, before anything can stop the sign-out: {unpair}");
        // Another account signing in on top (no sign-out between): the last one's windows close once the new token is in.
        let adopt = &commands[commands.find("async fn adopt_registration(").unwrap()..];
        let adopt = &adopt[..adopt.find("\n}\n").unwrap()];
        let closed = adopt.find("crate::recording_window::close_all(app)").expect("adopt_registration closes them");
        assert!(closed > adopt.find("state.token_store.save(").unwrap() && closed < adopt.find("refresh_library_inner(app)").unwrap(), "{adopt}");
        let open = &source_of_open();
        assert!(open.contains("ensure_unlocked"), "never opened while locked");
    }

    #[test]
    fn the_window_in_front_is_followed_and_forgotten_when_it_leaves() {
        focused("recording-a", true);
        assert!(in_front());
        focused("recording-b", true);
        focused("recording-a", false);
        assert!(in_front(), "b came to the front before a's leaving was heard");
        focused("recording-b", false);
        assert!(!in_front());
        focused("recording-c", true);
        focused("main", true);
        assert!(!in_front(), "the main window in front");
        focused("main", false);
        assert!(!in_front());
    }

    #[test]
    fn opening_the_main_window_during_a_share_leaves_recordings_windows_put_away() {
        use crate::privacy::{asked_for, away, kind_for, Choice, HideReason, Kind};
        use std::collections::BTreeSet;
        let choice = Choice { hiding: crate::settings::ShareHiding::All, demo: false, in_call: true, private: true, main_hidden: true, show_pill: true, show_card: false, show_captions: false, call: None, page: false };
        let share = BTreeSet::from([HideReason::Share]);
        assert_eq!(kind_for("recording-abc"), Kind::Main, "the main window's kind");
        // The person opened the main window during the share: it comes back, the recordings' windows stay away.
        assert!(!away(Kind::Main, &share, &choice, asked_for("main", true)));
        assert!(away(Kind::Main, &share, &choice, asked_for("recording-abc", true)));
        assert!(away(Kind::Main, &share, &choice, asked_for("recording-abc", false)));
        // Shown in shares by the person's choice: no share puts either away.
        assert!(!away(Kind::Main, &share, &Choice { main_hidden: false, ..choice }, asked_for("recording-abc", false)));
        // Every place that decides "away" for a window by its label asks for that label.
        let privacy = include_str!("privacy/mod.rs");
        for (start, end, asks) in [
            ("pub fn off_now(&self", "\n    }\n", "asked_for(label, "),
            ("fn built<", "\n}\n", "privacy.off_now(&label, "),
            ("pub fn reconcile<", "\n}\n", "privacy.off_now(&label, "),
            ("async fn read_back<", "\n}\n", "asked_for("),
        ] {
            let body = &privacy[privacy.find(start).unwrap_or_else(|| panic!("{start}"))..];
            let body = &body[..body.find(end).unwrap()];
            assert!(body.contains(asks), "{start} asks for the window's own label");
            assert!(!body.contains(" away(") || body.contains("asked_for("), "{start} decides for no window without its label");
        }
        // What a window's own switch says about it is read there, for every kind of window.
        for start in ["pub async fn window_share_now<", "pub async fn call_window_share<"] {
            let body = &privacy[privacy.find(start).unwrap_or_else(|| panic!("{start}"))..];
            assert!(body[..body.find("\n}\n").unwrap()].contains("read_back(app, "), "{start} reads the window back");
        }
    }

    #[test]
    fn a_window_kept_off_the_screen_is_never_brought_to_the_front_and_the_page_hears_why() {
        let open = source_of_open();
        let front = &open[open.find("Open::Front =>").unwrap()..open.find("Open::Full =>").unwrap()];
        let asked = front.find("crate::privacy::off_now(&handle, window.label())").expect("privacy is asked first");
        assert!(front.contains("app.run_on_main_thread(") && front.contains("if !off {") && asked < front.find("window.show()").unwrap(), "{front}");
        assert!(front.contains("Err(kept_off(&app))"), "{front}");
        // A window built during the share was put away at once (privacy::built): the page hears why nothing came up.
        let build = &open[open.find("Open::Build =>").unwrap()..];
        assert!(build.contains("crate::privacy::off_now(&app, &label)") && build.contains("Err(kept_off(&app))"), "{build}");
        // keeps_off counts a window as put away; asking that before a show would leave a shown window counted as away.
        assert!(!open.contains("keeps_off"), "{open}");
        for (hidden, why) in [(true, "hidden"), (false, "share")] {
            let notice = serde_json::to_value(away_notice(hidden)).unwrap();
            assert_eq!(notice["code"], "recording_window_away");
            assert_eq!(notice["why"], why);
            assert!(notice["message"].as_str().unwrap().contains("comes back"), "{notice}");
        }
    }

    #[test]
    fn the_main_window_s_hide_choice_holds_while_a_recording_s_window_is_open() {
        use crate::privacy::{own_ends, share::Pinned};
        // The main window closes with a recording's window still open: the choice that window follows holds.
        assert!(!own_ends(Pinned::Main, "main", ["main", "recording-a", "pill"]));
        assert!(!own_ends(Pinned::Main, "recording-a", ["recording-a", "recording-b"]));
        assert!(!own_ends(Pinned::Main, "recording-a", ["main", "recording-a"]));
        // It ends with the last of them, whichever that is.
        assert!(own_ends(Pinned::Main, "recording-a", ["recording-a", "pill"]));
        assert!(own_ends(Pinned::Main, "main", ["main"]));
        assert!(own_ends(Pinned::Main, "main", Vec::<&str>::new()));
        // The other windows' choices end with their own window, as before.
        assert!(own_ends(Pinned::Pill, "pill", ["pill", "recording-a", "main"]));
        assert!(own_ends(Pinned::Captions, "overlay", ["main"]));
        // privacy::destroyed asks it, and a recording's window counts as the main window's.
        let privacy = include_str!("privacy/mod.rs");
        let destroyed = &privacy[privacy.find("pub fn destroyed<").unwrap()..];
        let destroyed = &destroyed[..destroyed.find("\n}\n").unwrap()];
        assert!(destroyed.contains("own_ends(which, label, open.keys().map(String::as_str))"), "{destroyed}");
        assert!(destroyed.contains("is_label(label).then_some(share::Pinned::Main)"), "{destroyed}");
    }

    #[test]
    fn only_the_commands_on_the_main_window_s_chosen_recordings_wait_while_a_recording_s_window_is_in_front() {
        for action in ["recording.moveToTrash", "recording.deleteNow", "recording.pin", "recording.playPause", "file.rename", "file.copyLink", "file.export", "file.printTranscript"] {
            assert!(works_on_the_chosen(action), "{action}");
        }
        for action in ["file.newRecording", "file.importAudio", "file.newProject", "file.closeWindow", "go.library", "view.zoomIn", "app.settings", "live.stopRecording"] {
            assert!(!works_on_the_chosen(action), "{action}");
        }
    }

    #[test]
    fn the_menu_bar_leaves_them_alone_while_a_recording_s_window_is_in_front() {
        let menu = include_str!("native_menu.rs");
        let picked = &menu[menu.find("pub async fn picked(app: &AppHandle, id: &str)").unwrap()..];
        let picked = &picked[..picked.find("\n}\n").unwrap()];
        let core = picked.find("Route::Core =>").unwrap();
        let wait = picked.find("crate::recording_window::in_front() && crate::recording_window::works_on_the_chosen(&pick.action)").unwrap();
        assert!(wait > core && wait < picked.find("crate::lifecycle::emit(").unwrap(), "after the core's own, before the main window hears it");
        let lib = include_str!("lib.rs");
        // Whatever else a window that comes to the front has to do, this is the first thing in that arm.
        let focused = lib.split_once("WindowEvent::Focused(on) =>").unwrap().1.trim_start_matches([' ', '{', '\r', '\n']);
        assert!(focused.starts_with("recording_window::focused(window.label(), *on)"), "{}", &focused[..80]);
        assert!(lib.contains("recording_window::focused(window.label(), false);"), "a closed window is forgotten");
    }

    fn source_of_open() -> String {
        let source = include_str!("recording_window.rs");
        let open = &source[source.find("pub async fn recording_window_open(").unwrap()..];
        open[..open.find("\n}\n").unwrap()].to_string()
    }
}
