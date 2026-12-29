//! A call in virtual time. The steady clock never stands still; the recording's clock does, in a pause and while the
//! computer sleeps. `tick` comes exactly when `next_ms` says. Late readers come on the way and must end up knowing the
//! same as the one who was there from the start.

use std::cell::{Cell, RefCell};
use std::collections::{BTreeMap, BTreeSet};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::sync::Once;

use madad_core::key_facts::said_numbers;
use madad_core::names::NameList;
use madad_record::input::{self, Input};
use madad_record::output::{Job, Message, Out};
use madad_record::record::{Agreed, AgreedState, CallState, Card, Checks, Deal, Fact, Line, Moment, OfferState, Proof, Say, Side, State};
use madad_record::{Keeper, Now, Settings};
use serde::Deserialize;
use serde_json::Value;

use super::judge::{Broken, Judge, Setting, judge};
use super::reader::{Part, Reader, Took};
use super::saved::{Clock, Envelope, START, Sent};

/// Rules of the crate's own interface, beside those of the contract in `judge::RULES`.
pub const RUN_RULES: &[(&str, &str)] = &[
    ("panic", "nothing that comes in makes the keeper panic"),
    ("restless", "after a tick the next one is not due at once again, and none is due after the end"),
    ("stamp", "seq and kind beside a message are those in it, and at_ms is the recording's clock now"),
    ("whole", "a line that is not all of what ear 1 ended says that it was cut (4.1)"),
    ("job", "work is handed out for a line that is there, with its present words, once, and none after the end"),
    ("snapshot", "a snapshot has all that is known, in parts of at most 64 KiB, the newest line first (8)"),
    ("replay", "a replay is every message from there on, letter for letter (8)"),
    ("late-reader", "who comes late ends with the same as who was there from the start (8)"),
    ("command", "a yes by hand, the end of a read back, another day and what was missed do what sections 6 and 7 say, and only then"),
    ("nobody", "a line that nobody can hear again waits for nothing, and gets no red line because of it (5)"),
    ("named", "what our user asked for names his command: the round of listening, and the sentence that answers him (6.2, 7)"),
    ("strange", "a word that the contract does not know is never passed on (3)"),
    ("secret", "no sentence, deal or web page holds the text, a number or the limit of our user's own rule, or more than the kind of its card (6.1)"),
];

#[derive(Clone)]
pub struct Begin {
    pub call: String,
    pub state: CallState,
    pub hear_all_of_me: bool,
    /// Some answers of the models are not certain, and some cannot be believed (`certain`, `believable`).
    pub doubts_models: bool,
}

/// Stand in for the two questions about a model's answer. All they have to do is to say yes and no, always the same for the
/// same answer.
fn certain(_: &str, _: Option<&str>, answer: &str, _: &str, _: &str, _: &NameList) -> bool {
    !answer.len().is_multiple_of(3)
}

fn believable(_: &str, _: Option<&str>, answer: &str, _: &str, _: &str, _: &NameList) -> bool {
    !answer.len().is_multiple_of(4)
}

pub fn keeper(begin: &Begin, now: Now) -> (Keeper, Vec<Out>) {
    let (mut keeper, first) = Keeper::new(&begin.call, now, begin.state.clone(), Settings { hear_all_of_me: begin.hear_all_of_me });
    if begin.doubts_models {
        keeper.trust_with(certain, believable);
    }
    (keeper, first)
}

/// Something happens, `at` ms after the recording began, not counting the time the computer slept.
#[derive(Clone)]
pub struct Fed {
    pub at: u64,
    pub what: What,
}

#[derive(Clone)]
#[allow(clippy::large_enum_variant, reason = "nearly every one is an input")]
pub enum What {
    In(Input),
    /// From the relay as text, whatever it is.
    Text(String),
    /// From a relay of a later version: a word in it is one that nobody knows here. The number chooses which.
    Strange(Input, u64),
    /// The computer sleeps: nothing is called, and the recording stands still.
    Sleep(u64),
    /// A tick that nobody asked for.
    Tick,
    /// A reader comes late and wants at most so many lines.
    Late(Option<usize>),
    /// Our user does something with what is on the screen now; the number chooses what.
    Tap(u64),
}

impl Fed {
    pub fn new(at: u64, input: Input) -> Self {
        Fed { at, what: What::In(input) }
    }

    /// For a list of inputs: what it is, and the id it is about. Never the words.
    pub fn name(&self) -> String {
        let of = |id: &str, more: String| format!("{id} {more}").trim_end().to_string();
        let what = match &self.what {
            What::In(input) => match input {
                Input::Call(fields) => format!("call {}", fields.keys().cloned().collect::<Vec<_>>().join(",")),
                Input::Names(names) => format!("names {}", names.len()),
                Input::FileNames(said) => format!("file_names {}", said.names.len()),
                Input::Relay(relay) => format!("relay {relay:?}"),
                Input::Ears(ears) => format!("ears {:?}", ears.mode),
                Input::Words(one) => {
                    format!("words {:?} {} from {} ({} and {})", one.side, one.ear_line, one.start_ms, one.fixed.len(), one.moving.len())
                }
                Input::End(one) => format!("end {:?} {} from {} to {}", one.side, one.ear_line, one.start_ms, one.end_ms),
                Input::Gone(one) => format!("gone {:?} {}", one.side, one.ear_line),
                Input::OwnTranslation(one) => format!("own_translation {:?} {}", one.side, one.ear_line),
                Input::Break(one) => format!("break {:?}", one.side),
                Input::Settled(one) => {
                    let states: Vec<String> = one.facts.iter().map(|fact| format!("{}={:?}", fact.id, fact.state)).collect();
                    format!("settled {}", of(&one.line_id, states.join(" ")))
                }
                Input::Fact(one) => {
                    format!("fact {} {:?} round {} by {:?}", of(&one.line_id, one.fact.id.clone()), one.fact.state, one.round, one.by)
                }
                Input::NotHeardAgain(one) => {
                    let about = one.fact_id.as_ref().map_or_else(|| one.line_id.clone(), |id| of(&one.line_id, id.clone()));
                    format!("not_heard_again {about} round {:?}", one.round)
                }
                Input::NotTranslated(one) => format!("not_translated {}", one.line_id),
                Input::Translates(one) => format!("translates {} within {:?}", one.every_line, one.within_ms),
                Input::Translation(one) => format!("translation {}", one.line_id),
                Input::Card(one) => format!("card {} check {}", one.item.id, one.item.check),
                Input::CardGone(one) => format!("card_gone {} {:?}", one.id, one.reason),
                Input::Say(one) => format!("say {}", one.item.id),
                Input::SayGone(one) => format!("say_gone {} {:?}", one.id, one.reason),
                Input::Sentences(one) => format!("sentences {:?}", one.state),
                Input::Looks(one) => format!("looks {:?}", one.state),
                Input::Translator(one) => format!("translator {:?}", one.state),
                Input::Pack(one) => format!("pack {:?}", one.state),
                Input::SpokenTo(one) => format!("spoken_to, {} people", one.people.len()),
                Input::Agreed(one) => format!("agreed {:?} {} items", one.item.state, one.item.items.len()),
                Input::Command(one) => format!("command {} {}", one.command, one.command_id),
            },
            What::Text(text) => match serde_json::from_str(text) {
                Ok(input) => return format!("{} (as text)", Fed::new(self.at, input).name()),
                Err(_) => format!("an unreadable text of {} bytes", text.len()),
            },
            What::Strange(..) => "a result of a later version".into(),
            What::Sleep(ms) => format!("sleep {ms} ms"),
            What::Tick => "tick".into(),
            What::Late(lines) => format!("a late reader, lines {lines:?}"),
            What::Tap(_) => "a tap".into(),
        };
        format!("{:>8} {what}", self.at)
    }
}

/// The part that is tested.
pub trait Record {
    fn take(&mut self, now: Now, input: Input) -> Vec<Out>;
    fn take_json(&mut self, now: Now, text: &str) -> Vec<Out>;
    fn tick(&mut self, now: Now) -> Vec<Out>;
    fn next_ms(&self) -> Option<u64>;
    fn catch_up(&self, from: Option<u64>, lines: Option<usize>) -> Vec<Message>;
}

impl Record for Keeper {
    fn take(&mut self, now: Now, input: Input) -> Vec<Out> {
        Keeper::take(self, now, input)
    }
    fn take_json(&mut self, now: Now, text: &str) -> Vec<Out> {
        Keeper::take_json(self, now, text)
    }
    fn tick(&mut self, now: Now) -> Vec<Out> {
        Keeper::tick(self, now)
    }
    fn next_ms(&self) -> Option<u64> {
        Keeper::next_ms(self)
    }
    fn catch_up(&self, from: Option<u64>, lines: Option<usize>) -> Vec<Message> {
        Keeper::catch_up(self, from, lines)
    }
}

/// Who is on the other side of the inputs: the ears, the checks and our user.
pub trait Relay {
    fn see(&mut self, _message: &Envelope) {}
    /// An input as it is known now: the ids are those the keeper gave.
    fn fit(&mut self, input: Input, _seen: &Reader) -> Input {
        input
    }
    /// What comes back for work, and after how many ms.
    fn answer(&mut self, _job: &Job, _seen: &Reader) -> Vec<(u64, Input)> {
        Vec::new()
    }
    fn tap(&mut self, _which: u64, _seen: &Reader) -> Option<Input> {
        None
    }
    /// What the relay sends goes in as text, not as an `Input`.
    fn written(&self) -> bool {
        false
    }
}

/// The inputs are already exactly what comes in.
pub struct AsWritten;
impl Relay for AsWritten {}

pub struct Played {
    pub sent: Vec<Sent>,
    pub jobs: Vec<(u64, Job)>,
    /// What went in, as it was in the end: the same list gives the same call again with `AsWritten`.
    pub fed: Vec<Fed>,
    pub setting: Setting,
    /// What broke a rule of the interface.
    pub broken: Vec<Broken>,
    pub reader: Reader,
}

impl Played {
    /// Everything that is wrong with this call: the interface and the contract.
    pub fn judged(mut self) -> (Self, Judge) {
        let mut found = judge(&self.sent, self.setting.clone());
        self.broken.append(&mut found.broken);
        self.broken.sort_by_key(|one| one.seq);
        (self, found)
    }
}

thread_local! {
    static INSIDE: Cell<bool> = const { Cell::new(false) };
    static WHERE: RefCell<String> = const { RefCell::new(String::new()) };
}

/// A panic inside the keeper is a broken rule, not the end of the test. Its message may hold words, so only its place in
/// the code is kept.
fn quiet_panics() {
    static ONCE: Once = Once::new();
    ONCE.call_once(|| {
        let before = std::panic::take_hook();
        std::panic::set_hook(Box::new(move |info| {
            if INSIDE.get() {
                let place = info.location().map_or("somewhere".to_string(), |at| format!("{}:{}", at.file(), at.line()));
                WHERE.with(|at| *at.borrow_mut() = place);
            } else {
                before(info);
            }
        }));
    });
}

fn guarded<T>(work: impl FnOnce() -> T) -> Result<T, String> {
    quiet_panics();
    INSIDE.set(true);
    let done = catch_unwind(AssertUnwindSafe(work));
    INSIDE.set(false);
    done.map_err(|_| WHERE.with(|at| at.borrow().clone()))
}

/// Plays a call through the keeper.
pub fn play(begin: &Begin, moves: &[Fed], relay: &mut dyn Relay) -> Played {
    play_with(keeper, begin, moves, relay)
}

struct Run<'a, R> {
    record: R,
    relay: &'a mut dyn Relay,
    /// Ms since the recording began, without sleep.
    t: u64,
    slept: u64,
    /// How long the recording has stood still in pauses that are over, and since when it stands now.
    stood: u64,
    stands: Option<u64>,
    queue: BTreeMap<(u64, u64), What>,
    count: u64,
    late: Vec<(Reader, bool)>,
    heard_again: BTreeSet<String>,
    commands: BTreeSet<String>,
    /// What a fact was, and how many readings it had, when our user wanted it heard again.
    doubted: BTreeMap<String, (State, usize)>,
    /// The command by which our user wants something heard again, while it is taken in.
    began: Option<String>,
    /// The words of ear 1's own end of a whole line, while the record takes it.
    ear_ends: Option<String>,
    /// The sentences that answer a command, and its id.
    answers_to: BTreeMap<String, String>,
    /// The cards that our user has closed.
    closed: BTreeSet<String>,
    /// Our user ended the read back by hand, and has not started another one.
    ended_by_hand: bool,
    /// What our user's own rules say: their texts, and every number in them.
    rules: Vec<String>,
    numbers: Vec<f64>,
    dead: bool,
    out: Played,
}

pub fn play_with<R: Record>(new: impl FnOnce(&Begin, Now) -> (R, Vec<Out>), begin: &Begin, moves: &[Fed], relay: &mut dyn Relay) -> Played {
    let mut setting = Setting::of(Clock::default());
    setting.facts_read = facts_are_read();
    let out = Played { sent: Vec::new(), jobs: Vec::new(), fed: Vec::new(), setting, broken: Vec::new(), reader: Reader::default() };
    let (record, first) = match guarded(|| new(begin, Now { steady_ms: START, rec_ms: 0 })) {
        Ok(made) => made,
        Err(place) => {
            let mut out = out;
            out.broken.push(Broken { seq: 0, rule: "panic", id: "new".into(), what: place });
            return out;
        }
    };
    let queue = moves.iter().enumerate().map(|(k, one)| ((one.at, k as u64), one.what.clone())).collect();
    let mut run = Run {
        record,
        relay,
        t: 0,
        slept: 0,
        stood: 0,
        stands: None,
        queue,
        count: moves.len() as u64,
        late: Vec::new(),
        heard_again: BTreeSet::new(),
        commands: BTreeSet::new(),
        doubted: BTreeMap::new(),
        began: None,
        ear_ends: None,
        answers_to: BTreeMap::new(),
        closed: BTreeSet::new(),
        ended_by_hand: false,
        rules: Vec::new(),
        numbers: Vec::new(),
        dead: false,
        out,
    };
    run.give(first);
    while let Some(((at, _), what)) = run.queue.pop_first() {
        run.until(at.max(run.t));
        run.t = run.t.max(at);
        run.one(what);
        if run.dead {
            break;
        }
    }
    // Nothing comes in any more: whatever is still open ends by itself.
    let last = run.t + 60_000;
    run.until(last);
    run.end()
}

impl<R: Record> Run<'_, R> {
    fn now(&self) -> Now {
        Now { steady_ms: START + self.t + self.slept, rec_ms: self.stands.unwrap_or(self.t - self.stood) }
    }

    fn broke(&mut self, rule: &'static str, id: &str, what: impl Into<String>) {
        self.out.broken.push(Broken { seq: self.out.sent.len() as u64, rule, id: id.into(), what: what.into() });
    }

    fn call(&mut self, id: &str, work: impl FnOnce(&mut R, Now) -> Vec<Out>) {
        let now = self.now();
        match guarded(|| work(&mut self.record, now)) {
            Ok(outs) => self.give(outs),
            Err(place) => {
                self.broke("panic", id, place);
                self.dead = true;
            }
        }
    }

    /// Every tick that is due until then.
    fn until(&mut self, t: u64) {
        let mut again = 0;
        while !self.dead {
            let now = self.now().steady_ms;
            let Some(due) = self.record.next_ms() else { return };
            let wait = due.saturating_sub(now);
            if self.t + wait > t {
                return;
            }
            again = if wait == 0 { again + 1 } else { 0 };
            if again > 3 {
                self.broke("restless", "tick", "is due again at once, and nothing changes");
                self.dead = true;
                return;
            }
            self.t += wait;
            self.call("tick", |record, now| record.tick(now));
        }
    }

    fn one(&mut self, what: What) {
        let at = self.t;
        let what = match what {
            What::Tap(which) => match self.relay.tap(which, &self.out.reader) {
                Some(input) => What::In(input),
                None => return,
            },
            What::In(input) => {
                let input = self.relay.fit(input, &self.out.reader);
                use Input::*;
                let sent = matches!(
                    input,
                    Settled(_)
                        | Fact(_)
                        | NotHeardAgain(_)
                        | Translation(_)
                        | NotTranslated(_)
                        | Card(_)
                        | CardGone(_)
                        | Say(_)
                        | SayGone(_)
                        | Agreed(_)
                );
                let command = if let Say(from) = &input { self.answers_to.get(&from.item.id) } else { None };
                if let Some(command) = command {
                    // Whoever writes the sentence hands the name of its command on.
                    let mut json = serde_json::to_value(&input).expect("an input is JSON");
                    json["data"]["item"]["command_id"] = command.as_str().into();
                    What::Text(json.to_string())
                } else if sent && self.relay.written() {
                    What::Text(serde_json::to_string(&input).expect("an input is JSON"))
                } else {
                    What::In(input)
                }
            }
            What::Strange(input, which) => {
                let input = self.relay.fit(input, &self.out.reader);
                What::Text(strange(&serde_json::to_string(&input).expect("an input is JSON"), which))
            }
            other => other,
        };
        self.out.fed.push(Fed { at, what: what.clone() });
        match &what {
            What::In(Input::Card(from)) => self.learn(&from.item),
            What::Text(text) => {
                if let Ok(Input::Card(from)) = serde_json::from_str(text) {
                    self.learn(&from.item);
                }
                if text.contains("\"command_id\"")
                    && let Ok(Value::Object(input)) = serde_json::from_str(text)
                    && let Some((id, command)) = input["data"].get("item").and_then(|say| Some((say["id"].as_str()?, say["command_id"].as_str()?)))
                {
                    self.answers_to.insert(id.to_string(), command.to_string());
                }
            }
            _ => {}
        }
        let nobody = match &what {
            What::In(Input::NotHeardAgain(said)) => Some(said.clone()),
            What::Text(text) => {
                serde_json::from_str(text).ok().and_then(|input| if let Input::NotHeardAgain(said) = input { Some(said) } else { None })
            }
            _ => None,
        };
        if let Some(said) = nobody {
            return self.nobody(&said, what);
        }
        match what {
            What::In(input) => self.input(input),
            What::Text(text) => self.call("take_json", |record, now| record.take_json(now, &text)),
            What::Sleep(ms) => {
                let Now { steady_ms, rec_ms } = self.now();
                self.out.setting.asleep.push((steady_ms, steady_ms + ms));
                self.out.setting.clock.stop(rec_ms, ms);
                self.slept += ms;
                self.call("tick", |record, now| record.tick(now));
            }
            What::Tick => self.call("tick", |record, now| record.tick(now)),
            What::Late(lines) => self.late_reader(lines),
            What::Tap(_) | What::Strange(..) => {}
        }
    }

    fn input(&mut self, input: Input) {
        if let Input::Break(one) = &input {
            let now = self.now().steady_ms;
            self.out.setting.breaks.push_back((now, one.side));
        }
        if let Input::Translator(said) = &input
            && said.state == input::TranslatorState::On
        {
            let now = self.now().steady_ms;
            self.out.setting.translator_is_back.push(now);
        }
        if let Input::Words(words) = &input {
            // The line goes on, also when there is nothing new to show.
            let now = self.now().steady_ms;
            self.out.setting.breaks.retain(|(at, side)| *side != words.side || at + 2_000 < now);
        }
        if matches!(input, Input::Relay(input::Relay::On | input::Relay::New)) {
            // What it was asked before may be lost, so it is asked again. What it has answered is not.
            let lines = &self.out.reader.lines;
            self.heard_again.retain(|id| lines.get(id).is_some_and(|line| line.ears == 2));
        }
        let moment = if let Input::Call(fields) = &input { fields.get("state").and_then(|state| Moment::deserialize(state).ok()) } else { None };
        // The recording goes on with this input, or stands still after it. When it is over, nothing starts it again.
        let is_over = self.out.reader.state.as_ref().is_some_and(|state| matches!(state.state, Moment::After | Moment::Ended));
        if matches!(moment, Some(Moment::Live | Moment::Before))
            && !is_over
            && let Some(rec) = self.stands.take()
        {
            let ms = self.t - self.stood - rec;
            self.stood += ms;
            self.out.setting.clock.stop(rec, ms);
        }
        if let Input::Command(command) = &input {
            self.command(command.clone());
        } else {
            self.ear_ends = if let Input::End(end) = &input { (!end.cut).then(|| end.text.clone()) } else { None };
            self.call(name_of(&input), |record, now| record.take(now, input));
            self.ear_ends = None;
        }
        if matches!(moment, Some(Moment::Paused | Moment::After | Moment::Ended)) && self.stands.is_none() {
            self.stands = Some(self.t - self.stood);
        }
    }

    /// Nobody hears a line or a fact again: a line that waits only for ear 2 is settled at once, and nothing gets a red line
    /// because of it that had none.
    fn nobody(&mut self, said: &input::NotHeardAgain, what: What) {
        let is_red = |fact: &Fact| matches!(fact.state, State::Checking | State::Unsure | State::Ask);
        let of = |message: &Sent| message.message.as_ref().filter(|one| one.data["line"]["id"] == said.line_id.as_str()).map(|one| one.kind.clone());
        let newest = |sent: &[Sent]| sent.iter().rev().find_map(of);
        let waits = said.fact_id.is_none() && newest(&self.out.sent).as_deref() == Some("line.final");
        let before = self.out.reader.lines.get(&said.line_id).cloned();
        match what {
            What::Text(text) => self.call("take_json", |record, now| record.take_json(now, &text)),
            _ => self.call("not_heard_again", |record, now| record.take(now, Input::NotHeardAgain(said.clone()))),
        }
        let (Some(before), Some(after)) = (before, self.out.reader.lines.get(&said.line_id).cloned()) else { return };
        if waits && newest(&self.out.sent).as_deref() == Some("line.final") {
            self.broke("nobody", &said.line_id, "waits for an ear, and nobody can hear it again");
        }
        // Nothing of it is open any more, when it was said for the whole line.
        let is_open = |fact: &&Fact| said.fact_id.is_none() && after.state != State::Moving && matches!(fact.state, State::Held | State::Checking);
        if newest(&self.out.sent).as_deref() != Some("line.final") {
            for fact in after.facts.iter().filter(is_open) {
                self.broke("nobody", &fact.id, format!("is {:?}, and nobody can hear it again", fact.state));
            }
        }
        for fact in after.facts.iter().filter(|fact| is_red(fact)) {
            let was = before.facts.iter().find(|one| one.id == fact.id).filter(|one| is_red(one));
            // Our user doubted it, and nobody knows more than before.
            let is_as_before = self.doubted.get(&fact.id).is_some_and(|(state, readings)| {
                matches!(state, State::Clear | State::NotChecked) && *readings == fact.readings.len() && fact.state != State::Checking
            });
            // Two ears had heard a word in two ways, and now it is known that no third one will say who is right.
            let may_end =
                fact.state == State::Unsure && before.facts.iter().any(|one| one.id == fact.id && one.state == State::Held && one.readings.len() > 1);
            if (was.is_none() && !may_end) || (is_as_before && was.is_some_and(|was| was.state == State::Checking)) {
                self.broke("nobody", &fact.id, format!("is {:?} because nobody could hear it again", fact.state));
            }
        }
    }

    fn doubted_by_hand(&mut self, envelope: &Envelope) {
        let (Some(line), Some(id)) = (envelope.data["line"]["id"].as_str(), envelope.data["fact_id"].as_str()) else { return };
        let fact = self.out.reader.lines.get(line).and_then(|line| line.facts.iter().find(|fact| fact.id == id));
        if let Some(fact) = fact.filter(|fact| fact.state != State::Checking) {
            self.doubted.insert(id.to_string(), (fact.state, fact.readings.len()));
        }
    }

    /// What our user wants from the deal, a day or the last minute. All of it hangs only on what every reader sees.
    fn command(&mut self, command: input::Command) {
        let (sent, jobs) = (self.out.sent.len(), self.out.jobs.len());
        let Reader { state, agreed, card, .. } = self.out.reader.clone();
        let name = command.command.clone();
        let state = state.filter(|state| state.state != Moment::Ended);
        let counts = state.is_some() && self.out.sent[0].message.as_ref().is_some_and(|first| first.call == command.call);
        let is_new = counts && self.commands.insert(command.command_id.clone());
        let is_read = matches!(agreed.state, AgreedState::ReadingBack | AgreedState::WaitingThem | AgreedState::WaitingMe);
        let of = |name: &str| command.data.get(name).and_then(Value::as_str).unwrap_or_default();
        let wanted = match name.as_str() {
            "agreed.they_said_yes" if state.is_some_and(|state| state.checks != Checks::On) && agreed.state == AgreedState::WaitingThem => {
                Some(Some(they_said_yes(&agreed)))
            }
            "agreed.stop" if is_read => Some(Some(nothing_is_agreed(&agreed))),
            "card.day" if card.is_some_and(|card| card.id == of("card_id") && is_good_day(&card, of("date"))) => Some(None),
            "say.missed" => Some(None),
            "agreed.they_said_yes" | "agreed.stop" | "card.day" => None,
            _ => {
                if name == "agreed.read_back" && is_new {
                    self.ended_by_hand = false;
                }
                self.began = (is_new && name == "line.listen_again").then(|| command.command_id.clone());
                self.call("command", |record, now| record.take(now, Input::Command(command)));
                self.began = None;
                return;
            }
        }
        .filter(|_| is_new);
        self.call("command", |record, now| record.take(now, Input::Command(command)));
        if self.dead {
            return;
        }
        let handed_on = self.out.jobs[jobs..].iter().filter(|(_, job)| matches!(job, Job::Command(_))).count();
        if handed_on != usize::from(wanted.is_some()) {
            self.broke("command", &name, format!("is handed on {handed_on} times"));
        }
        let wanted = wanted.flatten();
        self.ended_by_hand |= wanted.is_some();
        match wanted {
            Some(deal) if without_notes(&self.out.reader.agreed) != deal => {
                self.broke("command", &name, "does not make the deal that follows from it")
            }
            None if self.out.sent.len() > sent => self.broke("command", &name, "changes what the readers see"),
            _ => {}
        }
    }

    fn give(&mut self, outs: Vec<Out>) {
        let Now { steady_ms, rec_ms } = self.now();
        for out in outs {
            match out {
                Out::Send(message) => {
                    let sent = Sent::new(steady_ms, message.json.clone());
                    if message.json.contains(STRANGE) {
                        self.broke("strange", message.kind, "passes on a word that nobody knows");
                    }
                    if let Some(envelope) = &sent.message {
                        if envelope.seq != message.seq || envelope.kind != message.kind || envelope.at_ms != rec_ms {
                            let what = format!("a {} says at_ms {} at {rec_ms}", envelope.kind, envelope.at_ms);
                            self.broke("stamp", &envelope.kind, what);
                        }
                        if envelope.kind == "fact.checking" && envelope.data["by"] == "user" {
                            self.doubted_by_hand(envelope);
                        }
                        if envelope.kind == "line.final" && envelope.data["line"]["cut"] != true && !self.ended_by_ear(envelope) {
                            self.broke("whole", envelope.data["line"]["id"].as_str().unwrap_or_default(), "is no cut line, and ear 1 did not end it with just these words");
                        }
                        self.named(envelope);
                        self.come_back(envelope);
                        self.out.reader.take(envelope);
                        self.secret(&message);
                        let is_read =
                            matches!(self.out.reader.agreed.state, AgreedState::ReadingBack | AgreedState::WaitingThem | AgreedState::WaitingMe);
                        if self.ended_by_hand && is_read && message.kind == "agreed.changed" {
                            self.broke("command", message.kind, "goes back to a read back that our user has ended");
                        }
                        for (reader, _) in &mut self.late {
                            reader.take(envelope);
                        }
                        self.relay.see(envelope);
                    }
                    self.out.sent.push(sent);
                }
                Out::Do(job) => {
                    self.job(&job);
                    let answers = self.relay.answer(&job, &self.out.reader);
                    if let Job::Command(command) = &job {
                        let says =
                            answers.iter().filter_map(|(_, input)| if let Input::Say(from) = input { Some(from.item.id.clone()) } else { None });
                        self.answers_to.extend(says.map(|id| (id, command.command_id.clone())));
                    }
                    for (after, input) in answers {
                        self.count += 1;
                        self.queue.insert((self.t + after, self.count), What::In(input));
                    }
                    self.out.jobs.push((steady_ms, job));
                }
            }
        }
    }

    /// Whether these are the words with which ear 1 ends a line now, all of them.
    fn ended_by_ear(&self, envelope: &Envelope) -> bool {
        let words = envelope.data["line"]["heard"]["text"].as_str().unwrap_or_default();
        self.ear_ends.as_ref().is_some_and(|text| text.split_whitespace().collect::<Vec<_>>().join(" ") == words)
    }

    /// What our user asked for says so.
    fn named(&mut self, envelope: &Envelope) {
        let Envelope { kind, data, .. } = envelope;
        let command = data.get("command_id").and_then(Value::as_str);
        if kind == "say.text" {
            let id = data["id"].as_str().unwrap_or_default();
            if command != self.answers_to.get(id).map(String::as_str) {
                let what = if command.is_some() { "names a command that it does not answer" } else { "does not name the command it answers" };
                self.broke("named", id, what);
            }
        } else if kind == "fact.checking" && data["by"] == "user" && self.began.is_some() && command != self.began.as_deref() {
            self.broke("named", data["fact_id"].as_str().unwrap_or_default(), "is heard again for our user, and does not name his command");
        }
    }

    /// A card that our user has closed stays away. The same thing said anew has another id.
    fn come_back(&mut self, envelope: &Envelope) {
        let Envelope { kind, data, .. } = envelope;
        if kind == "check.gone" && matches!(data["reason"].as_str(), Some("closed" | "not_important" | "wrong")) {
            self.closed.extend(data["card_id"].as_str().map(String::from));
        }
        if kind == "check.card" && data["card"]["id"].as_str().is_some_and(|id| self.closed.contains(id)) {
            self.broke("command", data["card"]["id"].as_str().unwrap_or_default(), "comes back, and our user has closed it");
        }
    }

    /// A card that stands on one of our user's own rules tells what nobody else may know.
    fn learn(&mut self, card: &Card) {
        let rules = card.proof.iter().flatten().filter_map(|proof| if let Proof::Rule { text, .. } = proof { Some(text.clone()) } else { None });
        let before = self.rules.len();
        self.rules.extend(rules);
        if self.rules.len() == before && card.check != 6 {
            return;
        }
        let limit = card.vars.as_ref().and_then(|vars| vars.get("limit")?.get("value")?.as_f64());
        let said = self.rules[before..].iter().flat_map(|text| said_numbers(text, Some("en")));
        let numbers: Vec<f64> = said.chain(limit).collect();
        self.numbers.extend(numbers);
    }

    /// What everybody may read: a sentence, the deal, and everything on a web page.
    fn secret(&mut self, message: &Message) {
        if matches!(message.kind, "check.card" | "call.snapshot") && message.json.contains("\"private\":true") {
            let page: Value = serde_json::from_str(&message.for_web().json).unwrap_or_default();
            let card = page.pointer("/data/card").and_then(Value::as_object).filter(|card| card.get("private") == Some(&true.into()));
            let may_stand = |field: &String| matches!(field.as_str(), "id" | "check" | "level" | "title_key" | "private");
            if card.is_some_and(|card| !card.keys().all(may_stand)) {
                self.broke("secret", message.kind, "tells a web page more of a private card than its kind");
            }
        }
        if self.rules.is_empty() && self.numbers.is_empty() {
            return;
        }
        let web = message.for_web();
        let holds_rule = |text: &str| self.rules.iter().any(|rule| text.contains(rule.as_str()));
        let is_open = matches!(message.kind, "say.text" | "agreed.changed");
        if holds_rule(&web.json) || (is_open && holds_rule(&message.json)) {
            self.broke("secret", message.kind, "holds the text of a rule");
        }
        // In a line stands only what was said.
        let data = serde_json::from_str::<Envelope>(&web.json).map(|envelope| envelope.data).unwrap_or_default();
        let parts: Vec<&Value> = match message.kind {
            "say.text" | "agreed.changed" | "check.card" => vec![&data],
            "call.snapshot" => ["say", "agreed", "card"].iter().filter_map(|part| data.get(part)).collect(),
            _ => return,
        };
        let facts = self.out.reader.lines.values().flat_map(|line| &line.facts);
        let was_said: Vec<f64> = facts.filter_map(|fact| fact.value.as_ref().and_then(Value::as_f64)).collect();
        let secret: Vec<f64> = self.numbers.iter().copied().filter(|number| !was_said.contains(number)).collect();
        // The deal is for both sides, so what stands in it may be said. It has to prove itself what it says.
        let items = self.out.reader.agreed.items.iter();
        let values = items.flat_map(|item| item.deal.iter().map(|deal| &deal.value).chain(item.offer.iter().map(|offer| &offer.value)));
        let in_deal: Vec<f64> = values.filter_map(|value| value.value.as_ref()?.as_f64()).collect();
        let hidden: Vec<f64> = secret.iter().copied().filter(|number| !in_deal.contains(number)).collect();
        if parts.into_iter().any(|part| tells(part, if part.get("items").is_some() { &secret } else { &hidden })) {
            self.broke("secret", message.kind, "holds a number that only a rule says");
        }
    }

    fn job(&mut self, job: &Job) {
        let reader = &self.out.reader;
        let ended = reader.state.as_ref().is_some_and(|state| state.state == Moment::Ended);
        let line = |id: &str| reader.lines.get(id);
        let (id, wrong) = match job {
            Job::SecondEar(job) => {
                let fits = |line: &Line| {
                    line.heard.as_ref().is_some_and(|heard| heard.text == job.heard)
                        && line.end_ms == Some(job.end_ms)
                        && line.start_ms == job.start_ms
                };
                // It may leave just before the `line.final` it belongs to.
                let moving = |line: &Line| line.state == State::Moving;
                let wrong = line(&job.line_id).is_some_and(|line| !moving(line) && !fits(line));
                (
                    job.line_id.clone(),
                    (wrong || !self.heard_again.insert(job.line_id.clone())).then_some("second_ear has other words, or comes twice"),
                )
            }
            Job::ListenAgain(job) => {
                let there =
                    line(&job.line_id).is_some_and(|line| line.facts.iter().any(|fact| fact.id == job.fact_id) && line.shown.text == job.shown);
                let wrong = if !there { Some("listen_again names a fact or words that are not there") } else { None };
                let first = (job.round < 2).then_some("listen_again has round 1, and that is the relay's own listening");
                (job.fact_id.clone(), wrong.or(first))
            }
            Job::StopListening { fact_id, .. } => (fact_id.clone(), None),
            Job::Translate(job) => (
                job.line_id.clone(),
                (line(&job.line_id).is_none() || job.text.is_empty()).then_some("translate has no words, or its line is not there"),
            ),
            Job::Command(command) => (command.command.clone(), None),
        };
        if let Some(wrong) = wrong {
            self.broke("job", &id, wrong);
        }
        if ended {
            self.broke("job", &id, "is handed out after the end");
        }
    }

    fn late_reader(&mut self, lines: Option<usize>) {
        let last = self.out.sent.len() as u64;
        let asked = guarded(|| (self.record.catch_up(None, lines), self.record.catch_up(Some(last.saturating_sub(12).max(1)), lines)));
        let Ok((parts, replay)) = asked else {
            self.dead = true;
            return self.broke("panic", "catch_up", "a late reader");
        };
        let found = snapshot(&parts, &self.out.reader, lines);
        parts.iter().for_each(|part| self.secret(part));
        self.out.broken.extend(found);
        // The last messages again, or a snapshot when they are not kept any more.
        if replay.first().is_none_or(|first| first.kind != "call.snapshot") {
            let from = last.saturating_sub(12).max(1) as usize - 1;
            let same = replay.iter().map(|message| &message.json).eq(self.out.sent[from..].iter().map(|sent| &sent.text));
            if !same {
                self.broke("replay", "catch_up", format!("{} messages from {}, not what was sent", replay.len(), from + 1));
            }
        }
        let mut reader = Reader::default();
        for part in &parts {
            if let Ok(envelope) = serde_json::from_str::<Envelope>(&part.json) {
                reader.take(&envelope);
            }
        }
        self.late.push((reader, lines.is_none()));
    }

    fn end(mut self) -> Played {
        if !self.dead && self.out.reader.state.as_ref().is_some_and(|state| state.state == Moment::Ended) && self.record.next_ms().is_some() {
            self.broke("restless", "tick", "is due after the end of the call");
        }
        for (late, all) in std::mem::take(&mut self.late) {
            for id in late.differs(&self.out.reader, all) {
                self.broke("late-reader", &id, "is another one for the reader who came late");
            }
        }
        self.out
    }
}

/// What stands in place of a word of the contract in a result of a later version.
pub const STRANGE: &str = "later_word";

/// The same JSON with one word of the contract changed into one that nobody knows.
fn strange(json: &str, which: u64) -> String {
    let words = [
        "ear1",
        "ear2",
        "clear",
        "held",
        "checking",
        "ask",
        "amber",
        "teal",
        "green",
        "reply",
        "draft",
        "agreed",
        "proposed",
        "this_call",
        "rule",
        "them",
        "me",
    ];
    let there: Vec<(usize, &str)> =
        words.iter().flat_map(|word| json.match_indices(&format!(":\"{word}\"")).map(|(at, _)| (at, *word)).collect::<Vec<_>>()).collect();
    let Some((at, word)) = there.get(which as usize % there.len().max(1)) else { return json.to_string() };
    format!("{}:\"{STRANGE}\"{}", &json[..*at], &json[at + word.len() + 3..])
}

/// Whether a sentence, a card or the deal tells one of these numbers. What proves a value may say it: that was said to both, or
/// stands in a document.
fn tells(part: &Value, secret: &[f64]) -> bool {
    let values: Vec<&Value> = match part.get("items").and_then(Value::as_array) {
        Some(items) => items.iter().flat_map(|item| ["topic", "deal", "offer"].into_iter().filter_map(|field| item.get(field))).collect(),
        None => vec![part.get("card").unwrap_or(part)],
    };
    values.into_iter().any(|value| {
        let proofs = value.get("proof").and_then(Value::as_array).into_iter().flatten();
        let quoted: Vec<f64> = proofs.filter_map(|proof| proof.get("quote")?.as_str()).flat_map(numbers_of).collect();
        let secret: Vec<f64> = secret.iter().copied().filter(|number| !quoted.contains(number)).collect();
        holds_number(value, &secret)
    })
}

fn numbers_of(text: &str) -> Vec<f64> {
    ["en", "ar", "ur"].into_iter().flat_map(|lang| said_numbers(text, Some(lang))).collect()
}

/// Whether a number stands in a text or a value. Times and versions are no values.
fn holds_number(value: &Value, numbers: &[f64]) -> bool {
    match value {
        Value::String(text) => numbers_of(text).iter().any(|number| numbers.contains(number)),
        Value::Number(number) => number.as_f64().is_some_and(|number| numbers.contains(&number)),
        Value::Array(list) => list.iter().any(|value| holds_number(value, numbers)),
        Value::Object(fields) => {
            let is_value =
                |field: &str| !field.ends_with("_ms") && !field.ends_with("id") && !matches!(field, "version" | "check" | "at" | "agreed_at");
            fields.iter().any(|(field, value)| is_value(field) && holds_number(value, numbers))
        }
        _ => false,
    }
}

/// Their yes covers what was read back; what was said after that stays an offer.
fn they_said_yes(before: &Agreed) -> Agreed {
    let mut deal = before.clone();
    for item in &mut deal.items {
        if let Some(offer) = item.offer.take_if(|offer| offer.state != OfferState::Proposed) {
            let mut proof = offer.proof;
            proof.push(Proof::User { text: String::new(), at: String::new(), said_by: Some(Side::Them) });
            (item.deal, item.version) = (Some(Deal { value: offer.value, proof }), item.version + 1);
        }
    }
    let is_all = deal.items.iter().all(|item| item.offer.is_none());
    (deal.state, deal.agreed_at) = (if is_all { AgreedState::Agreed } else { AgreedState::Draft }, None);
    without_notes(&deal)
}

fn nothing_is_agreed(before: &Agreed) -> Agreed {
    let mut deal = before.clone();
    (deal.state, deal.agreed_at) = (AgreedState::Draft, None);
    for offer in deal.items.iter_mut().filter_map(|item| item.offer.as_mut()) {
        offer.state = OfferState::Proposed;
    }
    without_notes(&deal)
}

/// The deal without the words and the moment of a yes by hand.
fn without_notes(deal: &Agreed) -> Agreed {
    let mut deal = Agreed { agreed_at: None, ..deal.clone() };
    for proof in deal.items.iter_mut().filter_map(|item| item.deal.as_mut()).flat_map(|deal| &mut deal.proof) {
        if let Proof::User { text, at, said_by: Some(_) } = proof {
            (*text, *at) = (String::new(), String::new());
        }
    }
    deal
}

/// Another day of the week on the card, good for both sides.
fn is_good_day(card: &Card, date: &str) -> bool {
    let days = card.vars.as_ref().and_then(|vars| vars.get("days")).and_then(Value::as_array);
    card.check == 4 && days.is_some_and(|days| days.iter().any(|day| day["date"] == date && day["off"] == false))
}

fn name_of(input: &Input) -> &'static str {
    match input {
        Input::Call(_) => "call",
        Input::Names(_) => "names",
        Input::Relay(_) => "relay",
        Input::Ears(_) => "ears",
        Input::Words(_) => "words",
        Input::End(_) => "end",
        Input::Gone(_) => "gone",
        Input::OwnTranslation(_) => "own_translation",
        Input::Break(_) => "break",
        Input::Settled(_) => "settled",
        Input::Fact(_) => "fact",
        Input::NotHeardAgain(_) => "not_heard_again",
        Input::NotTranslated(_) => "not_translated",
        Input::Translates(_) => "translates",
        Input::Translation(_) => "translation",
        Input::Card(_) => "card",
        Input::CardGone(_) => "card_gone",
        Input::Say(_) => "say",
        Input::SayGone(_) => "say_gone",
        Input::Sentences(_) => "sentences",
        Input::Looks(_) => "looks",
        Input::Translator(_) => "translator",
        Input::Pack(_) => "pack",
        Input::FileNames(_) => "file_names",
        Input::SpokenTo(_) => "spoken_to",
        Input::Agreed(_) => "agreed",
        Input::Command(_) => "command",
    }
}

/// Whether `madad_record::facts` finds anything yet: without it no fact has a place in a translation.
pub fn facts_are_read() -> bool {
    !madad_record::facts::moving("I can pay fifty percent first.", "en", &NameList::new(&[])).is_empty()
}

/// Every line these three stand on.
pub fn pointed_at(card: Option<&Card>, say: Option<&Say>, agreed: &Agreed) -> BTreeSet<String> {
    let of_call = |proofs: &[Proof]| -> Vec<String> {
        proofs.iter().filter_map(|proof| if let Proof::ThisCall { line_id, .. } = proof { Some(line_id.clone()) } else { None }).collect()
    };
    let mut found: BTreeSet<String> = BTreeSet::new();
    if let Some(card) = card {
        found.extend(card.why.iter().map(|why| why.line_id.clone()));
        found.extend(of_call(card.proof.as_deref().unwrap_or_default()));
    }
    if let Some(say) = say {
        found.insert(say.why.line_id.clone());
        found.extend(say.points.iter().map(|point| point.line_id.clone()));
        found.extend(of_call(&say.sources));
    }
    for item in &agreed.items {
        found.extend(item.deal.iter().flat_map(|deal| of_call(&deal.proof)));
        found.extend(item.offer.iter().flat_map(|offer| of_call(&offer.proof)));
    }
    found
}

/// The parts of a snapshot against what a reader knows that was there from the start (section 8).
pub fn snapshot(parts: &[Message], full: &Reader, most: Option<usize>) -> Vec<Broken> {
    let mut wrong: Vec<(String, String)> = Vec::new();
    let mut late = Reader::default();
    let mut given: Vec<String> = Vec::new();
    let mut newest = u64::MAX;
    let pointed = pointed_at(full.card.as_ref(), full.say.as_ref(), &full.agreed);
    for (k, message) in parts.iter().enumerate() {
        let name = format!("part {}", k + 1);
        let mut say = |fits: bool, what: &str| {
            if !fits {
                wrong.push((name.clone(), what.to_string()));
            }
        };
        say(message.json.len() <= 64 * 1024, "is larger than 64 KiB");
        let envelope: Option<Envelope> = serde_json::from_str(&message.json).ok();
        let Some((envelope, part)) = envelope.and_then(|one| Some((one.clone(), Part::deserialize(&one.data).ok()?))) else {
            say(false, "cannot be read");
            continue;
        };
        say(envelope.kind == "call.snapshot" && message.kind == "call.snapshot", "is no call.snapshot");
        say(envelope.seq == full.last && message.seq == full.last, "does not have the seq of the newest message");
        say(part.part as usize == k + 1 && part.last == (k + 1 == parts.len()), "is not numbered from 1 to the last");
        say((k == 0) == part.call.is_some() && (k == 0) == part.agreed.is_some(), "call and agreed do not stand in part 1 alone");
        say(k == 0 || (part.card.is_none() && part.say.is_none()), "has a card or a sentence, and that is for part 1");
        for (i, line) in part.lines.iter().enumerate() {
            say(full.lines.get(&line.id) == Some(line), &format!("{} is another record", line.id));
            say(!given.contains(&line.id), &format!("{} comes twice", line.id));
            say(i == 0 || part.lines[i - 1].start_ms >= line.start_ms, "does not have the newest line first");
            if !pointed.contains(&line.id) {
                say(line.start_ms <= newest, "has a newer line than the part before");
                newest = line.start_ms;
            }
            given.push(line.id.clone());
        }
        if k == 0 {
            say(
                pointed.iter().all(|id| given.contains(id) || !full.lines.contains_key(id)),
                "misses a line that the card, the sentence or the deal points to",
            );
        }
        say(part.last || part.older.is_none(), "says how many lines are older, and is not the last");
        if part.last {
            say(part.older == Some(full.lines.len() - given.len().min(full.lines.len())), "says a wrong number of older lines");
        }
        if late.take(&envelope) != Took::Taken {
            say(false, "is not taken by a reader");
        }
    }
    let wanted = full.newest_first().into_iter().take(most.unwrap_or(usize::MAX)).filter(|line| !given.contains(&line.id)).count();
    if wanted > 0 || given.len() > most.unwrap_or(usize::MAX).saturating_add(pointed.len()) {
        wrong.push(("lines".into(), format!("{} are given, {wanted} of the newest are missing", given.len())));
    }
    for id in late.differs(full, most.is_none()) {
        wrong.push((id, "is another one in the snapshot".into()));
    }
    wrong.into_iter().map(|(id, what)| Broken { seq: full.last, rule: "snapshot", id, what }).collect()
}
