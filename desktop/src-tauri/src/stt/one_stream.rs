//! One live speech stream per recording (PILL-05). Live captions and Live Assist subscribe to it; turning either on or
//! off never opens a new provider session. The session opens when the first feature needs it, keeps its audio back and
//! stays alive (KeepAlive) for [`LINGER`] after the last one lets go, and ends at once with the recording, on quit, after
//! sleep or when the connection changes. A practice held back (its card muted or paused, the question read aloud) keeps
//! its session the same way: KeepAlive only, for [`LINGER`] at most, then it ends until the practice hears again.
//!
//! AssemblyAI limits how many NEW streaming sessions an account opens per minute, and refuses the next ones with close
//! code 1008 and "Unauthorized Connection: Too many concurrent sessions". Only that refusal is retried; any other 1008
//! (key, balance, disabled account) is never retried. A busy provider is never a failure (CA-A9, launch-day traffic):
//! before the stream has started once the windows say "Starting…" and it tries again after 2, 4 and 8 s, then every
//! 15 s, for as long as it is wanted; once it has started, a refusal is a reconnect, after 5, 15, 30 and then every 60 s.
//! After a refusal and its two retries were refused too, the next start asks the server for Soniox instead
//! ([`StreamPlan::fallback`]); the server's queue (`429 streaming_busy`) is waited out, "Starting…" too. Starts the
//! person asks for (captions on, Retry, a language change) are held to [`STARTS_PER_WINDOW`] a minute on top of that. The person never reads the
//! provider's words: "Connecting…", "Captions paused · reconnecting", then "Captions aren't available right now. Your
//! recording is safe." The recording never stops because captions failed.
//!
//! This file is the plan only (pure, the clock passed in); `stt::shared` carries its steps out.

use std::collections::{BTreeSet, VecDeque};
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::{Duration, Instant};

/// What needs the live words of the recording.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Hash)]
pub enum Feature {
    Captions,
    Assist,
    /// Practice (V23-08): the microphone alone with no recording (`audio::mic_only`), only while none runs.
    Practice,
    /// "Read only" (`read_only`): both sides of a call that nobody records, only while none runs.
    ReadOnly,
}

/// How the captions of a call that is read only stand ([`StreamPlan::reads`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Reads {
    /// They listen.
    Live,
    /// They connect, or connect again by themselves.
    Coming,
    /// They connect again and again in vain, and still try: no start may wait for them any longer.
    Failing,
    /// They were refused, or something else has the stream: they do not come by themselves.
    Gone,
}

/// How a provider session ended, as far as trying again goes.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Ended {
    /// Too many new sessions this minute (1008 "Too many concurrent sessions"): try again later.
    TooManySessions,
    /// The connection went (network, sleep, a provider hiccup, its time limit, inactivity): reconnect.
    Dropped,
    /// Refused for good (another 1008: the key, the balance, a disabled account; a malformed message): never retried.
    Refused,
}

/// What the plan asks of the stream.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Step {
    /// Get a token and open the session (one socket per channel of the recording).
    Open,
    /// End the session (Terminate, then close).
    Terminate,
    /// Let the audio through to the provider, or keep it back (KeepAlive only).
    Audio(bool),
}

/// What a feature's window says about the stream.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Shown {
    Off,
    Connecting,
    /// The provider's limit on new sessions held the first start back (CA-A9): it keeps trying, never a failure.
    Starting,
    /// No engine has room now: it comes back by itself, and the recording has every word.
    NoRoom,
    Live,
    Reconnecting,
    Unavailable,
}

pub const CONNECTING: &str = "Connecting…";
pub const STARTING: &str = "Starting…";
pub const RECONNECTING: &str = "Captions paused · reconnecting";
pub const NO_ROOM: &str = "Captions come back as soon as there is room. Your recording goes on and will have every word.";
pub const UNAVAILABLE: &str = "Captions aren't available right now. Your recording is safe.";

/// The line a caption window shows for `shown` (pure); none while live or off.
pub fn message(shown: Shown) -> Option<&'static str> {
    match shown {
        Shown::Connecting => Some(CONNECTING),
        Shown::Starting => Some(STARTING),
        Shown::NoRoom => Some(NO_ROOM),
        Shown::Reconnecting => Some(RECONNECTING),
        Shown::Unavailable => Some(UNAVAILABLE),
        Shown::Live | Shown::Off => None,
    }
}

/// How long a session with no feature left stays open (audio held back, KeepAlive) before it ends: captions turned
/// off and on again within it use the same session. A practice held back keeps its session as long, no longer.
pub const LINGER: Duration = Duration::from_secs(60);

/// The waits before each new try after a refusal for too many sessions or a dropped connection; then no more.
pub const BACKOFF: [Duration; 4] = [Duration::from_secs(5), Duration::from_secs(15), Duration::from_secs(30), Duration::from_secs(60)];

/// Before the first start, the waits after the provider's limit on new sessions refused it (the last repeats, for as
/// long as the stream is wanted: a busy provider is never a failure).
pub const CAPACITY_WAITS: [Duration; 4] = [Duration::from_secs(2), Duration::from_secs(4), Duration::from_secs(8), Duration::from_secs(15)];

/// The provider's busy refusals in a row after which the next start asks the server for Soniox (CA-A9: a refusal, then
/// its two retries)…
pub const FALLBACK_AFTER: u32 = 3;
/// …as long as the start it last refused was this recent (the server gives Soniox only within 2 minutes of an
/// AssemblyAI start).
pub const FALLBACK_WITHIN: Duration = Duration::from_secs(120);

/// After a refusal the server's other engine is asked at once ([`StreamPlan::ended_on`]), at most this often in any
/// [`START_WINDOW`]: engines that all refuse are waited for, never hopped between.
pub const CHANGES_PER_WINDOW: usize = 2;

/// From this many failures in a row on, the window says captions aren't available (a last try may still follow).
pub const UNAVAILABLE_AFTER: u32 = 3;

/// Reconnects of a stream that was live (a drop, the provider's time limit, sleep, a network change): at most this many
/// in any [`RECONNECT_WINDOW`]; one more waits, still reconnecting, until the window allows it. A link that drops right
/// after each start would otherwise open a new provider session every few seconds, each start clearing the back-off.
/// Tries that fail before their session starts keep the growing [`BACKOFF`] and then stop; the provider's busy refusals
/// keep their own waits (CA-A9: no session runs).
pub const RECONNECTS_PER_WINDOW: usize = 3;
pub const RECONNECT_WINDOW: Duration = Duration::from_secs(300);

/// Starts the person asks for: at most this many in any [`START_WINDOW`] (each start opens one socket per channel, and
/// a free AssemblyAI account opens 5 a minute).
pub const STARTS_PER_WINDOW: usize = 2;
pub const START_WINDOW: Duration = Duration::from_secs(60);

/// A session the provider has not started (its Begin) this long after it was asked for counts as a dropped connection:
/// the window never says "Connecting…" for ever.
pub const OPEN_TIMEOUT: Duration = Duration::from_secs(20);

/// The same for a run with another engine behind it ([`StreamPlan::falls_back`]), from its token on: that one hears sooner
/// than this one would be tried again.
pub const FALLS_BACK_AFTER: Duration = Duration::from_secs(10);

/// The streams of one set (a run's sockets, one per channel) that have started (their Begin), each counted once: the
/// plan hears [`StreamPlan::started`] only from the last of them, [`StreamPlan::started_some`] before that.
#[derive(Debug)]
pub struct SetStarts {
    streams: usize,
    started: AtomicUsize,
}

impl SetStarts {
    pub fn new(streams: usize) -> Self {
        Self { streams, started: AtomicUsize::new(0) }
    }

    /// One more stream of the set started (each stream says so once): whether every one now has.
    pub fn one_started(&self) -> bool {
        self.started.fetch_add(1, Ordering::SeqCst) + 1 >= self.streams
    }

    /// Whether any stream of the set has started.
    pub fn any(&self) -> bool {
        self.started.load(Ordering::SeqCst) > 0
    }
}

/// When a run hands over to the next one before its grant runs out (API 2.0.0-by, `stt::handover`): how long before
/// the grant's end the next token is asked for, the latest the audio moves before the end, and the shortest grant worth
/// it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct HandoverTiming {
    pub lead: Duration,
    pub margin: Duration,
    pub min_grant: Duration,
}

impl HandoverTiming {
    /// Ask 20 s before the end (a token and two sockets take a few seconds on a slow network), move the audio 5 s before
    /// it at the latest (the old run's last turn comes back before the engine ends it), and never for a grant under a
    /// minute (a budget nearly spent: the run ends there and reconnects, as before).
    pub const GRANTS: Self = Self { lead: Duration::from_secs(20), margin: Duration::from_secs(5), min_grant: Duration::from_secs(60) };
}

/// A run's hand-over times ([`handover`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Handover {
    /// When the next token is asked for.
    pub ask_at: Instant,
    /// The latest the audio moves to the next run.
    pub switch_by: Instant,
    /// When the grant ends (the engine ends the stream there).
    pub ends_at: Instant,
}

impl Handover {
    /// The same steps when the run must hand over at `now` already, not only before its grant ends (pure): never later
    /// than they were.
    pub fn brought_forward(self, now: Instant, timing: &HandoverTiming) -> Self {
        let ends_at = self.ends_at.min(now + timing.lead);
        Self { ask_at: self.ask_at.min(now), switch_by: self.switch_by.min(ends_at - timing.margin), ends_at }
    }
}

/// When a run hands over (pure): from each socket's connect (`None` before it connected) and its grant's
/// `max_session_seconds`, the earliest end counting. None while a socket has not connected, for a run with no limit,
/// and for one whose grant is shorter than `timing.min_grant`.
pub fn handover(sockets: &[(Option<Instant>, Option<u64>)], timing: &HandoverTiming) -> Option<Handover> {
    let mut ends_at: Option<Instant> = None;
    for (connected, limit) in sockets {
        let connected = (*connected)?;
        let Some(limit) = limit.filter(|s| *s > 0).map(Duration::from_secs) else { continue };
        if limit < timing.min_grant {
            return None;
        }
        let end = connected + limit;
        ends_at = Some(ends_at.map_or(end, |e| e.min(end)));
    }
    let ends_at = ends_at?;
    Some(Handover { ask_at: ends_at.checked_sub(timing.lead)?, switch_by: ends_at.checked_sub(timing.margin)?, ends_at })
}

/// What the stream is doing.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Phase {
    /// No session.
    Idle,
    /// A session is being opened since `since` (token, connect, waiting for the provider's Begin).
    Opening { since: Instant },
    /// A session runs and a feature listens.
    Open,
    /// A session runs with no feature left: audio held back, ended at `until`.
    Lingering { until: Instant },
    /// No session; the next one opens at `until` (a back-off, the start window, or the server's queue).
    Waiting { until: Instant },
    /// No session and no more tries until the person asks (Retry, captions on again).
    GaveUp,
}

/// The plan of the one stream (pure).
#[derive(Clone, Debug)]
pub struct StreamPlan {
    wanted: BTreeSet<Feature>,
    phase: Phase,
    /// Failed tries in a row (refusals for too many sessions and dropped connections); a session whose every stream
    /// starts clears it.
    failures: u32,
    /// When sessions were started within the last [`START_WINDOW`].
    starts: VecDeque<Instant>,
    opened_total: u32,
    /// The stream has started (the provider's Begin) since a feature first wanted it: a refusal now is a reconnect.
    went_live: bool,
    /// The provider's limit (or the server's queue) held the first start back since then (CA-A9): how many times.
    capacity: Option<u32>,
    /// The provider's busy refusals in a row (1008 "Too many concurrent sessions", a busy Soniox) since every stream of
    /// a set last started: from [`FALLBACK_AFTER`] on, a start asks for Soniox.
    busy: u32,
    /// When the last session was asked for, and when the one the provider last refused as busy was (the start the
    /// server's Soniox counts its 2 minutes from).
    last_open: Option<Instant>,
    refused_start: Option<Instant>,
    /// Since when practice has been held back (its card muted or paused, the question read aloud): its session sends
    /// only KeepAlive meanwhile, and ends once the hold passes [`LINGER`] ([`StreamPlan::hold_practice`]).
    held_since: Option<Instant>,
    /// When the stream reconnected within the last [`RECONNECT_WINDOW`], and whether the next open is a reconnect.
    reconnects: VecDeque<Instant>,
    reconnect_next: bool,
    /// The server said with this run's token that another engine can take its place, and the engine that refused the
    /// last run, which the next token names. When the engine was changed within the last [`START_WINDOW`].
    other_engine: Option<bool>,
    refused_by: Option<String>,
    changes: VecDeque<Instant>,
    /// The server has no engine with room, until a stream starts or ends another way.
    no_room: bool,
    /// Another engine stands behind the one of the run that is on, whose token came at this moment.
    falls_back: Option<Instant>,
    /// The last run had one behind it and was lost before it began: its sound goes to that one. Until the next token.
    start_lost: bool,
}

impl Default for StreamPlan {
    fn default() -> Self {
        Self { wanted: BTreeSet::new(), phase: Phase::Idle, failures: 0, starts: VecDeque::new(), opened_total: 0, went_live: false, capacity: None, busy: 0, last_open: None, refused_start: None, held_since: None, reconnects: VecDeque::new(), reconnect_next: false, other_engine: None, refused_by: None, changes: VecDeque::new(), no_room: false, falls_back: None, start_lost: false }
    }
}

impl StreamPlan {
    pub fn phase(&self) -> Phase {
        self.phase
    }

    /// Since when the run being opened has been opening (its token asked for since then); none while no run opens.
    pub fn opening_since(&self) -> Option<Instant> {
        match self.phase {
            Phase::Opening { since } => Some(since),
            _ => None,
        }
    }

    /// Sessions this plan has opened (every [`Step::Open`]).
    pub fn opened_total(&self) -> u32 {
        self.opened_total
    }

    /// Whether the session opened now asks the server for Soniox (`fallback: "soniox"`): the provider refused a start
    /// as busy and its two retries too, in a row, the last of them started within [`FALLBACK_WITHIN`] (the server
    /// ignores the hint later).
    pub fn fallback(&self, now: Instant) -> bool {
        // One that was named is changed by the server, which knows who has room.
        self.refused_by.is_none() && self.busy >= FALLBACK_AFTER && self.refused_start.is_some_and(|at| now.saturating_duration_since(at) <= FALLBACK_WITHIN)
    }

    pub fn wants(&self, feature: Feature) -> bool {
        self.wanted.contains(&feature)
    }

    /// Some feature listens (the audio may go to the provider).
    pub fn listening(&self) -> bool {
        !self.wanted.is_empty()
    }

    /// A session is open or opening (its sockets exist or are being made).
    pub fn running(&self) -> bool {
        matches!(self.phase, Phase::Opening { .. } | Phase::Open | Phase::Lingering { .. })
    }

    /// When the plan next needs a [`StreamPlan::tick`]: a linger or a wait ending, an open taking too long, or a hold of
    /// practice's passing [`LINGER`].
    pub fn due(&self) -> Option<Instant> {
        let phase = match self.phase {
            Phase::Lingering { until } | Phase::Waiting { until } => Some(until),
            Phase::Opening { since } => Some(self.opens_by(since)),
            _ => None,
        };
        let hold = self.held_since.filter(|_| self.holds_a_session()).map(|since| since + LINGER);
        phase.into_iter().chain(hold).min()
    }

    /// Since when practice has been held back, while it is.
    pub fn practice_held_since(&self) -> Option<Instant> {
        self.held_since
    }

    /// What `feature`'s window says.
    pub fn shown(&self, feature: Feature) -> Shown {
        if !self.wanted.contains(&feature) {
            return Shown::Off;
        }
        match self.phase {
            Phase::Open | Phase::Lingering { .. } => Shown::Live,
            Phase::GaveUp => Shown::Unavailable,
            Phase::Opening { .. } | Phase::Waiting { .. } | Phase::Idle if self.no_room => Shown::NoRoom,
            Phase::Opening { .. } | Phase::Waiting { .. } | Phase::Idle if self.capacity.is_some() => Shown::Starting,
            Phase::Opening { .. } | Phase::Waiting { .. } | Phase::Idle => match self.failures {
                0 => Shown::Connecting,
                n if n < UNAVAILABLE_AFTER => Shown::Reconnecting,
                _ => Shown::Unavailable,
            },
        }
    }

    /// How the captions of the call that is read only stand.
    pub fn reads(&self) -> Reads {
        match (self.shown(Feature::ReadOnly), self.phase) {
            (Shown::Live, _) => Reads::Live,
            (Shown::Off, _) | (_, Phase::GaveUp) => Reads::Gone,
            (Shown::Unavailable, _) => Reads::Failing,
            (Shown::Connecting | Shown::Starting | Shown::NoRoom | Shown::Reconnecting, _) => Reads::Coming,
        }
    }

    /// `feature` needs the stream. A practice wanted anew starts heard (an earlier one's hold goes).
    pub fn want(&mut self, feature: Feature, now: Instant) -> Vec<Step> {
        let first = self.wanted.is_empty();
        self.wanted.insert(feature);
        let unheld = feature == Feature::Practice && self.held_since.take().is_some();
        match self.phase {
            Phase::Idle => self.begin(now),
            Phase::GaveUp => self.retry(now),
            Phase::Lingering { .. } => {
                self.phase = Phase::Open;
                vec![Step::Audio(true)]
            }
            Phase::Opening { .. } | Phase::Open if first || unheld => vec![Step::Audio(true)],
            Phase::Opening { .. } | Phase::Open | Phase::Waiting { .. } => Vec::new(),
        }
    }

    /// Practice is held back now (`held`: its card muted or paused, the question read aloud) or hears again. Its session
    /// stays meanwhile, sending only KeepAlive, so an answer soon after is heard at once; once the hold passes [`LINGER`]
    /// it ends, as a linger does ([`StreamPlan::tick`]), and none opens while the hold lasts. Hearing again after that
    /// opens one (within the start window). Nothing for a stream practice doesn't want; a hold that only changes its
    /// reason keeps its start.
    pub fn hold_practice(&mut self, held: bool, now: Instant) -> Vec<Step> {
        if !self.wanted.contains(&Feature::Practice) || self.held_since.is_some() == held {
            return Vec::new();
        }
        self.held_since = held.then_some(now);
        // Practice is wanted with no session only once its hold ended one.
        if !held && self.phase == Phase::Idle { self.begin(now) } else { Vec::new() }
    }

    /// `feature` no longer needs the stream. The last one to go keeps the audio back and starts the linger.
    pub fn release(&mut self, feature: Feature, now: Instant) -> Vec<Step> {
        if feature == Feature::Practice {
            self.held_since = None;
        }
        if !self.wanted.remove(&feature) || !self.wanted.is_empty() {
            return Vec::new();
        }
        match self.phase {
            Phase::Open => {
                self.phase = Phase::Lingering { until: now + LINGER };
                vec![Step::Audio(false)]
            }
            // Opening: it lingers once the provider has started it.
            Phase::Opening { .. } => vec![Step::Audio(false)],
            Phase::Waiting { .. } | Phase::GaveUp => {
                self.phase = Phase::Idle;
                self.forget();
                Vec::new()
            }
            Phase::Idle | Phase::Lingering { .. } => Vec::new(),
        }
    }

    /// The provider started the session (its Begin): every stream of its set (one per channel) has.
    pub fn started(&mut self, now: Instant) -> Vec<Step> {
        self.began(now, true)
    }

    /// One stream of the session's set started and another has not yet: live only. The provider's busy refusals still
    /// count toward Soniox and the failed tries in a row toward "Captions aren't available": a channel always let in
    /// beside one always refused as busy, or always dropped before it starts, clears neither, so they reach
    /// [`FALLBACK_AFTER`] and [`UNAVAILABLE_AFTER`] instead of both streams being replaced every [`BACKOFF`] for ever.
    pub fn started_some(&mut self, now: Instant) -> Vec<Step> {
        self.began(now, false)
    }

    fn began(&mut self, now: Instant, every: bool) -> Vec<Step> {
        // The set's last stream to start (the first may have made it live already).
        if every && self.running() {
            self.busy = 0;
            self.failures = 0;
        }
        if !matches!(self.phase, Phase::Opening { .. }) {
            return Vec::new();
        }
        self.went_live = true;
        self.capacity = None;
        self.no_room = false;
        if self.wanted.is_empty() {
            self.phase = Phase::Lingering { until: now + LINGER };
        } else {
            self.phase = Phase::Open;
        }
        Vec::new()
    }

    /// The token of the run being opened came: whether another engine can take its place should its own refuse it. None:
    /// the server never changes engines.
    pub fn other_engine(&mut self, can_take_over: Option<bool>) {
        self.other_engine = can_take_over;
        self.refused_by = None;
        self.start_lost = false;
    }

    /// Another engine stands behind the run's own, whose token came at this moment: it takes over also when this one is
    /// lost before it began, or refuses for good. None: nobody stands behind it.
    pub fn falls_back(&mut self, since: Option<Instant>) {
        self.falls_back = since;
    }

    /// Until when a run that opens `since` then may take to begin.
    fn opens_by(&self, since: Instant) -> Instant {
        self.falls_back.map_or(since + OPEN_TIMEOUT, |told| told + FALLS_BACK_AFTER)
    }

    /// The engine that refused the last run as busy, for the next token to name: the server gives another one.
    pub fn refused_by(&self) -> Option<&str> {
        self.refused_by.as_deref()
    }

    /// [`StreamPlan::ended`] of a run on `engine`. Refused as busy while the server has another engine: that one is asked
    /// for at once, so the words of the wait are few. At most [`CHANGES_PER_WINDOW`] a minute; then the waits as always. A
    /// server that changes engines is told in any case who refused: it knows then that this one is full.
    ///
    /// A run with another engine behind it ([`StreamPlan::falls_back`]) is never refused for good: it is lost, and one lost
    /// before it began gives way at once too.
    pub fn ended_on(&mut self, how: Ended, engine: Option<&str>, now: Instant) -> Vec<Step> {
        let other = std::mem::take(&mut self.other_engine);
        let falls_back = std::mem::take(&mut self.falls_back).is_some();
        let begins = matches!(self.phase, Phase::Opening { .. });
        let how = if falls_back && how == Ended::Refused { Ended::Dropped } else { how };
        let mut steps = self.ended(how, now);
        while self.changes.front().is_some_and(|at| now.saturating_duration_since(*at) >= START_WINDOW) {
            self.changes.pop_front();
        }
        if steps.is_empty() || !matches!(self.phase, Phase::Waiting { .. }) {
            return steps;
        }
        let mut leaves = false;
        if let (Ended::TooManySessions, Some(other), Some(engine)) = (how, other, engine) {
            self.refused_by = Some(engine.to_string());
            leaves = other;
        }
        if falls_back && begins && how == Ended::Dropped {
            self.start_lost = true;
            leaves = true;
        }
        if leaves && self.changes.len() < CHANGES_PER_WINDOW {
            self.changes.push_back(now);
            steps.extend(self.open(now));
        }
        steps
    }

    /// The next run waits for an engine with room, which may take long, or takes over from one that never began: its sound
    /// is kept for longer too.
    pub fn waits_for_room(&self) -> bool {
        self.no_room || self.refused_by.is_some() || self.start_lost
    }

    /// The server has no engine with room (`429 engines_full`): asked again after `wait`, for as long as it is wanted.
    pub fn no_room(&mut self, now: Instant, wait: Duration) -> Vec<Step> {
        let steps = self.held(now, wait);
        self.no_room = matches!(self.phase, Phase::Waiting { .. });
        steps
    }

    /// The session that runs ended without being asked to (an end of one the plan already ended is ignored).
    pub fn ended(&mut self, how: Ended, now: Instant) -> Vec<Step> {
        if !self.running() {
            return Vec::new();
        }
        if self.wanted.is_empty() {
            self.phase = Phase::Idle;
            self.forget();
            return vec![Step::Terminate];
        }
        // Lost, or refused for good: that captions come back with the next free engine is not known any more.
        if how != Ended::TooManySessions {
            self.no_room = false;
        }
        match how {
            Ended::Refused => {
                self.busy = 0;
                self.phase = Phase::GaveUp;
            }
            // Busy (CA-A9): never a failure, never given up; before the first start "Starting…", after it a reconnect.
            Ended::TooManySessions => {
                self.busy += 1;
                self.refused_start = self.last_open;
                self.phase = if self.went_live { self.busy_reconnect(now) } else { self.capacity_wait(now) };
            }
            Ended::Dropped => {
                self.busy = 0;
                self.failures += 1;
                self.phase = match BACKOFF.get(self.failures as usize - 1) {
                    // A session that had started (it cleared the failures): the back-off starts again from its
                    // shortest wait, so only the window keeps its reconnects apart.
                    Some(wait) if self.went_live && self.failures == 1 => Phase::Waiting { until: self.reconnect_at(now + *wait) },
                    Some(wait) => Phase::Waiting { until: now + *wait },
                    None => Phase::GaveUp,
                };
            }
        }
        vec![Step::Terminate]
    }

    /// The server's limit on asking (its throttle, `429` with Retry-After) refused the start: once the stream has
    /// started, a failure as a dropped connection is (the window says reconnecting), its wait at least what the server
    /// asked for. Before that it is the server holding a first start back (CA-A9): "Starting…", never a failure, its
    /// wait the server's and never shorter than the next of [`CAPACITY_WAITS`].
    pub fn throttled(&mut self, now: Instant, wait: Duration) -> Vec<Step> {
        if !self.went_live {
            let next = CAPACITY_WAITS[(self.capacity.unwrap_or(0) as usize).min(CAPACITY_WAITS.len() - 1)];
            return self.held(now, wait.max(next));
        }
        let steps = self.ended(Ended::Dropped, now);
        if let Phase::Waiting { until } = self.phase {
            self.phase = Phase::Waiting { until: until.max(now + wait) };
        }
        steps
    }

    /// The server holds the start back for `wait` (its queue of new sessions, `429 streaming_busy`): not a failure, and
    /// before the stream has started once it says "Starting…" (CA-A9).
    pub fn queued(&mut self, now: Instant, wait: Duration) -> Vec<Step> {
        self.held(now, wait)
    }

    /// A start the server held back for `wait`: waited out, never counted as a failure.
    fn held(&mut self, now: Instant, wait: Duration) -> Vec<Step> {
        if !self.running() {
            return Vec::new();
        }
        // The server answered, so it was told who refused: said once, or that engine would be out of the question for ever.
        self.refused_by = None;
        if self.wanted.is_empty() {
            self.phase = Phase::Idle;
            self.forget();
            return vec![Step::Terminate];
        }
        if !self.went_live {
            self.capacity = Some(self.capacity.unwrap_or(0) + 1);
        }
        self.phase = Phase::Waiting { until: now + wait };
        vec![Step::Terminate]
    }

    /// The person asked for the stream to stop trying and fail: an error that is no session's (no token, no server).
    pub fn gave_up(&mut self) -> Vec<Step> {
        let was_running = self.running();
        self.phase = if self.wanted.is_empty() { Phase::Idle } else { Phase::GaveUp };
        if was_running { vec![Step::Terminate] } else { Vec::new() }
    }

    /// Every second: a linger or a wait that is over, an open with no Begin after [`OPEN_TIMEOUT`], or a hold of
    /// practice's that passed [`LINGER`].
    pub fn tick(&mut self, now: Instant) -> Vec<Step> {
        // The hold ends the session (a wait for one too): none opens until practice hears again, and that start is a
        // fresh one.
        if self.holds_a_session() && self.held_since.is_some_and(|since| now.saturating_duration_since(since) >= LINGER) {
            let was_running = self.running();
            self.phase = Phase::Idle;
            self.forget();
            return if was_running { vec![Step::Terminate] } else { Vec::new() };
        }
        match self.phase {
            Phase::Opening { since } if now >= self.opens_by(since) => self.ended_on(Ended::Dropped, None, now),
            Phase::Lingering { until } if now >= until => {
                self.phase = Phase::Idle;
                self.forget();
                vec![Step::Terminate]
            }
            Phase::Waiting { until } if now >= until => {
                if self.wanted.is_empty() {
                    self.phase = Phase::Idle;
                    Vec::new()
                } else {
                    // The wait already kept to the back-off or the window.
                    self.open(now)
                }
            }
            _ => Vec::new(),
        }
    }

    /// Retry (the caption window's button, or captions on again after giving up): one more try, within the window. None
    /// while a hold of practice's has ended the session (it opens when practice hears again).
    pub fn retry(&mut self, now: Instant) -> Vec<Step> {
        if self.wanted.is_empty() || self.running() || (self.phase == Phase::Idle && self.held_since.is_some()) {
            return Vec::new();
        }
        self.failures = 0;
        // A new start the person asked for: its waits for a busy provider start again from the shortest.
        if !self.went_live {
            self.capacity = None;
        }
        self.begin(now)
    }

    /// The language changed: the session reopens in it once, within the window; a session nobody listens to just ends
    /// (the next start is in the new language).
    pub fn restart(&mut self, now: Instant) -> Vec<Step> {
        if !self.running() {
            return Vec::new();
        }
        if self.wanted.is_empty() {
            self.phase = Phase::Idle;
            self.forget();
            return vec![Step::Terminate];
        }
        let mut steps = vec![Step::Terminate];
        steps.extend(self.begin(now));
        steps
    }

    /// Sleep or a network change: the session ends now; one that is still wanted reopens at the next tick.
    pub fn interrupt(&mut self, now: Instant) -> Vec<Step> {
        if !self.running() {
            return Vec::new();
        }
        if self.wanted.is_empty() {
            self.phase = Phase::Idle;
            self.forget();
        } else {
            let until = if self.went_live { self.reconnect_at(now) } else { now };
            self.phase = Phase::Waiting { until };
        }
        vec![Step::Terminate]
    }

    /// The recording ended (stop, discard, quit): the session ends at once and every feature is forgotten.
    pub fn stop(&mut self) -> Vec<Step> {
        let was_running = self.running();
        self.wanted.clear();
        self.held_since = None;
        self.phase = Phase::Idle;
        self.forget();
        if was_running { vec![Step::Terminate] } else { Vec::new() }
    }

    /// A session runs, opens or waits to open: what a hold of practice's ends once it passes [`LINGER`].
    fn holds_a_session(&self) -> bool {
        matches!(self.phase, Phase::Opening { .. } | Phase::Open | Phase::Waiting { .. })
    }

    /// When a stream that was live reopens, from `at` on: within [`RECONNECTS_PER_WINDOW`] a [`RECONNECT_WINDOW`] of the
    /// reconnects it made. Its open counts as one ([`StreamPlan::open`]).
    fn reconnect_at(&mut self, at: Instant) -> Instant {
        while self.reconnects.front().is_some_and(|then| at.saturating_duration_since(*then) >= RECONNECT_WINDOW) {
            self.reconnects.pop_front();
        }
        self.reconnect_next = true;
        match self.reconnects.len().checked_sub(RECONNECTS_PER_WINDOW) {
            Some(oldest) => at.max(self.reconnects[oldest] + RECONNECT_WINDOW),
            None => at,
        }
    }

    /// Nothing carried over to the next start: failures, whether it went live, the provider's busy refusals, its
    /// reconnects.
    fn forget(&mut self) {
        self.reconnects.clear();
        self.reconnect_next = false;
        self.failures = 0;
        self.went_live = false;
        self.capacity = None;
        self.busy = 0;
        self.last_open = None;
        self.refused_start = None;
        self.other_engine = None;
        self.refused_by = None;
        self.no_room = false;
        self.falls_back = None;
        self.start_lost = false;
    }

    /// Where the provider's limit on new sessions leaves a first start (CA-A9): waiting [`CAPACITY_WAITS`], the last
    /// repeating for as long as the stream is wanted.
    fn capacity_wait(&mut self, now: Instant) -> Phase {
        let tries = self.capacity.unwrap_or(0);
        self.capacity = Some(tries + 1);
        Phase::Waiting { until: now + CAPACITY_WAITS[(tries as usize).min(CAPACITY_WAITS.len() - 1)] }
    }

    /// Where the provider's limit leaves a stream that was live: a reconnect after [`BACKOFF`], the last repeating, never
    /// given up (the window says reconnecting).
    fn busy_reconnect(&mut self, now: Instant) -> Phase {
        self.failures = self.failures.clamp(1, UNAVAILABLE_AFTER - 1);
        Phase::Waiting { until: now + BACKOFF[(self.busy as usize - 1).min(BACKOFF.len() - 1)] }
    }

    /// A start the person asked for: now if the window allows, else when it does.
    fn begin(&mut self, now: Instant) -> Vec<Step> {
        while self.starts.front().is_some_and(|at| now.saturating_duration_since(*at) >= START_WINDOW) {
            self.starts.pop_front();
        }
        if self.starts.len() < STARTS_PER_WINDOW {
            return self.open(now);
        }
        let free_at = self.starts[self.starts.len() - STARTS_PER_WINDOW] + START_WINDOW;
        self.phase = Phase::Waiting { until: free_at };
        Vec::new()
    }

    fn open(&mut self, now: Instant) -> Vec<Step> {
        if std::mem::take(&mut self.reconnect_next) {
            self.reconnects.push_back(now);
        }
        self.starts.push_back(now);
        self.last_open = Some(now);
        self.opened_total += 1;
        self.phase = Phase::Opening { since: now };
        // Its own token says who stands behind it.
        self.falls_back = None;
        vec![Step::Open]
    }
}

/// How a session's end reads for trying again (pure): the reason, not only the code, because AssemblyAI closes with
/// 1008 both for a busy minute and for a bad key or an empty balance.
pub fn classify(error: &str) -> Ended {
    let lower = error.to_ascii_lowercase();
    if lower.contains("too many concurrent sessions") {
        return Ended::TooManySessions;
    }
    // Soniox's error replies (the CA-A9 fallback): busy (429, 503) as a busy AssemblyAI; its key, its plan or the
    // request refused for good; anything else (a timeout, its own trouble) a dropped connection.
    if let Some(code) = super::protocol::soniox_code(error) {
        return match code {
            429 | 503 => Ended::TooManySessions,
            400..=403 => Ended::Refused,
            _ => Ended::Dropped,
        };
    }
    // A token that expired before it was used: a new one fixes it.
    if lower.contains("signature has expired") {
        return Ended::Dropped;
    }
    match close_code(&lower) {
        Some(1008) | Some(3007) => return Ended::Refused,
        Some(3006) if !lower.contains("inactivity") => return Ended::Refused,
        Some(_) => return Ended::Dropped,
        None => {}
    }
    if lower.contains("unauthorized connection") || lower.contains("http error: 401") || lower.contains("http error: 403") {
        return Ended::Refused;
    }
    Ended::Dropped
}

/// The kind of a provider's refusal, for the server's count of them (pure): `too_many` (a busy minute), `no_credit`
/// (the account's balance), `bad_key` (the key), `other` (a token's own trouble among them). None for an end that is no
/// refusal (a dropped connection). Only the kind is ever sent, never the provider's words.
pub fn refusal_kind(error: &str) -> Option<&'static str> {
    let lower = error.to_ascii_lowercase();
    match classify(error) {
        Ended::Dropped => None,
        Ended::TooManySessions => Some("too_many"),
        Ended::Refused if ["insufficient", "balance", "funds", "credit", "payment"].iter().any(|w| lower.contains(w)) => Some("no_credit"),
        // The key itself, in the provider's words (as the phone reads them); a bare 401 or authorization failure is
        // most often the token's own trouble, so it is "other" and sends no email about the key.
        Ended::Refused if ["invalid api key", "api key is disabled"].iter().any(|w| lower.contains(w)) => Some("bad_key"),
        Ended::Refused => Some("other"),
    }
}

/// Dictation's words when its session ends on an error (pure): plain, never the provider's.
pub const DICTATION_BUSY: &str = "Dictation is busy right now. Try again in a minute.";
pub const DICTATION_UNAVAILABLE: &str = "Dictation isn't available right now.";
pub const DICTATION_DROPPED: &str = "Dictation lost its connection. Try again.";
/// No engine has room for it at the moment (`dictation::waiting`).
pub const DICTATION_WAITS: &str = "Your words are kept and typed as soon as there is room.";
/// They came so late that another window may be in front.
pub const DICTATION_COPIED: &str = "Your words are copied. Paste them where you want them.";

/// The sentence a window shows when a session outside the one stream (dictation) ends on `error` (pure): never the
/// provider's words.
pub fn plain_end(use_case: &str, error: &str) -> &'static str {
    match (use_case, classify(error)) {
        ("dictation", Ended::TooManySessions) => DICTATION_BUSY,
        ("dictation", Ended::Refused) => DICTATION_UNAVAILABLE,
        ("dictation", Ended::Dropped) => DICTATION_DROPPED,
        (_, Ended::TooManySessions | Ended::Dropped) => RECONNECTING,
        (_, Ended::Refused) => UNAVAILABLE,
    }
}

/// The close code in a session error ("provider closed the session (1008): …").
fn close_code(error: &str) -> Option<u16> {
    let rest = &error[error.find(CLOSED_PREFIX)? + CLOSED_PREFIX.len()..];
    rest[..rest.find(')')?].trim().parse().ok()
}

const CLOSED_PREFIX: &str = "provider closed the session (";

/// The session error for a close with `code` (pure): the provider's own error message when it sent one, else the
/// close reason. Never the session's URL or token.
pub fn closed_error(code: u16, reason: &str, provider_error: Option<&str>) -> String {
    let detail = provider_error.filter(|e| !e.trim().is_empty()).unwrap_or(reason).trim();
    format!("{CLOSED_PREFIX}{code}): {detail}")
}
