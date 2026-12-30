//! One captioned call: a task that alone holds its sound, its lines and the clips that are being heard, outlives a lost
//! connection for a while, and talks to the recording app that is connected.

use std::collections::VecDeque;
use std::future::Future;
use std::ops::ControlFlow;
use std::pin::Pin;
use std::sync::Arc;
use std::sync::atomic::Ordering;
use std::time::Duration;

use futures_util::StreamExt;
use futures_util::stream::{AbortHandle, FuturesUnordered, abortable};
use madad_core::names::NameIn;
use madad_record::input::Name;
use madad_record::keeper::state_of_line;
use madad_record::output::Translate;
use madad_record::record;
use madad_sound::{Clip, Format, Side, Sound, frame};
use madad_translate::LINES_BEFORE;
use madad_translate::every_line::{EVERY_LINE_BEFORE, is_off_style};
use serde::Deserialize;
use serde_json::{Value, json};
use tokio::sync::mpsc;
use tokio::time::{Instant, sleep_until, timeout_at};

use super::again::{self, AROUND_MS, Again, COPIES, Cut, Of, Open};
use super::agreed::CallAgreed;
use super::answers::CallAnswers;
use super::calls::{Place, Refused};
use super::compare::is_of;
use super::early::{Part, Pausing};
use super::every_line::EVERY_LINE;
use super::ears::{AFTER_MS, Ask, BEFORE_MS, Early, Listening, Names};
use super::file::CallFile;
use super::limits::{Bucket, ClipFor, Cutting, Full, Hold, Meter, Stretch};
use super::lines::{
    Answer, Checks, Heard, Line, Lines, NotHere, Recording, Reply, SecondEar, Sent, Start, State,
    Unread, read,
};
use super::marks::{self, Doubted, InDoubt, Tapped, WordMarks};
use super::named::{self, Named};
use super::piece::{OldLine, OlderLines, Took};
use super::ring::{CallSound, NotKept, Span};
use super::ticket::{CallClaims, Right};
use super::translate::{Done, TRANSLATION, Translations};
use super::viewers::{Asked, Viewer, Viewers};
use super::wire::{Frame, Lost, Wire};
use crate::auth::LEEWAY_SECS;
use crate::checks::pack::{self, Brought, Whose};
use crate::checks::run::{CallChecks, Say};
use crate::checks::used::NO_MORE_ANSWERS;
use crate::config::{CallsConfig, RelayConfig};
use crate::session::close;
use crate::time::unix_now;

/// What the user reads when a call loses its checks.
pub(super) const PAUSED: &str = "Checks are paused. Captions continue.";
/// The same when the money for them is gone.
const NO_MONEY: &str = "The checks for this call are used up. Captions continue.";
/// The same when the first translator's money is gone, and the second one goes on alone, or the translation of the captions.
const SECOND_TRANSLATOR: &str = "The best translator is used up for this call. Translation goes on with a simpler one.";
const FIRST_TRANSLATOR: &str = "The best translator is there again.";
/// And what they read when a call has listened again as often as it may.
const NO_MORE_TRIES: &str =
    "Listening again is used up for this call. Captions and checks continue.";
/// How often a call looks at its clock: old sound, pings, the server's switch.
const TICK: Duration = Duration::from_secs(1);
/// The number of the green card, "Both said yes".
const BOTH_YES: u8 = 9;
/// Why a call ends when the relay does, and how long that waits for an agreement to be saved.
const RESTART: &str = "service_restart";
const SAVED_WITHIN: Duration = Duration::from_secs(3);
/// Reading a message costs about this many bytes more than it is long.
const MESSAGE_COST: usize = 100;
/// The least a piece of sound counts for: keeping a very small one costs memory too.
const LEAST_PIECE: usize = 300;
/// So much of its lines a call keeps however full the relay is: the last 20 minutes and more.
pub(crate) const FEW_LINES: usize = 1_000_000;
/// How far ahead of the recording a piece may start. A wrong number further on would push all sound out of the ring.
const AHEAD_MS: u64 = 10_000;
/// The app says with this code that the call is over (RFC 6455, section 7.4.1). Every other end is a break.
const DONE: u16 = 1000;
/// The bytes of a piece before its packets.
pub(super) const PIECE_HEAD: usize = 10;
/// Lines of one call that are heard at the same time, and lines that wait for it.
const AT_ONCE: usize = 3;
const MAX_WAITING: usize = 20;
/// The sound of a line comes before its last word. When it does not, the line is heard as it is after this long.
const SOUND_WAIT: Duration = Duration::from_secs(1);
/// The last packet does not hold its own last few milliseconds: they come with the next one.
const PACKET_MS: u64 = 20;
/// How long an engine may take. After that the app has ended the wait itself.
const EAR_WAIT: Duration = Duration::from_secs(6);
/// How long the lines that are ready wait, all together, for their turn to be cut. The call does nothing else meanwhile.
const CUT_WAIT: Duration = Duration::from_millis(500);
/// The longest line that is heard: one of at most 18 seconds, and the sound around it that a second engine gets. No clip is
/// longer than this and what a listen again has around it.
pub(super) const MAX_CLIP_MS: u64 = 20_000;
/// Bytes of one millisecond of a clip.
const CLIP_BYTES_PER_MS: u64 = 32;
/// What a second engine gets around a line, and that the clip is there once.
const ONCE: (u64, u64) = (BEFORE_MS, 1);
/// Milliseconds of sound one call may cut in a second, and at once: people who talk take turns.
const CUT_MS_PER_SECOND: u32 = 1_500;
const CUT_MS_AT_ONCE: u32 = 90_000;
/// The memory a job takes for each of its bytes, at most (how many words and facts it may have is limited).
const JOB_COST: usize = 4;
/// The same for the names of a call: each is kept with its sounds and its letters, and once more for the engines.
const NAMES_COST: usize = 8;
/// How many records one connection may name. An app needs a new one after a fault of its own, which is rare.
const MAX_NAMES: usize = 20;
/// A frame that is none, and an app that keeps to no limit (RFC 6455, section 7.4.1).
const PROTOCOL_ERROR: u16 = 1002;
const TOO_MUCH: u16 = 1008;
/// Before the app has said anything of a record, no sound of it is taken.
const UNSAID: State = State {
    recording: Recording::Still,
    checks: Checks::Paused,
    captions: true,
};

/// An order from the list of calls.
pub(super) enum Control {
    /// The app is connected, with this ticket.
    Attach(Box<(CallClaims, Wire)>),
    /// The server took a right away: these are left.
    Rights(Box<CallClaims>),
    /// The person's file was deleted or taken away: the call goes on without it.
    NoFile,
    /// A web page wants to follow this call.
    View(Box<Viewer>),
    /// The server says that this call must stop.
    Stop,
    /// Another call of the same person takes the place.
    End,
    /// The relay stops.
    Shutdown,
}

/// Why the checks of this call pause.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum Why {
    TooMuchSound,
    CallFull,
    RelayFull,
    /// What the ticket gave is spent ([`super::money`]).
    NoMoney,
    /// It has had as much heard again as one call may. Nothing brings more.
    NoClips,
    /// Every engine was switched off ([`super::room`]).
    NoEngine,
}

impl Why {
    fn code(self) -> &'static str {
        match self {
            Why::TooMuchSound => "too_much_sound",
            Why::CallFull => "call_full",
            Why::RelayFull => "relay_full",
            Why::NoMoney => "no_money",
            Why::NoClips => "no_clips",
            Why::NoEngine => "no_engine",
        }
    }
}

/// A line to hear again that waits for its sound or for its turn.
struct Waiting {
    asked: SecondEar,
    ready_at_ms: u64,
    give_up: Instant,
    /// What was heard of its beginning, for the case that nobody hears all of it.
    part: Option<Part>,
    /// Counts the job's own bytes.
    held: Hold,
}

/// A line that an engine hears.
struct BeingHeard {
    line_id: String,
    /// Our user said it, and nothing in it can hurt: it needs a right of its own.
    is_spare: bool,
    end: AbortHandle,
}

/// Why a line is not heard again.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
enum NoClip {
    /// Too many lines of this call wait already.
    Row,
    /// The memory for this call or for all calls is full.
    Memory,
    /// The call has had its seconds of clips.
    Spent,
    /// Little of its money or of its seconds is left, and no fact stands in the line.
    Saving,
    /// Too many clips were being cut.
    Turn,
    /// The cut broke.
    Broke,
    /// The line is longer than any line can be.
    TooLong,
    /// Nothing in this line of our user can hurt, and the ticket does not allow such ones.
    NotAllowed,
    /// Its sound is not there, and why not.
    Sound(&'static str),
}

impl NoClip {
    /// What the app hears: what is the relay's own business is one word.
    fn code(self) -> &'static str {
        match self {
            NoClip::Sound(code) => code,
            NoClip::TooLong => "too_long",
            NoClip::NotAllowed => "no_ear",
            NoClip::Saving => "saving",
            _ => "busy",
        }
    }
}

/// For the log: numbers only.
#[derive(Debug, Default)]
struct Counts {
    records: u64,
    pieces: u64,
    dropped: u64,
    /// Of those: pieces that said they start far ahead of the recording.
    ahead: u64,
    results: u64,
    pauses: u64,
    /// Lines without a clip, by the reason.
    no_row: u64,
    no_memory: u64,
    spent: u64,
    saving: u64,
    no_turn: u64,
    no_sound: u64,
    not_allowed: u64,
    /// Lines that a model translated, and those that got no translation.
    translated: u64,
    not_translated: u64,
    /// The same for the model that translates every line.
    every_line: u64,
    no_every_line: u64,
    /// Of the first ones: how many have a word of one region or a familiar "you".
    off_style: u64,
    /// Older lines whose sound was handed over, and pieces of sound that came for no job.
    older: u64,
    unasked: u64,
    /// How often its oldest lines went from the memory of the checks.
    forgot: u64,
}

/// One line with an engine: what came next, and the rest that is still to come.
struct Said {
    line_id: String,
    /// Nothing: no more answers.
    answer: Option<Answer>,
    /// It is the first one, which gives the line's place free.
    first: bool,
    rest: Listening,
    until: Instant,
}

type Next = Pin<Box<dyn Future<Output = Said> + Send>>;

/// Waits for the next answer.
/// News about a fact, with the word that its app needs to know a mark of the ears ([`super::marks`]).
fn as_a_mark(mut answer: Answer) -> Answer {
    if let Some(news) = answer.data.as_object_mut() {
        news.insert("vote".to_owned(), json!(true));
    }
    answer
}

fn next_answer(line_id: String, first: bool, mut rest: Listening, until: Instant) -> Next {
    Box::pin(async move {
        let answer = timeout_at(until, rest.next()).await.ok().flatten();
        Said {
            line_id,
            answer,
            first,
            rest,
            until,
        }
    })
}

/// What Madad's rules read of a message about a line, where that is not what the app has sent.
#[derive(Default)]
struct WithoutMarks {
    /// For the deals: without the marks that this relay knows as its own.
    deals: Option<Vec<u8>>,
    /// For the checks and the sentences: without the marks from before it too. `None`: they read what the deals read.
    checks: Option<Vec<u8>>,
}

/// This message about a line without these facts and without the doubts that they lay on its translation, and with the state that the keeper
/// gives a line with the others.
fn without(said: &Value, kind: &str, gone: &[usize]) -> Option<Vec<u8>> {
    let mut said = said.clone();
    let line = said.get_mut("data")?.get_mut("line")?;
    let facts = line.get_mut("facts")?.as_array_mut()?;
    let ids: Vec<Value> = gone.iter().filter_map(|k| facts.get(*k)?.get("id").cloned()).collect();
    let mut places = 0..;
    facts.retain(|_| places.next().is_some_and(|k| !gone.contains(&k)));
    if let Some(doubts) = line.pointer_mut("/translation/doubt").and_then(Value::as_array_mut) {
        doubts.retain(|doubt| doubt.get("fact_id").is_none_or(|id| !ids.contains(id)));
    }
    if let Ok(read) = record::Line::deserialize(&*line)
        && read.state != record::State::Moving
    {
        line["state"] = json!(state_of_line(&read, kind != "line.final"));
    }
    serde_json::to_vec(&said).ok()
}

/// The sound of a line whose facts are listened to again.
enum LineSound {
    /// What it is cut for.
    NotCut(ClipFor),
    Cut(Arc<Cut>),
    /// It is gone, or there is no room for it.
    None,
}

#[allow(
    missing_debug_implementations,
    reason = "it holds sound, which is never printed"
)]
pub(super) struct Call {
    place: Place,
    orders: mpsc::UnboundedReceiver<Control>,
    config: Arc<RelayConfig>,
    claims: CallClaims,
    /// When the ticket ends. `None`: it has, and the call waits for a new one.
    ticket_until: Option<Instant>,
    started: Instant,
    wire: Option<Wire>,
    /// An app was connected before.
    met: bool,
    /// Since when no app is connected.
    left: Option<Instant>,
    /// The record that all of this belongs to, by the name the app gave it.
    record: Option<String>,
    /// How often this connection has named a record. 0: nobody knows yet what its sound belongs to.
    named: usize,
    /// The words that our user had heard again in this record, for the marks of the ears' vote.
    tapped: Tapped,
    /// The words that somebody doubts and that are no quiet mark, for what is sent.
    doubted: Doubted,
    /// What the app said last.
    state: State,
    /// Where the recording was when the app said so last. It is never further than that and the time since.
    recording: (u64, Instant),
    paused: Option<(Why, Instant)>,
    /// When the last sound of a recording that stands still goes.
    sound_until: Option<Instant>,
    held: Arc<Meter>,
    /// The lines that the checks keep.
    lines_held: Hold,
    sound: CallSound,
    lines: Lines,
    pausing: Pausing,
    /// The names an engine listens for, and where they are from.
    names: Arc<Names>,
    named_by: Named,
    /// The list the app has from this connection. `None`: none yet, and it may still have one of an earlier connection.
    names_told: Option<Arc<Names>>,
    /// The pack was read, or no file is open any more: a list is an answer then, also an empty one. Before that the app has its own
    /// names and those of an earlier connection, and hears nothing. Never true in a call that never had the right to the checks.
    names_known: bool,
    /// The person's file, and what is asked for it.
    file: CallFile<Brought>,
    /// What does not fit to what was agreed before.
    checks: CallChecks,
    /// What both sides agreed.
    agreed: CallAgreed,
    /// The answers to what our user asks.
    answers: CallAnswers,
    /// Lines that a model translates.
    translating: Translations,
    waiting: VecDeque<Waiting>,
    listening: FuturesUnordered<Next>,
    /// The line of each of these, and the way to end it.
    ends: Vec<BeingHeard>,
    /// Lines that wait for their first answer.
    at_work: usize,
    /// Facts that are listened to again.
    again: Again,
    /// The older line that the app hands over for that.
    older: OlderLines,
    /// The app knows that there is no money left for that.
    told_no_money: bool,
    /// There was an engine for this call.
    had_engine: bool,
    sides: [Bucket; 2],
    cutting: Cutting,
    /// A clip did not fit any more into what one call may have heard again.
    no_clips: bool,
    reading: Bucket,
    /// The app sent too much: nothing is read before this.
    read_after: Option<Instant>,
    tick_at: Instant,
    ping_at: Instant,
    last_heard: Instant,
    last_error: Option<Instant>,
    /// The app sent sound that its ticket does not allow, and heard so.
    told_not_allowed: bool,
    /// What this connection was told of the first translator: that it is used up, or that it is there again.
    told_translator: Option<bool>,
    /// The app has heard once in this call that it is used up.
    was_used_up: bool,
    viewers: Viewers,
    counts: Counts,
}

impl Call {
    pub(super) fn new(
        place: Place,
        claims: CallClaims,
        orders: mpsc::UnboundedReceiver<Control>,
    ) -> Self {
        let now = Instant::now();
        let config = place.calls.config();
        let limits = &config.calls;
        let held = Meter::for_call(limits.call_bytes, &place.calls.held);
        let lines_held = Hold::none(&Meter::for_call(limits.call_lines_bytes, &place.calls.held));
        let names = Arc::new(Names::none(&held));
        let side = || Bucket::new(limits.side_bytes_per_second, limits.side_burst_bytes, now);
        let whose = Whose {
            call: place.id.clone(),
            person: claims.sub.clone(),
            workspace: claims.ws.clone(),
        };
        let (kit, money) = (place.calls.checks.clone(), place.money.clone());
        let (translator, used) = (place.calls.translator.clone(), place.translated.clone());
        let saved_at = place.calls.agreements.get().cloned();
        let web = {
            let (kit, call) = (kit.clone(), place.id.clone());
            let (money, kinds) = (money.clone(), place.kinds.clone());
            move |search, at_ms| {
                let now = Instant::now();
                let began = now.checked_sub(Duration::from_millis(at_ms));
                let clock = began.unwrap_or(now);
                kit.look_up(&call, money.clone(), kinds.clone(), clock, search)
            }
        };
        Call {
            agreed: CallAgreed::new(place.id.clone(), saved_at, held.clone()),
            answers: CallAnswers::new(place.id.clone(), Some(Arc::new(web)), held.clone()),
            translating: Translations::new(translator, &place.id, now, money.clone(), used),
            checks: CallChecks::new(kit, whose, money, place.kinds.clone()),
            again: Again::new(place.tries.clone(), &config.again),
            older: OlderLines::default(),
            told_no_money: false,
            had_engine: place.calls.ears.anybody(),
            sound: CallSound::new(&held, place.calls.cutter),
            sides: [side(), side()],
            cutting: Cutting::new(CUT_MS_PER_SECOND, CUT_MS_AT_ONCE, now),
            no_clips: false,
            reading: Bucket::new(limits.read_bytes_per_second, limits.read_burst_bytes, now),
            place,
            orders,
            claims,
            ticket_until: None,
            started: now,
            wire: None,
            met: false,
            left: Some(now),
            record: None,
            named: 0,
            tapped: Tapped::default(),
            doubted: Doubted::default(),
            state: UNSAID,
            recording: (0, now),
            paused: None,
            sound_until: None,
            held,
            lines_held,
            lines: Lines::default(),
            pausing: Pausing::default(),
            names,
            named_by: Named::default(),
            names_told: None,
            names_known: false,
            file: CallFile::default(),
            waiting: VecDeque::new(),
            listening: FuturesUnordered::new(),
            ends: Vec::new(),
            at_work: 0,
            read_after: None,
            tick_at: now + TICK,
            ping_at: now,
            last_heard: now,
            last_error: None,
            told_not_allowed: false,
            told_translator: None,
            was_used_up: false,
            viewers: Viewers::new(now),
            counts: Counts::default(),
            config,
        }
    }

    pub(super) async fn run(mut self) {
        tracing::info!(target: "assist_relay::telemetry", event = "call_started", call = %self.place.id);
        let reason = loop {
            if let ControlFlow::Break(reason) = self.step().await {
                break reason;
            }
            self.go_on_checking().await;
        };
        self.forget();
        self.viewers.close(reason);
        self.checks.over();
        self.answers.over();
        self.translating.forget();
        let saving = self.agreed.over();
        // This process ends, and with it whoever still sends the agreement.
        if let Some(saving) = saving.filter(|_| reason == RESTART) {
            let _ = timeout_at(Instant::now() + SAVED_WITHIN, saving).await;
        }
        tracing::info!(
            target: "assist_relay::telemetry",
            event = "call_ended",
            call = %self.place.id,
            reason,
            secs = self.started.elapsed().as_secs(),
            records = self.counts.records,
            pieces = self.counts.pieces,
            dropped = self.counts.dropped,
            ahead = self.counts.ahead,
            results = self.counts.results,
            pauses = self.counts.pauses,
            no_row = self.counts.no_row,
            no_memory = self.counts.no_memory,
            spent = self.counts.spent,
            saving = self.counts.saving,
            no_turn = self.counts.no_turn,
            no_sound = self.counts.no_sound,
            not_allowed = self.counts.not_allowed,
            translated = self.counts.translated,
            not_translated = self.counts.not_translated,
            every_line = self.counts.every_line,
            no_every_line = self.counts.no_every_line,
            off_style = self.counts.off_style,
            older = self.counts.older,
            unasked = self.counts.unasked,
            forgot = self.counts.forgot,
            viewers = self.viewers.opened,
        );
        self.place.leave(&mut self.orders);
    }

    fn limits(&self) -> &CallsConfig {
        &self.config.calls
    }

    /// Waits for the next thing to happen, and does it.
    async fn step(&mut self) -> ControlFlow<&'static str> {
        let wake_at = self.wake_at();
        let reads = self.read_after.is_none();
        tokio::select! {
            order = self.orders.recv() => match order {
                Some(Control::Attach(attach)) => {
                    let (claims, wire) = *attach;
                    self.attach(claims, wire).await;
                }
                Some(Control::Shutdown) => {
                    self.forget();
                    // Waited for: the process ends when every call has.
                    if let Some(wire) = self.wire.take() {
                        wire.goodbye(close::SERVICE_RESTART, "service_restart").await;
                    }
                    return ControlFlow::Break(RESTART);
                }
                Some(Control::Rights(claims)) => {
                    self.take_ticket(*claims, Instant::now());
                    self.say_rights().await;
                    self.refuse_spare().await;
                }
                // The order may be older than the newest ticket.
                Some(Control::NoFile) => {
                    if !self.place.calls.may_have_file(&self.claims) {
                        self.forget_file();
                    }
                }
                Some(Control::View(viewer)) => {
                    self.viewers.join(*viewer);
                    self.tell_of_viewers(Instant::now()).await;
                }
                Some(Control::Stop) => {
                    self.forget();
                    self.say_paused("stopped").await;
                    // With this code the app asks for the next ticket, and the server tells it why there is none.
                    return self.end(close::TOKEN_EXPIRED, "ticket_refused");
                }
                Some(Control::End) | None => return self.end(close::ENDED, "replaced_by_another_call"),
            },
            frame = next(&mut self.wire), if reads => return self.on_frame(frame).await,
            Some(heard) = self.listening.next() => {
                self.on_heard(heard).await;
                self.hear(Instant::now()).await;
            }
            said = self.again.next() => {
                if said.no_money {
                    self.say_no_money().await;
                }
                self.say_fact(&said.line_id, said.answer).await;
                self.older_is_over("heard");
            }
            Some(brought) = self.file.next() => {
                if let Brought::Pack(_, _, text) = &brought {
                    self.answers.pack(text);
                    self.name_file(text);
                }
                if self.checks.brought(brought) {
                    self.checks.warm();
                } else if self.file.gone() {
                    self.file_changed();
                }
            }
            answered = self.checks.next() => self.checks.answered(answered),
            looked = self.answers.next() => self.answers.looked(looked),
            done = self.translating.next() => self.on_translated(done).await,
            () = sleep_until(wake_at) => return self.on_time(Instant::now()).await,
        }
        ControlFlow::Continue(())
    }

    fn wake_at(&self) -> Instant {
        let gives_up = self.waiting.iter().map(|waiting| waiting.give_up).min();
        [
            self.read_after,
            self.left
                .map(|left| left + Duration::from_secs(self.limits().wait_secs)),
            self.ticket_until,
            self.sound_until,
            self.older.until(),
            // While all places are taken, the next answer wakes the lines that wait.
            gives_up.filter(|_| self.at_work < AT_ONCE),
        ]
        .into_iter()
        .flatten()
        .fold(self.tick_at, Instant::min)
    }

    /// Closes the connection and leaves the loop.
    fn end(&mut self, code: u16, reason: &'static str) -> ControlFlow<&'static str> {
        if let Some(wire) = self.wire.take() {
            wire.close(code, reason);
        }
        ControlFlow::Break(reason)
    }

    async fn attach(&mut self, claims: CallClaims, wire: Wire) {
        let resumed = std::mem::replace(&mut self.met, true);
        // What was on its way over the one before may be lost.
        self.sound.starts_anew();
        if let Some(older) = self.wire.replace(wire) {
            older.close(close::REPLACED, "replaced");
        }
        let now = Instant::now();
        self.named = 0;
        self.names_told = None;
        self.told_translator = None;
        self.left = None;
        self.place.waits(None);
        self.last_heard = now;
        self.ping_at = now + Duration::from_secs(self.config.session.ping_interval_secs);
        self.last_error = None;
        self.lines.untold();
        if self.older.is_coming() {
            self.forget_older();
        }
        self.older.no_more_comes();
        self.viewers.untold();
        self.take_ticket(claims, now);
        self.checks.say_again();
        self.agreed.say_again();
        let (rights, sound) = (self.rights(), self.claims.allows_sound());
        let sentences = (!self.checks.sentences()).then_some("off");
        let looks = (!self.checks.looks()).then_some("off");
        let pack = self.checks.file_now();
        self.send(
            Reply::Ready {
                call: self.record.as_deref(),
                resumed,
                rights,
                every_line_ms: self.every_line_ms(),
                sound,
                piece: self.config.again.enabled,
                sentences,
                looks,
                pack: pack.as_ref().map(|now| now.state),
                file_id: pack.as_ref().and_then(|now| now.file_id.as_deref()),
            }
            .text(),
        )
        .await;
        if let Some((why, _)) = self.paused {
            self.say_paused(why.code()).await;
        }
        self.refuse_spare().await;
    }

    /// From now on this ticket counts. What it does not allow any more stops, and its sound goes.
    fn take_ticket(&mut self, claims: CallClaims, now: Instant) {
        // A connection can still bring the ticket it began with when a newer one is here already.
        if claims.n >= self.claims.n {
            self.claims = claims;
        }
        let may_have_file = self.place.calls.may_have_file(&self.claims);
        if self.file.ticket(&self.claims, may_have_file) {
            // A file that the server took away was not picked by anybody.
            if may_have_file || self.claims.file().is_none() {
                self.agreed.another_is_picked();
            }
            self.file_changed();
        }
        let off = self.claims.checks_off();
        self.agreed.without_card(off.contains(&BOTH_YES));
        let tried = self.claims.checks_on_trial();
        self.agreed.try_out_card(tried.contains(&BOTH_YES));
        self.checks.try_out(tried);
        self.checks.switch_off(off);
        self.checks.allow(self.claims.allows(Right::Checks));
        if !self.claims.allows(Right::Checks) && self.close_names() {
            // The app hears that they are gone.
            self.names_known = true;
        }
        self.checks.file_has_changed(self.claims.pack_v);
        self.agreed.allow(self.claims.allows(Right::Agreed));
        let of_call = self.claims.allows(Right::Checks);
        self.answers.allow(of_call, self.claims.allows(Right::Web));
        self.checks
            .allow_sentences(self.claims.allows(Right::Sentences));
        if !self.claims.allows(Right::Translate) {
            self.translating.stop();
        }
        if self.translates_every_line() {
            self.translating.open_every_line();
        }
        let left = self
            .claims
            .exp
            .saturating_add(LEEWAY_SECS)
            .saturating_sub(unix_now());
        self.ticket_until = Some(now + Duration::from_secs(u64::try_from(left).unwrap_or(0)));
        self.told_not_allowed = false;
        if !self.claims.allows_sound() {
            self.forget();
        } else {
            if !self.claims.allows(Right::Ear2) {
                self.stop_hearing();
            }
            if !self.claims.allows(Right::Ear2Me) {
                // An engine that has such a line lets go of its clip now, and no other one gets it. The app is told when its end comes
                // (`on_heard`).
                for heard in self.ends.iter().filter(|heard| heard.is_spare) {
                    heard.end.abort();
                }
            }
            if !self.claims.allows(Right::Again) {
                self.again.stop_all();
                self.forget_older();
            }
        }
    }

    /// Another record begins, with nothing of the one before: its times and the ids of its lines may be the same ones again.
    /// What this call has used of its limits stays used, and a pause goes on.
    async fn begin(&mut self, record: String, now: Instant) {
        self.forget();
        self.sound = CallSound::new(&self.held, self.place.calls.cutter);
        self.lines = Lines::default();
        self.tapped = Tapped::default();
        self.doubted = Doubted::default();
        self.forget_names();
        self.pausing = Pausing::default();
        self.again.begin();
        self.cutting.begins();
        self.translating.forget();
        // Before its file closes: what was agreed in the record before is for that file.
        self.agreed.begin();
        self.answers.begin();
        if self.file.begin() {
            self.file_changed();
        }
        // A new record begins without a list in the app too.
        (self.names_told, self.names_known) = (None, false);
        self.checks.begin();
        self.viewers.begin();
        self.state = UNSAID;
        self.recording = (0, now);
        self.record = Some(record);
        self.counts.records += 1;
        if let Some((why, _)) = self.paused {
            self.say_paused(why.code()).await;
        }
    }

    /// All sound of this call goes now: both sides, and the clips that are being heard.
    fn forget(&mut self) {
        self.sound.clear();
        self.sound_until = None;
        self.stop_hearing();
        self.again.stop_all();
        self.forget_older();
    }

    /// The call forgets all it knows from the person's file, and what was made from it: a result that is kept for the next
    /// connection may be. A part that brings a file into the call drops it here. The names of the call may come from it too,
    /// and an engine that hears a line now has them: nobody waits for that one any more.
    fn forget_file(&mut self) {
        self.lines.forget_results();
        self.forget_names();
        for heard in &self.ends {
            heard.end.abort();
        }
        self.pausing.forget();
        self.again.stop_all();
        self.translating.stop();
        self.forget_older();
        if self.file.gone() {
            self.file_changed();
        }
    }

    fn forget_names(&mut self) {
        self.named_by = Named::default();
        self.names = Arc::new(Names::none(&self.held));
    }

    /// The names of the open file, as our user wrote and corrected them: a second engine, a listen again and a translation
    /// know them from the next line on. The first engine gets the same names from the server.
    fn name_file(&mut self, pack: &str) {
        // The right to the file can go while its pack is on its way.
        let file_id = self.file.file_id().filter(|_| self.claims.allows(Right::Checks));
        if let Some(file_id) = file_id.map(str::to_owned) {
            let names = pack::names(pack, "en").unwrap_or_default();
            self.named_by.by_file(file_id, names);
            self.join_names();
            self.names_known = true;
        }
    }

    /// The names of the file go, and those of the app stay. False: there were none.
    fn close_names(&mut self) -> bool {
        let were_there = self.named_by.close_file();
        if were_there {
            // First they go, whether there is room for a new list or not.
            self.names = Arc::new(Names::none(&self.held));
            self.join_names();
        }
        were_there
    }

    /// Makes one list of the names of the app and of the file. Without room for it the call goes on with the names it has.
    fn join_names(&mut self) {
        let names = self.named_by.together();
        if names == self.names.rows() {
            return;
        }
        if let Ok(held) = Hold::of(&self.held, named::bytes(&names) * NAMES_COST) {
            self.names = Arc::new(Names::new(names, held));
        }
    }

    /// Tells the app which names this relay works with, when it does not know that yet: it checks the same lines with them.
    async fn say_names(&mut self) {
        let is_told = match &self.names_told {
            Some(told) => Arc::ptr_eq(told, &self.names) || told.rows() == self.names.rows(),
            None => !self.names_known,
        };
        if is_told || self.wire.is_none() || self.named == 0 {
            return;
        }
        let one = |name: &NameIn| Name { id: name.id.clone(), kind: name.kind.clone(), forms: name.forms.clone() };
        let names = self.names.rows().iter().map(one).collect();
        let (call, file_id) = (self.record.as_deref(), self.named_by.file_id());
        let reply = Reply::Names { call, file_id, names }.text();
        self.names_told = Some(self.names.clone());
        self.send(reply).await;
    }

    /// Another file is open now, or none. What was asked for the old one has been stopped. Each part that works with the file
    /// is told every step, before anything else happens; then the pack of the new file is asked for. What a second engine
    /// heard stays: it is what was said. The names of the old file go at once: nobody listens for them in the call of another.
    fn file_changed(&mut self) {
        self.close_names();
        for file_id in self.file.steps() {
            self.names_known = file_id.is_none() && self.claims.allows(Right::Checks);
            self.checks.file(file_id);
            self.answers.file(file_id);
            self.agreed
                .file(self.claims.file().filter(|(id, _)| Some(*id) == file_id));
        }
    }

    /// The first translator is used up, or it is there again after that was said. Each connection hears it, because the word before may have
    /// been lost with the old one.
    async fn say_translator(&mut self) {
        if self.wire.is_none() || !self.translates_every_line() {
            return;
        }
        let is_over = self.place.money.translator_is_over();
        self.was_used_up |= is_over;
        if !self.was_used_up || self.told_translator == Some(is_over) {
            return;
        }
        self.told_translator = Some(is_over);
        let (state, message) = if is_over { ("used_up", SECOND_TRANSLATOR) } else { ("on", FIRST_TRANSLATOR) };
        tracing::info!(target: "assist_relay::telemetry", event = "call_translator", call = %self.place.id, state);
        let call = self.record.as_deref();
        self.send(Reply::Translator { call, state, message }.text()).await;
    }

    /// After everything that happened: asks for the pack when there is a file to ask for, and says what the checks found.
    async fn go_on_checking(&mut self) {
        self.count_lines();
        self.say_names().await;
        if let Some(pack) = self.checks.wants_pack(Instant::now()) {
            self.file.ask(pack);
        }
        if self.wire.is_some() && self.checks.tells_no_money() {
            let (call, message) = (self.record.as_deref(), NO_MORE_ANSWERS);
            let (state, code) = ("on", "no_more_answers");
            let reply = Reply::Checks {
                call,
                state,
                code,
                message,
            };
            self.send(reply.text()).await;
        }
        self.say_translator().await;
        if self.wire.is_some()
            && let Some(can_write) = self.checks.sentences_changed()
        {
            let (call, state) = (self.record.as_deref(), if can_write { "on" } else { "off" });
            let reply = Reply::Sentences { call, state }.text();
            self.send(reply).await;
        }
        if self.wire.is_some()
            && let Some(can_look) = self.checks.looks_changed()
        {
            let (call, state) = (self.record.as_deref(), if can_look { "on" } else { "off" });
            let reply = Reply::Looks { call, state }.text();
            self.send(reply).await;
        }
        if self.wire.is_some()
            && let Some(now) = self.checks.file_changed()
        {
            let reply = Reply::Pack {
                call: self.record.as_deref(),
                state: now.state,
                file_id: now.file_id.as_deref(),
            };
            self.send(reply.text()).await;
        }
        self.go_on_agreeing();
        // Nobody knows yet which record this connection is about.
        if self.named == 0 {
            return;
        }
        while self.wire.is_some()
            && let Some(say) = self.checks.next_to_say()
        {
            if matches!(say, Say::Card(card) if self.doubted.carries(card)) {
                continue;
            }
            let away;
            let (of, data) = match say {
                Say::Card(card) => ("card", card),
                Say::Gone { id, reason } => {
                    away = json!({"id": id, "reason": reason});
                    ("card_gone", &away)
                }
                Say::Sentence(say) => ("say", say),
                Say::SentenceGone { id, reason } => {
                    away = json!({"id": id, "reason": reason});
                    ("say_gone", &away)
                }
            };
            let call = self.record.as_deref();
            let reply = Reply::Checked { call, of, data }.text();
            self.send(reply).await;
        }
        if let Some(command_id) = self.checks.unanswered() {
            self.answers.no_sentence(&command_id);
        }
        while self.wire.is_some()
            && let Some((of, data)) = self.agreed.next_word().or_else(|| self.answers.next_word())
        {
            // A deal goes out in any case, for it may take back what is on the screen. What is in doubt was left out of it.
            if of != "agreed" && self.doubted.carries(&data) {
                continue;
            }
            let call = self.record.as_deref();
            let data = &data;
            let reply = Reply::Checked { call, of, data }.text();
            self.send(reply).await;
        }
    }

    /// The lines that the checks look back at count in the memory of the relay, beside the sound. Above the limit of one call
    /// its oldest lines go. They go too when the relay is nearly full and the call has many, also while nobody speaks in it:
    /// before any call loses its sound, or what is agreed in it. What the answers keep of the lines counts as well then, up to
    /// half: the checks always have their newest lines.
    fn count_lines(&mut self) {
        let counted = self.lines_held.bytes();
        let mut of_answers = 0;
        if counted > FEW_LINES / 2 && !self.place.calls.held.has_room() {
            self.answers.make_room();
            of_answers = self.answers.kept_bytes().min(FEW_LINES / 2);
        }
        let is_in_the_way =
            |kept| kept + of_answers > FEW_LINES && !self.place.calls.held.has_room();
        let now = self.checks.kept_now();
        if now.is_none() && !is_in_the_way(counted) {
            return;
        }
        let all = now.unwrap_or(counted);
        let mut kept = all;
        while self.lines_held.set(kept).is_err() || is_in_the_way(kept) {
            let left = self.checks.keep_within(kept / 10 * 9);
            // Only lines can go. What is left is there, so it counts.
            if left >= kept {
                self.lines_held.is_now(left);
                break;
            }
            kept = left;
        }
        self.counts.forgot += u64::from(kept < all);
    }

    /// The agreement gets what the checks found in the lines and in the pack, and the checks get what is agreed now.
    fn go_on_agreeing(&mut self) {
        let hears = self.checks_on() && self.had_engine && self.claims.allows(Right::Ear2);
        self.agreed.hears(hears);
        if let Some(points) = self.checks.points() {
            self.agreed.points(points);
        }
        let news = self.checks.news();
        self.answers.news(&news);
        self.agreed.news(news);
        if let Some(deal) = self.agreed.changed() {
            self.answers.deal(deal);
            self.checks.deal(deal);
        }
    }

    fn stop_hearing(&mut self) {
        self.waiting.clear();
        self.listening.clear();
        self.ends.clear();
        self.pausing.forget();
        self.at_work = 0;
        self.lines.stop();
    }

    /// Whether sound is taken and lines are heard: the ticket allows it, the app wants it, and no limit is passed.
    fn checks_on(&self) -> bool {
        self.claims.allows_sound() && self.state.checks == Checks::On && self.paused.is_none()
    }

    async fn on_frame(&mut self, frame: Result<Frame, Lost>) -> ControlFlow<&'static str> {
        let now = Instant::now();
        let frame = match frame {
            Ok(frame) => frame,
            Err(lost) => {
                self.lost(lost, now);
                return ControlFlow::Continue(());
            }
        };
        self.last_heard = now;
        let len = match &frame {
            Frame::Text(message) if self.viewers.wanted(message.as_ref(), now) => 0,
            Frame::Text(bytes) | Frame::Binary(bytes) | Frame::Ping(bytes) => bytes.as_ref().len(),
            Frame::Pong | Frame::Close(_) => 0,
        };
        self.read_after = self.reading.owe(len + MESSAGE_COST, now);
        match frame {
            Frame::Binary(piece) => self.on_sound(&piece, now).await,
            Frame::Text(message) => return self.on_message(&message, now).await,
            Frame::Ping(payload) => {
                if let Some(wire) = &mut self.wire
                    && let Err(lost) = wire.pong(&payload).await
                {
                    self.lost(lost, now);
                }
            }
            Frame::Pong => {}
            Frame::Close(Some(DONE)) => {
                self.wire = None;
                return ControlFlow::Break("closed_by_the_app");
            }
            // The app may come back.
            Frame::Close(_) => self.lost(Lost::Gone, now),
        }
        ControlFlow::Continue(())
    }

    /// The connection is over. The call waits for its app.
    fn lost(&mut self, lost: Lost, now: Instant) {
        let Some(wire) = self.wire.take() else { return };
        // The rest of an older line cannot come any more. One that is here is being heard.
        if self.older.is_coming() {
            self.forget_older();
        }
        match lost {
            Lost::Gone => drop(wire),
            Lost::TooBig => wire.close(close::TOO_BIG, "message too big"),
            Lost::Broken => wire.close(PROTOCOL_ERROR, "not a frame"),
        }
        self.waits(now);
    }

    fn waits(&mut self, now: Instant) {
        self.left = Some(now);
        self.read_after = None;
        self.place.waits(Some(now));
    }

    async fn on_sound(&mut self, bytes: &Sound, now: Instant) {
        if !self.claims.allows_sound() {
            // `ready` and `ticket` have said so already: once more for this ticket is enough.
            if !self.told_not_allowed {
                self.told_not_allowed = self
                    .error("not_allowed", Refused::NothingAllowed.message(), now)
                    .await;
            }
            return;
        }
        if frame::is_piece(bytes.as_ref()) {
            return self.on_older(bytes.as_ref(), now).await;
        }
        if self.named == 0 || !self.checks_on() || self.state.recording != Recording::On {
            self.counts.dropped += 1;
            // While the recording stands still nothing of it can be missing.
            if let Some(piece) = frame::read(bytes.as_ref()).ok().filter(|_| self.state.recording == Recording::On) {
                self.sound.misses(&piece, now);
            }
            return;
        }
        let bytes = bytes.as_ref();
        // Plain samples are for tests on one machine: four times the bytes, and above the limit of a side.
        let Some(piece) = frame::read(bytes)
            .ok()
            .filter(|piece| piece.format() == Format::Opus)
        else {
            self.counts.dropped += 1;
            self.sound.starts_anew();
            self.error("bad_sound", "This is not a piece of sound.", now)
                .await;
            return;
        };
        if !self.sides[piece.side() as usize].take(bytes.len().max(LEAST_PIECE), now) {
            self.pause(Why::TooMuchSound, now).await;
            return;
        }
        let (at_ms, said) = self.recording;
        let since =
            u64::try_from(now.saturating_duration_since(said).as_millis()).unwrap_or(u64::MAX);
        if piece.start_ms() > at_ms.saturating_add(since).saturating_add(AHEAD_MS) {
            self.counts.dropped += 1;
            self.counts.ahead += 1;
            self.sound.starts_anew();
            return;
        }
        let paused = if self.claims.allows(Right::Ear2) && self.place.calls.ears.starts_early() {
            self.pausing.hear(&piece)
        } else {
            None
        };
        if !self.state.captions {
            // They are on again, and this piece is faster than the news. The app threw its sound away until now.
            self.sound.starts_anew();
        }
        match self.sound.push(piece, bytes.len() - PIECE_HEAD, now) {
            Ok(()) => self.counts.pieces += 1,
            Err(NotKept::Place) => self.counts.dropped += 1,
            Err(NotKept::Full(Full::Call)) => return self.pause(Why::CallFull, now).await,
            Err(NotKept::Full(Full::Relay)) => return self.pause(Why::RelayFull, now).await,
        }
        if let Some(voice) = paused {
            self.start_early(voice, now).await;
        }
        self.hear(now).await;
    }

    /// Above a limit this call, and no other, loses its checks for a while.
    async fn pause(&mut self, why: Why, now: Instant) {
        self.counts.dropped += 1;
        self.counts.pauses += 1;
        self.paused = Some((why, now + Duration::from_secs(self.limits().pause_secs)));
        self.forget();
        tracing::warn!(target: "assist_relay::telemetry", event = "call_paused", call = %self.place.id, reason = why.code());
        self.say_paused(why.code()).await;
    }

    async fn say_paused(&mut self, code: &'static str) {
        // The apps know one word for a call that has had its checks, whatever it was that ended.
        let no_money = [Why::NoMoney.code(), Why::NoClips.code()].contains(&code);
        let code = if no_money { Why::NoMoney.code() } else { code };
        self.send(
            Reply::Checks {
                call: self.record.as_deref(),
                state: "paused",
                code,
                message: if no_money { NO_MONEY } else { PAUSED },
            }
            .text(),
        )
        .await;
    }

    async fn on_message(&mut self, message: &Sound, now: Instant) -> ControlFlow<&'static str> {
        let Sent {
            record,
            at_ms,
            seq,
            kind,
            heard,
            early,
        } = match read(message.as_ref()) {
            Ok(sent) => sent,
            Err(why) => {
                let (code, message) = match why {
                    Unread::Broken => ("bad_message", "This is not a message of the call."),
                    Unread::BadJob => ("bad_job", "This job is more than one line."),
                };
                self.error(code, message, now).await;
                return ControlFlow::Continue(());
            }
        };
        let another = self.record.as_ref() != Some(&record);
        if another || self.named == 0 {
            if self.named == MAX_NAMES {
                if let Some(wire) = self.wire.take() {
                    wire.close(TOO_MUCH, "too_much");
                }
                self.waits(now);
                return ControlFlow::Continue(());
            }
            self.named += 1;
        }
        if another {
            self.begin(record, now).await;
        }
        self.recording = (at_ms, now);
        if let Heard::State(state, file_id) = &heard
            && self.file.picked(file_id.as_deref())
        {
            // The last message of a call may leave its person out. That is no pick.
            if file_id.is_some() || state.recording != Recording::Ended {
                self.agreed.another_is_picked();
            }
            self.file_changed();
        }
        let without_marks = self.without_marks(&kind, message.as_ref()).unwrap_or_default();
        let for_deals = without_marks.deals.as_deref().unwrap_or(message.as_ref());
        let for_checks = without_marks.checks.as_deref().unwrap_or(for_deals);
        self.checks.message(for_checks, at_ms, now);
        self.agreed.message(for_deals, at_ms);
        self.answers.message(for_checks, at_ms);
        if let Some((text, command_id)) = self.answers.wish() {
            self.checks.wish(&text, command_id);
        }
        if let Some(seq) = seq {
            self.viewers.pass(seq, &kind, message.as_ref());
        }
        self.tell_of_viewers(now).await;
        match heard {
            Heard::State(state, _) => {
                return self.on_state(state, now);
            }
            Heard::Line(line) => self.on_line(line, Vec::new(), early, now).await,
            Heard::Open(line, open) => self.on_line(line, open, early, now).await,
            Heard::Clear(line, cleared) => {
                self.pausing.line(&line);
                self.lines.keep(line, now);
                let open = self.lines.is_clear(*cleared);
                self.listen_again(open, now).await;
            }
            Heard::ListenAgain(open, old) => self.on_listen_again(*open, old, now).await,
            Heard::StopListening { fact_id, round } => {
                self.again.stop(&fact_id, round);
                self.older.stop(&fact_id, round);
                self.older_is_over("stopped");
            }
            Heard::Names(names) => {
                let one = |Name { id, kind, forms }| NameIn { id, kind, forms };
                self.named_by.by_app(names.0.into_iter().map(one).collect());
                self.join_names();
            }
            Heard::Gone(line_id) => {
                self.waiting
                    .retain(|waiting| waiting.asked.line.id != line_id);
                self.again.gone(&line_id);
                self.translating.gone(&line_id);
                if self.older.of(&line_id).is_some() {
                    self.forget_older();
                }
                self.lines.remove(&line_id);
                // An engine that has it lets go of its clip now, and the next line has its place.
                for heard in self.ends.iter().filter(|heard| heard.line_id == line_id) {
                    heard.end.abort();
                }
            }
            Heard::SecondEar(asked) => {
                self.second_ear(asked, message.as_ref().len(), now).await;
                self.hear(now).await;
            }
            Heard::Translate(job) => self.translate(*job).await,
            Heard::NotHere(job) => self.not_here(&job).await,
            Heard::Ticket(ticket) => self.on_ticket(&ticket, now).await,
            Heard::Other => {}
        }
        self.again.go_on(&self.lines, now);
        ControlFlow::Continue(())
    }

    /// The app says a line, with the facts that are open in it. `early`: it settled, and more of it may need a check
    /// ([`Lines::settled_early`]).
    async fn on_line(&mut self, line: Line, open: Vec<Open>, early: Option<Box<madad_record::record::Line>>, now: Instant) {
        self.pausing.line(&line);
        self.lines.keep(line, now);
        let mut all = early.map_or_else(Vec::new, |early| self.lines.settled_early(early));
        all.extend(open);
        self.listen_again(all, now).await;
    }

    fn on_state(&mut self, state: State, now: Instant) -> ControlFlow<&'static str> {
        let before = std::mem::replace(&mut self.state, state);
        let has_sound = |state: State| state.recording == Recording::On && state.checks == Checks::On && state.captions;
        if has_sound(state) != has_sound(before) {
            self.sound.stops_or_goes_on(self.recording.0);
        }
        if has_sound(state) && !has_sound(before) {
            // The clock of the recording stood still meanwhile, or the recording went on without its sound.
            self.sound.starts_anew();
        }
        match state.recording {
            Recording::Ended => return self.end(close::ENDED, "ended"),
            Recording::On => self.sound_until = None,
            Recording::Still if before.recording == Recording::On => {
                self.sound_until = Some(now + Duration::from_secs(self.limits().last_lines_secs));
            }
            Recording::Still => {}
        }
        if state.checks == Checks::Off {
            self.forget();
        } else if state.checks == Checks::Paused {
            // Also when an engine has it already: nobody listens to an older line in a pause.
            self.forget_older();
        }
        ControlFlow::Continue(())
    }

    async fn on_ticket(&mut self, ticket: &str, now: Instant) {
        match self.place.calls.renew(ticket, &self.claims) {
            Ok(claims) => {
                self.take_ticket(claims, now);
                self.say_rights().await;
                self.refuse_spare().await;
            }
            Err(refused) => {
                if self.error(refused.code(), refused.message(), now).await {
                    tracing::warn!(target: "assist_relay::telemetry", event = "call_refused", reason = refused.reason());
                }
            }
        }
    }

    async fn say_rights(&mut self) {
        let (rights, sound) = (self.rights(), self.claims.allows_sound());
        self.send(
            Reply::Ticket {
                call: self.record.as_deref(),
                rights,
                every_line_ms: self.every_line_ms(),
                sound,
            }
            .text(),
        )
        .await;
    }

    /// Puts a line in the row of those that a second engine hears. `bytes`: how long the job is.
    async fn second_ear(&mut self, asked: SecondEar, bytes: usize, now: Instant) {
        let no_clips = matches!(self.paused, Some((Why::NoClips, _)));
        let is_on = self.state.checks == Checks::On && self.paused.is_none();
        if !(is_on || no_clips) {
            return;
        }
        // The app may not know yet that this right is gone. It waits for nobody then, and may ask again when it has it.
        if !self.claims.allows(Right::Ear2) {
            self.count(NoClip::NotAllowed);
            let data = json!({ "no_clip": NoClip::NotAllowed.code() });
            let result = Reply::Result {
                call: self.record.as_deref(),
                line_id: &asked.line.id,
                text: &asked.line.heard,
                of: "ear2",
                data: &data,
            };
            return self.send(result.text()).await;
        }
        match self.lines.start(&asked.line, now) {
            Start::Now => {}
            Start::Again(results) => {
                for result in results {
                    self.send(result).await;
                }
                return;
            }
            Start::No => return,
        }
        // Also when nobody hears it now: our user may want it heard again later.
        self.lines.ear1(&asked.line.id, asked.ear1.as_deref());
        // The app asks for them only with this right too. It may not know yet that the right is gone.
        if !self.claims.allows(Right::Ear2Me) && asked.is_spare() {
            return self.no_clip(&asked.line.id, NoClip::NotAllowed).await;
        }
        if no_clips {
            return self.no_clip(&asked.line.id, NoClip::Spent).await;
        }
        let is_plain = ClipFor::of(&asked.facts) == ClipFor::Words;
        if asked.facts.is_empty() && self.place.money.is_little()
            || is_plain && !self.has_clips(ClipFor::Words)
        {
            return self.no_clip(&asked.line.id, NoClip::Saving).await;
        }
        self.pausing.line(&asked.line);
        let started = self.pausing.take(&asked);
        let part = self.pausing.part_of(&asked.line);
        if started.is_none() && self.waiting.len() >= MAX_WAITING {
            return self.no_clip(&asked.line.id, NoClip::Row).await;
        }
        let Ok(held) = Hold::of(&self.held, bytes * JOB_COST) else {
            return self.no_clip(&asked.line.id, NoClip::Memory).await;
        };
        self.agreed.listens(&asked.line);
        if let Some(started) = started {
            // It is being heard already, so it needs neither a clip nor a turn.
            let (line_id, is_spare) = (asked.line.id.clone(), asked.is_spare());
            let ask = self.ask(asked, started, part, held);
            let answers = self.place.calls.ears.go_on(ask);
            return self.listen(line_id, is_spare, answers);
        }
        self.waiting.push_back(Waiting {
            ready_at_ms: asked.line.end_ms.saturating_add(AFTER_MS + PACKET_MS),
            give_up: now + SOUND_WAIT,
            part,
            asked,
            held,
        });
    }

    /// Facts of one line are open, or our user wants one heard again: the loops start. Where one cannot, the fact stays as it is,
    /// and the app need not wait for it.
    async fn listen_again(&mut self, open: Vec<Open>, now: Instant) {
        let is_word = open.iter().all(|open| open.fact.kind == "word");
        let mut sound = LineSound::NotCut(if is_word { ClipFor::Words } else { ClipFor::Again });
        for mut open in open {
            if open.round <= 1 && !self.tapped.has(&open.fact.id) && self.lines.wears_a_mark(&open.line_id, &open.fact) {
                // The mark of a word on which the ears do not agree ([`super::marks`]), said back by the app. No engine settles that by
                // listening once more by itself: the doubt ends here, as one that nobody could solve, and it costs nothing. When our user
                // asks for it (a later round), it is heard again as every other word, and from then on it is one. A number, a day, a name
                // or a "not" never wears such a mark, so today's checks of those are not in here.
                self.again.left(&open);
                let answer = open.stays_open().map(as_a_mark);
                self.say_fact(&open.line_id, answer).await;
                continue;
            }
            if let Some((line, known)) = self.lines.listen_to(&open.line_id) {
                open.looks_at(&Of::new(line, known));
            }
            if !self.again.wants(&open) {
                continue;
            }
            if let Err(open) = self.start_again(Box::new(open), &mut sound, now).await {
                self.stays_open(&open, None).await;
            }
        }
    }

    /// Our user wants a fact heard again. The sound of a line that is still here is cut out of it; an older line comes with
    /// its own, one at a time.
    async fn on_listen_again(&mut self, open: Open, old: Option<Box<OldLine>>, now: Instant) {
        if let Some(ear1) = &open.ear1 {
            self.lines.ear1(&open.line_id, Some(ear1));
        }
        if self.config.ears.word_marks != WordMarks::Off && open.fact.kind == "word" {
            // The app has said so before, and that may be lost.
            self.tapped.takes(&open.fact.id);
        }
        let is_wanted = self.again.wants(&open);
        let (side, sound) = match &old {
            Some(old) => (old.line.side, Some(old.sound)),
            None => (Side::Me, None),
        };
        if is_wanted && let Some(older) = self.older.of(&open.line_id) {
            // One more fact of the line that is being handed over: the same sound is enough for it.
            match older.join(open) {
                Ok(None) => {}
                Ok(Some((open, cut))) => {
                    self.on_its_cut(vec![open], cut, now).await;
                    self.older_is_over("stopped");
                }
                Err(open) => self.stays_open(&open, Some("busy")).await,
            }
        } else if let Some(old) = old.filter(|_| is_wanted) {
            let allowed = self.checks_on() && self.claims.allows(Right::Again);
            let why = match old.is_wrong() {
                _ if !allowed => Some(None),
                Some(why) => Some(Some(why)),
                None if !self.older.is_free() || !self.again.has_room() => Some(Some("busy")),
                None => None,
            };
            match why {
                None => {
                    self.counts.older += 1;
                    let of_us = self.lines.listen_to(&old.line.id);
                    let known = of_us.map(|(_, known)| known.clone());
                    let known = known.unwrap_or_else(|| again::Known {
                        ear1: old.ear1.clone(),
                        ..again::Known::default()
                    });
                    let of = (&self.held, self.place.calls.cutter);
                    return self.older.begin(*old, known, open, of, now);
                }
                Some(why) => self.not_heard(*old, &open, why).await,
            }
        } else if is_wanted {
            return self.listen_again(vec![open], now).await;
        }
        // Its sound comes all the same.
        if let Some(sound) = sound {
            self.older.is_unwanted(side, sound);
        }
    }

    /// One message with sound of an older line. It has no part in the limit of its side, so a hand-over never pauses the
    /// checks; it counts for the connection and in the memory of the call.
    async fn on_older(&mut self, bytes: &[u8], now: Instant) {
        // The sound of the call comes first, as for every cut to listen again.
        let most = self.limits().call_bytes / 4 * 3;
        let (held, all) = (&self.held, &self.place.calls.held);
        let has_room = |bytes| held.held().saturating_add(bytes) <= most && all.has_room();
        match self.older.take(bytes, has_room, now) {
            Took::More => {}
            Took::Unasked => self.counts.unasked += 1,
            Took::Wrong(why) => self.end_older(why).await,
            Took::All => self.hear_older(now).await,
        }
    }

    /// All of it is here: it is cut like any other line, and every fact that waited gets its listens.
    async fn hear_older(&mut self, now: Instant) {
        let Some(mut older) = self.older.lend() else {
            return;
        };
        let (sound, side, at) = older.sound_and_place();
        let cut = self.cut_for_again((Some(sound), side), at, ClipFor::Again, now).await;
        match cut {
            Ok(cut) => {
                let cut = Arc::new(cut);
                let open = older.is_cut(Arc::clone(&cut));
                self.older.goes_on(older);
                self.on_its_cut(open, cut, now).await;
                self.older_is_over("stopped");
            }
            Err(why) => {
                self.older.goes_on(older);
                // Nothing more comes of a line whose sound was handed over.
                let why = Some(why.code()).filter(|why| *why != "not_yet");
                self.end_older(why.unwrap_or("gap")).await;
            }
        }
    }

    async fn on_its_cut(&mut self, open: Vec<Open>, cut: Arc<Cut>, now: Instant) {
        let mut sound = LineSound::Cut(cut);
        for open in open {
            if let Err(open) = self.start_again(Box::new(open), &mut sound, now).await {
                self.stays_open(&open, None).await;
            }
        }
    }

    /// The older line ends before its answer. Its sound goes first, and then the app hears why.
    async fn end_older(&mut self, why: &'static str) {
        let Some(older) = self.older.lend() else {
            return;
        };
        let (line, ms) = (older.line.clone(), older.ms());
        let mut open = older.ends();
        open.extend(self.again.end(&line.id));
        self.log_older(ms, why);
        for open in open {
            self.again.left(&open);
            self.say_of(&line, open.stays_open_for(why)).await;
        }
    }

    /// None of its facts waits or is listened to any more, so its sound goes. `how` it ended.
    fn older_is_over(&mut self, how: &'static str) {
        let is_over = |line_id: &str| !self.again.listens_to(line_id);
        if self.older.waits_for_nothing()
            && self.older.now().is_some_and(|now| is_over(&now.line.id))
            && let Some(older) = self.older.lend()
        {
            self.log_older(older.ms(), how);
        }
    }

    /// Nobody has to hear why: the call, the checks or the right is over, or the app itself is gone.
    fn forget_older(&mut self) {
        if let Some(older) = self.older.lend() {
            self.again.gone(&older.line.id);
            self.log_older(older.ms(), "stopped");
        }
        self.older.no_more_comes();
    }

    /// How long it was and how it ended. Not where in the call, whose or which line.
    fn log_older(&self, ms: u64, how: &'static str) {
        tracing::info!(target: "assist_relay::telemetry", event = "call_older_line", call = %self.place.id, ms, how);
    }

    /// The fact stays as it is, and the app need not wait for it.
    async fn stays_open(&mut self, open: &Open, why: Option<&'static str>) {
        self.again.left(open);
        let answer = match why {
            Some(why) => open.stays_open_for(why),
            None => open.stays_open(),
        };
        self.say_fact(&open.line_id, answer).await;
    }

    /// The same for a line that this relay does not know any more.
    async fn not_heard(&mut self, old: OldLine, open: &Open, why: Option<&'static str>) {
        self.again.left(open);
        let answer = match why {
            Some(why) => open.stays_open_for(why),
            None => open.stays_open(),
        };
        self.say_of(&old.line, answer).await;
    }

    async fn start_again(
        &mut self,
        mut open: Box<Open>,
        sound: &mut LineSound,
        now: Instant,
    ) -> Result<(), Box<Open>> {
        if !self.checks_on() || !self.claims.allows(Right::Again) {
            return Err(open);
        }
        if open.fact.kind == "word" && !self.has_clips(ClipFor::Words) {
            return Err(open);
        }
        let names = self.names.clone();
        let older = self.older.of(&open.line_id);
        let of_it = match older {
            Some(older) => Some((&older.line, &older.known)),
            None => self.lines.listen_to(&open.line_id),
        };
        let Some((line, known)) = of_it else {
            return Err(open);
        };
        let of = Of::new(line, known);
        let place = match again::place(&open, &of, names.list()) {
            Ok(place) => place,
            // An ear has written its words, and nobody who hears them again can confirm this value.
            Err(as_written) if !of.known.ear2.is_empty() => {
                return Err(Box::new(open.lost(as_written)));
            }
            Err(_) => return Err(open),
        };
        open.small = again::small_words(&open.fact, &of);
        if !self.again.has_room() {
            return Err(open);
        }
        let ears = &self.place.calls.ears;
        let Some(mut listeners) = ears.listeners(&place.language, place.english_inside) else {
            return Err(open);
        };
        // Whoever wrote the line live has said what they heard. A judge alone settles nothing.
        listeners.engines.retain(|engine| !is_of(&place.ear1.family, engine.info().family));
        if listeners.engines.is_empty() {
            return Err(open);
        }
        let listeners = listeners.paid_by(&self.place.money);
        let (side, at) = (line.side, (line.start_ms, line.end_ms));
        self.agreed.listens(line);
        if let LineSound::NotCut(what) = *sound {
            *sound = match self.cut_for_again((None, side), at, what, now).await {
                Ok(cut) => LineSound::Cut(Arc::new(cut)),
                Err(_) => LineSound::None,
            };
        }
        let LineSound::Cut(cut) = sound else {
            return Err(open);
        };
        let begins = open.begins();
        let line_id = open.line_id.clone();
        let next_line = self.lines.after(&line_id, now);
        self.again
            .start(*open, place, Arc::clone(cut), next_line, names, listeners);
        self.say_fact(&line_id, begins).await;
        Ok(())
    }

    /// The sound around a line, once for all facts in it: out of the sound that runs, or out of the `older` line's own.
    async fn cut_for_again(
        &mut self,
        (older, side): (Option<&mut CallSound>, Side),
        at: (u64, u64),
        what: ClipFor,
        now: Instant,
    ) -> Result<Cut, NoClip> {
        // The sound of the call comes first: this only takes memory that stays free beside it.
        let ms = at.1.saturating_sub(at.0).saturating_add(2 * AROUND_MS);
        let bytes = usize::try_from(ms.saturating_mul(CLIP_BYTES_PER_MS * COPIES));
        let bytes = bytes.map_err(|_| NoClip::TooLong)?;
        let most = self.limits().call_bytes / 4 * 3;
        if self.held.held().saturating_add(bytes) > most || !self.place.calls.held.has_room() {
            return Err(NoClip::Memory);
        }
        let mut held = Hold::none(&self.held);
        let until = Instant::now() + CUT_WAIT;
        let around = (what, AROUND_MS, COPIES);
        let clip = self.clip((older, side), at, around, &mut held, now, until);
        Ok(Cut::new(&clip.await?, held))
    }

    /// News about a fact, for as long as its line is there.
    async fn say_fact(&mut self, line_id: &str, answer: Option<Answer>) {
        let line = match self.older.of(line_id) {
            Some(older) => Some(&older.line),
            None => self.lines.listen_to(line_id).map(|(line, _)| line),
        };
        if let Some(line) = line.cloned() {
            self.say_of(&line, answer).await;
        }
    }

    async fn say_of(&mut self, line: &Line, answer: Option<Answer>) {
        let Some(Answer { of, data, .. }) = answer else {
            return;
        };
        self.agreed.heard_again(line, &data, self.names.list());
        let result = Reply::Result {
            call: self.record.as_deref(),
            line_id: &line.id,
            text: &line.heard,
            of,
            data: &data,
        }
        .text();
        self.send(result).await;
    }

    /// Once in a call.
    async fn say_no_money(&mut self) {
        if std::mem::replace(&mut self.told_no_money, true) {
            return;
        }
        self.send(
            Reply::Checks {
                call: self.record.as_deref(),
                state: "on",
                code: "no_more_tries",
                message: NO_MORE_TRIES,
            }
            .text(),
        )
        .await;
    }

    /// A line has no translation, or one that is not right. A model needs only its words: so nothing that pauses the checks
    /// stops it, and no line that is heard again waits for it.
    async fn translate(&mut self, job: Translate) {
        if !self.claims.allows(Right::Translate) || (job.every_line && !self.translates_every_line()) {
            return self.not_translated(job).await;
        }
        if job.every_line {
            return self.translate_every_line(job);
        }
        let Some(before) = self.lines.before(&job.line_id, LINES_BEFORE) else {
            return;
        };
        let texts: Vec<&str> = before.iter().copied().chain([job.text.as_str()]).collect();
        let names = self.names.said_in(&texts);
        self.translating.ask(job, &before, &names);
    }

    /// The same for a line that nobody doubts, by the model that the server names: with more lines before it, and who said each.
    fn translate_every_line(&mut self, job: Translate) {
        let Some(before) = self.lines.said_before(&job.line_id, EVERY_LINE_BEFORE) else {
            return;
        };
        let texts: Vec<&str> = before.iter().map(|(_, text)| *text).chain([job.text.as_str()]).collect();
        let names = self.names.said_in(&texts);
        let side = self.lines.side(&job.line_id);
        self.translating.ask_every_line(job, side, &before, &names);
    }

    /// Whether this ticket lets a model translate every line.
    fn translates_every_line(&self) -> bool {
        self.claims.allows(Right::Translate) && self.claims.allows(Right::EveryLine)
    }

    /// How long a line may wait for that model, in ms.
    fn every_line_ms(&self) -> Option<u64> {
        self.place.calls.translator.every_line_ms().filter(|_| self.translates_every_line())
    }

    /// The rights that count here, by name.
    fn rights(&self) -> Vec<&'static str> {
        let mut rights = self.claims.allowed();
        if !self.translates_every_line() {
            rights.retain(|right| *right != EVERY_LINE);
        }
        rights
    }

    /// `text` is what it was made from: when the line says something else by now, the app drops it. `again` is that of the job:
    /// after a break the first job can be answered twice, and that is one opinion and not two. So are two answers `by` one model.
    async fn on_translated(&mut self, done: Done) {
        let Done { job, answer, by, stands_in, more } = done;
        let text = match answer {
            Ok(text) => text,
            // The other model may still answer: the app hears of it when nothing more comes.
            Err(_) if more => return,
            Err(_) => return self.not_translated(job).await,
        };
        if job.every_line {
            self.counts.every_line += 1;
            self.counts.off_style += u64::from(is_off_style(&text, &job.to, self.names.list()));
        } else {
            self.counts.translated += 1;
        }
        let mut data = json!({ "text": text, "again": job.again });
        if let Some(by) = by {
            data["by"] = json!(by);
        }
        if job.every_line {
            data[EVERY_LINE] = json!(true);
        }
        for (name, is_so) in [("stands_in", stands_in), ("more", more)] {
            if is_so {
                data[name] = json!(true);
            }
        }
        let result = Reply::Result {
            call: self.record.as_deref(),
            line_id: &job.line_id,
            text: &job.text,
            of: TRANSLATION,
            data: &data,
        };
        self.send(result.text()).await;
    }

    /// The live translation stays, and nobody waits for another one.
    async fn not_translated(&mut self, job: Translate) {
        if job.every_line {
            self.counts.no_every_line += 1;
        } else {
            self.counts.not_translated += 1;
        }
        let job = NotHere {
            job: "translate",
            line_id: job.line_id,
            fact_id: None,
            round: None,
            every_line: job.every_line.then_some(job.text),
        };
        self.not_here(&job).await;
    }

    /// Nobody here does this job, or nothing comes of it: the app is told at once.
    async fn not_here(&mut self, job: &NotHere) {
        self.send(
            Reply::NotHere {
                call: self.record.as_deref(),
                job: job.job,
                line_id: &job.line_id,
                fact_id: job.fact_id.as_deref(),
                round: job.round,
                every_line: job.every_line.is_some(),
                text: job.every_line.as_deref(),
            }
            .text(),
        )
        .await;
    }

    /// The ticket may not allow the lines of our user any more in which nothing can hurt: those that wait are not heard, and the app
    /// is told of each.
    async fn refuse_spare(&mut self) {
        if self.claims.allows(Right::Ear2Me) {
            return;
        }
        let is_spare = |waiting: &Waiting| waiting.asked.is_spare();
        while let Some(waiting) = self
            .waiting
            .iter()
            .position(is_spare)
            .and_then(|at| self.waiting.remove(at))
        {
            self.no_clip(&waiting.asked.line.id, NoClip::NotAllowed)
                .await;
        }
    }

    /// Cuts the clips of the lines whose sound is there, and gives them to the second engine.
    async fn hear(&mut self, now: Instant) {
        let until = Instant::now() + CUT_WAIT;
        while self.at_work < AT_ONCE {
            let sound = &self.sound;
            let ready = |waiting: &Waiting| {
                sound.until_ms(waiting.asked.line.side) >= waiting.ready_at_ms
                    || waiting.give_up <= now
            };
            let Some(waiting) = self
                .waiting
                .iter()
                .position(ready)
                .and_then(|at| self.waiting.remove(at))
            else {
                return;
            };
            let (line_id, is_spare) = (waiting.asked.line.id.clone(), waiting.asked.is_spare());
            match self.cut(waiting, now, until).await {
                Ok(ask) => {
                    let answers = self.place.calls.ears.hear(ask);
                    self.listen(line_id, is_spare, answers);
                }
                Err((why, Some(ask))) => {
                    self.count(why);
                    let answers = self.place.calls.ears.only_a_part(*ask, why.code());
                    self.listen(line_id, is_spare, answers);
                }
                Err((why, None)) => self.no_clip(&line_id, why).await,
            }
        }
    }

    /// Takes what the engines say about a line, as it comes.
    fn listen(&mut self, line_id: String, is_spare: bool, answers: Listening) {
        let until = Instant::now() + EAR_WAIT;
        let (answers, end) = abortable(answers);
        self.at_work += 1;
        self.ends.push(BeingHeard {
            line_id: line_id.clone(),
            is_spare,
            end,
        });
        self.listening
            .push(next_answer(line_id, true, Box::pin(answers), until));
    }

    /// The other side paused after `voice`: an engine starts now. Without a clip or an engine for it, the line is heard when
    /// it is finished.
    async fn start_early(&mut self, voice: (u64, u64), now: Instant) {
        let Some(speech) = self.pausing.speech().cloned() else {
            return;
        };
        // Nobody knows yet whether there is a fact in it.
        if self.place.money.is_little() || !self.has_clips(ClipFor::Pause) {
            return;
        }
        let mut held = Hold::none(&self.held);
        let Ok(clip) = self
            .clip(
                (None, Side::Them),
                voice,
                (ClipFor::Pause, ONCE.0, ONCE.1),
                &mut held,
                now,
                Instant::now(),
            )
            .await
        else {
            return;
        };
        let started = self.place.calls.ears.start(Early {
            start_ms: voice.0,
            end_ms: voice.1,
            speech: speech.clone(),
            names: self.names.clone(),
            money: self.place.money.clone(),
            clip,
            held,
        });
        if let Some(started) = started {
            self.pausing.started(voice, speech, started, now);
        }
    }

    /// `Err`: why there is no clip, and who was heard at its beginning.
    async fn cut(&mut self, waiting: Waiting, now: Instant, until: Instant) -> Result<Ask, (NoClip, Option<Box<Ask<()>>>)> {
        let Waiting {
            asked, part, mut held, ..
        } = waiting;
        let place = (asked.line.start_ms, asked.line.end_ms);
        let what = (ClipFor::of(&asked.facts), ONCE.0, ONCE.1);
        let clip = self
            .clip((None, asked.line.side), place, what, &mut held, now, until)
            .await;
        match clip {
            Ok(clip) => Ok(self.ask(asked, clip, part, held)),
            Err(why) => Err((why, part.map(|part| Box::new(self.ask(asked, (), Some(part), held))))),
        }
    }

    fn ask<C>(&self, asked: SecondEar, clip: C, part: Option<Part>, held: Hold) -> Ask<C> {
        let SecondEar {
            line,
            ear1,
            words,
            facts,
        } = asked;
        Ask {
            side: line.side,
            start_ms: line.start_ms,
            end_ms: line.end_ms,
            lang: line.lang,
            ear1,
            text: line.heard,
            words,
            facts,
            before: self.lines.line_before(&line.id),
            names: self.names.clone(),
            money: self.place.money.clone(),
            clip,
            part,
            held,
        }
    }

    /// Milliseconds of clips: what this call has had, and what one call may have.
    fn clips_ms(&self) -> (u64, u64) {
        let most_ms = self.limits().clip_secs_per_call.saturating_mul(1_000);
        (self.place.clips_ms.load(Ordering::Relaxed), most_ms)
    }

    fn has_clips(&self, what: ClipFor) -> bool {
        let (cut_ms, most_ms) = self.clips_ms();
        what.goes_on(cut_ms, most_ms)
    }

    /// The sound of one side between two places, with `around` ms before and after it. `held` counts the bytes of its
    /// `copies` too. `until`: how long it may wait for its turn.
    async fn clip(
        &mut self,
        (older, side): (Option<&mut CallSound>, Side),
        (from_ms, to_ms): (u64, u64),
        (what, around, copies): (ClipFor, u64, u64),
        held: &mut Hold,
        now: Instant,
        until: Instant,
    ) -> Result<Clip, NoClip> {
        let line_ms = to_ms.saturating_sub(from_ms);
        if line_ms > MAX_CLIP_MS - BEFORE_MS - AFTER_MS {
            return Err(NoClip::TooLong);
        }
        let ms = line_ms + 2 * around;
        // What a call may cost is the relay's to say, however many jobs the app gives it.
        let (cut_ms, most_ms) = self.clips_ms();
        if cut_ms + ms > most_ms {
            self.no_clips = true;
            return Err(NoClip::Spent);
        }
        if !self.cutting.take(what, Stretch { side, from_ms, to_ms, clip_ms: ms }, now) {
            return Err(NoClip::Spent);
        }
        held.grow((ms * CLIP_BYTES_PER_MS * copies) as usize)
            .map_err(|_| NoClip::Memory)?;
        let turn = timeout_at(until, self.place.calls.cuts.clone().acquire_owned()).await;
        let Ok(Ok(_turn)) = turn else {
            return Err(NoClip::Turn);
        };
        let span = Span {
            side,
            from_ms,
            to_ms,
            before_ms: around,
            after_ms: around,
        };
        match older.unwrap_or(&mut self.sound).cut(span, now).await {
            Some(Ok(clip)) => {
                self.place.clips_ms.fetch_add(ms, Ordering::Relaxed);
                Ok(clip)
            }
            Some(Err(why)) => Err(NoClip::Sound(why.code())),
            None => {
                tracing::warn!(target: "assist_relay::telemetry", event = "call_cut_broke", call = %self.place.id);
                Err(NoClip::Broke)
            }
        }
    }

    /// There is no clip of this line, so nothing more will come for it: the app need not wait.
    async fn no_clip(&mut self, line_id: &str, why: NoClip) {
        self.count(why);
        self.on_answer(
            line_id,
            Some(Answer {
                of: "ear2",
                data: json!({ "no_clip": why.code() }),
                wrote: None,
            }),
        )
        .await;
    }

    fn count(&mut self, why: NoClip) {
        let counts = &mut self.counts;
        *match why {
            NoClip::Row => &mut counts.no_row,
            NoClip::Memory => &mut counts.no_memory,
            NoClip::Spent => &mut counts.spent,
            NoClip::Saving => &mut counts.saving,
            // Each broken cut has its own line in the log.
            NoClip::Turn | NoClip::Broke => &mut counts.no_turn,
            NoClip::TooLong | NoClip::Sound(_) => &mut counts.no_sound,
            NoClip::NotAllowed => &mut counts.not_allowed,
        } += 1;
    }

    /// An engine answered, or has nothing more to say.
    async fn on_heard(&mut self, heard: Said) {
        if heard.first {
            self.at_work = self.at_work.saturating_sub(1);
        }
        let more = heard.answer.is_some();
        // Its right went while an engine had it.
        let is_spare = |one: &BeingHeard| one.line_id == heard.line_id && one.is_spare;
        if heard.first
            && !more
            && !self.claims.allows(Right::Ear2Me)
            && self.ends.iter().any(is_spare)
        {
            self.ends.retain(|one| one.line_id != heard.line_id);
            return self.no_clip(&heard.line_id, NoClip::NotAllowed).await;
        }
        if heard.first || more {
            self.on_answer(&heard.line_id, heard.answer).await;
        }
        // The line is still there: its next answer may come late.
        if more && self.lines.heard(&heard.line_id).is_some() {
            let next = next_answer(heard.line_id, false, heard.rest, heard.until);
            self.listening.push(next);
        } else {
            self.ends.retain(|one| one.line_id != heard.line_id);
        }
    }

    /// What the app says about a line, as Madad's rules read it: without the marks of the ears' vote that nobody has touched. Such a mark
    /// is a hint beside a word. Today's rules have never read one, and they get the line as it is with the switch "off": its other facts,
    /// and the state that the keeper gives a line with those. So a mark changes no card, no sentence and no deal.
    ///
    /// Once our user has the word heard again, it is their own doubt ([`Tapped`]), and every rule reads it as it reads a word without a mark
    /// with the switch "off". A mark that this relay does not know as its own ([`marks::is_from_before`]) is a doubt for the deals: nothing
    /// may be agreed that is not sure. `None`: nothing in this message is a mark, and it goes on as it came.
    fn without_marks(&mut self, kind: &str, message: &[u8]) -> Option<WithoutMarks> {
        if self.config.ears.word_marks == WordMarks::Off || !(kind.starts_with("line.") || kind.starts_with("fact.")) {
            return None;
        }
        let said: Value = serde_json::from_slice(message).ok()?;
        let data = said.get("data")?;
        let is_checking = kind == "fact.checking";
        let by_ears = data.get("by").and_then(Value::as_str) == Some("ears");
        let line = data.get("line")?;
        let id = line.get("id")?.as_str()?;
        let (mut own, mut before, mut doubted) = (Vec::new(), Vec::new(), Vec::new());
        for (k, fact) in line.get("facts")?.as_array()?.iter().enumerate() {
            let Ok(fact) = record::Fact::deserialize(fact) else { continue };
            if fact.kind != "word" {
                continue;
            }
            let is_about_it = data.get("fact_id").and_then(Value::as_str) == Some(fact.id.as_str());
            let brought = is_checking && by_ears && is_about_it;
            if is_checking && !by_ears && is_about_it {
                // "Listen again".
                self.tapped.takes(&fact.id);
            }
            // A mark that nobody has touched, or a word that nothing tells from one.
            let is_hint = if self.tapped.has(&fact.id) {
                false
            } else if self.lines.is_a_mark(id, &fact, brought) {
                let is_quiet = marks::is_quiet(&fact, brought);
                if is_quiet {
                    own.push(k);
                } else {
                    // Only our user makes anything else of a mark. What the app said of that is lost.
                    self.tapped.takes(&fact.id);
                }
                is_quiet
            } else if marks::looks_like_a_mark(&fact) {
                if is_about_it {
                    // News of the word itself: our user had it heard again before this relay came.
                    self.tapped.takes(&fact.id);
                } else if record::Line::deserialize(line).is_ok_and(|line| marks::is_from_before(&line, &fact)) {
                    before.push(k);
                }
                !is_about_it
            } else {
                false
            };
            if !is_hint && fact.state != record::State::Clear {
                doubted.push(fact.in_shown);
            }
        }
        let shown = line.pointer("/shown/text").and_then(Value::as_str).unwrap_or_default().to_owned();
        let start_ms = line.get("start_ms").and_then(Value::as_u64).unwrap_or(0);
        let end_ms = line.get("end_ms").and_then(Value::as_u64).unwrap_or(start_ms);
        self.doubted.line(id, InDoubt { shown, places: doubted, start_ms, end_ms });
        let deals = if own.is_empty() { None } else { without(&said, kind, &own) };
        let checks = if before.is_empty() { None } else { without(&said, kind, &[own, before].concat()) };
        Some(WithoutMarks { deals, checks })
    }

    /// The ears do not agree on a word of this line ([`super::marks`]). The app hears it as news about one fact, behind the answer it was
    /// found in, and gets it again with that answer when it comes back.
    async fn on_mark(&mut self, line_id: &str, answer: Answer) {
        let Answer { of, mut data, .. } = answer;
        if let Some(news) = data.as_object_mut() {
            news.insert("line_id".to_owned(), json!(line_id));
        }
        if !self.lines.marked(line_id, &data) {
            return;
        }
        let Some(line) = self.lines.heard(line_id) else {
            return;
        };
        let result = Reply::Result {
            call: self.record.as_deref(),
            line_id: &line.id,
            text: &line.heard,
            of,
            data: &data,
        }
        .text();
        self.lines.done(line_id, Some(result.clone()), self.wire.is_some());
        self.send(result).await;
    }

    async fn on_answer(&mut self, line_id: &str, mut answer: Option<Answer>) {
        if let Some(mark) = answer.take_if(|answer| answer.of == "fact") {
            return self.on_mark(line_id, mark).await;
        }
        let wrote = answer.as_mut().and_then(|answer| answer.wrote.take());
        if let Some(wrote) = &wrote {
            self.lines.wrote(line_id, wrote.clone());
            if let Some((line, known)) = self.lines.listen_to(line_id) {
                self.again.hears(line_id, &Of::new(line, known));
            }
        }
        if let (Some(answer), Some(wrote)) = (&mut answer, &wrote) {
            self.lines.leave_chosen(line_id, &mut answer.data, &wrote.text);
        }
        let mut open = self.lines.mornings_of_ear2(line_id);
        if let Some(answer) = &answer {
            open.extend(self.lines.both_heard(line_id, &answer.data));
        }
        // The line was taken back meanwhile.
        let Some(line) = self.lines.heard(line_id) else {
            return;
        };
        if let (Some(answer), Some(wrote)) = (&answer, &wrote) {
            self.agreed
                .heard(line, &answer.data, &wrote.text, self.names.list());
        }
        let result = answer.map(|answer| {
            Reply::Result {
                call: self.record.as_deref(),
                line_id: &line.id,
                text: &line.heard,
                of: answer.of,
                data: &answer.data,
            }
            .text()
        });
        self.lines
            .done(line_id, result.clone(), self.wire.is_some());
        if let Some(result) = result {
            self.counts.results += 1;
            self.send(result).await;
        }
        // The app has it now, and what both ears heard alike waits there for one more check.
        self.listen_again(open, Instant::now()).await;
    }

    /// At most one a second: an app that sends nonsense is not answered for each piece of it. Whether it was said.
    async fn error(&mut self, code: &'static str, message: &'static str, now: Instant) -> bool {
        if self
            .last_error
            .is_some_and(|last| now.saturating_duration_since(last) < Duration::from_secs(1))
        {
            return false;
        }
        self.last_error = Some(now);
        self.send(
            Reply::Error {
                call: self.record.as_deref(),
                code,
                message,
            }
            .text(),
        )
        .await;
        true
    }

    /// Tells the app how many web pages follow, and asks it for the whole call when one of them needs it.
    async fn tell_of_viewers(&mut self, now: Instant) {
        // Before its first message nobody knows which record this connection is about.
        if self.wire.is_none() || self.named == 0 {
            return;
        }
        if let Some(Asked { count, whole }) = self.viewers.ask(now) {
            self.send(
                Reply::Viewers {
                    call: self.record.as_deref(),
                    count,
                    whole,
                }
                .text(),
            )
            .await;
        }
    }

    /// Sends a message to the app that is connected. Without one it is lost: after a break the app asks again.
    async fn send(&mut self, reply: String) {
        if let Some(wire) = &mut self.wire
            && let Err(lost) = wire.text(&reply).await
        {
            self.lost(lost, Instant::now());
        }
    }

    async fn on_time(&mut self, now: Instant) -> ControlFlow<&'static str> {
        let over = |at: Option<Instant>| at.is_some_and(|at| at <= now);
        if over(
            self.left
                .map(|left| left + Duration::from_secs(self.limits().wait_secs)),
        ) {
            return self.end(close::ENDED, "nobody_came_back");
        }
        if over(self.read_after) {
            self.read_after = None;
        }
        if over(self.ticket_until) {
            self.ticket_until = None;
            self.forget();
            self.checks.ticket_is_over();
            self.translating.stop();
            if let Some(wire) = self.wire.take() {
                wire.close(close::TOKEN_EXPIRED, "ticket_refused");
                self.waits(now);
            }
        }
        if over(self.sound_until) {
            self.forget();
        }
        if over(self.older.until()) {
            // Either its sound did not come, or no engine had an answer in time.
            let is_coming = self.older.is_coming();
            let why = if is_coming { "gap" } else { "no_ear" };
            self.end_older(why).await;
        }
        if self.tick_at <= now {
            self.tick_at = now + TICK;
            if !self.place.calls.enabled() {
                self.say_paused("switched_off").await;
                return self.end(close::ENDED, "switched_off");
            }
            self.tick(now).await;
        }
        self.hear(now).await;
        ControlFlow::Continue(())
    }

    /// The money is gone: the checks pause until a ticket brings more. What was asked before is paid for and may still answer,
    /// so nothing is forgotten; the sound that is here gets old by itself.
    async fn look_at_the_money(&mut self, now: Instant) {
        let known = matches!(self.paused, Some((Why::NoMoney | Why::NoClips, _)));
        if known || !self.claims.allows_sound() || !self.place.money.is_used_up() {
            return;
        }
        self.pause_for_long(Why::NoMoney, now).await;
    }

    /// It has had as much heard again as one call may: the checks pause until it ends, and the app hears it once. A shorter pause
    /// ends first.
    async fn look_at_the_clips(&mut self, now: Instant) {
        let is_told = |why| matches!(why, Why::NoMoney | Why::NoClips);
        let waits = |(why, until): (Why, Instant)| is_told(why) || until > now;
        if self.no_clips && self.claims.allows_sound() && !self.paused.is_some_and(waits) {
            self.pause_for_long(Why::NoClips, now).await;
        }
    }

    /// The last engine was switched off in the middle of the call: the checks pause until one is back. The app hears it once. A
    /// call that never had one hears it for each line (`no_ear`), and so does one with an engine for other languages only.
    async fn look_at_the_engines(&mut self, now: Instant) {
        if self.place.calls.ears.anybody() {
            self.had_engine = true;
        } else if self.had_engine && self.claims.allows_sound() && self.paused.is_none() {
            self.pause_for_long(Why::NoEngine, now).await;
        }
    }

    async fn pause_for_long(&mut self, why: Why, now: Instant) {
        self.paused = Some((why, now));
        self.counts.pauses += 1;
        tracing::info!(target: "assist_relay::telemetry", event = "call_paused", call = %self.place.id, reason = why.code());
        self.say_paused(why.code()).await;
    }

    /// Once a second.
    async fn tick(&mut self, now: Instant) {
        self.sound.age(now);
        self.lines.age(now);
        self.viewers.tick(now);
        self.tell_of_viewers(now).await;
        self.pausing.age(now);
        self.look_at_the_money(now).await;
        self.look_at_the_clips(now).await;
        self.look_at_the_engines(now).await;
        // Whatever it paused for, nothing else may stand in the way: the app hears that the checks are on when they are.
        let ears = &self.place.calls.ears;
        if let Some((why, until)) = self.paused
            && until <= now
            && (why != Why::RelayFull || self.place.calls.held.has_room())
            && !self.place.money.is_used_up()
            && !self.no_clips
            && (!self.had_engine || ears.anybody())
        {
            self.paused = None;
            let resumed = Reply::Checks {
                call: self.record.as_deref(),
                state: "on",
                code: "resumed",
                message: "The checks are on again.",
            };
            self.send(resumed.text()).await;
        }
        if self.wire.is_none() {
            return;
        }
        if now.saturating_duration_since(self.last_heard)
            >= Duration::from_secs(self.config.session.idle_timeout_secs)
        {
            if let Some(wire) = self.wire.take() {
                wire.close(close::IDLE, "no messages");
            }
            self.waits(now);
        } else if self.ping_at <= now {
            self.ping_at = now + Duration::from_secs(self.config.session.ping_interval_secs);
            if let Some(wire) = &mut self.wire
                && let Err(lost) = wire.ping().await
            {
                self.lost(lost, now);
            }
        }
    }
}

/// The next frame of the connection, or nothing for as long as there is none.
async fn next(wire: &mut Option<Wire>) -> Result<Frame, Lost> {
    match wire {
        Some(wire) => wire.next().await,
        None => std::future::pending().await,
    }
}
