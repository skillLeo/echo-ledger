//! A log-out, a shutdown or an installer that wanted to close EchoLedger and was called off (Windows, `win`): its question
//! stopped and kept the recording that ran, and the call may go on for an hour. So the recording goes on too, as a new one
//! of the same kind, and the person is told; where it can't, they are told that nothing records.
//!
//! It never records what nobody would expect: not one that was paused or is to be deleted, not a call that is over by now, not
//! another call that somebody stopped by hand, and nothing beside a recording that runs already. A call that needs everybody's
//! yes asks for it again, and one that somebody said no to stays unrecorded (`said_yes`).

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
    at: Instant,
}

static WAS: Mutex<Option<Was>> = Mutex::new(None);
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
        let Some(now) = look(app) else { return };
        let mut was = WAS.lock().unwrap_or_else(|p| p.into_inner());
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

/// Pure. `ago`: since it was stopped. `never`: something records already, or somebody said no to it. `call_goes_on`: the call
/// that it followed.
fn next(was: &Was, ago: Duration, never: bool, call_goes_on: bool) -> Next {
    if never || (was.by_itself && was.call.is_some() && !call_goes_on) {
        return Next::Nothing;
    }
    let known = if was.by_itself { was.call.is_some() } else { ago <= WITHIN };
    // A voice note and the people in the room start from `actions` only.
    if was.paused || !known || was.mode != RecordingMode::Call { Next::Say } else { Next::Start }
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
    let records = state.capture.is_recording();
    if !records {
        // What Stop does besides, and a quit leaves to the app's end.
        crate::assist::live::end_with_recording(app);
        crate::actions::clear_captions(app);
        crate::actions::emit_status(app);
        crate::actions::emit_recording_state(app);
    }
    let call_goes_on = was.call.is_some_and(|call| crate::detect::goes_on(app, call));
    let next = next(&was, was.at.elapsed(), records || crate::said_yes::gate::goes(&was.recording), call_goes_on);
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
    let work = crate::actions::start_call_recording_with(app, &was.source, was.by_itself, was.captions);
    let started = crate::start_log::by(StartedBy::CalledOff, work).await;
    state.record_into.lock().unwrap_or_else(|p| p.into_inner()).take();
    started?;
    let Some(now) = state.capture.info() else { return Ok(false) };
    // Another call began by itself in the same moment: nothing of this one is its.
    if (now.mode, now.source_app.as_str()) != (was.mode, was.source.as_str()) {
        return Ok(true);
    }
    if was.chip {
        crate::recovery::mark_by_hand(&crate::net::sync::paths::recordings(&state.data_dir).join(&now.client_ref));
        *state.chip_recording.lock().unwrap_or_else(|p| p.into_inner()) = Some(now.client_ref);
    }
    if was.no_assistant {
        crate::detect::held_off(app);
    }
    if let Some(choice) = was.choice {
        crate::actions::call_choice_now(app, choice).await?;
    }
    if let Some(picked) = &was.language {
        crate::actions::set_recording_language(app, picked.clone()).await?;
    }
    Ok(true)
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
            at: Instant::now(),
        }
    }

    #[test]
    fn what_the_log_out_stopped_goes_on_and_nothing_that_nobody_expects_is_recorded() {
        let followed = Was { by_itself: true, call: Some(900), ..by_hand() };
        assert_eq!(next(&by_hand(), SOON, false, false), Next::Start, "the person's own recording");
        assert_eq!(next(&followed, SOON, false, true), Next::Start, "a call that goes on");
        assert_eq!(next(&followed, WITHIN * 3, false, true), Next::Start, "however late: the call is there");
        assert_eq!(next(&followed, SOON, false, false), Next::Nothing, "its call is over, as its recording is");
        assert_eq!(next(&Was { call: None, ..followed.clone() }, SOON, false, false), Next::Say, "nothing would end it");
        assert_eq!(next(&by_hand(), WITHIN + SOON, false, false), Next::Say, "too late to open a microphone unasked");
        for was in [by_hand(), followed.clone()] {
            assert_eq!(next(&Was { paused: true, ..was.clone() }, SOON, false, true), Next::Say, "the person had stopped the sound");
            assert_eq!(next(&was, SOON, true, true), Next::Nothing, "something records already, or somebody said no");
        }
        assert_eq!(next(&Was { paused: true, ..followed }, SOON, false, false), Next::Nothing, "over: nothing to go on with");
        for mode in [RecordingMode::MicNote, RecordingMode::VoiceNote] {
            assert_eq!(next(&Was { mode, ..by_hand() }, SOON, false, false), Next::Say, "{mode:?}");
        }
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
            assert!(call.goes_on(900));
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
        looks(&mut call, &mut now, 6, &both[..1], Recording::Nothing);
        assert!(call.goes_on(300) && !call.goes_on(900));
        call.follow_again(900);
        assert_eq!(call.recorded(), None);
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
        in_order(body("async fn go_on("), &["wait_for(|asked| *asked == 0)", "super::quit_save().again();", ".take() else { return };", "if !records {", "end_with_recording(app);", "clear_captions(app);", "emit_status(app);", "emit_recording_state(app);", "match next {"]);
        // Every refusal of a start holds here too: signed out, storage full, permissions, read only, everybody's yes.
        in_order(body("async fn start("), &["follow_again(app, call);", "start_call_recording_with(app, &was.source, was.by_itself, was.captions)", "start_log::by(StartedBy::CalledOff, work)", "started?;", "(was.mode, was.source.as_str())", "mark_by_hand(", "call_choice_now(app, choice)", "set_recording_language(app, picked.clone())"]);
        // One that the person deletes, or that somebody said no to, stays gone.
        assert!(body("fn look(").contains("if choice == Some(CallChoice::Delete) {\n        return None;"));
        assert!(body("async fn go_on(").contains("records || crate::said_yes::gate::goes(&was.recording)"));
        assert!(!code.contains("capture.start("));
        // The recording is known before it is stopped, and one that is half gone is not looked at again.
        in_order(body("impl Asked {"), &["look(app)", "was.recording != now.recording", "*was = Some(now);"]);
    }
}
