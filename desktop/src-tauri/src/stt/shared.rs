//! The one live stream of the running recording (PILL-05): carries out [`StreamPlan`]'s steps with the caption sockets
//! of [`super::LiveCaptions`], ticks its timers, notices sleep, and tells the caption window where it stands in calm
//! words. Captions and Live Assist subscribe with [`SharedStream::want`] and [`SharedStream::release`]; the recording's
//! end ends it ([`SharedStream::end`]). The recording itself never depends on it.

use std::sync::atomic::{AtomicBool, AtomicU8, AtomicU64, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use tauri::{AppHandle, Manager};

use super::RunHooks;
use super::captions::{CaptionEvent, CaptionHub, PlanOffer};
use super::one_stream::{Ended, Feature, Phase, Reads, Shown, Step, StreamPlan, UNAVAILABLE, classify, message, refusal_kind};
use super::practice_mic::PracticeRelay;
use crate::audio::RecordingMode;
use crate::audio::live_feed::LiveSink;
use crate::audio::sleep::{SleepClock, SystemClock};
use crate::audio::types::Channel;
use crate::error::AppError;

/// The windows that show live captions.
pub const TARGETS: &[&str] = &[crate::overlay::OVERLAY, "main"];

/// An open whose run the stream has moved on from, or whose recording has ended (never shown).
pub const STALE_RUN: &str = "This caption run has ended.";

/// The run a practice's words belong to (V23-08): no recording, so its turns go to Live Assist only (`on_caption`).
pub const PRACTICE_RUN: &str = "practice";

/// The runs of a call that is read only (`read_only`) have this name with the number of its start: no recording either,
/// so their words go to the call's window and nowhere else (`read_only::app::heard`).
const READ_ONLY_RUN: &str = "read-only:";

/// The name of the runs of start `run` of "Read only".
pub fn read_only_name(run: u64) -> String {
    format!("{READ_ONLY_RUN}{run}")
}

/// The start of "Read only" that `recording` names; none for a recording and for a practice.
pub fn read_only_run(recording: &str) -> Option<u64> {
    recording.strip_prefix(READ_ONLY_RUN)?.parse().ok()
}

/// How long the language chip rests before the stream reopens in the new language (a few clicks through the
/// languages reopen it once).
pub const LANGUAGE_SETTLE: Duration = Duration::from_millis(1_500);

/// More than this asleep between two ticks: the computer slept, so the session is ended and reopened.
const SLEPT: Duration = Duration::from_secs(2);

/// The longest the server's queue may hold a start back before it is asked again.
const MAX_QUEUE_WAIT: Duration = Duration::from_secs(60);

/// What carrying out the plan does outside it: the provider sockets, the capture and the windows. The app does it
/// ([`AppHandle`]); tests record it.
pub trait Carrier {
    /// The running recording (its reference), if any.
    fn recording(&self) -> Option<String>;
    /// Ends the run registered with the sockets: `end` moves the stream's number on under the sockets' lock and returns
    /// the run it ends (a newer run is never ended by it).
    fn terminate(&self, end: &dyn Fn() -> u64);
    /// [`Carrier::terminate`] for a run that broke and is followed by another: what is said meanwhile is kept in memory
    /// for it, until it goes on there or [`Carrier::forget_sound`].
    fn terminate_and_keep(&self, end: &dyn Fn() -> u64) {
        self.terminate(end);
    }
    /// The next run waits for an engine with room, also when none ever ran: up to a minute of what is said is kept for it.
    /// After [`Carrier::terminate_and_keep`].
    fn wait_for_room(&self) {}
    /// Nobody waits for the next run any more: what was kept for it goes, and nothing more is kept. A run that has its
    /// sound already goes on.
    fn forget_sound(&self) {}
    /// Opens run `generation` (server session, token, sockets), its audio behind `gate`; with `fallback` its token asks
    /// for Soniox (CA-A9, [`StreamPlan::fallback`]). A failure comes back through [`SharedStream::open_failed`], the
    /// provider's Begin through [`SharedStream::started`].
    fn open(&self, generation: u64, gate: Arc<AtomicBool>, fallback: bool);
    /// Tells the caption windows where the stream stands (`line` is none while live; nothing reaches them while
    /// captions are off).
    fn announce(&self, shown: Shown, line: Option<String>);
    /// Tells the server the kind of a provider's refusal and the feature it hit (never the provider's words).
    fn refused(&self, kind: &'static str, source: super::RefusalSource);
    /// Tells the Live Assist card that the words of the call can't reach it ([`assist_trouble`]'s code), so a session
    /// never runs silently with no words.
    fn assist_trouble(&self, code: &'static str);
    /// Tells the Live Assist card that the words of the call reach it again (after [`Carrier::assist_trouble`] or
    /// [`Carrier::assist_starting`]).
    fn assist_hearing(&self);
    /// Tells the Live Assist card that the provider's limit on new sessions holds the first start back (CA-A9): it says
    /// "Starting…" while the stream keeps trying, never a failure.
    fn assist_starting(&self) {}
    /// Milliseconds since the practice started (where audio kept through a change of language starts).
    fn practice_ms(&self) -> u64 {
        0
    }
    /// Starts the stream's once-a-second ticker: [`SharedStream::tick`] until it answers false.
    fn start_ticking(&self);
    /// The server refused practice's speech token for good ([`PracticeStop`]): the practice `practice` (the session its
    /// token was asked for, none when it had none) stops or is parked, with its own line on the card; a session started
    /// meanwhile goes on. The stream has stopped already and never asks for another token.
    fn practice_stopped(&self, _stop: PracticeStop, _practice: Option<String>) {}
    /// Where the stream stands may have changed for a call that is read only. Told under the stream's order: whoever hears
    /// it looks at [`SharedStream::reads`] later, never from here.
    fn read_only_changed(&self) {}
}

#[derive(Default)]
pub struct SharedStream {
    /// Held from deciding a change of the plan until its steps are carried out, so two callers' steps never run in the
    /// reverse order of their deciding (a late Terminate ending the newer run and leaving "Connecting…" for ever, or an
    /// Open carried out after the recording's end).
    order: Mutex<()>,
    plan: Mutex<StreamPlan>,
    /// The current run's number: ends and Begins of older runs are ignored.
    generation: AtomicU64,
    /// The current run's audio gate.
    audio: Mutex<Arc<AtomicBool>>,
    /// A recording's run broke, and the one that follows goes on where it stopped (BW-169).
    broke: AtomicBool,
    /// Up to where each side of a recording has finished lines (ms, index [`Channel::index`]).
    heard: Mutex<(String, [u64; 2])>,
    ticking: AtomicBool,
    /// A sentence of the server's own (the monthly limit, captions off in admin) shown instead of "aren't available",
    /// and what the Live Assist card says for it.
    note: Mutex<Option<String>>,
    trouble: Mutex<Option<&'static str>>,
    /// With a refusal for the plan that stands: the plan that has it, offered in the caption window (See plans).
    plan_offer: Mutex<Option<PlanOffer>>,
    /// The Live Assist card has been told the stream is unavailable (once, until it is live again, when the card is
    /// told it hears the call, or until Live Assist or the recording ends).
    assist_told: AtomicBool,
    /// The card was told the stream is starting (CA-A9): told once, and "hearing" when it goes live.
    assist_starting_told: AtomicBool,
    /// The kinds of refusal told to the server for a recording: each once a recording, however often its tries meet it.
    reported: Mutex<(Option<String>, Vec<&'static str>)>,
    /// The recording whose end has been carried out: a want that comes late for it (the end runs before the capture
    /// stops) opens nothing.
    ended_for: Mutex<Option<String>>,
    language_changes: AtomicU64,
    /// Practice's microphone (V23-08, `audio::mic_only`) and its way to the run's socket: open while its run is,
    /// stopped with it; kept through a change of language (V23-23), its audio from the gap given to the new run. It
    /// fails closed: stopped whenever no practice run is open or opening for it (see [`SharedStream::guard_practice_mic`]).
    practice_mic: Mutex<Option<HeldMic>>,
    /// Practice microphones taken off while the stream's order was held: stopped once it is let go (a microphone's
    /// stop never waits under the stream's lock).
    retired: Mutex<Vec<Box<dyn PracticeMic>>>,
    /// The next Terminate is a change of practice's language: its microphone stays on, its audio kept for the new run.
    practice_keep_mic: AtomicBool,
    /// Why practice's microphone is held back ([`PracticeHold`] bits: its card muted or paused, the question read
    /// aloud): the run stays open and only KeepAlive goes, so nothing is heard while the person isn't answering, until
    /// the hold passes [`super::one_stream::LINGER`] (then the run ends, and a new one opens when it hears again).
    practice_held: AtomicU8,
    /// The language practice's run listens in while it isn't the person's own (V23-23's Say it in Urdu first); none:
    /// the recordings' language.
    practice_language: Mutex<Option<String>>,
    /// Call Assistant's start beside this recording, for captions its plan gives only during that session
    /// ([`AssistGate`]).
    assist_gate: Mutex<AssistGate>,
}

/// Call Assistant's start beside the recording, for its captions (API 2.0.0-ch). A plan without live captions gives them
/// during the person's own Call Assistant session only, and the app asks for the captions' token before that session
/// exists (the session is started beside the recording's open server session). So a refusal for the plan
/// (`403 feature_not_in_plan`) waits, saying "Starting…", while a start is on its way, and is asked again once the
/// session has started; a run asked before the session started is asked again too, once. The next refusal is final:
/// no loop, and the recording always continues.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub enum AssistGate {
    /// No start on its way, and none started that a refused run was asked before.
    #[default]
    Closed,
    /// A start is on its way. `held`: the refusal that waits for its answer.
    Starting { held: Option<HeldRefusal> },
    /// The start's session began at `at`: a run asked before then and refused for the plan is asked again, once.
    Started { at: Instant },
}

/// A refusal for the plan held back while Call Assistant starts: the sentence it shows and the card's code when it
/// stands.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct HeldRefusal {
    pub note: Option<String>,
    pub trouble: &'static str,
    pub offer: Option<PlanOffer>,
}

/// What a run refused for the plan does ([`AssistGate::refused`]).
#[derive(Debug, PartialEq, Eq)]
pub enum PlanRefusal {
    /// A Call Assistant start is on its way: wait for its answer.
    Wait,
    /// It was asked before the session started: ask once more.
    AskAgain,
    /// The plan has no captions now: say so, and stop asking.
    Final,
}

/// How long a refusal for the plan waits for Call Assistant's start: its answer asks again at once; one that takes longer
/// (the busy minute, CA-A9) is asked again after this.
pub const ASSIST_START_WAIT: Duration = Duration::from_secs(90);

impl AssistGate {
    /// A start is on its way.
    pub fn starting(&mut self) {
        *self = Self::Starting { held: None };
    }

    /// The start's session began at `now`. True when a refusal waited for it: those captions are asked for again now.
    pub fn started(&mut self, now: Instant) -> bool {
        let held = matches!(self, Self::Starting { held: Some(_) });
        *self = if held { Self::Closed } else { Self::Started { at: now } };
        held
    }

    /// The start failed (refused, stopped, another session active, the call gone): the refusal that waited for it
    /// stands.
    pub fn failed(&mut self) -> Option<HeldRefusal> {
        match std::mem::take(self) {
            Self::Starting { held } => held,
            other => {
                *self = other;
                None
            }
        }
    }

    /// A run whose token was asked for at `asked_at` was refused for the plan.
    pub fn refused(&mut self, asked_at: Option<Instant>, refusal: HeldRefusal) -> PlanRefusal {
        match self {
            Self::Starting { held } => {
                *held = Some(refusal);
                PlanRefusal::Wait
            }
            Self::Started { at } if asked_at.is_some_and(|asked| asked < *at) => {
                *self = Self::Closed;
                PlanRefusal::AskAgain
            }
            _ => {
                *self = Self::Closed;
                PlanRefusal::Final
            }
        }
    }
}

/// The language practice listens in while the person answers in Urdu first (V23-23): Urdu with English, which the
/// server steers the engine to together (code switching). Automatic would read as the account's language there.
pub const PRACTICE_URDU_LANGUAGE: &str = "ur";

/// How long practice's microphone may wait parked for the new run after a change of language: then it stops, and the
/// audio kept for the gap goes with it.
pub const PRACTICE_PARK_MAX: Duration = Duration::from_secs(10);

/// Practice's microphone as the stream holds it: the device's (`audio::MicStream`), or a test's.
pub trait PracticeMic: Send {
    fn stop(self: Box<Self>);
}

impl PracticeMic for crate::audio::MicStream {
    fn stop(self: Box<Self>) {
        crate::audio::MicStream::stop(*self);
    }
}

/// Practice's microphone, its relay, and since when it waits parked for a new run.
struct HeldMic {
    mic: Box<dyn PracticeMic>,
    relay: Arc<PracticeRelay>,
    parked_at: Option<Instant>,
}

/// What a practice run's socket gets of the microphone ([`SharedStream::resume_practice_mic`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Resume {
    /// The microphone parked through a change of language, its gap's audio first.
    Resumed,
    /// None parked: a new one opens.
    OpenNew,
    /// Nothing: the run is no longer the stream's, practice ended, or its socket closed already.
    Gone,
}

/// Why practice's microphone is held back; it hears again once no reason is left.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum PracticeHold {
    /// The card is muted or paused.
    Quiet = 1,
    /// The question is being read aloud (V23-23): the voice is never heard as the person's answer.
    Voice = 2,
}

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(|p| p.into_inner())
}

impl SharedStream {
    fn plan(&self) -> MutexGuard<'_, StreamPlan> {
        lock(&self.plan)
    }

    /// How the captions of the call that is read only stand.
    pub fn reads(&self) -> Reads {
        self.plan().reads()
    }

    /// Live captions are on (whatever the connection is doing).
    pub fn captions_on(&self) -> bool {
        self.plan().wants(Feature::Captions)
    }

    pub fn shown(&self, feature: Feature) -> Shown {
        self.plan().shown(feature)
    }

    /// The engine that refused the last run as full, for the next token to name.
    pub fn refused_by(&self) -> Option<String> {
        self.plan().refused_by().map(str::to_string)
    }

    /// The token of the run the stream is on came: whether the server has another engine should this one refuse the
    /// stream. Asked under the sockets' lock, so never with this stream's order lock, which an end takes before that one.
    pub fn other_engine(&self, can_take_over: Option<bool>) {
        self.plan().other_engine(can_take_over);
    }

    /// Whether another engine stands behind the one of run `generation`: said with its token, and by a run that took over
    /// unseen when it ends. A run the stream has moved on from says nothing.
    pub fn falls_back(&self, generation: u64, yes: bool) {
        if self.is_current(generation) {
            self.plan().falls_back(yes.then(Instant::now));
        }
    }

    /// Run `generation` is the one the stream is on.
    pub fn is_current(&self, generation: u64) -> bool {
        self.generation.load(Ordering::SeqCst) == generation
    }

    /// Decides a change of the plan and carries its steps out under one lock. True when there were steps.
    fn change(&self, app: &impl Carrier, decide: impl FnOnce(&mut StreamPlan) -> Vec<Step>) -> bool {
        let any = {
            let _order = lock(&self.order);
            let steps = decide(&mut self.plan());
            let any = !steps.is_empty();
            self.apply(app, steps);
            any
        };
        self.stop_retired();
        any
    }

    /// [`Self::change`] for news of run `generation`: nothing once the stream has moved on from it (checked under the
    /// same lock, so the run cannot change between the check and the steps). True when it was the current run.
    fn change_for(&self, app: &impl Carrier, generation: u64, decide: impl FnOnce(&mut StreamPlan) -> Vec<Step>) -> bool {
        let current = {
            let _order = lock(&self.order);
            let current = self.is_current(generation);
            if current {
                let steps = decide(&mut self.plan());
                self.apply(app, steps);
            }
            current
        };
        self.stop_retired();
        current
    }

    /// `feature` needs the stream: the session that runs (or lingers) is used, else one opens. Nothing opens for a
    /// recording that has ended (or with none). Practice and "Read only" are the other way round: only while no recording
    /// runs, each alone; a recording's feature that comes meanwhile ends their run first (its own opens then).
    pub fn want(&self, app: &impl Carrier, feature: Feature) {
        let recording = app.recording();
        if feature == Feature::Practice {
            // A new practice starts heard, in the recordings' language.
            self.practice_held.store(0, Ordering::SeqCst);
            *lock(&self.practice_language) = None;
            self.practice_keep_mic.store(false, Ordering::SeqCst);
        }
        self.change(app, |plan| want_steps(plan, feature, recording.as_deref(), lock(&self.ended_for).as_deref(), Instant::now()).inspect(|_| self.forget_note()).unwrap_or_default());
    }

    /// Practice no longer listens (it ended, its card closed): with nothing else on the stream, the run ends at once,
    /// so the microphone is never on longer than the practice.
    pub fn end_practice(&self, app: &impl Carrier) {
        // Its end always stops the microphone.
        self.practice_keep_mic.store(false, Ordering::SeqCst);
        self.change(app, |plan| {
            if !plan.wants(Feature::Practice) {
                return Vec::new();
            }
            let steps = plan.release(Feature::Practice, Instant::now());
            if plan.listening() { steps } else { plan.stop() }
        });
        // Whatever the steps were (a run already ended, a reopen still waiting): the microphone stops now.
        self.stop_practice_mic();
        self.practice_held.store(0, Ordering::SeqCst);
        *lock(&self.practice_language) = None;
    }

    /// The call that was read only is over: its run ends at once, also one that lingers through a pause.
    pub fn end_read_only(&self, app: &impl Carrier) {
        self.change(app, |plan| {
            plan.release(Feature::ReadOnly, Instant::now());
            if plan.listening() { Vec::new() } else { plan.stop() }
        });
    }

    /// Practice listens in `language` from now on (none: the recordings' language): its run reopens in it at once when
    /// it changed. Its microphone stays on through the gap, the audio kept for the new run (nothing said is lost), and
    /// the card says it starts until the new run hears (then "hearing", as after the speech engine's busy minute).
    /// Nothing for a call's stream.
    pub fn set_practice_language(&self, app: &impl Carrier, language: Option<String>) {
        if !self.practicing() {
            return;
        }
        {
            let mut now = lock(&self.practice_language);
            if *now == language {
                return;
            }
            *now = language;
        }
        {
            let _order = lock(&self.order);
            let steps = self.plan().restart(Instant::now());
            if steps.is_empty() {
                return;
            }
            // Kept through the gap only when a run ends here: a restart that ends none (nothing open yet) leaves no flag
            // for a later, unrelated end to keep the microphone by.
            if steps.contains(&Step::Terminate) {
                self.practice_keep_mic.store(true, Ordering::SeqCst);
            }
            if !self.assist_starting_told.swap(true, Ordering::SeqCst) {
                app.assist_starting();
            }
            self.apply(app, steps);
        }
        self.stop_retired();
    }

    /// The language practice's run listens in while it isn't the recordings' one.
    pub fn practice_language(&self) -> Option<String> {
        lock(&self.practice_language).clone()
    }

    /// Practice wants the stream now (its run opens on the microphone alone).
    pub fn practicing(&self) -> bool {
        self.plan().wants(Feature::Practice)
    }

    /// "Read only" wants the stream now (its run opens for both sides of a call nobody records).
    pub fn reading_only(&self) -> bool {
        self.plan().wants(Feature::ReadOnly)
    }

    /// A recording's feature (captions, a call's Live Assist) wants the stream.
    pub fn call_wants(&self) -> bool {
        let plan = self.plan();
        plan.wants(Feature::Captions) || plan.wants(Feature::Assist)
    }

    /// Holds practice's microphone back for `reason` (`held`), or lets that reason go: it hears again once none is
    /// left. Its run stays open meanwhile (KeepAlive only), so an answer soon after is heard at once, until the hold
    /// passes [`super::one_stream::LINGER`]: the run ends then, its microphone with it ([`StreamPlan::hold_practice`]),
    /// and hearing again opens a new one, the card saying it starts until that hears (as after a change of language).
    /// Nothing changes for a call's stream.
    pub fn hold_practice(&self, app: &impl Carrier, reason: PracticeHold, held: bool) {
        {
            let _order = lock(&self.order);
            let bit = reason as u8;
            if held {
                self.practice_held.fetch_or(bit, Ordering::SeqCst);
            } else {
                self.practice_held.fetch_and(!bit, Ordering::SeqCst);
            }
            let (listening, reopened, steps) = {
                let mut plan = self.plan();
                let ended = plan.phase() == Phase::Idle;
                let steps = plan.hold_practice(self.practice_held.load(Ordering::SeqCst) != 0, Instant::now());
                (plan.listening(), ended && plan.phase() != Phase::Idle, steps)
            };
            let open = self.audio_open(listening);
            lock(&self.audio).store(open, Ordering::SeqCst);
            if reopened {
                if !self.assist_starting_told.swap(true, Ordering::SeqCst) {
                    app.assist_starting();
                }
                self.apply(app, steps);
            }
        }
        self.stop_retired();
    }

    /// Practice's microphone is held back now.
    pub fn practice_held(&self) -> bool {
        self.practice_held.load(Ordering::SeqCst) != 0 && self.practicing()
    }

    /// Whether the audio goes to the provider while the plan is `listening`: not while practice's microphone is held.
    fn audio_open(&self, listening: bool) -> bool {
        listening && !self.practice_held()
    }

    /// Practice's microphone into `sink`, the socket of run `generation`: the one kept through a change of language gives
    /// the gap's audio first; else a new one opens, outside the stream's lock (the device may take its time), and is put
    /// in place only while that run is still the stream's ([`Self::place_practice_mic`]).
    pub fn practice_mic_into(&self, app: &AppHandle, generation: u64, sink: tokio::sync::mpsc::UnboundedSender<Vec<u8>>) -> Result<(), AppError> {
        match self.resume_practice_mic(generation, sink.clone()) {
            Resume::Resumed | Resume::Gone => return Ok(()),
            Resume::OpenNew => {}
        }
        let relay = Arc::new(PracticeRelay::new(sink));
        let (chunks, mut from_mic) = tokio::sync::mpsc::unbounded_channel();
        let mic = crate::audio::mic_only::open(chunks, None)?;
        let (to, app) = (relay.clone(), app.clone());
        // Until the microphone stops (its thread drops the sender).
        tauri::async_runtime::spawn(async move {
            while let Some(chunk) = from_mic.recv().await {
                to.push(chunk, app.state::<crate::AppState>().stream.practice_held());
            }
        });
        self.place_practice_mic(generation, Box::new(mic), relay);
        Ok(())
    }

    /// Run `generation` is the stream's and practice wants it (asked under the order lock, so neither changes meanwhile).
    fn runs_practice(&self, generation: u64) -> bool {
        self.is_current(generation) && self.plan().wants(Feature::Practice)
    }

    /// Puts `mic` (its audio through `relay`) in place for run `generation`, under the stream's order lock: only while
    /// that run is the stream's and practice still wants it, any earlier microphone stopping. Else it stops at once (the
    /// practice ended, or a newer run took over, while it opened: what that has stays as it is). True when put in place.
    pub fn place_practice_mic(&self, generation: u64, mic: Box<dyn PracticeMic>, relay: Arc<PracticeRelay>) -> bool {
        let placed = {
            let _order = lock(&self.order);
            if self.runs_practice(generation) {
                let earlier = lock(&self.practice_mic).replace(HeldMic { mic, relay, parked_at: None });
                if let Some(earlier) = earlier {
                    lock(&self.retired).push(earlier.mic);
                }
                true
            } else {
                lock(&self.retired).push(mic);
                false
            }
        };
        self.stop_retired();
        placed
    }

    /// Run `generation`'s socket gets the microphone parked through a change of language, under the stream's order lock:
    /// the gap's audio first, then the microphone as it comes.
    pub fn resume_practice_mic(&self, generation: u64, sink: tokio::sync::mpsc::UnboundedSender<Vec<u8>>) -> Resume {
        let _order = lock(&self.order);
        if !self.runs_practice(generation) {
            return Resume::Gone;
        }
        let mut held = lock(&self.practice_mic);
        let Some(held) = held.as_mut().filter(|h| h.parked_at.is_some()) else { return Resume::OpenNew };
        // Its socket closed already: the microphone stays parked, under the cap ([`PRACTICE_PARK_MAX`]), until the run's
        // end stops it.
        if !held.relay.resume(sink) {
            return Resume::Gone;
        }
        held.parked_at = None;
        Resume::Resumed
    }

    /// Practice's run ends for one in another language (`now_ms` since the practice started, at `at`): its microphone
    /// stays on, its audio kept for the new run, for [`PRACTICE_PARK_MAX`] at most.
    fn park_practice_mic(&self, now_ms: u64, at: Instant) {
        if let Some(held) = lock(&self.practice_mic).as_mut() {
            held.relay.park(now_ms);
            held.parked_at.get_or_insert(at);
        }
    }

    /// Where the audio kept for the new run starts (milliseconds since the practice started), while it waits.
    pub fn practice_parked_since(&self) -> Option<u64> {
        lock(&self.practice_mic).as_ref().filter(|h| h.parked_at.is_some()).and_then(|h| h.relay.parked_since())
    }

    /// Practice's microphone is on (open, or parked for a new run).
    pub fn practice_mic_on(&self) -> bool {
        lock(&self.practice_mic).is_some()
    }

    /// Stops practice's microphone (its run ended); the audio kept for a gap goes with it, and no later Terminate keeps
    /// one.
    pub fn stop_practice_mic(&self) {
        self.retire_practice_mic();
        self.stop_retired();
    }

    /// Takes practice's microphone off now (nothing more of it goes anywhere: its relay and kept audio are dropped); it
    /// stops at [`Self::stop_retired`], once the stream's order is let go.
    fn retire_practice_mic(&self) {
        self.practice_keep_mic.store(false, Ordering::SeqCst);
        let held = lock(&self.practice_mic).take();
        if let Some(held) = held {
            lock(&self.retired).push(held.mic);
        }
    }

    /// Stops the microphones taken off (never under the stream's order lock).
    fn stop_retired(&self) {
        let retired = std::mem::take(&mut *lock(&self.retired));
        for mic in retired {
            mic.stop();
        }
    }

    /// Fails closed (`now`): practice's microphone stops when no practice run is open or opening for it (practice not
    /// wanted, the stream idle or given up), and when it has waited parked longer than [`PRACTICE_PARK_MAX`].
    fn guard_practice_mic(&self, now: Instant) {
        let (wanted, phase) = {
            let plan = self.plan();
            (plan.wants(Feature::Practice), plan.phase())
        };
        let parked_too_long = lock(&self.practice_mic).as_ref().and_then(|h| h.parked_at).is_some_and(|at| now.saturating_duration_since(at) >= PRACTICE_PARK_MAX);
        if !wanted || matches!(phase, Phase::Idle | Phase::GaveUp) || parked_too_long {
            self.retire_practice_mic();
        }
    }

    /// `feature` no longer needs the stream: the last one keeps the audio back and the session ends a minute later
    /// unless something wants it again.
    pub fn release(&self, app: &impl Carrier, feature: Feature) {
        self.change(app, |plan| plan.release(feature, Instant::now()));
    }

    /// The caption window's Retry.
    pub fn retry(&self, app: &impl Carrier) {
        self.change(app, |plan| {
            self.forget_note();
            plan.retry(Instant::now())
        });
    }

    /// The recording ended (stop, discard, quit): the session ends now. True when one was open or opening.
    pub fn end(&self, app: &impl Carrier) -> bool {
        let recording = app.recording();
        self.change(app, |plan| {
            *lock(&self.ended_for) = recording;
            *lock(&self.assist_gate) = AssistGate::Closed;
            self.forget_note();
            plan.stop()
        })
    }

    /// Whether the end of `recording` has begun ([`Self::end`]): its last words may still be on their way, and until they are
    /// there it still counts as running.
    pub fn ended(&self, recording: &str) -> bool {
        lock(&self.ended_for).as_deref() == Some(recording)
    }

    /// Call Assistant is starting beside the recording: captions refused for the plan meanwhile wait for its answer
    /// ([`AssistGate`]).
    pub fn assist_starting(&self) {
        lock(&self.assist_gate).starting();
    }

    /// Call Assistant's session has started (before it listens to the stream): captions refused for the plan while it
    /// started, or refused for good before it and still on, are asked for again now, once.
    pub fn assist_started(&self, app: &impl Carrier) {
        self.change(app, |plan| {
            let now = Instant::now();
            let held = lock(&self.assist_gate).started(now);
            if held || (plan.wants(Feature::Captions) && plan.phase() == Phase::GaveUp) {
                self.forget_note();
                plan.retry(now)
            } else {
                Vec::new()
            }
        });
    }

    /// Call Assistant's start failed: a refusal for the plan that waited for it stands now (its sentence shown once).
    pub fn assist_failed(&self, app: &impl Carrier) {
        let Some(held) = lock(&self.assist_gate).failed() else {
            return;
        };
        self.change(app, |plan| {
            *lock(&self.note) = held.note;
            *lock(&self.trouble) = Some(held.trouble);
            *lock(&self.plan_offer) = held.offer;
            plan.gave_up()
        });
    }

    /// The recording's language changed: once the chip has rested, the session reopens in it (within the start window).
    pub fn language_changed(&self, app: &AppHandle) {
        let change = self.language_changes.fetch_add(1, Ordering::SeqCst) + 1;
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            tokio::time::sleep(LANGUAGE_SETTLE).await;
            let stream = &app.state::<crate::AppState>().stream;
            if stream.language_changes.load(Ordering::SeqCst) == change {
                stream.change(&app, |plan| plan.restart(Instant::now()));
            }
        });
    }

    /// The provider started run `generation` (its Begin): every socket of the run has.
    pub fn started(&self, app: &impl Carrier, generation: u64) {
        self.change_for(app, generation, |plan| {
            self.broke.store(false, Ordering::SeqCst);
            plan.started(Instant::now())
        });
    }

    /// One socket of run `generation` started and another has not yet ([`StreamPlan::started_some`]: live, its busy
    /// refusals still counting toward Soniox).
    pub fn started_some(&self, app: &impl Carrier, generation: u64) {
        self.change_for(app, generation, |plan| {
            self.broke.store(false, Ordering::SeqCst);
            plan.started_some(Instant::now())
        });
    }

    /// A socket of run `generation` (on `provider`'s engine) ended. One we did not end is a failure of the run: the
    /// plan decides whether, and when, to try again. An AssemblyAI refusal is reported by kind only, each kind once a
    /// recording.
    pub fn session_ended(&self, app: &impl Carrier, generation: u64, provider: Option<&str>, result: Result<(), String>) {
        let recording = app.recording();
        let records = recording.is_some();
        let current = self.change_for(app, generation, |plan| {
            let how = match &result {
                Ok(()) => Ended::Dropped,
                Err(e) => classify(e),
            };
            // Counts and the kind of end only: never the provider's words or anything said.
            eprintln!("[echoledger] live stream: run {generation} ended ({how:?}); {} sessions opened for this recording", plan.opened_total());
            if super::reports_refusals(provider)
                && let Some(kind) = result.as_ref().err().and_then(|e| refusal_kind(e))
                && self.first_report(recording, kind)
            {
                app.refused(kind, if plan.wants(Feature::Captions) || plan.wants(Feature::ReadOnly) || !plan.listening() { super::RefusalSource::Captions } else { super::RefusalSource::Assist });
            }
            let was_live = matches!(plan.phase(), Phase::Open);
            let steps = plan.ended_on(how, provider, Instant::now());
            // Refused by a server that changes engines, or lost with another one behind it: also the first start's sound
            // goes to the engine that takes over.
            if (was_live || plan.waits_for_room()) && records && plan.due().is_some() {
                self.broke.store(true, Ordering::SeqCst);
            }
            steps
        });
        // Practice's run is gone: nothing listens to its microphone (a new run opens a new one).
        if current {
            self.stop_practice_mic();
        }
    }

    /// Run `generation` could not open (no token, no server session, or its sockets). The server's queue waits, a lost
    /// connection backs off, and a refusal with plain words of the server's own shows them. A run that found its
    /// recording gone ends the stream. A practice's run says which practice it asked its token for ([`OpenFailed`]).
    pub fn open_failed(&self, app: &impl Carrier, generation: u64, failed: impl Into<OpenFailed>) {
        let OpenFailed { error: e, practice } = failed.into();
        let mut practice_stop = None;
        let records = app.recording().is_some();
        let current = self.change_for(app, generation, |plan| {
            eprintln!("[echoledger] live stream: run {generation} did not open ({})", e.code().unwrap_or("error"));
            let now = Instant::now();
            if e.to_string() == STALE_RUN {
                return plan.stop();
            }
            // Practice's own run refused for good (API 2.0.0-ax): it stops, never asking for a second token.
            if plan.wants(Feature::Practice) && !plan.wants(Feature::Captions) && !plan.wants(Feature::Assist) {
                practice_stop = PracticeStop::of(&e);
                if practice_stop.is_some() {
                    return plan.stop();
                }
            }
            match open_failure(&e) {
                // Spread a little, so the devices the server queued together don't all ask again at once.
                OpenFailure::Queued(wait) => plan.queued(now, queue_wait(wait, uuid::Uuid::new_v4().as_u128())),
                OpenFailure::Full(wait) => {
                    let steps = plan.no_room(now, queue_wait(wait, uuid::Uuid::new_v4().as_u128()));
                    if records && plan.waits_for_room() {
                        self.broke.store(true, Ordering::SeqCst);
                    }
                    steps
                }
                OpenFailure::Throttled(wait) => plan.throttled(now, wait),
                OpenFailure::Dropped => plan.ended(Ended::Dropped, now),
                OpenFailure::Note(note) => {
                    // Refused for the plan around a Call Assistant start (API 2.0.0-ch): its session may let captions in.
                    if e.code() == Some("feature_not_in_plan") {
                        let refusal = HeldRefusal { note: note.clone(), trouble: assist_trouble(&e), offer: PlanOffer::of(&e) };
                        match lock(&self.assist_gate).refused(plan.opening_since(), refusal) {
                            PlanRefusal::Wait => return plan.queued(now, ASSIST_START_WAIT),
                            PlanRefusal::AskAgain => {
                                let mut steps = plan.gave_up();
                                steps.extend(plan.retry(now));
                                return steps;
                            }
                            PlanRefusal::Final => *lock(&self.plan_offer) = PlanOffer::of(&e),
                        }
                    }
                    *lock(&self.note) = note;
                    *lock(&self.trouble) = Some(assist_trouble(&e));
                    plan.gave_up()
                }
            }
        });
        // A practice run that didn't open (a reopen after a change of language too): its microphone stops, and the
        // audio kept for the gap goes; a later open starts a new one.
        if current {
            self.stop_practice_mic();
        }
        // Outside the stream's order: stopping the practice ends its part of the plan too. The practice the refused token
        // was for, never one started since.
        if let Some(stop) = practice_stop {
            app.practice_stopped(stop, practice);
        }
    }

    /// Whether the next run, or the one that opens now, goes on where a broken one stopped. True until the engine has
    /// started one: a try that ends before that leaves the sound to the next.
    pub fn resumes(&self) -> bool {
        self.broke.load(Ordering::SeqCst)
    }

    /// A feature listens, and a run is open, opens, or will.
    fn waits_for_a_run(&self) -> bool {
        let plan = self.plan();
        plan.listening() && (plan.running() || plan.due().is_some())
    }

    /// A finished line of `channel` in `recording` ends at `end_ms`: a run that goes on for this one begins behind it.
    pub fn heard(&self, recording: &str, channel: Channel, end_ms: u64) {
        let mut heard = lock(&self.heard);
        if heard.0 != recording {
            *heard = (recording.to_string(), [0; 2]);
        }
        let side = &mut heard.1[channel.index()];
        *side = end_ms.max(*side);
    }

    /// Where the finished lines of `channel` in `recording` end (ms).
    pub fn heard_until(&self, recording: &str, channel: Channel) -> u64 {
        let heard = lock(&self.heard);
        if heard.0 == recording { heard.1[channel.index()] } else { 0 }
    }

    /// One second of the ticker (`now`; `slept`: the computer slept since the last one): lingers, waits and opens that
    /// took too long end, and a sleep ends the session (reopened when still wanted). False when nothing is left to tick
    /// for: the ticker stops, and the next change starts it again.
    pub fn tick(&self, app: &impl Carrier, now: Instant, slept: bool) -> bool {
        let alive = self.tick_ordered(app, now, slept);
        self.stop_retired();
        alive
    }

    fn tick_ordered(&self, app: &impl Carrier, now: Instant, slept: bool) -> bool {
        let _order = lock(&self.order);
        // Practice's microphone fails closed every second too (parked too long, or nothing to listen for).
        self.guard_practice_mic(now);
        let (steps, waits) = {
            let mut plan = self.plan();
            if !plan.running() && plan.due().is_none() {
                self.ticking.store(false, Ordering::SeqCst);
                return false;
            }
            let mut steps = if slept { plan.interrupt(now) } else { Vec::new() };
            steps.extend(plan.tick(now));
            (steps, plan.waits_for_room())
        };
        if !steps.is_empty() {
            // One that never began, with another engine behind it: its sound goes to that one ([`Self::session_ended`]).
            if waits && app.recording().is_some() {
                self.broke.store(true, Ordering::SeqCst);
            }
            self.apply(app, steps);
        }
        true
    }

    /// True the first time `kind` is reported for `recording`.
    fn first_report(&self, recording: Option<String>, kind: &'static str) -> bool {
        let mut reported = lock(&self.reported);
        if reported.0 != recording {
            *reported = (recording, Vec::new());
        }
        if reported.1.contains(&kind) {
            return false;
        }
        reported.1.push(kind);
        true
    }

    fn forget_note(&self) {
        *lock(&self.note) = None;
        *lock(&self.trouble) = None;
        *lock(&self.plan_offer) = None;
    }

    /// The plan offered beside a refusal for the plan that stands (See plans), while it does.
    pub fn plan_offer(&self) -> Option<PlanOffer> {
        lock(&self.plan_offer).clone()
    }

    /// Carries out the plan's steps (under the order lock), then tells the windows where the stream stands.
    fn apply(&self, app: &impl Carrier, steps: Vec<Step>) {
        for step in steps {
            match step {
                // The number moves on under the sockets' lock: a run being opened now never registers after this, and
                // a newer run is never ended by it.
                Step::Terminate => {
                    let end = || self.generation.fetch_add(1, Ordering::SeqCst);
                    if self.resumes() { app.terminate_and_keep(&end) } else { app.terminate(&end) }
                    if self.resumes() && self.plan().waits_for_room() {
                        app.wait_for_room();
                    }
                    // A change of practice's language keeps its microphone (the gap's audio goes to the new run);
                    // any other end stops it.
                    if self.practice_keep_mic.swap(false, Ordering::SeqCst) {
                        self.park_practice_mic(app.practice_ms(), Instant::now());
                    } else {
                        self.retire_practice_mic();
                    }
                }
                Step::Open => {
                    let generation = self.generation.fetch_add(1, Ordering::SeqCst) + 1;
                    let (listening, fallback) = {
                        let plan = self.plan();
                        (plan.listening(), plan.fallback(Instant::now()))
                    };
                    let gate = Arc::new(AtomicBool::new(self.audio_open(listening)));
                    *lock(&self.audio) = gate.clone();
                    app.open(generation, gate, fallback);
                }
                Step::Audio(on) => {
                    let open = self.audio_open(on);
                    lock(&self.audio).store(open, Ordering::SeqCst);
                }
            }
        }
        // Given up, switched off or over: what is said now is for no caption.
        if self.resumes() && !self.waits_for_a_run() {
            self.broke.store(false, Ordering::SeqCst);
            app.forget_sound();
        }
        self.guard_practice_mic(Instant::now());
        let shown = self.plan().shown(Feature::Captions);
        let line = match shown {
            Shown::Unavailable => Some(lock(&self.note).clone().unwrap_or_else(|| UNAVAILABLE.to_string())),
            other => message(other).map(str::to_string),
        };
        app.announce(shown, line);
        // A practice's card hears of trouble as a call's does.
        let assist = if self.plan().wants(Feature::Practice) { Feature::Practice } else { Feature::Assist };
        match self.plan().shown(assist) {
            Shown::Unavailable => {
                // Given up: a later "Starting…" (Retry) is told again.
                self.assist_starting_told.store(false, Ordering::SeqCst);
                if !self.assist_told.swap(true, Ordering::SeqCst) {
                    app.assist_trouble(lock(&self.trouble).unwrap_or(ASSIST_UNAVAILABLE));
                }
            }
            Shown::Starting | Shown::NoRoom if !self.assist_starting_told.swap(true, Ordering::SeqCst) => app.assist_starting(),
            Shown::Live => {
                let told = self.assist_told.swap(false, Ordering::SeqCst);
                if self.assist_starting_told.swap(false, Ordering::SeqCst) || told {
                    app.assist_hearing();
                }
            }
            // Live Assist or the recording ended on the warning: the next refusal is told again.
            Shown::Off => {
                self.assist_told.store(false, Ordering::SeqCst);
                self.assist_starting_told.store(false, Ordering::SeqCst);
            }
            _ => {}
        }
        app.read_only_changed();
        if !self.ticking.swap(true, Ordering::SeqCst) {
            app.start_ticking();
        }
    }
}

impl Carrier for AppHandle {
    fn recording(&self) -> Option<String> {
        self.state::<crate::AppState>().capture.info().map(|info| info.client_ref)
    }

    fn terminate(&self, end: &dyn Fn() -> u64) {
        let state = self.state::<crate::AppState>();
        // A call whose stream is opened again goes on giving its sound: it is kept for the next stream.
        let kept = state.live.keep_sound(state.stream.call_wants());
        state.live.stop_through(end);
        if !kept {
            state.capture.set_live_sink(Channel::Mic, None);
            state.capture.set_live_sink(Channel::System, None);
        }
        crate::read_only::app::unhear(self);
        // Practice's microphone: the stream parks or stops it with this Terminate (SharedStream::apply).
    }

    fn terminate_and_keep(&self, end: &dyn Fn() -> u64) {
        let state = self.state::<crate::AppState>();
        // A call whose words are kept keeps its sound itself (`kept`): the capture goes on giving to it.
        let kept = state.live.keep_sound(state.stream.call_wants());
        state.live.stop_through(end);
        if !kept {
            state.capture.keep_live_sound();
        }
    }

    fn wait_for_room(&self) {
        let state = self.state::<crate::AppState>();
        let Some(info) = state.capture.info() else { return };
        let since = |channel| (channel, state.stream.heard_until(&info.client_ref, channel));
        let sides: Vec<_> = sides(info.mode, &state.server_caption_channels()).into_iter().map(since).collect();
        state.live.keep_for_room(self, &info.client_ref, state.capture.elapsed_ms(), &sides);
    }

    fn forget_sound(&self) {
        let state = self.state::<crate::AppState>();
        state.capture.forget_live_sound();
        if state.live.forget_kept(state.stream.call_wants()) {
            state.capture.set_live_sink(Channel::Mic, None);
            state.capture.set_live_sink(Channel::System, None);
        }
    }

    fn open(&self, generation: u64, gate: Arc<AtomicBool>, fallback: bool) {
        let app = self.clone();
        let refused_by = Arc::new(Mutex::new(self.state::<crate::AppState>().stream.refused_by()));
        tauri::async_runtime::spawn(async move {
            if let Err(e) = open_run(&app, RunHooks { generation, audio: gate, usage: None, fallback, refused_by }).await {
                app.state::<crate::AppState>().stream.open_failed(&app, generation, e);
            }
        });
    }

    fn announce(&self, shown: Shown, line: Option<String>) {
        if shown != Shown::Off {
            let state = self.state::<crate::AppState>();
            let event = CaptionEvent::Status {
                live: shown == Shown::Live,
                recording: state.capture.is_recording(),
                provider: state.live.provider(),
                message: line,
                retry: matches!(shown, Shown::Reconnecting | Shown::Unavailable),
                plan: if shown == Shown::Unavailable { state.stream.plan_offer() } else { None },
            };
            self.state::<CaptionHub>().send(TARGETS, event);
        }
        crate::actions::emit_status(self);
    }

    fn refused(&self, kind: &'static str, source: super::RefusalSource) {
        super::report_refusal(self, kind, source);
    }

    fn assist_trouble(&self, code: &'static str) {
        crate::assist::live::stream_trouble(self, code);
    }

    fn assist_hearing(&self) {
        crate::assist::live::stream_back(self);
    }

    fn assist_starting(&self) {
        crate::assist::live::stream_starting(self);
    }

    fn practice_stopped(&self, stop: PracticeStop, practice: Option<String>) {
        // A token asked for with no practice stops none.
        if let Some(practice) = practice {
            crate::assist::live::stop_practice(self, stop, &practice);
        }
    }

    fn read_only_changed(&self) {
        crate::read_only::app::stream_changed(self);
    }

    fn practice_ms(&self) -> u64 {
        self.state::<crate::AppState>().assist.practice_ms().unwrap_or(0)
    }

    fn start_ticking(&self) {
        let app = self.clone();
        tauri::async_runtime::spawn(async move {
            let stream = &app.state::<crate::AppState>().stream;
            let mut asleep = SystemClock.read().asleep_ns;
            loop {
                tokio::time::sleep(Duration::from_secs(1)).await;
                let reading = SystemClock.read().asleep_ns;
                let slept = Duration::from_nanos(reading.saturating_sub(asleep)) > SLEPT;
                asleep = reading;
                if !stream.tick(&app, Instant::now(), slept) {
                    return;
                }
            }
        });
    }
}

/// The Live Assist card's code when the words of the call can't reach it: the provider refused, or the tries ran out.
pub const ASSIST_UNAVAILABLE: &str = "captions_unavailable";

/// The Live Assist card's code for an open the server refused for good (pure): this month's limit
/// (`captions_budget`), captions off or not set up on the server (`captions_off`), anything else
/// ([`ASSIST_UNAVAILABLE`]).
pub fn assist_trouble(e: &AppError) -> &'static str {
    match e {
        AppError::Server { code: Some(code), .. } if code == "budget_exceeded" => "captions_budget",
        AppError::Server { code: Some(code), .. } if code == "provider_not_configured" => "captions_off",
        AppError::Message(sentence) if sentence == super::BUDGET_REACHED => "captions_budget",
        AppError::Message(sentence) if sentence == super::CAPTIONS_OFF_IN_ADMIN => "captions_off",
        _ => ASSIST_UNAVAILABLE,
    }
}

/// How a failed open reads for the plan.
#[derive(Debug, PartialEq, Eq)]
pub enum OpenFailure {
    /// The server holds new sessions back for this long (its queue of new sessions: `429 streaming_busy`).
    Queued(Duration),
    /// No engine has room (`429 engines_full`): asked again after this long, the person told in one honest sentence.
    Full(Duration),
    /// The server's limit on asking (another `429`): reconnecting, after at least this long.
    Throttled(Duration),
    /// The network or the server failed for now: back off and try again.
    Dropped,
    /// Refused for good: the server's own plain sentence when it has one (else "aren't available").
    Note(Option<String>),
}

/// The most a queued start's wait is spread by (CA-A9, launch day): the server's queue answers many devices alike.
pub const QUEUE_SPREAD: Duration = Duration::from_secs(3);

/// A start the server queued waits this long (pure): its Retry-After and 0 to [`QUEUE_SPREAD`] more, picked by `seed`
/// (random in the app). Only the queue's waits are spread; its throttle's and the provider's are as they are.
pub fn queue_wait(wait: Duration, seed: u128) -> Duration {
    wait + Duration::from_millis((seed % (QUEUE_SPREAD.as_millis() + 1)) as u64)
}

/// Whether a start that failed so is asked for again with all that was said since it was asked for (pure): no engine has
/// room, and up to a minute waits for the first one that has.
pub fn waits_with_its_sound(e: &AppError) -> bool {
    matches!(open_failure(e), OpenFailure::Full(_))
}

/// Reads a failed open (pure): the server's queue (`429 streaming_busy`) waits for `Retry-After`; its throttle (any
/// other `429`), a lost connection or a provider hiccup back off; anything else stops trying with the server's own plain
/// sentence where there is one.
pub fn open_failure(e: &AppError) -> OpenFailure {
    match e {
        AppError::Network(_) => OpenFailure::Dropped,
        AppError::Server { status: 429, retry_after_secs, code, .. } => {
            let wait = Duration::from_secs(retry_after_secs.unwrap_or(15).clamp(1, MAX_QUEUE_WAIT.as_secs()));
            match code.as_deref() {
                Some("streaming_busy") => OpenFailure::Queued(wait),
                Some("engines_full") => OpenFailure::Full(wait),
                _ => OpenFailure::Throttled(wait),
            }
        }
        AppError::Server { code: Some(code), .. } if code == "budget_exceeded" => OpenFailure::Note(Some(super::BUDGET_REACHED.to_string())),
        AppError::Server { code: Some(code), .. } if code == "session_not_recording" => OpenFailure::Note(Some(super::CAPTIONS_TOO_LONG.to_string())),
        AppError::Server { code: Some(code), message, .. } if code == "provider_not_configured" => OpenFailure::Note(Some(message.clone())),
        // Not in the plan (API 2.0.0-ch): the app's sentence, which names the plan that has it.
        AppError::Coded { code, detail } if code == "feature_not_in_plan" => OpenFailure::Note(detail["text"].as_str().map(str::to_string)),
        AppError::Server { status, .. } if *status == 408 || *status >= 500 => OpenFailure::Dropped,
        // The server session could not be opened for now (`token_error` words a lost connection or a lost session so).
        AppError::Message(sentence) if sentence == super::CAPTIONS_UNAVAILABLE => OpenFailure::Dropped,
        // Someone else signed in while the token came: a new one is asked for as after a lost connection.
        AppError::Message(sentence) if sentence == super::ACCOUNT_CHANGED => OpenFailure::Dropped,
        AppError::Message(sentence) => OpenFailure::Note(Some(sentence.clone())),
        _ => OpenFailure::Note(None),
    }
}

/// How practice's run hears: as dictation does (its engine and tuning, the microphone alone). Live captions' token needs
/// an open recording session, and a practice records nothing.
pub const PRACTICE_USE_CASE: &str = "dictation";

/// What a practice's speech token is asked for as (`POST /api/stt/token`, API 2.0.0-ax) and its speech reported as
/// (`POST /api/usage`), with its Live Assist practice session: Practice's budget, never the person's minutes.
pub const PRACTICE_USAGE: &str = "practice";

/// A run that did not open: why, and for a practice's run the practice its token was asked for (`hooks.usage`'s
/// session), so what its refusal stops is that practice alone ([`Carrier::practice_stopped`]). A recording's run, or a
/// failure before the practice was known, has none.
#[derive(Debug)]
pub struct OpenFailed {
    pub error: AppError,
    pub practice: Option<String>,
}

impl From<AppError> for OpenFailed {
    fn from(error: AppError) -> Self {
        Self { error, practice: None }
    }
}

/// Why the server refused practice's speech token for good (API 2.0.0-ax), so it never asks for another.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum PracticeStop {
    /// `402 budget_exhausted`: this month's Practice time is used up. The practice stops, saying so.
    Budget,
    /// `409` (`session_ended`): the practice ended on the server (deleted, ended, left too long, too old). It is parked
    /// on the card as it was.
    Ended,
}

impl PracticeStop {
    /// Reads a refused token (pure): none for anything else (the stream's own handling: a wait, a retry, a note).
    pub fn of(e: &AppError) -> Option<Self> {
        match e.status() {
            Some(402) => Some(Self::Budget),
            Some(409) => Some(Self::Ended),
            _ => None,
        }
    }

    /// How the card hears of it (`ended`'s reason).
    pub fn reason(self) -> &'static str {
        match self {
            Self::Budget => "practice_budget",
            Self::Ended => "practice_parked",
        }
    }
}

/// Practice's run (V23-08): heard as dictation ([`PRACTICE_USE_CASE`]) on one socket for the microphone, which opens
/// alone (`audio::mic_only`: no recording, no file), with a token asked for as [`PRACTICE_USAGE`] for the practice's
/// session (refused for good: [`PracticeStop`]). Its words go to Live Assist as the person's turns ([`PRACTICE_RUN`]);
/// its usage goes as [`PRACTICE_USAGE`] with the practice's session.
async fn open_practice_run(app: &AppHandle, hooks: RunHooks) -> Result<(), OpenFailed> {
    let state = app.state::<crate::AppState>();
    let generation = hooks.generation;
    // Say it in Urdu first listens in Urdu with English meanwhile.
    let language = state.stream.practice_language().or(state.settings().transcription_language);
    // Its words are timed from the practice's start, as its questions are (the report puts each answer after its own);
    // after a change of language, from where the audio kept in the gap starts.
    let since_start = state.stream.practice_parked_since().unwrap_or_else(|| state.assist.practice_ms().unwrap_or(0));
    let practice = state.assist.practice_id();
    let hooks = RunHooks { usage: Some(super::UsageAs { use_case: PRACTICE_USAGE.to_string(), session_id: practice.clone() }), ..hooks };
    let senders = state
        .live
        .start_shared(app, PRACTICE_USE_CASE, &[Channel::Mic], &[], since_start, None, language, hooks, PRACTICE_RUN.to_string())
        .await
        // Its refusal names the practice the token was asked for.
        .map_err(|error| OpenFailed { error, practice: practice.clone() })?;
    if !state.stream.is_current(generation) {
        return Ok(());
    }
    // A recording started while the run opened: the practice ends, and its microphone never opens beside the call's.
    if state.capture.info().is_some() {
        crate::assist::live::end_practice(app);
        return Ok(());
    }
    for (channel, sink) in senders {
        if channel == Channel::Mic {
            state.stream.practice_mic_into(app, generation, sink)?;
        }
    }
    Ok(())
}

/// The run of a call that is read only: live captions of both sides with the call's own server session, which keeps
/// nothing. No recording and no file: the sound comes from `audio::both_sides`, which opens only once this run listens, and
/// the words go to the call's window alone (`read_only::app::heard`).
async fn open_read_only_run(app: &AppHandle, hooks: RunHooks) -> Result<(), OpenFailed> {
    let state = app.state::<crate::AppState>();
    let generation = hooks.generation;
    // It ended while the run was on its way here.
    let Some(call) = crate::read_only::app::open_call(app) else { return Err(AppError::msg(STALE_RUN).into()) };
    let language = state.settings().transcription_language;
    // No window of the live captions of a recording hears of it.
    let senders = state.live.start_shared(app, "live_captions", &sides(RecordingMode::Call, &state.server_caption_channels()), &[], call.since_ms, Some(call.id), language, hooks, read_only_name(call.run)).await?;
    crate::read_only::app::hear(app, senders, || state.stream.is_current(generation));
    Ok(())
}

/// What an open of the stream is for.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum RunKind {
    /// The recording's run: its captions or its call's Live Assist.
    Recording,
    /// A practice's run on the microphone alone (nothing records).
    Practice,
    /// Only practice wants the stream but a recording runs now: the practice ends and nothing opens (its run never
    /// hears the call).
    EndPractice,
    /// The run of a call that is read only (nothing records).
    ReadOnly,
    /// Nothing to open for.
    Stale,
}

/// What an open does (pure): `recording` runs, `practicing` wants the stream, `reading_only` does, `call_wants` a
/// recording's feature does. A call that is recorded is never read only.
pub fn run_kind(recording: bool, practicing: bool, reading_only: bool, call_wants: bool) -> RunKind {
    match (recording, practicing) {
        (true, true) if !call_wants => RunKind::EndPractice,
        (true, false) if reading_only && !call_wants => RunKind::Stale,
        (true, _) => RunKind::Recording,
        (false, true) => RunKind::Practice,
        (false, false) if reading_only => RunKind::ReadOnly,
        (false, false) => RunKind::Stale,
    }
}

/// What a want does to the plan (pure): none when it may not open (a recording's feature with no recording, or one
/// that ended; practice or "Read only" during a recording, or while the other one has the stream), else its steps, their
/// run ended first for a recording's feature.
pub fn want_steps(plan: &mut StreamPlan, feature: Feature, recording: Option<&str>, ended_for: Option<&str>, now: Instant) -> Option<Vec<Step>> {
    let alone = [Feature::Practice, Feature::ReadOnly];
    if alone.contains(&feature) {
        if recording.is_some() || alone.iter().any(|other| *other != feature && plan.wants(*other)) {
            return None;
        }
        return Some(plan.want(feature, now));
    }
    if recording.is_none() || ended_for == recording {
        return None;
    }
    let mut steps = Vec::new();
    if alone.iter().any(|other| plan.wants(*other)) {
        steps.extend(plan.stop());
    }
    steps.extend(plan.want(feature, now));
    Some(steps)
}

/// The sides whose words a recording's captions show (pure). A note has one side, which is all that is asked for: a
/// stream for the other one would hear nothing and cost the same. `policy` is the server's word for a call's two sides
/// ([`crate::AppState::server_caption_channels`]): "client_only" halves what they cost.
pub fn sides(mode: RecordingMode, policy: &str) -> Vec<Channel> {
    match mode {
        RecordingMode::MicNote => vec![Channel::Mic],
        RecordingMode::VoiceNote => vec![Channel::System],
        RecordingMode::Call if policy == "client_only" => vec![Channel::System],
        RecordingMode::Call => vec![Channel::Mic, Channel::System],
    }
}

/// Opens run `hooks.generation` for the running recording: its server session (a v1.1 server gives tokens only for an
/// open one), a token and one socket per channel, attached to the capture.
async fn open_run(app: &AppHandle, hooks: RunHooks) -> Result<(), OpenFailed> {
    let state = app.state::<crate::AppState>();
    let info = state.capture.info();
    match run_kind(info.is_some(), state.stream.practicing(), state.stream.reading_only(), state.stream.call_wants()) {
        // No recording: a practice's run, on the microphone alone.
        RunKind::Practice => return open_practice_run(app, hooks).await,
        // Never the recording's two-sided stream for a practice.
        RunKind::EndPractice => {
            crate::assist::live::end_practice(app);
            state.stream.end_practice(app);
            return Ok(());
        }
        RunKind::ReadOnly => return open_read_only_run(app, hooks).await,
        RunKind::Stale => return Err(AppError::msg(STALE_RUN).into()),
        RunKind::Recording => {}
    }
    let Some(info) = info else { return Err(AppError::msg(STALE_RUN).into()) };
    let channels = sides(info.mode, &state.server_caption_channels());
    let session_id = if state.server_is_v1_1() { Some(crate::actions::ensure_server_session(app, &info).await?) } else { None };
    let language = state.call_language(&info.client_ref);
    let base_offset_ms = state.capture.elapsed_ms();
    let (generation, listens) = (hooks.generation, hooks.audio.clone());
    let senders = state.live.start_shared(app, "live_captions", &channels, TARGETS, base_offset_ms, session_id, language, hooks, info.client_ref.clone()).await?;
    // Attached only while this run is still the stream's (its Terminate detaches them).
    if state.stream.is_current(generation) {
        // Its words are timed from where the recorder begins to give it sound: a token and a session took their time.
        let timelines = state.live.timelines(generation);
        let resumes = state.stream.resumes();
        let given: Vec<Channel> = senders.iter().map(|(channel, _)| *channel).collect();
        let mut own = false;
        for (channel, to) in senders {
            // A call whose words are kept has its own sound (`kept`): what was said while its stream was gone went to this
            // run already, and the capture goes on giving to it.
            let kept = state.live.kept_sink(channel, &to);
            own |= kept.is_some();
            let sink = kept.unwrap_or_else(|| {
                let timeline = timelines.iter().find(|(c, _)| *c == channel).map(|(_, timeline)| timeline.clone());
                let ahead = timeline.as_ref().map(|timeline| timeline.ahead());
                let begins = timeline.map(|timeline| Arc::new(move |ms, behind| timeline.begins_at(ms, behind)) as Arc<dyn Fn(u64, u64) + Send + Sync>);
                // After a break: what was said since the side's last finished line comes first.
                let since = resumes.then(|| state.stream.heard_until(&info.client_ref, channel));
                LiveSink { to, begins, since, listens: Some(listens.clone()), ahead }
            });
            state.capture.set_live_sink(channel, Some(sink));
        }
        if resumes && !own {
            // A side this run does not hear keeps nothing.
            for channel in [Channel::Mic, Channel::System].into_iter().filter(|channel| !given.contains(channel)) {
                state.capture.set_live_sink(channel, None);
            }
        }
    }
    Ok(())
}
