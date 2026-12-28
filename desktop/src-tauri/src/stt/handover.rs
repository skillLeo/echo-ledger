//! Moving a live stream to its next token before its grant runs out (API 2.0.0-by: every grant lasts at most 15
//! minutes, and the engine ends the stream there). About 20 seconds before a run's grant ends ([`super::one_stream::handover`])
//! the next token is asked for as the run's was, and its sockets open beside the run while the audio still goes to it.
//! Once every new socket has started, each channel's audio moves to the new run between two chunks ([`relay`]), in a
//! pause between words when one comes in time and at the latest a few seconds before the end: every chunk goes to
//! exactly one run. The old run then ends as a stop ends it: the audio it was given is sent, its last turn comes back and
//! is kept (a turn the switch cut is kept as one with its rest from the new run: [`super::seam`]), and its usage report
//! names its own grant. Nothing of it reaches the windows (no status, no reconnect, nothing counted toward the stream's
//! limits). A next token refused, or sockets that don't start before the old run ends, leave the old run to end at its
//! limit as before (a dropped stream, reconnected). Each run tries once.
//!
//! A run also hands over when another language is picked ([`hand_over_now`]): at once, to a run that hears the new one, in
//! the same steps. There both languages stay apart, and a next run that can't be opened leaves the old one as it is. It
//! waits until the runs before have said their last words ([`Chain::until_closed`]): never a third one beside the two.
//!
//! The words of both runs keep the recording's timeline: the new run's are timed from where the old run's audio ended
//! ([`Timeline`], [`next_base`]). The decisions are pure ([`moves_now`], [`Quiet`]); the relays and the chain of runs carry
//! them out.

use std::collections::VecDeque;
use std::sync::atomic::{AtomicBool, AtomicU64, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use futures_util::future::BoxFuture;
use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender, unbounded_channel};
use tokio::sync::{oneshot, watch};

use super::one_stream::{HandoverTiming, SetStarts, handover};
use super::protocol::SttEvent;
use super::seam::Seams;
use super::sounds::each_time;
use super::stream::{OpenClock, voiced};
use crate::audio::timeline::Ahead;
use crate::audio::types::Channel;

/// Bytes of 16 kHz 16-bit mono audio in one millisecond.
pub const BYTES_PER_MS: u64 = 32;

/// A pause this long (no chunk loud enough to be speech) lets the audio move to the new run between words.
pub const SWITCH_QUIET: Duration = Duration::from_millis(200);

/// How long around a switch the chunks are counted for the latency probe's line.
pub const AROUND: Duration = Duration::from_secs(1);

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(|p| p.into_inner())
}

/// Where one socket's words sit on the recording's timeline: the recording's time at its first audio (ms), and the
/// instant that audio began (untimed words count from there). A run that takes over gets its own when the audio moves.
///
/// The audio itself can be ahead of the recording ([`Ahead`]: sound that a busy computer held up). The words' times are put
/// right where they leave the socket ([`Self::place`]), so that everybody counts them from [`Self::get`] and has the time in the
/// recording.
#[derive(Debug)]
pub struct Timeline(Mutex<Place>);

#[derive(Debug)]
struct Place {
    /// Where its first audio stands in all the audio of its side, and the instant that began.
    audio: (u64, Instant),
    /// The same in the recording: what its words are counted from.
    recording: (u64, Instant),
    ahead: Arc<Ahead>,
}

impl Place {
    /// No word is said before it: its first sound, or late sound right behind the silence it begins with.
    fn begins(&mut self) {
        let (base_ms, start) = self.audio;
        let said_ms = self.ahead.said_ms(Some(base_ms), Some(base_ms)).0.unwrap_or(base_ms);
        let sooner = Duration::from_millis(base_ms - said_ms);
        self.recording = (said_ms, start.checked_sub(sooner).unwrap_or(start));
    }
}

impl Timeline {
    pub fn new(base_ms: u64, start: Instant) -> Arc<Self> {
        Arc::new(Self(Mutex::new(Place { audio: (base_ms, start), recording: (base_ms, start), ahead: Arc::default() })))
    }

    /// What the times of its words count from. Asked for a word after [`Self::place`], for then the two belong together.
    pub fn get(&self) -> (u64, Instant) {
        lock(&self.0).recording
    }

    /// The times of what its socket said, by the audio it was given, become times of the recording (counted from
    /// [`Self::get`] both before and after).
    pub fn place(&self, event: &mut SttEvent) {
        let mut place = lock(&self.0);
        place.begins();
        let (base_ms, said_ms) = (place.audio.0, place.recording.0);
        each_time(event, |start, end| {
            let heard = |ms: Option<u64>| ms.map(|ms| base_ms + ms);
            let (from, to) = place.ahead.said_ms(heard(*start), heard(*end));
            let count = |ms: Option<u64>| ms.map(|ms| ms.saturating_sub(said_ms));
            (*start, *end) = (count(from), count(to));
        });
    }

    /// How far its audio is ahead of the recording, for whoever gives it.
    pub fn ahead(&self) -> Arc<Ahead> {
        lock(&self.0).ahead.clone()
    }

    /// Its audio is of a side that says so by `ahead`.
    pub fn is_ahead_by(&self, ahead: Arc<Ahead>) {
        lock(&self.0).ahead = ahead;
    }

    /// The audio moves here from `old`, which was given so many bytes of it.
    fn takes_over(&self, old: &Self, bytes_to_old: u64, now: Instant) {
        let (base_ms, ahead) = {
            let old = lock(&old.0);
            (old.audio.0, old.ahead.clone())
        };
        self.is_ahead_by(ahead);
        self.set(next_base(base_ms, bytes_to_old), now);
    }

    /// Its first audio comes now, the recording's at `base_ms`: later than when the stream was asked for, or `behind_ms`
    /// ago when it goes on for one that broke (a line without a time of its own stands where it arrives).
    pub fn begins_at(&self, base_ms: u64, behind_ms: u64) {
        let now = Instant::now();
        self.set(base_ms, now.checked_sub(Duration::from_millis(behind_ms)).unwrap_or(now));
    }

    /// From here on (before the first word): what a run that takes over gets when the audio moves, and one that gets kept
    /// sound first (`kept`).
    pub fn set(&self, base_ms: u64, start: Instant) {
        let mut place = lock(&self.0);
        place.audio = (base_ms, start);
        place.begins();
    }
}

/// Where the new run's words start on the recording's timeline (pure): where the old run's did, plus the audio it was
/// given (the provider times each word by the audio its socket received).
pub fn next_base(old_base_ms: u64, bytes_to_old: u64) -> u64 {
    old_base_ms + bytes_to_old / BYTES_PER_MS
}

/// How long the audio has been quiet, chunk by chunk (pure).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Quiet {
    ms: u64,
}

impl Quiet {
    pub fn heard(&mut self, chunk: &[u8]) {
        if voiced(chunk) {
            self.ms = 0;
        } else {
            self.ms += chunk.len() as u64 / BYTES_PER_MS;
        }
    }

    /// A pause long enough to fall between words.
    pub fn between_words(&self) -> bool {
        self.ms >= SWITCH_QUIET.as_millis() as u64
    }
}

/// Whether the next chunk goes to the new run (pure): the old run can take nothing more (`closed`: its socket ended),
/// the audio paused between words, or the latest moment (`by`) came.
pub fn moves_now(quiet: &Quiet, closed: bool, now: Instant, by: Instant) -> bool {
    closed || quiet.between_words() || now >= by
}

/// One channel's audio on its way to the run that hears it. Its producers (the capture, a microphone) keep one sender
/// for the whole chain of runs ([`relay`]); the audio moves from run to run here.
#[derive(Clone)]
pub struct Relay {
    control: UnboundedSender<Switch>,
}

struct Switch {
    to: UnboundedSender<Vec<u8>>,
    by: Instant,
    timeline: Arc<Timeline>,
    /// Told the moment of the move, before the old socket is let go.
    on_move: Box<dyn FnOnce(Instant) + Send>,
    done: oneshot::Sender<Moved>,
}

/// A switch carried out: when, and the chunks around it ([`Around`]).
#[derive(Clone, Debug)]
pub struct Moved {
    pub at: Instant,
    pub around: Arc<Around>,
}

/// The chunks around one switch (the latency probe's line): the old run's in the second before it, the new run's in the
/// second after, and every chunk that came in those two seconds. Each goes to one run: `came` is the sum of the two.
#[derive(Debug, Default)]
pub struct Around {
    pub old_chunks: AtomicUsize,
    pub old_ms: AtomicU64,
    pub new_chunks: AtomicUsize,
    pub new_ms: AtomicU64,
    pub came: AtomicUsize,
}

impl Around {
    /// The probe's words for it (counts and lengths only).
    pub fn line(&self) -> String {
        let (old, new, came) = (self.old_chunks.load(Ordering::SeqCst), self.new_chunks.load(Ordering::SeqCst), self.came.load(Ordering::SeqCst));
        let each_once = if old + new == came { "each once" } else { "NOT each once" };
        format!(
            "second before: {old} chunks ({} ms) to the old run; second after: {new} chunks ({} ms) to the new run; {came} came, {each_once}",
            self.old_ms.load(Ordering::SeqCst),
            self.new_ms.load(Ordering::SeqCst)
        )
    }
}

impl Relay {
    /// Moves the audio to `to` (the new run's socket, its words timed by `timeline` from the move on) between two chunks:
    /// in a pause between words, when the old socket has ended, or at the latest at `by`. `on_move` is told the moment
    /// first, before the old socket is let go (so before anything it says after the move). None when the relay has
    /// ended (its producers let go: the recording, the dictation or the practice ended).
    pub async fn switch(&self, to: UnboundedSender<Vec<u8>>, by: Instant, timeline: Arc<Timeline>, on_move: impl FnOnce(Instant) + Send + 'static) -> Option<Moved> {
        let (done, moved) = oneshot::channel();
        self.control.send(Switch { to, by, timeline, on_move: Box::new(on_move), done }).ok()?;
        moved.await.ok()
    }
}

/// A relay for one channel into `target` (the first run's socket), its words timed by `timeline`. Returns the sender its
/// producers keep for the whole chain. It ends once they have all let go, closing the socket it feeds (which then sends
/// what it was given and ends as a stop ends it).
pub fn relay(target: UnboundedSender<Vec<u8>>, timeline: Arc<Timeline>) -> (UnboundedSender<Vec<u8>>, Relay) {
    let (input, from) = unbounded_channel();
    let (control, switches) = unbounded_channel();
    tokio::spawn(Forward::new(target, timeline).run(from, switches));
    (input, Relay { control })
}

/// A relay's task: each chunk to the run that hears it now.
struct Forward {
    target: UnboundedSender<Vec<u8>>,
    timeline: Arc<Timeline>,
    /// Bytes given to `target` since it took over.
    given: u64,
    quiet: Quiet,
    pending: Option<Switch>,
    /// Chunks given to `target` in the last second: when and how long.
    recent: VecDeque<(Instant, u64)>,
    /// The second after the last switch, counted.
    after: Option<(Instant, Arc<Around>)>,
}

impl Forward {
    fn new(target: UnboundedSender<Vec<u8>>, timeline: Arc<Timeline>) -> Self {
        Self { target, timeline, given: 0, quiet: Quiet::default(), pending: None, recent: VecDeque::new(), after: None }
    }

    async fn run(mut self, mut from: UnboundedReceiver<Vec<u8>>, mut switches: UnboundedReceiver<Switch>) {
        let mut controlled = true;
        loop {
            let by = self.pending.as_ref().map(|p| tokio::time::Instant::from_std(p.by));
            tokio::select! {
                biased;
                switch = switches.recv(), if controlled => match switch {
                    Some(switch) => {
                        self.pending = Some(switch);
                        // The old run can take nothing more: the audio moves at once.
                        if self.target.is_closed() {
                            self.move_now(Instant::now());
                        }
                    }
                    None => controlled = false,
                },
                // No audio came by the latest moment (a paused recording, a quiet microphone): it moves now.
                () = tokio::time::sleep_until(by.unwrap_or_else(tokio::time::Instant::now)), if by.is_some() => self.move_now(Instant::now()),
                chunk = from.recv() => {
                    let Some(chunk) = chunk else { break };
                    let now = Instant::now();
                    if self.pending.as_ref().is_some_and(|p| moves_now(&self.quiet, self.target.is_closed(), now, p.by)) {
                        self.move_now(now);
                    }
                    self.give(chunk, now);
                }
            }
        }
        // The producers let go: the socket fed now sends what it has and ends; a switch asked for never comes.
    }

    fn give(&mut self, chunk: Vec<u8>, now: Instant) {
        let bytes = chunk.len() as u64;
        self.quiet.heard(&chunk);
        self.given += bytes;
        while self.recent.front().is_some_and(|(at, _)| now.saturating_duration_since(*at) >= AROUND) {
            self.recent.pop_front();
        }
        self.recent.push_back((now, bytes));
        if let Some((at, around)) = &self.after {
            if now.saturating_duration_since(*at) < AROUND {
                around.new_chunks.fetch_add(1, Ordering::SeqCst);
                around.new_ms.fetch_add(bytes / BYTES_PER_MS, Ordering::SeqCst);
                around.came.fetch_add(1, Ordering::SeqCst);
            } else {
                self.after = None;
            }
        }
        // A socket that ended takes nothing more (its run's end is the stream's concern).
        let _ = self.target.send(chunk);
    }

    /// The audio moves to the pending switch's run now: the old socket is let go (it sends what it was given and ends),
    /// and the new run's words are timed from here.
    fn move_now(&mut self, now: Instant) {
        let Some(switch) = self.pending.take() else { return };
        (switch.on_move)(now);
        switch.timeline.takes_over(&self.timeline, self.given, now);
        let around = Arc::new(Around::default());
        for (at, bytes) in &self.recent {
            if now.saturating_duration_since(*at) < AROUND {
                around.old_chunks.fetch_add(1, Ordering::SeqCst);
                around.old_ms.fetch_add(bytes / BYTES_PER_MS, Ordering::SeqCst);
                around.came.fetch_add(1, Ordering::SeqCst);
            }
        }
        self.recent.clear();
        self.target = switch.to;
        self.timeline = switch.timeline;
        self.given = 0;
        self.after = Some((now, around.clone()));
        let _ = switch.done.send(Moved { at: now, around });
    }
}

/// The runs of one start (a recording's captions, a dictation, a practice) as they hand over: which one is the stream's
/// now, the relays every run's audio goes through, and where each channel's audio moved, so a turn the move cut stays
/// one turn ([`Seams`]).
#[derive(Default)]
pub struct Chain {
    state: Mutex<ChainState>,
    relays: Mutex<Vec<(Channel, Relay)>>,
    serials: AtomicU64,
    pub seams: Arc<Seams>,
    /// One hand-over at a time: a grant that ends and a language that changes never open two next runs.
    turn: tokio::sync::Mutex<()>,
    /// How many of its runs hear no more and have not ended yet.
    closing: watch::Sender<usize>,
}

#[derive(Default)]
struct ChainState {
    /// The run whose sockets' ends and Begins are the stream's.
    current: u64,
    /// An end of the current run has gone to the stream: it reconnects or ends, so nothing hands over any more.
    over: bool,
}

impl Chain {
    pub fn new() -> Arc<Self> {
        Arc::new(Self::default())
    }

    /// The relays of the chain's channels (set when its first run opens).
    pub fn set_relays(&self, relays: Vec<(Channel, Relay)>) {
        *lock(&self.relays) = relays;
    }

    fn relays(&self) -> Vec<(Channel, Relay)> {
        lock(&self.relays).clone()
    }

    fn next_serial(&self) -> u64 {
        self.serials.fetch_add(1, Ordering::SeqCst) + 1
    }

    /// Whether an end of run `serial`'s socket goes to the stream: only the current run's (one that handed over, or one
    /// that never took over, ends quietly). The first such end stops any hand-over after it.
    fn reports_end(&self, serial: u64) -> bool {
        let mut state = lock(&self.state);
        let current = state.current == serial;
        if current {
            state.over = true;
        }
        current
    }

    /// `next` becomes the stream's run in place of `old`, unless an end of `old` has gone to the stream meanwhile.
    fn take_over(&self, old: u64, next: u64) -> bool {
        let mut state = lock(&self.state);
        if state.over || state.current != old {
            return false;
        }
        state.current = next;
        true
    }

    pub fn is_current(&self, serial: u64) -> bool {
        lock(&self.state).current == serial
    }

    /// `run` of it hears no more. `then` is done once it has ended, and only after that it counts no more.
    fn closes(self: &Arc<Self>, run: &Arc<Run>, then: impl FnOnce() + Send + 'static) {
        self.closing.send_modify(|n| *n += 1);
        let (chain, run) = (self.clone(), run.clone());
        tokio::spawn(async move {
            run.until_all_ended().await;
            then();
            chain.closing.send_modify(|n| *n -= 1);
        });
    }

    /// Its turn to hand over once no run of it is closing any more. None: one closes for longer than `limit`.
    async fn until_closed(&self, limit: Duration) -> Option<tokio::sync::MutexGuard<'_, ()>> {
        let mut closing = self.closing.subscribe();
        loop {
            drop(tokio::time::timeout(limit, closing.wait_for(|n| *n == 0)).await.ok()?);
            // Not waited for while it holds the turn: a grant that ends goes on. It may have had its turn meanwhile.
            let turn = self.turn.lock().await;
            if *self.closing.borrow() == 0 {
                return Some(turn);
            }
        }
    }
}

/// One socket of a run, as the hand-over sees it.
pub struct Socket {
    pub channel: Channel,
    /// Its grant's `max_session_seconds` (0: none).
    limit: AtomicU64,
    pub clock: Arc<OpenClock>,
    /// Its PCM sender, until the relay takes it at the switch (the first run's: given to the relay at once).
    input: Mutex<Option<UnboundedSender<Vec<u8>>>>,
    pub timeline: Arc<Timeline>,
    stop: watch::Sender<bool>,
    /// The audio has moved on from it to the next run: its in-progress words are no longer shown.
    moved: AtomicBool,
}

impl Socket {
    /// A socket of `channel` whose grant lasts `limit` seconds; returns it with its PCM and stop receivers.
    pub fn new(channel: Channel, limit: Option<u64>, timeline: Arc<Timeline>) -> (Self, UnboundedReceiver<Vec<u8>>, watch::Receiver<bool>) {
        let (input, pcm) = unbounded_channel();
        let (stop, stopped) = watch::channel(false);
        let socket = Self {
            channel,
            limit: AtomicU64::new(limit.unwrap_or(0)),
            clock: Arc::new(OpenClock::on(timeline.clone())),
            input: Mutex::new(Some(input)),
            timeline,
            stop,
            moved: AtomicBool::new(false),
        };
        (socket, pcm, stopped)
    }

    /// Its grant changed (a token asked for again because the first ran out before it opened).
    pub fn set_limit(&self, limit: Option<u64>) {
        self.limit.store(limit.unwrap_or(0), Ordering::SeqCst);
    }

    /// Its PCM sender, taken once (by the first run's relay, or at the switch).
    pub fn take_input(&self) -> Option<UnboundedSender<Vec<u8>>> {
        lock(&self.input).take()
    }

    /// The audio has moved on from it: its in-progress words would only fight the new run's.
    pub fn moved_on(&self) -> bool {
        self.moved.load(Ordering::SeqCst)
    }
}

/// What a socket's Begin is for the stream ([`Run::socket_started`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum StartNews {
    /// Every socket of the chain's first run has started.
    All,
    /// One has, another not yet.
    Some,
    /// Nothing for the stream: a run that takes over starts unseen.
    Quiet,
}

/// One run of a chain: one token, a socket per channel.
pub struct Run {
    pub serial: u64,
    pub chain: Arc<Chain>,
    pub sockets: Vec<Socket>,
    /// The engine its token named (`soniox` for the busy fallback).
    pub provider: String,
    /// Its streams translate what they hear.
    pub translates: AtomicBool,
    starts: SetStarts,
    all_started: watch::Sender<bool>,
    ended: watch::Sender<usize>,
    /// When its token was asked for (the probe's line).
    pub asked_at: Instant,
    /// When its last socket started.
    began_at: Mutex<Option<Instant>>,
}

impl Run {
    /// The chain's first run (its sockets' ends and Begins are the stream's from the start).
    pub fn first(chain: Arc<Chain>, sockets: Vec<Socket>, provider: String, asked_at: Instant) -> Arc<Self> {
        Self::make(0, chain, sockets, provider, asked_at)
    }

    /// A run that may take over from the chain's current one: unseen until it does.
    pub fn next(chain: Arc<Chain>, sockets: Vec<Socket>, provider: String, asked_at: Instant) -> Arc<Self> {
        let serial = chain.next_serial();
        Self::make(serial, chain, sockets, provider, asked_at)
    }

    fn make(serial: u64, chain: Arc<Chain>, sockets: Vec<Socket>, provider: String, asked_at: Instant) -> Arc<Self> {
        let starts = SetStarts::new(sockets.len());
        Arc::new(Self { serial, chain, sockets, provider, translates: AtomicBool::new(false), starts, all_started: watch::channel(false).0, ended: watch::channel(0).0, asked_at, began_at: Mutex::new(None) })
    }

    /// One of its sockets started (each says so once): what that is for the stream.
    pub fn socket_started(&self) -> StartNews {
        let all = self.starts.one_started();
        if all {
            *lock(&self.began_at) = Some(Instant::now());
            self.all_started.send_replace(true);
        }
        match (self.serial, all) {
            (0, true) => StartNews::All,
            (0, false) => StartNews::Some,
            _ => StartNews::Quiet,
        }
    }

    /// Whether it hears now: every socket of it has started, and none has ended.
    pub fn hears(&self) -> bool {
        *self.all_started.borrow() && *self.ended.borrow() == 0
    }

    /// Whether the engine names the language of every line of both sides: only translated streams are asked to.
    pub fn names_languages(&self) -> bool {
        self.translates.load(Ordering::SeqCst) && [Channel::Mic, Channel::System].iter().all(|side| self.sockets.iter().any(|socket| socket.channel == *side))
    }

    /// Whether any socket of it has started (its token is in use).
    pub fn any_started(&self) -> bool {
        self.starts.any()
    }

    /// One of its sockets ended: whether that end goes to the stream (the current run's only).
    pub fn socket_ended(&self) -> bool {
        self.ended.send_modify(|n| *n += 1);
        self.chain.reports_end(self.serial)
    }

    /// Every socket of it is asked to stop (Terminate, its last turn kept).
    pub fn stop(&self) {
        for socket in &self.sockets {
            socket.stop.send_replace(true);
        }
    }

    /// Its sockets' channels and grant limits, with when each connected (none before it did).
    fn limits(&self) -> Vec<(Option<Instant>, Option<u64>)> {
        self.sockets.iter().map(|s| (s.clock.opened(), Some(s.limit.load(Ordering::SeqCst)).filter(|l| *l > 0))).collect()
    }

    /// Waits until every socket has started: false when one ended first.
    async fn until_started(&self) -> bool {
        let (mut started, mut ended) = (self.all_started.subscribe(), self.ended.subscribe());
        loop {
            if *started.borrow_and_update() {
                return true;
            }
            if *ended.borrow_and_update() > 0 {
                return false;
            }
            tokio::select! {
                changed = started.changed() => if changed.is_err() { return false },
                changed = ended.changed() => if changed.is_err() { return false },
            }
        }
    }

    /// Resolves once any socket of it has ended.
    async fn until_one_ended(&self) {
        let mut ended = self.ended.subscribe();
        let _ = ended.wait_for(|n| *n > 0).await;
    }

    /// Resolves once every socket of it has ended.
    async fn until_all_ended(&self) {
        let mut ended = self.ended.subscribe();
        let all = self.sockets.len();
        let _ = ended.wait_for(|n| *n >= all).await;
    }

    fn channels(&self) -> Vec<Channel> {
        let mut channels: Vec<Channel> = self.sockets.iter().map(|s| s.channel).collect();
        channels.sort_by_key(|c| c.index());
        channels
    }
}

/// What the hand-over needs from where the runs live: the app (its server's token, the provider sockets, the stream's
/// list of runs to stop) or a test (local servers).
pub trait Opener: Send + Sync + 'static {
    /// Asks for the next token as `run`'s was and opens its sockets beside it, as a run of `run`'s chain ([`Run::next`])
    /// hearing nothing yet. Err: no token (refused, a network error), or one the run can't take (another account's).
    fn open_next(&self, run: &Arc<Run>) -> BoxFuture<'static, Result<Arc<Run>, String>>;
    /// Lists `next` with `run`'s chain, so the stream's end or a stop stops it too: false when that chain was stopped
    /// meanwhile (then nothing hands over).
    fn list(&self, run: &Run, next: &Arc<Run>) -> bool;
    /// `run` is listed no more (it handed over, or never took over).
    fn unlist(&self, run: &Run);
    /// `next` is the stream's run now (its engine is the one shown from here).
    fn took_over(&self, _next: &Run) {}
    /// Resolves once `run` must hand over long before its grant ends; at once again as long as it must. Never by default.
    fn until_early(&self, _run: &Arc<Run>) -> BoxFuture<'static, ()> {
        Box::pin(std::future::pending())
    }
}

/// `run`'s hand-over to the next run before its grant ends (the module's description), once; then the next run's, in
/// its turn. `measure`: the latency probe's one line per hand-over (debug builds with the probe on).
pub fn spawn_hand_over(opener: Arc<dyn Opener>, run: Arc<Run>, timing: HandoverTiming, measure: bool) {
    tokio::spawn(hand_over(opener, run, timing, measure));
}

/// The hand-over's steps for `run` (see [`spawn_hand_over`]); what it came to.
pub async fn hand_over(opener: Arc<dyn Opener>, run: Arc<Run>, timing: HandoverTiming, measure: bool) -> Outcome {
    // Every socket of the run started (so its connects are known), or the run ended first.
    if !run.until_started().await {
        return Outcome::NotDue;
    }
    let Some(mut due) = handover(&run.limits(), &timing) else { return Outcome::NotDue };
    let (next, _turn) = loop {
        // Until it is time to ask, unless the run ends first.
        let early = tokio::select! {
            () = tokio::time::sleep_until(tokio::time::Instant::from_std(due.ask_at)) => false,
            () = opener.until_early(&run) => true,
            () = run.until_one_ended() => return Outcome::NotDue,
        };
        let turn = run.chain.turn.lock().await;
        // Another language was picked meanwhile: the run that hears it has its own hand-over.
        if !run.chain.is_current(run.serial) || !run.hears() {
            return Outcome::NotDue;
        }
        let mut steps = due;
        let by = || {
            if early {
                steps = due.brought_forward(Instant::now(), &timing);
            }
            steps.ends_at
        };
        // The old run ends at its limit as before when the next one doesn't start in time.
        match next_run(opener.as_ref(), &run, by).await {
            Ok(next) => {
                due = steps;
                break (next, turn);
            }
            Err(e) if early => {
                // It still must: asked again in a while, and at the latest when its grant ends.
                eprintln!("[echoledger] live stream: no early hand-over ({e}); asked again");
                drop(turn);
                tokio::select! {
                    () = tokio::time::sleep(timing.lead) => {}
                    () = run.until_one_ended() => return Outcome::NotDue,
                }
            }
            Err(e) => {
                // Counts and the kind of trouble only: the run ends at its limit and the stream reconnects, as before.
                eprintln!("[echoledger] live stream: no hand-over ({e}); the run ends at its grant's limit");
                return Outcome::FellBack;
            }
        }
    };
    let moved = audio_moves(&run, &next, due.switch_by, Turns::Join).await;
    moved_on(&opener, &run, &next, moved, timing, measure);
    Outcome::HandedOver(next)
}

/// How long [`hand_over_now`] waits at most.
#[derive(Clone, Copy, Debug)]
pub struct NowTiming {
    /// For the next run to start, from when it is asked for; and before that for the runs before to end, which takes a
    /// few seconds, longer only for one that still catches up with the call (`catch_up`).
    pub start: Duration,
    /// For a pause between words, once it started.
    pub pause: Duration,
    /// For the old run's last words.
    pub last_words: Duration,
}

impl NowTiming {
    pub const LANGUAGE: Self = Self { start: Duration::from_secs(12), pause: Duration::from_secs(3), last_words: Duration::from_secs(4) };
}

/// Hands the run of `chain` that hears now over to one that hears another language ([`Opener::open_next`] knows which), at
/// once. `current`: that run, looked up when no other hand-over is on its way. Answers when the old run has said its last
/// words; what the new one hears waits until [`Changed`] is let go. Err: it could not be opened, or a run before that one
/// did not end in time, and the old run goes on as if nobody had asked.
pub async fn hand_over_now(opener: Arc<dyn Opener>, chain: Arc<Chain>, current: impl FnOnce() -> Option<Arc<Run>>, now: NowTiming, timing: HandoverTiming, measure: bool) -> Result<Changed, String> {
    let turn = chain.until_closed(now.start).await.ok_or("the run before still has words to say")?;
    let run = current().filter(|run| chain.is_current(run.serial)).ok_or("nothing hears")?;
    let start = Instant::now() + now.start;
    let next = next_run(opener.as_ref(), &run, || start).await?;
    // A grant that ends first is not waited for.
    let by = Instant::now() + now.pause;
    let by = handover(&run.limits(), &timing).map_or(by, |due| by.min(due.switch_by));
    let moved = audio_moves(&run, &next, by, Turns::Apart).await;
    // Where the new language begins on the recording's clock: the first side whose audio moved.
    let at_ms = next.sockets.iter().zip(&moved).filter(|(_, moved)| moved.is_some()).map(|(socket, _)| socket.timeline.get().0).min();
    let changed = Changed { at_ms, next: next.clone() };
    moved_on(&opener, &run, &next, moved, timing, measure);
    drop(turn);
    let _ = tokio::time::timeout(now.last_words, run.until_all_ended()).await;
    Ok(changed)
}

/// Another language is heard from here on. Letting go of it lets the new run's words through ([`Seams::release`]).
pub struct Changed {
    /// Since when, on the recording's clock. None: the recording ended before the audio moved.
    pub at_ms: Option<u64>,
    next: Arc<Run>,
}

impl Changed {
    /// Whether the new run still hears. Broken off so soon, the stream has opened another one in the language of before.
    pub fn hears(&self) -> bool {
        self.next.chain.is_current(self.next.serial) && self.next.hears()
    }
}

impl Drop for Changed {
    fn drop(&mut self) {
        self.next.chain.seams.release(self.next.serial);
    }
}

/// The next run of `run`'s chain, opened, started by `by` (asked once its token is there) and the one that counts from here
/// on; it hears nothing yet. Err: there is none, and nothing has changed.
async fn next_run(opener: &dyn Opener, run: &Arc<Run>, by: impl FnOnce() -> Instant) -> Result<Arc<Run>, String> {
    let next = opener.open_next(run).await?;
    if next.channels() != run.channels() || !opener.list(run, &next) {
        next.stop();
        run.chain.closes(&next, || {});
        return Err("it can't be used".into());
    }
    let by = by();
    // Every new socket started while the old run is still on.
    let started = tokio::select! {
        started = next.until_started() => started,
        () = run.until_one_ended() => false,
        () = tokio::time::sleep_until(tokio::time::Instant::from_std(by)) => false,
    };
    if !started || !run.chain.take_over(run.serial, next.serial) {
        next.stop();
        opener.unlist(&next);
        run.chain.closes(&next, || {});
        return Err("the next run did not start in time".into());
    }
    opener.took_over(&next);
    Ok(next)
}

/// What becomes of a turn the move cuts.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Turns {
    /// Its halves are one turn.
    Join,
    /// The new run hears another language: each half is a turn of its own.
    Apart,
}

/// Each channel's audio moves from `run` to `next` between words, at the latest at `by`: one answer for each of `next`'s
/// sockets.
async fn audio_moves(run: &Arc<Run>, next: &Arc<Run>, by: Instant, turns: Turns) -> Vec<Option<Moved>> {
    let relays = run.chain.relays();
    let moves = next.sockets.iter().map(|new| {
        let relay = relays.iter().find(|(channel, _)| *channel == new.channel).map(|(_, relay)| relay.clone());
        async move {
            let (channel, relay) = (new.channel, relay?);
            let index = run.sockets.iter().position(|s| s.channel == channel)?;
            let to = new.take_input()?;
            // At the move, before the old socket is let go: what it says from here may be a turn the move cut, and its
            // in-progress words are no longer shown. (None moved: the recording ended, and its last words are its own.)
            let (seams, from, to_run) = (run.chain.seams.clone(), run.clone(), next.serial);
            let on_move = move |at: Instant| {
                match turns {
                    Turns::Join => seams.moved(channel, from.serial, to_run, at),
                    Turns::Apart => seams.moved_apart(channel, from.serial, to_run, at),
                }
                from.sockets[index].moved.store(true, Ordering::SeqCst);
            };
            let moved = relay.switch(to, by, new.timeline.clone(), on_move).await;
            run.sockets[index].moved.store(true, Ordering::SeqCst);
            moved
        }
    });
    futures_util::future::join_all(moves).await
}

/// The audio has moved from `run` to `next`. The old run ends as a stop ends it: each socket sends what it was given (its
/// channel is closed, so nothing queued is lost) and its last turn comes back. Until then it stays listed, as one that still
/// catches up with the call (`catch_up`) takes a while and a stop must reach it, and `next` hands over
/// in its turn.
fn moved_on(opener: &Arc<dyn Opener>, run: &Arc<Run>, next: &Arc<Run>, moved: Vec<Option<Moved>>, timing: HandoverTiming, measure: bool) {
    let (list, old) = (opener.clone(), run.clone());
    run.chain.closes(run, move || list.unlist(&old));
    spawn_hand_over(opener.clone(), next.clone(), timing, measure);
    if measure {
        let (old, new) = (run.clone(), next.clone());
        tokio::spawn(async move {
            let began = *lock(&new.began_at);
            let switched = moved.iter().flatten().map(|m| m.at).min();
            old.until_all_ended().await;
            let old_end = Instant::now();
            if let Some(at) = switched {
                tokio::time::sleep_until(tokio::time::Instant::from_std(at + AROUND)).await;
            }
            let opened = new.sockets.iter().filter_map(|s| s.clock.opened()).min();
            let token_to_begin = began.map(|b| b.saturating_duration_since(new.asked_at).as_millis()).unwrap_or_default();
            let overlap = opened.map(|o| old_end.saturating_duration_since(o).as_millis()).unwrap_or_default();
            let counts: Vec<String> = moved.iter().flatten().map(|m| m.around.line()).collect();
            eprintln!("[echoledger] hand-over: token to Begin {token_to_begin} ms, overlap {overlap} ms; {}", counts.join(" | "));
        });
    }
}

/// What a run's hand-over came to.
pub enum Outcome {
    /// Never due: a grant with no limit (or a short one), or the run ended before it was time.
    NotDue,
    /// Tried and given up: the run ends at its limit, as before.
    FellBack,
    /// The next run took over.
    HandedOver(Arc<Run>),
}

impl std::fmt::Debug for Outcome {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Self::NotDue => f.write_str("NotDue"),
            Self::FellBack => f.write_str("FellBack"),
            Self::HandedOver(run) => write!(f, "HandedOver({})", run.serial),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::net::models::{AudioSpec, Grant, UsageReport};
    use crate::net::uploader::{UsageSink, UsageStep};
    use crate::stt::stream::SessionOptions;
    use futures_util::{SinkExt, StreamExt};
    use tokio_tungstenite::tungstenite::Message;

    /// `samples` of one value (16 kHz mono): 320 are 20 ms.
    fn chunk(value: i16, samples: usize) -> Vec<u8> {
        (0..samples).flat_map(|_| value.to_le_bytes()).collect()
    }

    /// The distinct values heard, in order (a chunk's samples all have its number; a frame may carry two chunks).
    fn values(bytes: &[u8]) -> Vec<i16> {
        let mut seen: Vec<i16> = Vec::new();
        for sample in bytes.as_chunks::<2>().0.iter().map(|b| i16::from_le_bytes(*b)) {
            if seen.last() != Some(&sample) {
                seen.push(sample);
            }
        }
        seen
    }

    fn drained(rx: &mut UnboundedReceiver<Vec<u8>>) -> Vec<u8> {
        std::iter::from_fn(|| rx.try_recv().ok()).flatten().collect()
    }

    #[test]
    fn the_hand_over_is_due_twenty_seconds_before_the_earliest_socket_s_grant_ends() {
        let t0 = Instant::now();
        let grants = HandoverTiming::GRANTS;
        let due = handover(&[(Some(t0), Some(900))], &grants).expect("a 15-minute grant");
        assert_eq!((due.ask_at, due.switch_by, due.ends_at), (t0 + Duration::from_secs(880), t0 + Duration::from_secs(895), t0 + Duration::from_secs(900)));
        // Two channels: the earliest end counts (the microphone's socket opened 2 s after the other's).
        let due = handover(&[(Some(t0 + Duration::from_secs(2)), Some(900)), (Some(t0), Some(900))], &grants).unwrap();
        assert_eq!(due.ends_at, t0 + Duration::from_secs(900));
        // None with no limit, a grant under a minute (a budget nearly spent), or a socket not open yet.
        assert!(handover(&[(Some(t0), None)], &grants).is_none());
        assert!(handover(&[(Some(t0), Some(0))], &grants).is_none());
        assert!(handover(&[(Some(t0), Some(59))], &grants).is_none());
        assert_eq!(handover(&[(Some(t0), Some(60))], &grants).map(|d| d.ask_at), Some(t0 + Duration::from_secs(40)));
        assert!(handover(&[(None, Some(900))], &grants).is_none());
        assert!(handover(&[(Some(t0), Some(900)), (None, Some(900))], &grants).is_none());
        assert!(handover(&[], &grants).is_none());
    }

    #[test]
    fn the_audio_moves_in_a_pause_between_words_or_at_the_latest_moment() {
        let now = Instant::now();
        let by = now + Duration::from_secs(5);
        let mut quiet = Quiet::default();
        quiet.heard(&chunk(4_000, 320));
        assert!(!moves_now(&quiet, false, now, by), "mid-word");
        for _ in 0..9 {
            quiet.heard(&chunk(0, 320));
        }
        assert!(!moves_now(&quiet, false, now, by), "180 ms: too short a pause");
        quiet.heard(&chunk(0, 320));
        assert!(moves_now(&quiet, false, now, by), "200 ms: between words");
        quiet.heard(&chunk(4_000, 320));
        assert!(!moves_now(&quiet, false, now, by));
        assert!(moves_now(&quiet, false, by, by), "the latest moment");
        assert!(moves_now(&quiet, true, now, by), "the old socket ended");
        // The new run's words start where the old run's audio ended: 1.5 s of audio after 61 s.
        assert_eq!(next_base(61_000, 32 * 1_500), 62_500);
    }

    #[tokio::test]
    async fn every_chunk_goes_to_one_run_the_old_one_before_the_switch_and_the_new_one_after() {
        let start = Instant::now();
        let (old_tx, mut old_rx) = unbounded_channel();
        let (input, link) = relay(old_tx, Timeline::new(10_000, start));
        for n in 1..=5 {
            input.send(chunk(1_000 + n, 320)).unwrap();
        }
        tokio::time::sleep(Duration::from_millis(20)).await;
        let (new_tx, mut new_rx) = unbounded_channel();
        let timeline = Timeline::new(0, start);
        // Told the moment of the move while the old socket still takes audio (before it is let go).
        let told = Arc::new(Mutex::new(None));
        let switching = tokio::spawn({
            let (link, timeline, told) = (link.clone(), timeline.clone(), told.clone());
            async move { link.switch(new_tx, Instant::now() + Duration::from_secs(5), timeline, move |at| *lock(&told) = Some(at)).await }
        });
        tokio::time::sleep(Duration::from_millis(20)).await;
        // Speech goes on: still the old run's, the pause too; the chunk after a 200 ms pause is the new run's.
        for n in 6..=8 {
            input.send(chunk(1_000 + n, 320)).unwrap();
        }
        for _ in 0..10 {
            input.send(chunk(0, 320)).unwrap();
        }
        for n in 9..=12 {
            input.send(chunk(1_000 + n, 320)).unwrap();
        }
        let moved = tokio::time::timeout(Duration::from_secs(2), switching).await.unwrap().unwrap().expect("moved");
        assert_eq!(*lock(&told), Some(moved.at));
        drop(input);
        tokio::time::sleep(Duration::from_millis(20)).await;
        let old = drained(&mut old_rx);
        assert_eq!(values(&old), [1001, 1002, 1003, 1004, 1005, 1006, 1007, 1008, 0], "the old run: everything before the switch");
        assert_eq!(old.len(), 18 * 640, "each chunk whole");
        assert!(old_rx.recv().await.is_none(), "then its socket's audio ends: it sends what it has and ends as a stop does");
        assert_eq!(values(&drained(&mut new_rx)), [1009, 1010, 1011, 1012], "the new run: everything after");
        assert!(new_rx.recv().await.is_none(), "its producers let go: the relay ends");
        // The new run's words start where the old run's audio ended: 18 chunks of 20 ms after 10 s.
        assert_eq!(timeline.get(), (10_360, moved.at));
        assert_eq!(moved.around.old_chunks.load(Ordering::SeqCst), 18);
        assert_eq!(moved.around.new_chunks.load(Ordering::SeqCst), 4);
        assert!(moved.around.line().contains("22 came, each once"), "{}", moved.around.line());
    }

    #[tokio::test]
    async fn with_no_pause_the_audio_moves_at_the_latest_moment_and_with_none_coming_too() {
        let start = Instant::now();
        let (old_tx, mut old_rx) = unbounded_channel();
        let (input, link) = relay(old_tx, Timeline::new(0, start));
        let (new_tx, mut new_rx) = unbounded_channel();
        let by = Instant::now() + Duration::from_millis(100);
        let switching = tokio::spawn({
            let link = link.clone();
            async move { link.switch(new_tx, by, Timeline::new(0, start), |_| {}).await }
        });
        for n in 1..=15 {
            input.send(chunk(1_000 + n, 320)).unwrap();
            tokio::time::sleep(Duration::from_millis(20)).await;
        }
        let moved = switching.await.unwrap().expect("moved");
        assert!(moved.at >= by, "not before the latest moment");
        drop(input);
        tokio::time::sleep(Duration::from_millis(20)).await;
        let (old, new) = (values(&drained(&mut old_rx)), values(&drained(&mut new_rx)));
        assert!(!old.is_empty() && !new.is_empty(), "{old:?} {new:?}");
        let all: Vec<i16> = old.iter().chain(&new).copied().collect();
        assert_eq!(all, (1001..=1015).collect::<Vec<_>>(), "each chunk once, the old run's first");

        // A paused recording: nothing comes, and the audio still moves at the latest moment.
        let (old_tx, mut old_rx) = unbounded_channel();
        let (_input, link) = relay(old_tx, Timeline::new(0, start));
        let (new_tx, _new_rx) = unbounded_channel();
        let asked = Instant::now();
        let moved = tokio::time::timeout(Duration::from_secs(2), link.switch(new_tx, asked + Duration::from_millis(50), Timeline::new(0, start), |_| {})).await.unwrap();
        assert!(moved.is_some_and(|m| m.at >= asked + Duration::from_millis(50)));
        assert!(old_rx.recv().await.is_none(), "the old socket is let go");

        // The old socket ended already: the audio moves at once, whatever the time.
        let (old_tx, old_rx) = unbounded_channel::<Vec<u8>>();
        let (_input, link) = relay(old_tx, Timeline::new(0, start));
        drop(old_rx);
        let (new_tx, _new_rx) = unbounded_channel();
        let moved = tokio::time::timeout(Duration::from_millis(500), link.switch(new_tx, Instant::now() + Duration::from_secs(60), Timeline::new(0, start), |_| {})).await;
        assert!(moved.is_ok_and(|m| m.is_some()), "at once");

        // The producers let go before the switch: none comes.
        let (old_tx, _old_rx) = unbounded_channel::<Vec<u8>>();
        let (input, link) = relay(old_tx, Timeline::new(0, start));
        drop(input);
        tokio::time::sleep(Duration::from_millis(20)).await;
        let (new_tx, _new_rx) = unbounded_channel();
        assert!(link.switch(new_tx, Instant::now(), Timeline::new(0, start), |_| {}).await.is_none());
    }

    // ---- Two runs on local stand-ins for AssemblyAI -------------------------------------------------------------------

    /// What a stand-in heard and when.
    #[derive(Default)]
    struct Heard {
        audio: Vec<u8>,
        begun_at: Option<Instant>,
        terminate_at: Option<Instant>,
    }

    /// An AssemblyAI stand-in: Begin after `begin_after` (never: none), the audio kept, Terminate answered with a last turn
    /// and Termination; with `ends_after`, it ends the session there itself (the engine's limit).
    async fn assemblyai(begin_after: Option<Duration>, ends_after: Option<Duration>) -> (u16, Arc<Mutex<Heard>>) {
        assemblyai_saying(begin_after, ends_after, Says { after_audio: vec![], last_turn: true }).await
    }

    /// What a stand-in says besides Begin: each of `after_audio` once it heard that many ms of audio, and with
    /// `last_turn` a last final when Terminate comes.
    struct Says {
        after_audio: Vec<(u64, String)>,
        last_turn: bool,
    }

    /// A Turn message of `text`: final (formatted) or in progress, its words from `start` to `end` ms of its socket's audio.
    fn turn(text: &str, end_of_turn: bool, start: u64, end: u64) -> String {
        serde_json::json!({"type": "Turn", "transcript": text, "end_of_turn": end_of_turn, "turn_is_formatted": end_of_turn, "words": [{"start": start, "end": end, "text": text}]}).to_string()
    }

    /// [`assemblyai`], saying what `says` says.
    async fn assemblyai_saying(begin_after: Option<Duration>, ends_after: Option<Duration>, says: Says) -> (u16, Arc<Mutex<Heard>>) {
        let Says { mut after_audio, last_turn } = says;
        let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = listener.local_addr().unwrap().port();
        let heard = Arc::new(Mutex::new(Heard::default()));
        let log = heard.clone();
        tokio::spawn(async move {
            let Ok((socket, _)) = listener.accept().await else { return };
            let Ok(ws) = tokio_tungstenite::accept_async(socket).await else { return };
            let (mut tx, mut rx) = ws.split();
            let opened = tokio::time::Instant::now();
            let mut begin = begin_after.map(|after| opened + after);
            let end = ends_after.map(|after| opened + after);
            loop {
                tokio::select! {
                    () = tokio::time::sleep_until(begin.unwrap_or(opened)), if begin.is_some() => {
                        begin = None;
                        lock(&log).begun_at = Some(Instant::now());
                        let _ = tx.send(Message::text(r#"{"type":"Begin","id":"s","expires_at":1790000000}"#)).await;
                    }
                    () = tokio::time::sleep_until(end.unwrap_or(opened)), if end.is_some() => {
                        let _ = tx.send(Message::text(r#"{"type":"Termination","audio_duration_seconds":2,"session_duration_seconds":2}"#)).await;
                        let _ = tx.send(Message::Close(None)).await;
                        return;
                    }
                    message = rx.next() => match message {
                        Some(Ok(Message::Binary(bytes))) => {
                            let heard_ms = {
                                let mut log = lock(&log);
                                log.audio.extend_from_slice(&bytes);
                                log.audio.len() as u64 / BYTES_PER_MS
                            };
                            while after_audio.first().is_some_and(|(at, _)| heard_ms >= *at) {
                                let (_, message) = after_audio.remove(0);
                                let _ = tx.send(Message::text(message)).await;
                            }
                        }
                        Some(Ok(Message::Text(text))) if text.as_str().contains("\"Terminate\"") => {
                            lock(&log).terminate_at = Some(Instant::now());
                            if last_turn {
                                let _ = tx.send(Message::text(r#"{"type":"Turn","transcript":"last words","end_of_turn":true,"turn_is_formatted":true,"words":[{"start":100,"end":400,"text":"last"}]}"#)).await;
                            }
                            let _ = tx.send(Message::text(r#"{"type":"Termination","audio_duration_seconds":2,"session_duration_seconds":2}"#)).await;
                            let _ = tx.send(Message::Close(None)).await;
                            return;
                        }
                        Some(Ok(_)) => {}
                        _ => return,
                    },
                }
            }
        });
        (port, heard)
    }

    fn grant(port: u16, limit: u64) -> Grant {
        Grant {
            channel: "me".into(),
            transport: "websocket".into(),
            protocol: Some("assemblyai_v3".into()),
            ws_url: Some(format!("ws://127.0.0.1:{port}/v3/ws?token=short-lived")),
            max_session_seconds: Some(limit),
            audio: Some(AudioSpec { encoding: "pcm_s16le".into(), sample_rate: 16_000, channels: 1, frame_ms: 50 }),
            ..Grant::default()
        }
    }

    /// What the runs told: each socket's Begin as the stream would hear it, each end and whether the stream heard it, the
    /// finals with their times, and what was kept of their words.
    #[derive(Default)]
    struct Told {
        news: Vec<(u64, StartNews)>,
        ends: Vec<(u64, bool)>,
        finals: Vec<(u64, u64)>,
        keeper: Keeper,
    }

    /// What keeps a recording's words, on its pure parts, as `on_caption` and `keep_cut_half` keep them: the transcript,
    /// and Call Assistant's turns (its card lines and relay messages), heard as the other side's (whose in-progress words
    /// go to the relay too). The windows' captions as they came.
    #[derive(Default)]
    struct Keeper {
        captions: crate::stt::captions::CaptionBuffer,
        turns: crate::assist::turns::TurnFeeder,
        cards: Vec<crate::assist::turns::CardTurn>,
        relay: Vec<crate::assist::protocol::ClientMessage>,
        shown: Vec<crate::stt::captions::CaptionEvent>,
    }

    impl Keeper {
        fn heard(&mut self, caption: crate::stt::captions::CaptionEvent, treat: crate::stt::seam::Treat) {
            match treat.kept(&caption) {
                Some(crate::stt::seam::Said::Partial(text)) => {
                    let heard = self.turns.hear_partial(Channel::System, &text, Instant::now());
                    self.cards.extend(heard.card);
                    self.relay.extend(heard.relay);
                }
                Some(crate::stt::seam::Said::Final(words)) => self.keep(words),
                None => {}
            }
            self.shown.push(caption);
        }

        fn keep(&mut self, words: crate::stt::seam::Words) {
            let turn = crate::stt::captions::FinalTurn { wall_ms: 0, channel: Channel::System, text: words.text.clone(), start_ms: words.start_ms, end_ms: words.end_ms };
            self.captions.push_heard("rec", turn, |_| [None, None]);
            let heard = self.turns.hear_final(Channel::System, &words.text, words.start_ms, words.end_ms);
            self.cards.extend(heard.card);
            self.relay.extend(heard.relay);
        }

        fn finals(&self) -> Vec<(String, String)> {
            self.cards.iter().filter(|c| c.is_final).map(|c| (c.turn_id.clone(), c.text.clone())).collect()
        }

        fn turn_finals(&self) -> usize {
            self.relay.iter().filter(|m| matches!(m, crate::assist::protocol::ClientMessage::TurnFinal(_))).count()
        }
    }

    /// Only translated streams are asked to name the language of a line. A side that no stream hears is named by none.
    #[test]
    fn a_run_names_the_languages_when_its_streams_translate_and_hear_both_sides() {
        for (sides, translates, names) in [
            (&[Channel::Mic, Channel::System][..], true, true),
            (&[Channel::Mic, Channel::System], false, false),
            (&[Channel::System], true, false),
            (&[Channel::Mic], true, false),
        ] {
            let sockets = sides.iter().map(|side| Socket::new(*side, None, Timeline::new(0, Instant::now())).0).collect();
            let run = Run::first(Chain::new(), sockets, "soniox".into(), Instant::now());
            assert!(!run.names_languages(), "as long as nobody said that it translates");
            run.translates.store(translates, Ordering::SeqCst);
            assert_eq!(run.names_languages(), names, "{sides:?}, translated: {translates}");
        }
    }

    /// A run of `chain` on the stand-in at `port` (its grant `grant_id`, lasting `limit` s), wired as the app wires one.
    fn open_run(chain: Arc<Chain>, first: bool, port: u16, limit: u64, grant_id: &str, told: &Arc<Mutex<Told>>, sink: &UsageSink) -> Arc<Run> {
        let (socket, pcm, stop) = Socket::new(Channel::Mic, Some(limit), Timeline::new(0, Instant::now()));
        let run = if first { Run::first(chain, vec![socket], "assemblyai".into(), Instant::now()) } else { Run::next(chain, vec![socket], "assemblyai".into(), Instant::now()) };
        let usage = Arc::new(Mutex::new(crate::stt::RunUsage::new("live_captions".into(), None, "assemblyai".into(), Some(grant_id.into()), crate::owner::SignIn::default(), 1)));
        let options = SessionOptions::LIVE.with_clock(run.sockets[0].clock.clone());
        let (heard_by, ended_by) = (told.clone(), told.clone());
        let (hearing, ending, serial) = (run.clone(), run.clone(), run.serial);
        let task = crate::stt::SocketTask { run: run.clone(), index: 0, grant: grant(port, limit), pcm, stop, options, usage, sink: sink.clone() };
        crate::stt::spawn_socket(
            task,
            move |event| {
                match &event {
                    SttEvent::Started => {
                        let news = hearing.socket_started();
                        lock(&heard_by).news.push((serial, news));
                    }
                    SttEvent::Final { start_ms, .. } => {
                        let (base, _) = hearing.sockets[0].timeline.get();
                        lock(&heard_by).finals.push((serial, base + start_ms.unwrap_or(0)));
                    }
                    _ => {}
                }
                // As the app hears a run's words: a moved-on socket's in-progress words go, the rest through the seam.
                if matches!(event, SttEvent::Partial { .. }) && hearing.sockets[0].moved_on() {
                    return;
                }
                let caption = crate::stt::caption_event(Channel::System, hearing.sockets[0].timeline.get(), &event);
                let said = caption.as_ref().and_then(crate::stt::seam::Said::of);
                let told = heard_by.clone();
                hearing.chain.seams.hear(Channel::Mic, serial, said, Instant::now(), move |treat| {
                    if let Some(caption) = caption {
                        lock(&told).keeper.heard(caption, treat);
                    }
                });
            },
            move |reported, _unheard| {
                ending.chain.seams.ended(Channel::Mic, serial);
                lock(&ended_by).ends.push((serial, reported.is_some()));
            },
        );
        run
    }

    /// The test's side of the hand-over: the next run on the stand-in at `next` (an error: the token refused).
    struct Stand {
        next: Result<u16, String>,
        limit: u64,
        told: Arc<Mutex<Told>>,
        sink: UsageSink,
        asked: Mutex<Vec<Instant>>,
        listed: Mutex<Vec<u64>>,
        /// The runs that are listed no more, and whether each had ended.
        unlisted: Mutex<Vec<(u64, bool)>>,
    }

    impl Opener for Stand {
        fn open_next(&self, run: &Arc<Run>) -> BoxFuture<'static, Result<Arc<Run>, String>> {
            let first = {
                let mut asked = lock(&self.asked);
                asked.push(Instant::now());
                asked.len() == 1
            };
            // The next run's own hand-over: no token for it here.
            let next = if first { self.next.clone() } else { Err("only one".into()) };
            let opened = next.map(|port| open_run(run.chain.clone(), false, port, self.limit, "G-NEW", &self.told, &self.sink));
            Box::pin(async move { opened })
        }

        fn list(&self, _run: &Run, next: &Arc<Run>) -> bool {
            lock(&self.listed).push(next.serial);
            true
        }

        fn unlist(&self, run: &Run) {
            lock(&self.unlisted).push((run.serial, *run.ended.borrow() == run.sockets.len()));
            lock(&self.listed).retain(|serial| *serial != run.serial);
        }
    }

    /// Ask 0.9 s before a 2 s grant ends, move by 0.3 s before it (the real ones: 20 s, 5 s, a minute).
    const QUICK: HandoverTiming = HandoverTiming { lead: Duration::from_millis(900), margin: Duration::from_millis(300), min_grant: Duration::from_secs(1) };

    /// A first run on a stand-in (ending its session itself at `ends_after`), speech from it every 20 ms, numbered from
    /// 1001, and the hand-over to `next`. Returns what it came to, the stand-in's log, and when the first socket opened.
    struct Scene {
        outcome: Outcome,
        old: Arc<Mutex<Heard>>,
        opened: Instant,
        stand: Arc<Stand>,
        told: Arc<Mutex<Told>>,
        steps: Arc<Mutex<Vec<UsageStep>>>,
        sent: i16,
    }

    async fn scene(next: Result<u16, String>, ends_after: Option<Duration>, speak_after: Duration) -> Scene {
        scene_until(next, ends_after, speak_after, Duration::from_millis(20), |_| true).await
    }

    /// As [`scene`], with 20 ms of speech at `every`, and somebody who speaks on until `enough` was heard: on Windows and on a
    /// busy machine 20 ms of speech take longer than that, so a time alone does not say how much of it the engines got.
    async fn scene_until(next: Result<u16, String>, ends_after: Option<Duration>, speak_after: Duration, every: Duration, enough: impl Fn(&Told) -> bool + Send + 'static) -> Scene {
        let (old_port, old) = assemblyai(Some(Duration::from_millis(50)), ends_after).await;
        let steps = Arc::new(Mutex::new(Vec::new()));
        let kept = steps.clone();
        let sink = UsageSink::new(Duration::from_secs(30), move |step| lock(&kept).push(step));
        let told = Arc::new(Mutex::new(Told::default()));
        let chain = Chain::new();
        // A recording's chain: a turn the switch cuts is kept as one.
        let keeping = told.clone();
        chain.seams.keep_with(Arc::new(move |_: Channel, words: crate::stt::seam::Words| lock(&keeping).keeper.keep(words)));
        let run = open_run(chain.clone(), true, old_port, 2, "G-OLD", &told, &sink);
        let (input, link) = relay(run.sockets[0].take_input().unwrap(), run.sockets[0].timeline.clone());
        chain.set_relays(vec![(Channel::Mic, link)]);
        let heard = told.clone();
        let speaking = tokio::spawn(async move {
            let mut n: i16 = 0;
            let began = tokio::time::Instant::now();
            while began.elapsed() < speak_after || (!enough(&lock(&heard)) && began.elapsed() < Duration::from_secs(10)) {
                n += 1;
                if input.send(chunk(1_000 + n, 320)).is_err() {
                    break;
                }
                tokio::time::sleep(every).await;
            }
            n
        });
        let stand = Arc::new(Stand { next, limit: 2, told: told.clone(), sink, asked: Mutex::new(Vec::new()), listed: Mutex::new(Vec::new()), unlisted: Mutex::default() });
        let outcome = tokio::time::timeout(Duration::from_secs(5), hand_over(stand.clone(), run.clone(), QUICK, true)).await.expect("the hand-over decides in time");
        let sent = speaking.await.unwrap();
        // Every socket's end (and its report) in.
        tokio::time::sleep(Duration::from_millis(400)).await;
        let opened = run.sockets[0].clock.opened().expect("the first socket opened");
        Scene { outcome, old, opened, stand, told, steps, sent }
    }

    fn finals(steps: &Mutex<Vec<UsageStep>>) -> Vec<UsageReport> {
        lock(steps).iter().filter_map(|step| if let UsageStep::Final(report, _) = step { Some(report.clone()) } else { None }).collect()
    }

    /// What a final with these times is on the recording, as a caption has it.
    fn final_on(timeline: &Timeline, start: u64, end: u64) -> (u64, u64) {
        let mut event = SttEvent::Final { text: String::new(), start_ms: Some(start), end_ms: Some(end) };
        timeline.place(&mut event);
        let SttEvent::Final { start_ms, end_ms, .. } = event else { unreachable!() };
        let base = timeline.get().0;
        (base + start_ms.unwrap(), base + end_ms.unwrap())
    }

    #[test]
    fn words_of_audio_that_is_ahead_have_the_times_of_the_recording() {
        let start = Instant::now();
        let timeline = Timeline::new(10_000, start);
        assert_eq!(final_on(&timeline, 100, 400), (10_100, 10_400), "nothing was late");
        assert_eq!(timeline.get(), (10_000, start));
        // Silence up to 10.7 s of the audio, and behind it what was said from 9.9 s on: before this run's first moment.
        timeline.ahead().is(10_700 * 16, 800 * 16);
        assert_eq!(final_on(&timeline, 700, 1_100), (9_900, 10_300));
        assert_eq!(final_on(&timeline, 9_000, 9_400), (18_200, 18_600));
        // A line without times stands where it arrives, as before: later by as much as it counts from sooner.
        let (base, began) = timeline.get();
        assert_eq!((base, start - began), (9_900, Duration::from_millis(100)));
        let words = [(700, 1_000), (1_050, 1_400)].map(|(from, to)| crate::stt::protocol::HeardWord { start_ms: Some(from), end_ms: Some(to), ..Default::default() });
        let mut line = SttEvent::Line(Box::new(crate::stt::protocol::HeardLine { words: words.into(), ..Default::default() }));
        timeline.place(&mut line);
        let SttEvent::Line(line) = line else { unreachable!() };
        assert_eq!(line.words.iter().map(|word| (base + word.start_ms.unwrap(), base + word.end_ms.unwrap())).collect::<Vec<_>>(), [(9_900, 10_200), (10_250, 10_600)]);
    }

    #[tokio::test]
    async fn a_run_that_takes_over_audio_that_is_ahead_has_the_right_times_from_its_first_word_on() {
        let start = Instant::now();
        let ((old_tx, _old), (new_tx, _new)) = (unbounded_channel(), unbounded_channel());
        let (old, new) = (Timeline::new(0, start), Timeline::new(0, start));
        // The far side is 0.7 s ahead from its second second on.
        old.ahead().is(1_000 * 16, 700 * 16);
        let (input, link) = relay(old_tx, old.clone());
        for _ in 0..100 {
            input.send(chunk(0, 320)).unwrap();
        }
        tokio::time::sleep(Duration::from_millis(50)).await;
        let moved = link.switch(new_tx, Instant::now(), new.clone(), |_| {}).await.unwrap();
        // It was given 2 s, which is 1.3 s of the recording.
        assert_eq!(new.get().0, 1_300);
        assert_eq!(moved.at - new.get().1, Duration::from_millis(700));
        assert_eq!(final_on(&new, 0, 400), (1_300, 1_700), "a word right at its beginning");
        assert_eq!(final_on(&old, 1_500, 1_900), (800, 1_200), "the last words of the one before");
        // The side is given back 0.5 s later on: both hear of it.
        old.ahead().is(5_000 * 16, 200 * 16);
        assert_eq!(final_on(&new, 3_100, 3_500), (4_900, 5_300));
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 2)]
    async fn a_real_stream_of_audio_that_is_ahead_says_its_words_at_the_times_of_the_recording() {
        let (port, _) = assemblyai(Some(Duration::from_millis(20)), None).await;
        let (told, sink) = (Arc::new(Mutex::new(Told::default())), UsageSink::new(Duration::from_secs(30), |_| {}));
        let run = open_run(Chain::new(), true, port, 60, "G", &told, &sink);
        let timeline = run.sockets[0].timeline.clone();
        timeline.set(5_000, Instant::now());
        timeline.ahead().is(5_000 * 16, 700 * 16);
        let input = run.sockets[0].take_input().unwrap();
        for _ in 0..50 {
            input.send(chunk(1_000, 320)).unwrap();
            tokio::time::sleep(Duration::from_millis(5)).await;
        }
        run.stop();
        tokio::time::timeout(Duration::from_secs(5), run.until_all_ended()).await.expect("it ends");
        // The engine says 100 ms for its last turn.
        assert_eq!(lock(&told).finals, [(0, 4_400)]);
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 2)]
    async fn the_next_run_takes_over_unseen_and_every_chunk_is_heard_once_in_order() {
        // The new run's Begin comes 300 ms after its connect.
        let (new_port, new) = assemblyai(Some(Duration::from_millis(300)), None).await;
        let scene = scene(Ok(new_port), None, Duration::from_millis(2_300)).await;
        let Outcome::HandedOver(next) = &scene.outcome else { panic!("{:?}", scene.outcome) };
        // It started when due: 0.9 s before the first socket's 2 s grant ends.
        let asked = lock(&scene.stand.asked)[0];
        let due = scene.opened + Duration::from_millis(1_100);
        assert!(asked >= due && asked < due + Duration::from_millis(300), "asked {:?} after the open", asked - scene.opened);
        // Every chunk went to one run: the old one's first, the new one's after, none lost, none twice.
        let (old, new) = (lock(&scene.old), lock(&new));
        let heard = |audio: &[u8]| values(audio).into_iter().filter(|v| *v > 1_000).collect::<Vec<_>>();
        let (to_old, to_new) = (heard(&old.audio), heard(&new.audio));
        assert!(!to_old.is_empty() && !to_new.is_empty(), "{to_old:?} | {to_new:?}");
        let all: Vec<i16> = to_old.iter().chain(&to_new).copied().collect();
        assert_eq!(all, (1_001..=1_000 + scene.sent).collect::<Vec<_>>(), "in order, each once");
        // The old run was stopped only after the new one had started.
        assert!(old.terminate_at.expect("the old run ended as a stop does") > new.begun_at.expect("the new run began"));
        drop((old, new));
        // The stream heard nothing of it: the new run's Begin is no news, the old run's end is not the stream's (no
        // reconnect counted, no status), and the new run is the one hearing now.
        let told = lock(&scene.told);
        assert_eq!(told.news, [(0, StartNews::All), (next.serial, StartNews::Quiet)]);
        assert!(told.ends.contains(&(0, false)), "{:?}", told.ends);
        assert!(next.chain.is_current(next.serial));
        // The old run's last turn came, before the new run's words on the recording's timeline.
        assert_eq!(told.finals.iter().filter(|(serial, _)| *serial == 0).count(), 1, "{:?}", told.finals);
        drop(told);
        // Each run's report names its own grant, under its own id.
        let reports = finals(&scene.steps);
        let old_report = reports.iter().find(|r| r.grant_id.as_deref() == Some("G-OLD")).expect("the old run's report");
        let new_report = reports.iter().find(|r| r.grant_id.as_deref() == Some("G-NEW")).expect("the new run's report");
        assert_ne!(old_report.report_id, new_report.report_id);
        assert!(old_report.streamed_ms > 0 && new_report.streamed_ms > 0);
        assert_eq!(*lock(&scene.stand.unlisted), [(0, true)], "a stop reaches the old run until it has ended");
        assert!(lock(&scene.stand.listed).iter().all(|serial| *serial == next.serial), "then it is listed no more");
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 2)]
    async fn a_refused_next_token_leaves_the_run_to_end_at_its_limit_as_before() {
        let scene = scene(Err("budget_exceeded".into()), Some(Duration::from_millis(2_000)), Duration::from_millis(2_300)).await;
        assert!(matches!(scene.outcome, Outcome::FellBack), "{:?}", scene.outcome);
        // The engine ended it at its limit: that end is the stream's (it reconnects, as before).
        tokio::time::sleep(Duration::from_millis(500)).await;
        assert_eq!(lock(&scene.told).ends, [(0, true)]);
        assert_eq!(lock(&scene.stand.asked).len(), 1, "tried once");
        assert!(finals(&scene.steps).iter().all(|r| r.grant_id.as_deref() == Some("G-OLD")));
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 2)]
    async fn a_next_run_that_never_starts_is_stopped_and_the_run_ends_at_its_limit() {
        let (new_port, new) = assemblyai(None, None).await;
        let scene = scene(Ok(new_port), Some(Duration::from_millis(2_000)), Duration::from_millis(2_300)).await;
        assert!(matches!(scene.outcome, Outcome::FellBack), "{:?}", scene.outcome);
        tokio::time::sleep(Duration::from_millis(500)).await;
        let told = lock(&scene.told);
        assert!(told.ends.contains(&(0, true)), "the old run's end is the stream's: {:?}", told.ends);
        assert!(told.ends.iter().any(|(serial, reported)| *serial != 0 && !reported), "the new run's is not: {:?}", told.ends);
        assert!(lock(&new).audio.iter().all(|b| *b == 0), "the new run heard nothing");
        assert!(lock(&scene.stand.listed).is_empty(), "and is listed no more");
        // Its grant is settled at nothing.
        let reports = finals(&scene.steps);
        assert!(reports.iter().any(|r| r.grant_id.as_deref() == Some("G-NEW") && r.streamed_ms <= 3_000), "{reports:?}");
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 2)]
    async fn a_turn_the_switch_cuts_reaches_call_assistant_and_the_transcript_as_one_turn_its_partials_carrying_the_half() {
        // Speech runs through the switch: the old run ends the turn at its audio's end ("last words"), the next run hears
        // the rest, in progress and then final.
        let says = Says {
            after_audio: vec![(300, turn("notice period", false, 0, 300)), (500, turn("notice period and", false, 0, 500)), (600, turn("notice period?", true, 100, 600))],
            last_turn: false,
        };
        let (new_port, _new) = assemblyai_saying(Some(Duration::from_millis(300)), None, says).await;
        // The audio moves at about 1.7 s; the next run hears the rest of it, to the end of the turn, though the speech comes
        // half as fast as it was said.
        let rest = |told: &Told| told.keeper.shown.iter().any(|c| matches!(c, crate::stt::captions::CaptionEvent::Final { text, .. } if text == "notice period?"));
        let scene = scene_until(Ok(new_port), None, Duration::from_millis(2_300), Duration::from_millis(40), rest).await;
        assert!(matches!(scene.outcome, Outcome::HandedOver(_)), "{:?}", scene.outcome);
        let told = lock(&scene.told);
        let keeper = &told.keeper;
        // The windows showed both halves as they came.
        let shown: Vec<&str> = keeper.shown.iter().filter_map(|c| if let crate::stt::captions::CaptionEvent::Final { text, .. } = c { Some(text.as_str()) } else { None }).collect();
        assert_eq!(shown, ["last words", "notice period?"]);
        // Call Assistant: one final turn, both halves, under the turn its in-progress words had.
        let finals = keeper.finals();
        assert_eq!(finals.iter().map(|(_, text)| text.as_str()).collect::<Vec<_>>(), ["last words notice period?"]);
        assert_eq!(keeper.turn_finals(), 1, "one turn_final to the relay");
        let partials: Vec<&crate::assist::turns::CardTurn> = keeper.cards.iter().filter(|c| !c.is_final).collect();
        assert!(!partials.is_empty() && partials.iter().all(|c| c.text.starts_with("last words ") && c.turn_id == finals[0].0), "the half's words in front, one turn id");
        // The transcript: one segment, from the half's start to the rest's end.
        let segments = keeper.captions.segments();
        assert_eq!(segments.iter().map(|s| s.text.as_str()).collect::<Vec<_>>(), ["last words notice period?"]);
        assert!(segments[0].end_ms > segments[0].start_ms);
    }

    #[tokio::test(flavor = "multi_thread", worker_threads = 2)]
    async fn a_cut_turn_nothing_follows_is_kept_once_when_the_run_stops() {
        let (new_port, _new) = assemblyai_saying(Some(Duration::from_millis(300)), None, Says { after_audio: vec![], last_turn: false }).await;
        let scene = scene(Ok(new_port), None, Duration::from_millis(2_300)).await;
        assert!(matches!(scene.outcome, Outcome::HandedOver(_)), "{:?}", scene.outcome);
        // The recording stopped (its audio let go): the next run ended with nothing more, and the half is kept by itself.
        let kept_once = |told: &Told| {
            assert_eq!(told.keeper.finals().iter().map(|(_, text)| text.as_str()).collect::<Vec<_>>(), ["last words"]);
            assert_eq!(told.keeper.turn_finals(), 1);
            assert_eq!(told.keeper.captions.segments().len(), 1);
        };
        kept_once(&lock(&scene.told));
        // Once: no quiet moment keeps it again.
        tokio::time::sleep(crate::stt::seam::QUIET + Duration::from_millis(300)).await;
        kept_once(&lock(&scene.told));
    }
}
