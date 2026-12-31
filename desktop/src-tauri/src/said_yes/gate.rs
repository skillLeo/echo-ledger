//! The gate before the sound of a call (flag `md_window`): [`before_start`] stands in the one place where every start of a call
//! ends, whoever asked for it, and lets none through without the yes of the call window. A start that waits is no error and no
//! success ([`AppError::WaitsForYes`]): the window comes with its question and says it, nothing else does.
//!
//! The yes reaches the start with [`AGREED`], as `start_log::by` says who asked for it: only the start [`begin`] waits for has
//! it. A task set going beside it has none, so what is forgotten here asks once more instead of taking sound.

use std::sync::{Arc, LazyLock, Mutex, MutexGuard};

use chrono::{Local, TimeZone};
use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Emitter, Manager, WebviewWindow};

use super::held::{Held, Start, Wants};
use super::{Kind, Question, Yes};
use crate::error::{AppError, AppResult};
use crate::overlay::call::CALL;
use crate::start_log::StartedBy;

/// What the call window draws of it ([`Shown`]), whenever it changed.
const EVENT: &str = "call:yes";

static HELD: LazyLock<Mutex<Held>> = LazyLock::new(Mutex::default);

tokio::task_local! {
    static AGREED: Arc<Yes>;
}

/// The yes the start that runs here has.
fn agreed() -> Option<Arc<Yes>> {
    AGREED.try_with(Arc::clone).ok()
}

fn held() -> MutexGuard<'static, Held> {
    HELD.lock().unwrap_or_else(|p| p.into_inner())
}

/// Somebody pressed something for this start. The app's own starts open the window once for a call, a press every time.
fn by_person(by: StartedBy, auto: bool) -> bool {
    match by {
        StartedBy::Auto | StartedBy::Backup => false,
        // `auto` alone does not say it: Record on the chip starts as the app's own starts do.
        StartedBy::Unnamed => !auto,
        // Nobody pressed it, but the call recorded with everybody's yes a moment ago: the question comes back at once.
        StartedBy::CalledOff => true,
        StartedBy::Press | StartedBy::Menu | StartedBy::Shortcut | StartedBy::JumpList | StartedBy::Chip | StartedBy::LiveAssist => true,
    }
}

/// Before a call's sound is taken, and before anything that is running makes room for it. An error: nothing starts, the window
/// is open with its question.
pub fn before_start(app: &AppHandle, source_app: &str, auto: bool, captions: bool) -> AppResult<()> {
    let window_on = crate::overlay::call::switched_on();
    let yes = agreed();
    if held().may_start(window_on, Kind::Recording, yes.as_deref()) {
        return Ok(());
    }
    // A start whose yes stopped counting on its way asks nothing new: somebody said no, and the window shows it.
    if yes.is_none() {
        let state = app.state::<crate::AppState>();
        let finds_calls = crate::call_rules::Policy::of(&state).auto_mode(&state.settings());
        let project = state.record_into.lock().unwrap_or_else(|p| p.into_inner()).clone();
        let opens = {
            let mut held = held();
            held.finds_calls(finds_calls);
            let opens = held.ask(source_app, Kind::Recording, by_person(crate::start_log::current(), auto), auto, Wants { captions, project });
            if crate::start_log::current() == StartedBy::CalledOff {
                crate::app_life::goes_on::waits(held.round());
            }
            opens
        };
        if opens {
            crate::overlay::call::ask_for_it();
        }
        tell(app);
    }
    Err(AppError::WaitsForYes)
}

/// Whether the start that runs here may still take sound. Not once somebody said no, or the call is over or another one. Asked again
/// and again while the computer opens its sound, as that may take minutes, and right before anything is written. With the call window
/// off there is no yes that could go.
pub fn still_agreed() -> bool {
    agreed().is_none_or(|yes| held().still(&yes))
}

/// Whether the call that begins here was started by hand, as is also the next part of one that was (`app_life::goes_on`). Not
/// with Record on its question, nor by the app itself, also where `auto` no longer says it: after the yes the app follows a
/// start only while it is known which call it is of.
pub fn pressed_by_hand(auto: bool) -> bool {
    !auto && agreed().is_none_or(|yes| yes.by_hand)
}

/// The capture of `recording` runs. False when its yes no longer counts (somebody said no while it started, or the call is
/// over): the caller stops and deletes it.
pub fn began(app: &AppHandle, recording: &str) -> bool {
    let Some(yes) = agreed() else {
        crate::app_life::goes_on::began(app, recording, None);
        return true;
    };
    if !held().began(recording, &yes) {
        return false;
    }
    crate::app_life::goes_on::began(app, recording, Some(yes.round()));
    let state = app.state::<crate::AppState>();
    // The person asked for this one, as with Record on the chip: no call rule deletes it, and it still ends with its call.
    crate::recovery::mark_by_hand(&crate::net::sync::paths::recordings(&state.data_dir).join(recording));
    state.chip_recording.set(recording, ());
    // What was pressed and when, at 0:00. It never says that anybody agreed.
    if let Err(e) = state.capture.mark(Some(in_language(&MARK, &crate::words::language())), Some(&pressed(yes.to_keep()))) {
        eprintln!("[echoledger] marking the yes a recording began with: {e}");
    }
    tell(app);
    true
}

/// `yes.mark` of tokens/words/call.json, in the languages of the call window.
const MARK: [(&str, &str); 3] =
    [("en", "You pressed “Everybody said yes”"), ("ar", "ضغطتَ «وافق الجميع»"), ("ur", "آپ نے ”سب نے ہاں کہا“ دبایا")];

/// `yes.stopped.recording`, for a no whose call is over: its window has no step any more that could say it.
const DELETED: [(&str, &str); 3] = [
    ("en", "Someone said no. What was recorded of this call is deleted."),
    ("ar", "رفض أحدهم. حُذِف ما سُجِّل من هذه المكالمة."),
    ("ur", "کسی نے منع کیا۔ اس کال کی جو ریکارڈنگ ہوئی تھی، وہ حذف کر دی گئی ہے۔"),
];

fn in_language(words: &[(&str, &'static str); 3], language: &str) -> &'static str {
    words.iter().find(|(of, _)| *of == language).unwrap_or(&words[0]).1
}

/// "record_and_translate 2026-12-28 16:20:05": each question that was answered, and when.
fn pressed(answers: &[(Question, u64)]) -> String {
    let at = |ms: u64| Local.timestamp_millis_opt(ms as i64).single().map(|at| at.format("%Y-%m-%d %H:%M:%S").to_string()).unwrap_or_default();
    let name = |question: Question| serde_json::to_value(question).ok().and_then(|name| name.as_str().map(str::to_owned)).unwrap_or_default();
    answers.iter().map(|(question, ms)| format!("{} {}", name(*question), at(*ms))).collect::<Vec<_>>().join(", ")
}

/// Everybody said yes: the call starts, as the start that waited wanted it.
async fn begin(app: &AppHandle, start: Start) {
    let Start { source, by_itself, wants, yes } = start;
    let by_itself = by_itself && crate::detect::knows_which(app);
    let state = app.state::<crate::AppState>();
    if wants.project.is_some() {
        *state.record_into.lock().unwrap_or_else(|p| p.into_inner()) = wants.project;
    }
    let yes = Arc::new(yes);
    let work = crate::actions::start_call_recording_with(app, &source, by_itself, wants.captions);
    let started = crate::start_log::by(StartedBy::Press, AGREED.scope(yes.clone(), work)).await;
    state.record_into.lock().unwrap_or_else(|p| p.into_inner()).take();
    let why = started.err().map(|e| e.to_string());
    if let Some(why) = &why {
        eprintln!("[echoledger] a call everybody said yes to did not start: {why}");
    }
    // The start is through, so nothing else has the yes.
    let failed = {
        let mut held = held();
        held.start_ended(Arc::try_unwrap(yes).ok(), why);
        held.why().is_some()
    };
    // The window was closed meanwhile: it comes back with the reason, or the call would go on unrecorded and nobody would know.
    if failed && !crate::overlay::call::stands() {
        crate::overlay::call::ask_for_it();
    }
}

/// What a start answers to a window of the app that asked for it: one that waits for its yes is no error there, as the call
/// window came with the question.
pub fn asked(started: AppResult<()>) -> AppResult<()> {
    match started {
        Err(AppError::WaitsForYes) => Ok(()),
        started => started,
    }
}

/// A recording is over, whatever ended it.
pub fn recording_over(app: &AppHandle) {
    held().recording_over();
    tell(app);
}

/// Whether the recording that runs began with a yes of the call window, and nobody said no to it since.
pub fn runs() -> bool {
    held().given().is_some()
}

/// The app saw that a call is over: the next one is asked for.
pub fn call_over(app: &AppHandle, source_app: &str) {
    held().call_over(source_app);
    tell(app);
}

/// Neither the call window nor its small bar stands any more.
pub fn window_closed() {
    held().window_closed();
}

/// Somebody signed out: nothing of their call stays.
pub fn forget() {
    held().forget();
}

/// Whether somebody said no to `recording`, so it goes also when it is over already.
pub fn goes(recording: &str) -> bool {
    held().goes(recording)
}

/// [`goes`], asked once where it is decided what becomes of a recording that is over. A no after it finds nothing to delete.
pub fn decided(recording: &str) -> bool {
    held().decided(recording)
}

/// What is said outside the call window when `recording` was stopped and deleted. None: somebody said no, and the window says
/// it, or whoever said it has signed out. `by_rule`: the words for a recording that no answer of a person stopped, but a rule.
pub fn deleted_notice(recording: &str, by_rule: &'static str) -> Option<&'static str> {
    notice(&mut held(), recording, by_rule, &crate::words::language())
}

fn notice(held: &mut Held, recording: &str, by_rule: &'static str, language: &str) -> Option<&'static str> {
    if held.must_tell(recording) {
        return Some(in_language(&DELETED, language));
    }
    (!held.stopped(recording) && !held.goes(recording)).then_some(by_rule)
}

/// Whether `message` is only that a start waits: the window that came with the question says it.
pub fn says_it(message: &str) -> bool {
    message == AppError::WaitsForYes.to_string()
}

/// What the person pressed in the call window: `{"yes": "record_and_translate"}`, `"no"`, `"again"`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Press {
    Yes(Question),
    No,
    Again,
}

/// What the window draws: the step before a call, or the sign during one, or neither.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Shown {
    pub step: Option<ShownStep>,
    pub given: Option<ShownGiven>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ShownStep {
    pub kind: Kind,
    pub answers: Vec<ShownAnswer>,
    pub refused: bool,
    /// It was recorded for a while, and that recording is deleted: "nothing was heard" would not be true.
    pub stopped: bool,
    /// Only a no counts now: the start after the yes is under way, or the recording a no stopped is being finished.
    pub starting: bool,
    /// Why the start after the yes did not begin, in the app's English words.
    pub why: Option<String>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct ShownAnswer {
    pub question: Question,
    pub yes: bool,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ShownGiven {
    pub kind: Kind,
    pub pressed_at: u64,
}

impl Shown {
    fn of(held: &mut Held) -> Self {
        let (stopped, starting, why) = (held.after_a_stop(), held.starting() || held.ending(), held.why().map(str::to_owned));
        let given = held.given().map(|given| ShownGiven { kind: given.kind, pressed_at: given.pressed_at });
        let step = held.step().map(|step| ShownStep {
            kind: step.kind(),
            answers: step.answers().iter().map(|(question, at)| ShownAnswer { question: *question, yes: at.is_some() }).collect(),
            refused: step.refused(),
            stopped,
            starting,
            why,
        });
        Self { step, given }
    }
}

fn tell(app: &AppHandle) {
    let shown = Shown::of(&mut held());
    let _ = app.emit_to(CALL, EVENT, shown);
}

/// The call window's step: how it stands, after `press` when something was pressed. The core starts the call, or stops it.
#[tauri::command]
pub async fn call_yes(window: WebviewWindow, press: Option<Press>) -> AppResult<Shown> {
    if window.label() != CALL {
        return Err(AppError::msg("Only the call window can do that."));
    }
    let app = window.app_handle();
    match press {
        None => {}
        Some(Press::Yes(question)) => {
            let start = held().yes(question, chrono::Utc::now().timestamp_millis().unsigned_abs());
            tell(app);
            if let Some(start) = start {
                begin(app, start).await;
            }
        }
        Some(Press::No) => {
            let runs = held().no();
            tell(app);
            if let Some(recording) = runs {
                crate::actions::stop_for_contact_rule(app, recording).await;
            }
        }
        Some(Press::Again) => held().ask_again(),
    }
    if press.is_some() {
        tell(app);
    }
    Ok(Shown::of(&mut held()))
}

/// For the tests of a recording: `does` runs as the start of a call that everybody said yes to.
#[cfg(test)]
pub fn with_a_yes<T>(does: impl FnOnce() -> T) -> T {
    let start = {
        let mut held = held();
        held.forget();
        held.ask("zoom", Kind::Recording, true, false, Wants { captions: false, project: None });
        held.yes(Question::RecordAndTranslate, 1).unwrap()
    };
    AGREED.sync_scope(Arc::new(start.yes), does)
}

/// "Someone said no", pressed in the call window.
#[cfg(test)]
pub fn says_no() {
    held().no();
}

#[cfg(test)]
mod tests {
    use super::*;

    const EVERY_START: [StartedBy; 10] = [
        StartedBy::Press,
        StartedBy::Menu,
        StartedBy::Shortcut,
        StartedBy::JumpList,
        StartedBy::Chip,
        StartedBy::Auto,
        StartedBy::Backup,
        StartedBy::LiveAssist,
        StartedBy::CalledOff,
        StartedBy::Unnamed,
    ];
    const NO_WANTS: Wants = Wants { captions: true, project: None };

    #[test]
    fn whoever_starts_a_call_none_begins_without_a_yes() {
        for by in EVERY_START {
            // A start that is added later needs its answer here too: who opens the window, and how often.
            let auto = match by {
                StartedBy::Auto | StartedBy::Backup | StartedBy::Chip => true,
                StartedBy::Press | StartedBy::Menu | StartedBy::Shortcut | StartedBy::JumpList | StartedBy::LiveAssist | StartedBy::CalledOff | StartedBy::Unnamed => false,
            };
            let mut held = Held::default();
            assert!(!held.may_start(true, Kind::Recording, None), "{by:?}");
            assert!(held.ask("zoom", Kind::Recording, by_person(by, auto), auto, NO_WANTS), "{by:?} opens the window");
            assert!(!held.may_start(true, Kind::Recording, None), "{by:?}: asking is no yes");
            let start = held.yes(Question::RecordAndTranslate, 1).unwrap();
            assert!(held.may_start(true, Kind::Recording, Some(&start.yes)), "{by:?}");
            assert_eq!(start.by_itself, auto, "{by:?}: what the app follows ends by itself");
            assert!(held.may_start(false, Kind::Recording, None), "{by:?}: with the window off as always");
        }
    }

    #[test]
    fn the_app_s_own_starts_open_the_window_once_and_a_press_every_time() {
        for by in EVERY_START {
            let auto = matches!(by, StartedBy::Auto | StartedBy::Backup);
            let mut held = Held::default();
            assert!(held.ask("zoom", Kind::Recording, by_person(by, auto), auto, NO_WANTS));
            assert_eq!(held.ask("zoom", Kind::Recording, by_person(by, auto), auto, NO_WANTS), !auto, "{by:?}");
        }
        assert!(!by_person(StartedBy::Unnamed, true), "nothing named it, and it started by itself");
    }

    #[test]
    fn only_a_start_by_hand_counts_as_one_and_its_yes_keeps_that() {
        assert!(pressed_by_hand(false) && !pressed_by_hand(true), "with the window off `auto` says it");
        // After the yes the start that waited says it, also where the app doesn't follow its call any more (`begin`).
        let after_the_yes = |held: &mut Held, auto: bool| {
            let yes = held.yes(Question::RecordAndTranslate, 1).unwrap().yes;
            AGREED.sync_scope(Arc::new(yes), || pressed_by_hand(auto))
        };
        for by in EVERY_START {
            let auto = matches!(by, StartedBy::Auto | StartedBy::Backup | StartedBy::Chip);
            for follows in [false, true] {
                let mut held = Held::default();
                held.ask("other", Kind::Recording, by_person(by, auto), auto, NO_WANTS);
                assert_eq!(after_the_yes(&mut held, follows), !auto && !follows, "{by:?}, followed: {follows}");
            }
        }
        // Asked for twice, by hand and with Record on its question: the last one says it.
        for by_hand_last in [false, true] {
            let mut held = Held::default();
            for auto in [by_hand_last, !by_hand_last] {
                held.ask("other", Kind::Recording, true, auto, NO_WANTS);
            }
            assert_eq!(after_the_yes(&mut held, false), by_hand_last);
        }
        // One that did not begin keeps it for the next press.
        let mut held = Held::default();
        held.ask("other", Kind::Recording, true, false, NO_WANTS);
        let start = held.yes(Question::RecordAndTranslate, 1).unwrap();
        held.start_ended(Some(start.yes), Some("no microphone".into()));
        assert!(after_the_yes(&mut held, false));
    }

    #[tokio::test]
    async fn only_the_start_that_was_agreed_to_has_the_yes() {
        let mut held = Held::default();
        held.ask("zoom", Kind::Recording, true, false, NO_WANTS);
        let yes = Arc::new(held.yes(Question::RecordAndTranslate, 1).unwrap().yes);
        assert_eq!(agreed(), None);
        AGREED
            .scope(yes.clone(), async {
                assert_eq!(agreed().as_ref(), Some(&yes));
                assert_eq!(tokio::spawn(async { agreed().is_some() }).await.ok(), Some(false), "a task beside it asks for itself");
            })
            .await;
        assert_eq!(agreed(), None);
        assert!(Arc::try_unwrap(yes).is_ok(), "it comes back from the start, for one that failed");
    }

    #[test]
    fn a_recording_that_went_after_a_no_is_told_once_and_never_as_a_contacts_rule() {
        let ran = || {
            let mut held = Held::default();
            held.ask("zoom", Kind::Recording, true, false, NO_WANTS);
            let start = held.yes(Question::RecordAndTranslate, 1).unwrap();
            assert!(held.began("rec-1", &start.yes));
            held.start_ended(Some(start.yes), None);
            held
        };
        let mut held = ran();
        assert_eq!(notice(&mut held, "rec-1", crate::call_rules::STOPPED_TEXT, "en"), Some(crate::call_rules::STOPPED_TEXT), "nobody said no: a rule stopped it");
        held.no();
        assert_eq!(notice(&mut held, "rec-1", crate::call_rules::STOPPED_TEXT, "en"), None, "the window says it");

        let mut held = ran();
        held.call_over("zoom");
        held.no();
        assert_eq!(notice(&mut held, "rec-1", crate::call_rules::STOPPED_TEXT, "en"), Some(DELETED[0].1), "the call is over, so no window does");
        assert_eq!(notice(&mut held, "rec-1", crate::call_rules::STOPPED_TEXT, "en"), None, "once");

        let mut held = ran();
        held.no();
        held.forget();
        assert_eq!(notice(&mut held, "rec-1", crate::call_rules::STOPPED_TEXT, "en"), None, "signed out: no word of a rule that there was not");
    }

    #[test]
    fn the_window_is_told_what_was_pressed_and_never_more() {
        let mut held = Held::default();
        let json = |held: &mut Held| serde_json::to_value(Shown::of(held)).unwrap();
        assert_eq!(json(&mut held), serde_json::json!({ "step": null, "given": null }));
        held.ask("zoom", Kind::Recording, true, false, NO_WANTS);
        let step = |yes: bool, refused: bool, stopped: bool, why: Option<&str>| {
            serde_json::json!({ "step": { "kind": "recording", "answers": [{ "question": "record_and_translate", "yes": yes }], "refused": refused, "stopped": stopped, "starting": false, "why": why }, "given": null })
        };
        assert_eq!(json(&mut held), step(false, false, false, None));
        let start = held.yes(Question::RecordAndTranslate, 7).unwrap();
        assert_eq!(json(&mut held)["step"]["starting"], true, "pressed, and nothing has begun yet");
        held.start_ended(Some(start.yes), Some("no microphone".into()));
        assert_eq!(json(&mut held), step(true, false, false, Some("no microphone")));
        let start = held.yes(Question::RecordAndTranslate, 8).unwrap();
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        assert_eq!(json(&mut held), serde_json::json!({ "step": null, "given": { "kind": "recording", "pressedAt": 7 } }));
        held.no();
        let mut ends = step(false, true, true, None);
        ends["step"]["starting"] = true.into();
        assert_eq!(json(&mut held), ends, "at once, while that recording is being finished");
        held.recording_over();
        assert_eq!(json(&mut held), step(false, true, true, None));
        for (sent, press) in [
            (serde_json::json!({ "yes": "record_and_translate" }), Press::Yes(Question::RecordAndTranslate)),
            (serde_json::json!("no"), Press::No),
            (serde_json::json!("again"), Press::Again),
        ] {
            assert_eq!(serde_json::from_value::<Press>(sent).unwrap(), press);
        }
    }

    #[test]
    fn a_recording_keeps_what_was_pressed_and_when_in_words_that_fit() {
        let words: serde_json::Value = serde_json::from_str(include_str!("../../../../tokens/words/call.json")).unwrap();
        for (key, ours) in [("yes.mark", MARK), ("yes.stopped.recording", DELETED)] {
            for (language, text) in ours {
                assert_eq!(words["words"][key][language], text, "{language}");
                assert_eq!(in_language(&ours, language), text);
            }
            assert_eq!(in_language(&ours, "fr"), ours[0].1);
        }
        assert!(MARK.iter().all(|(_, text)| text.chars().count() <= 40), "a mark keeps 40 letters");
        let at = Local.with_ymd_and_hms(2026, 12, 28, 16, 20, 5).unwrap().timestamp_millis() as u64;
        assert_eq!(pressed(&[(Question::RecordAndTranslate, at)]), "record_and_translate 2026-12-28 16:20:05");
        let two = pressed(&[(Question::Record, at), (Question::Translate, at + 3_000)]);
        assert_eq!(two, "record 2026-12-28 16:20:05, translate 2026-12-28 16:20:08");
        assert!(two.chars().count() <= 200);
    }

    #[test]
    fn a_window_that_asks_for_a_call_gets_no_error_while_it_waits() {
        assert!(asked(Err(AppError::WaitsForYes)).is_ok());
        assert!(matches!(asked(Err(AppError::NotPaired)), Err(AppError::NotPaired)), "a refusal stays one");
        // Every command that starts a call goes through it.
        let commands = include_str!("../commands.rs");
        for start in ["toggle_captions(&app)", "start_call_recording(&app, ", "record_now(&app)", "record_into(&app, "] {
            let at = commands.find(&format!("crate::actions::{start}")).unwrap_or_else(|| panic!("{start}"));
            let line = commands[..at].rfind('\n').unwrap();
            assert!(commands[line..at].contains("crate::said_yes::gate::asked(crate::start_log::by("), "{start}");
            assert_eq!(commands.matches(&format!("crate::actions::{start}")).count(), 1, "{start}");
        }
        assert!(commands.contains("crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::detect::record_offered(&app)).await)?;"));
    }

    #[test]
    fn a_start_that_waits_is_said_by_the_call_window_alone() {
        assert!(says_it(&AppError::WaitsForYes.to_string()));
        assert!(!says_it(&AppError::NotPaired.to_string()));
        // Every refusal of a shortcut, a menu, the taskbar, auto mode and the backup goes through here.
        let say = include_str!("../refusal.rs");
        let say = &say[say.find("pub fn say(").unwrap()..];
        assert!(say.find("crate::said_yes::gate::says_it(message)").unwrap() < say.find("route(focused, asked)").unwrap());
    }

    #[test]
    fn the_end_of_a_call_a_closed_window_and_a_sign_out_forget_its_answers() {
        let part = |file: &'static str, from: &str, to: &str| -> &'static str {
            let start = file.find(from).unwrap_or_else(|| panic!("{from}"));
            &file[start..start + file[start..].find(to).unwrap_or_else(|| panic!("{to}"))]
        };
        let stop = part(include_str!("../detect/mod.rs"), "Some(MicUseEvent::Stop(source)) =>", "None => {}");
        assert!(stop.find("crate::said_yes::gate::call_over(app, source.as_str());").unwrap() < stop.find("stop_recording(").unwrap());
        assert!(part(include_str!("../overlay/call/mod.rs"), "\nfn note(", "\n}\n").contains("crate::said_yes::gate::window_closed();"));
        assert!(part(include_str!("../commands.rs"), "pub async fn unpair(app: AppHandle)", "\n}\n").contains("crate::said_yes::gate::forget();"));
    }
}
