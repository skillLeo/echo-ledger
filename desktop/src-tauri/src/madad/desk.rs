//! The worker: one thread that takes everything in the order it came ([`super::door`]) and holds the record of the call
//! that is recorded (services/madad-record). It sleeps until something comes or something is due. Every window that
//! follows gets the same messages in the same order, and one that comes late first gets what it missed.
//!
//! # When the record breaks
//!
//! Its rules promise never to panic. If they do all the same, the recording, the app and this worker go on
//! ([`super::apart`]); only the record of this call is lost, and it begins again as a new call: a new id, `seq` from 1,
//! and every window starts empty, as the contract says for another call (section 3).
//!
//! - It can't go on under the old id. Which numbers of lines and facts were given is lost with the record, and none may
//!   ever be used twice (section 4.1).
//! - It must not stay quiet. The windows would keep lines that look alive while nothing comes any more.
//! - Every line that had begun is left out, so one line never breaks it twice. Which one it was can't be known: the
//!   record also sends words a little later, by itself.
//! - After [`BEGINNINGS`] new beginnings the call says `captions: off` and takes no more words: that is the truth, and
//!   the window can say it. If even that breaks, nothing more is sent until the next recording.
//! - After the end of the recording it does not begin again: the windows keep the lines they have.

use std::collections::VecDeque;
use std::sync::Arc;
use std::time::Duration;

use madad_record::input::{Break, Input, Relay, SpokenTo};
use madad_record::keeper::{Keeper, Now, Settings};
use madad_record::output::{Message, Out};
use madad_record::record::{CallState, Captions, Checks, Moment, Side};
use serde::Deserialize;
use serde_json::json;

use super::apart::{Apart, Broke, guarded};
use super::door::{Door, FromRelay, Next, Order, Orders, Reader, Told, queue};
use super::last_records::Last;
use super::recorded::{Place, Recorded, Time, changed};
use super::relay::{self, Link, Links};

/// How often the record of one recording begins again with words.
const BEGINNINGS: u32 = 3;
/// A call that has run for so long when it is first heard of began before the switch went on. It is left alone, like by
/// the call window: help begins with the next call, never in the middle of one.
const BEGAN_BEFORE_MS: u64 = 5_000;
/// The app says every second that it records. After this long without a word it is asked.
const SILENT_MS: u64 = 3_000;
/// After the end of the recording ear 1's last words have this long to come.
const LAST_WORDS_MS: u64 = 2_000;
/// The last results have this long, while the relay can still send some.
const LAST_RESULTS_MS: u64 = 10_000;
/// A call that is over stays for a window that comes late, for this long and as long as a window follows it.
const KEPT_MS: u64 = 10 * 60_000;

/// What the app records now: `None` when it can't say (a call takes over from a voice note), `Some(None)`: no call.
pub type Look = Box<dyn Fn() -> Option<Option<Recorded>> + Send>;

/// Takes the lines of a call that is over. It never waits.
pub type Keep = Box<dyn Fn(Last) + Send>;

/// The record of a call with its line to the relay. Both are used on their own thread only.
struct Record {
    keeper: Keeper,
    link: Box<dyn Link>,
    /// The record knows that the relay is away.
    away: bool,
    /// The newest state has the relay take part ([`takes_part`]).
    takes_part: bool,
    /// The newest `agreed.changed`.
    deal: Option<Message>,
}

/// What came of one step.
struct Given {
    messages: Vec<Message>,
    /// When the record has something to do by itself.
    next_ms: Option<u64>,
    away: bool,
}

// As in `Order`: words are the largest and by far the most.
#[allow(clippy::large_enum_variant)]
enum What {
    Time,
    Input(Input),
    /// A result of the relay, not read yet.
    Result(String),
}

impl Record {
    fn new(call: &str, now: Now, state: CallState, link: Box<dyn Link>) -> (Self, Given) {
        // Which of our user's lines the second ear hears is the server's setting (`ears.mode`); without a relay it is the same.
        let (keeper, first) = Keeper::new(
            call,
            now,
            state,
            Settings {
                hear_all_of_me: false,
            },
        );
        let mut record = Self {
            keeper,
            link,
            away: false,
            takes_part: false,
            deal: None,
        };
        let given = record.hand_on(now, first);
        (record, given)
    }

    fn take(&mut self, now: Now, what: What) -> Given {
        if let What::Input(Input::Relay(relay)) = &what {
            self.away = relay.is_away();
        }
        let out = match what {
            What::Time => self.keeper.tick(now),
            What::Input(input) => self.keeper.take(now, input),
            What::Result(text) => self.keeper.take_json(now, &text),
        };
        self.hand_on(now, out)
    }

    /// Everything goes to the relay in its order, and the messages back to the desk. When the relay takes part again, it
    /// gets the last deal once more, right behind the state that says so ([`Link::give`]).
    fn hand_on(&mut self, now: Now, out: Vec<Out>) -> Given {
        let mut out = VecDeque::from(out);
        let mut messages = Vec::with_capacity(out.len());
        while let Some(one) = out.pop_front() {
            self.pass(now, &one, &mut out);
            let Out::Send(message) = one else { continue };
            match message.kind {
                "agreed.changed" => self.deal = Some(message.clone()),
                "call.state" => {
                    let took_part = self.takes_part;
                    self.takes_part = state_in(&message).as_ref().is_some_and(takes_part);
                    if self.takes_part
                        && !took_part
                        && let Some(deal) = self.deal.clone()
                    {
                        self.pass(now, &Out::Send(deal), &mut out);
                    }
                }
                _ => {}
            }
            messages.push(message);
        }
        Given {
            messages,
            next_ms: self.keeper.next_ms(),
            away: self.away,
        }
    }

    /// One thing for the relay. That it can't be reached is told to the record once; what comes of that follows behind.
    fn pass(&mut self, now: Now, one: &Out, out: &mut VecDeque<Out>) {
        if !self.link.give(now, one) && !self.away {
            self.away = true;
            out.extend(self.keeper.take(now, Input::Relay(Relay::Away)));
        }
    }

    /// The whole call as it is now, for the web pages that follow it. The relay hands it on to them.
    fn whole(&mut self) {
        let parts = self.keeper.catch_up(None, None);
        self.link.whole(parts);
    }

    /// What a window gets that comes late (contract, section 8).
    fn missed(&self, from: Option<u64>, lines: Option<usize>) -> Vec<Message> {
        // A number this call has not reached yet is one of another call: the window has nothing of this one.
        let from = from.filter(|from| *from <= self.keeper.counts().messages + 1);
        self.keeper.catch_up(from, lines)
    }
}

#[derive(Clone, Copy)]
enum Phase {
    Runs,
    /// The recording ended at this time; the last words and results still come.
    After(u64),
    /// The last message was sent at this time.
    Over(u64),
}

/// The call that is recorded, or the last one that was.
struct Call {
    id: Arc<str>,
    recorded: Recorded,
    place: Place,
    phase: Phase,
    /// `None`: it broke, and does not begin again.
    record: Option<Apart<Record>>,
    /// What the record was last told about the recording.
    told: CallState,
    /// The newest `call.state`: also what our user and others changed.
    state: Option<Message>,
    next_ms: Option<u64>,
    away: bool,
    breaks: u32,
    /// The newest line of ear 1. Its numbers only grow, for both sides together (`stt::heard`).
    newest: Option<u64>,
    /// The newest line there was when the record broke.
    broke_at: Option<u64>,
    /// Words that are in no record.
    left_out: u64,
    /// How its people are spoken to, for a record that begins again.
    spoken_to: SpokenTo,
}

impl Call {
    fn now(&self, time: Time) -> Now {
        Now {
            steady_ms: time.steady_ms,
            rec_ms: self.place.ms(time),
        }
    }

    fn takes_words(&self) -> bool {
        self.breaks <= BEGINNINGS && !matches!(self.phase, Phase::Over(_))
    }

    /// The state as the app knows it.
    fn state_now(&self, wall: String) -> CallState {
        let mut state = self.recorded.state(wall);
        match self.phase {
            Phase::Runs => {}
            Phase::After(_) => state.state = Moment::After,
            Phase::Over(_) => (state.state, state.checks) = (Moment::Ended, Checks::Off),
        }
        if self.breaks > BEGINNINGS || !matches!(self.phase, Phase::Runs) {
            state.captions = Captions::Off;
        }
        state
    }

    fn broke(&mut self, broke: &Broke) {
        self.breaks += 1;
        (self.record, self.next_ms, self.broke_at) = (None, None, self.newest);
        eprintln!(
            "[echoledger] the record of a call broke at {}, break {} in this recording",
            broke.0, self.breaks
        );
    }

    /// When this part of the call's life is over.
    fn until(&self) -> u64 {
        match self.phase {
            Phase::Runs => u64::MAX,
            // Without a relay nothing more can come once every line is done.
            Phase::After(since) if self.away && self.next_ms.is_none() => since + LAST_WORDS_MS,
            Phase::After(since) => since + LAST_RESULTS_MS,
            Phase::Over(since) => since + KEPT_MS,
        }
    }
}

pub struct Desk {
    links: Links,
    look: Look,
    /// The time of day with its offset, now.
    wall: fn() -> String,
    keep: Option<Keep>,
    readers: Vec<(String, Box<dyn Reader>)>,
    call: Option<Call>,
    /// The switch went on, and no call that counts was heard of yet.
    fresh: bool,
    /// When the app last said what it records.
    heard_ms: u64,
}

impl Desk {
    pub fn new(links: Links, look: Look, wall: fn() -> String) -> Self {
        Self {
            links,
            look,
            wall,
            keep: None,
            readers: Vec::new(),
            call: None,
            fresh: true,
            heard_ms: 0,
        }
    }

    /// Every call that ends hands its lines to `keep`.
    pub fn keeps(mut self, keep: Keep) -> Self {
        self.keep = Some(keep);
        self
    }

    /// When [`Self::tick`] is due, on the steady clock. `None`: nothing happens by itself.
    pub fn due(&self) -> Option<u64> {
        let call = self.call.as_ref()?;
        let own = if matches!(call.phase, Phase::Runs) {
            self.heard_ms + SILENT_MS
        } else {
            call.until()
        };
        Some(call.next_ms.map_or(own, |due| due.min(own)))
    }

    /// Something came.
    pub fn take(&mut self, time: Time, order: Order) {
        match order {
            Order::Heard(told) => self.heard(time, told),
            Order::Recorded(recorded, at) => self.recorded(time, recorded, at),
            Order::Command(command) => self.give(time, What::Input(Input::Command(command))),
            Order::SpokenTo { recording, said } => self.spoken_to(time, &recording, said),
            Order::Follow {
                label,
                from,
                lines,
                reader,
            } => self.follow(time, label, from, lines, reader),
            Order::Relay { call, says } => {
                // What was made for a record that is gone is for nobody.
                if self.call.as_ref().is_some_and(|now| now.id == call) {
                    match says {
                        FromRelay::Is(relay) => {
                            self.give(time, What::Input(Input::Relay(relay)));
                        }
                        FromRelay::Result(text) => self.give(time, What::Result(text)),
                        FromRelay::Whole => self.whole(time),
                    }
                }
            }
            Order::Stop => self.stop(time),
        }
    }

    /// Nothing came, and something is due.
    pub fn tick(&mut self, time: Time) {
        let now = time.steady_ms;
        if self
            .call
            .as_ref()
            .is_some_and(|call| call.next_ms.is_some_and(|due| due <= now))
        {
            self.give(time, What::Time);
        }
        let Some(call) = &self.call else { return };
        let is_over = call.until() <= now;
        match call.phase {
            // The news of the end can be late, or get lost when two parts of the app send theirs at the same moment.
            Phase::Runs if self.heard_ms + SILENT_MS <= now => match (self.look)() {
                Some(recorded) => self.recorded(time, recorded, time),
                None => self.heard_ms = now,
            },
            Phase::After(_) if is_over => self.close(time),
            Phase::Over(_) if is_over => {
                self.readers.retain(|(_, reader)| reader.is_there());
                if self.readers.is_empty() {
                    self.call = None;
                } else if let Some(call) = &mut self.call {
                    call.phase = Phase::Over(now);
                }
            }
            _ => {}
        }
    }

    /// The switch went off: a call that runs gets its last message, then nobody follows any more. Its lines are not kept:
    /// without the switch nothing of this is there.
    pub fn stop(&mut self, time: Time) {
        self.keep = None;
        self.close(time);
        self.readers.clear();
        self.call = None;
    }

    /// So many words did not even get into the queue. The end of a line can be among them, so for the record this is a
    /// break of ear 1: a line that gets no more words is ended.
    pub fn missed(&mut self, time: Time, words: u64) {
        let Some(call) = self.call.as_mut().filter(|_| words > 0) else {
            return;
        };
        call.left_out += words;
        if call.takes_words() {
            for side in [Side::Me, Side::Them] {
                self.give(time, What::Input(Input::Break(Break { side })));
            }
        }
    }

    fn heard(&mut self, time: Time, told: Told) {
        let Some(call) = &mut self.call else { return };
        let is_ours = told.recording == call.recorded.recording;
        let line = line_of(&told.input);
        if is_ours {
            call.newest = call.newest.max(line);
        }
        if is_ours && call.takes_words() && (line.is_none() || line > call.broke_at) {
            self.give(time, What::Input(told.input));
        } else {
            call.left_out += 1;
        }
    }

    /// What the app records, as it was at `at`.
    fn recorded(&mut self, time: Time, recorded: Option<Recorded>, at: Time) {
        // Older than what is known already.
        if at.steady_ms < self.heard_ms
            || (self.fresh
                && recorded
                    .as_ref()
                    .is_some_and(|now| now.elapsed_ms >= BEGAN_BEFORE_MS))
        {
            return;
        }
        (self.heard_ms, self.fresh) = (at.steady_ms, false);
        let same = match (&self.call, &recorded) {
            (Some(call), Some(now)) => call.recorded.recording == now.recording,
            _ => false,
        };
        if let Some(call) = &mut self.call
            && matches!(call.phase, Phase::Runs)
        {
            if same && let Some(now) = recorded {
                (call.place, call.recorded) = (Place::of(&now, at), now);
                return self.tell(time);
            }
            call.place.stop(at);
            if call.recorded.keeps_nothing {
                // Its last message, and then it is nowhere: no late word and no late window finds anything of it.
                self.close(time);
                self.call = None;
            } else {
                call.phase = Phase::After(time.steady_ms);
                self.tell(time);
            }
        }
        // A recording that has ended does not go on.
        if let Some(now) = recorded.filter(|_| !same) {
            self.close(time);
            self.begin(time, now, at);
        }
    }

    fn begin(&mut self, time: Time, recorded: Recorded, at: Time) {
        self.call = Some(Call {
            id: "".into(),
            place: Place::of(&recorded, at),
            told: recorded.state((self.wall)()),
            recorded,
            phase: Phase::Runs,
            record: None,
            state: None,
            next_ms: None,
            away: false,
            breaks: 0,
            newest: None,
            broke_at: None,
            left_out: 0,
            spoken_to: SpokenTo::default(),
        });
        self.open(time);
    }

    /// Opens a record for the call that runs, the first one or a new one for one that broke.
    fn open(&mut self, time: Time) {
        while let Some(call) = self
            .call
            .as_mut()
            .filter(|call| call.breaks <= BEGINNINGS + 1)
        {
            call.id = format!("c_{}", uuid::Uuid::new_v4().simple()).into();
            call.told = call.state_now((self.wall)());
            let mut state = call.told.clone();
            if let Some(before) = call.state.as_ref().and_then(state_in) {
                // What the checks have of the file is said anew on the connection of the new record.
                (state.level, state.file_id) = (before.level, before.file_id);
                // The relay says only once that this call has had all its suggested answers.
                (state.sentences, state.sentences_why) = (before.sentences, before.sentences_why);
                // And our user is told once that a simpler translator goes on.
                state.translator_used_up_ms = before.translator_used_up_ms;
            }
            // Of a call that keeps nothing no word goes to the relay, whatever joins it later.
            let links = if call.recorded.keeps_nothing {
                relay::none()
            } else {
                self.links.clone()
            };
            let (id, now) = (call.id.clone(), call.now(time));
            match Apart::start("el-call-record", move || {
                Record::new(&id, now, state, links(&id))
            }) {
                Ok((record, given)) => {
                    call.record = Some(record);
                    let said = call.spoken_to.clone();
                    self.hand_on(given);
                    if said.me.is_some() || said.file_id.is_some() {
                        self.give(time, What::Input(Input::SpokenTo(said)));
                    }
                    return;
                }
                Err(broke) => call.broke(&broke),
            }
        }
    }

    /// What is said of our user alone leaves the person of the call as they are known.
    fn spoken_to(&mut self, time: Time, recording: &str, said: SpokenTo) {
        let Some(call) = self.call.as_mut().filter(|call| &*call.recorded.recording == recording) else { return };
        call.spoken_to = if said.file_id.is_none() { SpokenTo { me: said.me, ..std::mem::take(&mut call.spoken_to) } } else { said };
        let said = call.spoken_to.clone();
        self.give(time, What::Input(Input::SpokenTo(said)));
    }

    /// Tells the record what changed about the recording.
    fn tell(&mut self, time: Time) {
        let Some(call) = &mut self.call else { return };
        let now = call.state_now((self.wall)());
        let mut change = changed(&call.told, &now);
        // The time of day belongs to a pause, a resume and the end. In between the record counts it itself.
        if now.state == call.told.state {
            change.remove("wall");
        }
        call.told = now;
        if !change.is_empty() {
            self.give(time, What::Input(Input::Call(change)));
        }
    }

    /// The last message of the call, if it is not out yet.
    fn close(&mut self, time: Time) {
        let Some(call) = self
            .call
            .as_mut()
            .filter(|call| !matches!(call.phase, Phase::Over(_)))
        else {
            return;
        };
        call.place.stop(time);
        call.phase = Phase::Over(time.steady_ms);
        self.tell(time);
        let Some(call) = &mut self.call else { return };
        let counts = call
            .record
            .as_mut()
            .and_then(|record| record.with(|record| record.keeper.counts()).ok());
        eprintln!(
            "[echoledger] the record of a call ended: {counts:?}, words left out: {}, broke: {}",
            call.left_out, call.breaks
        );
        if call.recorded.keeps_nothing {
            self.empty(time);
        } else {
            self.keep_lines();
        }
    }

    /// The windows keep the lines of a call that is over until the next one. Of a call that keeps nothing they get the whole
    /// call once more, without a line and without a deal: it replaces everything they had, also when a message before it
    /// was lost (contract, section 8).
    fn empty(&mut self, time: Time) {
        let Some(call) = &self.call else { return };
        let seq = call.state.as_ref().map_or(1, |state| state.seq);
        let json = json!({
            "v": 1, "seq": seq, "type": "call.snapshot", "call": &*call.id, "at_ms": call.now(time).rec_ms,
            "data": {
                "part": 1, "last": true, "older": 0, "call": serde_json::to_value(&call.told).unwrap_or_default(),
                "agreed": {"state": "none", "items": []}, "lines": [],
            },
        });
        let message = Message {
            seq,
            kind: "call.snapshot",
            json: json.to_string().into(),
        };
        self.readers.retain(|(_, reader)| reader.give(&message));
    }

    /// The lines of the call as they stand after its last message. When the record broke, what was said before is in no
    /// record any more, and half a call must not stand for the whole one: then the recording has its live captions alone.
    fn keep_lines(&mut self) {
        let (Some(keep), Some(call)) = (&self.keep, &mut self.call) else {
            return;
        };
        if call.breaks > 0 || call.recorded.keeps_nothing {
            return;
        }
        let whole = |record: &mut Record| record.missed(None, None);
        if let Some(Ok(parts)) = call.record.as_mut().map(|record| record.with(whole)) {
            keep(Last {
                recording: call.recorded.recording.clone(),
                contract: call.told.contract.clone(),
                parts,
            });
        }
    }

    fn give(&mut self, time: Time, what: What) {
        let Some(call) = &mut self.call else { return };
        let now = call.now(time);
        let Some(record) = &mut call.record else {
            return;
        };
        match record.with(move |record| record.take(now, what)) {
            Ok(given) => self.hand_on(given),
            Err(broke) => self.begin_again(time, &broke),
        }
    }

    /// A web page wants the whole call.
    fn whole(&mut self, time: Time) {
        let record = self.call.as_mut().and_then(|call| call.record.as_mut());
        if let Some(Err(broke)) = record.map(|record| record.with(Record::whole)) {
            self.begin_again(time, &broke);
        }
    }

    fn begin_again(&mut self, time: Time, broke: &Broke) {
        let Some(call) = &mut self.call else { return };
        call.broke(broke);
        if matches!(call.phase, Phase::Runs) {
            self.open(time);
        }
    }

    /// Everybody who follows gets the messages. Who is gone gets nothing more.
    fn hand_on(&mut self, given: Given) {
        let Some(call) = &mut self.call else { return };
        (call.next_ms, call.away) = (given.next_ms, given.away);
        for message in given.messages {
            self.readers.retain(|(_, reader)| reader.give(&message));
            if message.kind == "call.state" {
                call.state = Some(message);
            }
        }
    }

    fn follow(
        &mut self,
        time: Time,
        label: String,
        from: Option<u64>,
        lines: Option<usize>,
        reader: Box<dyn Reader>,
    ) {
        // A window that asks again has a new page: only that one gets something from here on.
        self.readers.retain(|(name, _)| *name != label);
        let record = self.call.as_mut().and_then(|call| call.record.as_mut());
        // What it missed goes to this window alone, before anything new can come.
        match record.map(|record| record.with(move |record| record.missed(from, lines))) {
            None => self.readers.push((label, reader)),
            Some(Ok(missed)) => {
                if missed.iter().all(|message| reader.give(message)) {
                    self.readers.push((label, reader));
                }
            }
            Some(Err(broke)) => {
                self.readers.push((label, reader));
                self.begin_again(time, &broke);
            }
        }
    }
}

/// Ear 1's own number of the line these words are of.
fn line_of(input: &Input) -> Option<u64> {
    match input {
        Input::Words(line) => Some(line.ear_line),
        Input::End(line) => Some(line.ear_line),
        Input::Gone(line) => Some(line.ear_line),
        Input::OwnTranslation(line) => Some(line.ear_line),
        _ => None,
    }
}

/// The state in a `call.state`.
fn state_in(message: &Message) -> Option<CallState> {
    #[derive(Deserialize)]
    struct Whole {
        data: CallState,
    }
    serde_json::from_str::<Whole>(&message.json)
        .ok()
        .map(|whole| whole.data)
}

/// Whether the relay has something to do for the call: the checks are on, and there are captions to check, or the recording
/// is over and the agreement and the last results still come.
fn takes_part(state: &CallState) -> bool {
    state.checks == Checks::On && (state.captions != Captions::Off || state.state == Moment::After)
}

/// Starts the worker on a thread of its own. It ends with [`Order::Stop`]. Should it break itself, outside the record, it is
/// over until the switch goes on again: whatever is put in is dropped, and the app and the recording go on.
pub fn start(desk: Desk, clock: impl Fn() -> Time + Send + 'static) -> std::io::Result<Door> {
    let (door, orders) = queue();
    let shut = orders.shutter();
    let broke = move |broke: Broke| {
        shut();
        eprintln!(
            "[echoledger] the worker of the call record broke at {}",
            broke.0
        );
    };
    guarded("el-call-desk", move || run(desk, &orders, clock), broke)?;
    Ok(door)
}

fn run(mut desk: Desk, orders: &Orders, clock: impl Fn() -> Time) {
    /// While something is due soon it looks at the clock this often: a wait stands still while the computer sleeps, the
    /// steady clock does not.
    const NAP_MS: u64 = 1_000;
    const SOON_MS: u64 = 10_000;
    loop {
        let wait = desk.due().map(|due| {
            let left = due.saturating_sub(clock().steady_ms).max(1);
            Duration::from_millis(if left <= SOON_MS {
                left.min(NAP_MS)
            } else {
                left
            })
        });
        let next = orders.next(wait);
        desk.missed(clock(), orders.dropped());
        match next {
            Next::Order(Order::Stop) | Next::Closed => return desk.stop(clock()),
            Next::Order(order) => desk.take(clock(), order),
            Next::Nothing => desk.tick(clock()),
        }
    }
}

#[cfg(test)]
mod tests;
