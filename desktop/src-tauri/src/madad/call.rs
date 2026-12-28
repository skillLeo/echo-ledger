//! A captioned call and the relay: the one place where its second hearing starts and ends. The record of a call asks for its
//! link ([`Calls::links`]); with it come the ticket, the connection, the sound of both sides beside the recording, and the
//! two languages for the live engine. They all end together:
//!
//! - with the last message of the record,
//! - when the window's switch goes off, or the person signs out or somebody signs in ([`Calls::end_all`]),
//! - when another record takes its place: a new call, or the same one after a fault in its record,
//! - when the app quits in the middle of it ([`Calls::goodbye`]): a relay that only loses the connection keeps the sound for
//!   an app that may come back,
//! - when the recording is over and the record never said so ([`FORGOTTEN`]). A record that broke in a release build keeps
//!   its link for good (`super::apart`), so nothing here waits for a link to be dropped.
//!
//! It exists only while the window's switch is on (`super::FLAG`): without it nobody makes a [`Calls`], so no ticket is asked
//! for, no connection is opened and no sound goes anywhere. The recording and the captions never wait for anything here,
//! and go on whatever becomes of it.

use std::path::PathBuf;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc::{Receiver, channel};
use std::sync::{Arc, Mutex, MutexGuard, OnceLock};
use std::time::Duration;

use futures_util::future::BoxFuture;
use madad_record::input::Name;
use madad_record::keeper::Now;
use madad_record::output::{Message, Out};
use madad_record::record::Sides;
use tokio::runtime::Handle;

use super::door::Door;
use super::link::Way;
use super::piece::Own;
use super::relay::{Link, Links, Unreachable};
use crate::assist::client::RelayGrant;
use crate::audio::recorder::CheckSink;
use crate::audio::types::Channel;
use crate::hearing::sender::{self, NoTicket, Policy, Sender, Tickets};

/// How often it is looked whether the recording still runs, and how often in a row it may be gone: together longer than the
/// last results of a call take.
const LOOK: Duration = Duration::from_secs(5);
const FORGOTTEN: u32 = 4;

/// Whose file the server is asked to open with a ticket.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub enum Person {
    /// Nobody was picked since the last ticket. The server keeps the one it has: the call may have been moved to another
    /// person on the website since, and that stays.
    #[default]
    AsBefore,
    /// Our user picked "nobody".
    Nobody,
    /// This person, by the id of the file.
    Is(String),
}

/// The person our user picked in the record of a call, until the server has heard of it.
#[derive(Default)]
struct Picked {
    person: Option<String>,
    is_new: bool,
}

impl Picked {
    /// `true`: it is another one than before.
    fn pick(&mut self, person: Option<String>) -> bool {
        let is_another = self.person != person;
        self.is_new |= is_another;
        self.person = person;
        is_another
    }

    fn ask(&self) -> Person {
        match &self.person {
            _ if !self.is_new => Person::AsBefore,
            None => Person::Nobody,
            Some(id) => Person::Is(id.clone()),
        }
    }

    /// The server gave a ticket for `asked`. Another one may have been picked meanwhile.
    fn told(&mut self, asked: &Person) {
        self.is_new &= self.ask() != *asked;
    }
}

/// The languages that stand in a ticket: what our user speaks and what they speak. `None`: nobody has said it.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Spoken {
    pub me: Option<String>,
    pub them: Option<String>,
}

/// What a call needs of the app around it. Nothing here may take long, only the ticket may.
pub trait Here: Send + Sync {
    /// The call that is recorded now (its client_ref).
    fn recording(&self) -> Option<Arc<str>>;
    /// The server's own id of `recording`, once its captions have opened it there.
    fn session(&self, recording: &str) -> Option<String>;
    /// The languages that a ticket for `recording` would name now. `None`: it is not the call that is recorded.
    fn spoken(&self, _recording: &str) -> Option<Spoken> {
        None
    }
    /// Whether the captions of `recording` name the language of each line, on both sides. When they don't, the call may go on in
    /// another language than it is set to and nobody notices, so the ticket says that nobody knows what our user speaks: it is given
    /// only while every language is open (docs/MADAD_API.md, MX-42). `None`: nothing hears the call at this moment.
    fn names_language(&self, _recording: &str) -> Option<bool> {
        Some(true)
    }
    /// Asks the server for the relay's ticket for its recording `session`, with the file of `person`. A person the server
    /// does not know (any more) means a ticket without a file, not a no.
    fn ticket(&self, session: String, person: Person) -> BoxFuture<'static, Result<RelayGrant, NoTicket>>;
    /// Where a side of `recording` goes beside its file; `None`: nowhere. Of no effect once another one is recorded.
    fn listen(&self, recording: &str, side: Channel, sink: Option<CheckSink>);
    /// Whoever gets the sound of `recording` beside its file gets silence in place of this side, or its sound again. Of no
    /// effect once another one is recorded. Nothing is done here by itself: a voice that is off must not depend on that.
    fn quiet(&self, recording: &str, side: Channel, quiet: bool);
    /// The two languages of `recording` for the live engine, as they are now; `None`: the next call is not translated by it.
    fn translate(&self, recording: Option<&str>);
    /// The server gives `recording` its tickets again, after it had said that the language is not open.
    fn opens_again(&self, _recording: &str) {}
    /// The folder `recording` is written into. Without one no older line can be heard again.
    fn folder(&self, _recording: &str) -> Option<PathBuf> {
        None
    }
    /// Told when an older line can be heard again from now on, and when not any more.
    fn hears_older(&self, _can: bool) {}
}

/// The calls of this computer, one at a time.
pub struct Calls {
    here: Arc<dyn Here>,
    runtime: Handle,
    policy: Policy,
    look: Duration,
    door: OnceLock<Door>,
    now: Mutex<Current>,
}

#[derive(Default)]
struct Current {
    /// The one that runs.
    run: Option<Arc<Run>>,
    /// The sides the person muted, by `Channel::index`, and in which recording. It belongs to the recording and not to the
    /// link: a record that begins again after a fault gets a new link, and must not open a muted side.
    muted: Option<(Arc<str>, [bool; 2])>,
    /// This recording gets no other link: its sign-in is over, or the switch went off in the middle of it.
    no_more: Option<Arc<str>>,
}

/// What becomes of the sound and the texts that still wait when a call ends.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Rest {
    /// The call is over as calls are: they still go.
    Goes,
    /// Nobody may have them any more, or nobody could use what comes back.
    Stays,
}

impl Current {
    /// The muted sides of `recording`. Those of another one are forgotten.
    fn muted(&mut self, recording: &Arc<str>) -> &mut [bool; 2] {
        if self.muted.as_ref().is_some_and(|(of, _)| of != recording) {
            self.muted = None;
        }
        &mut self.muted.get_or_insert_with(|| (recording.clone(), [false; 2])).1
    }
}

fn lock<T>(of: &Mutex<T>) -> MutexGuard<'_, T> {
    of.lock().unwrap_or_else(|p| p.into_inner())
}

/// The languages that the questions for a ticket name.
#[derive(Default)]
struct AskedIn {
    /// Those of the last question.
    last: Option<Spoken>,
    /// Those a question is wanted for that is not asked yet.
    next: Option<Spoken>,
    /// At the last question the captions named the language of each line ([`Here::names_language`]). The server hears of each
    /// change, also after a ticket: by what it knows it ends a running call when one language is closed.
    named: bool,
    /// The answer to it was that nobody knows the language, and whether the window was told.
    unknown: Option<bool>,
}

/// One record's way to the relay.
struct Run {
    recording: Arc<str>,
    way: Arc<Way>,
    sender: Sender,
    picked: Arc<Mutex<Picked>>,
    /// The languages the questions for a ticket name.
    asked_in: Arc<Mutex<AskedIn>>,
    over: Arc<AtomicBool>,
    /// Its other end goes with the connection.
    gone: Mutex<Receiver<()>>,
}

impl Calls {
    /// `runtime`: where the connections live.
    pub fn new(here: Arc<dyn Here>, runtime: Handle) -> Arc<Self> {
        Self::looking_every(here, runtime, Policy::default(), LOOK)
    }

    /// [`Self::new`] with its times.
    pub fn looking_every(here: Arc<dyn Here>, runtime: Handle, policy: Policy, look: Duration) -> Arc<Self> {
        Arc::new(Self { here, runtime, policy, look, door: OnceLock::new(), now: Mutex::default() })
    }

    /// Makes the link of every new record (`super::desk::Desk::new`).
    pub fn links(self: &Arc<Self>) -> Links {
        let calls = self.clone();
        Arc::new(move |call| calls.link(call))
    }

    /// The worker of the records is there: results go to it. Before this no call has a link.
    pub fn joined(&self, door: Door) {
        let _ = self.door.set(door);
    }

    /// The sides the person muted in the call that runs, by `Channel::index`.
    pub fn muted(&self) -> [bool; 2] {
        let mut now = self.lock();
        self.here.recording().map_or([false; 2], |recording| *now.muted(&recording))
    }

    /// From now on nothing of this side leaves the computer while the call runs, until it is unmuted: not to the live captions,
    /// not to the relay, and no older line of this time. The recording has it, and it goes with the recording after the call.
    /// It holds for the whole recording that runs now, whatever link it has or gets; the next recording starts with both sides.
    /// False when none runs.
    pub fn mute(&self, side: Channel, muted: bool) -> bool {
        let mut now = self.lock();
        let Some(recording) = self.here.recording() else { return false };
        now.muted(&recording)[side.index()] = muted;
        self.here.quiet(&recording, side, muted);
        if let Some(run) = now.run.as_ref().filter(|run| run.recording == recording) {
            self.here.listen(&recording, side, (!muted).then(|| run.sender.sink()));
            run.way.mute(of(side), muted);
        }
        true
    }

    /// The languages of the call that runs may be known better than before, and its state shows nothing new.
    pub fn languages_known(&self) {
        let run = self.lock().run.clone();
        if let Some(run) = run {
            self.names_the_languages(&run);
            self.says_unknown(&run);
        }
    }

    /// Our user picked the language of the call that runs, and its state may show nothing new. Nothing happens without a call
    /// that has a link: with the switch off no stream is ever asked to translate.
    pub fn language_picked(&self) {
        let run = self.lock().run.clone();
        if let Some(run) = run {
            self.speaks_anew(&run);
            self.names_the_languages(&run);
        }
    }

    /// A new ticket when the last question for one named other languages than the call has now. The state of the call doesn't
    /// always show it: without a chosen language it shows the one our user reads (`super::recorded`).
    fn names_the_languages(&self, run: &Run) {
        if self.are_named(run) == Some(false) {
            self.wants_to_name(run);
        }
    }

    /// Whether the last question for a ticket named the languages the call has now, or one that does is on its way. `None`: there
    /// was none, or the app says nothing of them.
    fn are_named(&self, run: &Run) -> Option<bool> {
        let (now, names) = (self.here.spoken(&run.recording)?, self.here.names_language(&run.recording) == Some(true));
        let asked = lock(&run.asked_in);
        if asked.next.as_ref() == Some(&now) { Some(true) } else { asked.last.as_ref().map(|last| *last == now && asked.named == names) }
    }

    /// The window hears once that nobody knows the language, when that is not over at once: at the start of a call the captions that
    /// will name it are only on their way.
    fn says_unknown(&self, run: &Run) {
        let mut asked = lock(&run.asked_in);
        if asked.unknown == Some(false) && self.here.names_language(&run.recording) != Some(true) {
            asked.unknown = Some(true);
            run.way.not_open(false);
        }
    }

    /// The next question names the languages the call has now. A press and the state that shows it may both ask for it before it
    /// is asked, and it is one question.
    fn wants_to_name(&self, run: &Run) {
        let now = self.here.spoken(&run.recording);
        lock(&run.asked_in).next = now;
        run.sender.wants_another();
    }

    /// The names of the call that runs, the likeliest first.
    pub fn names(&self, names: Vec<Name>) {
        if let Some(run) = &self.lock().run {
            run.way.names(names);
        }
    }

    /// The server knows more of the file than the newest ticket of `recording` says. The next one says it, and then the relay reads
    /// the file again.
    pub fn knows_more(&self, recording: &str) {
        if let Some(run) = self.lock().run.as_ref().filter(|run| &*run.recording == recording) {
            run.sender.wants_another();
        }
    }

    /// The switch went off, or the sign-in of the call is over: at once, whatever the record of the call still has to say.
    /// The recording that runs now gets no other link, also when its record begins again.
    pub fn end_all(&self) {
        let run = {
            let mut now = self.lock();
            now.no_more = self.here.recording();
            now.run.clone()
        };
        if let Some(run) = run {
            self.end(&run, Rest::Stays);
        }
    }

    /// The app quits: the relay hears that the call is over and lets go of its sound. It waits for that at most this long,
    /// and not at all when no call runs.
    pub fn goodbye(&self, wait: Duration) {
        let run = self.lock().run.clone();
        if let Some(run) = run {
            self.end(&run, Rest::Stays);
            let _ = run.gone.lock().unwrap_or_else(|p| p.into_inner()).recv_timeout(wait);
        }
    }

    fn lock(&self) -> MutexGuard<'_, Current> {
        lock(&self.now)
    }

    /// Called on the thread of the record: it only starts things.
    fn link(self: &Arc<Self>, call: &Arc<str>) -> Box<dyn Link> {
        let Some(door) = self.door.get().cloned() else { return Box::new(Unreachable) };
        let mut now = self.lock();
        let Some(recording) = self.here.recording() else { return Box::new(Unreachable) };
        if now.no_more.as_ref() == Some(&recording) {
            return Box::new(Unreachable);
        }
        if let Some(before) = now.run.take() {
            self.stop(&before, Rest::Stays);
        }
        let over = Arc::new(AtomicBool::new(false));
        let own = self.here.folder(&recording).map(|folder| {
            let (here, over) = (self.here.clone(), over.clone());
            // The last word of a call that is over may come after the first one of the next.
            let can = Box::new(move |can| {
                if !over.load(Ordering::SeqCst) {
                    here.hears_older(can);
                }
            });
            Own { folder, format: self.policy.format, can }
        });
        let way = Arc::new(Way::with_older(call.clone(), door, own));
        let (picked, asked_in) = (Arc::<Mutex<Picked>>::default(), Arc::<Mutex<AskedIn>>::default());
        let (held, gone) = channel();
        let sender = {
            let _within = self.runtime.enter();
            // What it tells is of the connection alone, and the record hears that from the way.
            let on_event = Arc::new(move |_| drop(held.clone()));
            sender::spawn(self.tickets(recording.clone(), picked.clone(), asked_in.clone(), way.clone()), way.clone(), self.policy.clone(), on_event)
        };
        let muted = *now.muted(&recording);
        for side in [Channel::Mic, Channel::System] {
            self.here.listen(&recording, side, (!muted[side.index()]).then(|| sender.sink()));
            way.mute(of(side), muted[side.index()]);
        }
        self.here.translate(Some(&recording));
        let run = Arc::new(Run { recording, way, sender, picked, asked_in, over, gone: Mutex::new(gone) });
        now.run = Some(run.clone());
        self.runtime.spawn(self.clone().watch(run.clone()));
        Box::new(Line { calls: self.clone(), run, sides: None })
    }

    fn tickets(&self, recording: Arc<str>, picked: Arc<Mutex<Picked>>, asked_in: Arc<Mutex<AskedIn>>, way: Arc<Way>) -> Tickets {
        let here = self.here.clone();
        let was_closed = Arc::new(AtomicBool::new(false));
        Arc::new(move || {
            let Some(session) = here.session(&recording) else { return Box::pin(std::future::ready(Err(NoTicket::NotYet))) };
            let person = lock(&picked).ask();
            // Before the question itself: a change between the two brings one ticket too many, never one too few.
            let (last, names) = (here.spoken(&recording), here.names_language(&recording));
            *lock(&asked_in) = AskedIn { last, next: None, named: names == Some(true), unknown: None };
            let (answer, picked, way, asked_in) = (here.ticket(session, person.clone()), picked.clone(), way.clone(), asked_in.clone());
            let (here, recording, was_closed) = (here.clone(), recording.clone(), was_closed.clone());
            Box::pin(async move {
                let answer = answer.await;
                match answer {
                    Ok(_) => {
                        lock(&picked).told(&person);
                        if was_closed.swap(false, Ordering::SeqCst) {
                            here.opens_again(&recording);
                        }
                    }
                    Err(NoTicket::NotOpen) => {
                        was_closed.store(true, Ordering::SeqCst);
                        way.not_open(true);
                    }
                    Err(NoTicket::NotKnown) => {
                        was_closed.store(true, Ordering::SeqCst);
                        let is_told = names.is_some();
                        lock(&asked_in).unknown = Some(is_told);
                        if is_told {
                            way.not_open(false);
                        }
                    }
                    Err(_) => {}
                }
                answer
            })
        })
    }

    /// The person chose another language in the middle of the call: the live engine's next streams are asked for with it. Only
    /// for the call that runs, so it never stays for the one after it.
    fn speaks_anew(&self, run: &Arc<Run>) {
        let now = self.lock();
        if now.run.as_ref().is_some_and(|newest| Arc::ptr_eq(newest, run)) {
            self.here.translate(Some(&run.recording));
        }
    }

    /// The call is over for the relay. Only the newest one still has something in the recorder and at the live engine.
    fn end(&self, run: &Arc<Run>, rest: Rest) {
        let mut now = self.lock();
        if now.run.take_if(|newest| Arc::ptr_eq(newest, run)).is_some() {
            self.stop(run, rest);
            self.here.translate(None);
        }
    }

    fn stop(&self, run: &Run, rest: Rest) {
        run.over.store(true, Ordering::SeqCst);
        self.here.hears_older(false);
        for side in [Channel::Mic, Channel::System] {
            self.here.listen(&run.recording, side, None);
        }
        match rest {
            Rest::Goes => run.sender.stop(),
            Rest::Stays => run.sender.leave(),
        }
        let (sound, texts) = (run.sender.counts(), run.way.counts());
        eprintln!("[echoledger] the second hearing of a call ended: {sound:?}, {texts:?}");
    }

    async fn watch(self: Arc<Self>, run: Arc<Run>) {
        let mut gone = 0;
        while gone < FORGOTTEN {
            tokio::time::sleep(self.look).await;
            if run.over.load(Ordering::SeqCst) {
                return;
            }
            gone = if self.here.recording().as_deref() == Some(&*run.recording) { 0 } else { gone + 1 };
            if gone == 0 {
                self.names_the_languages(&run);
                self.says_unknown(&run);
            }
        }
        self.end(&run, Rest::Stays);
    }
}

fn of(side: Channel) -> madad_sound::Side {
    match side {
        Channel::Mic => madad_sound::Side::Me,
        Channel::System => madad_sound::Side::Them,
    }
}

/// The link in the hands of the record.
struct Line {
    calls: Arc<Calls>,
    run: Arc<Run>,
    sides: Option<Sides>,
}

impl Link for Line {
    fn give(&mut self, now: Now, out: &Out) -> bool {
        let is_there = self.run.way.give(now, out);
        // The relay opens a file only when the record and the newest ticket name the same person.
        if Way::picked(out).is_some_and(|person| lock(&self.run.picked).pick(person)) {
            self.run.sender.wants_another();
        }
        if let Some(sides) = Way::sides(out) {
            if self.sides.as_ref().is_some_and(|before| *before != sides) {
                self.calls.speaks_anew(&self.run);
            }
            // Whether the call has checks is decided by its languages, so the server hears of the new ones at once.
            let is_another = self.sides.as_ref().is_some_and(|before| (&before.me.lang, &before.them.lang) != (&sides.me.lang, &sides.them.lang));
            if is_another && self.calls.are_named(&self.run) != Some(true) {
                self.calls.wants_to_name(&self.run);
            }
            self.sides = Some(sides);
            if self.run.way.is_over() {
                self.calls.end(&self.run, Rest::Goes);
            }
        }
        is_there
    }

    fn whole(&mut self, parts: Vec<Message>) {
        self.run.way.whole(parts);
    }
}

impl Drop for Line {
    fn drop(&mut self) {
        self.calls.end(&self.run, Rest::Stays);
    }
}
