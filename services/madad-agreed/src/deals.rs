//! The points of this call, the read back that runs, and the read backs that both sides said yes to.
//!
//! Nothing of a deal is written down as a fact of its own: a point, a yes and a deal are looked up in the lines as they
//! stand now. So a line that goes or changes takes with it everything that stood on it, without a rule for each case.

use std::collections::{BTreeMap, BTreeSet};

use madad_core::text::tokens;
use madad_record::input::{Away, FromChecks, FromDeal, MadeFrom, Reason};
use madad_record::record::{
    Agreed, AgreedItem, AgreedState as State, CallState, Card, CardLevel, Checks, Deal, Line,
    Names, Offer, OfferState, Proof, Side, Topic, Why, Worth,
};
use serde_json::{Map, json};

use crate::answer::{Asked, Numbers, Verdict, said_in_words};
use crate::lines::{Back, Lines, Place, fact_in_use, is_open, is_spoken};
use crate::proof::{by_hand, place, sentence, whole};
use crate::value::{is_whole, same, stands};
use crate::words;
use crate::{Changed, FilePoint, KnownPoint, News, Now, Out, ReadPoint, Said};

/// What the same side says within this time after its yes belongs to the yes: "Yes." "But only with the app."
const TAIL_MS: u64 = 4_000;
/// As long as they go on without a break it still belongs to it, but not for more than so many lines.
const TAIL_LINES: usize = 3;
/// More points than this, or a higher number, is no deal of a call.
const MOST_KNOWN: usize = 64;
const HIGHEST: u32 = 10_000;
/// The server takes no longer name of a topic, and no longer id.
const LONGEST_NAME: usize = 80;
const LONGEST_ID: usize = 40;
/// A plain "no" after that still belongs to it for so long, unless it answers a question of our user.
const NO_MS: u64 = 30_000;

/// What happens to the deal of the call.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Event {
    /// The first point is there.
    FirstPoint,
    /// The last point is gone.
    NoPoint,
    /// `agreed.read_back`, and at least one point can be read.
    ReadBack,
    /// Our user has read it aloud: `agreed.i_said_it`, or a line that says every frozen value.
    SaidIt,
    /// Their yes, and no other point is open.
    BothYes,
    /// Their yes, but another point still waits for one.
    BothYesInPart,
    /// They answered something else.
    NoYes,
    /// `agreed.stop`.
    Stop,
    /// A frozen point has another value now, was taken out, or what it stood on is gone.
    PointChanged,
    /// A new value stands beside what was agreed.
    NewOffer,
    /// A line that proved an agreement is gone, changed, or was taken back.
    ProofLost,
    /// A line took their yes back. Now it is heard as something else, and nothing is open.
    YesStands,
    /// Another person or project was picked.
    OtherFile,
}

/// The table of states. `None`: this does not happen in this state. Nothing leads to `WaitingMe` (contract 1.3.0).
pub fn next(from: State, event: Event) -> Option<State> {
    use Event::*;
    use State::{Agreed, Draft, ReadingBack, WaitingThem};
    Some(match (from, event) {
        (_, OtherFile) => State::None,
        (_, ReadBack) => ReadingBack,
        (State::None, FirstPoint) => Draft,
        (Draft | Agreed, NoPoint) => State::None,
        (ReadingBack, SaidIt) => WaitingThem,
        (WaitingThem, BothYes) => Agreed,
        (WaitingThem, BothYesInPart | NoYes) => Draft,
        (ReadingBack | WaitingThem, Stop | PointChanged) => Draft,
        (Agreed, NewOffer | ProofLost) => Draft,
        (Draft, YesStands) => Agreed,
        // An older agreement of this call lost its proof: that deal goes, and what runs now goes on.
        (now, ProofLost) => now,
        _ => return None,
    })
}

/// One row of the panel.
struct Point {
    id: String,
    topic: Topic,
    /// How often both sides agreed on it. It only grows: a reader drops what has a lower one, also when a yes was taken back.
    version: u32,
    from_file: bool,
    file_deal: Option<Deal>,
    file_offer: Option<Offer>,
    /// The agreements of this call about it, the newest last.
    made: Vec<Made>,
    /// What the offer was made from, as long as the same value stands.
    shown: Option<Source>,
    /// Our user took it out. Only what is said later brings it back.
    removed_ms: Option<u64>,
    /// What was said before this moment is history: both agreed on something newer, and not in front of us.
    known_ms: Option<u64>,
}

/// The deal as the readers have it, which points they keep, and which topics the server keeps.
type Sent = (Agreed, Vec<String>, Vec<KnownPoint>);

struct Made {
    round: u32,
    /// What was said before this moment is history.
    after_ms: u64,
}

/// What a side said for a point, and when its line says so.
struct Kept {
    said: Said,
    /// `None` while the line does not say it any more, or not clearly.
    at_ms: Option<u64>,
}

#[derive(Clone, PartialEq)]
enum Source {
    Said {
        line_id: String,
        fact_id: Option<String>,
    },
    File,
}

/// A point with the value that one side says now.
#[derive(Clone)]
struct Offered {
    point: usize,
    value: Worth,
    by: Side,
    source: Source,
}

#[derive(Clone)]
enum Yes {
    /// The line that says it.
    Line(String),
    /// Our user confirmed it by hand at this moment.
    ByHand { ms: u64, wall: String },
}

/// One read back.
struct Round {
    id: u32,
    begin_ms: u64,
    frozen: Vec<Offered>,
    /// The lines in which our user says all of it.
    readings: BTreeSet<Place>,
    said_it: Option<Yes>,
}

/// A read back that both sides said yes to.
struct Closed {
    round: Round,
    ours: Yes,
    theirs: Yes,
    /// Lines that start later change nothing here, but for a "no" or "I take that back".
    until_ms: u64,
    /// What was said before this moment is history.
    after_ms: u64,
    wall: String,
    /// What they said right behind the yes and which adds something: "but only with the app".
    tail_by: Option<String>,
    /// The line that takes their yes back. When it is heard again and does not, the agreement stands again.
    undone_by: Option<String>,
    /// Since then our user has asked again: only the new answer counts, and no later line takes this one back.
    over_ms: Option<u64>,
}

/// What the lines say about a read back.
enum Heard {
    Wait,
    No,
    /// A yes, and what the same person says behind it takes it back.
    Back { line_id: String, by: String, until_ms: u64 },
    /// `open`: the same person goes on speaking. A line that starts after `until_ms` belongs to something else.
    Yes {
        line_id: String,
        open: bool,
        until_ms: u64,
    },
}

/// Agreed in this call: one of these for each call.
pub struct Deals {
    pick: u32,
    file_id: Option<String>,
    ear2: bool,
    my_name: Option<String>,
    their_name: Option<String>,
    state: State,
    agreed_at: Option<String>,
    lines: Lines,
    /// What the sides said, by point and line.
    said: BTreeMap<(usize, String), Kept>,
    points: Vec<Point>,
    /// The points of the deal as the app has it that are not from here ([`Deals::goes_on`]).
    known: Vec<KnownPoint>,
    /// Those of them that the server has with an older value: our user confirmed a newer one by hand while this relay was away.
    outdated: BTreeSet<String>,
    open: Option<Round>,
    closed: Vec<Closed>,
    /// The agreement that stands again since this step.
    again: Option<u32>,
    last_point: u32,
    last_round: u32,
    sent: Sent,
    /// The green card that is out.
    green: Option<String>,
}

impl Default for Deals {
    fn default() -> Self {
        Self::new()
    }
}

impl Deals {
    /// The first one of a program reads the tables of words. Every step after that is short.
    pub fn new() -> Self {
        words::load();
        Deals {
            pick: 0,
            file_id: None,
            ear2: true,
            my_name: None,
            their_name: None,
            state: State::None,
            agreed_at: None,
            lines: Lines::default(),
            said: BTreeMap::new(),
            points: Vec::new(),
            known: Vec::new(),
            outdated: BTreeSet::new(),
            open: None,
            closed: Vec::new(),
            again: None,
            last_point: 0,
            last_round: 0,
            sent: (
                Agreed {
                    state: State::None,
                    agreed_at: None,
                    file_id: None,
                    items: Vec::new(),
                },
                Vec::new(),
                Vec::new(),
            ),
            green: None,
        }
    }

    /// The number of the file choice, as in the checks. What was made for another one is dropped.
    pub fn pick(&self) -> u32 {
        self.pick
    }

    /// Every `call.state`. Another file, or none, takes everything away. The
    /// first file of a call keeps what was said before: nothing of another person can be in it.
    pub fn state(&mut self, now: Now, call: &CallState) -> Vec<Out> {
        let mut out = Vec::new();
        self.ear2 = call.checks == Checks::On;
        self.my_name = call.sides.me.name.clone();
        self.their_name = call.sides.them.name.clone();
        if call.file_id != self.file_id {
            self.pick += 1;
            let old = std::mem::replace(&mut self.file_id, call.file_id.clone());
            if old.is_some() {
                self.said.clear();
                self.points.clear();
                self.known.clear();
                self.outdated.clear();
                self.closed.clear();
                self.go(Event::OtherFile, Reason::FileChanged, &mut out);
            }
        }
        self.settle(now, Reason::FactChanged, &mut out);
        out
    }

    /// The points that the file knows, in the order of the panel.
    pub fn file(&mut self, now: Now, pick: u32, points: Vec<FilePoint>) -> Vec<Out> {
        let mut out = Vec::new();
        if pick != self.pick || self.file_id.is_none() {
            return out;
        }
        for FilePoint {
            topic,
            version,
            deal,
            offer,
        } in points
        {
            let k = self.point_or_new(&topic);
            // What both agreed on later is not in it, or nobody here can tell.
            let is_known = self.is_known(k);
            let point = &mut self.points[k];
            point.from_file = true;
            point.version = point.version.max(version);
            point.file_deal =
                deal.filter(|deal| !is_known && !deal.proof.is_empty() && is_whole(&deal.value));
            point.file_offer =
                offer.filter(|offer| !offer.proof.is_empty() && is_whole(&offer.value));
        }
        self.settle(now, Reason::FactChanged, &mut out);
        out
    }

    /// The deal as the app has it, for the file that is open. What is from here changes nothing. A point is not from here when
    /// both agreed on it before this relay was there, or when our user confirmed their yes by hand while it was away. Then the
    /// readers keep what they have of it, and what is said from now on is counted on from there.
    ///
    /// An app can say anything here. So it says which points there are and by which name their yes goes, and nothing of it is a
    /// value, a state or a yes that counts here.
    pub fn goes_on(&mut self, now: Now, points: Vec<KnownPoint>) -> Vec<Out> {
        let mut out = Vec::new();
        if self.file_id.is_none() {
            return out;
        }
        let mut is_new = false;
        for known in points {
            let n = known.id.strip_prefix("ag-").and_then(|n| n.parse().ok());
            let Some(n) = n.filter(|n| (1..=HIGHEST).contains(n) && known.version <= HIGHEST)
            else {
                continue;
            };
            is_new |= self.know(now, n, known);
        }
        if !is_new {
            self.send(Reason::FactChanged, &mut out);
            return out;
        }
        let is_known = |offered: &Offered| self.is_known(offered.point);
        if self
            .open
            .as_ref()
            .is_some_and(|round| round.frozen.iter().any(is_known))
        {
            self.go(Event::PointChanged, Reason::FactChanged, &mut out);
        }
        self.settle(now, Reason::FactChanged, &mut out);
        out
    }

    /// Whether this says something new about the point.
    fn know(&mut self, now: Now, n: u32, known: KnownPoint) -> bool {
        if let Some(old) = self.known.iter_mut().find(|old| old.id == known.id) {
            let is_later = known.version > old.version;
            if known.version >= old.version {
                // Its yes may be gone in the app, for a line that changed there.
                old.yes = known.yes;
            }
            if is_later {
                old.version = known.version;
                self.outdated.insert(known.id.clone());
                let point = self.points.iter_mut().find(|point| point.id == known.id);
                if let Some(point) = point {
                    (point.version, point.known_ms) = (known.version, Some(now.ms));
                }
            }
            return is_later;
        }
        let Topic { id, names } = &known.topic;
        let names = [&names.en, &names.ar, &names.ur];
        if self.known.len() >= MOST_KNOWN
            || id.chars().count() > LONGEST_ID
            || names.iter().any(|name| name.chars().count() > LONGEST_NAME)
        {
            return false;
        }
        // A topic that came up in the call may have become one of the file since. Its number says nothing here, so its name has
        // to be the same: the file is often open before the app says its points, and then another topic has this number.
        let is_it = |point: &Point| {
            let (here, there) = (&point.topic, &known.topic);
            let is_named = if is_of_call(there) {
                here.names == there.names || share_a_name(&here.names, &there.names)
            } else {
                here.id == there.id
            };
            point.id == known.id && is_named
        };
        let k = self.points.iter().position(is_it).or_else(|| {
            let mut points = self.points.iter();
            points.position(|point| is_same_topic(&point.topic, &known.topic))
        });
        // The count of a deal of the file says nothing here: another call may have agreed on it while this one goes on. So a yes
        // of this call is ours only when this point was closed here.
        let is_ours = k.is_some_and(|k| {
            let point = &self.points[k];
            let is_of_k = |closed: &Closed| closed.round.frozen.iter().any(|offered| offered.point == k);
            let is_closed_here = known.yes.is_none() || self.closed.iter().any(is_of_k);
            point.id == known.id && point.version >= known.version && is_closed_here
        });
        if is_ours {
            return false;
        }
        self.last_point = self.last_point.max(n);
        // The app calls it so, and our user takes it out by that name.
        let is_other = |(j, point): &(usize, &mut Point)| Some(*j) != k && point.id == known.id;
        for (_, point) in self.points.iter_mut().enumerate().filter(is_other) {
            self.last_point += 1;
            point.id = format!("ag-{}", self.last_point);
        }
        if let Some(k) = k {
            let point = &mut self.points[k];
            (point.id, point.version) = (known.id.clone(), known.version);
            (point.file_deal, point.file_offer, point.shown) = (None, None, None);
            if !std::mem::take(&mut point.made).is_empty() {
                self.outdated.insert(known.id.clone());
            }
            point.known_ms = Some(now.ms);
        }
        self.known.push(known);
        true
    }

    /// Whether the readers know more of this point than there is here.
    fn is_known(&self, k: usize) -> bool {
        let id = &self.points[k].id;
        self.known.iter().any(|known| known.id == *id)
    }

    /// What one step of the checks gave out, all of it together: a line that is taken back and given again changes nothing.
    pub fn said(&mut self, now: Now, pick: u32, news: Vec<News>) -> Vec<Out> {
        let mut out = Vec::new();
        if pick != self.pick {
            return out;
        }
        for one in news {
            match one {
                News::Unsaid(line_id) => {
                    for k in 0..self.points.len() {
                        self.said.remove(&(k, line_id.clone()));
                    }
                }
                News::Said(said) if said.side == Side::Both || !is_whole(&said.value) => {}
                News::Said(said) => {
                    // A question is no offer, and it makes no point.
                    let point = if said.asked {
                        self.point_of(&said.topic)
                    } else {
                        Some(self.point_or_new(&said.topic))
                    };
                    let Some(k) = point else { continue };
                    let place = (k, said.line_id.clone());
                    if said.asked {
                        self.said.remove(&place);
                    } else {
                        let at_ms = says(&self.lines, &said);
                        self.said.insert(place, Kept { said, at_ms });
                    }
                }
            }
        }
        self.settle(now, Reason::FactChanged, &mut out);
        out
    }

    /// Every message with a line, as it stands now. Send lines that are still being spoken too: a yes waits for the end of
    /// what the same person says right after it.
    pub fn line(&mut self, now: Now, line: &Line) -> Vec<Out> {
        let place = self.lines.put(line);
        self.touched(now, place, Reason::FactChanged)
    }

    pub fn line_gone(&mut self, now: Now, line_id: &str) -> Vec<Out> {
        let place = self.lines.remove(line_id);
        self.touched(now, place, Reason::LineGone)
    }

    /// `agreed.read_back`: freezes every point with a clear value that is not agreed yet. A second one starts again.
    pub fn read_back(&mut self, now: Now) -> Vec<Out> {
        if self.file_id.is_none() {
            return vec![Out::WhoseCall];
        }
        let (mut frozen, mut left_out) = (Vec::new(), Vec::new());
        for k in (0..self.points.len()).filter(|k| self.is_there(*k)) {
            match self.newest(k).or_else(|| self.offer_of_file(k)) {
                Some(offered) => frozen.push(offered),
                None if self.deal_value(k).is_none() => left_out.push(self.points[k].id.clone()),
                None => {}
            }
        }
        if frozen.is_empty() {
            return vec![Out::NothingToRead { left_out }];
        }
        let read = |offered: &Offered| {
            let Point { id, topic, .. } = &self.points[offered.point];
            ReadPoint {
                item_id: id.clone(),
                topic: topic.clone(),
                value: offered.value.clone(),
            }
        };
        let points = frozen.iter().map(read).collect();
        for closed in self.closed.iter_mut().filter(|closed| closed.undone_by.is_some()) {
            let is_asked = |old: &Offered| frozen.iter().any(|offered| offered.point == old.point);
            if closed.round.frozen.iter().any(is_asked) {
                closed.over_ms.get_or_insert(now.ms);
            }
        }
        self.last_round += 1;
        self.open = Some(Round {
            id: self.last_round,
            begin_ms: now.ms,
            frozen,
            readings: BTreeSet::new(),
            said_it: None,
        });
        let mut out = Vec::new();
        self.go(Event::ReadBack, Reason::FactChanged, &mut out);
        out.push(Out::ReadBack { points, left_out });
        out
    }

    /// `agreed.i_said_it`: our user has read it aloud.
    pub fn i_said_it(&mut self, now: Now) -> Vec<Out> {
        let mut out = Vec::new();
        if let Some(round) = self
            .open
            .as_mut()
            .filter(|_| self.state == State::ReadingBack)
        {
            round.said_it = Some(Yes::ByHand {
                ms: now.ms,
                wall: now.wall.to_string(),
            });
            self.settle(now, Reason::FactChanged, &mut out);
        }
        out
    }

    /// `agreed.they_said_yes`: our user heard their yes while no second ear could. It is never a heard yes.
    pub fn they_said_yes(&mut self, now: Now) -> Vec<Out> {
        let mut out = Vec::new();
        let Some(round) = self.open.as_ref().filter(|_| !self.ear2) else {
            return out;
        };
        // `waiting_them` begins with our reading. Before it there is nothing to say yes to.
        let Some(ours) = self.ours(round) else {
            return out;
        };
        if let Heard::Yes { until_ms, .. } = self.tail_by_hand(round, &ours, now.ms, &[]) {
            let yes = Yes::ByHand {
                ms: now.ms,
                wall: now.wall.to_string(),
            };
            if !self.close(now, yes, until_ms, &mut out) {
                self.go(Event::NoYes, Reason::FactChanged, &mut out);
            }
        } else {
            self.go(Event::NoYes, Reason::FactChanged, &mut out);
        }
        self.settle(now, Reason::FactChanged, &mut out);
        out
    }

    /// `agreed.stop`: ends the read back.
    pub fn stop(&mut self, now: Now) -> Vec<Out> {
        let mut out = Vec::new();
        self.go(Event::Stop, Reason::Closed, &mut out);
        self.settle(now, Reason::FactChanged, &mut out);
        out
    }

    /// `agreed.remove`: takes a point out. It comes back when somebody says a value for it later.
    pub fn remove(&mut self, now: Now, item_id: &str) -> Vec<Out> {
        let mut out = Vec::new();
        let count = self.known.len();
        self.known.retain(|known| known.id != item_id);
        let is_known = self.known.len() < count;
        let point = self.points.iter_mut().find(|point| point.id == item_id);
        if let Some(point) = point {
            point.removed_ms = Some(now.ms);
            (point.file_deal, point.file_offer, point.shown) = (None, None, None);
            if !std::mem::take(&mut point.made).is_empty() {
                self.take_card(Reason::Closed, &mut out);
            }
            self.settle(now, Reason::FactChanged, &mut out);
        } else if is_known {
            self.settle(now, Reason::Closed, &mut out);
        }
        out
    }

    // ---- what follows from the lines

    fn touched(&mut self, now: Now, place: Option<Place>, reason: Reason) -> Vec<Out> {
        let mut out = Vec::new();
        let Some(place) = place else { return out };
        let mut is_ground = false;
        for k in 0..self.points.len() {
            if let Some(kept) = self.said.get_mut(&(k, place.1.clone())) {
                kept.at_ms = says(&self.lines, &kept.said);
                is_ground = true;
            }
        }
        if !self.recheck(&place) && !is_ground && self.open.is_none() {
            return out;
        }
        if let Some(mut round) = self.open.take() {
            let line = self
                .lines
                .get(&place.1)
                .filter(|line| line.side == Side::Me && line.start_ms >= round.begin_ms);
            if line.is_some_and(|line| self.asked(&round).reading(line).is_some()) {
                round.readings.insert(place.clone());
            } else {
                round.readings.remove(&place);
            }
            self.open = Some(round);
        }
        self.settle(now, reason, &mut out);
        out
    }

    /// Finds what is true now, one event after the other. Every event ends something, so it comes to an end.
    fn settle(&mut self, now: Now, reason: Reason, out: &mut Vec<Out>) {
        while let Some(event) = self.look(now, out) {
            self.go(event, reason, out);
        }
        // A read back that runs meanwhile goes on.
        let again = if self.open.is_none() { self.again.take() } else { None };
        let is_draft = self.state == State::Draft && (0..self.points.len()).all(|k| self.offer(k).is_none());
        if let Some(round) = again.filter(|round| is_draft && self.is_newest(*round)) {
            self.agreed_at = self.closed_as(round).map(|closed| closed.wall.clone());
            self.go(Event::YesStands, reason, out);
            self.show_card(round, out);
        }
        self.send(reason, out);
    }

    /// The deal of a point comes from this agreement.
    fn is_newest(&self, round: u32) -> bool {
        self.points.iter().any(|point| point.made.last().is_some_and(|made| made.round == round))
    }

    fn look(&mut self, now: Now, out: &mut Vec<Out>) -> Option<Event> {
        if self.lose_deals() {
            return Some(Event::ProofLost);
        }
        if let Some(round) = &self.open {
            if !round.frozen.iter().all(|offered| self.is_current(offered)) {
                return Some(Event::PointChanged);
            }
            let ours = self.ours(round);
            match (self.state, ours) {
                (State::ReadingBack, Some(_)) => return Some(Event::SaidIt),
                (State::WaitingThem, None) => return Some(Event::PointChanged),
                (State::WaitingThem, Some(ours)) => match self.heard(round, &ours, &[]) {
                    Heard::No => return Some(Event::NoYes),
                    Heard::Yes { open: true, .. } | Heard::Wait => {}
                    Heard::Yes { line_id, until_ms, .. } | Heard::Back { line_id, until_ms, .. } => {
                        // The ears took their time with the yes, and meanwhile it may have been taken back.
                        let stands = self.close(now, Yes::Line(line_id), until_ms, out);
                        return if stands { self.look(now, out) } else { Some(Event::NoYes) };
                    }
                },
                _ => {}
            }
        }
        let is_there = (0..self.points.len()).any(|k| self.is_there(k));
        match self.state {
            State::None if is_there => Some(Event::FirstPoint),
            State::Draft | State::Agreed if !is_there => Some(Event::NoPoint),
            State::Agreed if self.points.iter().all(|point| point.made.is_empty()) => {
                Some(Event::ProofLost)
            }
            State::Agreed if (0..self.points.len()).any(|k| self.offer(k).is_some()) => {
                Some(Event::NewOffer)
            }
            _ => None,
        }
    }

    fn go(&mut self, event: Event, reason: Reason, out: &mut Vec<Out>) {
        let Some(to) = next(self.state, event) else {
            return;
        };
        self.state = to;
        if !matches!(to, State::ReadingBack | State::WaitingThem) {
            self.open = None;
        }
        self.send(reason, out);
    }

    /// Both said yes: what was read back is the deal. `false`: they have taken theirs back already, so nothing is agreed. It is
    /// kept all the same: that line may be heard again, and it takes back no other yes.
    fn close(&mut self, now: Now, theirs: Yes, until_ms: u64, out: &mut Vec<Out>) -> bool {
        let Some(round) = self.open.take() else {
            return false;
        };
        let Some(ours) = self.ours(&round) else {
            return false;
        };
        let after_ms = match &theirs {
            Yes::Line(id) => self.lines.get(id).map_or(now.ms, |line| line.start_ms),
            Yes::ByHand { ms, .. } => *ms,
        };
        let id = round.id;
        for offered in &round.frozen {
            self.points[offered.point].version += 1;
        }
        self.closed.push(Closed {
            round,
            ours,
            theirs,
            until_ms,
            after_ms,
            wall: now.wall.to_string(),
            tail_by: None,
            undone_by: None,
            over_ms: None,
        });
        self.recheck(&(after_ms, String::new()));
        if self.closed_as(id).is_none() {
            return false;
        }
        self.give_deals(id);
        let is_open = (0..self.points.len()).any(|k| self.offer(k).is_some());
        self.agreed_at = Some(now.wall.to_string());
        self.go(
            if is_open {
                Event::BothYesInPart
            } else {
                Event::BothYes
            },
            Reason::FactChanged,
            out,
        );
        self.show_card(id, out);
        true
    }

    /// The points get the deals of this agreement, each in its turn. What our user took out since then stays out, and so does
    /// what both agreed on somewhere else since then.
    fn give_deals(&mut self, round: u32) {
        let Some(closed) = self.closed.iter().find(|closed| closed.round.id == round) else {
            return;
        };
        let after_ms = closed.after_ms;
        for offered in &closed.round.frozen {
            let point = &mut self.points[offered.point];
            let is_out = point.removed_ms.max(point.known_ms).is_some_and(|ms| ms > after_ms);
            if is_out || point.made.iter().any(|other| other.round == round) {
                continue;
            }
            let k = point.made.partition_point(|other| other.round < round);
            point.made.insert(k, Made { round, after_ms });
            point.shown = None;
            self.known.retain(|known| known.id != point.id);
        }
    }

    // ---- the points

    /// The row of this topic. One that came up before the file was picked gets the file's topic when both have the same
    /// name: "c-1" becomes "t-website", and what was said for it stays. Two topics of the file are never one.
    fn point_of(&mut self, topic: &Topic) -> Option<usize> {
        if let Some(k) = self
            .points
            .iter()
            .position(|point| point.topic.id == topic.id)
        {
            return Some(k);
        }
        let is_it = |point: &Point| {
            is_of_call(&point.topic)
                && !is_of_call(topic)
                && share_a_name(&point.topic.names, &topic.names)
        };
        let k = self.points.iter().position(is_it)?;
        let mut known = self.known.iter();
        let known = known.position(|known| is_same_topic(&known.topic, topic));
        let point = &mut self.points[k];
        point.topic = topic.clone();
        if let Some(j) = known {
            (point.id, point.version) = (self.known[j].id.clone(), self.known[j].version);
            // Agreed on here since: that is newer than what the app had when this relay began.
            if !point.made.is_empty() {
                point.version += 1;
                self.known.remove(j);
            }
        }
        Some(k)
    }

    fn point_or_new(&mut self, topic: &Topic) -> usize {
        self.point_of(topic).unwrap_or_else(|| {
            let known = self
                .known
                .iter()
                .find(|known| is_same_topic(&known.topic, topic));
            let (id, version) = known.map_or_else(
                || {
                    self.last_point += 1;
                    (format!("ag-{}", self.last_point), 0)
                },
                |known| (known.id.clone(), known.version),
            );
            self.points.push(Point {
                id,
                topic: topic.clone(),
                version,
                from_file: false,
                file_deal: None,
                file_offer: None,
                made: Vec::new(),
                shown: None,
                removed_ms: None,
                known_ms: None,
            });
            self.points.len() - 1
        })
    }

    /// What was said for this point and still stands, and when.
    fn standing(&self, k: usize) -> impl Iterator<Item = (u64, &Said)> {
        self.said
            .range((k, String::new())..(k + 1, String::new()))
            .filter_map(|(_, kept)| Some((kept.at_ms?, &kept.said)))
    }

    /// What was said last since both agreed on it, or since our user took it out: by this side, or by anybody.
    fn latest(&self, k: usize, side: Option<Side>) -> Option<(u64, Offered)> {
        let point = &self.points[k];
        let after = point
            .made
            .last()
            .map(|made| made.after_ms)
            .max(point.removed_ms)
            .max(point.known_ms);
        let counts = |(at_ms, said): &(u64, &Said)| {
            side.is_none_or(|side| said.side == side) && after.is_none_or(|after| *at_ms > after)
        };
        let last = self
            .standing(k)
            .filter(counts)
            .max_by_key(|(at_ms, _)| *at_ms);
        last.map(|(at_ms, said)| (at_ms, offered(k, said)))
    }

    fn newest(&self, k: usize) -> Option<Offered> {
        self.latest(k, None).map(|(_, offered)| offered)
    }

    /// What only our own papers say.
    fn offer_of_file(&self, k: usize) -> Option<Offered> {
        let point = &self.points[k];
        let offer = point
            .file_offer
            .as_ref()
            .filter(|_| point.made.is_empty())?;
        Some(Offered {
            point: k,
            value: offer.value.clone(),
            by: offer.by,
            source: Source::File,
        })
    }

    /// What a side wants that is not agreed, the newest of both. When the other side repeats the agreed value, it stays.
    fn offer(&self, k: usize) -> Option<Offered> {
        if self.newest(k).is_none() {
            return self.offer_of_file(k);
        }
        let deal = self.deal_value(k);
        let of_sides = [Side::Me, Side::Them]
            .into_iter()
            .filter_map(|side| self.latest(k, Some(side)));
        let is_open =
            |(_, offered): &(u64, Offered)| deal.is_none_or(|deal| !same(deal, &offered.value));
        let (_, newest) = of_sides
            .filter(is_open)
            .max_by_key(|(start_ms, _)| *start_ms)?;
        // The same value said again changes nothing on the screen as long as the first one stands.
        let first = self.points[k]
            .shown
            .as_ref()
            .and_then(|source| match source {
                Source::File => self.offer_of_file(k),
                Source::Said { .. } => self.said_at(k, source).map(|said| offered(k, said)),
            });
        first
            .filter(|first| same(&first.value, &newest.value))
            .or(Some(newest))
    }

    /// A frozen point is still what was said last for it.
    fn is_current(&self, offered: &Offered) -> bool {
        let is_last = self
            .newest(offered.point)
            .is_none_or(|newest| same(&offered.value, &newest.value));
        is_last && self.points[offered.point].removed_ms.is_none() && self.stands(offered)
    }

    fn stands(&self, offered: &Offered) -> bool {
        match &offered.source {
            // The file may come again with another price.
            Source::File => {
                let offer = self.points[offered.point].file_offer.as_ref();
                offer.is_some_and(|offer| is_equal(&offer.value, &offered.value))
            }
            source => self
                .said_at(offered.point, source)
                .is_some_and(|said| is_equal(&said.value, &offered.value)),
        }
    }

    /// What this line said for the point, while it still says so.
    fn said_at(&self, k: usize, source: &Source) -> Option<&Said> {
        let Source::Said { line_id, fact_id } = source else {
            return None;
        };
        let kept = self.said.get(&(k, line_id.clone()))?;
        (kept.at_ms.is_some() && kept.said.fact_id == *fact_id).then_some(&kept.said)
    }

    fn is_there(&self, k: usize) -> bool {
        let point = &self.points[k];
        (point.from_file && point.removed_ms.is_none())
            || !point.made.is_empty()
            || self.newest(k).is_some()
    }

    /// An agreement, as long as their yes stands.
    fn closed_as(&self, round: u32) -> Option<&Closed> {
        // Every new one has a higher number.
        let k = self
            .closed
            .binary_search_by_key(&round, |closed| closed.round.id)
            .ok()?;
        self.closed.get(k).filter(|closed| closed.undone_by.is_none() && closed.over_ms.is_none())
    }

    fn deal_value(&self, k: usize) -> Option<&Worth> {
        let point = &self.points[k];
        let Some(made) = point.made.last() else {
            return point.file_deal.as_ref().map(|deal| &deal.value);
        };
        let closed = self.closed_as(made.round)?;
        closed
            .round
            .frozen
            .iter()
            .find(|offered| offered.point == k)
            .map(|offered| &offered.value)
    }

    // ---- both yes

    fn asked<'a>(&'a self, round: &'a Round) -> Asked<'a> {
        Asked {
            points: round
                .frozen
                .iter()
                .map(|offered| (&self.points[offered.point].topic, &offered.value))
                .collect(),
            others: (0..self.points.len())
                .filter(|k| self.is_there(*k) && round.frozen.iter().all(|offered| offered.point != *k))
                .map(|k| &self.points[k].topic)
                .collect(),
            my_name: self.my_name.as_deref(),
            their_name: self.their_name.as_deref(),
        }
    }

    /// Our user's yes: the last line in which he says all of it, otherwise his own word for it.
    fn ours(&self, round: &Round) -> Option<Yes> {
        round
            .readings
            .last()
            .map(|(_, id)| Yes::Line(id.clone()))
            .or_else(|| round.said_it.clone())
    }

    /// Their answer: their first line that starts after our user's last one has ended. `other_yes`: the lines of newer yeses.
    fn heard(&self, round: &Round, ours: &Yes, other_yes: &[String]) -> Heard {
        let asked = self.asked(round);
        let (tap, reading) = match ours {
            Yes::Line(id) => (None, self.lines.get(id)),
            // What he said before his tap is the reading.
            Yes::ByHand { ms, .. } => (Some(*ms), self.lines.last_of_me(round.begin_ms, *ms)),
        };
        if let Some(doubt) = tap.and_then(|tap| self.doubts_tap(round, &asked, tap)) {
            return doubt;
        }
        if reading.is_some_and(|line| !asked.ends_well(line)) {
            return Heard::No;
        }
        let begin = reading.map(|line| line.start_ms).or(tap).unwrap_or(0);
        let mut quiet_from = reading.and_then(|line| line.end_ms).max(tap).unwrap_or(0);
        let mut is_their_turn = true;
        for line in self
            .lines
            .from(begin)
            .filter(|line| reading.is_none_or(|reading| reading.id != line.id))
        {
            if line.side == Side::Me {
                if is_open(line) {
                    return Heard::Wait;
                }
                // "Can you hear me?" gets a yes of its own.
                if !asked.asks_again(line) {
                    return Heard::No;
                }
                quiet_from = quiet_from.max(line.end_ms.unwrap_or(u64::MAX));
                is_their_turn = true;
                continue;
            }
            // A yes while our user still spoke is none, and neither is one after something that nobody heard well.
            let is_answer = is_their_turn && line.start_ms >= quiet_from;
            match asked.answer(line) {
                Verdict::Wait => return Heard::Wait,
                Verdict::No => return Heard::No,
                Verdict::Yes if is_answer => {
                    return self.tail(
                        &asked,
                        Some(line),
                        line.start_ms,
                        line.end_ms.unwrap_or(line.start_ms),
                        other_yes,
                    );
                }
                Verdict::Unclear if is_answer => is_their_turn = false,
                Verdict::Yes | Verdict::NotCompared | Verdict::Unclear => {}
            }
        }
        Heard::Wait
    }

    /// His tap says that he read the frozen values aloud. Then no line since the press may hold another number: he may have
    /// read that one, or they may have said it after him.
    fn doubts_tap(&self, round: &Round, asked: &Asked, tap_ms: u64) -> Option<Heard> {
        let lines = self.lines.from(round.begin_ms);
        for line in lines.take_while(|line| line.start_ms <= tap_ms) {
            if is_open(line) {
                return Some(Heard::Wait);
            }
            match asked.numbers(line) {
                Numbers::Same => {}
                Numbers::Asked => return Some(Heard::Wait),
                Numbers::Other => return Some(Heard::No),
            }
        }
        None
    }

    /// When their yes began.
    fn begin_of(&self, theirs: &Yes) -> u64 {
        match theirs {
            Yes::Line(id) => self.lines.get(id).map_or(u64::MAX, |line| line.start_ms),
            Yes::ByHand { ms, .. } => *ms,
        }
    }

    /// Which lines take back which yes, also long after it: "I take that back" the last one that stood when it was said, and a
    /// "no" those that `is_no_to` names.
    fn undone(&self, closed: &[Closed]) -> Vec<Option<String>> {
        let mut undone: Vec<Option<String>> = closed.iter().map(|closed| closed.tail_by.clone()).collect();
        let Some(first) = closed.first() else {
            return undone;
        };
        for (place, back) in self.lines.backs(self.begin_of(&first.theirs)) {
            if closed.iter().any(|closed| closed.tail_by.as_ref() == Some(&place.1)) {
                continue;
            }
            let Some(last) = closed.iter().rposition(|closed| self.begin_of(&closed.theirs) < place.0) else {
                continue;
            };
            let stood = |k: &usize| undone[*k].is_none() && closed[*k].over_ms.is_none_or(|over| place.0 < over);
            let found: Vec<usize> = match back {
                Back::All => (0..=last).rev().find(stood).into_iter().collect(),
                Back::No => (0..=last).filter(stood).filter(|k| self.is_no_to(closed, *k, last, place)).collect(),
            };
            for k in found {
                undone[k] = Some(place.1.clone());
            }
        }
        undone
    }

    /// This "no" comes soon after the last yes. It takes back that one, and an earlier one that the question before it names,
    /// but none when that question of our user has ended and is about something else. When they have answered it already,
    /// the line before is theirs.
    fn is_no_to(&self, closed: &[Closed], k: usize, last: usize, place: &Place) -> bool {
        let begin = self.begin_of(&closed[last].theirs);
        if place.0 > begin.saturating_add(NO_MS) {
            return false;
        }
        let Some(line) = self.lines.last_before(begin, place).filter(|line| line.side == Side::Me) else {
            return k == last;
        };
        let Closed { round, theirs, .. } = &closed[k];
        let asked = self.asked(round);
        let has_ended = is_spoken(line) && line.end_ms.is_some_and(|end| end <= place.0);
        let is_aloud = |line: &&Line| line.side == Side::Me && line.start_ms < self.begin_of(theirs);
        let is_else = has_ended && asked.asks_else(line, self.lines.from(round.begin_ms).filter(is_aloud));
        !is_else && (k == last || asked.names_one(line))
    }

    /// What the same side says right after its yes must not take it back. `yes`: the line of it, when an ear heard one. The next
    /// yes takes back nothing, but what follows close behind both of them counts for both.
    fn tail(&self, asked: &Asked, yes: Option<&Line>, from_ms: u64, end_ms: u64, other_yes: &[String]) -> Heard {
        let (mut last, mut open, mut count) = (end_ms, false, 0);
        for line in self
            .lines
            .from(from_ms)
            .filter(|line| line.side == Side::Them && yes.is_none_or(|yes| yes.id != line.id))
            .filter(|line| !other_yes.contains(&line.id))
        {
            let is_later = line.start_ms > end_ms.saturating_add(TAIL_MS);
            if is_later && (count >= TAIL_LINES || line.start_ms > last.saturating_add(TAIL_MS)) {
                break;
            }
            if asked.takes_back(line, yes.is_some()) {
                let line_id = yes.map(|line| line.id.clone()).unwrap_or_default();
                return Heard::Back { line_id, by: line.id.clone(), until_ms: line.start_ms };
            }
            open |= is_open(line);
            last = last.max(line.end_ms.unwrap_or(line.start_ms));
            count += usize::from(line.start_ms > end_ms);
        }
        let until_ms = if open {
            u64::MAX
        } else {
            last.saturating_add(TAIL_MS)
        };
        Heard::Yes {
            line_id: yes.map(|line| line.id.clone()).unwrap_or_default(),
            open,
            until_ms,
        }
    }

    /// The same for a yes that our user heard: everything they said since the reading counts, also what they still say
    /// while he taps.
    fn tail_by_hand(&self, round: &Round, ours: &Yes, tap_ms: u64, other_yes: &[String]) -> Heard {
        let asked = self.asked(round);
        if let Yes::ByHand { ms, .. } = ours
            && let Some(doubt) = self.doubts_tap(round, &asked, *ms)
        {
            return doubt;
        }
        let from_ms = match ours {
            Yes::Line(id) => self
                .lines
                .get(id)
                .and_then(|line| line.end_ms)
                .unwrap_or(tap_ms),
            Yes::ByHand { ms, .. } => *ms,
        };
        self.tail(&asked, None, from_ms, tap_ms, other_yes)
    }

    /// Both yeses of an agreement, looked at again: what stands behind theirs, and until when a line may change that. `None`:
    /// one of them is none any more.
    fn stand(&self, closed: &Closed, other_yes: &[String]) -> Option<(Option<String>, u64)> {
        let Closed { round, ours, theirs, .. } = closed;
        if let Yes::Line(id) = ours {
            self.asked(round).reading(self.lines.get(id)?)?;
        }
        let heard = match theirs {
            Yes::ByHand { ms, .. } => self.tail_by_hand(round, ours, *ms, other_yes),
            Yes::Line(_) => self.heard(round, ours, other_yes),
        };
        let (line_id, by, until_ms) = match heard {
            Heard::Yes { line_id, until_ms, .. } => (line_id, None, until_ms),
            Heard::Back { line_id, by, until_ms } => (line_id, Some(by), until_ms),
            Heard::Wait | Heard::No => return None,
        };
        let is_it = match theirs {
            Yes::ByHand { .. } => true,
            Yes::Line(id) => *id == line_id,
        };
        is_it.then_some((by, until_ms))
    }

    /// The line at this place changed: the agreements that may stand on it are looked at again, the newest first. Tells
    /// whether there was one.
    fn recheck(&mut self, (start_ms, id): &Place) -> bool {
        let mut closed = std::mem::take(&mut self.closed);
        let mut is_answer = false;
        let mut other_yes: Vec<String> = Vec::new();
        for k in (0..closed.len()).rev() {
            let one = &closed[k];
            let is_near = (one.round.begin_ms..=one.until_ms).contains(start_ms) || one.tail_by.as_ref() == Some(id);
            if is_near {
                is_answer = true;
                let Some((by, until_ms)) = self.stand(one, &other_yes) else {
                    closed.remove(k);
                    continue;
                };
                closed[k].tail_by = by;
                closed[k].until_ms = until_ms;
            }
            if let Yes::Line(id) = &closed[k].theirs {
                other_yes.push(id.clone());
            }
        }
        let mut again = Vec::new();
        let undone = self.undone(&closed);
        for (closed, by) in closed.iter_mut().zip(undone) {
            if closed.undone_by.is_some() && by.is_none() && closed.over_ms.is_none() {
                again.push(closed.round.id);
            }
            is_answer |= closed.undone_by != by;
            closed.undone_by = by;
        }
        self.closed = closed;
        for round in again {
            self.give_deals(round);
            self.again = self.again.max(Some(round));
        }
        is_answer
    }

    /// Takes away the newest deal of a point when it lost its value or one of its yeses. Then the one before it is there
    /// again, if that still stands.
    fn lose_deals(&mut self) -> bool {
        let is_proven = |k: usize, made: &Made| {
            self.closed_as(made.round).is_some_and(|closed| {
                let mut frozen = closed.round.frozen.iter();
                frozen.any(|offered| {
                    offered.point == k && self.stands(offered) && !self.is_contradicted(closed, offered)
                })
            })
        };
        let keep: Vec<usize> = (0..self.points.len())
            .map(|k| {
                let made = &self.points[k].made;
                made.iter()
                    .rposition(|made| is_proven(k, made))
                    .map_or(0, |last| last + 1)
            })
            .collect();
        let mut is_lost = false;
        for (point, keep) in self.points.iter_mut().zip(keep) {
            is_lost |= point.made.len() > keep;
            point.made.truncate(keep);
        }
        is_lost
    }

    /// Only his tap says that our user read this value, and now it turns out that another one was said around it.
    fn is_contradicted(&self, closed: &Closed, offered: &Offered) -> bool {
        let Yes::ByHand { .. } = closed.ours else {
            return false;
        };
        let during = closed.round.begin_ms..=self.begin_of(&closed.theirs);
        self.standing(offered.point)
            .any(|(at_ms, said)| during.contains(&at_ms) && !same(&offered.value, &said.value))
    }

    // ---- what goes out

    fn send(&mut self, reason: Reason, out: &mut Vec<Out>) {
        for k in 0..self.points.len() {
            self.points[k].shown = self.offer(k).map(|offered| offered.source);
        }
        let item = self.agreed();
        if self.state != State::Agreed {
            self.take_card(reason, out);
        }
        let keeps: Vec<String> = self.known.iter().map(|known| known.id.clone()).collect();
        let is_there =
            |known: &&KnownPoint| known.version > 0 && !self.outdated.contains(&known.id);
        let before: Vec<KnownPoint> = self.known.iter().filter(is_there).cloned().collect();
        let is_empty = |(deal, keeps, _): &Sent| {
            deal.state == State::None && deal.items.is_empty() && keeps.is_empty()
        };
        let whole = (item, keeps, before);
        if whole == self.sent || (is_empty(&whole) && is_empty(&self.sent)) {
            return;
        }
        self.sent = whole.clone();
        let (item, keeps, before) = whole;
        let proof = item.items.iter().flat_map(|item| {
            item.deal
                .iter()
                .flat_map(|deal| &deal.proof)
                .chain(item.offer.iter().flat_map(|offer| &offer.proof))
        });
        let made_from = self.made_from(proof);
        let made = self.points.iter().filter(|point| !point.made.is_empty());
        out.push(Out::Changed(Changed {
            made_here: made.map(|point| point.id.clone()).collect(),
            before,
            deal: FromDeal {
                made_from,
                item,
                keeps,
            },
        }));
    }

    fn agreed(&self) -> Agreed {
        let mut deals: Vec<Option<Deal>> = self
            .points
            .iter()
            .map(|point| point.file_deal.clone())
            .collect();
        let is_last = |k: usize, round: &Round| {
            self.points[k]
                .made
                .last()
                .is_some_and(|made| made.round == round.id)
        };
        for Closed {
            round,
            ours,
            theirs,
            ..
        } in &self.closed
        {
            if !round
                .frozen
                .iter()
                .any(|offered| is_last(offered.point, round))
            {
                continue;
            }
            let theirs = self.their_proof(theirs);
            let all = round.frozen.iter().zip(self.our_proofs(round, ours));
            for (offered, ours) in all.filter(|(offered, _)| is_last(offered.point, round)) {
                let proof = self
                    .value_proof(offered)
                    .into_iter()
                    .chain(ours)
                    .chain(theirs.clone())
                    .collect();
                deals[offered.point] = Some(Deal {
                    value: offered.value.clone(),
                    proof,
                });
            }
        }
        let mut offers: Vec<Option<Offer>> = Vec::new();
        for k in 0..self.points.len() {
            let offer = |o: Offered| Offer {
                proof: self.value_proof(&o),
                value: o.value,
                by: o.by,
                state: OfferState::Proposed,
            };
            offers.push(self.offer(k).map(offer));
        }
        if let Some(round) = &self.open {
            let ours = (self.state == State::WaitingThem)
                .then(|| self.ours(round))
                .flatten();
            let ours = ours.map_or_else(
                || vec![None; round.frozen.len()],
                |ours| self.our_proofs(round, &ours),
            );
            for (offered, ours) in round.frozen.iter().zip(ours) {
                let state = if self.state == State::WaitingThem {
                    OfferState::YesMe
                } else {
                    OfferState::ReadBack
                };
                let proof = self.value_proof(offered).into_iter().chain(ours).collect();
                offers[offered.point] = Some(Offer {
                    value: offered.value.clone(),
                    by: offered.by,
                    state,
                    proof,
                });
            }
        }
        let mut items = Vec::new();
        for (k, (deal, offer)) in deals
            .into_iter()
            .zip(offers)
            .enumerate()
            .filter(|(k, _)| self.is_there(*k))
        {
            // Nothing new was said about it, so it stays as the readers have it.
            if offer.is_none() && self.is_known(k) {
                continue;
            }
            let Point {
                id, topic, version, ..
            } = &self.points[k];
            items.push(AgreedItem {
                id: id.clone(),
                version: *version,
                topic: topic.clone(),
                deal,
                offer,
            });
        }
        let agreed_at = self
            .agreed_at
            .clone()
            .filter(|_| self.state == State::Agreed);
        Agreed {
            state: self.state,
            agreed_at,
            file_id: self.file_id.clone(),
            items,
        }
    }

    fn value_proof(&self, offered: &Offered) -> Vec<Proof> {
        let Source::Said { line_id, fact_id } = &offered.source else {
            return self.points[offered.point]
                .file_offer
                .as_ref()
                .map(|offer| offer.proof.clone())
                .unwrap_or_default();
        };
        let Some(line) = self.lines.get(line_id) else {
            return Vec::new();
        };
        let at = match fact_id
            .as_ref()
            .and_then(|id| line.facts.iter().find(|fact| fact.id == *id))
        {
            Some(fact) => Some(place(line, fact)),
            None => said_in_words(line, &offered.value, &self.points[offered.point].topic),
        };
        at.and_then(|at| sentence(line, fact_id.as_deref(), at))
            .or_else(|| whole(line, fact_id.as_deref()))
            .into_iter()
            .collect()
    }

    /// Our user's yes for each point of the round.
    fn our_proofs(&self, round: &Round, ours: &Yes) -> Vec<Option<Proof>> {
        let of_line = |id: &String| -> Option<Vec<Option<Proof>>> {
            let line = self.lines.get(id)?;
            let places = self.asked(round).reading(line)?;
            Some(
                places
                    .into_iter()
                    .map(|(fact_id, at)| sentence(line, fact_id.as_deref(), at))
                    .collect(),
            )
        };
        match ours {
            Yes::ByHand { wall, .. } => vec![Some(by_hand(Side::Me, wall)); round.frozen.len()],
            Yes::Line(id) => of_line(id).unwrap_or_else(|| vec![None; round.frozen.len()]),
        }
    }

    fn their_proof(&self, theirs: &Yes) -> Option<Proof> {
        match theirs {
            Yes::ByHand { wall, .. } => Some(by_hand(Side::Them, wall)),
            Yes::Line(id) => {
                let line = self.lines.get(id)?;
                whole(
                    line,
                    line.facts
                        .iter()
                        .find(|fact| fact.kind == "yesno")
                        .map(|fact| fact.id.as_str()),
                )
            }
        }
    }

    /// The card "Both said yes", with every point that was agreed in this call.
    fn show_card(&mut self, round: u32, out: &mut Vec<Out>) {
        let Some(closed) = self.closed_as(round).filter(|_| self.state == State::Agreed) else {
            return;
        };
        let ours = self
            .our_proofs(&closed.round, &closed.ours)
            .into_iter()
            .flatten()
            .next();
        let proof: Vec<Proof> = ours
            .into_iter()
            .chain(self.their_proof(&closed.theirs))
            .collect();
        let values = closed
            .round
            .frozen
            .iter()
            .flat_map(|offered| self.value_proof(offered));
        // The card points at the line of their yes. Our user heard it himself: then at the line of a value.
        let grounds: Vec<Proof> = self
            .their_proof(&closed.theirs)
            .into_iter()
            .chain(values)
            .collect();
        let Some(why) = grounds.iter().find_map(why_of) else {
            return;
        };
        let ids: Vec<&str> = self
            .points
            .iter()
            .filter(|point| !point.made.is_empty())
            .map(|point| point.id.as_str())
            .collect();
        let id = format!("agreed-{}", closed.round.id);
        let ground = grounds
            .iter()
            .find(|proof| why_of(proof).is_some_and(|other| other == why));
        let made_from = self.made_from(proof.iter().chain(ground));
        let card = Card {
            id: id.clone(),
            check: 9,
            level: CardLevel::Green,
            title_key: "check.both_yes".to_string(),
            topic: None,
            vars: Some(Map::from_iter([("item_ids".to_string(), json!(ids))])),
            proof: Some(proof),
            private: false,
            trial: false,
            file_id: self.file_id.clone(),
            why: Some(why),
            since_ms: None,
        };
        self.green = Some(id);
        out.push(Out::Card(FromChecks {
            made_from,
            item: card,
        }));
    }

    fn take_card(&mut self, reason: Reason, out: &mut Vec<Out>) {
        if let Some(id) = self.green.take() {
            out.push(Out::Gone(Away { id, reason }));
        }
    }

    /// Every line that these stand on, with its words now.
    fn made_from<'a>(&self, proof: impl Iterator<Item = &'a Proof>) -> Vec<MadeFrom> {
        let mut out: Vec<MadeFrom> = Vec::new();
        for line in proof
            .filter_map(why_of)
            .filter_map(|why| self.lines.get(&why.line_id))
        {
            if out.iter().all(|made| made.line_id != line.id) {
                out.push(MadeFrom {
                    line_id: line.id.clone(),
                    text: line.shown.text.clone(),
                });
            }
        }
        out
    }
}

/// When this was said, while its line still says so.
fn says(lines: &Lines, said: &Said) -> Option<u64> {
    let line = lines
        .get(&said.line_id)
        .filter(|line| line.side == said.side)?;
    let has_sound =
        line.end_ms.is_some_and(|end| end > line.start_ms) && !line.shown.text.trim().is_empty();
    let is_said =
        fact_in_use(line, said.fact_id.as_deref())?.is_none_or(|fact| stands(fact, &said.value));
    (has_sound && is_said).then_some(line.start_ms)
}

/// The same value, said the same way.
fn is_equal(a: &Worth, b: &Worth) -> bool {
    same(a, b) && same(b, a)
}

fn offered(point: usize, said: &Said) -> Offered {
    let source = Source::Said {
        line_id: said.line_id.clone(),
        fact_id: said.fact_id.clone(),
    };
    Offered {
        point,
        value: said.value.clone(),
        by: said.side,
        source,
    }
}

fn why_of(proof: &Proof) -> Option<Why> {
    let Proof::ThisCall {
        line_id, fact_id, ..
    } = proof
    else {
        return None;
    };
    Some(Why {
        line_id: line_id.clone(),
        fact_id: fact_id.clone(),
    })
}

/// A topic that came up in this call has the id "c-1", "c-2", … (docs/MADAD_PACK.md).
fn is_of_call(topic: &Topic) -> bool {
    topic.id.starts_with("c-")
}

/// Of the file, that is: the number of a topic that came up in the call says nothing to another relay.
fn is_same_topic(a: &Topic, b: &Topic) -> bool {
    a.id == b.id && !is_of_call(a)
}

fn share_a_name(a: &Names, b: &Names) -> bool {
    let words = |name: &str, lang: &str| -> Vec<String> {
        tokens(name, lang).into_iter().map(|t| t.word).collect()
    };
    [
        (&a.en, &b.en, "en"),
        (&a.ar, &b.ar, "ar"),
        (&a.ur, &b.ur, "ur"),
    ]
    .into_iter()
    .any(|(a, b, lang)| {
        let a = words(a, lang);
        !a.is_empty() && a == words(b, lang)
    })
}
