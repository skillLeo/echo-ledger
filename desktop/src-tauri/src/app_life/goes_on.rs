//! A log-out, a shutdown or an installer that wanted to close EchoLedger and was called off (Windows, `win`): its question
//! stopped and kept the recording that ran, and the call may go on for an hour. So the recording goes on too, as a new one
//! of the same kind, and the person is told; where it can't, they are told that nothing records.
//!
//! It never records what nobody would expect: not one that was paused or is to be deleted, not a call that is over by now, not
//! another call that somebody stopped by hand, and nothing beside a recording that runs already. A call that needs everybody's
//! yes asks for it again, and one that somebody said no to stays unrecorded (`said_yes`). What the person had chosen for it
//! counts for the new one from its first moment, also when it waits for that yes ([`began`]).

use std::sync::{LazyLock, Mutex};
use std::time::{Duration, Instant};

use tauri::{AppHandle, Manager};
use tokio::sync::watch;

use crate::after_call::CallChoice;
use crate::audio::RecordingMode;
use crate::error::{AppError, AppResult};
use crate::start_log::StartedBy;

/// A recording that no call's end stops goes on by itself only this soon after it was stopped. Later the person says so.
const WITHIN: Duration = Duration::from_secs(10 * 60);
/// So long what was chosen for such a one still counts while the call window waits for everybody's yes.
const SAME_CALL: Duration = Duration::from_secs(3 * 60 * 60);

/// It records again: title and body.
pub const GOES_ON: (&str, &str) = (
    "Recording goes on",
    "Windows was about to close EchoLedger, so the recording was stopped. A new recording has started now. What was said in between is missing.",
);
/// It doesn't: title and body.
pub const STOPPED: (&str, &str) = (
    "Recording stopped",
    "Windows was about to close EchoLedger, so the recording was stopped. EchoLedger is still open, but nothing is being recorded now. Press Record to go on.",
);

/// The recording that the question of a log-out stopped, as it was just before.
#[derive(Clone, Debug)]
struct Was {
    recording: String,
    mode: RecordingMode,
    source: String,
    project: Option<String>,
    /// Its call's end stops it, and the call EchoLedger follows for that.
    by_itself: bool,
    call: Option<u32>,
    /// Record on the "Record?" prompt began it.
    chip: bool,
    paused: bool,
    captions: bool,
    /// What the person chose for it on the pill, and the language they picked.
    choice: Option<CallChoice>,
    language: Option<Option<String>>,
    /// It began on a test or exam page.
    no_assistant: bool,
    /// The sign-in it ran in, and how many recordings had begun by then.
    sign_in: u64,
    begun: u64,
    at: Instant,
}

static WAS: Mutex<Option<Was>> = Mutex::new(None);
/// It starts again, or waits for everybody's yes: what was chosen for it is the next recording's, if that is its call's.
static AGAIN: Mutex<Option<Was>> = Mutex::new(None);
/// The recordings of this run that began as the next part of a call.
static PARTS: Mutex<Vec<String>> = Mutex::new(Vec::new());
/// How many questions are being answered: their keeping still runs.
static ASKED: LazyLock<watch::Sender<usize>> = LazyLock::new(|| watch::Sender::new(0));

/// A question that is being answered, until its keeping ended (or panicked).
pub struct Asked;

/// Windows asks whether the session may end, and something has to be kept first.
pub fn asked() -> Asked {
    ASKED.send_modify(|asked| *asked += 1);
    Asked
}

impl Drop for Asked {
    fn drop(&mut self) {
        ASKED.send_modify(|asked| *asked -= 1);
    }
}

impl Asked {
    /// What records now, before it is stopped.
    pub fn remember(&self, app: &AppHandle) {
        let now = look(app);
        let mut was = WAS.lock().unwrap_or_else(|p| p.into_inner());
        let Some(now) = now else {
            // Nothing that may go on. What an earlier question stopped is not brought back for it either, unless nothing
            // began since: then this is that question once more.
            let begun = app.state::<crate::AppState>().recording_sign_ins.begun();
            was.take_if(|was| was.begun != begun);
            return;
        };
        // Asked once more while it is being stopped: it is half gone by then.
        if was.as_ref().is_none_or(|was| was.recording != now.recording) {
            *was = Some(now);
        }
    }
}

fn look(app: &AppHandle) -> Option<Was> {
    let state = app.try_state::<crate::AppState>()?;
    let info = state.capture.info()?;
    let choice = crate::actions::call_choice_of(&state, &info.client_ref);
    if choice == Some(CallChoice::Delete) {
        return None;
    }
    let by_itself = state.auto_started.load(std::sync::atomic::Ordering::SeqCst);
    Some(Was {
        mode: info.mode,
        source: info.source_app,
        project: info.client_id,
        by_itself,
        call: if by_itself { crate::detect::followed(app) } else { None },
        chip: state.chip_recording.lock().unwrap_or_else(|p| p.into_inner()).as_deref() == Some(info.client_ref.as_str()),
        paused: state.capture.is_paused(),
        captions: state.stream.captions_on(),
        choice,
        language: state.recording_language.lock().unwrap_or_else(|p| p.into_inner()).as_ref().filter(|(of, _)| *of == info.client_ref).map(|(_, picked)| picked.clone()),
        no_assistant: crate::detect::assistant_held_off(app, &info.client_ref),
        sign_in: state.sign_in_number(),
        begun: state.recording_sign_ins.begun(),
        recording: info.client_ref,
        at: Instant::now(),
    })
}

/// What becomes of it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Next {
    Nothing,
    /// The person is told that it stopped.
    Say,
    Start,
}

/// Pure. `ago`: since it was stopped. `never`: something records already, somebody said no to it, or somebody else is signed
/// in. `another`: another recording began since and is over, so whoever stopped that one wants none by itself. `call_goes_on`:
/// the call that it followed.
fn next(was: &Was, ago: Duration, never: bool, another: bool, call_goes_on: bool) -> Next {
    if never || (was.by_itself && was.call.is_some() && !call_goes_on) {
        return Next::Nothing;
    }
    let known = if was.by_itself { was.call.is_some() } else { ago <= WITHIN };
    // A voice note and the people in the room start from `actions` only.
    if was.paused || another || !known || was.mode != RecordingMode::Call { Next::Say } else { Next::Start }
}

/// Windows says that the session goes on after its question (`WM_ENDSESSION` with 0), on the main thread.
pub fn called_off(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move { go_on(&app).await });
}

async fn go_on(app: &AppHandle) {
    // It may be called off while the recording is still being kept.
    let _ = ASKED.subscribe().wait_for(|asked| *asked == 0).await;
    super::quit_save().again();
    let Some(was) = WAS.lock().unwrap_or_else(|p| p.into_inner()).take() else { return };
    let state = app.state::<crate::AppState>();
    if !state.capture.is_recording() {
        // What Stop does besides, and a quit leaves to the app's end.
        crate::assist::live::end_with_recording(app);
        crate::actions::clear_captions(app);
        crate::actions::emit_status(app);
        crate::actions::emit_recording_state(app);
    }
    let call_goes_on = match was.call {
        Some(call) => still_there(app, call).await,
        None => false,
    };
    // Asked after that wait: meanwhile something may have begun.
    let never = state.capture.is_recording() || crate::said_yes::gate::goes(&was.recording) || state.sign_in_number() != was.sign_in;
    let another = state.recording_sign_ins.begun() != was.begun;
    let next = next(&was, was.at.elapsed(), never, another, call_goes_on);
    eprintln!("[echoledger] the log-out was called off: {next:?} after recording {}", was.recording);
    match next {
        Next::Nothing => {}
        Next::Say => say(app, STOPPED, None),
        Next::Start => match start(app, &was).await {
            Ok(true) => say(app, GOES_ON, None),
            // The call is read only by now, or the call window asks for everybody's yes: it says so itself.
            Ok(false) | Err(AppError::WaitsForYes) => {}
            Err(e) => say(app, STOPPED, Some(&e)),
        },
    }
}

/// Whether the call goes on. One that has just let go of the microphone is waited for: it may be over, or only change its
/// device.
async fn still_there(app: &AppHandle, call: u32) -> bool {
    for _ in 0..40 {
        if let Some(known) = crate::detect::goes_on(app, call) {
            return known;
        }
        tokio::time::sleep(Duration::from_millis(250)).await;
    }
    false
}

/// From how many seconds on `recording` is long enough to be kept, `seconds` for a whole call: a part of a call that a log-out
/// cut is never too short, for nobody knows how long the call was.
pub fn too_short(recording: &str, seconds: u32) -> u32 {
    let cut = WAS.lock().unwrap_or_else(|p| p.into_inner()).as_ref().is_some_and(|was| was.recording == recording);
    let part = PARTS.lock().unwrap_or_else(|p| p.into_inner()).iter().any(|part| part == recording);
    if cut || part { 0 } else { seconds }
}

/// Starts it again as it was. Whether it records.
async fn start(app: &AppHandle, was: &Was) -> AppResult<bool> {
    let state = app.state::<crate::AppState>();
    // Followed first: its call's end stops this one too, also when it comes while the recording starts.
    if let Some(call) = was.call {
        crate::detect::follow_again(app, call);
    }
    if was.project.is_some() {
        state.record_into.lock().unwrap_or_else(|p| p.into_inner()).clone_from(&was.project);
    }
    *AGAIN.lock().unwrap_or_else(|p| p.into_inner()) = Some(was.clone());
    let work = crate::actions::start_call_recording_with(app, &was.source, was.by_itself, was.captions);
    let started = crate::start_log::by(StartedBy::CalledOff, work).await;
    state.record_into.lock().unwrap_or_else(|p| p.into_inner()).take();
    let records = state.capture.is_recording();
    // Only a call whose question stands in the call window may still begin with what was chosen.
    if records || !matches!(started, Ok(()) | Err(AppError::WaitsForYes)) {
        AGAIN.lock().unwrap_or_else(|p| p.into_inner()).take();
    }
    started?;
    Ok(records)
}

/// Pure. Whether the recording that begins now is of the call `was` recorded. `begun`: how many began, with this one.
/// `followed`: the call whose end stops it.
fn belongs(was: &Was, source: &str, sign_in: u64, begun: u64, followed: Option<u32>, ago: Duration) -> bool {
    let same = if was.by_itself { was.call.is_some() && was.call == followed } else { ago <= SAME_CALL };
    same && was.source == source && was.sign_in == sign_in && begun == was.begun + 1
}

/// The capture of a call has just begun, and nothing has heard, shown or helped it yet (`said_yes::gate::began`): what was
/// chosen for the one before counts for it from here on. Not later: Live Assist may start beside it at once.
pub fn began(app: &AppHandle, recording: &str) {
    let Some(was) = AGAIN.lock().unwrap_or_else(|p| p.into_inner()).take() else { return };
    let state = app.state::<crate::AppState>();
    let Some(now) = state.capture.info().filter(|now| now.client_ref == recording) else { return };
    if !belongs(&was, &now.source_app, state.sign_in_number(), state.recording_sign_ins.begun(), crate::detect::followed(app), was.at.elapsed()) {
        return;
    }
    PARTS.lock().unwrap_or_else(|p| p.into_inner()).push(recording.to_owned());
    if was.no_assistant {
        crate::detect::held_off(app);
    }
    if let Some(choice) = was.choice {
        *state.call_choice.lock().unwrap_or_else(|p| p.into_inner()) = Some((recording.to_owned(), choice));
    }
    if let Some(picked) = was.language {
        crate::actions::speaks_from(&state, recording, picked, 0);
    }
    if was.chip {
        crate::recovery::mark_by_hand(&crate::net::sync::paths::recordings(&state.data_dir).join(recording));
        *state.chip_recording.lock().unwrap_or_else(|p| p.into_inner()) = Some(recording.to_owned());
    }
}

/// Said where the person sees it whatever window is in front, as every call that isn't recorded is.
fn say(app: &AppHandle, (title, body): (&str, &str), why: Option<&AppError>) {
    let mut body = crate::words::tr(body);
    if let Some(why) = why {
        body = format!("{body} {why}");
    }
    crate::actions::toast_to(app, &crate::words::tr(title), crate::actions::Target::Page("record"));
    crate::notifications::send(app, crate::notifications::Category::CallCapture, &crate::words::tr(title), &body);
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::detect::classify::SourceApp;
    use crate::detect::decide::{CallTracker, Recording, TreeAudio, Verdict};
    use crate::detect::state::MicUseEvent;

    const SOON: Duration = Duration::from_secs(40);

    fn by_hand() -> Was {
        Was {
            recording: "rec-1".into(),
            mode: RecordingMode::Call,
            source: "zoom".into(),
            project: None,
            by_itself: false,
            call: None,
            chip: false,
            paused: false,
            captions: true,
            choice: None,
            language: None,
            no_assistant: false,
            sign_in: 4,
            begun: 7,
            at: Instant::now(),
        }
    }

    #[test]
    fn what_the_log_out_stopped_goes_on_and_nothing_that_nobody_expects_is_recorded() {
        let followed = Was { by_itself: true, call: Some(900), ..by_hand() };
        let next = |was: &Was, ago, never, call_goes_on| super::next(was, ago, never, false, call_goes_on);
        assert_eq!(next(&by_hand(), SOON, false, false), Next::Start, "the person's own recording");
        assert_eq!(next(&followed, SOON, false, true), Next::Start, "a call that goes on");
        assert_eq!(next(&followed, WITHIN * 3, false, true), Next::Start, "however late: the call is there");
        assert_eq!(next(&followed, SOON, false, false), Next::Nothing, "its call is over, as its recording is");
        assert_eq!(next(&Was { call: None, ..followed.clone() }, SOON, false, false), Next::Say, "nothing would end it");
        assert_eq!(next(&by_hand(), WITHIN + SOON, false, false), Next::Say, "too late to open a microphone unasked");
        for was in [by_hand(), followed.clone()] {
            assert_eq!(next(&Was { paused: true, ..was.clone() }, SOON, false, true), Next::Say, "the person had stopped the sound");
            assert_eq!(next(&was, SOON, true, true), Next::Nothing, "something records already, somebody said no, or somebody else is signed in");
            assert_eq!(super::next(&was, SOON, false, true, true), Next::Say, "another one began since, and was stopped");
        }
        assert_eq!(next(&Was { paused: true, ..followed }, SOON, false, false), Next::Nothing, "over: nothing to go on with");
        for mode in [RecordingMode::MicNote, RecordingMode::VoiceNote] {
            assert_eq!(next(&Was { mode, ..by_hand() }, SOON, false, false), Next::Say, "{mode:?}");
        }
    }

    #[test]
    fn what_was_chosen_counts_for_the_same_call_and_for_no_other() {
        let hand = by_hand();
        let itself = Was { by_itself: true, call: Some(900), ..by_hand() };
        assert!(belongs(&hand, "zoom", 4, 8, None, SOON) && belongs(&itself, "zoom", 4, 8, Some(900), SOON));
        assert!(belongs(&itself, "zoom", 4, 8, Some(900), SAME_CALL * 2), "everybody's yes came late, and the call is there");
        assert!(!belongs(&hand, "zoom", 4, 8, None, SAME_CALL + SOON), "the next day's call");
        for was in [&hand, &itself] {
            assert!(!belongs(was, "whatsapp", 4, 8, was.call, SOON), "another app's");
            assert!(!belongs(was, "zoom", 5, 8, was.call, SOON), "somebody else is signed in");
            assert!(!belongs(was, "zoom", 4, 9, was.call, SOON), "another recording began in between");
        }
        assert!(!belongs(&itself, "zoom", 4, 8, Some(901), SOON) && !belongs(&itself, "zoom", 4, 8, None, SOON), "the app's next call");
        assert!(!belongs(&Was { call: None, ..itself }, "zoom", 4, 8, None, SOON));
    }

    fn tree(root_pid: u32, name: &str) -> TreeAudio {
        TreeAudio { root_pid, name: name.into(), pfn: None, capture_active: true, render_active: true, titles: Vec::new(), urls: Vec::new(), test_page: false }
    }

    /// `seconds` looks, one a second, of auto mode while `records` runs.
    fn looks(call: &mut CallTracker, now: &mut u64, seconds: u64, trees: &[(TreeAudio, SourceApp)], records: Recording) -> Vec<MicUseEvent> {
        let (seen, verdicts): (Vec<_>, Vec<_>) = trees.iter().map(|(t, app)| (t.clone(), Verdict::Record(*app))).unzip();
        let mut events = Vec::new();
        for _ in 0..seconds {
            call.sees(records);
            events.extend(call.tick(*now, &seen, &verdicts));
            *now += 1_000;
        }
        events
    }

    #[test]
    fn its_own_call_is_followed_again_and_none_that_was_stopped_by_hand() {
        let itself = Recording::Call { by_itself: true };
        let (whatsapp, zoom) = ((tree(300, "WhatsApp.exe"), SourceApp::Whatsapp), (tree(900, "Zoom.exe"), SourceApp::Zoom));
        let both = [whatsapp.clone(), zoom.clone()];
        let start = || {
            let (mut call, mut now) = (CallTracker::new(), 0);
            // WhatsApp's call is recorded and stopped by hand, and goes on; then Zoom's is recorded.
            assert_eq!(looks(&mut call, &mut now, 4, &both[..1], Recording::Nothing), [MicUseEvent::Start(SourceApp::Whatsapp)]);
            looks(&mut call, &mut now, 3, &both[..1], itself);
            looks(&mut call, &mut now, 2, &both[..1], Recording::Nothing);
            assert_eq!(looks(&mut call, &mut now, 4, &both, Recording::Nothing), [MicUseEvent::Start(SourceApp::Zoom)]);
            looks(&mut call, &mut now, 3, &both, itself);
            assert_eq!(call.recorded(), Some((900, SourceApp::Zoom)));
            (call, now)
        };

        // The log-out stops it and is called off after a while, or before a look saw anything of it.
        for blocked in [30, 0] {
            let (mut call, mut now) = start();
            assert!(looks(&mut call, &mut now, blocked, &both, Recording::Nothing).is_empty(), "nothing starts by itself meanwhile");
            assert_eq!(call.goes_on(900), Some(true));
            call.follow_again(900);
            // Its start takes a moment, and that is no stop by hand.
            assert!(looks(&mut call, &mut now, 2, &both, Recording::Nothing).is_empty());
            assert!(looks(&mut call, &mut now, 10, &both, itself).is_empty());
            assert_eq!(call.recorded(), Some((900, SourceApp::Zoom)), "after {blocked} s");
            // Zoom's call ends: that ends the recording, once, and WhatsApp's stays alone.
            assert_eq!(looks(&mut call, &mut now, 10, &both[..1], itself), [MicUseEvent::Stop(SourceApp::Zoom)], "after {blocked} s");
            assert!(looks(&mut call, &mut now, 10, &both[..1], Recording::Nothing).is_empty(), "stopped by hand before");
        }

        // Zoom's call is over meanwhile: WhatsApp's, which the person stopped, is not taken for it.
        let (mut call, mut now) = start();
        looks(&mut call, &mut now, 2, &both, Recording::Nothing);
        looks(&mut call, &mut now, 1, &both[..1], Recording::Nothing);
        assert_eq!(call.goes_on(900), None, "it has just let go of the microphone: not known yet");
        looks(&mut call, &mut now, 5, &both[..1], Recording::Nothing);
        assert_eq!((call.goes_on(300), call.goes_on(900)), (Some(true), Some(false)));
        call.follow_again(900);
        assert_eq!(call.recorded(), None);

        // The same while it is still followed, and one that only changed its device goes on.
        let (mut call, mut now) = start();
        looks(&mut call, &mut now, 2, &both[..1], itself);
        assert_eq!(call.goes_on(900), None);
        looks(&mut call, &mut now, 2, &both, itself);
        assert_eq!(call.goes_on(900), Some(true));
    }

    #[test]
    fn a_part_of_a_call_is_never_too_short() {
        use crate::skipped::{SkipReason, reason};
        let short = |recording: &str| reason(true, RecordingMode::Call, 8_000, too_short(recording, 30), [5_000, 0]);
        assert_eq!(short("a-whole-call"), Some(SkipReason::TooShort));
        PARTS.lock().unwrap().push("the-second-part".into());
        assert_eq!(short("the-second-part"), None);
        // The first one is decided while the log-out still waits.
        *WAS.lock().unwrap() = Some(Was { recording: "the-first-part".into(), ..by_hand() });
        assert_eq!(short("the-first-part"), None);
        WAS.lock().unwrap().take();
        assert_eq!(short("a-whole-call"), Some(SkipReason::TooShort));
        assert_eq!(reason(true, RecordingMode::Call, 8_000, too_short("the-second-part", 30), [0, 0]), Some(SkipReason::NoSpeech), "nobody spoke in it");
    }

    #[tokio::test]
    async fn a_log_out_called_off_during_the_keeping_waits_for_its_end_also_when_it_panics() {
        let keeping = asked();
        let waits = tokio::spawn(async { ASKED.subscribe().wait_for(|asked| *asked == 0).await.map(|_| ()).is_ok() });
        tokio::time::sleep(Duration::from_millis(50)).await;
        assert!(!waits.is_finished());
        let panics = tokio::spawn(async move {
            let _keeping = keeping;
            panic!("the keeping failed");
        });
        assert!(panics.await.is_err());
        assert!(tokio::time::timeout(Duration::from_secs(1), waits).await.expect("nobody waits for ever").unwrap());
    }

    #[test]
    fn it_goes_the_way_of_every_start_and_ends_what_the_quit_left_open() {
        let code = include_str!("goes_on.rs").split("\n#[cfg(test)]\nmod tests").next().unwrap();
        let body = |start: &str| {
            let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        let in_order = |text: &str, steps: &[&str]| {
            let at: Vec<usize> = steps.iter().map(|step| text.find(step).unwrap_or_else(|| panic!("{step}: {text}"))).collect();
            assert!(at.is_sorted(), "{text}");
        };
        // After the keeping, ready for the next quit first; what Stop does besides only while nothing else records, whose own it
        // would be.
        in_order(body("async fn go_on("), &["wait_for(|asked| *asked == 0)", "super::quit_save().again();", ".take() else { return };", "if !state.capture.is_recording() {", "end_with_recording(app);", "clear_captions(app);", "emit_status(app);", "emit_recording_state(app);", "still_there(app, call).await", "let never = state.capture.is_recording()", "match next {"]);
        // Every refusal of a start holds here too: signed out, storage full, permissions, read only, everybody's yes.
        in_order(body("async fn start("), &["follow_again(app, call);", "= Some(was.clone());", "start_call_recording_with(app, &was.source, was.by_itself, was.captions)", "start_log::by(StartedBy::CalledOff, work)", "Err(AppError::WaitsForYes)", "started?;"]);
        // What was chosen is there before anything can hear, show or help the new one, with a yes and without.
        in_order(body("pub fn began("), &["if !belongs(", "PARTS.lock()", "held_off(app);", "call_choice.lock()", "speaks_from(&state, recording, picked, 0)", "mark_by_hand("]);
        let gate = include_str!("../said_yes/gate.rs");
        let gate = &gate[gate.find("pub fn began(app").unwrap()..];
        let gate = &gate[..gate.find("\n}\n").unwrap()];
        in_order(gate, &["goes_on::began(app, recording);\n        return true;", "held().began(recording, &yes)", "return false;", "mark_by_hand("]);
        assert_eq!(gate.matches("goes_on::began(app, recording);").count(), 2, "{gate}");
        let actions = include_str!("../actions.rs");
        in_order(&actions[actions.find("pub async fn start_call_recording_with(").unwrap()..], &["state.capture.start(", "bind_recording(&state", "gate::began(app", "on_recording_started(app, &info);", "help_on_every_call(app, auto", "start_captions(app).await"]);
        // One that the person deletes, or that somebody said no to, stays gone.
        assert!(body("fn look(").contains("if choice == Some(CallChoice::Delete) {\n        return None;"));
        assert!(body("async fn go_on(").contains("state.capture.is_recording() || crate::said_yes::gate::goes(&was.recording) || state.sign_in_number() != was.sign_in;"));
        assert!(body("async fn go_on(").contains("recording_sign_ins.begun() != was.begun;"));
        assert!(!code.contains("capture.start("));
        // The recording is known before it is stopped, and one that is half gone is not looked at again.
        in_order(body("impl Asked {"), &["look(app)", "was.take_if(|was| was.begun != begun);", "was.recording != now.recording", "*was = Some(now);"]);
    }
}
