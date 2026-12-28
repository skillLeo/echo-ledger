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
use crate::said_yes::Round;
use crate::start_log::StartedBy;

/// A recording that no call's end stops goes on by itself only this soon after it was stopped. Later the person says so.
const WITHIN: Duration = Duration::from_secs(10 * 60);

/// How often [`follow`] looks.
const FOLLOW_POLL: Duration = Duration::from_millis(50);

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
/// It starts again, or waits for everybody's yes to this very question: what was chosen for it is that recording's. A no, a
/// question asked again, the end of the call and another call each make another question, so it is nobody else's.
static AGAIN: Mutex<Option<(Was, Option<Round>)>> = Mutex::new(None);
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
            let Some(state) = app.try_state::<crate::AppState>() else { return };
            let begun = state.recording_sign_ins.begun();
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
    // Somebody has just stopped or discarded it, and its last words are waited for: it is over, and stays over.
    if state.stream.ended(&info.client_ref) {
        return None;
    }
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
        language: picked_language(&state, &info.client_ref),
        no_assistant: crate::detect::assistant_held_off(app, &info.client_ref),
        sign_in: state.sign_in_number(),
        begun: state.recording_sign_ins.begun(),
        recording: info.client_ref,
        at: Instant::now(),
    })
}

fn picked_language(state: &crate::AppState, recording: &str) -> Option<Option<String>> {
    state.recording_language.lock().unwrap_or_else(|p| p.into_inner()).as_ref().filter(|(of, _)| of == recording).map(|(_, picked)| picked.clone())
}

impl Was {
    fn changed(&mut self, paused: bool, choice: Option<CallChoice>, language: Option<Option<String>>) {
        (self.paused, self.choice, self.language) = (paused, choice, language);
    }
}

/// The question's own stop waits for the last words, up to 3 s, and the pill still answers meanwhile: a pause counts then too, and
/// what is chosen. Until the recording is stopped. Who stops it by hand is in [`never`].
pub async fn follow(app: AppHandle) {
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    while let Some(info) = state.capture.info() {
        let (paused, choice) = (state.capture.is_paused(), crate::actions::call_choice_of(&state, &info.client_ref));
        let language = picked_language(&state, &info.client_ref);
        // Stopped by now: what was read may be what the stop had left of it.
        if state.capture.info().is_none_or(|now| now.client_ref != info.client_ref) {
            return;
        }
        if let Some(was) = WAS.lock().unwrap_or_else(|p| p.into_inner()).as_mut().filter(|was| was.recording == info.client_ref) {
            was.changed(paused, choice, language);
        }
        tokio::time::sleep(FOLLOW_POLL).await;
    }
}

/// Whether the keeping for a question still runs, also when nobody waits for it any more.
pub fn keeping() -> bool {
    *ASKED.borrow() > 0
}

/// What becomes of it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Next {
    Nothing,
    /// The person is told that it stopped.
    Say,
    Start,
}

/// Whether nothing may start again after `was`: something records already, somebody stopped or discarded it as well (also after
/// the question, and also the end of its call), somebody said no to it, or somebody else is signed in.
fn never(state: &crate::AppState, was: &Was) -> bool {
    let stopped = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).stopped_by_others(&was.recording);
    stopped || state.capture.is_recording() || crate::said_yes::gate::goes(&was.recording) || state.sign_in_number() != was.sign_in
}

/// What becomes of `was` as things are now. Pause counts also when it was pressed after [`follow`] could see it: the files were
/// being finished already.
fn decide(state: &crate::AppState, was: &Was, call_goes_on: bool) -> Next {
    let paused = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).paused_by_hand(&was.recording);
    let another = state.recording_sign_ins.begun() != was.begun;
    next(&Was { paused: was.paused || paused, ..was.clone() }, was.at.elapsed(), never(state, was), another, call_goes_on)
}

/// Pure. `ago`: since it was stopped. `never`: [`never`]. `another`: another recording began since and is over, so whoever
/// stopped that one wants none by itself. `call_goes_on`: the call that it followed.
fn next(was: &Was, ago: Duration, never: bool, another: bool, call_goes_on: bool) -> Next {
    if never || (was.by_itself && was.call.is_some() && !call_goes_on) {
        return Next::Nothing;
    }
    let known = if was.by_itself { was.call.is_some() } else { ago <= WITHIN };
    if was.paused || another || !known { Next::Say } else { Next::Start }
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
    let next = decide(&state, &was, call_goes_on);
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
    *AGAIN.lock().unwrap_or_else(|p| p.into_inner()) = Some((was.clone(), None));
    let work = async {
        if was.mode == RecordingMode::Call {
            return crate::actions::start_call_recording_with(app, &was.source, was.by_itself, was.captions).await;
        }
        crate::actions::start_microphone_or_sound(app, was.mode, &was.source)?;
        // Only a call's start goes past the gate, which does this for it.
        if let Some(now) = app.state::<crate::AppState>().capture.info() {
            began(app, &now.client_ref, None);
        }
        if was.captions {
            // Without them it records all the same.
            let _ = crate::actions::start_captions(app).await;
        }
        Ok(())
    };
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

/// Its start waits for everybody's yes to `question`.
pub fn waits(question: Option<Round>) {
    if let Some((_, waits_for)) = AGAIN.lock().unwrap_or_else(|p| p.into_inner()).as_mut() {
        *waits_for = question;
    }
}

/// Pure. Whether the recording that begins now is the one that starts again after `was`. `waits_for`: the question that start
/// waits for; None: for nothing. `answered`: the question whose yes this one begins with. `by`: who started it. `begun`: how
/// many began, with this one. `followed`: the call whose end stops it.
fn belongs(was: &Was, waits_for: Option<Round>, (answered, by): (Option<Round>, StartedBy), source: &str, sign_in: u64, begun: u64, followed: Option<u32>) -> bool {
    let this_start = if waits_for.is_some() { answered == waits_for } else { by == StartedBy::CalledOff };
    let same = !was.by_itself || (was.call.is_some() && was.call == followed);
    // The question is of one call, whose app may be known only by now.
    let its_app = waits_for.is_some() || was.source == source;
    this_start && same && its_app && was.sign_in == sign_in && begun == was.begun + 1
}

/// The capture of a call has just begun, and nothing has heard, shown or helped it yet (`said_yes::gate::began`): what was
/// chosen for the one before counts for it from here on. Not later: Live Assist may start beside it at once. `answered`: the
/// question whose yes it begins with.
pub fn began(app: &AppHandle, recording: &str, answered: Option<Round>) {
    let Some((was, waits_for)) = AGAIN.lock().unwrap_or_else(|p| p.into_inner()).take() else { return };
    let state = app.state::<crate::AppState>();
    let Some(now) = state.capture.info().filter(|now| now.client_ref == recording) else { return };
    let start = (answered, crate::start_log::current());
    if !belongs(&was, waits_for, start, &now.source_app, state.sign_in_number(), state.recording_sign_ins.begun(), crate::detect::followed(app)) {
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
            assert_eq!(next(&Was { mode, ..by_hand() }, SOON, false, false), Next::Start, "{mode:?}");
            assert_eq!(next(&Was { mode, ..by_hand() }, WITHIN + SOON, false, false), Next::Say, "{mode:?}");
        }
    }

    #[test]
    fn what_somebody_stops_after_the_question_never_records_again() {
        use crate::actions::{Pressed, press, press_tests};
        use crate::pending::Press;
        let app = press_tests::app();
        let state = &app.state;
        let begins = || Was { recording: app.begins(), sign_in: state.sign_in_number(), begun: state.recording_sign_ins.begun(), ..by_hand() };
        // As `go_on` asks it.
        let again = |was: &Was| decide(state, was, false);

        let was = begins();
        let files = app.quit_lets_go();
        assert_eq!(again(&was), Next::Start, "only the question stopped it");
        app.decided(files);
        assert_eq!(again(&was), Next::Start, "and it is stored");
        for (pressed, then) in [(Press::Stop, Next::Nothing), (Press::Discard, Next::Nothing), (Press::Delete, Next::Nothing), (Press::Pause, Next::Say)] {
            // While the quit waits for the last words: it still records.
            let was = begins();
            assert_eq!(press(state, pressed, None), Pressed::Runs(was.recording.clone()));
            let files = app.quit_lets_go();
            app.decided(files);
            assert_eq!(again(&was), then, "{pressed:?} in the last words");
            // While the quit finishes the files, for as long as the recording was.
            let was = begins();
            let files = app.quit_lets_go();
            assert_eq!(press(state, pressed, None), Pressed::Finishes);
            assert_eq!(again(&was), then, "{pressed:?} while the files are finished");
            app.decided(files);
            assert_eq!(again(&was), then, "{pressed:?}, and it is stored");
            // As its controls are about to close.
            let was = begins();
            let files = app.quit_lets_go();
            app.decided(files);
            assert_eq!(press(state, pressed, None), Pressed::Nothing);
            assert_eq!(again(&was), then, "{pressed:?} after that");
            // Another recording since, stopped as well: the first one is not forgotten.
            begins();
            assert!(matches!(press(state, Press::Stop, None), Pressed::Runs(_)));
            let files = app.quit_lets_go();
            app.decided(files);
            assert_eq!(again(&was), then, "{pressed:?}, and another one since");
        }
        // Nobody pressed anything for the first one, but another one was stopped since.
        let was = begins();
        app.decided(app.quit_lets_go());
        begins();
        press(state, Press::Stop, None);
        app.decided(app.quit_lets_go());
        assert_eq!(again(&was), Next::Say, "whoever stopped the next one wants none by itself");
        // The end of its call presses nothing and stops it all the same.
        let was = begins();
        let files = app.quit_lets_go();
        app.link().begin_stop();
        app.decided(files);
        assert_eq!(again(&was), Next::Nothing, "its call was over");
        // Paused, and let go on.
        let mut was = begins();
        press(state, Press::Pause, None);
        press(state, Press::Resume, None);
        was.changed(false, Some(CallChoice::Audio), Some(Some("ur".into())));
        app.decided(app.quit_lets_go());
        assert_eq!((again(&was), was.choice, was.language), (Next::Start, Some(CallChoice::Audio), Some(Some("ur".into()))));
    }

    #[test]
    fn what_was_chosen_counts_for_the_same_call_and_for_no_other() {
        let hand = by_hand();
        let itself = Was { by_itself: true, call: Some(900), ..by_hand() };
        let own = (None, StartedBy::CalledOff);
        for was in [&hand, &itself] {
            assert!(belongs(was, None, own, "zoom", 4, 8, was.call), "it starts at once");
            assert!(!belongs(was, None, (None, StartedBy::Shortcut), "zoom", 4, 8, was.call), "the person's own start came first");
            assert!(!belongs(was, None, own, "whatsapp", 4, 8, was.call), "another app's");
            assert!(!belongs(was, None, own, "zoom", 5, 8, was.call), "somebody else is signed in");
            assert!(!belongs(was, None, own, "zoom", 4, 9, was.call), "another recording began in between");
        }
        assert!(!belongs(&itself, None, own, "zoom", 4, 8, Some(901)) && !belongs(&itself, None, own, "zoom", 4, 8, None), "the app's next call");
        assert!(!belongs(&Was { call: None, ..itself }, None, own, "zoom", 4, 8, None));
    }

    #[test]
    fn while_it_waits_for_everybodys_yes_what_was_chosen_waits_with_that_question_and_goes_with_it() {
        use crate::said_yes::{Kind, Now, Question};
        /// What happens between the question and the yes; whether the recording after it is still the one that waited.
        fn after(what: fn(&mut Now)) -> bool {
            let mut now = Now::default();
            now.ask("zoom", Kind::Recording, true);
            let waits_for = now.step().map(|step| step.round());
            what(&mut now);
            // Whatever is asked now, everybody says yes to it.
            now.ask("zoom", Kind::Recording, true);
            let step = now.step().unwrap();
            step.kind().asks().iter().for_each(|q: &Question| assert!(step.everybody_said_yes(*q, 1)));
            let yes = step.take_yes().unwrap();
            // Started with the shortcut, which knows no app; found by now.
            belongs(&Was { source: "other".into(), ..by_hand() }, waits_for, (Some(yes.round()), StartedBy::Press), "zoom", 4, 8, None)
        }
        assert!(after(|_| ()), "the question it opened was answered, however late");
        assert!(after(|now| now.window_closed(true)), "the window was closed, and came back in the same call");
        assert!(
            !after(|now| {
                let step = now.step().unwrap();
                step.someone_said_no();
                step.ask_again();
            }),
            "somebody had said no"
        );
        assert!(!after(|now| assert!(now.ended("zoom"))), "that call is over, and this is the next one");
        assert!(!after(|now| assert!(now.ask("teams", Kind::Recording, true))), "another call came in between");
        // With nobody to tell the call's end, the question goes with its window, and what was chosen with it.
        let mut now = Now::default();
        now.ask("", Kind::Recording, true);
        let waits_for = now.step().map(|step| step.round());
        now.window_closed(false);
        now.ask("", Kind::Recording, true);
        assert_ne!(now.step().map(|step| step.round()), waits_for);
        // Without a yes it is none of them, whoever starts it.
        assert!(!belongs(&by_hand(), waits_for, (None, StartedBy::CalledOff), "zoom", 4, 8, None));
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
        in_order(body("async fn go_on("), &["wait_for(|asked| *asked == 0)", "super::quit_save().again();", ".take() else { return };", "if !state.capture.is_recording() {", "end_with_recording(app);", "clear_captions(app);", "emit_status(app);", "emit_recording_state(app);", "still_there(app, call).await", "let next = decide(&state, &was, call_goes_on);", "match next {"]);
        // Every refusal of a start holds here too: signed out, storage full, permissions, read only, everybody's yes.
        in_order(body("async fn start("), &["follow_again(app, call);", "= Some((was.clone(), None));", "start_call_recording_with(app, &was.source, was.by_itself, was.captions)", "start_microphone_or_sound(app, was.mode, &was.source)?;", "began(app, &now.client_ref, None);", "start_captions(app).await", "start_log::by(StartedBy::CalledOff, work)", "Err(AppError::WaitsForYes)", "started?;"]);
        // What was chosen is there before anything can hear, show or help the new one, with a yes and without.
        in_order(body("pub fn began("), &["if !belongs(", "PARTS.lock()", "held_off(app);", "call_choice.lock()", "speaks_from(&state, recording, picked, 0)", "mark_by_hand("]);
        let gate = include_str!("../said_yes/gate.rs");
        let gate = &gate[gate.find("pub fn began(app").unwrap()..];
        let gate = &gate[..gate.find("\n}\n").unwrap()];
        in_order(gate, &["goes_on::began(app, recording, None);\n        return true;", "held().began(recording, &yes)", "return false;", "goes_on::began(app, recording, Some(yes.round()));", "mark_by_hand("]);
        // The question that its start opened, and only its start.
        let ask = include_str!("../said_yes/gate.rs");
        in_order(&ask[ask.find("pub fn before_start(").unwrap()..], &["held.ask(source_app,", "if crate::start_log::current() == StartedBy::CalledOff {\n                crate::app_life::goes_on::waits(held.round());", "Err(AppError::WaitsForYes)"]);
        let actions = include_str!("../actions.rs");
        in_order(&actions[actions.find("pub async fn start_call_recording_with(").unwrap()..], &["state.capture.start(", "bind_recording(&state", "gate::began(app", "on_recording_started(app, &info);", "help_on_every_call(app, auto", "start_captions(app).await"]);
        // One that the person deletes, or that somebody said no to, stays gone.
        // One that somebody has just stopped is no running one, although the capture still says so.
        in_order(body("fn look("), &["state.capture.info()?;", "if state.stream.ended(&info.client_ref) {\n        return None;", "Some(Was {"]);
        let actions = include_str!("../actions.rs");
        in_order(&actions[actions.find("async fn end_capture_with(").unwrap()..], &["if state.stream.end(app) {", "wait_closed(", "begin_stop(&state, ", "state.capture.stop()"]);
        assert!(body("fn look(").contains("if choice == Some(CallChoice::Delete) {\n        return None;"));
        in_order(body("async fn go_on("), &["still_there(app, call).await", "let next = decide(&state, &was, call_goes_on);", "Next::Start => match start(app, &was).await"]);
        assert!(body("fn never(").contains("stopped || state.capture.is_recording() || crate::said_yes::gate::goes(&was.recording) || state.sign_in_number() != was.sign_in"));
        // Read while it surely runs: after the stop its choice is taken, and nothing is paused any more.
        in_order(body("pub async fn follow("), &["state.capture.info()", "state.capture.is_paused(), crate::actions::call_choice_of(", "picked_language(", "if state.capture.info().is_none_or(", "return;", "was.changed(paused, choice, language);", "sleep(FOLLOW_POLL)"]);
        // Everybody who stops a recording says so there, right after the last words, and the person's own Stop waits for none.
        let product = actions.split("\n#[cfg(test)]\nmod ").next().unwrap();
        assert_eq!(product.matches(".begin_stop()\n").count(), 1, "one way");
        assert_eq!(product.matches(" = begin_stop(&state, ").count(), 2, "a note for a call, and every other stop");
        in_order(body("fn decide("), &["paused_by_hand(&was.recording)", "recording_sign_ins.begun() != was.begun;", "was.at.elapsed(), never(state, was), another, call_goes_on)"]);
        assert!(!code.contains("capture.start("));
        // The recording is known before it is stopped, and one that is half gone is not looked at again.
        in_order(body("impl Asked {"), &["look(app)", "was.take_if(|was| was.begun != begun);", "was.recording != now.recording", "*was = Some(now);"]);
    }
}
