//! How a refused start reaches the person (Phase 1B). The app usually sits in the menu bar or tray with its main window
//! closed, and a closed window is destroyed (C9), so an `app:error` sent then is heard by nobody. What was refused must
//! still say why: a shortcut or a menu click opens the window with the reason in it, and a meeting that cannot be recorded
//! gets a system notification, because nobody pressed anything and a window must not jump in front of the call. Record on
//! the "Record?" prompt is a press in the middle of a call: the window comes, and a notification where it can't.

use std::sync::Mutex;
use std::time::{Duration, Instant};

use tauri::{AppHandle, Emitter, Manager};

use crate::error::AppError;
use crate::lifecycle::MAIN;
use crate::shortcuts::Action;

/// Who is waiting to hear about it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Asked {
    /// The person pressed something that starts a recording: the answer and the way to fix it come to the front.
    Start,
    /// The person pressed something else, or nothing was left to save: a notification is enough.
    Other,
    /// Auto mode: a meeting is on screen and nobody pressed anything.
    Meeting,
    /// Something else on screen said it already, or nobody needs telling: only a page that is open adds its toast.
    PageOnly,
}

/// How it reaches them.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Route {
    Toast,
    OpenMain,
    Notification,
}

/// A window the person is looking at can say it itself; one that is closed or behind others cannot.
pub fn route(main_focused: bool, asked: Asked) -> Route {
    match asked {
        Asked::PageOnly => Route::Toast,
        _ if main_focused => Route::Toast,
        Asked::Start => Route::OpenMain,
        Asked::Other | Asked::Meeting => Route::Notification,
    }
}

/// A shortcut's failure. A dictation that could not start said why in its own box; captions turned on while idle start a
/// recording, and while recording they are only captions.
pub fn asked_by_shortcut(action: Action, pressed: bool, recording: bool) -> Asked {
    match action {
        Action::Dictation if pressed => Asked::PageOnly,
        Action::ToggleSaving | Action::RecordNow | Action::VoiceNote | Action::ToggleCaptions if !recording => Asked::Start,
        _ => Asked::Other,
    }
}

/// A tray or menu-bar item's failure.
pub fn asked_by_menu(item: &str, recording: bool) -> Asked {
    match item {
        "record" | crate::tray::RECORD_OFFERED_ID | "captions" | "voice_note" | "mic_note" if !recording => Asked::Start,
        _ => Asked::Other,
    }
}

/// An automatic start's failure. A computer nobody is signed in to has auto mode on by default and knows it is signed
/// out: telling it at every meeting would be nagging.
pub fn asked_by_meeting(error: &AppError) -> Asked {
    if matches!(error, AppError::NotPaired) { Asked::PageOnly } else { Asked::Meeting }
}

/// Says `message` the way `asked` calls for. A notification goes through its category (Phase 1C): a meeting that is not
/// being recorded is Call capture & readiness, which the quiet hours never hold back; the rest is Recording.
pub fn say(app: &AppHandle, message: &str, asked: Asked) {
    // A call that waits for its yes is not refused: the call window is there with its question, and no other window comes.
    if crate::said_yes::gate::says_it(message) {
        return;
    }
    if asked != Asked::Start && said_already(SAID.lock().unwrap_or_else(|p| p.into_inner()).as_ref(), message, Instant::now()) {
        return;
    }
    let focused = app.get_webview_window(MAIN).is_some_and(|window| window.is_focused().unwrap_or(false));
    match route(focused, asked) {
        Route::Toast => {
            let _ = app.emit("app:error", message);
        }
        Route::OpenMain => open_main_with(app, message),
        Route::Notification => {
            use crate::notifications::{Category, allowed, local_minutes, show};
            // A window behind others has it too, for when the person comes back to it.
            let _ = app.emit("app:error", message);
            let category = if asked == Asked::Meeting { Category::CallCapture } else { Category::Recording };
            let Some(settings) = app.try_state::<crate::AppState>().map(|s| s.settings()) else { return };
            if allowed(&settings, category, local_minutes()) && !show(app, &settings, category, "EchoLedger", message) {
                open_main_with(app, message);
            }
        }
    }
}

/// How long the main window may take to come to the front before a notification says it too ([`say_in_front`]).
const IN_FRONT_WITHIN: Duration = Duration::from_secs(3);

/// Auto mode tries a call by itself again after a refused Record, about 3 s and 8 s later (`detect`, the watchdog): the
/// same reason from those tries is not said once more for this long.
const SAID_FOR: Duration = Duration::from_secs(15);

/// The reason [`say_in_front`] said last, and when.
static SAID: Mutex<Option<(String, Instant)>> = Mutex::new(None);

/// Whether `message` is what [`say_in_front`] said just now (pure).
fn said_already(said: Option<&(String, Instant)>, message: &str, now: Instant) -> bool {
    said.is_some_and(|(text, at)| text == message && now.saturating_duration_since(*at) < SAID_FOR)
}

/// Says why a call the person asked to record is not recorded, so that they see it during the call: the main window comes
/// to the front with the reason, as after a shortcut ([`Asked::Start`]), built when it was closed. Where it can't come (a
/// call in full screen, a system that keeps the app in use in front, EchoLedger's windows kept off), a notification says
/// the same.
pub fn say_in_front(app: &AppHandle, message: &str) {
    if crate::said_yes::gate::says_it(message) {
        return;
    }
    *SAID.lock().unwrap_or_else(|p| p.into_inner()) = Some((message.to_string(), Instant::now()));
    say(app, message, Asked::Start);
    let (app, message) = (app.clone(), message.to_string());
    tauri::async_runtime::spawn(async move {
        if comes_in_front(|| in_front(&app), IN_FRONT_WITHIN, Duration::from_millis(250)).await {
            return;
        }
        let sent = crate::notifications::send(&app, crate::notifications::Category::CallCapture, "EchoLedger", &crate::words::tr(&message));
        // Full storage: a click on it opens Free up space, as after a call auto mode could not record.
        if sent && crate::storage::recording_blocked(crate::storage::current(&app).as_ref()) {
            crate::storage::note_notified(&app);
        }
    });
}

/// Whether `in_front` says yes within `limit`, asked every `every`.
async fn comes_in_front(in_front: impl Fn() -> bool, limit: Duration, every: Duration) -> bool {
    let since = Instant::now();
    loop {
        if in_front() {
            return true;
        }
        if since.elapsed() >= limit {
            return false;
        }
        tokio::time::sleep(every).await;
    }
}

/// Whether the person has the main window before them: it has the focus, and on a Mac its Space is the one in view (a call
/// in full screen is a Space of its own, and macOS may be set not to leave it for a window).
fn in_front(app: &AppHandle) -> bool {
    let Some(window) = app.get_webview_window(MAIN) else { return false };
    #[cfg(target_os = "macos")]
    if !crate::overlay::macos::on_space_in_view(&window) {
        return false;
    }
    window.is_focused().unwrap_or(false)
}

/// `lifecycle::emit` keeps the event until the page of a window still being built listens.
fn open_main_with(app: &AppHandle, message: &str) {
    // Not an open the person asked for: "Hide EchoLedger windows" and a whole-screen share keep it off.
    crate::lifecycle::show_main_quietly(app);
    crate::lifecycle::emit(app, MAIN, "app:error", message);
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn with_the_window_closed_a_refusal_still_reaches_the_person() {
        assert_eq!(route(false, Asked::Start), Route::OpenMain, "a shortcut or the menu opens the window with the reason in it");
        assert_eq!(route(false, Asked::Meeting), Route::Notification, "no window jumps in front of a call");
        assert_eq!(route(false, Asked::Other), Route::Notification);
    }

    #[test]
    fn a_window_in_front_says_it_itself() {
        assert_eq!(route(true, Asked::Start), Route::Toast);
        assert_eq!(route(true, Asked::Meeting), Route::Toast);
        assert_eq!(route(true, Asked::Other), Route::Toast);
    }

    #[test]
    fn what_something_else_said_is_not_said_twice() {
        assert_eq!(route(false, Asked::PageOnly), Route::Toast);
        assert_eq!(route(true, Asked::PageOnly), Route::Toast);
    }

    #[test]
    fn a_shortcut_that_starts_a_recording_gets_the_window() {
        for action in [Action::ToggleSaving, Action::VoiceNote, Action::ToggleCaptions] {
            assert_eq!(asked_by_shortcut(action, true, false), Asked::Start, "{action:?} while idle");
            assert_eq!(asked_by_shortcut(action, true, true), Asked::Other, "{action:?} during a recording");
        }
        assert_eq!(asked_by_shortcut(Action::Mark, true, false), Asked::Other, "nothing to mark is no reason to open a window");
        assert_eq!(asked_by_shortcut(Action::CopyLast2Min, true, false), Asked::Other);
    }

    #[test]
    fn dictation_says_why_in_its_own_box_and_its_end_does_not() {
        assert_eq!(asked_by_shortcut(Action::Dictation, true, false), Asked::PageOnly);
        assert_eq!(asked_by_shortcut(Action::Dictation, false, false), Asked::Other, "the box has gone when the text cannot be typed");
    }

    #[test]
    fn a_menu_item_that_starts_a_recording_gets_the_window() {
        for item in ["record", "captions", "voice_note", "mic_note"] {
            assert_eq!(asked_by_menu(item, false), Asked::Start, "{item} while idle");
            assert_eq!(asked_by_menu(item, true), Asked::Other, "{item} during a recording");
        }
        assert_eq!(asked_by_menu("pause", false), Asked::Other);
        assert_eq!(asked_by_menu("auto", false), Asked::Other);
    }

    #[tokio::test]
    async fn the_main_window_has_a_moment_to_come_to_the_front_before_a_notification_says_it_too() {
        let (limit, every) = (Duration::from_secs(60), Duration::from_millis(2));
        assert!(comes_in_front(|| true, limit, every).await, "in front already");
        let asked = std::cell::Cell::new(0);
        let third_time = || {
            asked.set(asked.get() + 1);
            asked.get() == 3
        };
        assert!(comes_in_front(third_time, limit, every).await, "built, then shown");
        assert!(!comes_in_front(|| false, Duration::from_millis(20), every).await, "a call in full screen: never");
        let code = include_str!("refusal.rs");
        let front = &code[code.find("pub fn say_in_front(").unwrap()..];
        let front = &front[..front.find("\n}\n").unwrap()];
        let window = front.find("say(app, message, Asked::Start);").expect("the main window, as after a shortcut");
        let notice = front.find("crate::notifications::Category::CallCapture, \"EchoLedger\", &crate::words::tr(&message)").expect("the same words");
        assert!(window < notice, "{front}");
    }

    #[test]
    fn the_tries_after_a_refused_record_do_not_say_the_same_reason_again() {
        let at = Instant::now();
        let said = Some(("The storage is full.".to_string(), at));
        let later = |s: u64| at + Duration::from_secs(s);
        assert!(said_already(said.as_ref(), "The storage is full.", later(4)), "auto mode's own try");
        assert!(said_already(said.as_ref(), "The storage is full.", later(9)), "the watchdog's");
        assert!(!said_already(said.as_ref(), "The microphone is off.", later(4)), "another reason is news");
        assert!(!said_already(said.as_ref(), "The storage is full.", later(60)), "a later call's");
        assert!(!said_already(None, "The storage is full.", at));
        // Said in the window's language too when nobody is signed in: the prompt shows on such a computer.
        assert!(crate::words::known().contains(&AppError::NotPaired.to_string()));
    }

    #[test]
    fn a_meeting_is_told_unless_this_computer_is_signed_out() {
        assert_eq!(asked_by_meeting(&AppError::Message("The microphone and system audio are both off.".into())), Asked::Meeting);
        assert_eq!(asked_by_meeting(&AppError::NotPaired), Asked::PageOnly, "auto mode is on by default: no notification at every meeting");
    }
}
