//! What both sides agreed in a call, and a yes from real sound (docs/MADAD_CONTRACT.md, 6.3).
//!
//! `madad-agreed` knows the rules: which points stand, what is read back, when both said yes. It believes the lines it is
//! given. So here is decided which lines those are. Only what the relay heard itself counts:
//!
//! - **A line** of the app goes in as far as the relay's own second ear stands for it ([`own`]). A yes needs two ears, and
//!   the words of the second one must be a yes as well. What an ear heard was said at the place it listened to, wherever the
//!   app puts the line later.
//! - **The state** of the agreement comes from here and from nowhere else. An app that sends `agreed.changed`, a fact or a
//!   corrected line changes nothing by that. Of `agreed.changed` only the names of the points are read, their versions
//!   and which yes each stands on: a relay that was not there from the beginning goes on from them ([`Deals::goes_on`]).
//! - **While no second ear can hear,** a value stands as the app has it, and both yeses are only possible by our user's own
//!   hand. The proof then says so. When an ear is there again, only what stands in such an agreement stays.
//!
//! What this cannot see: a line that a changed app leaves out, and sound that never came from a call.
//!
//! [`CallAgreed`] belongs to one call and lives in its task. The call tells it everything; what the app should know comes out
//! of [`CallAgreed::next_word`], and what is agreed goes to the server ([`save`]).
//!
//! No word of the call, no name and no value is in a log line: counts only.

mod own;
mod save;
#[cfg(test)]
mod tests;
pub(super) mod words;

use std::borrow::Cow;
use std::collections::{HashMap, HashSet, VecDeque};
use std::fmt;
use std::mem;
use std::sync::Arc;
use std::time::{Duration, SystemTime, UNIX_EPOCH};

use madad_agreed::{Changed, Deals, FilePoint, KnownPoint, News, Now, Out, ReadPoint, Said};
use madad_core::names::NameList;
use madad_record::input::{Away, Command, FactNews, FromDeal};
use madad_record::record::{
    Agreed, AgreedItem, AgreedState, CallState, Checks, Fact, Line, Proof, Shown, Side, State,
    Topic,
};
use serde::Deserialize;
use serde_json::value::RawValue;
use serde_json::{Value, json};
use tokio::task::JoinHandle;
use tokio::time::Instant;

use self::own::{Own, Trust, short, vetted};
use self::save::{Agreement, Order, Saver};
use super::limits::{Hold, Meter};
use super::lines;
use super::marks::{overlap, units};
use crate::checks::run::{News as Found, Point};
use crate::internal::InternalApi;
use crate::time::wall;

pub use self::save::PATH;

/// What was said for a point comes at the latest with the answer of a model to its line. Then the line is not needed.
const KEPT_MS: u64 = 120_000;
/// An ear has answered long before that.
const LISTENS: Duration = Duration::from_secs(120);
/// After a read back ends, what they say next may still belong to their yes.
const FOLLOWS_MS: u64 = 60_000;
/// A call of three hours has a few hundred of them. Above this the agreement of the record ends.
const MOST_LINES: usize = 2_000;
/// A command may come twice.
const MOST_COMMANDS: usize = 64;
/// More points than this are no card. The server takes no more.
const MOST_POINTS: usize = 12;
/// A line takes about this many times the bytes of its message: it is here twice, and what the ears heard of it once more.
const LINE_COST: usize = 3;
/// No call is longer than a week. An app that says so changes nothing by it.
const LAST_MS: u64 = 7 * 24 * 60 * 60 * 1_000;

/// What the sentence for our user is made from.
#[allow(
    dead_code,
    reason = "the part that writes the sentence to read aloud takes it"
)]
pub(super) enum ToRead {
    /// These points, frozen. The others have no clear value and stay out.
    Points(Vec<ReadPoint>, Vec<String>),
    /// No point has a clear value that is still open.
    Nothing(Vec<String>),
    /// Our user has to say first whose call this is.
    WhoseCall,
}

/// Something for the app: the part of the result it comes in, and what is in it.
enum Word {
    Deal(Value),
    Card(Value),
    Gone(Value),
}

/// Whose sound an ear listens to, from where to where.
type Place = (Side, u64, u64);

/// A line, for as long as somebody may ask for it.
#[derive(Default)]
struct Row {
    /// As the app has it now, and its bytes.
    line: Option<Line>,
    held: Option<Hold>,
    /// Where our ears listened for it.
    place: Option<Place>,
    /// When they began to, on our own clock. The app's may be wrong.
    listened: Option<Instant>,
    /// They listened at two places. Nobody can say any more which of it is this line.
    is_moved: bool,
    own: Option<Own>,
    /// The rules have it: every change goes there too.
    given: bool,
    /// What the checks found in it, one for each topic.
    said: Vec<OfTopic>,
    /// An agreement by hand stands on it as it was then, from the time when no second ear could hear.
    by_hand: Option<Line>,
    /// Where the recording was when something was new about it.
    at_ms: u64,
}

/// What a side said for a topic.
struct OfTopic {
    said: Said,
    /// The rules do not have it as long as these words are in doubt.
    waits: Option<Proof>,
}

/// How it went, for the log.
#[derive(Debug, Default)]
struct Counts {
    read_backs: u32,
    /// How often both had said yes, and how often of these our user said it for them.
    agreed: u32,
    by_hand: u32,
    /// Messages that hold a line or a state nobody could read.
    unread: u32,
}

/// The agreement of one call.
pub(super) struct CallAgreed {
    call: String,
    server: Option<Arc<InternalApi>>,
    saver: Option<Saver>,
    /// What the call holds. Its lines here count with it.
    meter: Arc<Meter>,
    /// The ticket allows it.
    allowed: bool,
    /// The green card is switched off for this person.
    card_is_off: bool,
    /// This person has the green card only as one of our trial.
    card_is_tried: bool,
    /// A second ear can hear now.
    hears: bool,
    /// The newest `call.state`.
    state: Option<CallState>,
    /// The file that is open, and the number of that choice.
    file: Option<(String, u64)>,
    /// The furthest place of the recording that is known. It never goes back: a yes from before cannot be one for later.
    ms: u64,
    /// The last time of day that was given out. Each one is later than the one before.
    said_at: i64,
    /// The one of the step that runs now.
    step_at: String,
    deals: Deals,
    rows: HashMap<String, Row>,
    /// When old lines are looked for next.
    tidy_ms: u64,
    /// From here on every line is followed, up to there: a read back runs, or has just ended.
    follows: Option<(u64, Option<u64>)>,
    commands: VecDeque<String>,
    /// The points of the newest `agreed.changed`, until their file is open here.
    known: Option<Known>,
    /// What both sides agreed on in this call before this relay was there: which one the app has of each topic.
    before: Vec<KnownPoint>,
    /// The deal by the rules, and the open green card. What is agreed, on the screen and at the server, comes only from here.
    deal: Option<FromDeal>,
    /// The same as the app got it last, with the quotes that its keeper takes ([`Self::for_app`]).
    told: Option<Value>,
    card: Option<(String, Value)>,
    /// The checks have not heard of the newest deal.
    is_new: bool,
    /// What was given to be saved last, and what before that.
    wanted: [Vec<Value>; 2],
    /// When both had said yes to each of these two.
    yes_of: [Option<String>; 2],
    say: VecDeque<Word>,
    to_read: Option<ToRead>,
    counts: Counts,
}

/// Numbers only.
impl fmt::Debug for CallAgreed {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("CallAgreed")
            .field("counts", &self.counts)
            .field("lines", &self.rows.len())
            .finish_non_exhaustive()
    }
}

#[derive(Deserialize)]
struct Envelope<'m> {
    #[serde(rename = "type", borrow)]
    kind: Cow<'m, str>,
    #[serde(rename = "do", borrow, default)]
    job: Option<Cow<'m, str>>,
    #[serde(borrow, default)]
    data: Option<&'m RawValue>,
}

#[derive(Deserialize)]
struct WithLine {
    line: Line,
}

/// What a second ear made of a line, as it goes to the app.
#[derive(Deserialize)]
struct Answered {
    shown: Shown,
    facts: Vec<Fact>,
}

#[derive(Deserialize)]
struct Gone {
    line_id: String,
}

/// All that is read of `agreed.changed`: never a value, a state or a yes.
#[derive(Deserialize)]
struct Known {
    #[serde(default)]
    file_id: Option<String>,
    items: Vec<KnownPoint>,
}

impl CallAgreed {
    /// `server`: where an agreement is saved. Without it nothing is. `meter`: that of the call.
    pub fn new(call: String, server: Option<Arc<InternalApi>>, meter: Arc<Meter>) -> Self {
        CallAgreed {
            call,
            server,
            saver: None,
            meter,
            allowed: false,
            card_is_off: false,
            card_is_tried: false,
            hears: false,
            state: None,
            file: None,
            ms: 0,
            said_at: 0,
            step_at: String::new(),
            deals: Deals::new(),
            rows: HashMap::new(),
            tidy_ms: KEPT_MS,
            follows: None,
            commands: VecDeque::new(),
            known: None,
            before: Vec::new(),
            deal: None,
            told: None,
            card: None,
            is_new: false,
            wanted: [Vec::new(), Vec::new()],
            yes_of: [None, None],
            say: VecDeque::new(),
            to_read: None,
            counts: Counts::default(),
        }
    }

    // ---- what the call says

    /// Another record begins, with nothing of the one before. What was agreed in that one is saved.
    pub fn begin(&mut self) {
        self.count();
        self.tell_saver(Order::Over);
        self.forget();
        (self.state, self.file) = (None, None);
        (self.ms, self.tidy_ms) = (0, KEPT_MS);
        self.commands.clear();
        self.say.clear();
    }

    /// Whether the newest ticket allows it. Without that there is no agreement, the one the app shows goes, and what has not
    /// left yet is not sent any more.
    pub fn allow(&mut self, allowed: bool) {
        if mem::replace(&mut self.allowed, allowed) != allowed {
            self.start_again();
        }
    }

    /// Whether the green card is switched off for this person. Only the card goes: what both said yes to stays agreed.
    pub fn without_card(&mut self, off: bool) {
        self.card_is_off = off;
        if off && let Some((id, _)) = self.card.take() {
            self.say.retain(|word| !matches!(word, Word::Card(_)));
            let gone = json!({"id": id, "reason": "expired"});
            self.say.push_back(Word::Gone(gone));
        }
    }

    /// Whether the green card says that it is only tried. One that is open stays as it is.
    pub fn try_out_card(&mut self, tried: bool) {
        self.card_is_tried = tried;
    }

    /// Whether a line can be heard by a second ear now.
    pub fn hears(&mut self, hears: bool) {
        if mem::replace(&mut self.hears, hears) == hears {
            return;
        }
        if hears {
            let stands_on = self.stands_on();
            for (id, row) in &mut self.rows {
                row.by_hand = row.line.clone().filter(|_| stands_on.contains(id));
            }
        }
        self.tell_state();
        let given = self.rows.iter().filter(|(_, row)| row.given);
        for id in given.map(|(id, _)| id.clone()).collect::<Vec<_>>() {
            self.give(&id);
        }
    }

    /// Our user says that this is a call with somebody else, or with nobody they know. So nothing was agreed with the person
    /// before, and what is saved there already is taken back. It is told before [`Self::file`], and only then: a file that the
    /// server takes away says nothing about whose call it is.
    pub fn another_is_picked(&mut self) {
        // Points from before this relay are with the server in any case.
        let is_less = !self.before.is_empty();
        let of_old = self.file.as_ref().map(|(_, number)| *number);
        let Some(file_v) = of_old.filter(|_| is_less || !self.wanted[0].is_empty()) else {
            return;
        };
        // What still waits is not with the server: then it is told nothing.
        let nothing = Agreement {
            file_v,
            langs: self.langs(),
            at: self.time(),
            yes_at: None,
            items: Vec::new(),
            keeps: Vec::new(),
            is_less,
            is_news: false,
        };
        self.tell_saver(Order::Now(nothing));
    }

    /// Every step of [`super::file::CallFile::steps`]: whose file is open now, and the number of that choice.
    pub fn file(&mut self, file: Option<(&str, u64)>) {
        if self.file.is_some() {
            self.tell_saver(Order::OtherFile);
            self.wanted = [Vec::new(), Vec::new()];
        }
        // The rules forget what was said for another file, and nothing that waits may come into the new one.
        let is_other = |(old, _): &(String, u64)| file.is_none_or(|(id, _)| id != old);
        if self.file.as_ref().is_some_and(is_other) {
            self.rows.values_mut().for_each(|row| row.said.clear());
        }
        self.file = file.map(|(id, number)| (id.to_owned(), number));
        self.before.clear();
        self.tell_state();
        self.goes_on();
    }

    /// The deal of the app is about the file that is open: it is counted on from there.
    fn goes_on(&mut self) {
        let Some((file, _)) = &self.file else { return };
        let is_of_it = |known: &mut Known| known.file_id.as_ref() == Some(file);
        if let Some(Known { items, .. }) = self.known.take_if(is_of_it) {
            self.step(|deals, now| deals.goes_on(now, items));
        }
    }

    /// The points that the pack of the open file has.
    pub fn points(&mut self, points: Vec<Point>) {
        if !self.allowed {
            return;
        }
        let of_file = |Point { topic, deal }| FilePoint {
            topic,
            // The pack does not count them. What is agreed in this call is one more.
            version: u32::from(deal.is_some()),
            deal,
            offer: None,
        };
        let points: Vec<FilePoint> = points.into_iter().map(of_file).collect();
        let pick = self.deals.pick();
        self.step(|deals, now| deals.file(now, pick, points));
    }

    /// What the checks found out about the lines: which side said what for which point.
    pub fn news(&mut self, news: Vec<Found>) {
        if !self.allowed || news.is_empty() {
            return;
        }
        let mut known = Vec::new();
        for one in news {
            let said = match one {
                Found::Said(said) => said,
                Found::Unsaid(line_id) => {
                    if let Some(row) = self.rows.get_mut(&line_id) {
                        row.said.clear();
                    }
                    known.push(News::Unsaid(line_id));
                    continue;
                }
            };
            // Its line first. Of a line that is not here any more nobody can say what was heard.
            match self.rows.get(&said.line_id) {
                Some(row) if row.given => {}
                Some(_) => self.give(&said.line_id),
                None => continue,
            }
            let said = Said {
                line_id: said.line_id,
                fact_id: said.fact_id,
                side: said.side,
                speaker: said.speaker,
                topic: said.topic,
                value: said.value,
                asked: said.asked,
            };
            let Some(row) = self.rows.get_mut(&said.line_id) else { continue };
            if let Some(known) = row.said.iter_mut().find(|known| known.said.topic.id == said.topic.id) {
                known.said = said.clone();
                if known.waits.is_some() {
                    continue;
                }
            } else {
                row.said.push(OfTopic { said: said.clone(), waits: None });
            }
            known.push(News::Said(said));
        }
        let pick = self.deals.pick();
        self.step(|deals, now| deals.said(now, pick, known));
    }

    /// A message of the app, word for word, sent at `at_ms` of the recording.
    pub fn message(&mut self, message: &[u8], at_ms: u64) {
        let Ok(Envelope {
            kind,
            job,
            data: Some(data),
        }) = serde_json::from_slice(message)
        else {
            return;
        };
        self.ms = self.ms.max(at_ms.min(LAST_MS));
        let data = data.get();
        if kind == "call.state" {
            match serde_json::from_str(data) {
                Ok(state) => {
                    self.state = Some(state);
                    self.tell_state();
                }
                Err(_) => self.counts.unread += 1,
            }
            return;
        }
        if !self.allowed {
            return;
        }
        let is_read = match &*kind {
            // Somebody still speaks. That matters only while a yes is waited for.
            "line.words" if self.follows.is_none() => true,
            "line.gone" => serde_json::from_str(data)
                .map(|Gone { line_id }| self.line_gone(&line_id))
                .is_ok(),
            "job" if job.as_deref() == Some("command") => serde_json::from_str(data)
                .map(|command| self.command(&command))
                .is_ok(),
            // This part's own word that comes back, or that of another relay.
            "agreed.changed" => serde_json::from_str(data)
                .map(|known| {
                    self.known = Some(known);
                    self.goes_on();
                })
                .is_ok(),
            kind if kind.starts_with("line.") || kind.starts_with("fact.") => {
                serde_json::from_str(data)
                    .map(|WithLine { line }| self.line(&line, data.len()))
                    .is_ok()
            }
            _ => true,
        };
        self.counts.unread += u32::from(!is_read);
    }

    /// An ear listens to this line now, at this place. What it hears was said there, also when the app moves the line
    /// meanwhile: a yes from before the reading is not one for after it.
    pub fn listens(&mut self, line: &lines::Line) {
        if !self.allowed {
            return;
        }
        let side = match line.side {
            madad_sound::Side::Me => Side::Me,
            madad_sound::Side::Them => Side::Them,
        };
        let place = (side, line.start_ms, line.end_ms);
        let row = self.rows.entry(line.id.clone()).or_default();
        (row.at_ms, row.listened) = (self.ms, Some(Instant::now()));
        if *row.place.get_or_insert(place) != place {
            (row.is_moved, row.own) = (true, None);
            if row.given {
                self.give(&line.id);
            }
        }
        self.tidy();
    }

    /// A second ear answered for this line: what goes to the app, and what the ear wrote. `names`: those of the call.
    pub fn heard(&mut self, line: &lines::Line, answer: &Value, wrote: &str, names: &NameList) {
        if let Ok(Answered { shown, facts }) = Answered::deserialize(answer) {
            self.own(line, names, |own| own.ear2(wrote, &shown.text, facts));
        }
    }

    /// Somebody listened again to one fact of this line.
    pub fn heard_again(&mut self, line: &lines::Line, news: &Value, names: &NameList) {
        let news = FactNews::deserialize(news);
        if let Ok(FactNews {
            fact, round, words, ..
        }) = news
        {
            self.own(line, names, |own| own.again(fact, round, words.as_deref()));
        }
    }

    // ---- what comes out

    /// The deal, when it is another one since the last time.
    pub fn changed(&mut self) -> Option<&Agreed> {
        mem::take(&mut self.is_new).then_some(())?;
        self.deal.as_ref().map(|deal| &deal.item)
    }

    /// The next thing for the app: `agreed`, `card` or `card_gone`, and what is in it.
    pub fn next_word(&mut self) -> Option<(&'static str, Value)> {
        Some(match self.say.pop_front()? {
            Word::Deal(deal) => ("agreed", deal),
            Word::Card(card) => ("card", card),
            Word::Gone(gone) => ("card_gone", gone),
        })
    }

    /// An app is connected. It may have none of what stands here.
    pub fn say_again(&mut self) {
        let card = self.card.iter().map(|(_, card)| Word::Card(card.clone()));
        let gone = mem::take(&mut self.say)
            .into_iter()
            .filter(|word| matches!(word, Word::Gone(_)));
        let deal = self.told.iter().map(|deal| Word::Deal(deal.clone()));
        self.say = gone.chain(deal).chain(card).collect();
    }

    /// What our user should read aloud now, once.
    #[allow(
        dead_code,
        reason = "the part that writes the sentence to read aloud asks for it"
    )]
    pub fn take_reading(&mut self) -> Option<ToRead> {
        self.to_read.take()
    }

    /// The call is over: what is agreed is sent now. The task that does so may outlive the call.
    pub fn over(&mut self) -> Option<JoinHandle<()>> {
        self.count();
        self.saver.take().map(Saver::end)
    }

    // ---- one step

    /// Everything of this record goes.
    fn forget(&mut self) {
        self.deals = Deals::new();
        self.rows.clear();
        self.follows = None;
        self.known = None;
        self.before.clear();
        (self.deal, self.told, self.card, self.to_read) = (None, None, None, None);
        self.is_new = false;
        self.wanted = [Vec::new(), Vec::new()];
    }

    /// The same, and the app is told that nothing stands any more.
    fn start_again(&mut self) {
        if let Some(saver) = &self.saver {
            saver.stop();
        }
        let (deal, card) = (self.deal.take(), self.card.take());
        self.forget();
        self.say.clear();
        if let Some((id, _)) = card {
            let gone = json!({"id": id, "reason": "expired"});
            self.say.push_back(Word::Gone(gone));
        }
        if deal.is_some_and(|deal| deal.item.state != AgreedState::None) {
            let item = Agreed {
                state: AgreedState::None,
                agreed_at: None,
                file_id: self.file.as_ref().map(|(id, _)| id.clone()),
                items: Vec::new(),
            };
            let deal = FromDeal {
                made_from: Vec::new(),
                item,
                keeps: Vec::new(),
            };
            self.changed_to(Changed {
                deal,
                made_here: Vec::new(),
                before: Vec::new(),
            });
        }
        self.tell_state();
    }

    /// The newest `call.state`, with the file that is open in place of the one that was picked, and with the ears as they are.
    fn tell_state(&mut self) {
        let Some(mut state) = self.state.clone().filter(|_| self.allowed) else {
            return;
        };
        state.file_id = self.file.as_ref().map(|(id, _)| id.clone());
        if !self.hears {
            state.checks = Checks::Paused;
        }
        self.step(|deals, now| deals.state(now, &state));
    }

    /// `bytes`: how long its message is.
    fn line(&mut self, line: &Line, bytes: usize) {
        let row = self.rows.entry(line.id.clone()).or_default();
        if row.line.as_ref().is_some_and(|known| known.rev > line.rev) {
            return;
        }
        // It may be the one that takes the yes back. So the agreement does not go on without it.
        let Ok(held) = Hold::of(&self.meter, bytes.saturating_mul(LINE_COST)) else {
            return self.too_much();
        };
        (row.line, row.held, row.at_ms) = (Some(short(line)), Some(held), self.ms);
        let is_given = row.given;
        let is_followed = self
            .follows
            .is_some_and(|(from, to)| (from..=to.unwrap_or(u64::MAX)).contains(&line.start_ms));
        // Before the rules read it: nobody says yes to an offer that is in doubt now.
        self.hold_offers();
        if is_given || is_followed {
            self.give(&line.id);
        }
        self.free_offers(&line.id);
        self.tell_quotes(&line.id);
        self.tidy();
    }

    fn line_gone(&mut self, line_id: &str) {
        if self.rows.remove(line_id).is_some_and(|row| row.given) {
            self.step(|deals, now| deals.line_gone(now, line_id));
            self.free_offers(line_id);
        }
    }

    /// The relay's own word about a line. It comes before the app has made anything of it.
    fn own(&mut self, line: &lines::Line, names: &NameList, tells: impl FnOnce(&mut Own)) {
        if !self.allowed {
            return;
        }
        // Without a place nobody knows what was listened to.
        let known = self.rows.get_mut(&line.id).filter(|row| !row.is_moved);
        let Some((row, place)) = known.and_then(|row| row.place.map(|place| (row, place))) else {
            return;
        };
        let words = (line.heard.as_str(), line.lang.as_deref());
        let own = row.own.get_or_insert_with(|| Own::new(place, words, names));
        tells(own);
        // The sound of it was here, so the recording was there.
        self.ms = self.ms.max(own.end_ms().min(LAST_MS));
        row.at_ms = self.ms;
        if row.given {
            self.give(&line.id);
        }
    }

    /// The rules get the line, as far as our own ears stand for it.
    fn give(&mut self, line_id: &str) {
        let Some(row) = self.rows.get_mut(line_id) else {
            return;
        };
        let Some(line) = &row.line else { return };
        // Only as it was when our user said yes for them. In other words it is a line like any other.
        let is_as_then =
            |then: &Line| then.shown.text == line.shown.text && then.facts == line.facts;
        row.by_hand = row.by_hand.take().filter(is_as_then);
        let trust = if self.hears && row.by_hand.is_none() {
            Trust::Ears
        } else {
            Trust::App
        };
        let line = vetted(line, row.own.as_ref(), trust);
        row.given = true;
        self.step(|deals, now| deals.line(now, &line));
    }

    /// Lines that nobody asked for go after a while.
    fn tidy(&mut self) {
        if self.rows.len() > MOST_LINES {
            self.too_much();
        }
        if self.ms < self.tidy_ms {
            return;
        }
        self.tidy_ms = self.ms + KEPT_MS / 4;
        // The place where an ear listens stays for as long as an answer can come: another one must not take it over.
        let is_heard = |row: &Row| row.listened.is_some_and(|at| at.elapsed() < LISTENS);
        self.rows
            .retain(|_, row| row.given || row.at_ms + KEPT_MS > self.ms || is_heard(row));
    }

    /// The agreement of this record ends. The call goes on, and what the server has stays there: both said yes to it, and the
    /// proof says when.
    fn too_much(&mut self) {
        tracing::warn!(event = "agreement_too_long", call = %self.call, lines = self.rows.len());
        self.allowed = false;
        self.start_again();
    }

    fn command(&mut self, command: &Command) {
        let id = &command.command_id;
        if !command.command.starts_with("agreed.") || self.commands.contains(id) {
            return;
        }
        self.commands.push_back(id.clone());
        if self.commands.len() > MOST_COMMANDS {
            self.commands.pop_front();
        }
        match command.command.as_str() {
            "agreed.read_back" => {
                self.follows = Some((self.ms, None));
                self.step(|deals, now| deals.read_back(now));
            }
            "agreed.i_said_it" => self.step(Deals::i_said_it),
            "agreed.they_said_yes" => {
                let before = self.counts.agreed;
                self.step(Deals::they_said_yes);
                self.counts.by_hand += u32::from(self.counts.agreed > before);
            }
            "agreed.stop" => self.step(Deals::stop),
            "agreed.remove" => {
                if let Some(item) = command.data.get("item_id").and_then(Value::as_str) {
                    self.step(|deals, now| deals.remove(now, item));
                }
            }
            _ => {}
        }
        self.follow_no_longer();
    }

    /// One step of the rules, at this place of the recording and this time of day.
    fn step(&mut self, step: impl FnOnce(&mut Deals, Now) -> Vec<Out>) {
        self.step_at = self.time();
        let now = Now {
            ms: self.ms,
            wall: &self.step_at,
        };
        let out = step(&mut self.deals, now);
        for out in out {
            match out {
                Out::Changed(changed) => self.changed_to(changed),
                Out::Card(mut card) => {
                    self.counts.agreed += 1;
                    if self.card_is_off {
                        continue;
                    }
                    card.item.trial = self.card_is_tried;
                    let id = card.item.id.clone();
                    let card = json!(card);
                    self.say.push_back(Word::Card(card.clone()));
                    self.card = Some((id, card));
                }
                Out::Gone(Away { id, reason }) => {
                    // The app has none while it is switched off.
                    if self.card.take().is_none() {
                        continue;
                    }
                    self.say.retain(|word| !matches!(word, Word::Card(_)));
                    let gone = json!({"id": id, "reason": reason});
                    self.say.push_back(Word::Gone(gone));
                }
                Out::ReadBack { points, left_out } => {
                    self.counts.read_backs += 1;
                    self.to_read = Some(ToRead::Points(points, left_out));
                }
                Out::NothingToRead { left_out } => {
                    self.to_read = Some(ToRead::Nothing(left_out));
                }
                Out::WhoseCall => self.to_read = Some(ToRead::WhoseCall),
            }
        }
        self.follow_no_longer();
        self.hold_offers();
    }

    /// The relay's own clock, in the time zone of the call. Each time is later than the one before: a saved agreement is
    /// known by it.
    fn time(&mut self) -> String {
        let now = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map_or(0, |since| i64::try_from(since.as_millis()).unwrap_or(0));
        self.said_at = now.max(self.said_at + 1);
        let of_call = self.state.as_ref().map_or("", |state| state.wall.as_str());
        wall(self.said_at, of_call)
    }

    /// A read back that has ended is followed a little longer.
    fn follow_no_longer(&mut self) {
        let state = self.deal.as_ref().map(|deal| deal.item.state);
        let runs = matches!(
            state,
            Some(AgreedState::ReadingBack | AgreedState::WaitingThem)
        );
        match &mut self.follows {
            Some((_, to)) if runs => *to = None,
            Some((_, to @ None)) => *to = Some(self.ms + FOLLOWS_MS),
            Some((_, Some(to))) if *to < self.ms => self.follows = None,
            _ => {}
        }
    }

    fn changed_to(&mut self, changed: Changed) {
        let Changed {
            deal,
            made_here,
            before,
        } = changed;
        let told = json!(self.for_app(&deal));
        self.tell_deal(told);
        self.save(&deal.item, &made_here, before);
        (self.deal, self.is_new) = (Some(deal), true);
        // What no agreement stands on any more has to be heard again.
        if self.rows.values().any(|row| row.by_hand.is_some()) {
            let stands_on = self.stands_on();
            for (id, row) in &mut self.rows {
                row.by_hand = row.by_hand.take().filter(|_| stands_on.contains(id));
            }
        }
    }

    fn tell_deal(&mut self, deal: Value) {
        // Only the newest one is of use to anybody.
        self.say.retain(|word| !matches!(word, Word::Deal(_)));
        self.say.push_back(Word::Deal(deal.clone()));
        self.told = Some(deal);
    }

    // ---- a word in doubt

    /// The rules do not count an offer with a word in doubt in its sentence: nobody reads it back or says yes to it, and it is not
    /// on the screen. What else stands in the line stays, and so does everything that is agreed: that is for the rules alone to say.
    fn hold_offers(&mut self) {
        let Some(deal) = &self.deal else { return };
        let items = &deal.item.items;
        let mut lines: Vec<String> = Vec::new();
        for item in items {
            let Some(offer) = &item.offer else { continue };
            let Some(in_doubt) = offer.proof.first().filter(|proof| self.is_in_doubt(proof)).cloned() else { continue };
            // With what our user read back of it.
            for line_id in offer.proof.iter().filter_map(line_of) {
                let Some(row) = self.rows.get_mut(line_id) else { continue };
                let is_of_other = |said: &Said| said.topic.id != item.topic.id && items.iter().any(|other| other.topic.id == said.topic.id);
                for one in row.said.iter_mut().filter(|one| !is_of_other(&one.said)) {
                    one.waits.get_or_insert_with(|| in_doubt.clone());
                }
                lines.push(line_id.to_owned());
            }
        }
        if lines.is_empty() {
            return;
        }
        let mut news = Vec::new();
        for line_id in lines {
            let stays = self.rows.get(&line_id).into_iter().flat_map(|row| &row.said);
            let stays: Vec<News> = stays.filter(|one| one.waits.is_none()).map(|one| News::Said(one.said.clone())).collect();
            news.push(News::Unsaid(line_id));
            news.extend(stays);
        }
        let pick = self.deals.pick();
        self.step(|deals, now| deals.said(now, pick, news));
    }

    /// Something is new about this line. What waited for a word of it is an offer again when nothing of it is in doubt any more.
    fn free_offers(&mut self, line_id: &str) {
        let line = self.rows.get(line_id).and_then(|row| row.line.as_ref());
        let is_settled = |words: &Proof| {
            line_of(words) == Some(line_id)
                && line.is_none_or(|line| match place_of(words, line) {
                    Some(place) => !has_doubt(line, place),
                    // It says something else now.
                    None => line.facts.iter().all(|fact| fact.state == State::Clear),
                })
        };
        let is_free = |one: &OfTopic| one.waits.as_ref().is_some_and(is_settled);
        let free: Vec<String> = self.rows.iter().filter(|(_, row)| row.said.iter().any(is_free)).map(|(id, _)| id.clone()).collect();
        let mut news = Vec::new();
        for id in free {
            for one in self.rows.get_mut(&id).into_iter().flat_map(|row| &mut row.said) {
                if one.waits.take_if(|words| line_of(words) == Some(line_id)).is_some() {
                    news.push(News::Said(one.said.clone()));
                }
            }
        }
        if !news.is_empty() {
            let pick = self.deals.pick();
            self.step(|deals, now| deals.said(now, pick, news));
        }
    }

    /// Something is new about this line. The app gets the deal again when its quotes from there are longer or shorter now.
    fn tell_quotes(&mut self, line_id: &str) {
        let Some(deal) = self.deal.as_ref().filter(|deal| proofs(&deal.item).any(|proof| line_of(proof) == Some(line_id))) else { return };
        let told = json!(self.for_app(deal));
        if self.told.as_ref() != Some(&told) {
            self.tell_deal(told);
        }
    }

    /// The deal as the app gets it: every point, value and state is that of the rules. All of it goes in one message, and the app's keeper
    /// refuses the whole of it for one quote with a word in doubt. Then a yes that was taken back in the same message would stay on the
    /// screen. So such a quote is shorter until the word is settled: without that word. Where nothing is left, the proof is missing.
    fn for_app(&self, deal: &FromDeal) -> FromDeal {
        let mut deal = deal.clone();
        for item in &mut deal.item.items {
            let of_deal = item.deal.iter_mut().map(|deal| &mut deal.proof);
            for proof in of_deal.chain(item.offer.iter_mut().map(|offer| &mut offer.proof)) {
                proof.retain_mut(|proof| !self.is_in_doubt(proof) || self.shorten(proof));
            }
        }
        let quoted: HashSet<&str> = proofs(&deal.item).filter_map(line_of).collect();
        deal.made_from.retain(|made| quoted.contains(made.line_id.as_str()));
        deal
    }

    /// Leaves the longest part of the quote that has no word in doubt in it, and the one with the fact if there is one. `false`: there is none.
    fn shorten(&self, proof: &mut Proof) -> bool {
        let Some(line) = line_of(proof).and_then(|id| self.rows.get(id)).and_then(|row| row.line.as_ref()) else { return false };
        let Some([from, to]) = place_of(proof, line) else { return false };
        let Proof::ThisCall { fact_id, quote, .. } = &mut *proof else { return false };
        let mut parts: Vec<([usize; 2], String)> = Vec::new();
        let mut at = 0;
        let mut is_open = false;
        for c in line.shown.text.chars() {
            let place = [at, at + c.len_utf16()];
            at = place[1];
            if place[0] < from || place[1] > to || has_doubt(line, place) {
                is_open = false;
                continue;
            }
            if !mem::replace(&mut is_open, true) {
                parts.push((place, String::new()));
            }
            if let Some((all, words)) = parts.last_mut() {
                all[1] = place[1];
                words.push(c);
            }
        }
        let fact = line.facts.iter().find(|fact| Some(&fact.id) == fact_id.as_ref());
        let has_fact = |place: [usize; 2]| fact.is_some_and(|fact| overlap(fact.in_shown, place));
        parts.sort_by_key(|(place, _)| std::cmp::Reverse((has_fact(*place), place[1] - place[0])));
        for (_, words) in parts {
            let words = words.trim_matches(|c: char| c.is_whitespace() || matches!(c, ',' | ';' | '،' | '؛'));
            // The keeper looks for the first place where these words stand.
            let is_clear = |from: usize| !has_doubt(line, [from, from + units(words)]);
            if words.chars().any(char::is_alphanumeric) && line.shown.text.find(words).map(|at| units(&line.shown.text[..at])).is_some_and(is_clear) {
                *quote = words.to_owned();
                return true;
            }
        }
        false
    }

    /// Whether the app's keeper refuses this proof, as the app has its line now: a word of the quote is in doubt, or the line does not
    /// say it any more. A mark that nobody has touched is not in the lines that come here.
    fn is_in_doubt(&self, proof: &Proof) -> bool {
        let line = line_of(proof).and_then(|id| self.rows.get(id)).and_then(|row| row.line.as_ref());
        line.is_some_and(|line| place_of(proof, line).is_none_or(|place| has_doubt(line, place)))
    }

    // ---- what is saved

    /// What is agreed in this call goes to the server when both said yes to all of it. When one of these points does not stand
    /// any more, so does the whole: then the one before it counts again, or nothing.
    ///
    /// `before`: what was agreed in this call and not here. The server has it, and it stays there until our user takes it out.
    /// The server may have an older value: our user can say by hand that they agree while no relay is there, and a corrected
    /// line can end an agreement. It is told which one the app has, also when nothing else is agreed here, and keeps no other.
    fn save(&mut self, deal: &Agreed, made_here: &[String], before: Vec<KnownPoint>) {
        let Some((_, file_v)) = self.file else { return };
        let is_agreed = deal.state == AgreedState::Agreed;
        let is_out = |old: &KnownPoint| {
            let is_new =
                |item: &AgreedItem| item.topic.id == old.topic.id && made_here.contains(&item.id);
            !before.iter().any(|known| known.topic == old.topic)
                && !deal.items.iter().any(is_new)
        };
        let is_less = self.before.iter().any(is_out);
        let is_news = before.iter().any(|known| !self.before.contains(known));
        self.before = before;
        if !is_agreed && !is_less && !is_news && self.wanted[0].is_empty() {
            return;
        }
        let made_here = deal
            .items
            .iter()
            .filter(|item| made_here.contains(&item.id) && item.deal.is_some());
        let points: Vec<Option<Value>> = made_here.map(point).collect();
        let can_be_written = points.len() <= MOST_POINTS && points.iter().all(Option::is_some);
        let points: Vec<Value> = points.into_iter().flatten().collect();
        // Each as it stands now: with the version that the app has.
        let standing = |wanted: &[Value]| -> Option<Vec<Value>> {
            let now = |one: &Value| points.iter().find(|other| is_same(one, other)).cloned();
            let now: Option<Vec<Value>> = wanted.iter().map(now).collect();
            now.filter(|now| !now.is_empty())
        };
        let (items, yes_at) = if is_agreed && can_be_written {
            (points, deal.agreed_at.clone())
        } else {
            if is_agreed {
                tracing::warn!(event = "agreement_not_writable", call = %self.call, points = deal.items.len());
            }
            // Also then no older value stays with the server beside the one that both said yes to now.
            match standing(&self.wanted[0]) {
                Some(_) if !is_less && !is_news => return,
                Some(items) => (items, self.yes_of[0].clone()),
                None => match standing(&self.wanted[1]) {
                    Some(items) => (items, self.yes_of[1].clone()),
                    None => (Vec::new(), None),
                },
            }
        };
        if items == self.wanted[0] && !is_less && !is_news {
            return;
        }
        // The server knows a message by its time, and takes one that it knows for the same once more. So only the first message
        // of a yes has the time of that yes: when a point is taken out after it, that is another one.
        let is_of_now = |at: &String| is_agreed && *at == self.step_at;
        let at = deal.agreed_at.clone().filter(is_of_now);
        let at = at.unwrap_or_else(|| self.time());
        self.wanted = [items.clone(), mem::take(&mut self.wanted[0])];
        self.yes_of = [yes_at.clone(), self.yes_of[0].take()];
        let yes_at = yes_at.filter(|yes| *yes != at);
        self.tell_saver(Order::Now(Agreement {
            file_v,
            langs: self.langs(),
            at,
            yes_at,
            items,
            keeps: self.before.iter().filter_map(kept).collect(),
            is_less,
            is_news,
        }));
    }

    fn tell_saver(&mut self, order: Order) {
        if let (None, Some(server), Order::Now(_)) = (&self.saver, &self.server, &order) {
            self.saver = Some(Saver::new(server.clone(), self.call.clone()));
        }
        if let Some(saver) = &self.saver {
            saver.tell(order);
        }
    }

    /// The languages of the two sides, as far as a card can be written in them.
    fn langs(&self) -> Vec<&'static str> {
        let sides = self
            .state
            .iter()
            .flat_map(|state| [&state.sides.me, &state.sides.them]);
        let mut langs: Vec<&'static str> = Vec::new();
        for side in sides {
            let is_it = |lang: &&str| side.lang.split('-').next() == Some(lang);
            let lang = ["en", "ar", "ur"].into_iter().find(is_it);
            langs.extend(lang.filter(|lang| !langs.contains(lang)));
        }
        if langs.is_empty() {
            langs.push("en");
        }
        langs
    }

    /// The lines that the deals of this call stand on.
    fn stands_on(&self) -> HashSet<String> {
        let items = self.deal.iter().flat_map(|deal| &deal.item.items);
        let proof = items.flat_map(|item| item.deal.iter().flat_map(|deal| &deal.proof));
        proof
            .filter_map(|proof| match proof {
                Proof::ThisCall { line_id, .. } => Some(line_id.clone()),
                _ => None,
            })
            .collect()
    }

    fn count(&mut self) {
        let counts = mem::take(&mut self.counts);
        if counts.read_backs == 0 && counts.unread == 0 {
            return;
        }
        tracing::info!(
            target: "assist_relay::telemetry",
            event = "agreement_ended",
            call = %self.call,
            read_backs = counts.read_backs,
            agreed = counts.agreed,
            by_hand = counts.by_hand,
            unread = counts.unread,
        );
    }
}

/// Every proof of a deal.
fn proofs(deal: &Agreed) -> impl Iterator<Item = &Proof> {
    deal.items.iter().flat_map(|item| {
        let of_deal = item.deal.iter().flat_map(|deal| &deal.proof);
        of_deal.chain(item.offer.iter().flat_map(|offer| &offer.proof))
    })
}

fn line_of(proof: &Proof) -> Option<&str> {
    match proof {
        Proof::ThisCall { line_id, .. } => Some(line_id),
        _ => None,
    }
}

/// Where the words of this proof stand in the line, as the app's keeper looks for them. `None`: it does not say them any more.
fn place_of(proof: &Proof, line: &Line) -> Option<[usize; 2]> {
    let Proof::ThisCall { quote, .. } = proof else { return None };
    let from = units(&line.shown.text[..line.shown.text.find(quote)?]);
    Some([from, from + units(quote)])
}

fn has_doubt(line: &Line, place: [usize; 2]) -> bool {
    line.facts.iter().any(|fact| fact.state != State::Clear && overlap(fact.in_shown, place))
}

/// A point as the server takes it. `None`: its value has no words for a card.
fn point(item: &AgreedItem) -> Option<Value> {
    let deal = item.deal.as_ref()?;
    Some(json!({
        "version": item.version,
        "topic": topic(&item.topic)?,
        "words": words::words(&deal.value)?,
        "deal": deal,
    }))
}

/// What the server keeps of an agreement from before: the topic, and the version and the yes it has to have. Never what it was.
/// `None`: the app does not have it as agreed, or the server cannot take its name.
fn kept(known: &KnownPoint) -> Option<Value> {
    let mut kept = topic(&known.topic)?;
    kept["version"] = json!(known.version);
    kept["yes"] = json!(known.yes.as_ref()?);
    Some(kept)
}

/// A topic as the server takes it, with a name in every language. `None`: a name holds a sign that no card can have. The server
/// would refuse the whole message for it, also one that takes a deal back.
fn topic(topic: &Topic) -> Option<Value> {
    // A point that came up in the call may have its name in one language only.
    let names = &topic.names;
    let any = [&names.en, &names.ar, &names.ur]
        .into_iter()
        .find(|name| !name.trim().is_empty())?;
    let or_any = |name: &String| {
        if name.trim().is_empty() {
            any.clone()
        } else {
            name.clone()
        }
    };
    let names = [&names.en, &names.ar, &names.ur].map(or_any);
    let is_sign =
        |c: char| c.is_control() || matches!(c, '\u{202a}'..='\u{202e}' | '\u{2066}'..='\u{2069}');
    if topic.id.is_empty() || names.iter().any(|name| name.contains(is_sign)) {
        return None;
    }
    let [en, ar, ur] = names;
    Some(json!({"id": topic.id, "names": {"en": en, "ar": ar, "ur": ur}}))
}

/// The same point with the same value. Where it stands may have changed.
fn is_same(one: &Value, other: &Value) -> bool {
    ["/topic/id", "/deal/value"]
        .iter()
        .all(|part| one.pointer(part) == other.pointer(part))
}
