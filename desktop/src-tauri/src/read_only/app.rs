//! "Read only" joined to the app: the hands that [`super::run::Runner`] works with, and what the rest of the app asks.
//!
//! Every step returns at once and none asks the rules anything: they are held while the steps run. What takes time (the
//! server, the devices) goes on by itself, and its answer comes as an event of its own. How the captions stand is looked at
//! after each change of theirs ([`stream_changed`]), never guessed from the change.

use std::sync::atomic::Ordering;
use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender, channel};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use serde::Deserialize;
use tauri::{AppHandle, Emitter, Manager, WebviewWindow};

use super::run::{Hands, Runner};
use super::shown::{Facts, Shown};
use super::words::Words;
use super::{Record, Running, State, Step, Why, left, server};
use crate::audio::both_sides::{CallSound, Link};
use crate::audio::types::Channel;
use crate::error::{AppError, AppResult};
use crate::owner::SignIn;
use crate::said_yes::{self, Kind, Question};
use crate::stt::captions::{CaptionEvent, Heard};
use crate::stt::heard::{self, Became};
use crate::stt::one_stream::{Feature, Reads};
use crate::stt::{Senders, now_ms, seam, shared};

/// The switch (`ui_flags`), decided by the server. Off, nobody can choose it.
pub const FLAG: &str = "gt_read_only";
/// The window's news ([`Facts`]).
pub const EVENT: &str = "read-only:changed";

/// How often the other side's sound is looked at while a call is read, and how often it may be missing before the call ends:
/// with one side alone the person would read half a call and not know it.
const LOOK_EVERY: Duration = Duration::from_secs(1);
const MISSING_AT_MOST: u32 = 5;

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(|p| p.into_inner())
}

/// The call whose captions are open.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct OpenCall {
    pub id: String,
    pub run: u64,
    /// How long both sides were heard before these captions: their times go on from here.
    pub since_ms: u64,
}

enum Sound {
    Open(u64),
    Close(u64),
}

/// The step "Everybody said yes" of the start that is on now.
struct Agreed {
    step: said_yes::Step,
    at_ms: Option<u64>,
}

impl Default for Agreed {
    fn default() -> Self {
        Self { step: said_yes::Step::new(Kind::ReadOnly), at_ms: None }
    }
}

pub struct Hand {
    app: AppHandle,
    link: Arc<Link>,
    /// The way to the thread that has the devices; it is there from the first call on.
    sound: Mutex<Option<Sender<Sound>>>,
    words: Mutex<Words>,
    /// The call whose captions are open or held, and its start.
    call: Mutex<Option<(u64, String)>>,
    shown: Mutex<Shown>,
    agreed: Mutex<Agreed>,
    /// The sign-in each open call belongs to: it is ended with that one's token, whoever is signed in by then.
    opened_in: Mutex<Vec<(String, SignIn)>>,
}

/// What the app keeps of it (`app.manage`).
pub struct Reading(Runner<Hand>);

/// At the app's start, before anything can record: the calls the last run left open are over, and the rest of a call that was
/// read only is still not recorded by itself.
pub fn set_up(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    {
        let _guard = lock(&state.queue_lock);
        if let Err(e) = left::after_a_crash(&state.data_dir, state.owner().as_ref()) {
            eprintln!("[echoledger] a call that kept nothing is still open on the server, ended at the next start: {e}");
        }
    }
    let hand = Hand {
        app: app.clone(),
        link: Arc::default(),
        sound: Mutex::default(),
        words: Mutex::default(),
        call: Mutex::default(),
        shown: Mutex::default(),
        agreed: Mutex::default(),
        opened_in: Mutex::default(),
    };
    app.manage(Reading(Runner::new(hand, left::was_quiet(&state.data_dir))));
}

/// None in the moments before [`set_up`].
fn runner(app: &AppHandle) -> Option<&Runner<Hand>> {
    app.try_state::<Reading>().map(|reading| &reading.inner().0)
}

fn hand(app: &AppHandle) -> Option<&Hand> {
    runner(app).map(Runner::hands)
}

impl Hand {
    fn state(&self) -> tauri::State<'_, crate::AppState> {
        self.app.state::<crate::AppState>()
    }

    fn facts(&self) -> Facts {
        let (refused, at_ms) = {
            let agreed = lock(&self.agreed);
            (agreed.step.refused(), agreed.at_ms)
        };
        let offered = crate::ui_flags::cached(&self.state()).is_on(FLAG);
        lock(&self.shown).facts(Instant::now(), refused, at_ms, offered)
    }

    /// What was said of the last call goes.
    fn forget(&self) {
        let was = lock(&self.shown).forget();
        if was {
            self.tell();
        }
    }

    fn tell(&self) {
        let _ = self.app.emit_to(crate::overlay::call::CALL, EVENT, self.facts());
    }

    fn sound(&self, order: Sound) {
        let mut sound = lock(&self.sound);
        if sound.is_none() {
            let (orders, comes) = channel();
            let app = self.app.clone();
            match std::thread::Builder::new().name("el-read-only-sound".into()).spawn(move || devices(&app, &comes)) {
                Ok(_) => *sound = Some(orders),
                Err(e) => eprintln!("[echoledger] the sound of a call could not be opened: {e}"),
            }
        }
        let run = match order {
            Sound::Open(run) => Some(run),
            Sound::Close(_) => None,
        };
        let there = sound.as_ref().is_some_and(|sound| sound.send(order).is_ok());
        if !there {
            *sound = None;
            // Nobody opens it: said as an answer, after this step.
            if let Some(run) = run {
                let app = self.app.clone();
                tauri::async_runtime::spawn(async move {
                    if let Some(runner) = runner(&app) {
                        runner.does(|rules| rules.sound_failed(run));
                    }
                });
            }
        }
    }

    fn open_call(&self, run: u64) {
        let app = self.app.clone();
        tauri::async_runtime::spawn(async move {
            let state = app.state::<crate::AppState>();
            let opened = match state.api_signed_in() {
                Ok((api, sign_in)) => {
                    // Made for this start alone: sent once more after an answer that never came, it opens no second call.
                    let request = server::request(&uuid::Uuid::new_v4().to_string());
                    let mut answer = api.open_read_only(&request).await;
                    if matches!(answer, Err(AppError::Network(_))) {
                        answer = api.open_read_only(&request).await;
                    }
                    answer.map(|opened| (opened.call(), sign_in))
                }
                Err(e) => Err(e),
            };
            let Some(runner) = runner(&app) else { return };
            match opened {
                Ok(((call, keeps_nothing), sign_in)) => {
                    lock(&runner.hands().opened_in).push((call.clone(), sign_in));
                    runner.does(|rules| rules.call_opened(run, call, keeps_nothing));
                }
                Err(e) => runner.does(|rules| rules.call_refused(run, server::why(&e))),
            }
        });
    }

    fn note_call(&self, call: &str) {
        let state = self.state();
        let sign_in = lock(&self.opened_in).iter().find(|(id, _)| id == call).map(|(_, sign_in)| sign_in.clone()).unwrap_or_default();
        let _guard = lock(&state.queue_lock);
        // An account not known yet as it was asked for is the one here now, unless another one has signed in since.
        let owner = sign_in.owner.or_else(|| state.owner().filter(|_| sign_in.number == state.sign_in_number()));
        if let Err(e) = left::note(&state.data_dir, call, owner.as_ref()) {
            eprintln!("[echoledger] a call that keeps nothing could not be noted: {e}");
        }
    }

    fn end_call(&self, call: &str) {
        let state = self.state();
        let started = {
            let mut opened_in = lock(&self.opened_in);
            let at = opened_in.iter().position(|(id, _)| id == call);
            at.map(|at| opened_in.swap_remove(at).1)
        };
        {
            let _guard = lock(&state.queue_lock);
            if let Err(e) = left::over(&state.data_dir, call, &crate::actions::delete_for_locked(&state, started.as_ref())) {
                eprintln!("[echoledger] a call that kept nothing is ended on the server at the next start: {e}");
            }
        }
        state.upload_notify.notify_one();
    }
}

impl Hands for Hand {
    fn keep_quiet(&self, on: bool) -> bool {
        left::keep_quiet(&self.state().data_dir, on).inspect_err(|e| eprintln!("[echoledger] \"Read only\" could not be kept: {e}")).is_ok()
    }

    fn step(&self, step: Step) {
        match step {
            Step::AskForYes { .. } => {
                *lock(&self.agreed) = Agreed::default();
                self.link.hear_both();
            }
            Step::OpenCall { run } => self.open_call(run),
            Step::NoteCall { call } => self.note_call(&call),
            Step::OpenCaptions { run, call } => {
                *lock(&self.call) = Some((run, call));
                lock(&self.words).begin(run);
                self.state().stream.want(&self.app, Feature::ReadOnly);
                // Still there after a pause, or refused on the spot: then nothing of theirs changes any more.
                stream_changed(&self.app);
            }
            Step::OpenSound { run } => self.sound(Sound::Open(run)),
            Step::CloseSound { run } => self.sound(Sound::Close(run)),
            Step::HoldCaptions { .. } => self.state().stream.release(&self.app, Feature::ReadOnly),
            Step::CloseCaptions { .. } => {
                *lock(&self.call) = None;
                self.state().stream.end_read_only(&self.app);
                self.link.detach();
            }
            Step::ForgetWords => {
                if let Some(run) = lock(&self.words).forget() {
                    heard::ears().forget(&shared::read_only_name(run));
                }
            }
            Step::EndCall { call } => self.end_call(&call),
            Step::Say(why) => {
                lock(&self.shown).say(why);
                self.tell();
            }
        }
    }

    fn shows(&self, state: State, run: u64) {
        lock(&self.shown).stands(state, run);
        self.tell();
        crate::madad::look_again(&self.app);
    }
}

/// The devices' thread: it alone opens and closes them, in the order it is asked to.
fn devices(app: &AppHandle, orders: &Receiver<Sound>) {
    let Some(runner) = runner(app) else { return };
    let hand = runner.hands();
    let mut open: Option<(u64, CallSound)> = None;
    let mut missing = 0;
    loop {
        let order = if open.is_some() { orders.recv_timeout(LOOK_EVERY) } else { orders.recv().map_err(|_| RecvTimeoutError::Disconnected) };
        match order {
            Ok(Sound::Open(run)) => {
                // It may have ended on the way here.
                if !runner.look(|rules| rules.wants_sound(run)) {
                    continue;
                }
                open = None;
                missing = 0;
                let at = Instant::now();
                match CallSound::open(hand.link.clone()) {
                    Ok(sound) => {
                        open = Some((run, sound));
                        lock(&hand.shown).clock().go(at);
                        runner.does(|rules| rules.sound_open(run));
                    }
                    Err(e) => {
                        eprintln!("[echoledger] the sound of a call could not be opened: {e}");
                        runner.does(|rules| rules.sound_failed(run));
                    }
                }
            }
            Ok(Sound::Close(run)) => {
                if open.as_ref().is_some_and(|(its, _)| *its == run) {
                    open = None;
                    lock(&hand.shown).clock().stop(Instant::now());
                }
            }
            Err(RecvTimeoutError::Timeout) => {
                let Some((run, sound)) = &mut open else { continue };
                missing = if sound.other_side_failure().is_some() { missing + 1 } else { 0 };
                if missing > 0 {
                    sound.retry_other_side();
                }
                if missing > MISSING_AT_MOST {
                    let run = *run;
                    runner.does(|rules| rules.sound_failed(run));
                }
            }
            Err(RecvTimeoutError::Disconnected) => return,
        }
    }
}

// ---- The captions' stream (`stt::shared`) ------------------------------------------------------------------------------

/// The call to open captions for; none once it is over.
pub fn open_call(app: &AppHandle) -> Option<OpenCall> {
    let hand = hand(app)?;
    let (run, id) = lock(&hand.call).clone()?;
    let since_ms = lock(&hand.shown).clock().ms(Instant::now());
    Some(OpenCall { id, run, since_ms })
}

/// The captions' streams take both sides' sound from now on, if they are still the ones the stream is on.
pub fn hear(app: &AppHandle, streams: Senders, are_current: impl FnOnce() -> bool) {
    if let Some(hand) = hand(app)
        && are_current()
    {
        hand.link.attach(streams);
    }
}

/// The streams have ended: what is said until the next ones is heard by nobody.
pub fn unhear(app: &AppHandle) {
    if let Some(hand) = hand(app) {
        hand.link.detach();
    }
}

/// Something about the captions may have changed. Told under the stream's own order and also from within a step, so it is
/// only looked at once both are done.
pub fn stream_changed(app: &AppHandle) {
    if !is_on(app) {
        return;
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let Some(runner) = runner(&app) else { return };
        let stream = &app.state::<crate::AppState>().stream;
        let reads = runner.act(|rules| {
            let reads = stream.reads();
            (reads, rules.captions_stand(reads))
        });
        let translates = if reads == Reads::Live { app.state::<crate::AppState>().live.translates() } else { None };
        let hand = runner.hands();
        let is_news = {
            let mut shown = lock(&hand.shown);
            // Before both sides are heard too: the window says it from its first moment on.
            let is_plain = translates.is_some_and(|translates| shown.translated(translates));
            (shown.state() == State::Reading && shown.captions(reads == Reads::Live)) | is_plain
        };
        if is_news {
            hand.tell();
            crate::madad::look_again(&app);
        }
    });
}

/// How loud each side was from `from_ms` to `to_ms` (Unix time in ms).
pub fn levels(app: &AppHandle, from_ms: u64, to_ms: u64) -> [Option<f32>; 2] {
    hand(app).map_or([None, None], |hand| hand.link.levels_between(from_ms, to_ms))
}

/// A caption of start `run`: what became of it. The window gets its words from `stt::heard`.
pub fn heard(app: &AppHandle, run: u64, side: Channel, caption: &CaptionEvent, kept: Option<&seam::Said>) -> Became {
    let Some(hand) = hand(app) else { return Became::default() };
    lock(&hand.words).caption(run, side, caption, kept, now_ms(), &|from, to| hand.link.levels_between(from, to))
}

/// The half of a turn that a change of the stream cut and nothing followed.
pub fn cut_half(app: &AppHandle, run: u64, side: Channel, words: &seam::Words) -> Heard {
    let Some(hand) = hand(app) else { return Heard::Kept };
    lock(&hand.words).half(run, side, words, now_ms(), &|from, to| hand.link.levels_between(from, to))
}

// ---- What the rest of the app asks -------------------------------------------------------------------------------------

/// From the choice to the end. It never waits for the rules, so a step may ask it too.
pub fn is_on(app: &AppHandle) -> bool {
    hand(app).is_some_and(|hand| lock(&hand.shown).state() != State::Off)
}

/// The call that is read now, for its record (`madad`).
pub struct Read {
    /// The name its words have (`stt::heard`).
    pub name: String,
    /// Nobody is heard: paused, or everything opens again after a pause.
    pub paused: bool,
    pub elapsed_ms: u64,
    /// Its captions are there; else they connect again.
    pub captions: bool,
}

/// None before both sides were heard, and once it is over.
pub fn now(app: &AppHandle) -> Option<Read> {
    let hand = hand(app)?;
    let run = lock(&hand.call).as_ref()?.0;
    let mut shown = lock(&hand.shown);
    shown.was_heard().then(|| Read {
        name: shared::read_only_name(run),
        paused: shown.state() != State::Reading,
        elapsed_ms: shown.clock().ms(Instant::now()),
        captions: shown.has_captions(),
    })
}

/// Something wants to record (`start_log::current`: who). True: it may. Else a call is read only, and the window asks the
/// person whether it is to be recorded instead; or it was, and nothing records the rest of it by itself.
pub fn may_record(app: &AppHandle) -> bool {
    let Some(runner) = runner(app) else { return true };
    match runner.act(|rules| (rules.record(crate::start_log::current()), Vec::new())) {
        Record::Go => {
            runner.hands().forget();
            true
        }
        Record::StayQuiet => false,
        Record::AskFirst => {
            let hand = runner.hands();
            lock(&hand.shown).ask(true);
            hand.tell();
            crate::overlay::call::ask_for_it();
            false
        }
    }
}

/// It ends, if it is on: a recording runs, sign-out, the app quits, the window is gone. It waits for the rules, so a choice
/// that is made at the same moment has either seen the recording or is ended here.
pub fn end(app: &AppHandle) {
    if let Some(runner) = runner(app) {
        runner.does(super::ReadOnly::end);
    }
}

/// The call window is gone: nobody reads any more, and a window that is opened later says nothing of this call.
pub fn window_gone(app: &AppHandle) {
    end(app);
    if let Some(hand) = hand(app) {
        hand.forget();
    }
}

/// Follows the switch: turned off for this person, a call that is read ends. The window offers it, or no more.
pub fn follow_flag(app: &AppHandle, on: bool) {
    if !on {
        end(app);
    }
    if let Some(hand) = hand(app) {
        hand.tell();
    }
}

/// Each time the app looks for calls: the apps that use the microphone for one. A call that is read ends with its own.
pub fn calls_seen(app: &AppHandle, apps: &[u32], now_ms: u64) {
    if let Some(runner) = runner(app) {
        runner.does(|rules| rules.calls_seen(apps, now_ms));
    }
}

// ---- The window --------------------------------------------------------------------------------------------------------

/// What the window's page asks for.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Does {
    /// How it stands.
    Look,
    /// "Read only" is chosen.
    Choose,
    /// Everybody said yes, in start `run`.
    Yes,
    /// Somebody said no; and asked again.
    No,
    AskAgain,
    Pause,
    GoOn,
    /// Stop; "Record" is chosen instead before it began; somebody said no during the call.
    End,
    /// "Go on reading".
    KeepReading,
    /// "Stop and ask them": it ends, and the call may be recorded.
    StopAndRecord,
}

/// "Your voice" and "Their voice" in a call that is read only: a side that is off goes to nobody. False when none is read now.
pub fn mute(app: &AppHandle, side: Channel, off: bool) -> bool {
    let Some(hand) = hand(app) else { return false };
    let call = lock(&hand.call);
    if call.is_some() {
        hand.link.keep_quiet(side, off);
    }
    call.is_some()
}

/// Which sides are off in the call that is read now; None when none is.
pub fn muted(app: &AppHandle) -> Option<[bool; 2]> {
    let hand = hand(app)?;
    let call = lock(&hand.call);
    call.as_ref().map(|_| hand.link.quiet())
}

/// The call window's buttons for it. The answer is how it stands right after; what changes later comes as [`EVENT`].
#[tauri::command]
pub async fn read_only(window: WebviewWindow, does: Does, run: Option<u64>) -> AppResult<Facts> {
    if window.label() != crate::overlay::call::CALL {
        return Err(AppError::msg("Only the call window can do that."));
    }
    let app = window.app_handle().clone();
    // With EchoLedger locked nobody starts to listen. To stop is never refused.
    if matches!(does, Does::Choose | Does::Yes | Does::GoOn) && app.state::<crate::AppState>().lock.is_locked() {
        return Err(AppError::msg("EchoLedger is locked."));
    }
    let Some(runner) = runner(&app) else { return Err(AppError::msg("Only the call window can do that.")) };
    let hand = runner.hands();
    match does {
        Does::Look => {}
        Does::Choose => choose(&app, runner),
        Does::Yes => {
            // Inside the rules' lock, as the no: of two presses the later one counts.
            runner.does(|rules| {
                // The number is the one the page showed: a yes to an earlier question, or a second one, does nothing.
                let Some(run) = run.filter(|run| *run == rules.run() && rules.state() == State::WaitingForYes) else { return Vec::new() };
                let mut agreed = lock(&hand.agreed);
                let at_ms = now_ms();
                agreed.step.everybody_said_yes(Question::Translate, at_ms);
                let yes = agreed.step.take_yes();
                if !said_yes::may_start(true, Kind::ReadOnly, yes.as_ref()) {
                    return Vec::new();
                }
                agreed.at_ms = Some(at_ms);
                rules.yes(run)
            });
        }
        Does::No => runner.does(|rules| {
            lock(&hand.agreed).step.someone_said_no();
            rules.no()
        }),
        Does::AskAgain => lock(&hand.agreed).step.ask_again(),
        Does::Pause => runner.does(super::ReadOnly::pause),
        Does::GoOn => runner.does(super::ReadOnly::go_on),
        // Nothing records by itself after it either: the window asks everybody first.
        Does::End | Does::StopAndRecord => runner.does(super::ReadOnly::end),
        Does::KeepReading => lock(&hand.shown).ask(false),
    }
    Ok(hand.facts())
}

fn choose(app: &AppHandle, runner: &Runner<Hand>) {
    let state = app.state::<crate::AppState>();
    // A viewer may open no call at all, so none that keeps nothing either.
    let off = !crate::ui_flags::cached(&state).is_on(FLAG) || !state.is_paired() || state.viewer_refusal().is_some();
    runner.does(|rules| {
        if off {
            return if rules.is_on() { Vec::new() } else { vec![Step::Say(Why::TurnedOff)] };
        }
        let recording = state.capture.is_recording() || state.recording_switch.load(Ordering::SeqCst);
        rules.choose(Running { recording, assistant: state.assist.session_id().is_some() })
    });
}
