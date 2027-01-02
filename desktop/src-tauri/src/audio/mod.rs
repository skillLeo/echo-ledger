//! Audio capture orchestration. Platform backends → recorder thread (timeline alignment, WAVs, live PCM) →
//! finished stereo upload file. Logic that can be pure lives in `timeline`, `dsp`, `recorder`, `clock` and `mock`.
//!
//! Pause (A3.3) stops the platform backend, so the microphone and the loopback stream are released and the OS
//! indicator turns off; the recorder thread stays alive through a keep-alive sender. Resume starts a new backend on
//! the same channel and the recorder re-anchors its timeline, so the paused span leaves no gap in the file.

pub mod both_sides;
pub mod clock;
#[cfg(any(windows, test))]
pub mod device_look;
pub mod devices;
pub mod dsp;
pub mod health;
pub mod in_time;
pub mod live_feed;
pub mod mic_only;
pub mod missing_sound;
pub mod mock;
pub mod notes;
pub mod opus;
pub mod platform;
pub mod play;
pub mod quiet_side;
pub mod recorder;
pub mod sleep;
pub mod sound_route;
pub mod sound_stops;
pub mod timeline;
pub mod types;
pub mod writer;

pub use madad_ear::levels;

use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::mpsc::{Receiver, RecvTimeoutError, Sender, channel};
use std::sync::{Arc, Mutex};
use std::thread::JoinHandle;
use std::time::{Duration, Instant};

use chrono::{DateTime, Utc};
use serde::Serialize;
use tokio::sync::mpsc::UnboundedSender;

use crate::error::{AppError, AppResult};
use crate::net::models::{MarkerDto, PauseDto};
use clock::RecordingClock;
use live_feed::LiveSink;
use notes::RecordingNotes;
use platform::{CaptureBackend, Streams};
use recorder::{Recorder, RecordingOutput};
use sleep::{SleepClock, SystemClock};
use types::{AudioChunk, BackendKind, Channel};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, serde::Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum RecordingMode {
    /// Call/meeting: mic ("Me") + system ("Client") as two channels.
    Call,
    /// Voice note playing on this computer: system audio only (never auto-started).
    VoiceNote,
    /// Voice note spoken into the microphone: mic only, mono (never auto-started).
    MicNote,
}

/// A moment of a recording: which one (`client_ref`), and its own clock then (paused time and sleep left out).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Moment {
    pub recording: String,
    pub elapsed_ms: u64,
}

/// The project a recording goes into from its start. Only who picked it for this one recording may have meant it for the people
/// with the project's share link (docs/API.md `client_picked`).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct IntoProject {
    pub id: String,
    /// A person picked it for this recording (Record here); else it is where this computer puts all of them (Custom words).
    pub is_picked: bool,
}

impl IntoProject {
    pub fn picked(id: String) -> Self {
        Self { id, is_picked: true }
    }

    pub fn by_itself(id: String) -> Self {
        Self { id, is_picked: false }
    }
}

/// Whether a person picked the place a recording is in: `picked` is the project they picked, and it can lie in another one since.
/// In none although one was picked: that one is gone, and no caller and no rule may pick another (contract 2.0.0-dv).
pub fn is_picked(client_id: Option<&str>, picked: Option<&str>) -> bool {
    client_id.map_or(picked.is_some(), |id| picked == Some(id))
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RecordingInfo {
    pub client_ref: String,
    pub mode: RecordingMode,
    pub source_app: String,
    pub client_id: Option<String>,
    /// The project a person picked for it ([`is_picked`]).
    pub picked_client: Option<String>,
    pub started_at: DateTime<Utc>,
    pub backend: BackendKind,
}

impl RecordingInfo {
    /// The project it is in, to start another recording as this one.
    pub fn into_project(&self) -> Option<IntoProject> {
        self.client_id.clone().map(|id| IntoProject { is_picked: is_picked(Some(&id), self.picked_client.as_deref()), id })
    }
}

#[derive(Clone, Debug)]
pub struct FinishedRecording {
    pub info: RecordingInfo,
    pub ended_at: DateTime<Utc>,
    pub output: RecordingOutput,
    /// Bookmarks in time order and the pause gaps (recorded time).
    pub markers: Vec<MarkerDto>,
    pub pauses: Vec<PauseDto>,
    /// What went wrong with the capture while it ran, for the recording's notes ("the system audio tap delivered no
    /// audio in 3 s").
    pub capture_notes: Vec<String>,
    /// Whether the other side of a call was there from the beginning.
    pub joined: Joined,
}

type LiveSinks = [Option<LiveSink>; 2];
type CheckSinks = [Option<recorder::CheckSink>; 2];

/// What the capture controller shares with its recorder thread.
#[derive(Clone, Default)]
pub struct RecorderLink {
    /// Caption sinks per channel (index = `Channel::index`), re-read whenever `live_version` changes.
    pub live: Arc<Mutex<LiveSinks>>,
    /// The sinks of a call's checks (`crate::hearing`), beside the captions' and re-read with them.
    pub checks: Arc<Mutex<CheckSinks>>,
    pub live_version: Arc<AtomicU64>,
    /// RMS level of the last packet per channel, for the meters.
    pub levels: Arc<Mutex<[f32; 2]>>,
    /// Each channel's levels over the last half minute: where a sentence heard on both channels was said.
    pub level_history: Arc<Mutex<levels::LevelHistory>>,
    /// When system audio (the other side) was last above [`health::HEARD_LEVEL`].
    pub system_heard: Arc<Mutex<Option<Instant>>>,
    /// When the microphone (this side) was last above [`health::HEARD_LEVEL`] (the after-call check, Phase 1C).
    pub mic_heard: Arc<Mutex<Option<Instant>>>,
    /// System audio frames written so far, and when one was last more than digital silence: whether the other side is
    /// being recorded at all ([`health::system_side_problem`]).
    pub system_frames: Arc<AtomicU64>,
    pub system_signal: Arc<Mutex<Option<Instant>>>,
    /// When the recorder last got any audio, silence included: none at all means the device delivers nothing.
    pub last_audio: Arc<Mutex<Option<Instant>>>,
    /// The same of the microphone alone.
    pub last_mic: Arc<Mutex<Option<Instant>>>,
}

/// The other side came for so long after the microphone's last packet: it is the microphone that gives nothing, and not the whole
/// computer. A Mac sends both together, so a stream that ends ends with both, a moment apart.
const ONLY_THE_MIC_AFTER: Duration = Duration::from_secs(1);

/// How long a running stretch (from `running_since`, the start or the last resume) has had no audio at all.
pub fn silent_ms(last_audio: Option<Instant>, running_since: Instant, now: Instant) -> u64 {
    let since = last_audio.map_or(running_since, |at| at.max(running_since));
    now.saturating_duration_since(since).as_millis() as u64
}

/// Whether "no audio at all" means the capture is broken. A microphone, and on macOS the process tap, deliver
/// packets in silence; Windows loopback delivers none while nothing plays, so a system-only note there is not watched.
pub fn no_sound_watched(streams: Streams) -> bool {
    streams.mic || cfg!(target_os = "macos")
}

/// Sent through the keep-alive sender once a paused backend has stopped: every packet captured before the pause
/// is ahead of it in the channel. No backend produces an empty packet stamped `u64::MAX`.
pub fn pause_marker() -> AudioChunk {
    AudioChunk { channel: Channel::Mic, samples: Vec::new(), ts_ns: Some(u64::MAX), discontinuity: true }
}

pub fn is_pause_marker(chunk: &AudioChunk) -> bool {
    chunk.samples.is_empty() && chunk.ts_ns == Some(u64::MAX) && chunk.discontinuity
}

/// Sent the same way before a resumed backend starts: every packet it captures is behind it in the channel. Where a
/// pause ends is a place in the channel and not a moment, because the recorder can be behind (a busy computer or disk):
/// somebody who resumes at once does so before it has even read of the pause.
pub fn resume_marker() -> AudioChunk {
    AudioChunk { discontinuity: false, ..pause_marker() }
}

pub fn is_resume_marker(chunk: &AudioChunk) -> bool {
    chunk.samples.is_empty() && chunk.ts_ns == Some(u64::MAX) && !chunk.discontinuity
}

/// Sent the same way when the person switches the voice of `side` off or on: what was said before it stands before it in
/// the channel. By the moment of the press a recorder that is behind would give away what was said while the voice was off.
pub fn quiet_marker(side: Channel, quiet: bool) -> AudioChunk {
    let pressed_ns = SystemClock.read().awake_ns.min(END - PRESSED - 1);
    AudioChunk { channel: side, samples: Vec::new(), ts_ns: Some(PRESSED + pressed_ns), discontinuity: quiet }
}

/// A [`quiet_marker`]'s time is the moment of the press (time awake) behind this one: no device's time comes near it, it is
/// the 292nd year since the computer started. The marks from [`END`] on are no press.
const PRESSED: u64 = 1 << 63;
const END: u64 = u64::MAX - 2;

/// The side of a [`quiet_marker`], whether its voice is off from there on, and when that was pressed (time awake).
pub fn quiet_from(chunk: &AudioChunk) -> Option<(Channel, bool, u64)> {
    let pressed_ns = chunk.ts_ns.filter(|ts| chunk.samples.is_empty() && *ts < END)?.checked_sub(PRESSED)?;
    Some((chunk.channel, chunk.discontinuity, pressed_ns))
}

/// Sent last of all when a recording ends: nothing after it is written. A device that hangs may keep its sender for as long as it
/// likes, so the file is finished with this and not with the last sender.
pub fn end_marker() -> AudioChunk {
    AudioChunk { channel: Channel::Mic, samples: Vec::new(), ts_ns: Some(END), discontinuity: false }
}

pub fn is_end_marker(chunk: &AudioChunk) -> bool {
    chunk.samples.is_empty() && chunk.ts_ns == Some(END)
}

/// What the person reads when the devices did not open.
pub(crate) fn refused(error: types::CaptureError) -> AppError {
    match error {
        types::CaptureError::NoAnswer => AppError::Message(crate::words::tr(crate::permissions::NOTHING_OPENED)),
        error => AppError::Audio(error.to_string()),
    }
}

/// How often the caption streams are given their silence while no packet comes from either side.
const LOOK_EVERY: Duration = Duration::from_millis(100);

/// The recorder thread's loop: writes packets until the end marker comes or every sender is gone, then finishes the files. At a pause
/// marker the recorder marks the resume point (no silence for the paused span) and drops whatever stands before the
/// next resume marker; chunks dropped this way are neither written nor sent to the caption sinks or the checks.
pub fn recorder_loop(mut recorder: Recorder, rx: Receiver<AudioChunk>, link: &RecorderLink) -> Result<RecordingOutput, String> {
    let mut seen_version = u64::MAX;
    let mut paused = false;
    let mut attach_sinks = |recorder: &mut Recorder| {
        let version = link.live_version.load(Ordering::SeqCst);
        if version != seen_version {
            let [mic, system] = link.live.lock().unwrap_or_else(|p| p.into_inner()).clone();
            recorder.attach_live(Channel::Mic, mic);
            recorder.attach_live(Channel::System, system);
            let [mic, system] = link.checks.lock().unwrap_or_else(|p| p.into_inner()).clone();
            recorder.set_check_sink(Channel::Mic, mic);
            recorder.set_check_sink(Channel::System, system);
            seen_version = version;
        }
    };
    loop {
        let chunk = match rx.recv_timeout(LOOK_EVERY) {
            Ok(chunk) => chunk,
            Err(RecvTimeoutError::Timeout) => {
                attach_sinks(&mut recorder);
                recorder.look();
                continue;
            }
            Err(RecvTimeoutError::Disconnected) => break,
        };
        if is_end_marker(&chunk) {
            break;
        }
        if is_pause_marker(&chunk) {
            recorder.mark_resume()?;
            paused = true;
            *link.levels.lock().unwrap_or_else(|p| p.into_inner()) = [0.0, 0.0];
            continue;
        }
        if is_resume_marker(&chunk) {
            paused = false;
            continue;
        }
        // Pressed in a pause it counts for what follows the pause.
        if let Some((side, quiet, pressed_ns)) = quiet_from(&chunk) {
            recorder.set_quiet_at(side, quiet, pressed_ns);
            continue;
        }
        if paused {
            continue; // not captured, not streamed
        }
        attach_sinks(&mut recorder);
        let system = chunk.channel == Channel::System;
        if system {
            link.system_frames.fetch_add(chunk.samples.len() as u64, Ordering::Relaxed);
            if health::has_signal(&chunk.samples) {
                *link.system_signal.lock().unwrap_or_else(|p| p.into_inner()) = Some(Instant::now());
            }
        }
        if !chunk.samples.is_empty() {
            let now = Some(Instant::now());
            *link.last_audio.lock().unwrap_or_else(|p| p.into_inner()) = now;
            if !system {
                *link.last_mic.lock().unwrap_or_else(|p| p.into_inner()) = now;
            }
        }
        let channel = chunk.channel;
        recorder.push(chunk)?;
        let levels = recorder.levels();
        *link.levels.lock().unwrap_or_else(|p| p.into_inner()) = levels;
        link.level_history.lock().unwrap_or_else(|p| p.into_inner()).push(channel, crate::stt::now_ms(), levels[channel.index()]);
        if system && levels[Channel::System.index()] >= health::HEARD_LEVEL {
            *link.system_heard.lock().unwrap_or_else(|p| p.into_inner()) = Some(Instant::now());
        }
        if !system && levels[Channel::Mic.index()] >= health::HEARD_LEVEL {
            *link.mic_heard.lock().unwrap_or_else(|p| p.into_inner()) = Some(Instant::now());
        }
    }
    recorder.finish()
}

struct Active {
    info: RecordingInfo,
    streams: Streams,
    /// `None` while paused (the devices are released).
    backend: Option<Box<dyn CaptureBackend>>,
    /// Keeps the recorder thread alive while no backend holds a sender (pause); dropped at stop.
    keepalive: Sender<AudioChunk>,
    thread: JoinHandle<Result<RecordingOutput, String>>,
    link: RecorderLink,
    clock: RecordingClock,
    notes: RecordingNotes,
    /// Start of the current running stretch (start or last resume), for the far-side silence check.
    running_since: Instant,
    /// Since when the system side is looked at (start, resume or a try again), and the frames written before then.
    system_since: Instant,
    system_frames_before: u64,
    /// The backend's count of empty system buffers then (`CaptureBackend::system_empty_buffers`).
    system_empty_before: u64,
    /// The computer had not opened its sound at the last look: only the microphone was recorded.
    waits_for_system: bool,
    /// From when on the other side is recorded, once it has joined; it stays none until its first sound is written.
    joined: Joined,
    /// The frames of the other side at the last look, and the recorded time when they last grew.
    system_seen: (u64, u64),
    /// The other side was there, and is missing from this recorded time on, with so many frames: the devices changed, and the computer
    /// has not opened its sound again.
    missing_from: Option<(u64, u64)>,
    /// What went wrong with the capture, each said once (`note`).
    capture_notes: Vec<String>,
}

impl Active {
    /// The system side is looked at afresh from now.
    fn look_at_system_from(&mut self, now: Instant) {
        self.system_since = now;
        self.system_frames_before = self.link.system_frames.load(Ordering::Relaxed);
        self.system_empty_before = self.backend.as_ref().map_or(0, |b| b.system_empty_buffers());
    }
}

/// The other side of a call whose computer opened its sound late.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub enum Joined {
    /// It was there from the beginning, or nobody waits for it.
    #[default]
    InTime,
    /// It never came so far.
    NotYet,
    /// It never came, though the computer has answered: the person did not allow it, or it could not open.
    Refused,
    /// Its first sound stands here in the recorded time.
    From(u64),
}

/// The computer has answered for the other side, and not with sound: it said no, or what it opened carries no data, as a Mac does
/// after a no.
fn has_answered(backend: &dyn CaptureBackend) -> bool {
    backend.system_empty_buffers() > 0 || backend.system_failure().is_some_and(|why| why != types::NOT_YET)
}

/// The note of a recording whose other side joined late, with the moment.
fn joined_note(from_ms: u64) -> String {
    let seconds = from_ms / 1_000;
    format!("The other side is recorded from {}:{:02} on; before that only the microphone is", seconds / 60, seconds % 60)
}

/// The note of a recording whose other side was away for a while, after it was there; without `to_ms` until the end.
fn missing_note(from_ms: u64, to_ms: Option<u64>) -> String {
    let at = |ms: u64| format!("{}:{:02}", ms / 60_000, ms / 1_000 % 60);
    let to = to_ms.map_or_else(|| "the end".to_owned(), at);
    format!("The other side is missing from {} to {to}: this computer had not opened its sound", at(from_ms))
}

/// What opens the devices now.
#[derive(Clone, Copy)]
struct Opens {
    /// The start of a note. It has recorded nothing yet.
    is_note: bool,
    /// A call began meanwhile: the note leaves the devices to it.
    gives_way: bool,
}

/// What opens the devices for a start or a resume, one at a time. Nobody else waits for it.
struct Turn<'a>(&'a CaptureController);

impl Drop for Turn<'_> {
    fn drop(&mut self) {
        *self.0.opens.lock().unwrap_or_else(|p| p.into_inner()) = None;
        self.0.opened.notify_all();
    }
}

pub struct CaptureController {
    /// Never held while a device opens: everybody asks through it.
    active: Mutex<Option<Active>>,
    /// The start or the resume that opens the devices now.
    opens: Mutex<Option<Opens>>,
    opened: std::sync::Condvar,
    /// Counts the stops and the pauses: what opens for a press before one of them is not wanted any more.
    ends: AtomicU64,
    /// Counts the person's Stops alone: a call that takes the place of a note ends what the note opens, and goes on itself.
    stops: AtomicU64,
    /// What recorded time is counted with.
    sleep_clock: Box<dyn SleepClock + Sync>,
}

impl Default for CaptureController {
    fn default() -> Self {
        Self { active: Mutex::default(), opens: Mutex::default(), opened: std::sync::Condvar::new(), ends: AtomicU64::new(0), stops: AtomicU64::new(0), sleep_clock: Box::new(SystemClock) }
    }
}

/// Keeps the holes that this backend found, in recorded time. It is asked while its clock runs: the time of a pause belongs to
/// no hole.
fn keep_missing(recording: &str, clock: &RecordingClock, backend: &mut dyn CaptureBackend) {
    let at = |awake_ns: u64| clock.elapsed_ms(sleep::Reading { awake_ns, asleep_ns: 0 });
    for hole in backend.take_missing() {
        missing_sound::keep(recording, missing_sound::Missing { from_ms: at(hole.from_ns), to_ms: at(hole.to_ns), maybe: hole.maybe });
    }
}

fn streams_for(mode: RecordingMode) -> Streams {
    match mode {
        RecordingMode::Call => Streams { mic: true, system: true },
        RecordingMode::VoiceNote => Streams { mic: false, system: true },
        RecordingMode::MicNote => Streams { mic: true, system: false },
    }
}

impl CaptureController {
    fn lock(&self) -> std::sync::MutexGuard<'_, Option<Active>> {
        self.active.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The turn to open the devices, waited for as long as one opening may take; none when another one takes longer. `starts`: the
    /// recording that begins with it. A note that still opens makes room for a call, which waits for that as long as it `goes_on`.
    fn turn(&self, starts: Option<RecordingMode>, goes_on: &dyn Fn() -> bool) -> Option<Turn<'_>> {
        let (since, is_call) = (Instant::now(), starts == Some(RecordingMode::Call));
        let mut opens = self.opens.lock().unwrap_or_else(|p| p.into_inner());
        while let Some(other) = opens.as_mut() {
            other.gives_way |= is_call && other.is_note;
            let is_waited_for = if is_call && other.gives_way { goes_on() } else { since.elapsed() < in_time::OPENS_WITHIN };
            if !is_waited_for {
                return None;
            }
            opens = self.opened.wait_timeout(opens, in_time::LOOK_EVERY).unwrap_or_else(|p| p.into_inner()).0;
        }
        *opens = Some(Opens { is_note: starts.is_some() && !is_call, gives_way: false });
        Some(Turn(self))
    }

    /// Whether the note that opens the devices now leaves them to a call.
    fn gives_way(&self) -> bool {
        self.opens.lock().unwrap_or_else(|p| p.into_inner()).is_some_and(|opens| opens.gives_way)
    }

    pub fn is_recording(&self) -> bool {
        self.lock().is_some()
    }

    /// Whether a start or a resume opens the devices now: nothing may record yet, and it needs no other start.
    pub fn is_opening(&self) -> bool {
        self.opens.lock().unwrap_or_else(|p| p.into_inner()).is_some()
    }

    /// Whether the running recording's writer has stopped by itself (a write failed or it panicked): the recording still
    /// says it runs, but nothing more is kept (the pill's watchdog ends it).
    pub fn recorder_stopped(&self) -> bool {
        self.lock().as_ref().is_some_and(|a| a.thread.is_finished())
    }

    /// True while a recording exists and is paused.
    pub fn is_paused(&self) -> bool {
        self.lock().as_ref().is_some_and(|a| a.backend.is_none())
    }

    /// Recorded time of the current recording (paused time and sleep excluded); 0 when idle.
    pub fn elapsed_ms(&self) -> u64 {
        self.lock().as_ref().map(|a| a.clock.elapsed_ms(self.sleep_clock.read())).unwrap_or(0)
    }

    pub fn info(&self) -> Option<RecordingInfo> {
        self.lock().as_ref().map(|a| a.info.clone())
    }

    /// The current recording and its recorded time now, read together; none when idle.
    pub fn moment(&self) -> Option<Moment> {
        self.lock().as_ref().map(|a| Moment { recording: a.info.client_ref.clone(), elapsed_ms: a.clock.elapsed_ms(self.sleep_clock.read()) })
    }

    pub fn levels(&self) -> [f32; 2] {
        self.lock()
            .as_ref()
            .filter(|a| a.backend.is_some())
            .map(|a| *a.link.levels.lock().unwrap_or_else(|p| p.into_inner()))
            .unwrap_or([0.0, 0.0])
    }

    /// Each channel's level (RMS 0-1) from `from_ms` to `to_ms` (wall clock) in the running recording, index
    /// [`Channel::index`]; none for a channel that captured nothing then.
    pub fn levels_between(&self, from_ms: u64, to_ms: u64) -> [Option<f32>; 2] {
        self.lock()
            .as_ref()
            .map(|a| a.link.level_history.lock().unwrap_or_else(|p| p.into_inner()).levels(from_ms, to_ms))
            .unwrap_or([None, None])
    }

    /// Whether a call recording has heard (this side, the other side) at any time; none for a note or when idle.
    pub fn sides_heard(&self) -> Option<(bool, bool)> {
        let guard = self.lock();
        let active = guard.as_ref().filter(|a| a.info.mode == RecordingMode::Call)?;
        let heard = |m: &Arc<Mutex<Option<Instant>>>| m.lock().unwrap_or_else(|p| p.into_inner()).is_some();
        Some((heard(&active.link.mic_heard), heard(&active.link.system_heard)))
    }

    /// How long a running call recording has not heard the other side (since the last loud system packet, the
    /// start or the last resume); `None` when no call records or it is paused.
    pub fn far_side_silent_ms(&self) -> Option<u64> {
        let guard = self.lock();
        let active = guard.as_ref().filter(|a| a.info.mode == RecordingMode::Call && a.backend.is_some())?;
        let heard = *active.link.system_heard.lock().unwrap_or_else(|p| p.into_inner());
        let since = heard.map_or(active.running_since, |h| h.max(active.running_since));
        Some(Instant::now().saturating_duration_since(since).as_millis() as u64)
    }

    /// How long a running recording has had no audio at all, and the streams it records; none when idle,
    /// paused or not watched ([`no_sound_watched`]).
    pub fn no_sound_for(&self, now: Instant) -> Option<(u64, Streams)> {
        let guard = self.lock();
        let active = guard.as_ref().filter(|a| a.backend.is_some() && no_sound_watched(a.streams))?;
        let last = *active.link.last_audio.lock().unwrap_or_else(|p| p.into_inner());
        Some((silent_ms(last, active.running_since, now), active.streams))
    }

    /// How long the microphone of a running recording has given not one packet, silence included. None when idle, paused, or without a
    /// microphone in it, and in a call while the other side has given nothing since then either: that is [`Self::no_sound_for`]'s.
    pub fn mic_silent_for(&self, now: Instant) -> Option<u64> {
        let guard = self.lock();
        let active = guard.as_ref().filter(|a| a.backend.is_some() && a.streams.mic)?;
        let read = |at: &Arc<Mutex<Option<Instant>>>| *at.lock().unwrap_or_else(|p| p.into_inner());
        let (mic, any) = (read(&active.link.last_mic), read(&active.link.last_audio));
        let since = mic.map_or(active.running_since, |at| at.max(active.running_since));
        let is_the_mic = !active.streams.system || any.is_some_and(|at| at.saturating_duration_since(since) >= ONLY_THE_MIC_AFTER);
        is_the_mic.then(|| silent_ms(mic, active.running_since, now))
    }

    /// What the other side of a running call recording has done since it was last (re)started; none when no call
    /// records or it is paused. The facts [`health::system_side_problem`] decides from.
    pub fn system_side(&self) -> Option<health::SystemSide> {
        let mut guard = self.lock();
        let active = guard.as_mut().filter(|a| a.info.mode == RecordingMode::Call)?;
        let failure = active.backend.as_ref()?.system_failure();
        let waits = failure.as_deref() == Some(types::NOT_YET);
        let (recorded_ms, frames) = (active.clock.elapsed_ms(self.sleep_clock.read()), active.link.system_frames.load(Ordering::Relaxed));
        if frames > active.system_seen.0 {
            active.system_seen = (frames, recorded_ms);
        }
        if waits && frames == 0 {
            active.joined = Joined::NotYet;
        } else if (waits && active.joined != Joined::NotYet) || (failure.is_some() && active.missing_from.is_some()) {
            // It was there before: the call has both sides, with a hole in one, also when the answer is a no in the end.
            // What the recorder still writes meanwhile is from before.
            active.missing_from = Some((active.missing_from.map_or(active.system_seen.1, |(from_ms, _)| from_ms), frames));
        }
        if std::mem::replace(&mut active.waits_for_system, waits) && failure.is_none() {
            // It joins now: its silence counts from here, not from the start.
            active.look_at_system_from(Instant::now());
        }
        let written = active.link.system_frames.load(Ordering::Relaxed).saturating_sub(active.system_frames_before);
        // Where the first of so many frames, the newest ones, stands.
        let began_ms = |frames: u64| recorded_ms.saturating_sub(frames * 1_000 / u64::from(types::TARGET_RATE));
        if active.joined == Joined::NotYet && active.backend.as_deref().is_some_and(has_answered) {
            active.joined = Joined::Refused;
        }
        if matches!(active.joined, Joined::NotYet | Joined::Refused) && !waits && frames > 0 {
            active.joined = Joined::From(began_ms(frames));
            active.capture_notes.push(joined_note(began_ms(frames)));
        }
        if !waits && let Some((from_ms, then)) = active.missing_from.take_if(|(_, then)| frames > *then) {
            active.capture_notes.push(missing_note(from_ms, Some(began_ms(frames - then))));
        }
        let backend = active.backend.as_ref()?;
        let since = active.system_since;
        let after = |m: &Arc<Mutex<Option<Instant>>>| m.lock().unwrap_or_else(|p| p.into_inner()).is_some_and(|at| at >= since);
        Some(health::SystemSide {
            running_ms: Instant::now().saturating_duration_since(since).as_millis() as u64,
            failure,
            frames: written,
            empty_buffers: backend.system_empty_buffers().saturating_sub(active.system_empty_before),
            signal: after(&active.link.system_signal),
            mic_heard: after(&active.link.mic_heard),
            playing: false,
            heard_before: active.link.system_signal.lock().unwrap_or_else(|p| p.into_inner()).is_some(),
        })
    }

    /// Opens the system side again (System Audio Recording allowed during the recording): true when the backend can,
    /// and the check starts afresh; false when only quitting and reopening EchoLedger would.
    pub fn retry_system(&self) -> bool {
        let mut guard = self.lock();
        let Some(active) = guard.as_mut().filter(|a| a.info.mode == RecordingMode::Call) else { return false };
        let Some(backend) = active.backend.as_mut() else { return false };
        if !backend.retry_system() {
            return false;
        }
        active.look_at_system_from(Instant::now());
        true
    }

    /// Keeps a line about the capture for the recording's notes, once.
    pub fn note(&self, line: &str) {
        if let Some(active) = self.lock().as_mut()
            && !active.capture_notes.iter().any(|l| l == line)
        {
            active.capture_notes.push(line.to_string());
        }
    }

    /// Takes out the recording's notes that start with `start` (a guess that turned out wrong).
    pub fn unnote(&self, start: &str) {
        if let Some(active) = self.lock().as_mut() {
            active.capture_notes.retain(|l| !l.starts_with(start));
        }
    }

    /// What the capture has to say about its devices since it was last asked (a headset came or went, Phase 1B). Asked every
    /// second, so the holes of the other side are kept here too (`missing_sound`).
    pub fn take_device_notices(&self) -> Vec<devices::DeviceNotice> {
        let mut guard = self.lock();
        let Some(Active { info, backend: Some(backend), clock, .. }) = guard.as_mut() else { return Vec::new() };
        keep_missing(&info.client_ref, clock, backend.as_mut());
        backend.take_notices()
    }

    /// Forgets the client of the current recording when it is `client_id` (deleted on the server, A6.DR7).
    pub fn clear_client(&self, client_id: &str) {
        if let Some(active) = self.lock().as_mut()
            && active.info.client_id.as_deref() == Some(client_id)
        {
            active.info.client_id = None;
        }
    }

    /// Starts a recording. None when one runs already that somebody else began while this start waited: whoever began it does all
    /// that belongs to a beginning, once. None for a note, too, when a call began while it still opened. While a question of the
    /// computer stands, it goes on for `waits` (none: until it is ended), and only while it is `wanted`.
    pub fn start(&self, root: &Path, mode: RecordingMode, source_app: &str, project: Option<IntoProject>, waits: Option<Duration>, wanted: &dyn Fn() -> bool) -> AppResult<Option<RecordingInfo>> {
        let in_time = self.goes_on(waits);
        let began = self.begin_on(root, mode, source_app, project, &|| in_time() && wanted(), platform::start_while)?;
        Ok(began.and_then(|(info, is_new)| is_new.then_some(info)))
    }

    /// Whether what opens the devices from now on is still wanted.
    fn goes_on(&self, waits: Option<Duration>) -> impl Fn() -> bool + '_ {
        let (ends, since) = (self.ends.load(Ordering::SeqCst), Instant::now());
        move || self.ends.load(Ordering::SeqCst) == ends && waits.is_none_or(|most| since.elapsed() < most)
    }

    /// The smoke test's recording: a call of a made-up tone, written as every recording is. No device is opened.
    pub fn start_tone(&self, root: &Path) -> AppResult<RecordingInfo> {
        self.start_on(root, RecordingMode::Call, "smoke", None, |_, tx| {
            let tone = mock::LiveTone::start(tx).map_err(|e| types::CaptureError::Device(e.to_string()))?;
            Ok(Box::new(tone) as Box<dyn CaptureBackend>)
        })
    }

    /// [`CaptureController::begin_on`] for whoever is alone with it: the recording that runs then.
    fn start_on(
        &self,
        root: &Path,
        mode: RecordingMode,
        source_app: &str,
        project: Option<IntoProject>,
        open: impl FnOnce(Streams, Sender<AudioChunk>) -> Result<Box<dyn CaptureBackend>, types::CaptureError>,
    ) -> AppResult<RecordingInfo> {
        let began = self.begin_on(root, mode, source_app, project, &|| true, |streams, tx, _| open(streams, tx))?;
        began.map(|(info, _)| info).ok_or_else(|| AppError::msg("A call began in its place."))
    }

    /// [`CaptureController::start`] on the backend `open` gives: the platform's, or a test's own. The recording that runs then, and
    /// whether this start began it; none when it was a note's, and a call takes the devices.
    fn begin_on(
        &self,
        root: &Path,
        mode: RecordingMode,
        source_app: &str,
        project: Option<IntoProject>,
        goes_on: &dyn Fn() -> bool,
        open: impl FnOnce(Streams, Sender<AudioChunk>, &dyn Fn() -> bool) -> Result<Box<dyn CaptureBackend>, types::CaptureError>,
    ) -> AppResult<Option<(RecordingInfo, bool)>> {
        let ends = self.ends.load(Ordering::SeqCst);
        let turn = self.turn(Some(mode), goes_on);
        if let Some(info) = self.info() {
            return Ok(Some((info, false)));
        }
        let Some(_turn) = turn else {
            if !goes_on() {
                return Err(refused(types::CaptureError::NoAnswer));
            }
            // The start before this one still waits for the computer, and records by itself when that answers.
            return Err(AppError::Message(crate::words::tr(crate::permissions::STILL_OPENS)));
        };
        let client_ref = uuid::Uuid::new_v4().to_string();
        let dir = root.join(&client_ref);
        let (tx, rx) = channel::<AudioChunk>();
        let streams = streams_for(mode);
        // Nothing is held here: the app goes on while the computer thinks about it.
        let backend = match open(streams, tx.clone(), &|| goes_on() && !self.gives_way()) {
            Ok(backend) => backend,
            Err(_) if self.gives_way() => return Ok(None),
            Err(error) => return Err(refused(error)),
        };
        let mut guard = self.lock();
        let gives_way = self.gives_way();
        if gives_way || self.ends.load(Ordering::SeqCst) != ends || !goes_on() {
            drop(guard);
            drop(backend);
            if gives_way {
                return Ok(None);
            }
            return Err(AppError::Message(crate::words::tr(crate::permissions::STOPPED_FIRST)));
        }
        let info = RecordingInfo {
            client_ref,
            mode,
            source_app: source_app.to_string(),
            picked_client: project.as_ref().filter(|p| p.is_picked).map(|p| p.id.clone()),
            client_id: project.map(|p| p.id),
            started_at: Utc::now(),
            backend: backend.kind(),
        };

        let link = RecorderLink::default();
        let mono = match mode {
            RecordingMode::Call => None,
            RecordingMode::VoiceNote => Some(Channel::System),
            RecordingMode::MicNote => Some(Channel::Mic),
        };
        // Before the recorder's thread, which makes it too: whose a recording is and what it is are written beside its sound as
        // soon as this returns. One that cannot be made is the thread's to say, as before.
        let _ = std::fs::create_dir_all(&dir);
        let thread = spawn_recorder(dir, mono, rx, link.clone());

        let now = Instant::now();
        *guard = Some(Active {
            info: info.clone(),
            streams,
            backend: Some(backend),
            keepalive: tx,
            thread,
            link,
            clock: RecordingClock::new(self.sleep_clock.read()),
            notes: RecordingNotes::default(),
            running_since: now,
            system_since: now,
            system_frames_before: 0,
            system_empty_before: 0,
            waits_for_system: false,
            joined: Joined::default(),
            system_seen: (0, 0),
            missing_from: None,
            capture_notes: Vec::new(),
        });
        Ok(Some((info, true)))
    }

    /// Pauses the recording: the backend stops (devices released, OS microphone indicator off) and the recorder is
    /// told where the pause begins. Pausing a paused recording changes nothing.
    pub fn pause(&self) -> AppResult<()> {
        let mut guard = self.lock();
        let active = guard.as_mut().ok_or_else(|| AppError::msg("Nothing is recording."))?;
        self.end_opening(); // a resume that still opens the devices ends with it
        let Some(mut backend) = active.backend.take() else { return Ok(()) };
        backend.stop(); // joins the capture threads: every captured packet is in the channel now
        keep_missing(&active.info.client_ref, &active.clock, backend.as_mut());
        drop(backend);
        let _ = active.keepalive.send(pause_marker());
        let now = self.sleep_clock.read();
        active.notes.paused(active.clock.elapsed_ms(now));
        active.clock.pause(now);
        *active.link.levels.lock().unwrap_or_else(|p| p.into_inner()) = [0.0, 0.0];
        Ok(())
    }

    /// Ends a start or a resume that still opens the devices: what it opens is closed and records nothing.
    pub fn end_opening(&self) {
        self.ends.fetch_add(1, Ordering::SeqCst);
    }

    /// The person pressed Stop: every start that has begun by now is over, also one that has not come to its devices yet
    /// ([`CaptureController::is_stopped`]).
    pub fn stop_pressed(&self) {
        self.stops.fetch_add(1, Ordering::SeqCst);
        self.end_opening();
    }

    /// Whether the person has pressed Stop since now. For a start from its first step on: it may wait long before it opens the devices,
    /// for what the computer allows or for the end of a note.
    pub fn is_stopped(&self) -> impl Fn() -> bool + '_ {
        let stops = self.stops.load(Ordering::SeqCst);
        move || self.stops.load(Ordering::SeqCst) != stops
    }

    /// Resumes a paused recording on fresh devices. The recorder is told first, so the new backend's first packet is
    /// already accepted; on a device error the recording stays paused.
    pub fn resume(&self) -> AppResult<()> {
        let ends = self.ends.load(Ordering::SeqCst);
        self.resume_on(|streams, tx| platform::start_while(streams, tx, &|| self.ends.load(Ordering::SeqCst) == ends))
    }

    /// [`CaptureController::resume`] with what opens the devices, so the tests resume without any.
    fn resume_on(&self, open: impl FnOnce(Streams, Sender<AudioChunk>) -> Result<Box<dyn CaptureBackend>, types::CaptureError>) -> AppResult<()> {
        let nothing = || AppError::msg("Nothing is paused.");
        let ends = self.ends.load(Ordering::SeqCst);
        let turn = self.turn(None, &|| true);
        let (recording, streams, keepalive) = {
            let guard = self.lock();
            let active = guard.as_ref().filter(|a| a.backend.is_none()).ok_or_else(nothing)?;
            (active.info.client_ref.clone(), active.streams, active.keepalive.clone())
        };
        let Some(_turn) = turn else { return Err(refused(types::CaptureError::NoAnswer)) };
        let _ = keepalive.send(resume_marker());
        let marks = keepalive.clone();
        // Nothing is held here, as at the start.
        let opened = open(streams, keepalive);
        let mut guard = self.lock();
        let Some(active) = guard.as_mut().filter(|a| a.info.client_ref == recording) else { return Err(nothing()) };
        let is_wanted = self.ends.load(Ordering::SeqCst) == ends;
        match opened {
            Ok(backend) if !is_wanted => {
                // Paused again meanwhile. Closed first: what it still brought is dropped with the pause.
                drop(guard);
                drop(backend);
                let _ = marks.send(pause_marker());
                Err(nothing())
            }
            Ok(backend) => {
                active.backend = Some(backend);
                let (now, at) = (Instant::now(), self.sleep_clock.read());
                active.notes.resumed(active.clock.paused_ms(at));
                active.clock.resume(at);
                active.running_since = now;
                active.look_at_system_from(now);
                Ok(())
            }
            Err(e) => {
                // Back to "paused" for the recorder too: nothing may be written until a resume succeeds.
                let _ = active.keepalive.send(pause_marker());
                Err(if is_wanted { refused(e) } else { nothing() })
            }
        }
    }

    /// Bookmarks the current recording at the recorded time now (B3). Paused recordings take the pause point.
    pub fn mark(&self, tag: Option<&str>, note: Option<&str>) -> AppResult<MarkerDto> {
        let mut guard = self.lock();
        let active = guard.as_mut().ok_or_else(|| AppError::msg("Nothing is recording."))?;
        let at_ms = active.clock.elapsed_ms(self.sleep_clock.read());
        active.notes.mark(at_ms, tag, note).ok_or_else(|| AppError::msg("This recording already has 500 bookmarks."))
    }

    /// Sets the tag or note of the latest bookmark; false when the recording has none.
    pub fn tag_last_mark(&self, tag: Option<&str>, note: Option<&str>) -> bool {
        self.lock().as_mut().is_some_and(|a| a.notes.tag_last(tag, note))
    }

    /// Removes the latest bookmark of the current recording.
    pub fn undo_mark(&self) -> Option<MarkerDto> {
        self.lock().as_mut().and_then(|a| a.notes.undo_mark())
    }

    /// Bookmarks of the current recording so far, in the order they were made.
    pub fn markers(&self) -> Vec<MarkerDto> {
        self.lock().as_ref().map(|a| a.notes.markers.clone()).unwrap_or_default()
    }

    /// Routes live PCM (16 kHz s16le mono) of `channel` to a caption stream, or detaches it.
    pub fn set_live_sink(&self, channel: Channel, sink: Option<LiveSink>) {
        if let Some(active) = self.lock().as_ref() {
            active.link.live.lock().unwrap_or_else(|p| p.into_inner())[channel.index()] = sink;
            active.link.live_version.fetch_add(1, Ordering::SeqCst);
        }
    }

    /// The caption streams broke and new ones are on their way: what is said meanwhile is kept for them
    /// ([`live_feed::KEPT`]).
    pub fn keep_live_sound(&self) {
        self.change_live(|sink| Some(sink.broken()));
    }

    /// No new ones are on their way any more: what was kept for them goes. A stream that is open goes on.
    pub fn forget_live_sound(&self) {
        self.change_live(LiveSink::unless_broken);
    }

    fn change_live(&self, change: impl Fn(LiveSink) -> Option<LiveSink>) {
        if let Some(active) = self.lock().as_ref() {
            for sink in active.link.live.lock().unwrap_or_else(|p| p.into_inner()).iter_mut() {
                *sink = sink.take().and_then(&change);
            }
            active.link.live_version.fetch_add(1, Ordering::SeqCst);
        }
    }

    /// Hands `channel`'s sound, as it is written, to the checks of the call `recording` (`crate::hearing`), or stops that.
    /// Only a call has any: a note's sound goes nowhere, and neither does that of a call which began meanwhile.
    pub fn set_check_sink(&self, recording: &str, channel: Channel, sink: Option<recorder::CheckSink>) {
        if let Some(active) = self.lock().as_ref().filter(|a| a.info.mode == RecordingMode::Call && a.info.client_ref == recording) {
            active.link.checks.lock().unwrap_or_else(|p| p.into_inner())[channel.index()] = sink;
            active.link.live_version.fetch_add(1, Ordering::SeqCst);
        }
    }

    /// The person muted `channel` in the call `recording`, or not any more: the captions and the checks get silence
    /// ([`Recorder::set_quiet`]), the recording goes on as it was. It ends with this recording.
    pub fn set_quiet(&self, recording: &str, channel: Channel, quiet: bool) {
        if let Some(active) = self.lock().as_ref().filter(|a| a.info.mode == RecordingMode::Call && a.info.client_ref == recording) {
            let _ = active.keepalive.send(quiet_marker(channel, quiet)); // a writer that is gone gives nothing to anybody
        }
    }

    pub fn stop(&self) -> AppResult<Option<FinishedRecording>> {
        self.detach().map(Stopping::finish).transpose()
    }

    /// Stops the capture now and hands back what its writer still has to do ([`Stopping::finish`]): from here nothing
    /// records, and another recording may start at once (a call that starts during a voice note).
    pub fn detach(&self) -> Option<Stopping> {
        let active = {
            let mut guard = self.lock();
            self.end_opening(); // a start or a resume that still opens the devices ends with it
            guard.take()?
        };
        let Active { info, backend, keepalive, thread, clock, notes, mut capture_notes, mut joined, missing_from, .. } = active;
        // It may have answered since the last look.
        if joined == Joined::NotYet && backend.as_deref().is_some_and(has_answered) {
            joined = Joined::Refused;
        }
        capture_notes.extend(missing_from.map(|(from_ms, _)| missing_note(from_ms, None)));
        if let Some(mut backend) = backend {
            backend.stop(); // every captured packet is in the channel now
            keep_missing(&info.client_ref, &clock, backend.as_mut());
        }
        let _ = keepalive.send(end_marker()); // the recorder thread drains and finishes, whoever still has a sender
        let (markers, pauses) = notes.finish();
        Some(Stopping { info, ended_at: Utc::now(), thread, markers, pauses, capture_notes, joined })
    }
}

/// A recording whose capture has stopped while its writer drains what was captured and writes its files.
pub struct Stopping {
    info: RecordingInfo,
    ended_at: DateTime<Utc>,
    thread: JoinHandle<Result<RecordingOutput, String>>,
    markers: Vec<MarkerDto>,
    pauses: Vec<PauseDto>,
    capture_notes: Vec<String>,
    joined: Joined,
}

impl Stopping {
    pub fn info(&self) -> &RecordingInfo {
        &self.info
    }

    /// Waits for the writer: the recording's files, or why they could not be finished.
    pub fn finish(self) -> AppResult<FinishedRecording> {
        let Stopping { info, ended_at, thread, markers, pauses, capture_notes, joined } = self;
        let output = thread.join().map_err(|_| AppError::Audio("recorder thread panicked".into()))?.map_err(AppError::Audio)?;
        Ok(FinishedRecording { info, ended_at, output, markers, pauses, capture_notes, joined })
    }
}

fn spawn_recorder(dir: PathBuf, mono: Option<Channel>, rx: Receiver<AudioChunk>, link: RecorderLink) -> JoinHandle<Result<RecordingOutput, String>> {
    std::thread::Builder::new()
        .name("el-recorder".into())
        .spawn(move || {
            let recorder = match mono {
                Some(channel) => Recorder::create_mono(&dir, channel)?,
                None => Recorder::create(&dir, false)?,
            };
            recorder_loop(recorder, rx, &link)
        })
        .expect("spawn recorder thread")
}

/// Mic-only capture for dictation: forwards live PCM to the dictation stream, writes nothing to disk.
pub struct MicStream {
    backend: Box<dyn CaptureBackend>,
    /// Ends the thread, also when a device that hangs keeps its own sender.
    end: Sender<AudioChunk>,
    thread: Option<JoinHandle<()>>,
}

impl MicStream {
    pub fn start(sink: UnboundedSender<Vec<u8>>) -> AppResult<Self> {
        Self::start_with_level(sink, Arc::new(std::sync::atomic::AtomicU32::new(0)))
    }

    /// Like [`MicStream::start`], keeping the RMS level (0-1, as `f32` bits) of the latest packet in `level` for the
    /// dictation flow bar.
    pub fn start_with_level(sink: UnboundedSender<Vec<u8>>, level: Arc<std::sync::atomic::AtomicU32>) -> AppResult<Self> {
        let (tx, rx): (Sender<AudioChunk>, _) = channel();
        let backend = platform::start(Streams { mic: true, system: false }, tx.clone()).map_err(refused)?;
        let thread = std::thread::Builder::new()
            .name("el-dictation-mic".into())
            .spawn(move || mic_only::forward(rx, sink, level))
            .map_err(AppError::Io)?;
        Ok(Self { backend, end: tx, thread: Some(thread) })
    }

    pub fn stop(mut self) {
        self.backend.stop();
        let _ = self.end.send(end_marker());
        if let Some(t) = self.thread.take() {
            let _ = t.join();
        }
    }
}

#[cfg(test)]
mod tests;

#[cfg(test)]
mod late_tests;

#[cfg(test)]
mod no_sound_tests {
    use super::*;
    use std::time::Duration;

    #[test]
    fn a_microphone_is_always_watched_system_only_where_silence_still_delivers() {
        assert!(no_sound_watched(Streams { mic: true, system: false }));
        assert!(no_sound_watched(Streams { mic: true, system: true }));
        assert_eq!(no_sound_watched(Streams { mic: false, system: true }), cfg!(target_os = "macos"));
    }

    /// What the pill's "No sound is coming in" reads: when the recorder last got audio (silence counts: the device
    /// delivers), never set by a pause marker alone.
    #[test]
    fn the_recorder_notes_when_audio_last_arrived() {
        let dir = tempfile::tempdir().unwrap();
        let recorder = Recorder::create_mono(dir.path(), Channel::Mic).unwrap();
        let (tx, rx) = channel::<AudioChunk>();
        let link = RecorderLink::default();
        let seen = link.clone();
        let thread = std::thread::spawn(move || recorder_loop(recorder, rx, &link));
        tx.send(pause_marker()).unwrap();
        tx.send(AudioChunk { channel: Channel::Mic, samples: vec![0.0; 160], ts_ns: Some(1), discontinuity: false }).unwrap();
        drop(tx);
        thread.join().unwrap().unwrap();
        assert!(seen.last_audio.lock().unwrap().is_none(), "paused: what came after the marker was never recorded");

        let dir = tempfile::tempdir().unwrap();
        let recorder = Recorder::create_mono(dir.path(), Channel::Mic).unwrap();
        let (tx, rx) = channel::<AudioChunk>();
        let link = RecorderLink::default();
        let seen = link.clone();
        let thread = std::thread::spawn(move || recorder_loop(recorder, rx, &link));
        tx.send(AudioChunk { channel: Channel::Mic, samples: vec![0.0; 160], ts_ns: Some(1), discontinuity: false }).unwrap();
        drop(tx);
        thread.join().unwrap().unwrap();
        assert!(seen.last_audio.lock().unwrap().is_some(), "silence is sound coming in");
    }

    #[test]
    fn no_sound_counts_from_the_start_the_last_resume_or_the_last_audio() {
        let start = Instant::now();
        let now = start + Duration::from_secs(7);
        assert_eq!(silent_ms(None, start, now), 7_000, "nothing since the start");
        assert_eq!(silent_ms(Some(start + Duration::from_secs(6)), start, now), 1_000);
        assert_eq!(silent_ms(Some(start), start + Duration::from_secs(5), now), 2_000, "a resume starts it again");
    }

    /// A backend that captures nothing by itself: the test sends its packets.
    struct Silent {
        _tx: Sender<AudioChunk>,
    }

    impl CaptureBackend for Silent {
        fn kind(&self) -> BackendKind {
            BackendKind::CoreAudioTap
        }
        fn stop(&mut self) {}
    }

    fn start(controller: &CaptureController, root: &Path, mode: RecordingMode) -> Sender<AudioChunk> {
        let sender = Arc::new(Mutex::new(None));
        let keep = sender.clone();
        controller
            .start_on(root, mode, "test", None, move |_, tx| {
                *keep.lock().unwrap() = Some(tx.clone());
                Ok(Box::new(Silent { _tx: tx }) as Box<dyn CaptureBackend>)
            })
            .unwrap();
        sender.lock().unwrap().take().unwrap()
    }

    #[test]
    fn a_running_recording_with_no_audio_is_counted_and_a_packet_resets_it() {
        let dir = tempfile::tempdir().unwrap();
        let controller = CaptureController::default();
        let tx = start(&controller, dir.path(), RecordingMode::MicNote);
        let later = Instant::now() + Duration::from_secs(6);
        let (ms, streams) = controller.no_sound_for(later).expect("watched");
        assert!(ms >= 6_000 && streams == Streams { mic: true, system: false }, "{ms}");
        // An empty packet is no sound; a packet of silence is (the device delivers).
        tx.send(AudioChunk { channel: Channel::Mic, samples: Vec::new(), ts_ns: Some(1), discontinuity: false }).unwrap();
        tx.send(AudioChunk { channel: Channel::Mic, samples: vec![0.0; 160], ts_ns: Some(2), discontinuity: false }).unwrap();
        let waited = Instant::now();
        while controller.no_sound_for(Instant::now()).is_some_and(|(ms, _)| ms >= 1_000) || waited.elapsed() < Duration::from_millis(50) {
            assert!(waited.elapsed() < Duration::from_secs(5), "the recorder took the packet");
            std::thread::sleep(Duration::from_millis(10));
        }
        assert!(controller.no_sound_for(Instant::now()).unwrap().0 < 1_000);
        // Paused: nothing is expected.
        controller.pause().unwrap();
        assert_eq!(controller.no_sound_for(later), None, "paused");
        drop(tx);
        controller.stop().unwrap();
        // A voice note of this computer's sound: watched where silence still delivers (a Mac), never on Windows.
        let tx = start(&controller, dir.path(), RecordingMode::VoiceNote);
        let note = controller.no_sound_for(Instant::now() + Duration::from_secs(6));
        assert_eq!(note.map(|(_, streams)| streams.mic), if cfg!(target_os = "macos") { Some(false) } else { None });
        drop(tx);
        controller.stop().unwrap();
        assert_eq!(controller.no_sound_for(later), None, "nothing records");
    }

    #[test]
    fn the_recording_ticker_says_no_sound_on_the_pill() {
        let actions = include_str!("../actions.rs");
        let ticker = &actions[actions.find("take_device_notices(&app);").expect("the ticker")..];
        let ticker = &ticker[..ticker.find("emit_recording_state(&app);").unwrap()];
        assert!(ticker.contains("state.capture.no_sound_for(Instant::now())") && ticker.contains(".set_no_sound(no_sound_line_now);"), "{ticker}");
        // And of the microphone alone, but for one that is not allowed, which has its own line.
        let (before, after) = ticker.split_once(".look_at_mic(mic_silent, Instant::now());").expect("looked at");
        assert!(before.contains("let mic_silent = state.capture.mic_silent_for(Instant::now()).filter(|_| !mic_missing);"), "{ticker}");
        assert!(after.contains(".note(Instant::now())"), "before the note is read");
    }

    /// Until the recorder has taken what was sent.
    fn until(is: impl Fn() -> bool) {
        let waited = Instant::now();
        while !is() {
            assert!(waited.elapsed() < Duration::from_secs(5), "the recorder took the packet");
            std::thread::sleep(Duration::from_millis(5));
        }
    }

    fn sound(channel: Channel, ts_ns: u64) -> AudioChunk {
        AudioChunk { channel, samples: vec![0.0; 160], ts_ns: Some(ts_ns), discontinuity: false }
    }

    /// Mac 15, real recordings of 27 December: a combined device was the microphone, the other side came all the time, and nobody was
    /// told, because only "no packet at all" was watched.
    #[test]
    fn a_microphone_that_gives_nothing_in_a_call_is_counted_though_the_other_side_comes() {
        let dir = tempfile::tempdir().unwrap();
        let controller = CaptureController::default();
        let tx = start(&controller, dir.path(), RecordingMode::Call);
        let later = Instant::now() + Duration::from_secs(6);
        assert_eq!(controller.mic_silent_for(later), None, "nothing came of anybody: that is no sound at all");
        assert!(controller.no_sound_for(later).unwrap().0 >= 5_000);
        std::thread::sleep(ONLY_THE_MIC_AFTER);
        tx.send(sound(Channel::System, 1)).unwrap();
        until(|| controller.mic_silent_for(later).is_some());
        assert!(controller.mic_silent_for(later).unwrap() >= 5_000, "from the start on, the other side's packets do not count");
        assert!(controller.no_sound_for(Instant::now()).unwrap().0 < 1_000, "why nobody was told");
        // An empty packet is none. Silence is one: a quiet or muted person.
        tx.send(AudioChunk { samples: Vec::new(), ..sound(Channel::Mic, 2) }).unwrap();
        tx.send(sound(Channel::System, 3)).unwrap();
        std::thread::sleep(Duration::from_millis(50));
        assert!(controller.mic_silent_for(later).is_some());
        tx.send(sound(Channel::Mic, 4)).unwrap();
        until(|| controller.mic_silent_for(later).is_none());
        tx.send(sound(Channel::System, 5)).unwrap();
        std::thread::sleep(Duration::from_millis(50));
        assert_eq!(controller.mic_silent_for(later), None, "a Mac's stream that ends sends its last of both a moment apart");
        // Paused: nothing is expected. Again: counted from there.
        controller.pause().unwrap();
        assert_eq!(controller.mic_silent_for(later), None, "paused");
        drop(tx);
        controller.stop().unwrap();
        assert_eq!(controller.mic_silent_for(later), None, "nothing records");
    }

    #[test]
    fn a_note_of_the_microphone_alone_is_counted_and_one_of_this_computer_s_sound_has_none() {
        let dir = tempfile::tempdir().unwrap();
        let controller = CaptureController::default();
        let tx = start(&controller, dir.path(), RecordingMode::MicNote);
        let later = Instant::now() + Duration::from_secs(6);
        assert!(controller.mic_silent_for(later).unwrap() >= 5_000);
        tx.send(sound(Channel::Mic, 1)).unwrap();
        until(|| controller.link_has_mic());
        assert!(controller.mic_silent_for(Instant::now()).unwrap() < 1_000);
        drop(tx);
        controller.stop().unwrap();
        let tx = start(&controller, dir.path(), RecordingMode::VoiceNote);
        assert_eq!(controller.mic_silent_for(later), None);
        drop(tx);
        controller.stop().unwrap();
    }

    impl CaptureController {
        fn link_has_mic(&self) -> bool {
            self.lock().as_ref().is_some_and(|active| active.link.last_mic.lock().unwrap().is_some())
        }
    }

    /// The captions' streams are given their time by the loop itself: a side that is quiet can send nothing at all.
    #[test]
    fn the_captions_get_their_silence_while_no_packet_comes() {
        let dir = tempfile::tempdir().unwrap();
        let recorder = Recorder::create_mono(dir.path(), Channel::System).unwrap();
        let (tx, rx) = channel::<AudioChunk>();
        let (to, mut from) = tokio::sync::mpsc::unbounded_channel::<Vec<u8>>();
        let link = RecorderLink::default();
        link.live.lock().unwrap()[Channel::System.index()] = Some(to.into());
        link.live_version.fetch_add(1, Ordering::SeqCst);
        let thread = std::thread::spawn(move || recorder_loop(recorder, rx, &link));
        tx.send(AudioChunk { channel: Channel::System, samples: vec![0.5; 160], ts_ns: Some(1), discontinuity: false }).unwrap();
        let (mut bytes, waited) = (0, Instant::now());
        while bytes < 320 + 32 * 200 && waited.elapsed() < Duration::from_secs(10) {
            bytes += from.try_recv().map_or(0, |piece| piece.len());
            std::thread::sleep(Duration::from_millis(5));
        }
        assert!(bytes >= 320 + 32 * 200, "one packet, then 0.2 s of silence as it passes: {bytes} bytes");
        drop(tx);
        thread.join().unwrap().unwrap();
    }

    #[test]
    fn an_empty_packet_leaves_no_trace_of_sound() {
        let dir = tempfile::tempdir().unwrap();
        let recorder = Recorder::create_mono(dir.path(), Channel::Mic).unwrap();
        let (tx, rx) = channel::<AudioChunk>();
        let link = RecorderLink::default();
        let seen = link.clone();
        let thread = std::thread::spawn(move || recorder_loop(recorder, rx, &link));
        tx.send(AudioChunk { channel: Channel::Mic, samples: Vec::new(), ts_ns: Some(1), discontinuity: false }).unwrap();
        drop(tx);
        let _ = thread.join().unwrap();
        assert!(seen.last_audio.lock().unwrap().is_none());
    }
}

/// A pause and a resume with a recorder that is behind: what counts is where they stand among the packets, never when the
/// recorder gets there.
#[cfg(test)]
mod pause_tests {
    use super::*;

    const BEFORE: f32 = 0.1;
    const PAUSED: f32 = 0.5;
    const AFTER: f32 = 0.2;

    /// Devices of a test: they capture nothing by themselves.
    pub(super) struct Devices {
        _tx: Sender<AudioChunk>,
    }

    impl CaptureBackend for Devices {
        fn kind(&self) -> BackendKind {
            BackendKind::CoreAudioTap
        }
        fn stop(&mut self) {}
    }

    pub(super) fn devices(tx: Sender<AudioChunk>) -> Result<Box<dyn CaptureBackend>, types::CaptureError> {
        Ok(Box::new(Devices { _tx: tx }))
    }

    /// One second of the microphone at `value`, `at` seconds on the device's clock.
    fn second(tx: &Sender<AudioChunk>, at: u64, value: f32) {
        for n in 0..100 {
            let ts_ns = Some(1_000_000_000 * (at + 1) + n * 10_000_000);
            tx.send(AudioChunk { channel: Channel::Mic, samples: vec![value; 160], ts_ns, discontinuity: false }).unwrap();
        }
    }

    /// How many frames of a file are at `value`.
    pub(super) fn at(file: &[i16], value: f32) -> usize {
        file.iter().filter(|s| (f32::from(**s) / 32_767.0 - value).abs() < 0.01).count()
    }

    /// A note of the microphone whose recorder stands still, one packet in, until the test has done all of `then`; what
    /// its file holds.
    fn behind(then: impl FnOnce(&CaptureController, &Sender<AudioChunk>)) -> Vec<i16> {
        let dir = tempfile::tempdir().unwrap();
        let controller = CaptureController::default();
        controller.start_on(dir.path(), RecordingMode::MicNote, "test", None, |_, tx| devices(tx)).unwrap();
        let (tx, history) = controller.lock().as_ref().map(|a| (a.keepalive.clone(), a.link.level_history.clone())).unwrap();
        let busy = history.lock().unwrap(); // the recorder needs it after each packet
        then(&controller, &tx);
        drop(busy);
        drop(tx);
        writer::read_mono_i16(&controller.stop().unwrap().unwrap().output.mic_wav).unwrap()
    }

    #[test]
    fn a_resume_before_the_recorder_got_to_the_pause_keeps_all_that_follows() {
        let file = behind(|controller, tx| {
            second(tx, 0, BEFORE);
            controller.pause().unwrap();
            controller.resume_on(|_, tx| devices(tx)).unwrap();
            second(tx, 5, AFTER);
            controller.pause().unwrap();
            controller.resume_on(|_, tx| devices(tx)).unwrap();
            second(tx, 9, AFTER);
        });
        assert_eq!((at(&file, BEFORE), at(&file, AFTER), file.len()), (16_000, 32_000, 48_000), "three seconds, and no gap");
    }

    #[test]
    fn what_comes_during_a_pause_is_never_kept_however_late_the_recorder_gets_there() {
        let file = behind(|controller, tx| {
            second(tx, 0, BEFORE);
            controller.pause().unwrap();
            second(tx, 1, PAUSED); // a device that gives something after it was stopped
            controller.resume_on(|_, tx| devices(tx)).unwrap();
            second(tx, 5, AFTER);
            controller.pause().unwrap();
            second(tx, 6, PAUSED);
        });
        assert_eq!((at(&file, BEFORE), at(&file, PAUSED), at(&file, AFTER)), (16_000, 0, 16_000));
    }

    #[test]
    fn a_resume_whose_devices_do_not_open_stays_a_pause_until_one_opens() {
        let file = behind(|controller, tx| {
            second(tx, 0, BEFORE);
            controller.pause().unwrap();
            let refused = controller.resume_on(|_, _| Err(types::CaptureError::Device("in use".into())));
            assert!(refused.is_err() && controller.is_paused());
            second(tx, 1, PAUSED);
            controller.resume_on(|_, tx| devices(tx)).unwrap();
            assert!(!controller.is_paused());
            second(tx, 5, AFTER);
        });
        assert_eq!((at(&file, BEFORE), at(&file, PAUSED), at(&file, AFTER), file.len()), (16_000, 0, 16_000, 32_000));
    }

    /// The captions and the checks are given what the file is given: nothing of the pause, all that follows it.
    #[test]
    fn the_captions_get_what_follows_a_pause_and_nothing_of_it() {
        let dir = tempfile::tempdir().unwrap();
        let recorder = Recorder::create_mono(dir.path(), Channel::Mic).unwrap();
        let (tx, rx) = channel::<AudioChunk>();
        let (to, mut from) = tokio::sync::mpsc::unbounded_channel::<Vec<u8>>();
        let link = RecorderLink::default();
        link.live.lock().unwrap()[Channel::Mic.index()] = Some(to.into());
        link.live_version.fetch_add(1, Ordering::SeqCst);
        second(&tx, 0, BEFORE);
        tx.send(pause_marker()).unwrap();
        second(&tx, 1, PAUSED);
        tx.send(resume_marker()).unwrap();
        second(&tx, 5, AFTER);
        drop(tx);
        recorder_loop(recorder, rx, &link).unwrap(); // it begins only now: as far behind as can be
        let mut heard = Vec::new();
        while let Ok(piece) = from.try_recv() {
            heard.extend(piece.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)));
        }
        assert_eq!((at(&heard, BEFORE), at(&heard, PAUSED), at(&heard, AFTER)), (16_000, 0, 16_000));
    }
}

/// A voice that is switched off in a call, on the whole way: from the press through the line of the sound to everybody who
/// gets it beside the file, the live captions and the checks.
#[cfg(test)]
mod voice_off_tests {
    use super::pause_tests::{at, devices};
    use super::types::TARGET_RATE;
    use super::*;
    use tokio::sync::mpsc;

    const ME: f32 = 0.1;
    const THEM: f32 = 0.2;
    /// What is said while the voice is off.
    const OFF: f32 = 0.5;
    /// The other person out of the loudspeakers, as the microphone has them.
    const ROOM: f32 = 0.05;
    const NOTHING: f32 = 0.0;
    /// A second of sound.
    const SECOND: usize = TARGET_RATE as usize;

    /// One connection of a side: its captions and its checks.
    struct Ears {
        side: Channel,
        captions: mpsc::UnboundedReceiver<Vec<u8>>,
        checks: mpsc::Receiver<recorder::Piece>,
    }

    impl Ears {
        fn all(mut self) -> Got {
            let mut got = Got { side: self.side, captions: Vec::new(), checks: Vec::new() };
            while let Ok(piece) = self.captions.try_recv() {
                got.captions.extend(piece.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)));
            }
            while let Ok(piece) = self.checks.try_recv() {
                got.checks.extend(piece.samples);
            }
            got
        }
    }

    /// All that a connection was given.
    struct Got {
        side: Channel,
        captions: Vec<i16>,
        checks: Vec<i16>,
    }

    struct Call {
        controller: CaptureController,
        recording: String,
        tx: Sender<AudioChunk>,
        ears: Vec<Ears>,
        /// Packets of the other side that were put into the line.
        sent: u64,
        dir: tempfile::TempDir,
    }

    impl Call {
        fn new() -> Self {
            let dir = tempfile::tempdir().unwrap();
            let controller = CaptureController::default();
            let info = controller.start_on(dir.path(), RecordingMode::Call, "test", None, |_, tx| devices(tx)).unwrap();
            let tx = controller.lock().as_ref().unwrap().keepalive.clone();
            let mut call = Self { controller, recording: info.client_ref, tx, ears: Vec::new(), sent: 0, dir };
            call.connects();
            call
        }

        /// New streams for both sides, as after a lost connection or with another language.
        fn connects(&mut self) {
            self.catches_up();
            for side in [Channel::Mic, Channel::System] {
                let (to, captions) = mpsc::unbounded_channel::<Vec<u8>>();
                self.controller.set_live_sink(side, Some(to.into()));
                let (to, checks) = mpsc::channel(100_000);
                self.controller.set_check_sink(&self.recording, side, Some(to));
                self.ears.push(Ears { side, captions, checks });
            }
        }

        /// The recorder has read all that was put into the line.
        fn catches_up(&self) {
            let frames = self.controller.lock().as_ref().unwrap().link.system_frames.clone();
            let since = Instant::now();
            while frames.load(Ordering::SeqCst) < self.sent * 160 {
                assert!(since.elapsed() < Duration::from_secs(30), "the recorder stands still");
                std::thread::sleep(Duration::from_millis(2));
            }
        }

        fn turns(&self, side: Channel, off: bool) {
            self.controller.set_quiet(&self.recording, side, off);
        }

        /// Both sides from `from` to `to` (ms on the clock of the devices), the microphone's packet first as on a Mac.
        fn sound(&mut self, from: u64, to: u64, me: f32, them: f32) {
            for ms in (from..to).step_by(10) {
                for (channel, value) in [(Channel::Mic, me), (Channel::System, them)] {
                    let ts_ns = Some(1_000_000_000 + ms * 1_000_000);
                    self.tx.send(AudioChunk { channel, samples: vec![value; 160], ts_ns, discontinuity: false }).unwrap();
                }
                self.sent += 1;
            }
        }

        /// The call ends: what each connection got, and the two files.
        fn ends(self) -> (Vec<Got>, [Vec<i16>; 2]) {
            let Self { controller, tx, ears, dir, .. } = self;
            drop(tx);
            let output = controller.stop().unwrap().unwrap().output;
            let files = [&output.mic_wav, &output.system_wav].map(|file| writer::read_mono_i16(file).unwrap());
            drop(dir);
            (ears.into_iter().map(Ears::all).collect(), files)
        }
    }

    /// How much of `value` the captions and the checks of a side got in all its connections.
    fn got(all: &[Got], side: Channel, value: f32) -> [usize; 2] {
        all.iter().filter(|got| got.side == side).fold([0, 0], |[captions, checks], got| [captions + at(&got.captions, value), checks + at(&got.checks, value)])
    }

    #[test]
    fn my_voice_stays_here_while_it_is_off_after_a_new_connection_a_pause_and_a_gap_too() {
        let mut call = Call::new();
        call.sound(0, 1_000, ME, THEM);
        call.turns(Channel::Mic, true);
        call.sound(1_000, 2_000, OFF, THEM);
        call.connects();
        call.sound(2_000, 3_000, OFF, THEM);
        call.controller.pause().unwrap();
        call.controller.resume_on(|_, tx| devices(tx)).unwrap();
        call.sound(5_000, 6_000, OFF, THEM);
        // The devices gave nothing for a while, as after a sleep or a lost microphone.
        call.sound(9_000, 10_000, OFF, THEM);
        call.connects();
        // On again in a pause.
        call.controller.pause().unwrap();
        call.turns(Channel::Mic, false);
        call.controller.resume_on(|_, tx| devices(tx)).unwrap();
        call.sound(20_000, 21_000, ME, THEM);
        let (ears, [mine, theirs]) = call.ends();
        assert_eq!(got(&ears, Channel::Mic, OFF), [0, 0], "nothing that was said while it was off");
        assert_eq!(got(&ears, Channel::Mic, ME), [2 * SECOND; 2], "all that was said before and after");
        assert_eq!(got(&ears, Channel::System, THEM), [6 * SECOND; 2], "the other side is heard all the time");
        assert_eq!((at(&mine, ME), at(&mine, OFF), at(&theirs, THEM)), (2 * SECOND, 4 * SECOND, 6 * SECOND), "the recording has everything");
    }

    #[test]
    fn a_recorder_that_is_behind_gives_nobody_what_was_said_while_the_voice_was_off() {
        for side in [Channel::Mic, Channel::System] {
            let mut call = Call::new();
            let history = call.controller.lock().as_ref().unwrap().link.level_history.clone();
            let busy = history.lock().unwrap(); // the recorder needs it after each packet
            let both = |value| if side == Channel::Mic { (value, NOTHING) } else { (NOTHING, value) };
            for (from, off, value) in [(0, false, ME), (1_000, true, OFF), (2_000, false, ME)] {
                call.turns(side, off);
                let (me, them) = both(value);
                call.sound(from, from + 1_000, me, them);
            }
            drop(busy);
            let (ears, files) = call.ends();
            assert_eq!(got(&ears, side, OFF), [0, 0], "{side:?}: on again before the recorder read of it");
            assert_eq!(got(&ears, side, ME), [2 * SECOND; 2], "{side:?}: what was said before the press still goes");
            assert_eq!(at(&files[side.index()], OFF), SECOND, "{side:?}: it is recorded");
        }
    }

    /// Through loudspeakers the microphone hears the other person. With their voice off there is no line of theirs to know the
    /// echo by (`stt::echo`): their words would stand there as ours.
    #[test]
    fn their_voice_does_not_come_in_through_our_microphone_while_it_is_off() {
        let mut call = Call::new();
        call.sound(0, 1_000, ROOM, THEM);
        call.sound(1_000, 2_000, NOTHING, NOTHING);
        call.turns(Channel::System, true);
        call.sound(2_000, 3_000, ME, NOTHING);
        // They speak for a second. The room hears them 30 ms later, and a little longer.
        call.sound(3_000, 3_030, NOTHING, OFF);
        call.sound(3_030, 4_000, ROOM, OFF);
        call.sound(4_000, 4_400, ROOM, NOTHING);
        call.sound(4_400, 4_500, NOTHING, NOTHING);
        call.sound(4_500, 5_500, ME, NOTHING);
        // Their voice is on again in the middle of a sentence: the room still has what they said before.
        call.sound(5_500, 5_530, NOTHING, OFF);
        call.sound(5_530, 6_000, ROOM, OFF);
        call.turns(Channel::System, false);
        call.sound(6_000, 6_400, ROOM, NOTHING);
        call.sound(6_400, 6_500, NOTHING, NOTHING);
        call.sound(6_500, 7_500, ROOM, THEM);
        let (ears, [mine, theirs]) = call.ends();
        assert_eq!(got(&ears, Channel::System, OFF), [0, 0]);
        assert_eq!(got(&ears, Channel::Mic, ROOM), [2 * SECOND; 2], "only while their voice is on");
        assert_eq!(got(&ears, Channel::Mic, ME), [2 * SECOND; 2], "ours goes whenever they are silent");
        assert_eq!((at(&mine, ROOM), at(&theirs, OFF)), (SECOND * 424 / 100, SECOND * 3 / 2), "the recording has everything");
    }

    /// A clock the test moves by hand (time awake, ns).
    #[derive(Clone, Default)]
    struct ByHand(Arc<AtomicU64>);

    impl SleepClock for ByHand {
        fn read(&self) -> sleep::Reading {
            sleep::Reading { awake_ns: self.0.load(Ordering::SeqCst), asleep_ns: 0 }
        }
    }

    /// A recorder with its captions and checks, its clock, and its folder.
    fn by_hand() -> (Recorder, ByHand, Vec<Ears>, tempfile::TempDir) {
        let (dir, clock) = (tempfile::tempdir().unwrap(), ByHand::default());
        let mut recorder = Recorder::create(dir.path(), false).unwrap().with_sleep_clock(Box::new(clock.clone()));
        let ears = [Channel::Mic, Channel::System].map(|side| {
            let (to, captions) = mpsc::unbounded_channel::<Vec<u8>>();
            recorder.set_live_sink(side, Some(to));
            let (to, checks) = mpsc::channel(100_000);
            recorder.set_check_sink(side, Some(to));
            Ears { side, captions, checks }
        });
        (recorder, clock, ears.into(), dir)
    }

    fn packet(channel: Channel, ms: u64, value: f32) -> AudioChunk {
        AudioChunk { channel, samples: vec![value; 160], ts_ns: Some(1_000_000_000 + ms * 1_000_000), discontinuity: false }
    }

    /// The voice of a side is off from 10 s to 12.5 s. It says a word of 0.4 s at 12.0 s, and one at 14.0 s when it is on
    /// again. The sound of the sides in `late` comes `ms` late over the moment in which it is switched on.
    fn late_over_the_press(side: Channel, late: [bool; 2], ms: u64, on_windows: bool) -> ([usize; 2], [usize; 2], [usize; 2]) {
        let (mut recorder, clock, ears, dir) = by_hand();
        let mut waiting: [Vec<AudioChunk>; 2] = Default::default();
        for at in (0..17_000).step_by(10) {
            clock.0.store((at + 10) * 1_000_000, Ordering::SeqCst);
            if at == 10_000 || at == 12_500 {
                recorder.set_quiet(side, at == 10_000);
            }
            recorder.look();
            for channel in [Channel::System, Channel::Mic] {
                let value = match at {
                    12_000..12_400 if channel == side => OFF,
                    14_000..14_400 if channel == side => ME,
                    _ => NOTHING,
                };
                if !on_windows || channel == Channel::Mic || value > 0.0 {
                    waiting[channel.index()].push(packet(channel, at, value));
                }
                if !(late[channel.index()] && (11_900..11_900 + ms).contains(&at)) {
                    waiting[channel.index()].drain(..).for_each(|chunk| recorder.push(chunk).unwrap());
                }
            }
        }
        drop(recorder); // the files are whole; the upload file is not needed here
        let file = writer::read_mono_i16(&dir.path().join(["mic.wav", "system.wav"][side.index()])).unwrap();
        let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
        (got(&ears, side, OFF), got(&ears, side, ME), [at(&file, OFF), at(&file, ME)])
    }

    #[test]
    fn what_was_said_while_the_voice_was_off_goes_to_nobody_however_late_the_device_gives_it() {
        const WORD: usize = SECOND * 4 / 10;
        for side in [Channel::Mic, Channel::System] {
            let alone = [side == Channel::Mic, side == Channel::System];
            for (late, ms, on_windows) in [alone, [true, true]].into_iter().flat_map(|late| [700, 1_000, 2_000].map(|ms| (late, ms))).flat_map(|(late, ms)| [false, true].map(|w| (late, ms, w))) {
                let what = format!("{side:?}, late {late:?} by {ms} ms, on Windows: {on_windows}");
                let (off, on, file) = late_over_the_press(side, late, ms, on_windows);
                assert_eq!(off, [0, 0], "said while it was off, {what}");
                assert_eq!(on, [WORD; 2], "said when it was on again, {what}");
                assert_eq!(file, [WORD; 2], "the recording has both, {what}");
            }
        }
    }

    #[test]
    fn sound_that_comes_late_in_small_bits_gives_nothing_away_either() {
        // Off from 10 s to 12.5 s, a word at 12.0 s and, on again, one at 14.0 s. Both sides are late, and it does not come at once:
        // one packet of each comes at `bit`, or both become late little by little and stay so.
        let word = |ms: u64| match ms {
            12_000..12_400 => OFF,
            14_000..14_400 => ME,
            _ => NOTHING,
        };
        #[derive(Clone, Copy, Debug)]
        enum Late {
            LittleByLittle(u64),
            OneBitAt(u64),
        }
        let comes = |late: Late, ms: u64| match late {
            Late::LittleByLittle(most) => ms + (ms.saturating_sub(11_000) / 2).min(most),
            Late::OneBitAt(bit) if ms == 11_500 => bit,
            Late::OneBitAt(_) if (11_500..12_900).contains(&ms) => 12_900,
            Late::OneBitAt(_) => ms,
        };
        let ways = [Late::LittleByLittle(200), Late::LittleByLittle(300), Late::LittleByLittle(500), Late::LittleByLittle(750), Late::OneBitAt(12_300), Late::OneBitAt(12_450)];
        for side in [Channel::Mic, Channel::System] {
            for late in ways {
                let (mut recorder, clock, ears, _dir) = by_hand();
                let mut next = 0;
                for now in (0..17_000).step_by(10) {
                    clock.0.store((now + 10) * 1_000_000, Ordering::SeqCst);
                    if now == 10_000 || now == 12_500 {
                        recorder.set_quiet(side, now == 10_000);
                    }
                    recorder.look();
                    while next <= now && comes(late, next) <= now {
                        for channel in [Channel::Mic, Channel::System] {
                            recorder.push(packet(channel, next, if channel == side { word(next) } else { NOTHING })).unwrap();
                        }
                        next += 10;
                    }
                }
                drop(recorder);
                let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
                assert_eq!((got(&ears, side, OFF), got(&ears, side, ME)), ([0; 2], [SECOND * 4 / 10; 2]), "{side:?}, {late:?}");
            }
        }
    }

    #[test]
    fn a_pause_after_the_press_silences_nothing_that_is_said_when_it_goes_on() {
        // Windows, no microphone: their voice is off from 1 s, they are quiet from 2 s, it is on again at 20 s, and there is a
        // pause at 21 s. The file goes on where their last sound ended.
        let (mut recorder, clock, ears, _dir) = by_hand();
        for ms in (0..25_000).step_by(10) {
            clock.0.store((ms + 10) * 1_000_000, Ordering::SeqCst);
            match ms {
                1_000 | 20_000 => recorder.set_quiet(Channel::System, ms == 1_000),
                21_000 => recorder.mark_resume().unwrap(),
                _ => {}
            }
            recorder.look();
            if !(2_000..22_000).contains(&ms) {
                recorder.push(packet(Channel::System, ms, if ms < 2_000 { OFF } else { THEM })).unwrap();
            }
        }
        drop(recorder);
        let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
        assert_eq!(got(&ears, Channel::System, THEM), [3 * SECOND; 2]);
    }

    #[test]
    fn one_packet_with_a_wrong_time_does_not_move_the_presses_that_follow() {
        // One packet of the other side says that it is 0.9 s younger than it is. Five seconds later our voice is switched on.
        let (mut recorder, clock, ears, _dir) = by_hand();
        for ms in (0..12_000).step_by(10) {
            clock.0.store((ms + 10) * 1_000_000, Ordering::SeqCst);
            if ms == 8_000 || ms == 10_000 {
                recorder.set_quiet(Channel::Mic, ms == 8_000);
            }
            recorder.push(packet(Channel::Mic, ms, if ms >= 10_000 { ME } else { NOTHING })).unwrap();
            recorder.push(packet(Channel::System, if ms == 5_000 { 5_900 } else { ms }, NOTHING)).unwrap();
        }
        drop(recorder);
        let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
        assert_eq!(got(&ears, Channel::Mic, ME), [2 * SECOND; 2]);
    }

    #[test]
    fn their_late_words_do_not_come_in_through_our_microphone_either() {
        // Their voice is off until 5 s, and they speak from 4 s to 4.5 s. The room has it 30 ms later. All of it comes a second
        // late, when their voice is on again.
        let (mut recorder, clock, ears, _dir) = by_hand();
        let mut waiting = [Vec::new(), Vec::new()];
        recorder.set_quiet(Channel::System, true);
        for ms in (0..8_000).step_by(10) {
            clock.0.store((ms + 10) * 1_000_000, Ordering::SeqCst);
            if ms == 5_000 {
                recorder.set_quiet(Channel::System, false);
            }
            recorder.look();
            waiting[0].push(packet(Channel::System, ms, if (4_000..4_500).contains(&ms) { OFF } else { NOTHING }));
            waiting[1].push(packet(Channel::Mic, ms, if (4_030..4_600).contains(&ms) { ROOM } else if ms >= 6_000 { ME } else { NOTHING }));
            if !(3_900..5_100).contains(&ms) {
                waiting.iter_mut().flat_map(|side| side.drain(..)).for_each(|chunk| recorder.push(chunk).unwrap());
            }
        }
        drop(recorder);
        let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
        assert_eq!((got(&ears, Channel::System, OFF), got(&ears, Channel::Mic, ROOM)), ([0; 2], [0; 2]));
        assert_eq!(got(&ears, Channel::Mic, ME), [2 * SECOND; 2], "ours goes");
    }

    #[test]
    fn a_recorder_that_is_behind_keeps_the_place_of_the_press() {
        // The recorder stands still from 4 s to 6 s. The voice, off until then, is switched on at 5 s: a packet of 4.99 s is
        // before the press in the line, one of 5 s behind it.
        for on_windows in [false, true] {
            let (mut recorder, clock, ears, _dir) = by_hand();
            let gives = |recorder: &mut Recorder, from: u64, to: u64, value: f32| {
                for ms in (from..to).step_by(10) {
                    recorder.push(packet(Channel::Mic, ms, value)).unwrap();
                    if !on_windows {
                        recorder.push(packet(Channel::System, ms, NOTHING)).unwrap();
                    }
                }
            };
            recorder.set_quiet(Channel::Mic, true);
            for ms in (0..4_000).step_by(10) {
                clock.0.store((ms + 10) * 1_000_000, Ordering::SeqCst);
                gives(&mut recorder, ms, ms + 10, OFF);
            }
            clock.0.store(6_000 * 1_000_000, Ordering::SeqCst);
            gives(&mut recorder, 4_000, 5_000, OFF);
            recorder.set_quiet_at(Channel::Mic, false, 5_000 * 1_000_000);
            gives(&mut recorder, 5_000, 6_000, ME);
            drop(recorder);
            let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
            assert_eq!((got(&ears, Channel::Mic, OFF), got(&ears, Channel::Mic, ME)), ([0; 2], [SECOND; 2]), "on Windows: {on_windows}");
        }
    }

    #[test]
    fn what_is_said_after_the_press_goes_also_when_the_recorder_reads_of_the_press_later() {
        // Windows, no microphone: the computer sent a second of sound and is quiet since 1 s. The recorder stands still until
        // 6 s; their voice is switched on at 4.5 s, and they speak from 5 s on.
        let (mut recorder, clock, ears, _dir) = by_hand();
        recorder.set_quiet(Channel::System, true);
        for ms in (0..1_000).step_by(10) {
            clock.0.store((ms + 10) * 1_000_000, Ordering::SeqCst);
            recorder.push(packet(Channel::System, ms, OFF)).unwrap();
        }
        clock.0.store(6_000 * 1_000_000, Ordering::SeqCst);
        recorder.set_quiet_at(Channel::System, false, 4_500 * 1_000_000);
        for ms in (5_000..6_000).step_by(10) {
            recorder.push(packet(Channel::System, ms, THEM)).unwrap();
        }
        drop(recorder);
        let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
        assert_eq!((got(&ears, Channel::System, OFF), got(&ears, Channel::System, THEM)), ([0; 2], [SECOND; 2]));
    }

    #[test]
    fn a_press_is_never_later_than_the_recorder_s_own_time() {
        // Whoever gives the press a time of another clock, days ahead: it counts as now, and the voice does not stay off for ever.
        let (mut recorder, clock, ears, _dir) = by_hand();
        for ms in (0..4_000).step_by(10) {
            clock.0.store((ms + 10) * 1_000_000, Ordering::SeqCst);
            if ms == 1_000 || ms == 2_000 {
                recorder.set_quiet_at(Channel::Mic, ms == 1_000, 400_000 * 1_000_000_000);
            }
            for channel in [Channel::Mic, Channel::System] {
                recorder.push(packet(channel, ms, if channel == Channel::System { NOTHING } else if ms < 2_000 { OFF } else { ME })).unwrap();
            }
        }
        drop(recorder);
        let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
        assert_eq!((got(&ears, Channel::Mic, OFF), got(&ears, Channel::Mic, ME)), ([SECOND; 2], [2 * SECOND; 2]));
    }

    #[test]
    fn a_device_that_never_says_the_time_is_heard_again_from_the_press() {
        // Its place in the recording is where its last sound ended, which can be long ago: it says nothing of when it was said.
        let (mut recorder, clock, ears, _dir) = by_hand();
        for ms in (0..12_000).step_by(10) {
            clock.0.store((ms + 10) * 1_000_000, Ordering::SeqCst);
            if ms == 8_000 || ms == 9_000 {
                recorder.set_quiet(Channel::System, ms == 8_000);
            }
            recorder.push(packet(Channel::Mic, ms, NOTHING)).unwrap();
            if (1_000..2_000).contains(&ms) || ms >= 10_000 {
                recorder.push(AudioChunk { ts_ns: None, ..packet(Channel::System, ms, THEM) }).unwrap();
            }
        }
        drop(recorder);
        let ears: Vec<Got> = ears.into_iter().map(Ears::all).collect();
        assert_eq!(got(&ears, Channel::System, THEM), [3 * SECOND; 2]);
    }

    #[test]
    fn the_switch_carries_the_moment_of_the_press() {
        let before = SystemClock.read().awake_ns;
        for (side, quiet) in [(Channel::Mic, true), (Channel::System, false)] {
            let marker = quiet_marker(side, quiet);
            assert!(!is_pause_marker(&marker) && !is_resume_marker(&marker));
            let (channel, off, pressed_ns) = quiet_from(&marker).unwrap();
            assert_eq!((channel, off), (side, quiet));
            assert!((before..=SystemClock.read().awake_ns).contains(&pressed_ns), "{pressed_ns}");
        }
        for other in [pause_marker(), resume_marker(), packet(Channel::Mic, 5, ME), AudioChunk { samples: Vec::new(), ..packet(Channel::Mic, 5, ME) }] {
            assert!(quiet_from(&other).is_none());
        }
    }

    #[test]
    fn a_voice_is_off_only_in_the_call_it_was_switched_off_in() {
        let mut call = Call::new();
        call.controller.set_quiet("another call", Channel::Mic, true);
        call.sound(0, 1_000, ME, THEM);
        call.turns(Channel::Mic, true);
        call.tx = channel().0; // the writer ends with the last sender
        call.controller.stop().unwrap();
        // The next recording on the same controller.
        let next = call.controller.start_on(call.dir.path(), RecordingMode::Call, "test", None, |_, tx| devices(tx)).unwrap();
        (call.recording, call.tx, call.sent) = (next.client_ref, call.controller.lock().as_ref().unwrap().keepalive.clone(), 0);
        call.connects();
        call.sound(0, 1_000, ME, THEM);
        let (ears, _) = call.ends();
        assert_eq!(got(&ears, Channel::Mic, ME), [2 * SECOND; 2]);
    }
}

/// Recorded time when the computer sleeps, on clocks moved by hand.
#[cfg(test)]
mod sleep_tests {
    use super::sleep::Reading;
    use super::*;

    #[derive(Clone)]
    struct Hand(Arc<Mutex<Reading>>);

    impl SleepClock for Hand {
        fn read(&self) -> Reading {
            *self.0.lock().unwrap()
        }
    }

    impl Hand {
        fn awake(&self, seconds: u64) {
            self.0.lock().unwrap().awake_ns += seconds * 1_000_000_000;
        }
        fn sleep(&self, seconds: u64) {
            self.0.lock().unwrap().asleep_ns += seconds * 1_000_000_000;
        }
    }

    struct Devices {
        _tx: Sender<AudioChunk>,
    }

    impl CaptureBackend for Devices {
        fn kind(&self) -> BackendKind {
            BackendKind::CoreAudioTap
        }
        fn stop(&mut self) {}
    }

    fn devices(_: Streams, tx: Sender<AudioChunk>) -> Result<Box<dyn CaptureBackend>, types::CaptureError> {
        Ok(Box::new(Devices { _tx: tx }))
    }

    /// A call that has just begun, on a computer that has been awake and asleep before.
    fn call(root: &Path) -> (CaptureController, Hand) {
        let hand = Hand(Arc::new(Mutex::new(Reading { awake_ns: 100_000_000_000, asleep_ns: 7_000_000_000 })));
        let controller = CaptureController { sleep_clock: Box::new(hand.clone()), ..CaptureController::default() };
        controller.start_on(root, RecordingMode::Call, "test", None, devices).unwrap();
        (controller, hand)
    }

    /// Devices that find these holes of the other side: a second asked, or when they stop.
    struct Loses {
        _tx: Sender<AudioChunk>,
        found: Vec<missing_sound::Hole>,
        at_the_end: Vec<missing_sound::Hole>,
    }

    impl CaptureBackend for Loses {
        fn kind(&self) -> BackendKind {
            BackendKind::CoreAudioTap
        }
        fn stop(&mut self) {
            self.found.append(&mut self.at_the_end);
        }
        fn take_missing(&mut self) -> Vec<missing_sound::Hole> {
            std::mem::take(&mut self.found)
        }
    }

    #[test]
    fn a_hole_stands_in_recorded_time_also_one_that_a_pause_or_the_stop_ends() {
        // Seconds since the computer started; it began at 100.
        let hole = |from: u64, to: u64| missing_sound::Hole { from_ns: from * 1_000_000_000, to_ns: to * 1_000_000_000, in_pieces: false, maybe: from == 118 };
        let loses = |found: Vec<_>, at_the_end: Vec<_>| move |_: Streams, tx: Sender<AudioChunk>| Ok(Box::new(Loses { _tx: tx, found, at_the_end }) as Box<dyn CaptureBackend>);
        let dir = tempfile::tempdir().unwrap();
        let hand = Hand(Arc::new(Mutex::new(Reading { awake_ns: 100_000_000_000, asleep_ns: 7_000_000_000 })));
        let controller = CaptureController { sleep_clock: Box::new(hand.clone()), ..CaptureController::default() };
        let recording = controller.start_on(dir.path(), RecordingMode::Call, "test", None, loses(vec![hole(103, 111)], vec![hole(118, 120)])).unwrap().client_ref;
        let so_far = || missing_sound::of(&recording).iter().map(|hole| (hole.from_ms, hole.to_ms)).collect::<Vec<_>>();
        hand.awake(12);
        hand.sleep(3_600);
        assert_eq!((controller.take_device_notices().len(), so_far()), (0, vec![(3_000, 11_000)]));
        hand.awake(8);
        controller.pause().unwrap();
        assert_eq!(so_far(), [(3_000, 11_000), (18_000, 20_000)], "the pause ends it");
        // A minute of pause.
        hand.awake(60);
        assert_eq!((controller.take_device_notices().len(), so_far().len()), (0, 2));
        controller.resume_on(loses(vec![], vec![hole(184, 189)])).unwrap();
        hand.awake(9);
        controller.detach().unwrap();
        assert_eq!(so_far(), [(3_000, 11_000), (18_000, 20_000), (24_000, 29_000)], "and so does the stop");
    }

    #[test]
    fn the_timer_the_bookmarks_and_the_moment_of_a_picture_leave_out_each_sleep() {
        let dir = tempfile::tempdir().unwrap();
        let (controller, hand) = call(dir.path());
        hand.awake(10);
        assert_eq!((controller.elapsed_ms(), controller.mark(None, None).unwrap().at_ms), (10_000, 10_000), "no sleep");
        hand.sleep(60);
        assert_eq!((controller.elapsed_ms(), controller.mark(None, None).unwrap().at_ms), (10_000, 10_000), "right after it");
        hand.awake(5);
        hand.sleep(3_600);
        hand.awake(2);
        assert_eq!((controller.elapsed_ms(), controller.mark(None, None).unwrap().at_ms), (17_000, 17_000), "a second one");
        assert_eq!(controller.moment().unwrap().elapsed_ms, 17_000);
        // A pause right after a sleep begins where the recording stood.
        hand.sleep(60);
        controller.pause().unwrap();
        hand.awake(4);
        controller.resume_on(devices).unwrap();
        hand.awake(1);
        assert_eq!(controller.elapsed_ms(), 18_000);
        assert_eq!(controller.detach().unwrap().pauses, [PauseDto { at_ms: 17_000, paused_ms: 4_000 }]);
    }

    #[test]
    fn a_pause_is_as_long_as_it_was_with_the_sleep_in_it() {
        let dir = tempfile::tempdir().unwrap();
        let (controller, hand) = call(dir.path());
        hand.awake(10);
        controller.pause().unwrap();
        hand.awake(3);
        hand.sleep(60);
        hand.awake(2);
        assert_eq!(controller.elapsed_ms(), 10_000, "it stands still");
        controller.resume_on(devices).unwrap();
        hand.awake(5);
        assert_eq!(controller.elapsed_ms(), 15_000);
        // Closed for three days in a pause: the server refuses a recording with a pause longer than one.
        controller.pause().unwrap();
        hand.sleep(3 * 24 * 60 * 60);
        controller.resume_on(devices).unwrap();
        hand.awake(1);
        assert_eq!(controller.elapsed_ms(), 16_000);
        let day = 24 * 60 * 60 * 1_000;
        assert_eq!(controller.detach().unwrap().pauses, [PauseDto { at_ms: 10_000, paused_ms: 65_000 }, PauseDto { at_ms: 15_000, paused_ms: day }]);
    }
}
