//! The sound of a call on its way to the relay: one task, one connection for both sides, opened as the Call
//! Assistant's is (`assist::client`: the ticket with the connection, the relay's pinned key).
//!
//! - It fetches its tickets itself: the first one, a new one before the old one ends, one whenever the relay wants another,
//!   and one when something else has to stand in it ([`Sender::wants_another`]). When the server says no, it is over; only a
//!   no to the last kind leaves the ticket that is still good.
//! - Nothing goes out before the relay's `ready`. Then a message for each 100 ms of a side, the oldest sound first.
//! - The same connection carries text both ways ([`Talk`]). Sound and text take turns, so neither waits for more than one
//!   message of the other. Of the whole call for a web page one part is on its way at a time ([`Next::Part`]): the next one
//!   goes when the relay has read it, so a slow line never fills with parts while sound waits behind them. Only the first one
//!   takes its turn as a text ([`Next::FirstPart`]): what is said after it must not come before it.
//! - While the relay is away or too slow, the last 5 seconds of each side wait and the oldest go. The person is told once
//!   ([`SoundEvent::Paused`]), and once more when the checks caught up ([`SoundEvent::Back`]). It comes back by itself for
//!   as long as the call runs.
//! - A connection can die without a word (another network, sleep): a ping every 5 seconds, and 12 seconds without any
//!   sign of the relay end it. The ping goes before whatever waits, so a line that is always busy is never taken for dead.
//!
//! The recorder only ever puts a piece into a queue of fixed length, without waiting. Everything that can take time is
//! here. No sound, no word and no address is ever logged.

use std::future::Future;
use std::sync::{Arc, Mutex};
use std::time::Duration;

use chrono::Utc;
use futures_util::future::BoxFuture;
use futures_util::stream::SplitSink;
use futures_util::{SinkExt, StreamExt};
use madad_sound::{Format, Side};
use serde::Deserialize;
use tokio::sync::{Notify, mpsc, watch};
use tokio::time::{Instant, sleep, sleep_until};
use tokio_tungstenite::tungstenite::Message;
use tokio_tungstenite::tungstenite::protocol::CloseFrame;
use tokio_tungstenite::tungstenite::protocol::frame::coding::CloseCode;

pub use madad_record::way::{Next, Sound};

use super::line::{Line, Ready};
use crate::assist::client::{self, AfterClose, ConnectError, EndReason, Ended, RelayGrant, Socket, after_close};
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
/// How often a call that the server doesn't know yet is looked at again. That asks nobody but this app.
const NOT_YET: Duration = Duration::from_secs(1);

/// Why there is no ticket.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NoTicket {
    /// The server doesn't know the call yet, so it was not asked.
    NotYet,
    /// Not now: asked for again after a pause, for as long as the call runs.
    Later,
    /// The server says no: this call has no checks.
    Never,
    /// The language of the call is not open. Asked for again as soon as something else has to stand in the ticket
    /// ([`Sender::wants_another`]), and now and then, because it may be opened meanwhile.
    NotOpen,
    /// The same while nobody knows the language: it can still turn out to be an open one.
    NotKnown,
}

/// Fetches a ticket for this call.
pub type Tickets = Arc<dyn Fn() -> BoxFuture<'static, Result<RelayGrant, NoTicket>> + Send + Sync>;

/// The text beside the sound, both ways. Everything here is called in the sender's task and must not wait.
pub trait Talk: Send + Sync {
    fn sound(&self) -> Sound;
    fn next(&self) -> Next;
    /// Takes the text that [`Self::next`] spoke of.
    fn take(&self) -> Option<String>;
    /// When it is the turn of a text and there is a message with sound of an older line instead: that one (`madad::piece`).
    fn piece(&self) -> Option<madad_sound::Sound> {
        None
    }
    /// Told whenever one of the three above can have another answer.
    fn news(&self) -> &Notify;
    /// The relay's `ready`: a connection is open. What has to go first is there when this returns.
    fn ready(&self, message: &str);
    /// Everything else that the relay says.
    fn heard(&self, message: &str);
    /// A newer ticket is there, and the relay is still connected with the old one.
    fn ticket(&self, token: &str);
    /// The connection is over. What still waits here was for that one.
    fn lost(&self);
}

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
    /// How long the last sound and the goodbye may take once the call is over.
    pub goodbye: Duration,
    /// How long after [`NoTicket::NotOpen`] the server is asked again when nothing changed in the call.
    pub open_again: Duration,
    /// A relay that has started again takes the money of a ticket for what is left, though some of it was spent since. So it gets a new one
    /// when the ticket is older than this.
    pub anew_after: Duration,
}

impl Default for Policy {
    fn default() -> Self {
        let backoff = [250, 500, 1_000, 2_000, 4_000, 8_000, 15_000, 30_000].into_iter().map(Duration::from_millis).collect();
        Self {
            connection: client::Policy { backoff, ..client::Policy::default() },
            format: Format::Opus,
            ping_every: Duration::from_secs(5),
            lost_after: Duration::from_secs(12),
            goodbye: Duration::from_secs(1),
            open_again: Duration::from_secs(600),
            anew_after: Duration::from_secs(60),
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

/// Whether the app ended it, and how.
#[derive(Clone, Copy, PartialEq, Eq)]
enum End {
    NotYet,
    /// What waits goes first.
    AfterTheRest,
    /// What waits is thrown away.
    AtOnce,
}

/// The app's side of it. Dropping it ends the task.
pub struct Sender {
    pieces: CheckSink,
    stop: watch::Sender<End>,
    /// How often something else had to stand in the ticket.
    wanted: watch::Sender<u64>,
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

    /// Something else has to stand in the ticket from now on: the next one is fetched at once, for the connection that is
    /// open. One that was asked for before this does not count.
    pub fn wants_another(&self) {
        self.wanted.send_modify(|times| *times += 1);
    }

    /// Sends what is still here and closes the connection (1000: the call is over).
    pub fn stop(&self) {
        self.stop.send_if_modified(|end| {
            let first = *end == End::NotYet;
            if first {
                *end = End::AfterTheRest;
            }
            first
        });
    }

    /// Closes it at once: from here on nothing goes but the goodbye.
    pub fn leave(&self) {
        self.stop.send_replace(End::AtOnce);
    }
}

/// Starts it, within the async runtime.
pub fn spawn(tickets: Tickets, talk: Arc<dyn Talk>, policy: Policy, on_event: OnEvent) -> Sender {
    let (pieces, waiting) = mpsc::channel(QUEUE);
    let (stop, stopped) = watch::channel(End::NotYet);
    let (wanted, wants) = watch::channel(0);
    let counts = Arc::new(Mutex::new(Counts::default()));
    let lines = [Line::new(Side::Me, policy.format), Line::new(Side::Them, policy.format)];
    let last = [Instant::now(); 2];
    let task = Task { grant: None, asked_at: last[0], has_started_again: false, wanted: wants, has: 0, tickets, talk, policy, pieces: waiting, stop: stopped, on_event, counts: counts.clone(), lines, last, paused: false, ready: false, text_went: false, pings: 0, part: None };
    tokio::spawn(task.run());
    Sender { pieces, stop, wanted, counts }
}

struct Task {
    /// The newest ticket, and when it was asked for.
    grant: Option<RelayGrant>,
    asked_at: Instant,
    /// The relay has started again since then, and takes all that this ticket names for unspent. So a newer one is asked for until it comes.
    has_started_again: bool,
    /// [`Sender::wants_another`], and how often it had been said when the newest ticket was asked for.
    wanted: watch::Receiver<u64>,
    has: u64,
    tickets: Tickets,
    talk: Arc<dyn Talk>,
    policy: Policy,
    pieces: mpsc::Receiver<Piece>,
    stop: watch::Receiver<End>,
    on_event: OnEvent,
    counts: Arc<Mutex<Counts>>,
    lines: [Line; 2],
    /// When each side's last piece came.
    last: [Instant; 2],
    /// The person was told that the checks are paused.
    paused: bool,
    /// The relay said `ready` on this connection.
    ready: bool,
    /// The last message was a text: sound goes next.
    text_went: bool,
    /// The number of the last ping. The relay's answer to one says that it has read everything before it.
    pings: u64,
    /// The ping behind the part of the whole call that is on its way ([`Next::Part`]).
    part: Option<u64>,
}

/// How a connection ended.
enum Served {
    /// By the app.
    Stopped,
    Lost { code: Option<u16> },
    /// The server gives this call no other ticket.
    Refused,
    /// Its language is not open any more: the ticket that is there is not used up either.
    NotOpen,
}

/// All that is read of the relay's messages here: what kind it is.
#[derive(Deserialize)]
struct Kind {
    #[serde(rename = "type")]
    kind: String,
    /// In `ready`: whether the relay still knows this call from the connection before.
    resumed: Option<bool>,
}

impl Task {
    async fn run(mut self) {
        let reason = self.carry().await;
        let by_app = self.stop.has_changed().is_err() || *self.stop.borrow() != End::NotYet;
        if !by_app && !self.paused {
            (self.on_event)(SoundEvent::Paused);
        }
        (self.on_event)(SoundEvent::Ended(reason));
    }

    async fn carry(&mut self) -> EndReason {
        // Tries in a row without a `ready`, and tickets refused in a row.
        let (mut attempt, mut refused) = (0, 0);
        loop {
            let (mut needs_ticket, mut fresh) = (self.grant.is_none(), false);
            if let Some(grant) = self.grant.clone() {
                let limit = self.policy.connection.connect_limit(attempt);
                let Some(opened) = self.meanwhile(client::connect_within(&grant, limit)).await else { return EndReason::Closed };
                match opened {
                    Ok(socket) => {
                        self.ready = false;
                        let served = self.serve(socket).await;
                        self.talk.lost();
                        if self.ready {
                            (attempt, refused) = (0, 0);
                        }
                        match served {
                            Served::Stopped => return EndReason::Closed,
                            Served::Refused => return no_checks(),
                            Served::NotOpen => {
                                if self.may_be_open().await.is_none() {
                                    return EndReason::Closed;
                                }
                                continue;
                            }
                            Served::Lost { code: Some(CALL_OVER) } => return EndReason::GaveUp("The relay has ended this call.".into()),
                            Served::Lost { code } => match after_close(code) {
                                AfterClose::End(Ended::Closed) => return EndReason::Closed,
                                AfterClose::End(Ended::Replaced) => return EndReason::Replaced,
                                AfterClose::End(Ended::WrongSession) => return EndReason::WrongSession,
                                AfterClose::RefreshThenReconnect => needs_ticket = true,
                                AfterClose::Reconnect => {}
                            },
                        }
                    }
                    Err(ConnectError::WrongSession) => return EndReason::WrongSession,
                    Err(ConnectError::Insecure) => return EndReason::Insecure,
                    Err(ConnectError::BadUrl(why)) => return EndReason::GaveUp(why),
                    Err(ConnectError::TokenRefused) => needs_ticket = true,
                    Err(ConnectError::Other(_)) => {}
                }
                // Fetched early, while the old one still worked: nothing to wait for.
                fresh = needs_ticket && self.grant.as_ref().is_some_and(|newest| newest.token != grant.token);
            }
            if needs_ticket && !fresh {
                let (is_first, wanted, asked_at) = (self.grant.is_none(), *self.wanted.borrow(), Instant::now());
                let asked = (self.tickets)();
                match self.meanwhile(asked).await {
                    None => return EndReason::Closed,
                    Some(Ok(next)) => {
                        (self.grant, self.has, self.asked_at, fresh) = (Some(next), wanted, asked_at, true);
                        self.has_started_again = false;
                        if is_first {
                            continue;
                        }
                    }
                    Some(Err(NoTicket::Never)) => return no_checks(),
                    Some(Err(NoTicket::NotOpen | NoTicket::NotKnown)) => {
                        self.has = wanted;
                        if self.may_be_open().await.is_none() {
                            return EndReason::Closed;
                        }
                        continue;
                    }
                    Some(Err(NoTicket::NotYet)) => {
                        if self.meanwhile(sleep(NOT_YET)).await.is_none() {
                            return EndReason::Closed;
                        }
                        continue;
                    }
                    // Asked for again after the pause, as long as the call runs.
                    Some(Err(NoTicket::Later)) => {}
                }
            }
            if fresh {
                refused += 1;
                if refused == 1 {
                    continue;
                }
            }
            attempt += 1;
            if self.meanwhile(sleep(self.policy.connection.pause(attempt))).await.is_none() {
                return EndReason::Closed;
            }
        }
    }

    /// The language of the call is not open. Waits until something else has to stand in the ticket than in the one that was
    /// refused, or it may have been opened, and forgets the ticket that is there; `None` once the app stopped it. What was said
    /// until then was in a closed language: the relay never gets that sound, not even its last seconds.
    async fn may_be_open(&mut self) -> Option<()> {
        self.grant = None;
        let (mut wanted, refused, again) = (self.wanted.clone(), self.has, self.policy.open_again);
        let waited = self.meanwhile(async move { drop(tokio::time::timeout(again, wanted.wait_for(|now| *now != refused)).await) }).await;
        self.lines.iter_mut().for_each(Line::forget);
        waited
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

    /// What may happen to the sound now. What nobody may have is gone when this returns.
    fn sound(&mut self) -> Sound {
        let sound = self.talk.sound();
        if sound == Sound::Unwanted {
            self.lines.iter_mut().for_each(Line::forget);
        }
        sound
    }

    fn take_in(&mut self, piece: Piece) {
        let side = piece.channel.index();
        if self.sound() == Sound::Unwanted {
            return;
        }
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

    /// What goes next, if anything can: `Some(None)` a text, `Some(Some(side))` the sound of a side. `all`: nothing more
    /// comes, so a message need not be full.
    fn turn(&mut self, all: bool) -> Option<Option<usize>> {
        if !self.ready {
            return None;
        }
        let (sound, text) = (self.sound(), self.talk.next());
        let due = if sound == Sound::Goes { self.due(all || text == Next::AfterSound) } else { None };
        match (text, due) {
            (Next::Nothing, None) => None,
            // The one before it is not read yet, or the call is over and its pages with it.
            (Next::Part, None) if all || self.part.is_some() => None,
            (Next::Text | Next::FirstPart, Some(_)) if !self.text_went => Some(None),
            (_, None) => Some(None),
            (_, due) => Some(due),
        }
    }

    /// The message of the turn, which [`Self::turn`] gave.
    fn message(&mut self, turn: Option<usize>, all: bool) -> Option<Message> {
        self.text_went = turn.is_none();
        if turn.is_none() && matches!(self.talk.next(), Next::FirstPart | Next::Part) {
            self.part = Some(self.pings + 1);
        }
        match turn {
            Some(side) => self.of_side(side, all || self.talk.next() == Next::AfterSound),
            None => match self.talk.piece() {
                Some(sound) => Some(Message::Binary(sound.as_ref().to_vec().into())),
                None => self.talk.take().map(|text| Message::Text(text.into())),
            },
        }
    }

    /// The next message of `side`.
    fn of_side(&mut self, side: usize, all: bool) -> Option<Message> {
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
        self.part = None;
        let (sink, mut stream) = socket.split();
        let (out, messages) = mpsc::channel(1);
        let writer = tokio::spawn(write(sink, messages));
        let served = self.exchange(&mut stream, &out).await;
        // Over for good: a relay that only loses the connection would keep the sound for an app that may come back.
        if !matches!(served, Served::Lost { .. }) {
            let rest = matches!(served, Served::Stopped) && *self.stop.borrow() != End::AtOnce;
            let _ = tokio::time::timeout(self.policy.goodbye, async {
                if rest {
                    self.last_words(&out).await;
                }
                let _ = out.send(Message::Close(Some(CloseFrame { code: CloseCode::Normal, reason: "".into() }))).await;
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
        const LOST: Served = Served::Lost { code: None };
        let opened = Instant::now();
        let mut seen = opened;
        let mut ping = tokio::time::interval_at(opened + self.policy.ping_every, self.policy.ping_every);
        ping.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
        // When the ticket has to be a newer one, and when the next is asked for: earlier when something else has to stand in it.
        let mut renew_at = opened + self.ticket_in();
        let mut ticket_at = renew_at;
        let (mut ticket, mut ping_due) = (None, false);
        let talk = self.talk.clone();
        loop {
            let turn = self.turn(false);
            let quiet_at = if self.ready && turn.is_none() && self.sound() == Sound::Goes { self.quiet_at() } else { None };
            // A relay that never says `ready` is no better than one that never answers.
            let dead_at = if self.ready { seen + self.policy.lost_after } else { opened + self.policy.connection.connect_within };
            tokio::select! {
                biased;
                _ = self.stop.changed() => return Served::Stopped,
                frame = stream.next() => {
                    seen = Instant::now();
                    match frame {
                        Some(Ok(Message::Text(text))) => {
                            if self.ready {
                                talk.heard(&text);
                            } else if let Ok(Kind { kind, resumed }) = serde_json::from_str(&text)
                                && kind == "ready"
                            {
                                (self.ready, self.text_went) = (true, false);
                                talk.ready(&text);
                                self.has_started_again |= resumed == Some(false) && self.asked_at.elapsed() > self.policy.anew_after;
                                if self.is_outdated() || self.has_started_again {
                                    ticket_at = Instant::now();
                                }
                            }
                        }
                        Some(Ok(Message::Close(frame))) => return Served::Lost { code: frame.map(|f| f.code.into()) },
                        Some(Ok(Message::Pong(answer))) => {
                            let read = <[u8; 8]>::try_from(&answer[..]).map_or(0, u64::from_be_bytes);
                            self.part = self.part.filter(|ping| *ping > read);
                        }
                        Some(Ok(_)) => {}
                        Some(Err(_)) | None => return LOST,
                    }
                }
                () = sleep_until(dead_at) => return LOST,
                _ = ping.tick(), if !ping_due => ping_due = true,
                piece = self.pieces.recv() => match piece {
                    Some(piece) => self.take_in(piece),
                    None => return Served::Stopped,
                },
                Ok(()) = self.wanted.changed(), if self.ready => {
                    if self.is_outdated() {
                        ticket_at = Instant::now();
                    }
                }
                () = sleep_until(ticket_at), if ticket.is_none() => {
                    let wanted = *self.wanted.borrow();
                    ticket = Some(((self.tickets)(), wanted, Instant::now()));
                }
                (fetched, wanted, asked_at) = async {
                    let (asked, wanted, asked_at) = ticket.as_mut().expect("asked for above");
                    (asked.await, *wanted, *asked_at)
                }, if ticket.is_some() => {
                    ticket = None;
                    let now = Instant::now();
                    ticket_at = match fetched {
                        Ok(next) => {
                            talk.ticket(&next.token);
                            (self.grant, self.has, self.asked_at, self.has_started_again) = (Some(next), wanted, asked_at, false);
                            renew_at = now + self.ticket_in();
                            // One that was asked for too early is no loss: the relay takes the newest.
                            if self.is_outdated() { now } else { renew_at }
                        }
                        // Something else again was wanted meanwhile: that is a new question.
                        Err(NoTicket::Never) if now < renew_at && wanted != *self.wanted.borrow() => now,
                        // The ticket that is there is still good, and before its end it is asked for once more. After a relay has started
                        // again it is not: it would bring money a second time that is spent.
                        Err(NoTicket::Never) if now < renew_at && !self.has_started_again => renew_at,
                        Err(NoTicket::Never) => return Served::Refused,
                        // Not one word more of it goes to the relay.
                        Err(NoTicket::NotOpen | NoTicket::NotKnown) => {
                            self.has = wanted;
                            return Served::NotOpen;
                        }
                        Err(NoTicket::NotYet | NoTicket::Later) => now + self.policy.connection.refresh_retry,
                    };
                }
                slot = out.reserve(), if ping_due || turn.is_some() => {
                    let Ok(slot) = slot else { return LOST };
                    if ping_due {
                        ping_due = false;
                        self.pings += 1;
                        slot.send(Message::Ping(self.pings.to_be_bytes().to_vec().into()));
                    } else if let Some(message) = turn.and_then(|turn| self.message(turn, false)) {
                        slot.send(message);
                        // Its answer says that the part before it was read.
                        ping_due = self.part.is_some_and(|ping| ping > self.pings);
                    }
                }
                () = talk.news().notified() => {}
                () = async { sleep_until(quiet_at.expect("set")).await }, if quiet_at.is_some() => {}
            }
        }
    }

    /// Something else has to stand in the ticket than in the newest one.
    fn is_outdated(&self) -> bool {
        self.has != *self.wanted.borrow()
    }

    /// How long until a new ticket is fetched; never at once again, however short the server makes them.
    fn ticket_in(&self) -> Duration {
        let policy = &self.policy.connection;
        let left = self.grant.as_ref().map_or(Duration::ZERO, |grant| policy.refresh_in(grant.expires_at, Utc::now()));
        left.max(policy.refresh_retry)
    }

    /// The call is over: everything that was handed over still goes, sound and text.
    async fn last_words(&mut self, out: &mpsc::Sender<Message>) {
        self.pieces.close();
        while let Ok(piece) = self.pieces.try_recv() {
            self.take_in(piece);
        }
        while let Some(turn) = self.turn(true) {
            if let Some(message) = self.message(turn, true)
                && out.send(message).await.is_err()
            {
                return;
            }
        }
    }
}

fn no_checks() -> EndReason {
    EndReason::GaveUp("The server gives this call no checks.".into())
}

async fn write(mut sink: SplitSink<Socket, Message>, mut messages: mpsc::Receiver<Message>) {
    while let Some(message) = messages.recv().await {
        if sink.send(message).await.is_err() {
            return;
        }
    }
}
