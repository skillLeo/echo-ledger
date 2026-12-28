//! "Check my setup" (V23-27): about 20 seconds before a call that say whether this computer hears the person and the
//! other side, and whether the microphone hears the other side through the speakers. Local levels only: nothing is
//! recorded, kept or sent anywhere, and no minutes are used. The window draws the levels as two meters (`You`, `Them`)
//! from [`EVENT`], and the result's plain fixes.

use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::mpsc::{RecvTimeoutError, channel};
use std::time::{Duration, Instant};

use serde::Serialize;

use super::turns::Speech;
use crate::audio::health::{has_signal, rms};
use crate::audio::platform::{self, Streams};
use crate::audio::types::Channel;

/// The levels for the meters, `[you, them]` (RMS 0-1), every [`LOOK`].
pub const EVENT: &str = "assist:setup_level";
/// The check's longest run.
pub const LONGEST: Duration = Duration::from_secs(20);
/// How often the levels are looked at (and sent to the meters).
pub const LOOK: Duration = Duration::from_millis(100);
/// A side counts as heard once voiced this long in all: the person a few words, the other side a second of a video.
pub const ME_HEARD_MS: u64 = 600;
pub const THEM_HEARD_MS: u64 = 1_000;
/// The check ends early once both sides were voiced this long (the other side long enough to tell any echo).
pub const ME_ENOUGH_MS: u64 = 1_200;
pub const THEM_ENOUGH_MS: u64 = 3_000;
/// The microphone heard the other side for at least half the time they were voiced, and this long in all: echo.
pub const ECHO_LEAST_MS: u64 = 500;
/// One look counts for at most this long (a late look after a stall is not all sound).
const MOST_LOOK_MS: u64 = 250;

/// How a side came through.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Side {
    /// Voiced long enough.
    Heard,
    /// Sound came, but too little to count (the person said nothing, or no video played).
    Quiet,
    /// The microphone gave nothing but exact silence: not allowed, muted, or the wrong device.
    Nothing,
    /// A Mac's other side gave no data at all, or could not open: System Audio Recording is off.
    NotAllowed,
}

/// What the check found.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct SetupResult {
    pub me: Side,
    pub them: Side,
    /// The microphone heard the other side through the speakers (never said with headphones).
    pub echo: bool,
    /// Headphones are in use (by the output's device type, else its name).
    pub headphones: bool,
    /// `macos` | `windows` | `other`: which fix the window offers.
    pub platform: &'static str,
    /// Stopped before it was done: what was heard so far.
    pub stopped: bool,
}

/// What the levels said, look by look (pure; fed every [`LOOK`]).
#[derive(Clone, Debug, Default)]
pub struct Tally {
    speech: Speech,
    last: Option<Instant>,
    me_ms: u64,
    them_ms: u64,
    mic_signal: bool,
    system_signal: bool,
    system_frames: bool,
}

impl Tally {
    /// One look: each side's loudest level since the last look (none: nothing came), whether any of it was more than
    /// exact silence, and whether headphones are in use. The person counts by the speech rule (with speakers, only
    /// clearly louder than the other side, `Speech::me_speaks`), so a video heard in the microphone is never them.
    pub fn look(&mut self, now: Instant, mic: Option<f32>, system: Option<f32>, signal: [bool; 2], headphones: bool) {
        let step = self.last.map_or(0, |at| (now.saturating_duration_since(at).as_millis() as u64).min(MOST_LOOK_MS));
        self.last = Some(now);
        self.mic_signal |= signal[0];
        self.system_signal |= signal[1];
        self.system_frames |= system.is_some();
        let _ = self.speech.hear(now, 0, mic, system, headphones);
        if self.speech.me_on() {
            self.me_ms += step;
        }
        if system.is_some_and(|s| s >= self.speech.config.voice_rms) {
            self.them_ms += step;
        }
    }

    /// Both sides were heard well enough to end now.
    pub fn enough(&self) -> bool {
        self.me_ms >= ME_ENOUGH_MS && self.them_ms >= THEM_ENOUGH_MS
    }

    /// The result (pure): `empty_buffers` when a Mac's other side gave no data at all, `failed` when it could not
    /// open.
    pub fn result(&self, macos: bool, empty_buffers: bool, failed: bool, headphones: bool, stopped: bool) -> SetupResult {
        let me = if self.me_ms >= ME_HEARD_MS {
            Side::Heard
        } else if self.mic_signal {
            Side::Quiet
        } else {
            Side::Nothing
        };
        let them = if self.them_ms >= THEM_HEARD_MS {
            Side::Heard
        } else if macos && !self.system_signal && (failed || (empty_buffers && !self.system_frames)) {
            Side::NotAllowed
        } else {
            Side::Quiet
        };
        let echo_ms = self.speech.echo_ms();
        let echo = !headphones && self.them_ms > 0 && echo_ms >= ECHO_LEAST_MS && echo_ms * 2 >= self.them_ms;
        let platform = if macos { "macos" } else if cfg!(windows) { "windows" } else { "other" };
        SetupResult { me, them, echo, headphones, platform, stopped }
    }
}

/// The last run number given out ([`next_run`]): runs are numbered here, only ever growing, never by a window's clock.
static ISSUED: AtomicU64 = AtomicU64::new(0);
/// The run that holds the one check's place (0: none).
static CURRENT: AtomicU64 = AtomicU64::new(0);
/// The newest run asked to stop: it and every run before it (runs only grow) are stopped. One asked before it began
/// never begins, one running ends at its next look.
static STOPPED: AtomicU64 = AtomicU64::new(0);

/// What [`begin`] found.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Begin {
    /// The place is this run's.
    Started,
    /// This run was stopped before it began: nothing to do.
    Stopped,
    /// Another run holds the place.
    Busy,
}

/// A new check's run number: one more than the last given out (the page asks for it first, so a Stop always names a
/// run of the core's).
pub fn next_run() -> u64 {
    ISSUED.fetch_add(1, Ordering::SeqCst) + 1
}

/// Whether `run` is a number [`next_run`] gave out.
pub fn issued(run: u64) -> bool {
    run != 0 && run <= ISSUED.load(Ordering::SeqCst)
}

/// Takes the one check's place for `run`. A number never given out never begins (as if stopped).
pub fn begin(run: u64) -> Begin {
    if !issued(run) || stopped(run) {
        return Begin::Stopped;
    }
    match CURRENT.compare_exchange(0, run, Ordering::SeqCst, Ordering::SeqCst) {
        Ok(_) => Begin::Started,
        Err(_) => Begin::Busy,
    }
}

/// [`begin`], after the run that holds the place now ends if it was asked to stop (a check run again at once, or the
/// page opened again): up to `wait`. Busy while a run holds it that wasn't asked to.
pub async fn begin_after_stop(run: u64, wait: Duration) -> Begin {
    let until = Instant::now() + wait;
    loop {
        let begun = begin(run);
        let current = CURRENT.load(Ordering::SeqCst);
        let stopping = current != 0 && stopped(current);
        if begun != Begin::Busy || !stopping || Instant::now() >= until {
            return begun;
        }
        tokio::time::sleep(Duration::from_millis(20)).await;
    }
}

/// How long a new check waits for one that is stopping.
pub const STOPPING_WAIT: Duration = Duration::from_secs(2);

/// Run `run` stops now, or never begins (its page closed, Stop, or run again), and so does every run before it. None:
/// whichever runs (the main window went or was hidden). A stop for an older run never lets a newer one go on.
/// A number never given out stops nothing (it could otherwise stop every run to come).
pub fn stop(run: Option<u64>) {
    let run = run.unwrap_or_else(|| CURRENT.load(Ordering::SeqCst));
    if issued(run) {
        STOPPED.fetch_max(run, Ordering::SeqCst);
    }
}

/// Whether a check runs now.
pub fn running() -> bool {
    CURRENT.load(Ordering::SeqCst) != 0
}

/// Whether run `run` was asked to stop (it, or a newer one).
fn stopped(run: u64) -> bool {
    STOPPED.load(Ordering::SeqCst) >= run
}

/// What a run stopped before it began found: nothing heard.
pub fn not_run() -> SetupResult {
    Tally::default().result(cfg!(target_os = "macos"), false, false, false, true)
}

/// Runs check `run` (begun: [`begin`]) on both sides (blocking: off the async runtime), the levels to `on_level` every
/// [`LOOK`], until both were heard well enough, [`LONGEST`], or [`stop`]. Its place is given back at the end.
pub fn run(run: u64, headphones: bool, on_level: impl Fn([f32; 2])) -> Result<SetupResult, String> {
    struct Free;
    impl Drop for Free {
        fn drop(&mut self) {
            CURRENT.store(0, Ordering::SeqCst);
        }
    }
    let _free = Free;
    let (tx, rx) = channel();
    let mut backend = platform::start(Streams { mic: true, system: true }, tx).map_err(|e| e.to_string())?;
    let started = Instant::now();
    let mut tally = Tally::default();
    let mut levels: [Option<f32>; 2] = [None, None];
    let mut signal = [false, false];
    let mut looked = started;
    while started.elapsed() < LONGEST && !stopped(run) && !tally.enough() {
        match rx.recv_timeout(Duration::from_millis(20)) {
            Ok(chunk) => {
                let at = usize::from(chunk.channel == Channel::System);
                levels[at] = Some(levels[at].unwrap_or(0.0).max(rms(&chunk.samples)));
                signal[at] |= has_signal(&chunk.samples);
            }
            Err(RecvTimeoutError::Timeout) => {}
            Err(RecvTimeoutError::Disconnected) => break,
        }
        if looked.elapsed() >= LOOK {
            looked = Instant::now();
            tally.look(looked, levels[0], levels[1], signal, headphones);
            on_level([levels[0].unwrap_or(0.0), levels[1].unwrap_or(0.0)]);
            levels = [None, None];
            signal = [false, false];
        }
    }
    let (empty, failed) = (backend.system_empty_buffers() > 0, backend.system_failure().is_some_and(|why| why != crate::audio::types::NOT_YET));
    backend.stop();
    on_level([0.0, 0.0]);
    Ok(tally.result(cfg!(target_os = "macos"), empty, failed, headphones, stopped(run)))
}

#[cfg(test)]
mod tests {
    use super::*;

    const VOICE: f32 = 0.05;
    const QUIET: f32 = 0.002;

    /// Feeds `(ms, mic, system)` looks every 100 ms from `from` to `to`.
    fn feed(tally: &mut Tally, t0: Instant, from: u64, to: u64, mic: Option<f32>, system: Option<f32>, headphones: bool) {
        let mut ms = from;
        while ms < to {
            let signal = [mic.is_some_and(|m| m > 0.0), system.is_some_and(|s| s > 0.0)];
            tally.look(t0 + Duration::from_millis(ms), mic, system, signal, headphones);
            ms += 100;
        }
    }

    #[test]
    fn a_word_from_the_person_and_a_video_with_headphones_pass_and_end_early() {
        let (mut tally, t0) = (Tally::default(), Instant::now());
        feed(&mut tally, t0, 0, 1_500, Some(VOICE), Some(0.0), true);
        assert!(!tally.enough(), "the other side not heard yet");
        feed(&mut tally, t0, 1_500, 5_000, Some(QUIET), Some(VOICE), true);
        assert!(tally.enough());
        let result = tally.result(true, false, false, true, false);
        assert_eq!((result.me, result.them, result.echo, result.headphones), (Side::Heard, Side::Heard, false, true));
    }

    #[test]
    fn with_speakers_the_video_in_the_microphone_is_echo_and_never_the_person() {
        let (mut tally, t0) = (Tally::default(), Instant::now());
        // Only the video plays, through speakers: the microphone hears it a little quieter.
        feed(&mut tally, t0, 0, 4_000, Some(VOICE * 0.6), Some(VOICE), false);
        let result = tally.result(false, false, false, false, false);
        assert_eq!(result.me, Side::Quiet, "the video in the microphone is not the person");
        assert_eq!(result.them, Side::Heard);
        assert!(result.echo, "the microphone heard the other side");
        // The same with headphones: never echo.
        let (mut worn, t0) = (Tally::default(), Instant::now());
        feed(&mut worn, t0, 0, 4_000, Some(VOICE * 0.6), Some(VOICE), true);
        assert!(!worn.result(false, false, false, true, false).echo);
    }

    #[test]
    fn the_person_clearly_louder_than_the_speakers_counts_and_a_quiet_room_has_no_echo() {
        let (mut tally, t0) = (Tally::default(), Instant::now());
        feed(&mut tally, t0, 0, 2_000, Some(VOICE * 4.0), Some(QUIET), false);
        feed(&mut tally, t0, 2_000, 5_500, Some(QUIET), Some(VOICE), false);
        let result = tally.result(false, false, false, false, false);
        assert_eq!((result.me, result.them, result.echo), (Side::Heard, Side::Heard, false));
    }

    #[test]
    fn a_silent_microphone_and_a_mac_side_with_no_data_say_what_to_fix() {
        let (mut tally, t0) = (Tally::default(), Instant::now());
        // Exact silence from the microphone, nothing at all from the other side: what macOS gives when not allowed.
        feed(&mut tally, t0, 0, 20_000, Some(0.0), None, false);
        let mac = tally.result(true, true, false, false, false);
        assert_eq!((mac.me, mac.them, mac.platform), (Side::Nothing, Side::NotAllowed, "macos"));
        // The same on Windows (no frames when nothing plays): the other side is only quiet.
        assert_eq!(tally.result(false, false, false, false, false).them, Side::Quiet);
        // A Mac side that could not open: not allowed too; one that delivered sound is never that.
        assert_eq!(tally.result(true, false, true, false, false).them, Side::NotAllowed);
        let (mut quiet, t0) = (Tally::default(), Instant::now());
        feed(&mut quiet, t0, 0, 3_000, Some(QUIET), Some(QUIET), false);
        let result = quiet.result(true, true, false, false, true);
        assert_eq!((result.me, result.them, result.stopped), (Side::Quiet, Side::Quiet, true), "sound came, too little to count");
    }

    #[tokio::test]
    async fn one_check_at_a_time_a_stop_before_it_begins_wins_and_a_stopping_one_is_waited_for() {
        // One test owns the place's statics (the others never touch them). Run numbers are the core's own.
        let runs: Vec<u64> = (0..8).map(|_| next_run()).collect();
        assert!(runs.windows(2).all(|w| w[1] == w[0] + 1), "numbered by the core, only growing");
        let [r1, r2, r3, r4, r5, r6, r7, _] = runs[..] else { unreachable!() };
        // A number never given out never begins, and its stop stops nothing to come.
        let unknown = r7 + 1_000;
        assert_eq!(begin(unknown), Begin::Stopped);
        stop(Some(unknown));
        assert!(!stopped(r1));
        assert_eq!(begin(0), Begin::Stopped);
        assert_eq!(begin(r1), Begin::Started);
        assert!(running());
        assert_eq!(begin(r2), Begin::Busy, "a second waits for the first");
        // Not stopping: a new run doesn't wait.
        assert_eq!(begin_after_stop(r2, Duration::from_millis(200)).await, Begin::Busy);
        // Stopping: the new run waits for its end (the run's own end gives the place back).
        stop(None);
        assert!(stopped(r1) && !stopped(r2));
        let ended = tokio::spawn(async {
            tokio::time::sleep(Duration::from_millis(60)).await;
            CURRENT.store(0, Ordering::SeqCst);
        });
        assert_eq!(begin_after_stop(r2, STOPPING_WAIT).await, Begin::Started);
        ended.await.unwrap();
        assert!(!stopped(r2), "the new run is not the stopped one");
        CURRENT.store(0, Ordering::SeqCst);
        // A stop that came before its run began: that run never begins; the next one does.
        stop(Some(r3));
        assert_eq!(begin(r3), Begin::Stopped);
        assert!(!running());
        assert_eq!(begin(r4), Begin::Started);
        CURRENT.store(0, Ordering::SeqCst);
        // Two pages' stops in any order: the newest stopped run holds, an older one never lets it go on.
        stop(Some(r6));
        stop(Some(r5));
        assert!(stopped(r6) && stopped(r5) && !stopped(r7));
        assert_eq!(begin(r6), Begin::Stopped);
        assert_eq!(begin(r7), Begin::Started);
        CURRENT.store(0, Ordering::SeqCst);
        let nothing = not_run();
        assert!(nothing.stopped && nothing.me == Side::Nothing);
    }
}
