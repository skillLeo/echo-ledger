//! The list of the calls: whose they are, what their newest tickets allow, and the way to the task of each one that runs.
//! No sound and no words are in it.

use std::collections::HashMap;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex, MutexGuard, OnceLock, PoisonError};
use std::time::Duration;

use axum::http::HeaderValue;
use futures_util::FutureExt;
use madad_engines::again::Limit;
use reqwest::Url;
use tokio::sync::{Notify, Semaphore, SemaphorePermit, mpsc};
use tokio::time::{Instant, sleep, sleep_until};

use super::again::Purse;
use super::call::{Call, Control};
use super::ears::Ears;
use super::limits::{Bucket, Meter};
use super::money::Money;
use super::ring::{self, Cutter};
use super::ticket::{CallClaims, CallVerifier, Right};
use super::translate::{Translator, Used};
use super::viewers::{Room, Viewing};
use super::wire::Wire;
use crate::auth::{AuthError, LEEWAY_SECS, MAX_TTL_SECS};
use crate::checks::run::Kit;
use crate::checks::try_it::{self, NoTry, Tried};
use crate::checks::used::Kinds;
use crate::config::{CallsConfig, RelayConfig, Shared};
use crate::internal::InternalApi;
use crate::session::close;
use crate::time::unix_now;

/// How often the relay asks for the public keys, how soon again when the server gave none it could read, and how soon it
/// sees that calls were switched on.
const FETCH_KEYS_EVERY: Duration = Duration::from_secs(600);
const FETCH_KEYS_AGAIN: Duration = Duration::from_secs(30);
/// A ticket with a key this relay does not know, or any ticket while it knows none, makes it ask before its time: the
/// server may have changed its key. Anybody can send such a ticket, so never sooner than this after the last time.
const FETCH_KEYS_SOONER: Duration = Duration::from_secs(90);
/// Keys the server has not named again for this long open nothing any more: one of them may be taken out by now.
const KEYS_LAST: Duration = Duration::from_secs(24 * 3600);
const LOOK_AT_SWITCH: Duration = Duration::from_secs(5);
/// One call may open a connection this often. An older one takes a moment to close, and all of them share the open files
/// of the process with the live answers.
const CONNECT_EVERY: Duration = Duration::from_secs(1);
/// So many seconds after its last ticket the relay still knows what a call spent. The server can give out a newer ticket for
/// it, and that one brings no second amount.
const MONEY_LASTS: i64 = 24 * 3600;
/// Its web pages together may connect once a second, and so often at once.
const VIEWS_AT_ONCE: u32 = 10;

/// Calls the server took something from, whether they run here or not: as long as a ticket from before may still come (it
/// may be signed, and end, a leeway later than this relay's clock says), and never more of them than this. The server
/// names only calls it was asked about.
const MARKED_FOR: i64 = MAX_TTL_SECS + 2 * LEEWAY_SECS;
const MAX_MARKED: usize = 10_000;

/// Why a call does not start here.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Refused {
    /// No public key is known, so no ticket can be checked.
    NoKeys,
    /// The ticket: not one, not for this, over, replaced by a newer one, or for a call of somebody else. The app hears the
    /// same for all of them, so an answer never says whether a call exists.
    Ticket(AuthError),
    /// The server said that this call must stop. Only a newer ticket opens it again. The app hears what it hears for any
    /// ticket that does not count.
    Stopped,
    /// The ticket is good and allows nothing that is done here.
    NothingAllowed,
    /// This call opened a connection less than a second ago.
    TooSoon,
    /// This person has `calls_per_user` calls already, each with an app at its end.
    TooManyCalls,
    /// The relay has `max_calls` calls.
    Busy,
    /// A web page asks for a call that does not run here now. Its ticket is good, so its person may know.
    NotRunning,
}

impl Refused {
    /// For the log and the count. Never sent to the app.
    pub fn reason(self) -> &'static str {
        match self {
            Refused::NoKeys => "no_keys",
            Refused::Ticket(error) => error.reason(),
            Refused::Stopped => "stopped",
            Refused::TooSoon => "too_many_connections",
            Refused::NothingAllowed => "nothing_allowed",
            Refused::TooManyCalls => "too_many_calls",
            Refused::Busy => "calls_full",
            Refused::NotRunning => "not_running",
        }
    }

    /// What the app hears.
    pub fn code(self) -> &'static str {
        match self {
            Refused::NoKeys => "calls_unavailable",
            Refused::Ticket(_) | Refused::Stopped => "ticket_refused",
            Refused::TooSoon => "too_many_connections",
            Refused::NothingAllowed => "not_allowed",
            Refused::TooManyCalls => "too_many_calls",
            Refused::Busy => "relay_busy",
            Refused::NotRunning => "not_running",
        }
    }

    pub fn message(self) -> &'static str {
        match self {
            Refused::Ticket(_) | Refused::Stopped => "This ticket is not valid. Ask for a new one.",
            Refused::NothingAllowed => "The checks are not part of this plan.",
            Refused::NotRunning => "This call is not running here now.",
            Refused::NoKeys | Refused::TooSoon | Refused::TooManyCalls | Refused::Busy => {
                super::call::PAUSED
            }
        }
    }

    /// The close code when the connection was already open.
    fn close_code(self) -> u16 {
        match self {
            Refused::Ticket(_) | Refused::Stopped | Refused::NothingAllowed => close::TOKEN_EXPIRED,
            Refused::NoKeys
            | Refused::TooSoon
            | Refused::TooManyCalls
            | Refused::Busy
            | Refused::NotRunning => close::SERVICE_RESTART,
        }
    }
}

/// A call, from its first ticket until its newest one ends, also when the call itself is over: the same ticket can come
/// back until then. One that spent money stays a day longer.
#[derive(Debug)]
struct Known {
    /// Its newest ticket. An older one does not count any more.
    claims: CallClaims,
    /// When it opened its last connection.
    connected: Instant,
    /// The sound that was heard again for it, in milliseconds.
    clips_ms: Arc<AtomicU64>,
    /// What it may still use to listen again.
    tries: Limit,
    /// What its tickets let everything but the captions cost.
    money: Money,
    /// And how much of that each kind of question to a model has used.
    kinds: Kinds,
    /// The same for the translations of its lines.
    translated: Used,
    /// How often its web pages may connect.
    viewed: Bucket,
    running: Option<Running>,
}

#[derive(Debug)]
struct Running {
    /// Since when it waits for its app. `None`: the app is connected.
    waits_since: Option<Instant>,
    control: mpsc::UnboundedSender<Control>,
    number: u64,
}

impl Known {
    /// From now on this ticket counts, which [`List::admit`] let in. A newer one says anew what the call may cost.
    fn take(&mut self, claims: &CallClaims) {
        if claims.n > self.claims.n {
            self.claims = claims.clone();
            self.money.ticket(claims.cents, claims.iat);
            self.money.translator_ticket(claims.translator, claims.iat);
            self.money.ticket_says(claims.languages());
        }
    }

    fn tell(&self, order: Control) {
        if let Some(running) = &self.running {
            let _ = running.control.send(order);
        }
    }
}

/// The tickets of a call that the server means when it takes something away. A ticket it signs later was given out by a
/// server that knew, so it counts as it is.
#[derive(Debug, Default, Clone, Copy, PartialEq, Eq)]
pub struct Until {
    /// Every ticket up to this number.
    pub n: u64,
    /// Every ticket that was signed up to this second since 1970, whatever its number: the app may have fetched more of
    /// them before, and show them now.
    pub signed: i64,
}

impl Until {
    /// The server has just said it, when it was asked about ticket `n`. Its clock may be a little ahead of this one.
    pub fn now(n: u64) -> Self {
        Until {
            n,
            signed: unix_now() + LEEWAY_SECS,
        }
    }

    fn takes(self, claims: &CallClaims) -> bool {
        claims.n <= self.n || claims.iat <= self.signed
    }

    /// An older order takes nothing back. Gives what counted before.
    fn raise(&mut self, order: Until) -> Until {
        let before = *self;
        self.n = before.n.max(order.n);
        self.signed = before.signed.max(order.signed);
        before
    }
}

/// What a call has at the moment the server is asked about it. An answer is about this, whatever has come since.
#[derive(Debug, Clone, Copy)]
pub(super) struct Asked {
    /// The number of its newest ticket.
    pub n: u64,
    /// The choice of a file in it. 0: it has none.
    pub file_v: u64,
}

/// What the server took from a call, and from which of its tickets.
#[derive(Debug, Default, Clone)]
struct Taken {
    call: Until,
    /// Every choice of a file up to this one (`file_v` of a ticket). 0: none.
    file: u64,
    rights: [Until; Right::ALL.len()],
    /// After this, in seconds since 1970, no ticket from before can come any more.
    until: i64,
}

impl Taken {
    /// What is left of this ticket.
    fn left_of(&self, mut claims: CallClaims) -> Result<CallClaims, Refused> {
        if self.call.takes(&claims) {
            return Err(Refused::Stopped);
        }
        for (right, until) in Right::ALL.into_iter().zip(self.rights) {
            if until.takes(&claims)
                && let Some(names) = &mut claims.rights
            {
                names.retain(|name| name != right.as_str());
            }
        }
        if claims.allowed().is_empty() {
            Err(Refused::Stopped)
        } else {
            Ok(claims)
        }
    }
}

#[derive(Debug, Default)]
struct List {
    known: HashMap<String, Known>,
    taken: HashMap<String, Taken>,
}

impl List {
    /// What this ticket allows now, if it still counts.
    fn admit(&self, claims: &CallClaims) -> Result<CallClaims, Refused> {
        if let Some(call) = self.known.get(&claims.sid) {
            call.claims.admits(claims).map_err(Refused::Ticket)?;
        }
        match self.taken.get(&claims.sid) {
            Some(taken) => taken.left_of(claims.clone()),
            None => Ok(claims.clone()),
        }
    }

    /// The marks of a call, new ones when it has none.
    fn mark(&mut self, id: &str) -> &mut Taken {
        if !self.taken.contains_key(id) && self.taken.len() >= MAX_MARKED {
            let next = self.taken.iter().min_by_key(|(_, taken)| taken.until);
            if let Some(id) = next.map(|(id, _)| id.clone()) {
                self.taken.remove(&id);
            }
        }
        let taken = self.taken.entry(id.to_owned()).or_default();
        taken.until = unix_now() + MARKED_FOR;
        taken
    }

    /// Forgets the calls no ticket can bring back any more, and a day later what one of them spent.
    fn tidy(&mut self) {
        let now = unix_now();
        self.known.retain(|_, call| {
            let lasts = LEEWAY_SECS + if call.money.has_spent() { MONEY_LASTS } else { 0 };
            call.running.is_some() || call.claims.exp.saturating_add(lasts) >= now
        });
        self.taken.retain(|_, taken| taken.until >= now);
    }
}

/// The calls that run on this relay.
#[derive(Debug)]
pub struct Calls {
    config: Arc<Shared<RelayConfig>>,
    tickets: CallVerifier,
    /// Somebody came with a ticket whose key is not known here.
    keys_wanted: Notify,
    pub(super) ears: Arc<dyn Ears>,
    /// What the checks of all calls share.
    pub(super) checks: Arc<Kit>,
    /// The bodies of tried sentences that are being read.
    bodies: Semaphore,
    /// Where an agreement is saved.
    pub(super) agreements: OnceLock<Arc<InternalApi>>,
    /// The bytes of sound all calls hold together.
    pub(super) held: Arc<Meter>,
    pub(super) cuts: Arc<Semaphore>,
    pub(super) cutter: Cutter,
    /// What the translations of all calls share.
    pub(super) translator: Arc<Translator>,
    list: Mutex<List>,
    numbers: AtomicU64,
    /// What all calls may use to listen again.
    purse: Purse,
    /// Where the numbers of the calls go ([`super::numbers`]).
    pub(super) server: OnceLock<Arc<InternalApi>>,
    /// A call has ended.
    pub(super) ended: Notify,
    /// The one website whose pages may read a call.
    website: OnceLock<HeaderValue>,
    viewers: Room,
}

impl Calls {
    /// `issuer`: who gives out the tickets.
    pub fn new(
        config: Arc<Shared<RelayConfig>>,
        issuer: impl Into<String>,
        ears: Arc<dyn Ears>,
    ) -> Arc<Self> {
        Self::with_cutter(config, issuer, ears, ring::cut)
    }

    /// The same with the model of the checks at another place.
    pub fn with_checks(
        config: Arc<Shared<RelayConfig>>,
        issuer: impl Into<String>,
        ears: Arc<dyn Ears>,
        checks: Arc<Kit>,
    ) -> Arc<Self> {
        let translator = Arc::new(Translator::new(config.clone()));
        Self::made_of(config, issuer, ears, ring::cut, checks, translator)
    }

    /// The same with the models of the translations at another place.
    pub fn with_translator(
        config: Arc<Shared<RelayConfig>>,
        issuer: impl Into<String>,
        ears: Arc<dyn Ears>,
        translator: Arc<Translator>,
    ) -> Arc<Self> {
        let checks = Arc::new(Kit::new(config.clone()));
        Self::made_of(config, issuer, ears, ring::cut, checks, translator)
    }

    /// The same with all models at another place: those of the checks and those of the translations.
    pub fn with_models(
        config: Arc<Shared<RelayConfig>>,
        issuer: impl Into<String>,
        ears: Arc<dyn Ears>,
        checks: Arc<Kit>,
        translator: Arc<Translator>,
    ) -> Arc<Self> {
        Self::made_of(config, issuer, ears, ring::cut, checks, translator)
    }

    pub(super) fn with_cutter(
        config: Arc<Shared<RelayConfig>>,
        issuer: impl Into<String>,
        ears: Arc<dyn Ears>,
        cutter: Cutter,
    ) -> Arc<Self> {
        let checks = Arc::new(Kit::new(config.clone()));
        let translator = Arc::new(Translator::new(config.clone()));
        Self::made_of(config, issuer, ears, cutter, checks, translator)
    }

    fn made_of(
        config: Arc<Shared<RelayConfig>>,
        issuer: impl Into<String>,
        ears: Arc<dyn Ears>,
        cutter: Cutter,
        checks: Arc<Kit>,
        translator: Arc<Translator>,
    ) -> Arc<Self> {
        let limits = config.get().calls.clone();
        let purse = Purse::new(&config.get().again);
        let tickets = CallVerifier::new(issuer);
        tickets.set_keys(&limits.keys);
        Arc::new(Calls {
            config,
            tickets,
            keys_wanted: Notify::new(),
            ears,
            checks,
            bodies: Semaphore::new(try_it::READ_AT_ONCE),
            agreements: OnceLock::new(),
            held: Meter::for_all(limits.all_calls_bytes),
            cuts: Arc::new(Semaphore::new(limits.cuts_at_once)),
            cutter,
            translator,
            list: Mutex::default(),
            numbers: AtomicU64::new(1),
            purse,
            server: OnceLock::new(),
            ended: Notify::new(),
            website: OnceLock::new(),
            viewers: Room::default(),
        })
    }

    /// The server that gives the call packs.
    pub fn fetch_packs(&self, server: Arc<InternalApi>) {
        self.checks.packs_from(server);
    }

    /// The server that saves what both sides agreed. The first one counts.
    pub fn save_agreements(&self, server: Arc<InternalApi>) {
        let _ = self.agreements.set(server);
    }

    /// Room to read one body for [`Self::try_sentence`], until it is dropped. `None`: too many are read now.
    pub fn room_to_read(&self) -> Option<SemaphorePermit<'_>> {
        self.bodies.try_acquire().ok()
    }

    /// What our user would see if the other side said this: the same checks, without a call.
    pub async fn try_sentence(&self, asked: &[u8]) -> Result<Tried, NoTry> {
        try_it::sentence(&self.checks, asked).await
    }

    /// Whether this relay takes calls: the server can switch it at any time.
    pub fn enabled(&self) -> bool {
        self.config.get().calls.enabled
    }

    /// Whether a call with a good ticket would find a place now, as far as the switch and the keys go.
    pub fn ready(&self) -> bool {
        self.enabled() && self.tickets.count() > 0
    }

    pub(super) fn config(&self) -> Arc<RelayConfig> {
        self.config.get()
    }

    /// The bytes of sound that are held for all calls: both sides of each, and the clips that are being heard.
    pub fn held_bytes(&self) -> usize {
        self.held.held()
    }

    /// How many calls run.
    pub fn len(&self) -> usize {
        self.list()
            .known
            .values()
            .filter(|known| known.running.is_some())
            .count()
    }

    pub fn is_empty(&self) -> bool {
        self.len() == 0
    }

    fn list(&self) -> MutexGuard<'_, List> {
        // A panic while holding the lock leaves plain data behind; carry on with it.
        self.list.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// What the server does not know yet of each call, or only of those that are over.
    pub(super) fn parts(&self, only_over: bool) -> Vec<(Money, u32, Vec<u8>)> {
        let now = unix_now();
        let part = |(id, call): (&String, &Known)| {
            let is_over = call.running.is_none();
            if only_over && !is_over {
                return None;
            }
            let (number, body) = call.money.part(id, now, is_over)?;
            Some((call.money.clone(), number, body))
        };
        self.list().known.iter().filter_map(part).collect()
    }

    /// What a ticket comes to when its request opens no connection: it is checked, and takes nothing.
    pub fn check(&self, ticket: &str) -> Result<CallClaims, Refused> {
        let claims = self.read(ticket)?;
        Self::place(&self.list(), &claims, &self.config().calls).map(|(left, _)| left)
    }

    /// Checks a ticket before its connection is opened. That is the one connection this call opens in this second.
    pub fn admit(&self, ticket: &str) -> Result<CallClaims, Refused> {
        let claims = self.read(ticket)?;
        let mut list = self.list();
        let (left, _) = Self::place(&list, &claims, &self.config().calls)?;
        let now = Instant::now();
        if let Some(call) = list.known.get_mut(&claims.sid) {
            if now.saturating_duration_since(call.connected) < CONNECT_EVERY {
                return Err(Refused::TooSoon);
            }
            call.connected = now;
            return Ok(left);
        }
        list.tidy();
        let money = Money::of(claims.cents.unwrap_or(0));
        if claims.n > 1 {
            money.begins_in_the_middle();
        }
        money.translator_ticket(claims.translator, claims.iat);
        money.ticket_says(claims.languages());
        let new = Known {
            claims: claims.clone(),
            connected: now,
            clips_ms: Arc::default(),
            tries: self.purse.for_call(&claims.sub, &self.config().again),
            money,
            kinds: Kinds::default(),
            translated: Used::default(),
            viewed: Bucket::new(1, VIEWS_AT_ONCE, now),
            running: None,
        };
        list.known.insert(claims.sid, new);
        Ok(left)
    }

    /// Checks a newer ticket that came over the connection of the call `current`.
    pub(super) fn renew(&self, ticket: &str, current: &CallClaims) -> Result<CallClaims, Refused> {
        let claims = self.read(ticket)?;
        current.admits(&claims).map_err(Refused::Ticket)?;
        let mut list = self.list();
        let left = list.admit(&claims)?;
        if let Some(call) = list.known.get_mut(&claims.sid) {
            call.take(&claims);
        }
        Ok(left)
    }

    /// The server says that this call must stop: its sound goes now, the app is told, and none of these tickets opens it
    /// again, or opens it at all when the call is not known here yet.
    pub fn stop(&self, id: &str, tickets: Until) {
        let mut list = self.list();
        let before = list.mark(id).call.raise(tickets);
        if let Some(call) = list.known.get(id)
            && !before.takes(&call.claims)
            && tickets.takes(&call.claims)
        {
            call.tell(Control::Stop);
        }
    }

    /// The server took one right away from these tickets of this call. A name that stands for nothing here changes nothing. A
    /// call with no right left stops.
    pub fn take_right(&self, id: &str, tickets: Until, right: &str) {
        let Some(at) = Right::ALL.iter().position(|known| known.as_str() == right) else {
            return;
        };
        let mut list = self.list();
        let taken = list.mark(id);
        let before = taken.rights[at].raise(tickets);
        let taken = taken.clone();
        // The server says the same again and again. Once is enough.
        let Some(call) = list
            .known
            .get(id)
            .filter(|call| !before.takes(&call.claims) && tickets.takes(&call.claims))
        else {
            return;
        };
        if !call.claims.allows(Right::ALL[at]) {
            return;
        }
        match taken.left_of(call.claims.clone()) {
            Ok(left) => call.tell(Control::Rights(Box::new(left))),
            Err(_) => call.tell(Control::Stop),
        }
    }

    /// The server has no file for this call: it was deleted, or our user chose none. `file_v`: the choice that the call had
    /// when the server was asked. It counts for that one and those before it, whatever ticket brings them.
    ///
    /// It does not go by the time, as a right does. Our user may pick the next person right after the server has said it, and
    /// that is another choice. Should that person be gone too, the server says so again, and gives no pack for them.
    pub fn take_file(&self, id: &str, file_v: u64) {
        if file_v == 0 {
            return;
        }
        let mut list = self.list();
        let taken = list.mark(id);
        let before = taken.file;
        taken.file = before.max(file_v);
        // The server says the same again and again. Once is enough.
        if let Some(call) = list.known.get(id)
            && let Some((_, now)) = call.claims.file()
            && before < now
            && now <= file_v
        {
            call.tell(Control::NoFile);
        }
    }

    /// Whether this ticket has a file that the server has not taken away. A part that brings a file into a call asks first.
    pub fn may_have_file(&self, claims: &CallClaims) -> bool {
        let list = self.list();
        let gone = list.taken.get(&claims.sid).map_or(0, |taken| taken.file);
        claims.file().is_some_and(|(_, file_v)| file_v > gone)
    }

    /// The calls that run, each with what the server is asked about.
    pub(super) fn running(&self) -> Vec<(String, Asked)> {
        let list = self.list();
        let running = list.known.iter().filter(|(id, call)| {
            let stopped = list.taken.get(*id).map(|taken| taken.call);
            call.running.is_some() && !stopped.is_some_and(|until| until.takes(&call.claims))
        });
        running
            .map(|(id, call)| {
                let asked = Asked {
                    n: call.claims.n,
                    file_v: call.claims.file().map_or(0, |(_, file_v)| file_v),
                };
                (id.clone(), asked)
            })
            .collect()
    }

    /// The pages of the website at this address may read a call with their own ticket. Without one nobody reads.
    pub fn for_website(&self, address: &str) {
        let Ok(url) = Url::parse(address) else { return };
        let origin = url.origin();
        // A page without a website names itself "null", and so would an address that has none.
        if let Ok(name) = HeaderValue::from_str(&origin.ascii_serialization())
            && origin.is_tuple()
        {
            let _ = self.website.set(name);
        }
    }

    pub(crate) fn website(&self) -> Option<&HeaderValue> {
        self.website.get()
    }

    /// Lets a web page follow a running call, from message `from` on or from its beginning. Its ticket opens nothing else.
    pub fn view(&self, ticket: &str, from: Option<u64>) -> Result<Viewing, Refused> {
        let now = Instant::now();
        let claims = self.checked(ticket, |ticket| {
            self.tickets.verify_view(ticket, unix_now())
        })?;
        let mut list = self.list();
        // The server has stopped this call. A ticket that it signs later counts again.
        if list
            .taken
            .get(&claims.sid)
            .is_some_and(|taken| claims.iat <= taken.call.signed)
        {
            return Err(Refused::Stopped);
        }
        let call = list.known.get_mut(&claims.sid).ok_or(Refused::NotRunning)?;
        if (&call.claims.sub, &call.claims.ws) != (&claims.sub, &claims.ws) {
            return Err(Refused::Ticket(AuthError::WrongSession));
        }
        let running = call.running.as_ref().ok_or(Refused::NotRunning)?;
        if !call.viewed.take(1, now) {
            return Err(Refused::TooSoon);
        }
        // It ends with its ticket, on the second: a page renews it minutes before.
        let left = claims.exp.saturating_sub(unix_now());
        let until = now + Duration::from_secs(u64::try_from(left).unwrap_or(0));
        let (viewer, viewing) = self.viewers.page(from, until).ok_or(Refused::Busy)?;
        let sent = running.control.send(Control::View(Box::new(viewer)));
        sent.map(|()| viewing).map_err(|_| Refused::NotRunning)
    }

    /// The web pages whose connections are there.
    pub fn pages(&self) -> usize {
        self.viewers.count()
    }

    /// The bytes that wait for web pages.
    pub fn bytes_for_pages(&self) -> usize {
        self.viewers.held()
    }

    fn read(&self, ticket: &str) -> Result<CallClaims, Refused> {
        let claims = self.checked(ticket, |ticket| self.tickets.verify(ticket, unix_now()))?;
        if claims.allowed().is_empty() {
            Err(Refused::NothingAllowed)
        } else {
            Ok(claims)
        }
    }

    /// Checks a ticket of either kind. One with a key that is not known here makes the relay ask the server for its keys.
    fn checked<T>(
        &self,
        ticket: &str,
        verify: impl Fn(&str) -> Result<T, AuthError>,
    ) -> Result<T, Refused> {
        if self.tickets.count() == 0 {
            self.keys_wanted.notify_one();
            return Err(Refused::NoKeys);
        }
        verify(ticket).map_err(|error| {
            if error == AuthError::UnknownKey {
                self.keys_wanted.notify_one();
            }
            Refused::Ticket(error)
        })
    }

    /// Asks the server for the public keys, now and every 10 minutes, for as long as the switch is on. What the server
    /// cannot say changes nothing: the relay goes on with the keys it has. Keys in the relay's own settings stay.
    pub fn fetch_keys(self: &Arc<Self>, server: Arc<InternalApi>) {
        if !self.config().calls.keys.is_empty() {
            return;
        }
        let calls = self.clone();
        tokio::spawn(async move {
            let mut known = Instant::now();
            loop {
                if !calls.enabled() {
                    sleep(LOOK_AT_SWITCH).await;
                    continue;
                }
                let asked = Instant::now();
                let wait = calls.fetch_keys_once(&server, &mut known).await;
                let sooner = async {
                    sleep_until(asked + FETCH_KEYS_SOONER).await;
                    calls.keys_wanted.notified().await;
                };
                tokio::select! {
                    () = sleep(wait) => {}
                    () = sooner => {}
                }
            }
        });
    }

    /// Gives how long to wait for the next time. `known`: when the server named its keys last.
    async fn fetch_keys_once(&self, server: &InternalApi, known: &mut Instant) -> Duration {
        let reason = match server.call_keys().await {
            Ok(keys) if self.tickets.set_keys(&keys) => {
                *known = Instant::now();
                // Whoever wanted keys before has them now, if there are any.
                let _ = self.keys_wanted.notified().now_or_never();
                tracing::info!(event = "call_keys_fetched", keys = self.tickets.count());
                return FETCH_KEYS_EVERY;
            }
            Ok(_) => "no key in the answer could be read".to_owned(),
            Err(error) => error.to_string(),
        };
        if known.elapsed() >= KEYS_LAST {
            self.tickets.set_keys(&[]);
        }
        tracing::warn!(
            event = "call_keys_not_fetched",
            reason,
            keys = self.tickets.count()
        );
        FETCH_KEYS_AGAIN
    }

    /// What the ticket allows now, if it counts and there is a place for its call. `Some`: a waiting call of the same person
    /// that goes for it.
    fn place(
        list: &List,
        claims: &CallClaims,
        limits: &CallsConfig,
    ) -> Result<(CallClaims, Option<String>), Refused> {
        let left = list.admit(claims)?;
        let known = &list.known;
        if known
            .get(&claims.sid)
            .is_some_and(|call| call.running.is_some())
        {
            return Ok((left, None));
        }
        let running = || {
            known
                .iter()
                .filter_map(|(id, call)| Some((id, call, call.running.as_ref()?)))
        };
        let own = || running().filter(|(_, call, _)| call.claims.sub == claims.sub);
        if own().count() >= limits.calls_per_user {
            let waiting = own()
                .filter_map(|(id, _, running)| Some((running.waits_since?, id)))
                .min();
            return waiting
                .map(|(_, id)| (left, Some(id.clone())))
                .ok_or(Refused::TooManyCalls);
        }
        if running().count() >= limits.max_calls {
            return Err(Refused::Busy);
        }
        Ok((left, None))
    }

    /// Gives an open connection to its call, and starts the call when it does not run. The ticket is one that [`Calls::admit`]
    /// let in; what may have changed since then is checked again.
    pub fn connect(self: &Arc<Self>, claims: CallClaims, wire: Wire) {
        let mut list = self.list();
        let placed = Self::place(&list, &claims, &self.config().calls).and_then(|placed| {
            let there = self.enabled() && list.known.contains_key(&claims.sid);
            there.then_some(placed).ok_or(Refused::Busy)
        });
        let (claims, leaves) = match placed {
            Ok(placed) => placed,
            Err(refused) => {
                drop(list);
                tracing::warn!(target: "assist_relay::telemetry", event = "call_refused", reason = refused.reason());
                return wire.close(refused.close_code(), refused.code());
            }
        };
        if let Some(waiting) = leaves.and_then(|id| list.known.get_mut(&id)?.running.take()) {
            let _ = waiting.control.send(Control::End);
        }
        let id = claims.sid.clone();
        let Some(call) = list.known.get_mut(&id) else {
            return;
        };
        call.take(&claims);
        let mut attach = Control::Attach(Box::new((claims.clone(), wire)));
        if let Some(running) = &mut call.running {
            match running.control.send(attach) {
                Ok(()) => {
                    running.waits_since = None;
                    return;
                }
                // Its task has just ended: a new one starts.
                Err(mpsc::error::SendError(returned)) => attach = returned,
            }
        }
        let number = self.numbers.fetch_add(1, Ordering::Relaxed);
        let (control, orders) = mpsc::unbounded_channel();
        let _ = control.send(attach);
        call.running = Some(Running {
            waits_since: None,
            control,
            number,
        });
        let (clips_ms, tries) = (call.clips_ms.clone(), call.tries.clone());
        let (money, kinds) = (call.money.clone(), call.kinds.clone());
        let translated = call.translated.clone();
        drop(list);
        let place = Place {
            calls: self.clone(),
            id,
            number,
            clips_ms,
            tries,
            money,
            kinds,
            translated,
        };
        tokio::spawn(Call::new(place, claims, orders).run());
    }

    /// Asks every call to close its connection (1012) and end.
    pub fn shutdown(&self) {
        for call in self.list().known.values() {
            call.tell(Control::Shutdown);
        }
    }
}

/// A call's place in the list. It is given back when the call's task ends, also when it ends with an error.
#[derive(Debug)]
pub(super) struct Place {
    pub calls: Arc<Calls>,
    pub id: String,
    /// The sound that was heard again for this call: it goes on counting when the call ends and comes back.
    pub clips_ms: Arc<AtomicU64>,
    /// What this call may still use to listen again, in the same way.
    pub tries: Limit,
    /// And what everything but its captions may cost.
    pub money: Money,
    pub kinds: Kinds,
    pub translated: Used,
    number: u64,
}

impl Place {
    /// The app of this call left at `since`, or is back.
    pub fn waits(&self, since: Option<Instant>) {
        if let Some(running) = self.running(&mut self.calls.list()) {
            running.waits_since = since;
        }
    }

    fn running<'l>(&self, list: &'l mut List) -> Option<&'l mut Running> {
        let running = list.known.get_mut(&self.id)?.running.as_mut()?;
        (running.number == self.number).then_some(running)
    }

    /// Leaves the list. A connection that came at the same moment gets a new call.
    pub fn leave(&self, orders: &mut mpsc::UnboundedReceiver<Control>) {
        self.free();
        while let Ok(order) = orders.try_recv() {
            if let Control::Attach(attach) = order {
                let (claims, wire) = *attach;
                self.calls.connect(claims, wire);
            }
        }
    }

    fn free(&self) {
        let mut list = self.calls.list();
        if self.running(&mut list).is_some()
            && let Some(call) = list.known.get_mut(&self.id)
        {
            call.running = None;
            self.calls.ended.notify_one();
        }
    }
}

impl Drop for Place {
    fn drop(&mut self) {
        self.free();
    }
}

#[cfg(test)]
mod tests {
    use madad_sound::frame::{Format, Packet, write};
    use madad_sound::{Encoder, Side};
    use serde_json::{Value, json};
    use tokio::io::{AsyncReadExt, AsyncWriteExt};

    use super::super::ears::{Ask, Listening};
    use super::super::lines::Answer;
    use super::super::money::Payer;
    use super::super::numbers::{Job, Row};
    use super::super::ticket::{CALL_AUDIENCE, CallSigner};
    use super::*;

    #[derive(Debug)]
    struct Echo;

    impl Ears for Echo {
        fn hear(&self, ask: Ask) -> Listening {
            Box::pin(futures_util::stream::iter([Answer {
                of: "ear2",
                data: json!({"from_ms": ask.clip.from_ms()}),
                wrote: None,
            }]))
        }
    }

    /// A frame as a client sends it, with a mask of zeros.
    fn frame(first: u8, payload: &[u8]) -> Vec<u8> {
        [
            &[first, 0x80 | 126][..],
            &(payload.len() as u16).to_be_bytes(),
            &[0; 4],
            payload,
        ]
        .concat()
    }

    /// The clip of the first line breaks the thing that cuts it. The next line of the same call is heard as ever.
    #[tokio::test]
    async fn a_cut_that_breaks_costs_its_own_line_and_never_the_call() {
        let signer = CallSigner::new("key", &[7; 32]).unwrap();
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer.public()];
        let calls = Calls::with_cutter(
            Arc::new(Shared::new(config)),
            "echoledger",
            Arc::new(Echo),
            |ring, span, gone_ms| {
                assert!(span.from_ms >= 1_000, "a decoder that breaks");
                ring::cut(ring, span, gone_ms)
            },
        );
        let now = unix_now();
        let ticket = signer.sign(&json!({
            "iss": "echoledger", "aud": CALL_AUDIENCE, "sub": "1", "ws": "1", "sid": "c-1", "dev": "1", "n": 1, "jti": "t",
            "iat": now, "exp": now + 600, "rights": ["ear2"], "cents": 50
        }));
        let (mut app, far) = tokio::io::duplex(1024 * 1024);
        calls.connect(calls.admit(&ticket).unwrap(), Wire::new(Box::new(far)));

        let say = |kind: &str, data: Value| {
            let message =
                json!({"v": 1, "seq": 1, "type": kind, "call": "c_1", "at_ms": 0, "data": data});
            frame(0x81, message.to_string().as_bytes())
        };
        let line = |id: &str, start_ms: u64| {
            let message = json!({"type": "job", "do": "second_ear", "call": "c_1", "at_ms": 0,
                "data": {"line_id": id, "side": "them", "start_ms": start_ms, "end_ms": start_ms + 500, "heard": "words"}});
            frame(0x81, message.to_string().as_bytes())
        };
        let mut sent = say("call.state", json!({"state": "live", "checks": "on"}));
        let mut encoder = Encoder::new(Format::Opus).unwrap();
        for start_ms in (0..3_000).step_by(100) {
            let packets: Vec<Packet> = (0..5)
                .map(|_| {
                    Packet::new(Format::Opus, encoder.encode(&[100; 320]).unwrap().as_ref())
                        .unwrap()
                })
                .collect();
            sent.extend(frame(
                0x82,
                write(Side::Them, start_ms, &packets).unwrap().as_ref(),
            ));
        }
        sent.extend(line("them-1", 500));
        sent.extend(line("them-2", 1_500));
        app.write_all(&sent).await.unwrap();

        let mut said = String::new();
        let mut bytes = [0; 4096];
        while !said.contains("them-2") {
            let read = tokio::time::timeout(Duration::from_secs(20), app.read(&mut bytes))
                .await
                .expect("an answer")
                .unwrap();
            assert!(read > 0, "the call ended: {said}");
            said.push_str(&String::from_utf8_lossy(&bytes[..read]));
        }
        let broken = json!({"type": "result", "call": "c_1", "line_id": "them-1", "text": "words", "of": "ear2", "data": {"no_clip": "busy"}});
        let heard = json!({"type": "result", "call": "c_1", "line_id": "them-2", "text": "words", "of": "ear2", "data": {"from_ms": 1_200}});
        let read = |wanted: &Value| {
            said.split('\u{fffd}')
                .filter_map(|part| part.find('{').map(|at| &part[at..]))
                .any(|part| {
                    serde_json::Deserializer::from_str(part)
                        .into_iter::<Value>()
                        .next()
                        .and_then(Result::ok)
                        .as_ref()
                        == Some(wanted)
                })
        };
        assert!(read(&broken) && read(&heard), "{said}");
        assert_eq!(calls.len(), 1);
    }

    /// Nothing can be cut, because other calls have all the places: the lines that are ready wait half a second together,
    /// not one after the other, and the call hears its end right after.
    #[tokio::test(start_paused = true)]
    async fn lines_that_get_no_turn_to_be_cut_are_busy_together() {
        let signer = CallSigner::new("key", &[7; 32]).unwrap();
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer.public()];
        let calls = Calls::new(Arc::new(Shared::new(config)), "echoledger", Arc::new(Echo));
        let now = unix_now();
        let ticket = signer.sign(&json!({
            "iss": "echoledger", "aud": CALL_AUDIENCE, "sub": "1", "ws": "1", "sid": "c-1", "dev": "1", "n": 1, "jti": "t",
            "iat": now, "exp": now + 600, "rights": ["ear2"], "cents": 50
        }));
        let _taken = calls.cuts.clone().acquire_many_owned(2).await.unwrap();
        let (mut app, far) = tokio::io::duplex(1024 * 1024);
        calls.connect(calls.admit(&ticket).unwrap(), Wire::new(Box::new(far)));

        let say = |message: Value| frame(0x81, message.to_string().as_bytes());
        let state = |state: &str| {
            say(
                json!({"type": "call.state", "call": "c_1", "at_ms": 0, "data": {"state": state, "checks": "on"}}),
            )
        };
        let mut sent = state("live");
        for n in 0..20 {
            sent.extend(say(json!({"type": "job", "do": "second_ear", "call": "c_1", "at_ms": 0,
                "data": {"line_id": format!("them-{n}"), "side": "them", "start_ms": 0, "end_ms": 500, "heard": "words"}})));
        }
        app.write_all(&sent).await.unwrap();
        // Their sound does not come: after a second all of them are heard as they are.
        let started = Instant::now();
        sleep(Duration::from_millis(1_100)).await;
        app.write_all(&state("ended")).await.unwrap();
        let mut said = Vec::new();
        app.read_to_end(&mut said).await.unwrap();
        let said = String::from_utf8_lossy(&said);
        assert_eq!(said.matches(r#"{"no_clip":"busy"}"#).count(), 20, "{said}");
        assert!(
            started.elapsed() < Duration::from_secs(2),
            "{:?}",
            started.elapsed()
        );
    }

    /// A call comes back with a newer ticket after its last one was over and others came meanwhile.
    #[tokio::test(start_paused = true)]
    async fn a_call_that_was_away_gets_no_second_amount() {
        let signer = CallSigner::new("key", &[7; 32]).unwrap();
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer.public()];
        let calls = Calls::new(Arc::new(Shared::new(config)), "echoledger", Arc::new(Echo));
        let ticket = |call: &str, n: u64| {
            let now = unix_now();
            signer.sign(&json!({
                "iss": "echoledger", "aud": CALL_AUDIENCE, "sub": "1", "ws": "1", "sid": call, "dev": "1", "n": n,
                "jti": format!("t-{n}"), "iat": now, "exp": now + 600, "rights": ["ear2"], "cents": 50
            }))
        };
        let row = Row {
            language: "en",
            engine: "mai-2.5",
            job: Job::Ear2,
        };
        for (id, spends) in [("c-1", 500_000), ("c-2", 0), ("c-3", 1)] {
            calls.admit(&ticket(id, 1)).unwrap();
            drop(calls.list().known[id].money.hold(row, spends));
        }
        let ended = |id: &str, hours: i64| {
            let over = unix_now() - hours * 3600;
            calls.list().known.get_mut(id).unwrap().claims.exp = over;
        };
        ended("c-1", 23);
        ended("c-2", 23);
        ended("c-3", 25);
        calls.admit(&ticket("c-4", 1)).unwrap();
        let mut left: Vec<String> = calls.list().known.keys().cloned().collect();
        left.sort_unstable();
        assert_eq!(left, ["c-1", "c-4"], "nothing is kept for ever");

        tokio::time::advance(CONNECT_EVERY).await;
        let claims = calls.admit(&ticket("c-1", 2)).unwrap();
        let (_app, far) = tokio::io::duplex(1024);
        calls.connect(claims, Wire::new(Box::new(far)));
        let money = calls.list().known["c-1"].money.clone();
        assert_eq!(money.used(), 500_000);
        let more = money.hold(row, 1);
        assert!(more.is_none(), "the same amount for the same call");
    }

    /// The same for the money of its translator, also when that is all the call has spent.
    #[tokio::test(start_paused = true)]
    async fn a_translator_that_was_away_gets_no_second_amount() {
        let signer = CallSigner::new("key", &[7; 32]).unwrap();
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer.public()];
        let calls = Calls::new(Arc::new(Shared::new(config)), "echoledger", Arc::new(Echo));
        let ticket = |call: &str, n: u64| {
            let now = unix_now();
            signer.sign(&json!({
                "iss": "echoledger", "aud": CALL_AUDIENCE, "sub": "1", "ws": "1", "sid": call, "dev": "1", "n": n,
                "jti": format!("t-{n}"), "iat": now, "exp": now + 600, "rights": ["translate", "every_line"], "cents": 150, "translator": {"cents": 60, "ar_ur": 120}
            }))
        };
        let row = Row {
            language: "ur",
            engine: "gpt-6-luna",
            job: Job::Translation,
        };
        for (id, spends) in [("c-1", 600_000), ("c-2", 0), ("c-3", 1)] {
            calls.admit(&ticket(id, 1)).unwrap();
            drop(calls.list().known[id].money.hold_translation(row, spends, Payer::Second));
        }
        for (id, hours) in [("c-1", 23), ("c-2", 23), ("c-3", 25)] {
            calls.list().known.get_mut(id).unwrap().claims.exp = unix_now() - hours * 3600;
        }
        calls.admit(&ticket("c-4", 1)).unwrap();
        let mut left: Vec<String> = calls.list().known.keys().cloned().collect();
        left.sort_unstable();
        assert_eq!(left, ["c-1", "c-4"], "nothing is kept for ever");

        tokio::time::advance(CONNECT_EVERY).await;
        let claims = calls.admit(&ticket("c-1", 2)).unwrap();
        let (_app, far) = tokio::io::duplex(1024);
        calls.connect(claims, Wire::new(Box::new(far)));
        let money = calls.list().known["c-1"].money.clone();
        assert_eq!((money.used_by_translator(), money.used()), (Some(600_000), 0));
        assert!(money.hold_translation(row, 1, Payer::Second).is_none(), "the same amount for the same call");
    }

    #[test]
    fn marks_go_with_the_last_ticket_they_are_for_and_are_never_more_than_their_ceiling() {
        let mut list = List::default();
        for n in 0..=MAX_MARKED {
            list.mark(&format!("c-{n}")).call = Until { n: 1, signed: 0 };
            // The later the mark, the longer it is needed.
            let until = unix_now() + i64::try_from(n).unwrap();
            list.taken.get_mut(&format!("c-{n}")).unwrap().until = until;
        }
        assert_eq!(list.taken.len(), MAX_MARKED);
        assert!(!list.taken.contains_key("c-0") && list.taken.contains_key("c-1"));
        for taken in list.taken.values_mut() {
            taken.until = unix_now() - 1;
        }
        list.mark("c-new").call = Until { n: 1, signed: 0 };
        list.tidy();
        assert_eq!(list.taken.keys().collect::<Vec<_>>(), ["c-new"]);
    }
}
