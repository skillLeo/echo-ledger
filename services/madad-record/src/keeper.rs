//! One call: gives the numbers, holds the lines, keeps the limits.

mod call;
mod cards;
mod doubts;
mod late;
mod line;
mod names;
mod pace;
mod places;
mod row;
mod secrets;
mod speaking;
#[cfg(test)]
mod testing;
mod translate;

/// How important a card is: the lowest number goes first. For whoever shows one card without a call.
pub use cards::rank as rank_of_card;
/// The state of a finished line, as its facts make it. For whoever reads a line without some of them.
pub use line::state_of as state_of_line;

use std::cell::RefCell;
use std::collections::{HashMap, HashSet, VecDeque};

use madad_core::names::NameList;
use serde::Serialize;

use crate::facts;
use crate::input::{EarsMode, Input, Relay, SpokenTo};
use crate::json;
use crate::output::{Job, Message, Out};
use crate::record::{CallState, Checks, ChecksWhy, Fact, Line, Moment, Pack, PackState, Side, Sides, State};

/// The two clocks at this moment.
#[derive(Clone, Copy, Debug)]
pub struct Now {
    /// The computer's steady clock in ms, one that goes on while the computer sleeps. Every limit uses it.
    pub steady_ms: u64,
    /// The recording's clock in ms: 0 is its first sample, and it stands still in a pause. It becomes `at_ms`.
    pub rec_ms: u64,
}

/// What the server's settings decide.
#[derive(Clone, Copy, Debug)]
pub struct Settings {
    /// `ears.mode = all`: every line of our user goes to ear 2. Otherwise only one with a fact, a name or an unsure word.
    pub hear_all_of_me: bool,
}

/// The time limits of section 5 in ms, each a little shorter than the contract allows: a timer comes late, never early.
mod limit {
    /// From the end of a line to its `line.settled`.
    pub const SETTLED: u64 = 1450;
    /// From the end of a line to the moment when no late ear opens a doubt any more and nothing stays `held`.
    pub const HELD: u64 = 5950;
    /// How long a doubt stays open.
    pub const CHECKING: u64 = 5950;
    /// How long a corrected word waits for its translation, so that both change together.
    pub const TOGETHER: u64 = 1500;
    /// From the end of a line to its settled translation.
    pub const TRANSLATED: u64 = 1950;
    /// The same when a word of the line changed, and after a corrected fact.
    pub const TRANSLATED_AGAIN: u64 = 2950;
    /// After a break or a pause ear 1 has so long to end its line. The line has to be settled 1.5 s after its last word.
    pub const CUT: u64 = 1400;
}

/// Holds one call from its first message to its last. Never panics on anything it is given: what it cannot use it drops
/// and counts.
pub struct Keeper {
    /// The id of the call, and the same as JSON.
    call: String,
    call_json: String,
    settings: Settings,
    /// A model translates every finished line (`Input::Translates`), and how long a line waits for it.
    every_line: bool,
    every_line_ms: u64,
    /// It did so at some time in this call: from then on a line says when a translation changed what the one before it said.
    tells_changes: bool,
    /// What is looked for in every line and in its translation.
    names: NameList,
    /// The same as the app and the relay say it.
    listed: names::Listed,
    /// How the people of this call are spoken to.
    spoken_to: SpokenTo,

    now: Now,
    /// Where the recording stood still, and for how long.
    pauses: Vec<(u64, u64)>,
    /// How far the steady clock was before the recording's when that was last looked at.
    ahead: u64,
    seq: u64,
    at_ms: u64,

    state: CallState,
    /// The steady clock at `state.wall`.
    wall_at: u64,
    /// What the app wants of the checks. The readers see `paused` while the relay is away.
    checks: Checks,
    relay: Relay,
    /// Why the checks are away, when our user is told: said last by the relay, or by the server that gives the call no ticket.
    checks_why: Option<ChecksWhy>,
    /// What the app itself said of the person's file, and what the checks of the relay have of it. `None`: nobody said anything.
    pack: Option<Pack>,
    relay_pack: Option<PackState>,
    /// `facts::certain` for the first answer of a model, `facts::believable` for the last one.
    trusts: [translate::Trusts; 2],
    compared: RefCell<translate::Compared>,
    commands: HashSet<String>,
    /// The facts that wear a mark of the ears' vote ([`crate::input::FactNews::vote`]). Only a person makes one of them clear.
    voted: HashSet<String>,

    lines: Vec<Entry>,
    by_id: HashMap<String, usize>,
    /// The last line number of each side.
    newest: [u32; 3],
    speaking: [Option<speaking::Speaking>; 3],
    /// The `line.words` of each side.
    paces: [pace::Pace; 3],
    /// The last lines of each side that are over.
    over: [Vec<speaking::Over>; 3],
    /// What ear 1 said of finished lines while another line of their side is being spoken, in its order. It waits until that one is over.
    waits: [Vec<Input>; 3],
    /// Where lines went in which a person had chosen a value, and what comes there is not theirs to be sure of.
    chosen: [Vec<speaking::Chosen>; 3],
    /// So many lines of ear 1 there were ([`Entry::whole`]).
    wholes: u64,
    /// What the sides spoke before, and up to which place of the recording.
    spoke: Vec<(u64, Sides)>,
    /// The finished lines in which something is still open.
    open: Vec<usize>,

    help: cards::Help,
    kept: VecDeque<late::Kept>,
    kept_bytes: usize,
    out: Vec<Out>,
    counts: Counts,
}

/// One line and what is not said in its record.
struct Entry {
    /// Exactly as the readers have it, but for [`Sent::side_lang`].
    line: Line,
    /// The language its side spoke when it began. It stays, whatever the side speaks later.
    side_lang: String,
    /// Ear 1's own number of it.
    ear_line: u64,
    /// The parts of one line of ear 1 have the same one, and no other line has it: ear 1's numbers may begin again.
    whole: u64,
    /// Whose engine wrote it live ([`crate::input::Words::ear1`]).
    ear1: Option<String>,
    phase: Phase,
    /// When its words came, on the steady clock, if a break held them up until it had to be settled already. Else 0.
    held_up: u64,
    /// The highest number a fact of this line has had.
    highest: u32,
    /// Where each word of `heard.text` is in the recording, and how sure ear 1 was of it.
    sounds: Vec<(u32, u32, f32)>,
    /// How often our user asked for a fact again, and which rounds ended here. Results of an older round are dropped.
    rounds: Vec<(String, u32)>,
    /// The facts that are heard again because our user wants it, each with the command he gave.
    wanted: Vec<(String, String)>,
    /// Open questions, with the words that stood in their place.
    asked: Vec<doubts::Asked>,
    /// Facts whose value our user tapped, or the one who said it said again.
    picked: Vec<String>,
    /// Facts that are clear by themselves and wait for another one.
    waiting: Vec<doubts::Waiting>,
    /// Somebody heard a "not" or a yes in it, or that nobody said one, and it could not come into the record. So nothing is used of
    /// this line any more (section 2, rule 5).
    is_unsure: bool,
    /// The ear never finished it. Whoever hears it again hears the same half, so a value in it is clear only when our user taps it. This
    /// stays when `line.cut` goes with the first tap.
    was_cut: bool,
    /// The translation without the open questions in it, while there is one.
    plain: Option<String>,
    /// How good the settled translation is.
    trust: translate::Trust,
    /// The finished translation that the readers have.
    read: Option<Box<translate::Read>>,
    /// While something of the line is open.
    work: Option<Box<Work>>,
}

#[derive(Clone, Copy, PartialEq, Eq)]
enum Phase {
    Speaking,
    Final,
    Settled,
    Gone,
}

/// What is open in a finished line.
struct Work {
    /// The steady clock at the end of the line.
    ended_at: u64,
    /// The facts that are `held` once more, because another one beside them is heard again, and since when. All others are since the
    /// end of the line.
    held_since: Vec<(String, u64)>,
    /// Ear 2 was asked, its answer has not come.
    ear2: bool,
    /// The words of ear 1 with their times, until the line is settled.
    words: Vec<crate::input::HeardWord>,
    /// Facts that both ears heard in the same way, but only after the line was settled, and that wait for a quiet check.
    agreed: Vec<doubts::Change>,
    /// Facts that somebody hears once more just now, and nobody sees it. Two ears that agree are not enough for them any more.
    asked: Vec<String>,
    doubts: Vec<doubts::Open>,
    translating: translate::Translating,
}

impl Work {
    /// How long this fact may be `held`.
    fn held_until(&self, id: &str) -> u64 {
        self.held_since.iter().find(|(held, _)| held == id).map_or(self.ended_at, |(_, since)| *since) + limit::HELD
    }
}

impl Entry {
    fn fact(&self, id: &str) -> Option<&Fact> {
        self.line.facts.iter().find(|fact| fact.id == id)
    }

    fn round(&self, fact_id: &str) -> u32 {
        self.rounds.iter().find(|(id, _)| id == fact_id).map_or(1, |(_, round)| *round)
    }

    fn next_round(&mut self, fact_id: &str) -> u32 {
        match self.rounds.iter_mut().find(|(id, _)| id == fact_id) {
            Some((_, round)) => {
                *round += 1;
                *round
            }
            None => {
                self.rounds.push((fact_id.to_string(), 2));
                2
            }
        }
    }

    /// When something of this line is due next.
    fn due(&self) -> Option<u64> {
        let work = self.work.as_deref()?;
        if self.phase == Phase::Final {
            return Some(work.ended_at + limit::SETTLED);
        }
        let held = self.line.facts.iter().filter(|fact| fact.state == State::Held).map(|fact| work.held_until(&fact.id)).min();
        let doubts = work.doubts.iter().map(|doubt| doubt.until).min();
        let translation = work.translating.due(&self.line);
        [held, doubts, translation].into_iter().flatten().min()
    }
}

impl Keeper {
    /// A new call. `state` is the whole `call.state` (section 6.4) and leaves as message 1.
    pub fn new(call: &str, now: Now, state: CallState, settings: Settings) -> (Self, Vec<Out>) {
        let mut keeper = Keeper {
            call: call.to_string(),
            call_json: json::write(call),
            settings,
            every_line: false,
            every_line_ms: translate::EVERY_MS,
            tells_changes: false,
            names: NameList::new(&[]),
            listed: names::Listed::default(),
            spoken_to: SpokenTo::default(),
            now,
            pauses: Vec::new(),
            ahead: now.steady_ms.saturating_sub(now.rec_ms),
            seq: 0,
            at_ms: now.rec_ms,
            checks: state.checks,
            wall_at: now.steady_ms,
            pack: state.pack.clone(),
            relay_pack: None,
            state,
            relay: Relay::On,
            checks_why: None,
            trusts: [facts::certain, facts::believable],
            compared: RefCell::default(),
            commands: HashSet::new(),
            voted: HashSet::new(),
            lines: Vec::new(),
            by_id: HashMap::new(),
            newest: [0; 3],
            speaking: [None, None, None],
            paces: Default::default(),
            over: [Vec::new(), Vec::new(), Vec::new()],
            waits: [Vec::new(), Vec::new(), Vec::new()],
            chosen: [Vec::new(), Vec::new(), Vec::new()],
            wholes: 0,
            spoke: Vec::new(),
            open: Vec::new(),
            help: cards::Help::default(),
            kept: VecDeque::new(),
            kept_bytes: 0,
            out: Vec::new(),
            counts: Counts::default(),
        };
        let state = keeper.state.clone();
        keeper.send("call.state", &state);
        let out = std::mem::take(&mut keeper.out);
        (keeper, out)
    }

    /// Something came in. Returns what leaves now, in this order.
    pub fn take(&mut self, now: Now, input: Input) -> Vec<Out> {
        // What was due before this came is done before it.
        self.run(now);
        if self.state.state == Moment::Ended {
            self.counts.late += 1;
            return std::mem::take(&mut self.out);
        }
        // A card tells a rule of our user also when nobody can show it.
        if let Input::Card(from) = &input {
            self.remember_secrets(&from.item);
        }
        if !input.is_known() {
            self.counts.unreadable += 1;
            return std::mem::take(&mut self.out);
        }
        match input {
            Input::Call(change) => self.change_call(change),
            Input::Names(names) => self.own_names(names),
            Input::SpokenTo(said) => self.spoken_to = said,
            Input::Relay(relay) => self.change_relay(relay),
            Input::Words(words) => self.words(words),
            Input::End(end) => self.end(end),
            Input::Gone(gone) => self.gone(&gone),
            Input::Break(at) => self.broken(at.side),
            Input::OwnTranslation(own) => self.own_translation(&own),
            Input::Settled(settled) => self.ear2(settled),
            Input::Fact(news) => self.news(news),
            Input::Translation(translated) => self.translation(&translated),
            Input::NotHeardAgain(said) => self.not_heard_again(&said),
            Input::NotTranslated(said) => self.not_translated(&said),
            Input::Card(card) => self.card(card),
            Input::CardGone(away) => self.card_gone(&away),
            Input::Say(say) => self.say(say),
            Input::SayGone(away) => self.say_gone(&away),
            Input::Sentences(said) => self.sentences(said),
            Input::Looks(said) => self.looks(said),
            Input::Translator(said) => self.translator(said),
            Input::Pack(has) => self.has_pack(&has),
            Input::FileNames(said) => self.names_of_the_file(said),
            Input::Ears(said) => self.settings.hear_all_of_me = said.mode == EarsMode::All,
            Input::Translates(said) => {
                self.every_line = said.every_line;
                self.tells_changes |= said.every_line;
                self.every_line_ms = said.within_ms.unwrap_or(translate::EVERY_MS).clamp(translate::LEAST_MS, translate::MOST_MS);
            }
            Input::Agreed(agreed) => self.agreed(agreed),
            Input::Command(command) => self.command(command),
        }
        self.run(now);
        std::mem::take(&mut self.out)
    }

    /// The same for a text from the relay. It may only bring results: the call, the names, the words of ear 1 and the
    /// user's commands are the app's own. An unknown or unreadable text is dropped and counted.
    pub fn take_json(&mut self, now: Now, text: &str) -> Vec<Out> {
        const LARGEST: usize = 256 * 1024;
        let input = (text.len() <= LARGEST).then(|| serde_json::from_str::<Input>(text).ok()).flatten();
        match input {
            Some(
                input @ (Input::Settled(_)
                | Input::Fact(_)
                | Input::Translation(_)
                | Input::NotHeardAgain(_)
                | Input::NotTranslated(_)
                | Input::Card(_)
                | Input::CardGone(_)
                | Input::Say(_)
                | Input::SayGone(_)
                | Input::Sentences(_)
                | Input::Looks(_)
                | Input::Translator(_)
                | Input::Pack(_)
                | Input::FileNames(_)
                | Input::Ears(_)
                | Input::Translates(_)
                | Input::Agreed(_)),
            ) => self.take(now, input),
            _ => {
                self.counts.unreadable += 1;
                self.tick(now)
            }
        }
    }

    /// Time has passed. Call it at `next_ms`, and first of all when the computer wakes up.
    pub fn tick(&mut self, now: Now) -> Vec<Out> {
        self.run(now);
        std::mem::take(&mut self.out)
    }

    /// When `tick` is due next, on the steady clock. `None`: nothing is open.
    pub fn next_ms(&self) -> Option<u64> {
        if self.state.state == Moment::Ended {
            return None;
        }
        let speaking = self.speaking.iter().zip(&self.paces).filter_map(|(open, pace)| open.as_ref()?.due(pace.next_at()));
        let open = self.open.iter().filter_map(|i| self.lines[*i].due());
        speaking.chain(open).chain(self.help.due(self.now.steady_ms)).min()
    }

    /// For the tests: answers other than those of `facts::certain` and `facts::believable`.
    #[doc(hidden)]
    pub fn trust_with(&mut self, certain: translate::Trusts, believable: translate::Trusts) {
        self.trusts = [certain, believable];
        self.compared.take();
    }

    /// Counts for the log and the measurements: never a word, a name or a value.
    pub fn counts(&self) -> Counts {
        Counts { messages: self.seq, ..self.counts.clone() }
    }

    /// Does everything whose time has come.
    fn run(&mut self, now: Now) {
        self.clock(now);
        if self.state.state == Moment::Ended {
            return;
        }
        for side in 0..3 {
            self.show(side);
        }
        // Ending one thing can make another one due, never the same one again.
        for _ in 0..8 {
            let now = self.now.steady_ms;
            let due: Vec<usize> = self.open.iter().copied().filter(|i| self.lines[*i].due().is_some_and(|due| due <= now)).collect();
            if due.is_empty() {
                break;
            }
            for i in due {
                self.limits(i);
            }
        }
        let Keeper { open, lines, .. } = self;
        open.retain(|i| {
            let entry = &mut lines[*i];
            let goes_on = entry.due().is_some();
            if !goes_on {
                entry.work = None;
            }
            goes_on
        });
        self.next_card();
    }

    /// Ends what is over its time in one line.
    fn limits(&mut self, i: usize) {
        if self.lines[i].phase == Phase::Final {
            self.settle_alone(i);
        }
        self.end_doubts(i);
        self.end_translation(i);
    }

    /// Reads both clocks.
    fn clock(&mut self, now: Now) {
        /// Both clocks are read at different moments, so a small gap that nobody told us about means nothing.
        const GAP: u64 = 250;
        let before = self.now;
        self.now = Now { steady_ms: now.steady_ms.max(before.steady_ms), rec_ms: now.rec_ms.max(before.rec_ms) };
        self.at_ms = self.at_ms.max(self.now.rec_ms);
        let ahead = self.now.steady_ms.saturating_sub(self.now.rec_ms);
        let is_told = !matches!(self.state.state, Moment::Before | Moment::Live);
        if ahead > self.ahead + if is_told { 0 } else { GAP } {
            let waited = ahead - self.ahead;
            // Nobody calls while the computer sleeps, so the recording stood where it is now, not where it was last seen.
            match self.pauses.last_mut().filter(|(at, _)| *at == self.now.rec_ms) {
                Some((_, ms)) => *ms += waited,
                None => self.pauses.push((self.now.rec_ms, waited)),
            }
            if self.pauses.len() > 64 {
                self.pauses.remove(0);
            }
            self.ahead = ahead;
        }
        self.ahead = self.ahead.min(ahead);
    }

    /// The steady clock at the moment when the recording was at this place.
    fn passed(&self, place: u64) -> u64 {
        let waited: u64 = self.pauses.iter().filter(|(at, _)| *at >= place).map(|(_, ms)| *ms).sum();
        self.now.steady_ms.saturating_sub(self.now.rec_ms.saturating_sub(place) + waited)
    }

    /// The steady clock at the end of a line, from which its times count. Words that a break held up count from the moment in which they
    /// came: the other ear hears them like any others, and until then no price among them is sure.
    fn ended(&self, i: usize) -> u64 {
        let entry = &self.lines[i];
        self.passed(entry.line.end_ms.unwrap_or(self.at_ms)).max(entry.held_up)
    }

    fn send<T: Serialize>(&mut self, kind: &'static str, data: &T) {
        self.send_written(kind, &json::write(data));
    }

    fn send_written(&mut self, kind: &'static str, data: &str) {
        self.seq += 1;
        let json = format!(r#"{{"v":1,"seq":{},"type":"{kind}","call":{},"at_ms":{},"data":{data}}}"#, self.seq, self.call_json, self.at_ms);
        let message = Message { seq: self.seq, kind, json: json.into() };
        self.keep(message.clone());
        self.out.push(Out::Send(message));
    }

    fn hand_out(&mut self, job: Job) {
        self.out.push(Out::Do(job));
    }

    /// Sends the new record of a line. What stands on something that changes now goes first.
    fn send_line(&mut self, i: usize, kind: &'static str, mut line: Line, about: About) {
        if !self.voted.is_empty() {
            translate::unsure_as_a_whole(&mut line, &self.voted);
        }
        let entry = &self.lines[i];
        line.rev = entry.line.rev + 1;
        line.state = match kind {
            "line.words" => State::Moving,
            _ => line::state_of(&line, kind != "line.final"),
        };
        if entry.phase == Phase::Settled {
            self.take_back(i, &line, about.by);
        }
        if self.tells_changes {
            self.tell_change(i, &mut line);
        }
        let entry = &mut self.lines[i];
        entry.highest = line.facts.iter().filter_map(|fact| number_of(&fact.id)).max().unwrap_or(0).max(entry.highest);
        entry.line = line;
        let sent = json::write(&AboutLine { line: self.lines[i].sent(), about });
        self.send_written(kind, &sent);
    }

    /// The language of a line. When no engine named one, it is the one its side spoke when it began.
    fn lang_of(&self, line: &Line) -> String {
        let began_in = || self.by_id.get(&line.id).map_or_else(|| self.side_lang(line.side), |i| &self.lines[*i].side_lang);
        line.lang.clone().unwrap_or_else(|| began_in().to_string())
    }

    /// The language a side speaks now. One microphone for everybody hears the other side as well.
    fn side_lang(&self, side: Side) -> &str {
        lang_in(&self.state.sides, side)
    }
}

fn lang_in(sides: &Sides, side: Side) -> &str {
    match side {
        Side::Me => &sides.me.lang,
        Side::Them | Side::Both | Side::Unknown => &sides.them.lang,
    }
}

/// The k of `them-142/fk`.
fn number_of(fact_id: &str) -> Option<u32> {
    fact_id.rsplit_once("/f")?.1.parse().ok()
}

/// The place of a side in every list of three.
fn place_of(side: Side) -> usize {
    match side {
        Side::Me => 0,
        Side::Them => 1,
        Side::Both | Side::Unknown => 2,
    }
}

/// What a message says besides the line.
#[derive(Default, Serialize)]
struct About {
    #[serde(skip_serializing_if = "Option::is_none")]
    fact_id: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    changed: Option<bool>,
    #[serde(skip_serializing_if = "Option::is_none")]
    by: Option<crate::input::By>,
    #[serde(skip_serializing_if = "Option::is_none")]
    command_id: Option<String>,
}

/// A line as the readers get it.
#[derive(Serialize)]
struct Sent<'a> {
    #[serde(flatten)]
    line: &'a Line,
    /// Only when no engine named the language. It is no `lang`: whoever has to know the language for sure reads the words.
    #[serde(skip_serializing_if = "Option::is_none")]
    side_lang: Option<&'a str>,
}

impl Entry {
    fn sent(&self) -> Sent<'_> {
        Sent { line: &self.line, side_lang: self.line.lang.is_none().then_some(self.side_lang.as_str()) }
    }
}

#[derive(Serialize)]
struct AboutLine<'a> {
    line: Sent<'a>,
    #[serde(flatten)]
    about: About,
}

#[derive(Clone, Default, Debug)]
pub struct Counts {
    pub messages: u64,
    pub lines: u64,
    /// Words shown, and how many of them changed behind the last two (the goal is fewer than 1 in 100).
    pub words: u64,
    pub changed_behind: u64,
    /// Lines that ear 1 finished with other words than those it had called final.
    pub not_stable: u64,
    /// Results that were made from an old text, came too late, belonged to another file, or could not be read.
    pub old_text: u64,
    pub late: u64,
    pub other_file: u64,
    pub unreadable: u64,
    /// Lines and facts that nobody could hear again.
    pub not_heard_again: u64,
    pub every_line: EveryLine,
}

/// The questions to the model that translates every line, and what came of them.
#[derive(Clone, Copy, Default, Debug, PartialEq, Eq)]
pub struct EveryLine {
    pub asked: u64,
    /// Its text stands there.
    pub taken: u64,
    /// The same, with a mark: our own check does not like something in it.
    pub marked: u64,
    /// No answer in the time.
    pub late: u64,
    /// It was no translation, or a right one of ear 1 stayed.
    pub refused: u64,
    /// Of `taken` and `marked`: the second model stood in for the first.
    pub stood_in: u64,
    /// An answer after the time that changed what stood there: a text with a mark, or that of the model that had stood in.
    pub after: u64,
    /// The relay said that nothing comes, or it went away. Why, the relay counts.
    pub nobody: u64,
}

impl Counts {
    /// How many results could not be used.
    fn lost(&self) -> u64 {
        self.old_text + self.late + self.unreadable
    }
}

#[cfg(test)]
mod tests {
    use serde_json::{Value, json};

    use super::testing::{Call, START};
    use crate::output::Job;

    /// How long after the end of the first line it was settled. `ended`: the steady clock at its end.
    fn settled_after(call: &Call, times: &[u64], ended: u64) -> u64 {
        let k = call.sent.iter().position(|message| message["type"] == "line.settled").expect("a settled line");
        times[k] - ended
    }

    /// The steady time of every message, since the start.
    fn play(call: &mut Call, moves: &[(u64, Option<u64>, &str, Value)]) -> Vec<u64> {
        let mut times = vec![0; call.sent.len()];
        for (at, stands, name, data) in moves {
            while let Some(due) = call.keeper.next_ms().filter(|due| *due <= START + at) {
                call.until(due - START);
                times.resize(call.sent.len(), due - START);
            }
            call.stands = *stands;
            call.put(*at, name, data.clone());
            times.resize(call.sent.len(), *at);
        }
        times
    }

    fn words(text: &str) -> Value {
        json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "fixed": text.split(' ').collect::<Vec<_>>(), "lang": "en"})
    }

    #[test]
    fn in_a_pause_the_time_counts_from_its_first_moment() {
        for state in ["paused", "after"] {
            // The line begins before the pause, or its first words come only in it.
            for first in [1_600, 1_720] {
                let mut call = Call::new();
                let mut moves = vec![(1_700, None, "call", json!({"state": state})), (2_900, Some(1_700), "words", words("One two"))];
                moves.insert(usize::from(first > 1_700), (first, (first > 1_700).then_some(1_700), "words", words("One")));
                moves.push((9_000, Some(1_700), "words", words("One two")));
                let times = play(&mut call, &moves);
                let after = settled_after(&call, &times, 1_700);
                assert!(after <= 1_500, "{state}, first words at {first}: settled {after} ms after its end");
            }
        }
    }

    /// The words of a line whose engine names no language (captions without a translation).
    fn unnamed(side: &str, ear_line: u64, text: &str) -> Value {
        json!({"side": side, "ear_line": ear_line, "start_ms": ear_line * 1_000, "fixed": text.split(' ').collect::<Vec<_>>()})
    }

    fn ended(side: &str, ear_line: u64, text: &str) -> Value {
        json!({"side": side, "ear_line": ear_line, "start_ms": ear_line * 1_000, "end_ms": ear_line * 1_000 + 900, "text": text})
    }

    fn speaks(me: &str, them: &str) -> Value {
        json!({"sides": {"me": {"lang": me}, "them": {"lang": them}}})
    }

    /// Each line of the newest snapshot, by its id: the language the engine named, and the one of its side when it began.
    fn langs(call: &Call) -> Vec<(String, Value, Value)> {
        let parts = call.keeper.catch_up(None, None);
        let lines = parts.iter().flat_map(|part| serde_json::from_str::<Value>(&part.json).expect("a message")["data"]["lines"].as_array().expect("lines").clone());
        let mut langs: Vec<_> = lines.map(|line| (line["id"].as_str().expect("an id").to_string(), line["lang"].clone(), line["side_lang"].clone())).collect();
        langs.sort_by(|a, b| a.0.cmp(&b.0));
        langs
    }

    #[test]
    fn an_older_line_stays_in_the_language_it_was_spoken_in() {
        let mut call = Call::new();
        call.put(1_300, "words", unnamed("them", 1, "We start on"));
        assert_eq!(call.newest("line.words")["line"]["side_lang"], "en", "from its first words on");
        call.put(2_000, "end", ended("them", 1, "We start on Monday"));
        call.put(3_000, "end", ended("me", 2, "تمام شكرا لك"));
        call.put(4_000, "end", ended("both", 3, "See you there then"));
        call.put(5_000, "end", json!({"side": "them", "ear_line": 4, "start_ms": 4_100, "end_ms": 4_900, "text": "The engine said it", "lang": "en"}));
        call.until(5_950);
        let before = call.sent.len();
        call.put(6_000, "call", speaks("en", "ur"));
        assert_eq!(call.kinds(before), ["call.state"], "a long call has thousands of lines, and none of them is sent again");
        call.put(8_000, "end", ended("them", 7, "ہم پیر کو شروع کریں گے"));
        call.put(9_000, "end", ended("me", 8, "Monday is fine for us"));
        // Once more, and back again: each line keeps its own.
        call.put(10_000, "call", speaks("ar", "en"));
        call.put(12_000, "end", ended("them", 11, "Very good then"));
        let none = Value::Null;
        let is = |id: &str, lang: Value, side: Value| (id.to_string(), lang, side);
        assert_eq!(
            langs(&call),
            [
                is("both-1", none.clone(), json!("en")),
                is("me-1", none.clone(), json!("ar")),
                is("me-2", none.clone(), json!("en")),
                is("them-1", none.clone(), json!("en")),
                is("them-2", json!("en"), none.clone()),
                is("them-3", none.clone(), json!("ur")),
                is("them-4", none.clone(), json!("en")),
            ]
        );
    }

    #[test]
    fn a_line_that_is_spoken_while_the_language_changes_is_in_the_old_one() {
        // Its words came before the change and nobody had seen them, or it was on the screen already.
        for seen in [false, true] {
            let mut call = Call::new();
            call.put(1_100, "words", unnamed("them", 1, "We start on"));
            if seen {
                call.until(1_900);
            }
            // The first words of a line are shown at once, so what nobody has seen yet is the change itself.
            call.put(if seen { 1_900 } else { 1_100 }, "call", speaks("ar", "ur"));
            call.put(2_100, "end", ended("them", 1, "We start on Monday"));
            assert_eq!(call.newest("line.final")["line"]["side_lang"], "en", "seen before: {seen}");
        }
        // The engine names the language only with the last words: that counts more.
        let mut call = Call::new();
        call.put(1_100, "words", unnamed("them", 1, "ہم پیر"));
        call.put(2_100, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 1_900, "text": "ہم پیر کو", "lang": "ur"}));
        let line = &call.newest("line.final")["line"];
        assert_eq!((&line["lang"], &line["side_lang"]), (&json!("ur"), &Value::Null));
    }

    #[test]
    fn a_line_is_read_in_its_own_language_after_the_change() {
        let mut call = Call::new();
        call.put(2_000, "end", ended("them", 1, "We start on Monday"));
        call.put(3_000, "call", speaks("ar", "ur"));
        call.put(5_000, "end", ended("them", 4, "ہم پیر کو شروع کریں گے"));
        let read: Vec<_> = call.keeper.lines.iter().map(|entry| call.keeper.lang_of(&entry.line)).collect();
        assert_eq!(read, ["en", "ur"]);
    }

    #[test]
    fn nobody_who_hears_a_line_is_told_a_language_that_no_engine_named() {
        let mut call = Call::new();
        call.put(2_000, "end", ended("them", 1, "We start on Monday the fifth"));
        call.put(2_100, "relay", json!("on"));
        call.put(4_000, "end", ended("them", 3, "The price is five thousand riyals"));
        let told: Vec<_> = call.jobs.iter().filter_map(|job| if let Job::SecondEar(job) = job { Some(job.lang.clone()) } else { None }).collect();
        assert!(!told.is_empty() && told.iter().all(Option::is_none), "{told:?}");
    }

    #[test]
    fn a_line_that_ended_before_the_computer_slept_ended_before_it() {
        const SLEEP: u64 = 54_000;
        let price = json!([{"id": "them-1/f1", "kind": "percent", "value": 15, "state": "checking", "in_heard": [10, 25], "in_shown": [10, 25], "ears": 1,
            "readings": [{"value": 15, "text": "fifteen percent", "ears": 1}, {"value": 50, "text": "fifty percent", "ears": 1}]}]);
        let text = "I can pay fifteen percent first.";
        let settled = || {
            let shown = json!({"text": text, "from": "ear1"});
            json!({"line_id": "them-1", "made_from": text, "shown": shown, "ears": 2, "ear2": {"ms": 900, "agrees": false}, "facts": price})
        };
        let end = || json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 2_000, "text": text, "lang": "en"});
        // It wakes up at 2,000 of the recording. What comes first: the time, the end of the line, more words of somebody, or ear 2.
        for first in ["tick", "end", "words", "settled"] {
            let mut call = Call::new();
            let slept = |at: u64| (at + SLEEP, Some(at));
            call.put(1_700, "words", words("I can pay"));
            if first == "settled" {
                call.stands = Some(2_000);
                call.put(2_000, "end", end());
            }
            call.stands = Some(2_000);
            match first {
                "tick" => {
                    let now = super::Now { steady_ms: START + 2_000 + SLEEP, rec_ms: 2_000 };
                    assert!(call.keeper.tick(now).is_empty());
                }
                "words" => {
                    let mine = json!({"side": "me", "ear_line": 1, "start_ms": 2_050, "fixed": ["Yes"], "lang": "en"});
                    let (at, stands) = slept(2_300);
                    call.stands = stands;
                    call.put(at, "words", mine);
                }
                _ => {}
            }
            let (at, stands) = slept(2_400);
            call.stands = stands;
            if first != "settled" {
                call.put(at, "end", end());
            }
            let (at, stands) = slept(2_600);
            call.stands = stands;
            call.put(at, "settled", settled());
            assert_eq!(call.newest("line.settled")["line"]["id"], "them-1");
            assert_eq!(call.keeper.passed(2_000), START + 2_000, "{first} first: it ended before the sleep");
            // Its words came only after the sleep: then two ears hear them like any others, and the one that heard 50% is not passed over.
            let is_late = first != "settled";
            assert_eq!(call.kinds(0).contains(&"fact.checking"), is_late, "{first} first: a doubt {SLEEP} ms after the end of a line whose words were there before");
        }
    }

    #[test]
    fn a_small_gap_between_the_clocks_is_no_pause() {
        let mut call = Call::new();
        call.put(1_700, "words", words("One"));
        call.stands = Some(1_800);
        call.put(2_000, "end", json!({"side": "them", "ear_line": 1, "start_ms": 1_000, "end_ms": 1_750, "text": "One", "lang": "en"}));
        assert!(call.keeper.pauses.is_empty());
        assert_eq!(call.keeper.passed(1_750), START + 1_950);
    }

    #[test]
    fn a_word_nobody_knows_is_never_passed_on() {
        let mut call = Call::new();
        let text = "Good morning, let us begin.";
        call.line(1_000, text, json!([]));
        let shown = |from: &str| json!({"line_id": "them-1", "made_from": text, "shown": {"text": text, "from": from}, "ears": 2, "facts": []});
        let card = |level: &str, kind: &str| {
            let item = json!({"id": "c1", "check": 5, "level": level, "title_key": "check.promise", "why": {"line_id": "them-1"}, "proof": [{"kind": kind, "text": "x", "at": "2026-12-01"}]});
            json!({"made_from": [{"line_id": "them-1", "text": text}], "item": item})
        };
        let words = json!({"side": "nobody", "ear_line": 9, "start_ms": 3_000, "fixed": ["Hello"]});
        let all = [
            ("words", words),
            ("settled", shown("ear9")),
            ("card", card("purple", "user")),
            ("card", card("amber", "dream")),
            ("call", json!({"state": "asleep"})),
            ("call", json!({"level": "all"})),
            ("command", json!({"command": "level.set", "command_id": "1", "call": "c_1", "data": {"level": "all"}})),
        ];
        assert_eq!(call.keeper.counts().unreadable, 0, "before");
        let before = call.sent.len();
        for (k, (name, data)) in all.into_iter().enumerate() {
            call.put(3_500, name, data);
            assert_eq!((call.sent.len(), call.keeper.counts().unreadable), (before, k as u64 + 1), "{name}");
        }
        call.put(3_600, "card", card("amber", "user"));
        assert_eq!(call.kinds(before), ["check.card"]);
    }

    #[test]
    fn the_relay_brings_results_and_nothing_else() {
        let mut call = Call::new();
        let now = super::Now { steady_ms: START + 2_000, rec_ms: 2_000 };
        let own = json!({"side": "them", "ear_line": 1, "made_from": "One", "text": "x"});
        let command = json!({"command": "card.close", "command_id": "1", "call": "c_1"});
        for (name, data) in [("words", words("One")), ("own_translation", own), ("call", json!({"state": "ended"})), ("command", command), ("names", json!([]))] {
            let unread = call.keeper.counts().unreadable;
            assert!(call.keeper.take_json(now, &json!({"in": name, "data": data}).to_string()).is_empty());
            assert_eq!(call.keeper.counts().unreadable, unread + 1, "{name}");
        }
    }
}
