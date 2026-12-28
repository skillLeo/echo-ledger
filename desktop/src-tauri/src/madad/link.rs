//! The way of a call to the relay beside its sound, in this app. The rules stand in `madad_record::way`, for the phone too;
//! here they get this app's clock, its lock, its door and its wake-up. The record of the call puts its messages and jobs in
//! ([`super::relay::Link`]), the sender takes them out between two pieces of sound ([`Talk`]), and the relay's results go to
//! the record's door. An older line that our user wants heard again takes its own way beside them, with its sound
//! ([`super::piece`]).
//!
//! Nobody waits here. Each side holds the lock for a moment and does nothing slow under it. No word of a call, no name and
//! no ticket is ever written to a log.

use std::sync::{Arc, Mutex, MutexGuard};

use madad_record::input::{Name, Relay};
use madad_record::keeper::Now;
use madad_record::output::{Job, Message, Out};
use madad_record::record::Sides;
use madad_record::way::{self, Says};
use tokio::sync::Notify;

pub use madad_record::way::Counts;

use super::door::{Door, FromRelay, Order};
use super::piece::{Asked, Older, Own};
use crate::audio::sleep::{Reading, SleepClock, SystemClock};
use crate::hearing::sender::{Next, Sound, Talk};

/// The way between the record of one call and the relay. A record that begins again after a fault has another name, and gets
/// a way and a connection of its own.
pub struct Way {
    call: Arc<str>,
    rules: Mutex<way::Way>,
    clock: Box<dyn SleepClock + Sync>,
    /// The clock of the rules counts from here.
    since: Reading,
    news: Arc<Notify>,
    door: Door,
    older: Arc<Older>,
}

impl Way {
    /// For the record `call`; what the relay says about it goes to `door`.
    pub fn new(call: Arc<str>, door: Door) -> Self {
        Self::with_older(call, door, None)
    }

    /// [`Self::new`] for a call whose recording can be read: `own` says where. An older line can then be heard again.
    pub fn with_older(call: Arc<str>, door: Door, own: Option<Own>) -> Self {
        let news = Arc::new(Notify::new());
        let older = Older::new(call.clone(), own, news.clone());
        let clock = Box::new(SystemClock);
        Self { rules: Mutex::new(way::Way::new(call.clone(), 0)), call, since: clock.read(), clock, news, door, older }
    }

    /// The clocks it counts with (tests move them by hand).
    pub fn with_sleep_clock(mut self, clock: Box<dyn SleepClock + Sync>) -> Self {
        (self.since, self.clock) = (clock.read(), clock);
        self
    }

    fn lock(&self) -> MutexGuard<'_, way::Way> {
        self.rules.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The rules count the recording on with it from the record's last word, so it stands still while the computer sleeps.
    fn steady_ms(&self) -> u64 {
        let awake = self.clock.read().awake().since(self.since.awake());
        u64::try_from(awake.as_millis()).unwrap_or(u64::MAX)
    }

    /// The names of this call, the likeliest first. The newest list counts, and every connection gets it.
    pub fn names(&self, names: Vec<Name>) {
        self.lock().names(self.steady_ms(), names);
        self.news.notify_one();
    }

    /// Takes what the record gives out ([`super::relay::Link::give`]). `false`: the relay is away.
    pub fn give(&self, now: Now, out: &Out) -> bool {
        let now = Now { steady_ms: self.steady_ms(), ..now };
        match out {
            Out::Send(message) => self.older.message(now, self.clock.read(), message),
            // Only while the relay takes sound of this call, and knows that it is recorded and to be checked.
            Out::Do(Job::ListenAgain(job)) if self.sound() == Sound::Goes => match self.older.ask(now, job) {
                Asked::AsItIs => {}
                Asked::Goes => return true,
                Asked::Not(answer) => {
                    self.tell(Says::Result(answer));
                    return true;
                }
            },
            Out::Do(_) => {}
        }
        let is_there = self.lock().give(now, out);
        self.news.notify_one();
        is_there
    }

    /// Takes the whole call for the web pages that follow it ([`super::relay::Link::whole`]).
    pub fn whole(&self, parts: Vec<Message>) {
        self.lock().whole(parts);
        self.news.notify_one();
    }

    /// The sides of the call, when `out` is a state of it.
    pub fn sides(out: &Out) -> Option<Sides> {
        way::Way::sides(out)
    }

    /// Our user muted a side, or it is heard again. Its sound beside the recording ends elsewhere; here it is an older line.
    pub fn mute(&self, side: madad_sound::Side, muted: bool) {
        for answer in self.older.mute(self.steady_ms(), side, muted) {
            self.tell(Says::Result(answer));
        }
    }

    /// Whose file our user picked for the call, when `out` is a state of it: `Some(None)` is nobody's.
    pub fn picked(out: &Out) -> Option<Option<String>> {
        way::Way::picked(out)
    }

    /// The server gives the call no ticket, because its language is not open or not known yet: our user is told why nothing is
    /// checked.
    pub fn not_open(&self, is_known: bool) {
        self.tell(Says::Is(if is_known { Relay::Language } else { Relay::LanguageUnknown }));
    }

    /// The last message of the call was given.
    pub fn is_over(&self) -> bool {
        self.lock().is_over()
    }

    pub fn counts(&self) -> Counts {
        self.lock().counts()
    }

    /// What the rules make of a message of the relay.
    fn tell_all(&self, message: &str) {
        let all = self.lock().heard(message);
        for says in all {
            self.tell(says);
        }
    }

    fn tell(&self, says: Says) {
        let says = match says {
            Says::Is(relay) => FromRelay::Is(relay),
            Says::Result(json) => FromRelay::Result(json),
            Says::Whole => FromRelay::Whole,
        };
        self.door.put(Order::Relay { call: self.call.clone(), says });
    }
}

impl Talk for Way {
    fn sound(&self) -> Sound {
        self.lock().sound()
    }

    fn next(&self) -> Next {
        match self.lock().next(self.steady_ms()) {
            Next::Nothing if self.older.waits() => Next::Text,
            next => next,
        }
    }

    fn take(&self) -> Option<String> {
        let text = self.lock().take();
        text.or_else(|| self.older.text())
    }

    fn piece(&self) -> Option<madad_sound::Sound> {
        // What the call itself has to say goes first.
        let is_its_turn = self.lock().next(self.steady_ms()) == Next::Nothing;
        is_its_turn.then(|| self.older.sound()).flatten()
    }

    fn news(&self) -> &Notify {
        &self.news
    }

    fn ready(&self, message: &str) {
        let says = self.lock().ready(self.steady_ms(), message);
        self.older.told(self.steady_ms(), message);
        self.tell(says);
        // Whether anybody can write a sentence, and what the checks have of the file, stand in the same message.
        self.tell_all(message);
    }

    fn heard(&self, message: &str) {
        self.tell_all(message);
        self.older.told(self.steady_ms(), message);
        self.news.notify_one();
    }

    fn ticket(&self, token: &str) {
        self.lock().ticket(self.steady_ms(), token);
        self.news.notify_one();
    }

    fn lost(&self) {
        let says = self.lock().lost();
        self.older.lost();
        self.tell(says);
    }
}
