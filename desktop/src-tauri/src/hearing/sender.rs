//! The sound of a call on its way to the relay: one task, one connection for both sides, opened as the Call
//! Assistant's is (`assist::client`: the ticket with the connection, the relay's pinned key).
//!
//! - Nothing goes out before the relay's `ready`. Then a message for each 100 ms of a side, the oldest sound first.
//! - While the relay is away or too slow, the last 5 seconds of each side wait and the oldest go. The person is told once
//!   ([`SoundEvent::Paused`]), and once more when the checks caught up ([`SoundEvent::Back`]). It comes back by itself for
//!   as long as the call runs.
//! - A connection can die without a word (another network, sleep): a ping every 5 seconds, and 12 seconds without any
//!   sign of the relay end it.
//!
//! The recorder only ever puts a piece into a queue of fixed length, without waiting. Everything that can take time is
//! here. No sound, no word and no address is ever logged.

use std::future::Future;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use chrono::Utc;
use futures_util::stream::SplitSink;
use futures_util::{SinkExt, StreamExt};
use madad_sound::{Format, Side};
use serde::Deserialize;
use tokio::sync::{mpsc, watch};
use tokio::time::{Instant, sleep, sleep_until};
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::protocol::CloseFrame;
use tokio_tungstenite::tungstenite::protocol::frame::coding::CloseCode;

use super::line::{Line, Ready};
use crate::assist::client::{self, AfterClose, ConnectError, EndReason, Ended, Refresh, RelayGrant, Socket, after_close};
use crate::audio::recorder::{CheckSink, Piece};

/// Pieces the recorder can hand over before this task takes them: about 2.5 seconds of both sides.
const QUEUE: usize = 512;
/// A side that has said nothing for this long: what waits for the rest of its message goes without it.
const QUIET: Duration = Duration::from_millis(200);
/// Caught up: less than this waits, and the checks are said to be back.
const CAUGHT_UP_MS: u64 = 1_000;
/// The relay's own close code for a call: it is over there (it ended, calls were switched off, or it made room for
/// another one), and a new connection is not wanted.
const CALL_OVER: u16 = 4410;
/// How long the last sound and the goodbye may take once the call is over.
const GOODBYE: Duration = Duration::from_secs(1);

/// The pauses and limits of one call's connection.
#[derive(Clone, Debug)]
pub struct Policy {
    /// The pause before each new try (the last one repeats, for as long as the call runs), how long a connection may
    /// take to open, and how early a new ticket is fetched.
    pub connection: client::Policy,
    pub format: Format,
    pub ping_every: Duration,
    /// Without any sign of the relay for this long the connection is dead.
    pub lost_after: Duration,
}

impl Default for Policy {
    fn default() -> Self {
        let backoff = [250, 500, 1_000, 2_000, 4_000, 8_000, 15_000, 30_000].into_iter().map(Duration::from_millis).collect();
        Self {
            connection: client::Policy { backoff, ..client::Policy::default() },
            format: Format::Opus,
            ping_every: Duration::from_secs(5),
            lost_after: Duration::from_secs(12),
        }
    }
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum SoundEvent {
    /// The relay is away or too slow, and sound had to be thrown away ([`super::PAUSED`]).
    Paused,
    /// The checks caught up.
    Back,
    /// It is over: the app stopped it, or the relay will not take this call any more. Always the last one.
    Ended(EndReason),
}

/// Milliseconds of sound, by `Channel::index`.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Counts {
    pub sent: [u64; 2],
    /// Thrown away because the relay was away or too slow.
    pub thrown: [u64; 2],
    /// Never handed over: the queue was full, or the side was muted.
    pub missed: [u64; 2],
}

type OnEvent = Arc<dyn Fn(SoundEvent) + Send + Sync>;

/// The app's side of it. Dropping it ends the task.
pub struct Sender {
    pieces: CheckSink,
    stop: watch::Sender<bool>,
    counts: Arc<Mutex<Counts>>,
}

impl Sender {
    /// Where the recorder puts a side's pieces.
    pub fn sink(&self) -> CheckSink {
        self.pieces.clone()
    }

    pub fn counts(&self) -> Counts {
        *self.counts.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// Sends what is still here and closes the connection (1000: the call is over).
    pub fn stop(&self) {
        let _ = self.stop.send(true);
    }
}

pub fn spawn(grant: RelayGrant, refresh: Refresh, policy: Policy, on_event: OnEvent) -> Sender {
    let (pieces, waiting) = mpsc::channel(QUEUE);
    let (stop, stopped) = watch::channel(false);
    let counts = Arc::new(Mutex::new(Counts::default()));
    let lines = [Line::new(Side::Me, policy.format), Line::new(Side::Them, policy.format)];
    let task = Task { grant, refresh, policy, pieces: waiting, stop: stopped, on_event, counts: counts.clone(), lines, last: [Instant::now(); 2], paused: false };
    tokio::spawn(task.run());
    Sender { pieces, stop, counts }
}

struct Task {
    grant: RelayGrant,
    refresh: Refresh,
    policy: Policy,
    pieces: mpsc::Receiver<Piece>,
    stop: watch::Receiver<bool>,
    on_event: OnEvent,
    counts: Arc<Mutex<Counts>>,
    lines: [Line; 2],
    /// When each side's last piece came.
    last: [Instant; 2],
    /// The person was told that the checks are paused.
    paused: bool,
}

/// How a connection ended.
enum Served {
    /// By the app.
    Stopped,
    Lost { code: Option<u16>, was_ready: bool },
}

/// All that is read of the relay's messages here: what kind it is.
#[derive(Deserialize)]
struct Kind {
    #[serde(rename = "type")]
    kind: String,
}

impl Task {
    async fn run(mut self) {
        let reason = self.carry().await;
        let by_app = self.stop.has_changed().is_err() || *self.stop.borrow();
        if !by_app && !self.paused {
            (self.on_event)(SoundEvent::Paused);
        }
        (self.on_event)(SoundEvent::Ended(reason));
    }

    async fn carry(&mut self) -> EndReason {
        // Tries in a row without a `ready`, and tickets refused in a row.
        let (mut attempt, mut refused) = (0, 0);
        loop {
            let grant = self.grant.clone();
            let limit = self.policy.connection.connect_limit(attempt);
            let Some(opened) = self.meanwhile(client::connect_within(&grant, limit)).await else { return EndReason::Closed };
            let mut needs_ticket = false;
            match opened {
                Ok(socket) => match self.serve(socket).await {
                    Served::Stopped => return EndReason::Closed,
                    Served::Lost { code: Some(CALL_OVER), .. } => return EndReason::GaveUp("The relay has ended this call.".into()),
                    Served::Lost { code, was_ready } => {
                        if was_ready {
                            (attempt, refused) = (0, 0);
                        }
                        match after_close(code) {
                            AfterClose::End(Ended::Closed) => return EndReason::Closed,
                            AfterClose::End(Ended::Replaced) => return EndReason::Replaced,
                            AfterClose::End(Ended::WrongSession) => return EndReason::WrongSession,
                            AfterClose::RefreshThenReconnect => needs_ticket = true,
                            AfterClose::Reconnect => {}
                        }
                    }
                },
                Err(ConnectError::WrongSession) => return EndReason::WrongSession,
                Err(ConnectError::Insecure) => return EndReason::Insecure,
                Err(ConnectError::BadUrl(why)) => return EndReason::GaveUp(why),
                Err(ConnectError::TokenRefused) => needs_ticket = true,
                Err(ConnectError::Other(_)) => {}
            }
            if needs_ticket {
                refused += 1;
                // Fetched early, while the old one still worked: nothing to wait for.
                let mut fresh = self.grant.token != grant.token;
                if !fresh {
                    let asked = (self.refresh)();
                    match self.meanwhile(asked).await {
                        None => return EndReason::Closed,
                        Some(Ok(next)) => (self.grant, fresh) = (next, true),
                        // No ticket now: asked for again after the pause, as long as the call runs.
                        Some(Err(_)) => {}
                    }
                }
                if fresh && refused == 1 {
                    continue;
                }
            }
            attempt += 1;
            if self.meanwhile(sleep(self.policy.connection.pause(attempt))).await.is_none() {
                return EndReason::Closed;
            }
        }
    }

    /// Does `work` while the sound goes on coming in; `None` once the app stopped it.
    async fn meanwhile<T>(&mut self, work: impl Future<Output = T>) -> Option<T> {
        tokio::pin!(work);
        loop {
            tokio::select! {
                biased;
                _ = self.stop.changed() => return None,
                done = &mut work => return Some(done),
                piece = self.pieces.recv() => self.take_in(piece?),
            }
        }
    }

    fn take_in(&mut self, piece: Piece) {
        let side = piece.channel.index();
        self.last[side] = Instant::now();
        self.lines[side].push(&piece);
        let thrown = self.lines[side].trim();
        {
            let mut counts = self.counts.lock().unwrap_or_else(|p| p.into_inner());
            counts.thrown[side] += thrown;
            counts.missed[side] = self.lines[side].missed_ms();
        }
        if thrown > 0 && !self.paused {
            self.paused = true;
            (self.on_event)(SoundEvent::Paused);
        }
    }

    /// Whether a side has been quiet for long enough that its next message goes as it is.
    fn quiet(&self, side: usize) -> bool {
        self.last[side].elapsed() >= QUIET
    }

    /// The side whose message goes next: the oldest sound first.
    fn due(&self, all: bool) -> Option<usize> {
        let ready = [0, 1].into_iter().filter(|&side| self.lines[side].has_message(all || self.quiet(side)));
        ready.min_by_key(|&side| self.lines[side].oldest_ms())
    }

    /// When a side that waits for the rest of its message has been quiet for long enough.
    fn quiet_at(&self) -> Option<Instant> {
        [0, 1].into_iter().filter(|&side| self.lines[side].oldest_ms().is_some()).map(|side| self.last[side] + QUIET).min()
    }

    /// The next message of `side`.
    fn next(&mut self, side: usize, all: bool) -> Option<Message> {
        let flush = all || self.quiet(side);
        let Ready { bytes, start_ms, end_ms } = self.lines[side].take(flush)?;
        self.counts.lock().unwrap_or_else(|p| p.into_inner()).sent[side] += end_ms - start_ms;
        if self.paused && self.lines.iter().all(|line| line.waiting_ms() < CAUGHT_UP_MS) {
            self.paused = false;
            (self.on_event)(SoundEvent::Back);
        }
        Some(Message::Binary(bytes.as_ref().to_vec().into()))
    }

    /// One connection. Its writing has a task of its own: a relay that reads slowly holds up that one, while this one
    /// goes on taking in sound and throws away what gets too old.
    async fn serve(&mut self, socket: Socket) -> Served {
        let (sink, mut stream) = socket.split();
        let (out, messages) = mpsc::channel(1);
        let writer = tokio::spawn(write(sink, messages));
        let served = self.exchange(&mut stream, &out).await;
        if matches!(served, Served::Stopped) {
            let _ = tokio::time::timeout(GOODBYE, async {
                self.last_words(&out).await;
                drop(out);
                // Until the relay has the goodbye too, or its answer comes.
                while let Some(Ok(_)) = stream.next().await {}
            })
            .await;
        }
        writer.abort();
        served
    }

    async fn exchange(&mut self, stream: &mut (impl StreamExt<Item = Result<Message, tokio_tungstenite::tungstenite::Error>> + Unpin), out: &mpsc::Sender<Message>) -> Served {
        let opened = Instant::now();
        let (mut ready, mut seen) = (false, opened);
        let mut ping = tokio::time::interval_at(opened + self.policy.ping_every, self.policy.ping_every);
        ping.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
        let mut ticket_at = opened + self.ticket_in();
        let mut ticket = None;
        loop {
            let lost = Served::Lost { code: None, was_ready: ready };
            let due = if ready { self.due(false) } else { None };
            let quiet_at = if ready && due.is_none() { self.quiet_at() } else { None };
            // A relay that never says `ready` is no better than one that never answers.
            let dead_at = if ready { seen + self.policy.lost_after } else { opened + self.policy.connection.connect_within };
            tokio::select! {
                biased;
                _ = self.stop.changed() => return Served::Stopped,
                frame = stream.next() => {
                    seen = Instant::now();
                    match frame {
                        Some(Ok(Message::Text(text))) => ready |= serde_json::from_str::<Kind>(&text).is_ok_and(|message| message.kind == "ready"),
                        Some(Ok(Message::Close(frame))) => return Served::Lost { code: frame.map(|f| f.code.into()), was_ready: ready },
                        Some(Ok(_)) => {}
                        Some(Err(_)) | None => return lost,
                    }
                }
                () = sleep_until(dead_at) => return lost,
                _ = ping.tick() => {
                    // Not while a message still waits to be written: that relay is slow or gone, and `dead_at` decides.
                    let _ = out.try_send(Message::Ping(Vec::new().into()));
                }
                piece = self.pieces.recv() => match piece {
                    Some(piece) => self.take_in(piece),
                    None => return Served::Stopped,
                },
                () = sleep_until(ticket_at), if ticket.is_none() => ticket = Some((self.refresh)()),
                fetched = async { ticket.as_mut().expect("asked for above").await }, if ticket.is_some() => {
                    ticket = None;
                    ticket_at = match fetched {
                        Ok(next) => {
                            self.grant = next;
                            Instant::now() + self.ticket_in()
                        }
                        Err(_) => Instant::now() + self.policy.connection.refresh_retry,
                    };
                }
                slot = out.reserve(), if due.is_some() => {
                    let Ok(slot) = slot else { return lost };
                    if let Some(message) = due.and_then(|side| self.next(side, false)) {
                        slot.send(message);
                    }
                }
                () = async { sleep_until(quiet_at.expect("set")).await }, if quiet_at.is_some() => {}
            }
        }
    }

    /// How long until a new ticket is fetched; never at once again, however short the server makes them.
    fn ticket_in(&self) -> Duration {
        let policy = &self.policy.connection;
        policy.refresh_in(self.grant.expires_at, Utc::now()).max(policy.refresh_retry)
    }

    /// The call is over: everything that was handed over still goes, then the goodbye.
    async fn last_words(&mut self, out: &mpsc::Sender<Message>) {
        self.pieces.close();
        while let Ok(piece) = self.pieces.try_recv() {
            self.take_in(piece);
        }
        while let Some(side) = self.due(true) {
            if let Some(message) = self.next(side, true)
                && out.send(message).await.is_err()
            {
                return;
            }
        }
        let _ = out.send(Message::Close(Some(CloseFrame { code: CloseCode::Normal, reason: "".into() }))).await;
    }
}

async fn write(mut sink: SplitSink<Socket, Message>, mut messages: mpsc::Receiver<Message>) {
    while let Some(message) = messages.recv().await {
        if sink.send(message).await.is_err() {
            return;
        }
    }
}
