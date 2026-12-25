//! The list of the calls: whose they are, what their newest tickets allow, and the way to the task of each one that runs.
//! No sound and no words are in it.

use std::collections::HashMap;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex, MutexGuard, OnceLock, PoisonError};
use std::time::Duration;

use futures_util::FutureExt;
use madad_engines::again::Limit;
use tokio::sync::{Notify, Semaphore, mpsc};
use tokio::time::{Instant, sleep, sleep_until};

use super::again::Purse;
use super::call::{Call, Control};
use super::ears::Ears;
use super::limits::Meter;
use super::money::Money;
use super::ring::{self, Cutter};
use super::ticket::{CallClaims, CallVerifier};
use super::wire::Wire;
use crate::auth::{AuthError, LEEWAY_SECS};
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
        }
    }

    pub fn message(self) -> &'static str {
        match self {
            Refused::Ticket(_) | Refused::Stopped => "This ticket is not valid. Ask for a new one.",
            Refused::NothingAllowed => "The checks are not part of this plan.",
            Refused::NoKeys | Refused::TooSoon | Refused::TooManyCalls | Refused::Busy => {
                super::call::PAUSED
            }
        }
    }

    /// The close code when the connection was already open.
    fn close_code(self) -> u16 {
        match self {
            Refused::Ticket(_) | Refused::Stopped | Refused::NothingAllowed => close::TOKEN_EXPIRED,
            Refused::NoKeys | Refused::TooSoon | Refused::TooManyCalls | Refused::Busy => {
                close::SERVICE_RESTART
            }
        }
    }
}

/// A call, from its first ticket until its newest one ends, also when the call itself is over: the same ticket can come
/// back until then. One that spent money stays a day longer.
#[derive(Debug)]
struct Known {
    /// Its newest ticket, without the rights the server took away since. An older one does not count any more.
    claims: CallClaims,
    /// The server stopped it, for this ticket and all before it.
    stopped: bool,
    /// When it opened its last connection.
    connected: Instant,
    /// The sound that was heard again for it, in milliseconds.
    clips_ms: Arc<AtomicU64>,
    /// What it may still use to listen again.
    tries: Limit,
    /// What its tickets let everything but the captions cost.
    money: Money,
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
    /// Whether this ticket still counts, and with what it allows now.
    fn admit(&self, claims: &CallClaims) -> Result<CallClaims, Refused> {
        self.claims.admits(claims).map_err(Refused::Ticket)?;
        if claims.n > self.claims.n {
            Ok(claims.clone())
        } else if self.stopped {
            Err(Refused::Stopped)
        } else {
            Ok(self.claims.clone())
        }
    }

    /// From now on this ticket counts, which [`Known::admit`] let in. A newer one says anew what the call may do.
    fn take(&mut self, claims: &CallClaims) {
        if claims.n > self.claims.n {
            self.claims = claims.clone();
            self.stopped = false;
            self.money.ticket(claims.cents, claims.iat);
        }
    }

    fn tell(&self, order: Control) {
        if let Some(running) = &self.running {
            let _ = running.control.send(order);
        }
    }
}

type List = HashMap<String, Known>;

/// The calls that run on this relay.
#[derive(Debug)]
pub struct Calls {
    config: Arc<Shared<RelayConfig>>,
    tickets: CallVerifier,
    /// Somebody came with a ticket whose key is not known here.
    keys_wanted: Notify,
    pub(super) ears: Arc<dyn Ears>,
    /// The bytes of sound all calls hold together.
    pub(super) held: Arc<Meter>,
    pub(super) cuts: Arc<Semaphore>,
    pub(super) cutter: Cutter,
    known: Mutex<List>,
    numbers: AtomicU64,
    /// What all calls may use to listen again.
    purse: Purse,
    /// Where the numbers of the calls go ([`super::numbers`]).
    pub(super) server: OnceLock<Arc<InternalApi>>,
    /// A call has ended.
    pub(super) ended: Notify,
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

    pub(super) fn with_cutter(
        config: Arc<Shared<RelayConfig>>,
        issuer: impl Into<String>,
        ears: Arc<dyn Ears>,
        cutter: Cutter,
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
            held: Meter::for_all(limits.all_calls_bytes),
            cuts: Arc::new(Semaphore::new(limits.cuts_at_once)),
            cutter,
            known: Mutex::default(),
            numbers: AtomicU64::new(1),
            purse,
            server: OnceLock::new(),
            ended: Notify::new(),
        })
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
        self.known()
            .values()
            .filter(|known| known.running.is_some())
            .count()
    }

    pub fn is_empty(&self) -> bool {
        self.len() == 0
    }

    fn known(&self) -> MutexGuard<'_, List> {
        // A panic while holding the lock leaves plain data behind; carry on with it.
        self.known.lock().unwrap_or_else(PoisonError::into_inner)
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
        self.known().iter().filter_map(part).collect()
    }

    /// Checks a ticket before the connection is opened.
    pub fn admit(&self, ticket: &str) -> Result<CallClaims, Refused> {
        if self.tickets.count() == 0 {
            self.keys_wanted.notify_one();
            return Err(Refused::NoKeys);
        }
        let claims = self.check(ticket)?;
        let mut known = self.known();
        let (claims, _) = Self::place(&known, &claims, &self.config().calls)?;
        let now = Instant::now();
        if let Some(call) = known.get_mut(&claims.sid) {
            if now.saturating_duration_since(call.connected) < CONNECT_EVERY {
                return Err(Refused::TooSoon);
            }
            call.connected = now;
            return Ok(claims);
        }
        // Those whose last ticket is over go: only a newer one can bring them back.
        let over = unix_now() - LEEWAY_SECS;
        known.retain(|_, call| {
            let spent = if call.money.used() > 0 {
                MONEY_LASTS
            } else {
                0
            };
            call.running.is_some() || call.claims.exp >= over - spent
        });
        let new = Known {
            claims: claims.clone(),
            stopped: false,
            connected: now,
            clips_ms: Arc::default(),
            tries: self.purse.for_call(&claims.sub, &self.config().again),
            money: Money::of(claims.cents.unwrap_or(0)),
            running: None,
        };
        known.insert(claims.sid.clone(), new);
        Ok(claims)
    }

    /// Checks a newer ticket that came over the connection of the call `current`.
    pub(super) fn renew(&self, ticket: &str, current: &CallClaims) -> Result<CallClaims, Refused> {
        let claims = self.check(ticket)?;
        current.admits(&claims).map_err(Refused::Ticket)?;
        let mut known = self.known();
        let Some(call) = known.get_mut(&claims.sid) else {
            return Ok(claims);
        };
        let claims = call.admit(&claims)?;
        call.take(&claims);
        Ok(claims)
    }

    /// The server says that this call must stop: its sound goes now, the app is told, and no ticket up to number `n` opens it
    /// again. A newer ticket that came meanwhile was given out after the server knew.
    pub fn stop(&self, id: &str, n: u64) {
        if let Some(call) = self
            .known()
            .get_mut(id)
            .filter(|call| call.claims.n <= n && !call.stopped)
        {
            call.stopped = true;
            call.tell(Control::Stop);
        }
    }

    /// The server took one right away, from all tickets of this call up to number `n`. A name that stands for nothing here
    /// changes nothing. A call with no right left stops.
    pub fn take_right(&self, id: &str, n: u64, right: &str) {
        let mut known = self.known();
        let Some(call) = known.get_mut(id).filter(|call| call.claims.n <= n) else {
            return;
        };
        let before = call.claims.allowed();
        if let Some(names) = &mut call.claims.rights {
            names.retain(|name| name != right);
        }
        let left = call.claims.allowed();
        if left.is_empty() {
            drop(known);
            self.stop(id, n);
        } else if left != before {
            call.tell(Control::Rights(Box::new(call.claims.clone())));
        }
    }

    fn check(&self, ticket: &str) -> Result<CallClaims, Refused> {
        let claims = self.tickets.verify(ticket, unix_now()).map_err(|error| {
            if error == AuthError::UnknownKey {
                self.keys_wanted.notify_one();
            }
            Refused::Ticket(error)
        })?;
        if claims.allowed().is_empty() {
            Err(Refused::NothingAllowed)
        } else {
            Ok(claims)
        }
    }

    /// Asks the server for the public keys, now and every 10 minutes, for as long as the switch is on. What the server
    /// cannot say changes nothing: the relay goes on with the keys it has. Keys in the relay's own settings stay.
    pub fn fetch_keys(self: &Arc<Self>, server: InternalApi) {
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
        known: &List,
        claims: &CallClaims,
        limits: &CallsConfig,
    ) -> Result<(CallClaims, Option<String>), Refused> {
        let claims = match known.get(&claims.sid) {
            Some(call) => {
                let claims = call.admit(claims)?;
                if call.running.is_some() {
                    return Ok((claims, None));
                }
                claims
            }
            None => claims.clone(),
        };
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
                .map(|(_, id)| (claims, Some(id.clone())))
                .ok_or(Refused::TooManyCalls);
        }
        if running().count() >= limits.max_calls {
            return Err(Refused::Busy);
        }
        Ok((claims, None))
    }

    /// Gives an open connection to its call, and starts the call when it does not run. The ticket is one that [`Calls::admit`]
    /// let in; what may have changed since then is checked again.
    pub fn connect(self: &Arc<Self>, claims: CallClaims, wire: Wire) {
        let mut known = self.known();
        let placed = Self::place(&known, &claims, &self.config().calls).and_then(|placed| {
            let there = self.enabled() && known.contains_key(&claims.sid);
            there.then_some(placed).ok_or(Refused::Busy)
        });
        let (claims, leaves) = match placed {
            Ok(placed) => placed,
            Err(refused) => {
                drop(known);
                tracing::warn!(target: "assist_relay::telemetry", event = "call_refused", reason = refused.reason());
                return wire.close(refused.close_code(), refused.code());
            }
        };
        if let Some(waiting) = leaves.and_then(|id| known.get_mut(&id)?.running.take()) {
            let _ = waiting.control.send(Control::End);
        }
        let id = claims.sid.clone();
        let Some(call) = known.get_mut(&id) else {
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
        let money = call.money.clone();
        drop(known);
        let place = Place {
            calls: self.clone(),
            id,
            number,
            clips_ms,
            tries,
            money,
        };
        tokio::spawn(Call::new(place, claims, orders).run());
    }

    /// Asks every call to close its connection (1012) and end.
    pub fn shutdown(&self) {
        for call in self.known().values() {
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
    number: u64,
}

impl Place {
    /// The app of this call left at `since`, or is back.
    pub fn waits(&self, since: Option<Instant>) {
        if let Some(running) = self.running(&mut self.calls.known()) {
            running.waits_since = since;
        }
    }

    fn running<'l>(&self, known: &'l mut List) -> Option<&'l mut Running> {
        let running = known.get_mut(&self.id)?.running.as_mut()?;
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
        let mut known = self.calls.known();
        if self.running(&mut known).is_some()
            && let Some(call) = known.get_mut(&self.id)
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
                json!({"v": 1, "seq": 1, "type": kind, "call": "c-1", "at_ms": 0, "data": data});
            frame(0x81, message.to_string().as_bytes())
        };
        let line = |id: &str, start_ms: u64| {
            let message = json!({"type": "job", "do": "second_ear", "call": "c-1", "at_ms": 0,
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
        let broken = json!({"type": "result", "call": "c-1", "line_id": "them-1", "text": "words", "of": "ear2", "data": {"no_clip": "busy"}});
        let heard = json!({"type": "result", "call": "c-1", "line_id": "them-2", "text": "words", "of": "ear2", "data": {"from_ms": 1_200}});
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
                json!({"type": "call.state", "call": "c-1", "at_ms": 0, "data": {"state": state, "checks": "on"}}),
            )
        };
        let mut sent = state("live");
        for n in 0..20 {
            sent.extend(say(json!({"type": "job", "do": "second_ear", "call": "c-1", "at_ms": 0,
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
            drop(calls.known()[id].money.hold(row, spends));
        }
        let ended = |id: &str, hours: i64| {
            let over = unix_now() - hours * 3600;
            calls.known().get_mut(id).unwrap().claims.exp = over;
        };
        ended("c-1", 23);
        ended("c-2", 23);
        ended("c-3", 25);
        calls.admit(&ticket("c-4", 1)).unwrap();
        let mut left: Vec<String> = calls.known().keys().cloned().collect();
        left.sort_unstable();
        assert_eq!(left, ["c-1", "c-4"], "nothing is kept for ever");

        tokio::time::advance(CONNECT_EVERY).await;
        let claims = calls.admit(&ticket("c-1", 2)).unwrap();
        let (_app, far) = tokio::io::duplex(1024);
        calls.connect(claims, Wire::new(Box::new(far)));
        let money = calls.known()["c-1"].money.clone();
        assert_eq!(money.used(), 500_000);
        let more = money.hold(row, 1);
        assert!(more.is_none(), "the same amount for the same call");
    }
}
