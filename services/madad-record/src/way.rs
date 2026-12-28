//! What a call says to the relay beside its sound, and what comes back (services/assist-relay/PROTOCOL.md, "The sound of a
//! call"). [`Way`] stands between the two: the app puts in what the record gives out ([`Way::give`]) and what the relay says
//! ([`Way::ready`], [`Way::heard`], [`Way::lost`]), takes the texts out between two pieces of sound ([`Way::next`],
//! [`Way::take`]), and hands on what the record is told ([`Says`]).
//!
//! - Nobody waits here. What can't go in time is dropped and counted; the record ends such a line by itself.
//! - The messages go as they are. The first one on every connection is a `call.state` of the record that runs: the relay
//!   takes the name of the call from it, and takes no sound before it.
//! - While nobody wants the call checked (checks off, or no captions), the relay hears only what the call is at, and no
//!   line, name or job of it.
//! - A result is passed on only when it names the record that runs. Whether its line is still there and still says the same
//!   is the record's to judge.
//! - When the relay is away, pauses, or can't hear a line again, the record is told at once, so that nobody waits for it. No
//!   fact becomes clear because of it.
//! - While a web page follows the call, the relay gets every message the record numbers, also with the checks off, and the whole
//!   call when it asks for it ([`Says::Whole`]). Sound and jobs go only for the checks, page or not.
//!
//! Every `steady_ms` is the same clock of the app, in milliseconds: only how much of it went by matters. After anything was
//! put in, [`Way::sound`] and [`Way::next`] can have another answer, so the app looks again.

use std::collections::VecDeque;
use std::sync::Arc;

use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::input::{EarsMode, FileNames, Name, Relay};
use crate::keeper::Now;
use crate::output::{Message, Out};
use crate::record::{Captions, Checks, Moment, Sides};

/// The longest text the relay takes. A longer one would close the connection.
const MAX_TEXT: usize = 64 * 1024;
/// So many texts wait before the words of moving lines are left out: they come ten times a second, and each stands for all
/// before it.
const FEW: usize = 16;
/// So many wait at most.
const MOST: usize = 256;
/// A text that waited for this long is of no use to anybody: the line it speaks of has settled by itself.
const TOO_LATE: u64 = 5_000;

/// What became of the texts of one call. Only numbers.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Counts {
    pub sent: u64,
    /// Not sent: too much waited, it waited too long, or it was too long itself.
    pub dropped: u64,
    /// Results that went to the record.
    pub results: u64,
    /// Lines the relay could not hear again.
    pub unheard: u64,
    /// Lines it was asked to translate, and no model gave a translation. The live one stays.
    pub untranslated: u64,
    /// Other jobs it does not do. Nobody waits for them.
    pub undone: u64,
    /// Results for another record, and messages nobody can read.
    pub unread: u64,
}

/// What may happen to the sound now.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Sound {
    Goes,
    /// Not yet: the relay has not heard on this connection that the call is being recorded, or that its sound had stopped.
    Waits,
    /// Nobody may have it: what waits is thrown away, and what comes too.
    Unwanted,
}

/// The text that goes next.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Next {
    Nothing,
    Text,
    /// It says that the recording stands still or is over: the sound from before that goes first.
    AfterSound,
    /// The first part of the whole call, for a web page. It takes its turn as a text does: what is said after it comes after it, and
    /// a page that got that first would miss it. The next part waits until this one was read.
    FirstPart,
    /// Another part of it. It is long, and nothing in the call waits for it: every sound and every other text goes first, and one
    /// part at a time is on its way, or a slow line would be full of them.
    Part,
}

/// What the record is told about the relay.
pub enum Says {
    /// It can be reached again, or not any more, or it is there again and does not know the call.
    Is(Relay),
    /// A result, as [`crate::input`] has it: `{"in": "settled", "data": {...}}`.
    Result(String),
    /// A web page wants the whole call as it is now: what [`crate::keeper::Keeper::catch_up`] has for nobody's number comes in
    /// with [`Way::whole`].
    Whole,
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

    /// The relay takes sound of the call in it.
    fn has_sound(self) -> bool {
        self.is_recorded() && self.is_wanted() && self.checks == Checks::On
    }
}

/// What a text is about.
#[derive(Clone, Copy, PartialEq, Eq)]
enum About {
    /// What the call is at: it always goes, because the relay has to know when it may take no more sound.
    State(State),
    /// A newer ticket: it goes too, or the connection ends with the old one.
    Ticket,
    /// A message of the record, for the checks and for the web pages. It can be left out; a page asks for the whole call then.
    Message,
    /// The names and the jobs of the call, for the checks alone: these can be left out.
    Work,
    /// The first part of the whole call. It stands for all messages before it.
    FirstPart,
}

impl About {
    fn can_be_left_out(self) -> bool {
        matches!(self, About::Message | About::Work)
    }
}

struct Text {
    json: String,
    /// When it was put here.
    at: u64,
    about: About,
}

/// The way between the record of one call and the relay. A record that begins again after a fault has another name, and gets
/// a way and a connection of its own.
pub struct Way {
    /// The record's own name of the call (`c_…`): the `call` of every message.
    call: Arc<str>,
    stage: Stage,
    texts: VecDeque<Text>,
    /// The newest state of the call, and the message it stood in.
    state: Option<(State, Arc<str>)>,
    /// What the relay heard last on this connection.
    told: Option<State>,
    /// The relay takes sound with this ticket. It has to say so: silence is a no.
    takes_sound: bool,
    /// What the record was told last about our user's own lines.
    hears_all_of_me: bool,
    /// And about the model that translates every line, with the time that a line has for it.
    translates_every_line: (bool, Option<u64>),
    /// A web page follows the call. The relay says so on every connection anew.
    is_followed: bool,
    /// What still waits of the whole call for the pages, the newest lines first. Its first part stands in `texts`.
    whole: VecDeque<Arc<str>>,
    names: Vec<Name>,
    /// A newer ticket that came before this connection's first `call.state`: it goes right behind that.
    ticket: Option<String>,
    /// Where the recording was, and when.
    at: (u64, u64),
    counts: Counts,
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
    /// As it came: a list that nobody can read costs no message its other words.
    rights: Option<Value>,
    resumed: Option<bool>,
    state: Option<String>,
    count: Option<u32>,
    whole: Option<bool>,
    code: Option<String>,
    sentences: Option<String>,
    looks: Option<String>,
    pack: Option<String>,
    file_id: Option<String>,
    line_id: Option<String>,
    text: Option<String>,
    of: Option<String>,
    data: Option<Value>,
    names: Option<Vec<Name>>,
    #[serde(rename = "do")]
    job: Option<String>,
    fact_id: Option<String>,
    round: Option<u32>,
    #[serde(default)]
    every_line: bool,
    every_line_ms: Option<u64>,
}

impl Way {
    /// For the record `call`.
    pub fn new(call: Arc<str>, steady_ms: u64) -> Self {
        Self {
            call,
            stage: Stage::Away,
            texts: VecDeque::new(),
            state: None,
            told: None,
            takes_sound: true,
            hears_all_of_me: false,
            translates_every_line: (false, None),
            is_followed: false,
            whole: VecDeque::new(),
            names: Vec::new(),
            ticket: None,
            at: (0, steady_ms),
            counts: Counts::default(),
        }
    }

    /// The names of this call, the likeliest first. The newest list counts, and every connection gets it.
    pub fn names(&mut self, steady_ms: u64, names: Vec<Name>) {
        self.names = names;
        self.put_names(steady_ms);
    }

    /// Takes what the record gives out. `false`: the relay is away.
    pub fn give(&mut self, now: Now, out: &Out) -> bool {
        self.at = (now.rec_ms, now.steady_ms);
        match out {
            Out::Send(message) => self.message(now.steady_ms, message),
            Out::Do(job) if self.stage == Stage::Open && self.is_wanted() => self.ours(now.steady_ms, "job", now.rec_ms, job),
            Out::Do(_) if self.stage == Stage::Greets => self.counts.dropped += 1,
            Out::Do(_) => {}
        }
        self.stage != Stage::Away
    }

    /// Takes the whole call as it is now, for the web pages ([`Says::Whole`]). It takes the place of an older one that still waits.
    /// Its first part goes behind the messages it was made of and before the ones that follow it.
    pub fn whole(&mut self, parts: Vec<Message>) {
        if self.stage != Stage::Open || !self.is_followed {
            return;
        }
        self.drop_whole();
        // Without one of its parts a page would wait for ever; so the relay gets none, and says that to its pages.
        if parts.iter().any(|part| part.json.len() > MAX_TEXT) {
            self.counts.dropped += parts.len() as u64;
            return;
        }
        let mut parts = parts.into_iter().map(|part| part.json);
        if let Some(first) = parts.next() {
            self.texts.push_back(Text { json: first.to_string(), at: self.at.1, about: About::FirstPart });
        }
        self.whole.extend(parts);
    }

    /// Nobody waits for the whole call that still waits here, or a newer one is there. Parts without the first are of no use.
    fn drop_whole(&mut self) {
        self.texts.retain(|text| text.about != About::FirstPart);
        self.whole.clear();
    }

    /// The sides of the call, when `out` is a state of it.
    pub fn sides(out: &Out) -> Option<Sides> {
        #[derive(Deserialize)]
        struct Data {
            sides: Sides,
        }
        state_of::<Data>(out).map(|data| data.sides)
    }

    /// Whose file our user picked for the call, when `out` is a state of it: `Some(None)` is nobody's.
    pub fn picked(out: &Out) -> Option<Option<String>> {
        #[derive(Deserialize)]
        struct Data {
            file_id: Option<String>,
        }
        state_of::<Data>(out).map(|data| data.file_id)
    }

    /// The last message of the call was given.
    pub fn is_over(&self) -> bool {
        self.state.as_ref().is_some_and(|(state, _)| state.moment == Moment::Ended)
    }

    pub fn counts(&self) -> Counts {
        self.counts
    }

    pub fn sound(&self) -> Sound {
        if !self.is_wanted() || !self.takes_sound {
            return Sound::Unwanted;
        }
        match self.told {
            Some(told) if told.has_sound() && !self.has_untold_stop() => Sound::Goes,
            _ => Sound::Waits,
        }
    }

    /// The sound had stopped and goes on, and the relay has not heard of the stop yet. What was recorded before it may be thrown
    /// away, and with newer sound the relay would take the hole for quiet: a line would end there without its last word. A pause
    /// that is the last thing here is none: the sound from before it goes first ([`Next::AfterSound`]).
    fn has_untold_stop(&self) -> bool {
        let mut waiting = self.texts.iter().filter_map(|text| match text.about {
            About::State(state) => Some(state),
            _ => None,
        });
        let goes_on = waiting.clone().skip_while(|state| state.has_sound()).any(|state| state.has_sound());
        // Somebody wants the sound now, so it goes on behind such a state too.
        goes_on || waiting.any(|state| !state.is_wanted())
    }

    pub fn next(&mut self, steady_ms: u64) -> Next {
        self.prune(steady_ms);
        match self.texts.front() {
            None if self.whole.is_empty() => Next::Nothing,
            None => Next::Part,
            Some(Text { about: About::State(state), .. }) if !state.is_recorded() => Next::AfterSound,
            Some(Text { about: About::FirstPart, .. }) => Next::FirstPart,
            Some(_) => Next::Text,
        }
    }

    /// Takes the text that [`Self::next`] spoke of.
    pub fn take(&mut self) -> Option<String> {
        let json = match self.texts.pop_front() {
            Some(text) => {
                if let About::State(state) = text.about {
                    self.told = Some(state);
                }
                text.json
            }
            None => self.whole.pop_front()?.to_string(),
        };
        self.counts.sent += 1;
        Some(json)
    }

    /// The relay's `ready`: a connection is open. What has to go first is there when this returns. Give the same message to
    /// [`Self::heard`] behind it: whether anybody can write a sentence or looks at the lines, and what the checks have of the file,
    /// stand in it too.
    pub fn ready(&mut self, steady_ms: u64, message: &str) -> Says {
        let said = serde_json::from_str::<Said>(message).ok();
        let resumed = said.as_ref().and_then(|said| said.resumed) == Some(true);
        self.drop_texts();
        (self.stage, self.told, self.is_followed) = (Stage::Greets, None, false);
        self.takes_sound = said.and_then(|said| said.sound).unwrap_or(false);
        // The record says by itself that the checks are on again, and that is the first message. Checks that our user
        // switched off stay off, so it says nothing: the relay hears it from here, and lets go of what it still has.
        if let Some((state, json)) = self.state.clone().filter(|(state, _)| state.checks == Checks::Off) {
            self.greet(steady_ms, json.to_string(), state);
        }
        Says::Is(if resumed { Relay::On } else { Relay::New })
    }

    /// Everything else that the relay says, and what the record is told of it, in this order.
    pub fn heard(&mut self, message: &str) -> Vec<Says> {
        let Some(said) = serde_json::from_str::<Said>(message).ok().filter(|_| message.len() <= MAX_TEXT) else {
            self.counts.unread += 1;
            return Vec::new();
        };
        let is_ours = said.call.as_deref() == Some(&*self.call);
        // Before the first state of the call the relay has no name for it.
        let is_for_us = is_ours || said.call.is_none();
        if said.kind == "ready" {
            // Each connection begins these anew. The relay says there only what is off, and what it has of the file.
            let mut all = vec![
                sentences(said.sentences.as_deref().unwrap_or("on"), None),
                looks(said.looks.as_deref().unwrap_or("on")),
                pack(said.pack.as_deref().unwrap_or("none"), said.file_id),
            ];
            if !is_for_us {
                return Vec::new();
            }
            all.extend(self.rights(said.rights.as_ref(), said.every_line_ms));
            return all;
        }
        if said.kind == "ticket" {
            self.takes_sound = said.sound.unwrap_or(false);
            return if is_for_us { self.rights(said.rights.as_ref(), said.every_line_ms) } else { Vec::new() };
        }
        self.one(said, is_ours, is_for_us).into_iter().collect()
    }

    /// What the server lets a call do, as far as the record has to know it.
    fn rights(&mut self, rights: Option<&Value>, every_line_ms: Option<u64>) -> Vec<Says> {
        self.ears(rights).into_iter().chain(self.translates(rights, every_line_ms)).collect()
    }

    fn one(&mut self, said: Said, is_ours: bool, is_for_us: bool) -> Option<Says> {
        match (said.kind.as_str(), said.state.as_deref()) {
            ("result" | "not_here", _) => match is_ours.then(|| result(said)) {
                Some(Read::Result(json)) => {
                    self.counts.results += 1;
                    Some(Says::Result(json))
                }
                Some(Read::NotDone(job, json)) => {
                    *match job {
                        Job::Hear => &mut self.counts.unheard,
                        Job::Translate => &mut self.counts.untranslated,
                        Job::Other => &mut self.counts.undone,
                    } += 1;
                    json.map(Says::Result)
                }
                Some(Read::Unread) | None => {
                    self.counts.unread += 1;
                    None
                }
            },
            ("sentences", Some(state)) if is_for_us => Some(sentences(state, None)),
            ("looks", Some(state)) if is_for_us => Some(looks(state)),
            ("translator", Some(state @ ("used_up" | "on"))) if is_for_us => Some(Says::Result(json!({"in": "translator", "data": {"state": state}}).to_string())),
            ("pack", Some(state)) if is_for_us => Some(pack(state, said.file_id.clone())),
            ("names", _) if is_ours && said.names.is_some() => {
                let names = FileNames { file_id: said.file_id, names: said.names.unwrap_or_default() };
                Some(Says::Result(json!({"in": "file_names", "data": names}).to_string()))
            }
            // The checks were never away: only the money for sentences is used up.
            ("checks", Some("on")) if said.code.as_deref() == Some("no_more_answers") => is_for_us.then(|| sentences("off", Some("used_up"))),
            // It speaks of listening again. It comes with the end of an older round, so the checks may be paused by then.
            ("checks", Some("on")) if said.code.as_deref() == Some("no_more_tries") => None,
            // The money for the checks of this call is gone, until a ticket brings more.
            ("checks", Some("paused")) if said.code.as_deref() == Some("no_money") => Some(Says::Is(Relay::UsedUp)),
            // Too much of something: the relay takes nothing of this call for a while, and says when it does again.
            ("checks", Some("paused")) => Some(Says::Is(Relay::Away)),
            ("checks", Some("on")) => Some(Says::Is(Relay::On)),
            ("viewers", _) => {
                let Some(count) = said.count.filter(|_| is_ours) else {
                    self.counts.unread += 1;
                    return None;
                };
                self.is_followed = count > 0;
                if !self.is_followed {
                    self.drop_whole();
                    self.drop_unwanted();
                }
                (self.is_followed && said.whole == Some(true)).then_some(Says::Whole)
            }
            ("error", _) => {
                self.counts.unread += 1;
                None
            }
            // Of a later relay.
            _ => None,
        }
    }

    /// The server lets the second ear hear every line of our user, or not any more: with the relay's first message and with each newer
    /// ticket, and only when that is news. A relay or a server that does not know the word leaves all as it is today.
    fn ears(&mut self, rights: Option<&Value>) -> Option<Says> {
        let has = |name: &str| rights.and_then(Value::as_array).is_some_and(|rights| rights.iter().any(|right| right == name));
        let all = has("ear2") && has("ear2_me");
        let was = std::mem::replace(&mut self.hears_all_of_me, all);
        let mode = if all { EarsMode::All } else { EarsMode::Facts };
        (was != all).then(|| Says::Result(json!({"in": "ears", "data": {"mode": mode}}).to_string()))
    }

    /// The same for the model that translates every line. It is nothing without the right to a translation. An older relay does not say
    /// how long a line waits.
    fn translates(&mut self, rights: Option<&Value>, within_ms: Option<u64>) -> Option<Says> {
        let has = |name: &str| rights.and_then(Value::as_array).is_some_and(|rights| rights.iter().any(|right| right == name));
        let every_line = has("translate") && has("every_line");
        let now = (every_line, within_ms.filter(|_| every_line));
        let was = std::mem::replace(&mut self.translates_every_line, now);
        (was != now).then(|| {
            let mut data = json!({"every_line": every_line});
            if let Some(ms) = now.1 {
                data["within_ms"] = ms.into();
            }
            Says::Result(json!({"in": "translates", "data": data}).to_string())
        })
    }

    /// A newer ticket is there, and the relay is still connected with the old one.
    pub fn ticket(&mut self, steady_ms: u64, token: &str) {
        match self.stage {
            Stage::Open => self.ours(steady_ms, "ticket", self.now_ms(steady_ms), json!({"data": {"token": token}})),
            Stage::Greets => self.ticket = Some(token.to_string()),
            // The next connection opens with the newest one.
            Stage::Away => {}
        }
    }

    /// The connection is over. What still waits here was for that one.
    pub fn lost(&mut self) -> Says {
        self.drop_texts();
        (self.stage, self.told, self.is_followed) = (Stage::Away, None, false);
        Says::Is(Relay::Away)
    }

    fn message(&mut self, steady_ms: u64, message: &Message) {
        let state = (message.kind == "call.state").then(|| state_in(message)).flatten();
        let was_wanted = self.is_wanted();
        if let Some(state) = state {
            self.state = Some((state, message.json.clone()));
        }
        match (self.stage, state) {
            (Stage::Away, _) => {}
            (Stage::Open, Some(state)) => {
                self.drop_unwanted();
                self.put(steady_ms, message.json.to_string(), About::State(state));
                if !was_wanted {
                    self.put_names(steady_ms);
                }
            }
            (Stage::Open, None) if !was_wanted && !self.is_followed => {}
            // Too many of them only make the rest late. A web page counts the messages: for it none is left out.
            (Stage::Open, None) if message.kind == "line.words" && self.texts.len() >= FEW && !self.is_followed => self.counts.dropped += 1,
            (Stage::Open, None) => self.put(steady_ms, message.json.to_string(), About::Message),
            // The record still says "paused" because the relay was away, and says "on" as soon as it knows better.
            (Stage::Greets, Some(state)) if state.checks != Checks::Paused => self.greet(steady_ms, message.json.to_string(), state),
            (Stage::Greets, _) => self.counts.dropped += 1,
        }
    }

    /// The first message of a connection, and the names behind it.
    fn greet(&mut self, steady_ms: u64, json: String, state: State) {
        self.stage = Stage::Open;
        self.put(steady_ms, json, About::State(state));
        self.put_names(steady_ms);
        if let Some(token) = self.ticket.take() {
            self.ticket(steady_ms, &token);
        }
    }

    /// Somebody wants the call checked. Before its first state nobody has said otherwise.
    fn is_wanted(&self) -> bool {
        self.state.as_ref().is_none_or(|(state, _)| state.is_wanted())
    }

    fn put_names(&mut self, steady_ms: u64) {
        // A call without names is usual, and so is a relay that has none of it yet.
        if self.stage != Stage::Open || !self.is_wanted() || self.names.is_empty() {
            return;
        }
        let names = json!({"data": {"names": self.names}});
        self.ours(steady_ms, "names", self.now_ms(steady_ms), names);
    }

    fn ours(&mut self, steady_ms: u64, kind: &'static str, at_ms: u64, what: impl Serialize) {
        let about = if kind == "ticket" { About::Ticket } else { About::Work };
        let json = serde_json::to_string(&Ours { kind, call: &self.call, at_ms, what });
        match json {
            Ok(json) => self.put(steady_ms, json, about),
            Err(_) => self.counts.dropped += 1,
        }
    }

    /// Where the recording is now: the relay measures the sound that comes against it.
    fn now_ms(&self, steady_ms: u64) -> u64 {
        let runs = self.state.as_ref().is_some_and(|(state, _)| state.is_recorded());
        let since = if runs { steady_ms.saturating_sub(self.at.1) } else { 0 };
        self.at.0.saturating_add(since)
    }

    fn put(&mut self, steady_ms: u64, json: String, about: About) {
        if json.len() > MAX_TEXT || (about.can_be_left_out() && self.texts.len() >= MOST) {
            self.counts.dropped += 1;
            return;
        }
        self.texts.push_back(Text { json, at: steady_ms, about });
    }

    fn drop_texts(&mut self) {
        self.counts.dropped += self.texts.len() as u64;
        self.texts.clear();
        self.whole.clear();
        self.ticket = None;
    }

    /// What nobody at the relay may have any more goes.
    fn drop_unwanted(&mut self) {
        let (is_wanted, is_followed) = (self.is_wanted(), self.is_followed);
        self.texts.retain(|text| match text.about {
            About::State(_) | About::Ticket => true,
            About::Message => is_wanted || is_followed,
            About::FirstPart => is_followed,
            About::Work => is_wanted,
        });
    }

    /// The texts that waited too long go. For a web page a late message is still worth more than a missing one.
    fn prune(&mut self, steady_ms: u64) {
        let is_followed = self.is_followed;
        let is_late = |text: &Text| {
            let of_no_use = text.about == About::Work || (text.about == About::Message && !is_followed);
            of_no_use && steady_ms.saturating_sub(text.at) >= TOO_LATE
        };
        while self.texts.front().is_some_and(is_late) {
            self.texts.pop_front();
            self.counts.dropped += 1;
        }
    }
}

/// Whether anybody can write a sentence, as the record takes it. A state of a later relay counts as "nobody can": a button that
/// is away for a while is better than one that does nothing.
fn sentences(state: &str, why: Option<&str>) -> Says {
    let data = match (state, why) {
        ("on", None) => json!({"state": "on"}),
        (_, None) => json!({"state": "off"}),
        (_, Some(why)) => json!({"state": "off", "why": why}),
    };
    Says::Result(json!({"in": "sentences", "data": data}).to_string())
}

/// Whether a model looks at the lines, as the record takes it. A state of a later relay counts as "none does": "nothing to fix"
/// stands on it.
fn looks(state: &str) -> Says {
    let state = if state == "on" { "on" } else { "off" };
    Says::Result(json!({"in": "looks", "data": {"state": state}}).to_string())
}

/// What the checks have of the person's file, as the record takes it. A state of a later relay counts as "not yet", for the
/// same reason.
fn pack(state: &str, file_id: Option<String>) -> Says {
    let state = if matches!(state, "none" | "ready") { state } else { "reading" };
    let mut data = json!({"state": state});
    if let Some(file_id) = file_id {
        data["file_id"] = file_id.into();
    }
    Says::Result(json!({"in": "pack", "data": data}).to_string())
}

enum Read {
    /// As [`crate::input`] has it.
    Result(String),
    /// Nothing comes for this job: the record need not wait for it, when there is something that waits.
    NotDone(Job, Option<String>),
    Unread,
}

/// What the relay was asked for.
enum Job {
    Hear,
    Translate,
    Other,
}

/// What came of a job, as the record takes it. The words it was made from go with a result: when the line says something else
/// by now, the record drops it.
fn result(said: Said) -> Read {
    let input = |input: &str, data: Value| json!({"in": input, "data": data}).to_string();
    // What the checks say can stand on more than one line. It names them itself, each with the words it was made from.
    if let (Some(of @ ("card" | "card_gone" | "say" | "say_gone" | "agreed")), Some(data @ Value::Object(_))) = (said.of.as_deref(), &said.data) {
        return Read::Result(input(of, data.clone()));
    }
    let Some(line_id) = said.line_id else { return Read::Unread };
    if said.kind == "not_here" {
        return match said.job.as_deref() {
            Some("second_ear") => Read::NotDone(Job::Hear, Some(input("not_heard_again", json!({"line_id": line_id, "why": "not_here"})))),
            Some("listen_again") => {
                let why = json!({"line_id": line_id, "fact_id": said.fact_id, "round": said.round, "why": "not_here"});
                Read::NotDone(Job::Hear, Some(input("not_heard_again", why)))
            }
            Some("translate") => {
                let mut nobody = json!({"line_id": line_id});
                if said.every_line {
                    (nobody["every_line"], nobody["made_from"]) = (true.into(), said.text.into());
                }
                Read::NotDone(Job::Translate, Some(input("not_translated", nobody)))
            }
            // Nobody waits for the others.
            _ => Read::NotDone(Job::Other, None),
        };
    }
    let (Some(made_from), Some(Value::Object(mut data))) = (said.text, said.data) else { return Read::Unread };
    match said.of.as_deref() {
        Some("ear2") => {
            if let Some(why) = data.get("no_clip") {
                return Read::NotDone(Job::Hear, Some(input("not_heard_again", json!({"line_id": line_id, "why": why}))));
            }
            data.insert("line_id".into(), line_id.into());
            data.insert("made_from".into(), made_from.into());
            Read::Result(input("settled", data.into()))
        }
        // It has everything the record needs, its line too. It can't be news about another one.
        Some("fact") if data.get("line_id").and_then(Value::as_str) == Some(&line_id) => Read::Result(input("fact", data.into())),
        // Its text, and whether it answers the second try. Whether it may be shown is for the record to say.
        Some("translation") => match data.remove("text") {
            Some(text @ Value::String(_)) => {
                let mut translated = json!({"line_id": line_id, "made_from": made_from, "text": text});
                // An older relay does not say it, and then the record looks at the text.
                if let Some(again @ Value::Bool(_)) = data.remove("again") {
                    translated["again"] = again;
                }
                // Which model wrote it: the same one twice is one opinion.
                if let Some(by @ Value::String(_)) = data.remove("by") {
                    translated["by"] = by;
                }
                // Of every line: from the second model, and whether the other one may still answer.
                for name in ["every_line", "stands_in", "more"] {
                    if data.remove(name) == Some(Value::Bool(true)) {
                        translated[name] = true.into();
                    }
                }
                Read::Result(input("translation", translated))
            }
            _ => Read::Unread,
        },
        _ => Read::Unread,
    }
}

/// This part of a state of the call; `None` when `out` is something else.
fn state_of<T: DeserializeOwned>(out: &Out) -> Option<T> {
    match out {
        Out::Send(message) if message.kind == "call.state" => serde_json::from_str::<Whole<T>>(&message.json).ok().map(|whole| whole.data),
        _ => None,
    }
}

#[derive(Deserialize)]
struct Whole<T> {
    data: T,
}

fn state_in(message: &Message) -> Option<State> {
    #[derive(Deserialize)]
    struct Data {
        state: Moment,
        captions: Captions,
        checks: Checks,
    }
    let Data { state, captions, checks } = serde_json::from_str::<Whole<Data>>(&message.json).ok()?.data;
    Some(State { moment: state, captions, checks })
}
