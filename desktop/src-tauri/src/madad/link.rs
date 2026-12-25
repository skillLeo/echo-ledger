//! What a call says to the relay beside its sound, and what comes back (services/assist-relay/PROTOCOL.md, "The sound of a
//! call"). [`Way`] stands between the two: the record of the call puts its messages and jobs in ([`super::relay::Link`]),
//! the sender takes them out between two pieces of sound ([`Talk`]), and the relay's results go to the record's door.
//!
//! - Nobody waits here. Each side holds the lock for a moment and does nothing slow under it. What can't go in time is
//!   dropped and counted; the record ends such a line by itself.
//! - The messages go as they are. The first one on every connection is a `call.state` of the record that runs: the relay
//!   takes the name of the call from it, and takes no sound before it.
//! - While nobody wants the call checked (checks off, or no captions), the relay hears only what the call is at, and no
//!   line, name or job of it.
//! - A result is passed on only when it names the record that runs. Whether its line is still there and still says the same
//!   is the record's to judge.
//! - When the relay is away, pauses, or can't hear a line again, the record is told at once, so that nobody waits for it. No
//!   fact becomes clear because of it.
//!
//! No clock of its own, no network, nothing of Tauri. No word of a call, no name and no ticket is ever written to a log.

use std::collections::VecDeque;
use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use madad_record::input::{Name, Relay};
use madad_record::keeper::Now;
use madad_record::output::{Message, Out};
use madad_record::record::{Captions, Checks, Moment, Sides};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tokio::sync::Notify;

use super::door::{Door, FromRelay, Order};
use crate::hearing::sender::{Next, Sound, Talk};

/// The longest text the relay takes. A longer one would close the connection.
const MAX_TEXT: usize = 64 * 1024;
/// So many texts wait before the words of moving lines are left out: they come ten times a second, and each stands for all
/// before it.
const FEW: usize = 16;
/// So many wait at most.
const MOST: usize = 256;
/// A text that waited for this long is of no use to anybody: the line it speaks of has settled by itself.
const TOO_LATE: Duration = Duration::from_secs(5);

/// What became of the texts of one call. Only numbers.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Counts {
    pub sent: u64,
    /// Not sent: too much waited, it waited too long, or it was too long itself.
    pub dropped: u64,
    /// Results that went to the record.
    pub results: u64,
    /// Lines the relay could not hear again, and jobs it does not do.
    pub unheard: u64,
    /// Results for another record, and messages nobody can read.
    pub unread: u64,
}

/// How far the connection is.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Stage {
    Away,
    /// The relay is there and has not heard yet what is recorded: only a `call.state` goes.
    Greets,
    Open,
}

/// What a `call.state` says, as far as it matters here.
#[derive(Clone, Copy, PartialEq, Eq)]
struct State {
    moment: Moment,
    captions: Captions,
    checks: Checks,
}

impl State {
    /// The call is recorded and somebody wants it checked. Without captions there is no line to check.
    fn is_wanted(self) -> bool {
        self.captions != Captions::Off && self.checks != Checks::Off && self.moment != Moment::Ended
    }

    fn is_recorded(self) -> bool {
        matches!(self.moment, Moment::Before | Moment::Live)
    }
}

/// What a text is about.
#[derive(Clone, Copy, PartialEq, Eq)]
enum About {
    /// What the call is at: it always goes, because the relay has to know when it may take no more sound.
    State(State),
    /// A newer ticket: it goes too, or the connection ends with the old one.
    Ticket,
    /// The lines, the names and the jobs of the call: these can be left out.
    Call,
}

struct Text {
    json: String,
    at: Instant,
    about: About,
}

struct Inner {
    stage: Stage,
    texts: VecDeque<Text>,
    /// The newest state of the call, and the message it stood in.
    state: Option<(State, Arc<str>)>,
    /// What the relay heard last on this connection.
    told: Option<State>,
    /// The relay takes sound with this ticket. It has to say so: silence is a no.
    takes_sound: bool,
    names: Vec<Name>,
    /// Where the recording was, and when.
    at: (u64, Instant),
    counts: Counts,
}

/// The way between the record of one call and the relay. A record that begins again after a fault has another name, and gets
/// a way and a connection of its own.
pub struct Way {
    /// The record's own name of the call (`c_…`): the `call` of every message.
    call: Arc<str>,
    inner: Mutex<Inner>,
    news: Notify,
    door: Door,
}

/// One message to the relay that is not the record's own.
#[derive(Serialize)]
struct Ours<'a, T> {
    #[serde(rename = "type")]
    kind: &'static str,
    call: &'a str,
    at_ms: u64,
    #[serde(flatten)]
    what: T,
}

#[derive(Deserialize)]
struct Said {
    #[serde(rename = "type")]
    kind: String,
    call: Option<String>,
    sound: Option<bool>,
    resumed: Option<bool>,
    state: Option<String>,
    line_id: Option<String>,
    text: Option<String>,
    of: Option<String>,
    data: Option<Value>,
    #[serde(rename = "do")]
    job: Option<String>,
    fact_id: Option<String>,
    round: Option<u32>,
}

impl Way {
    /// For the record `call`; what the relay says about it goes to `door`.
    pub fn new(call: Arc<str>, door: Door) -> Self {
        let inner = Inner {
            stage: Stage::Away,
            texts: VecDeque::new(),
            state: None,
            told: None,
            takes_sound: true,
            names: Vec::new(),
            at: (0, Instant::now()),
            counts: Counts::default(),
        };
        Self { call, inner: Mutex::new(inner), news: Notify::new(), door }
    }

    fn lock(&self) -> MutexGuard<'_, Inner> {
        self.inner.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The names of this call, the likeliest first. The newest list counts, and every connection gets it.
    pub fn names(&self, names: Vec<Name>) {
        let mut inner = self.lock();
        inner.names = names;
        inner.put_names(&self.call);
        drop(inner);
        self.news.notify_one();
    }

    /// Takes what the record gives out ([`super::relay::Link::give`]). `false`: the relay is away.
    pub fn give(&self, now: Now, out: &Out) -> bool {
        let mut inner = self.lock();
        inner.at = (now.rec_ms, Instant::now());
        match out {
            Out::Send(message) => inner.message(&self.call, message),
            Out::Do(job) if inner.stage == Stage::Open && inner.is_wanted() => inner.ours(&self.call, "job", now.rec_ms, job),
            Out::Do(_) if inner.stage == Stage::Greets => inner.counts.dropped += 1,
            Out::Do(_) => {}
        }
        let is_there = inner.stage != Stage::Away;
        drop(inner);
        self.news.notify_one();
        is_there
    }

    /// The sides of the call, when `out` is a state of it.
    pub fn sides(out: &Out) -> Option<Sides> {
        #[derive(Deserialize)]
        struct Whole {
            data: Data,
        }
        #[derive(Deserialize)]
        struct Data {
            sides: Sides,
        }
        match out {
            Out::Send(message) if message.kind == "call.state" => serde_json::from_str::<Whole>(&message.json).ok().map(|whole| whole.data.sides),
            _ => None,
        }
    }

    /// The last message of the call was given.
    pub fn is_over(&self) -> bool {
        self.lock().state.as_ref().is_some_and(|(state, _)| state.moment == Moment::Ended)
    }

    pub fn counts(&self) -> Counts {
        self.lock().counts
    }

    fn tell(&self, says: FromRelay) {
        self.door.put(Order::Relay { call: self.call.clone(), says });
    }
}

impl Inner {
    fn message(&mut self, call: &str, message: &Message) {
        let state = (message.kind == "call.state").then(|| state_in(message)).flatten();
        let was_wanted = self.is_wanted();
        if let Some(state) = state {
            self.state = Some((state, message.json.clone()));
        }
        match (self.stage, state) {
            (Stage::Away, _) => {}
            (Stage::Open, Some(state)) => {
                if !state.is_wanted() {
                    self.texts.retain(|text| text.about != About::Call);
                }
                self.put(message.json.to_string(), About::State(state));
                if !was_wanted {
                    self.put_names(call);
                }
            }
            (Stage::Open, None) if !was_wanted => {}
            // Too many of them only make the rest late.
            (Stage::Open, None) if message.kind == "line.words" && self.texts.len() >= FEW => self.counts.dropped += 1,
            (Stage::Open, None) => self.put(message.json.to_string(), About::Call),
            // The record still says "paused" because the relay was away, and says "on" as soon as it knows better.
            (Stage::Greets, Some(state)) if state.checks != Checks::Paused => self.greet(call, message.json.to_string(), state),
            (Stage::Greets, _) => self.counts.dropped += 1,
        }
    }

    /// The first message of a connection, and the names behind it.
    fn greet(&mut self, call: &str, json: String, state: State) {
        self.stage = Stage::Open;
        self.put(json, About::State(state));
        self.put_names(call);
    }

    /// Somebody wants the call checked. Before its first state nobody has said otherwise.
    fn is_wanted(&self) -> bool {
        self.state.as_ref().is_none_or(|(state, _)| state.is_wanted())
    }

    fn put_names(&mut self, call: &str) {
        // A call without names is usual, and so is a relay that has none of it yet.
        if self.stage != Stage::Open || !self.is_wanted() || self.names.is_empty() {
            return;
        }
        let names = json!({"data": {"names": self.names}});
        self.ours(call, "names", self.now_ms(), names);
    }

    fn ours(&mut self, call: &str, kind: &'static str, at_ms: u64, what: impl Serialize) {
        let about = if kind == "ticket" { About::Ticket } else { About::Call };
        match serde_json::to_string(&Ours { kind, call, at_ms, what }) {
            Ok(json) => self.put(json, about),
            Err(_) => self.counts.dropped += 1,
        }
    }

    /// Where the recording is now: the relay measures the sound that comes against it.
    fn now_ms(&self) -> u64 {
        let runs = self.state.as_ref().is_some_and(|(state, _)| state.is_recorded());
        let since = if runs { self.at.1.elapsed().as_millis() } else { 0 };
        self.at.0.saturating_add(u64::try_from(since).unwrap_or(u64::MAX))
    }

    fn put(&mut self, json: String, about: About) {
        if json.len() > MAX_TEXT || (about == About::Call && self.texts.len() >= MOST) {
            self.counts.dropped += 1;
            return;
        }
        self.texts.push_back(Text { json, at: Instant::now(), about });
    }

    fn drop_texts(&mut self) {
        self.counts.dropped += self.texts.len() as u64;
        self.texts.clear();
    }

    /// The texts that waited too long go.
    fn prune(&mut self) {
        while self.texts.front().is_some_and(|text| text.about == About::Call && text.at.elapsed() >= TOO_LATE) {
            self.texts.pop_front();
            self.counts.dropped += 1;
        }
    }
}

impl Talk for Way {
    fn sound(&self) -> Sound {
        let inner = self.lock();
        if !inner.is_wanted() || !inner.takes_sound {
            return Sound::Unwanted;
        }
        match inner.told {
            Some(told) if told.is_recorded() && told.checks == Checks::On => Sound::Goes,
            _ => Sound::Waits,
        }
    }

    fn next(&self) -> Next {
        let mut inner = self.lock();
        inner.prune();
        match inner.texts.front() {
            None => Next::Nothing,
            Some(Text { about: About::State(state), .. }) if !state.is_recorded() => Next::AfterSound,
            Some(_) => Next::Text,
        }
    }

    fn take(&self) -> Option<String> {
        let mut inner = self.lock();
        let text = inner.texts.pop_front()?;
        if let About::State(state) = text.about {
            inner.told = Some(state);
        }
        inner.counts.sent += 1;
        Some(text.json)
    }

    fn news(&self) -> &Notify {
        &self.news
    }

    fn ready(&self, message: &str) {
        let said = serde_json::from_str::<Said>(message).ok();
        let resumed = said.as_ref().and_then(|said| said.resumed) == Some(true);
        let mut inner = self.lock();
        inner.drop_texts();
        (inner.stage, inner.told) = (Stage::Greets, None);
        inner.takes_sound = said.and_then(|said| said.sound).unwrap_or(false);
        // The record says by itself that the checks are on again, and that is the first message. Checks that our user
        // switched off stay off, so it says nothing: the relay hears it from here, and lets go of what it still has.
        if let Some((state, json)) = inner.state.clone().filter(|(state, _)| state.checks == Checks::Off) {
            inner.greet(&self.call, json.to_string(), state);
        }
        drop(inner);
        self.tell(FromRelay::Is(if resumed { Relay::On } else { Relay::New }));
    }

    fn heard(&self, message: &str) {
        let Some(said) = serde_json::from_str::<Said>(message).ok().filter(|_| message.len() <= MAX_TEXT) else {
            self.lock().counts.unread += 1;
            return;
        };
        let mut inner = self.lock();
        let is_ours = said.call.as_deref() == Some(&*self.call);
        let says = match (said.kind.as_str(), said.state.as_deref()) {
            ("result" | "not_here", _) => match is_ours.then(|| result(said)) {
                Some(Read::Result(json)) => {
                    inner.counts.results += 1;
                    Some(FromRelay::Result(json))
                }
                Some(Read::Unheard(json)) => {
                    inner.counts.unheard += 1;
                    json.map(FromRelay::Result)
                }
                Some(Read::Unread) | None => {
                    inner.counts.unread += 1;
                    None
                }
            },
            // Too much of something: the relay takes nothing of this call for a while, and says when it does again.
            ("checks", Some("paused")) => Some(FromRelay::Is(Relay::Away)),
            ("checks", Some("on")) => Some(FromRelay::Is(Relay::On)),
            ("ticket", _) => {
                inner.takes_sound = said.sound.unwrap_or(false);
                None
            }
            ("error", _) => {
                inner.counts.unread += 1;
                None
            }
            // Of a later relay.
            _ => None,
        };
        drop(inner);
        if let Some(says) = says {
            self.tell(says);
        }
        self.news.notify_one();
    }

    fn ticket(&self, token: &str) {
        let mut inner = self.lock();
        if inner.stage == Stage::Open {
            let at_ms = inner.now_ms();
            inner.ours(&self.call, "ticket", at_ms, json!({"data": {"token": token}}));
        }
        drop(inner);
        self.news.notify_one();
    }

    fn lost(&self) {
        let mut inner = self.lock();
        inner.drop_texts();
        (inner.stage, inner.told) = (Stage::Away, None);
        drop(inner);
        self.tell(FromRelay::Is(Relay::Away));
    }
}

enum Read {
    /// As `madad_record::input` has it.
    Result(String),
    /// Nothing comes for this job: the record need not wait for it, when there is something that waits.
    Unheard(Option<String>),
    Unread,
}

/// What came of a job, as the record takes it. The words it was made from go with a result: when the line says something else
/// by now, the record drops it.
fn result(said: Said) -> Read {
    let Some(line_id) = said.line_id else { return Read::Unread };
    let input = |input: &str, data: Value| json!({"in": input, "data": data}).to_string();
    if said.kind == "not_here" {
        return Read::Unheard(match said.job.as_deref() {
            Some("second_ear") => Some(input("not_heard_again", json!({"line_id": line_id, "why": "not_here"}))),
            Some("listen_again") => {
                Some(input("not_heard_again", json!({"line_id": line_id, "fact_id": said.fact_id, "round": said.round, "why": "not_here"})))
            }
            Some("translate") => Some(input("not_translated", json!({"line_id": line_id}))),
            // Nobody waits for the others.
            _ => None,
        });
    }
    let (Some(made_from), Some(Value::Object(mut data))) = (said.text, said.data) else { return Read::Unread };
    match said.of.as_deref() {
        Some("ear2") => {
            if let Some(why) = data.get("no_clip") {
                return Read::Unheard(Some(input("not_heard_again", json!({"line_id": line_id, "why": why}))));
            }
            data.insert("line_id".into(), line_id.into());
            data.insert("made_from".into(), made_from.into());
            Read::Result(input("settled", data.into()))
        }
        // It has everything the record needs, its line too. It can't be news about another one.
        Some("fact") if data.get("line_id").and_then(Value::as_str) == Some(&line_id) => Read::Result(input("fact", data.into())),
        _ => Read::Unread,
    }
}

fn state_in(message: &Message) -> Option<State> {
    #[derive(Deserialize)]
    struct Whole {
        data: Data,
    }
    #[derive(Deserialize)]
    struct Data {
        state: Moment,
        captions: Captions,
        checks: Checks,
    }
    let Data { state, captions, checks } = serde_json::from_str::<Whole>(&message.json).ok()?.data;
    Some(State { moment: state, captions, checks })
}
