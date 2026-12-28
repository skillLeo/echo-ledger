//! What the checks know at this moment. The rules read it; only `Checks` changes it.

use std::collections::{BTreeMap, HashMap};
use std::ops::Range;

use madad_core::text::tokens;
use madad_days::date::Date;
use madad_record::record::{CallState, Checks, Level, Moment, Worth};

use crate::card::Finding;
use crate::line::Seen;
use crate::look::{Looked, NewTopic, Pointed};
use crate::pack::{Deal, Pack, Topic, TopicWords};
use crate::value;

const DAY_MS: i64 = 86_400_000;
/// So much memory the lines of one call may take: more than five hours of talk.
pub(crate) const ROOM: usize = 20_000_000;

#[derive(Default)]
pub(crate) struct Known {
    call: Option<CallState>,
    /// The `at_ms` of that `call.state`: its `wall` is the time of day at this moment.
    pub wall_at_ms: u64,
    /// When the open file was picked. What ended before it was said about the old one. Later: the end of what is forgotten.
    since_ms: u64,
    pub pack: Option<Pack>,
    /// The topics that came up in this call, with their own ids (`c-1`).
    new_topics: Vec<Topic>,
    new_named: TopicWords,
    /// Those that turned out to be topics of the file: their own id, and the one in the file.
    of_file: BTreeMap<String, String>,
    /// What was agreed in this call, the newest last. For the lines after it, it wins over the pack.
    deals: Vec<CallDeal>,
    /// In the order of speech.
    pub lines: Vec<Seen>,
}

struct CallDeal {
    topic: String,
    /// `None`: it was taken back.
    deal: Option<Deal>,
    /// The start of the newest line at that moment. A line up to here was said before the deal stood.
    after_ms: u64,
}

/// A word of a topic in a line.
pub(crate) struct Named<'a> {
    pub words: Range<usize>,
    pub topic: &'a Topic,
}

impl Known {
    // ---- the call

    /// Whether another file is open now.
    pub fn take_state(&mut self, call: &CallState, at_ms: u64) -> bool {
        let is_other = self.call.as_ref().is_some_and(|old| old.file_id != call.file_id);
        if is_other {
            *self = Known { since_ms: at_ms, ..Known::default() };
        }
        (self.call, self.wall_at_ms) = (Some(call.clone()), at_ms);
        is_other
    }

    pub fn begins_ms(&self) -> u64 {
        self.since_ms
    }

    pub fn not_before(&mut self, at_ms: u64) {
        self.since_ms = self.since_ms.max(at_ms);
    }

    /// Both sides with what is known of their country and time zone, and the time of day (`wall` at `wall_at_ms`).
    pub fn call(&self) -> Option<&CallState> {
        self.call.as_ref()
    }

    pub fn file_id(&self) -> Option<&str> {
        self.call.as_ref()?.file_id.as_deref()
    }

    /// Our user switched the checks off: nothing is asked and nothing is given out.
    pub fn is_off(&self) -> bool {
        self.call.as_ref().is_some_and(|call| call.checks == Checks::Off)
    }

    /// Cards may come now. When not, what is said is remembered all the same.
    pub fn may_speak(&self) -> bool {
        self.call.as_ref().is_some_and(|call| call.checks == Checks::On && call.level != Level::Captions && !matches!(call.state, Moment::After | Moment::Ended))
    }

    // ---- the lines

    pub fn position(&self, line_id: &str) -> Option<usize> {
        self.lines.iter().rposition(|seen| seen.line.id == line_id)
    }

    pub fn line(&self, line_id: &str) -> Option<&Seen> {
        self.lines.get(self.position(line_id)?)
    }

    /// The line with this fact, and the place of the fact in it.
    pub fn fact(&self, fact_id: &str) -> Option<(&Seen, usize)> {
        let seen = self.line(fact_id.rsplit_once('/')?.0)?;
        Some((seen, seen.line.facts.iter().position(|fact| fact.id == fact_id)?))
    }

    /// It was over before the open file was picked, or it is as old as the lines that are forgotten.
    pub fn is_too_old(&self, seen: &Seen) -> bool {
        seen.end_ms() < self.since_ms
    }

    /// Something this line stands on has changed.
    pub fn check_again(&mut self, line_id: &str) {
        if let Some(at) = self.position(line_id) {
            self.lines[at].is_checked = false;
        }
    }

    /// Line `at` says something else for a topic now. Every line behind it with an answer of the first look may mean something
    /// else by it.
    pub fn check_again_after(&mut self, at: usize) {
        for seen in self.lines[at + 1..].iter_mut().filter(|seen| matches!(seen.look, Looked::Answer(_))) {
            seen.is_checked = false;
        }
    }

    /// A card about this fact has left while the first look at its line was still on its way.
    pub fn has_left(&mut self, line_id: &str, fact: Option<&String>) {
        if let Some(seen) = self.lines.iter_mut().find(|seen| seen.line.id == line_id && matches!(seen.look, Looked::Slow)) {
            seen.closed.extend(fact.cloned());
        }
    }

    /// Line `at` is only understood now, and those behind it have had their turn without it: all of them have it again.
    pub fn check_all_after(&mut self, at: usize) {
        self.lines[at + 1..].iter_mut().for_each(|seen| seen.is_checked = false);
    }

    pub fn add(&mut self, seen: Seen) -> usize {
        let order = |seen: &Seen| (seen.line.start_ms, seen.line.n);
        let at = self.lines.iter().rposition(|before| order(before) <= order(&seen)).map_or(0, |before| before + 1);
        self.lines.insert(at, seen);
        at
    }

    /// About the memory of all lines together.
    pub fn bytes(&self) -> usize {
        self.lines.iter().map(Seen::bytes).sum()
    }

    /// The oldest lines go when all together take more than `room`, and some more of them, so that this happens rarely. The
    /// answer: their ids.
    pub fn forget_oldest(&mut self, room: usize) -> Vec<String> {
        let mut held = self.bytes();
        if held <= room {
            return Vec::new();
        }
        let goes = |seen: &&Seen| {
            let is_too_much = held > room / 10 * 9;
            held -= seen.bytes();
            is_too_much
        };
        let count = self.lines.iter().take_while(goes).count();
        let gone: Vec<Seen> = self.lines.drain(..count).collect();
        self.since_ms = gone.iter().map(|seen| seen.end_ms().saturating_add(1)).fold(self.since_ms, u64::max);
        gone.into_iter().map(|seen| seen.line.id).collect()
    }

    // ---- the topics

    /// The pack of the open file. What came up in this call before it was there may be a topic of the file: then it is that one,
    /// also in what was agreed and in the answers of the first look.
    pub fn take_pack(&mut self, pack: Pack) {
        self.pack = Some(pack);
        self.new_named = TopicWords::default();
        for topic in std::mem::take(&mut self.new_topics) {
            let Some((lang, name)) = topic.names_as_written.first_key_value() else { continue };
            if let Some(known) = self.topic_called(name, lang) {
                self.of_file.insert(topic.id, known);
            } else {
                self.new_named.put(name, self.new_topics.len());
                self.new_topics.push(topic);
            }
        }
        for deal in &mut self.deals {
            if let Some(known) = self.of_file.get(&deal.topic) {
                deal.topic.clone_from(known);
            }
        }
        for seen in &mut self.lines {
            if let Looked::Answer(answer) = &mut seen.look {
                answer.rename(&self.of_file);
            }
        }
    }

    /// The id of the topic with this name.
    fn topic_called(&self, name: &str, lang: &str) -> Option<String> {
        let words = tokens(name, lang);
        self.find(&words, lang).into_iter().find(|named| named.words == (0..words.len())).map(|named| named.topic.id.clone())
    }

    pub fn topics_of_file(&self) -> &[Topic] {
        self.pack.as_ref().map(|pack| pack.topics.as_slice()).unwrap_or_default()
    }

    /// Those that came up in this call.
    pub fn topics_of_call(&self) -> &[Topic] {
        &self.new_topics
    }

    pub fn topics(&self) -> impl Iterator<Item = &Topic> {
        self.topics_of_file().iter().chain(self.topics_of_call())
    }

    pub fn topic(&self, id: &str) -> Option<&Topic> {
        self.topics().find(|topic| topic.id == id)
    }

    /// The topics with a word in this line. A word that somebody doubts does not count, and a longer name hides the shorter one in
    /// it: "website care" is not the website.
    pub fn named<'a>(&'a self, seen: &Seen) -> Vec<Named<'a>> {
        let mut found = self.find(&seen.words, seen.lang);
        found.retain(|named| seen.is_sure(&named.words));
        let is_hidden = |one: &Named| {
            let holds = |other: &Named| other.words.start <= one.words.start && one.words.end <= other.words.end && other.words.len() > one.words.len();
            found.iter().any(|other| other.topic.id != one.topic.id && holds(other))
        };
        let hidden: Vec<bool> = found.iter().map(is_hidden).collect();
        found.into_iter().zip(hidden).filter(|(_, is_hidden)| !is_hidden).map(|(named, _)| named).collect()
    }

    fn find<'a>(&'a self, words: &[madad_core::text::Token], lang: &str) -> Vec<Named<'a>> {
        let of = |named: &TopicWords, topics: &'a [Topic]| -> Vec<Named<'a>> {
            named.of(lang).find(words).into_iter().filter_map(|(words, topic)| Some(Named { words, topic: topics.get(topic)? })).collect()
        };
        let mut found = self.pack.as_ref().map(|pack| of(&pack.named, &pack.topics)).unwrap_or_default();
        found.extend(of(&self.new_named, &self.new_topics));
        found
    }

    /// The words of line `at` are settled: the topics its first look calls new are topics of this call from now on. `count` goes
    /// up by one for each.
    pub fn take_topics(&mut self, at: usize, count: &mut u32) {
        let (lang, start_ms) = (self.lines[at].lang, self.lines[at].line.start_ms);
        match std::mem::replace(&mut self.lines[at].look, Looked::NotAsked) {
            Looked::Fits(fitting) => {
                let answer = fitting.with_ids(|topic| self.take_topic(topic, lang, start_ms, count));
                self.lines[at].look = Looked::Answer(Box::new(answer));
            }
            look => self.lines[at].look = look,
        }
    }

    /// Its id. One with the name of a known topic is that topic, one whose name cannot be trusted is none.
    fn take_topic(&mut self, new: &NewTopic, lang: &str, start_ms: u64, count: &mut u32) -> Option<String> {
        let name = new.name.as_deref()?;
        if let Some(known) = self.topic_called(name, lang) {
            return Some(known);
        }
        *count += 1;
        let id = format!("c-{count}");
        self.new_named.put(name, self.new_topics.len());
        self.new_topics.push(Topic::new(id.clone(), new.kind, name, lang, start_ms));
        Some(id)
    }

    /// The deal of this call as it stands now: every topic both sides said yes to. The answer: the topics with another deal than
    /// before.
    pub fn take_deals(&mut self, mut deals: Vec<(String, Deal)>) -> Vec<String> {
        for (topic, _) in &mut deals {
            if let Some(known) = self.of_file.get(topic) {
                topic.clone_from(known);
            }
        }
        let after_ms = self.lines.last().map_or(0, |seen| seen.line.start_ms);
        let mut topics: Vec<String> = deals.iter().map(|(topic, _)| topic.clone()).chain(self.deals.iter().map(|known| known.topic.clone())).collect();
        topics.sort_unstable();
        topics.dedup();
        topics.retain(|id| {
            let deal = deals.iter().find(|(topic, _)| topic == id).map(|(_, deal)| deal);
            let before = self.topic(id).and_then(|topic| self.deal(topic, self.lines.len()));
            let is_other = deal.map(|deal| &deal.value) != before.map(|deal| &deal.value);
            if is_other {
                self.deals.push(CallDeal { topic: id.clone(), deal: deal.cloned(), after_ms });
            }
            is_other && deal.is_some()
        });
        topics
    }

    /// What both sides had said yes to when line `at` was spoken: in this call, otherwise in the file.
    pub fn deal<'a>(&'a self, topic: &'a Topic, at: usize) -> Option<&'a Deal> {
        let start_ms = self.lines.get(at).map_or(u64::MAX, |seen| seen.line.start_ms);
        let of_call = self.deals.iter().rev().find(|known| known.topic == topic.id && known.after_ms < start_ms);
        of_call.and_then(|known| known.deal.as_ref()).or(topic.deal.as_ref())
    }

    /// The topics that something was agreed about in this call or taken back, each time with the start of the newest line at that moment.
    pub fn agreed_here(&self) -> impl Iterator<Item = (&Topic, u64)> {
        self.deals.iter().filter_map(|known| Some((self.topic(&known.topic)?, known.after_ms)))
    }

    /// The newest line at that moment of the call.
    pub fn newest_at(&self, ms: u64) -> Option<usize> {
        self.lines.partition_point(|seen| seen.line.start_ms <= ms).checked_sub(1)
    }

    /// Both sides have said yes to this value since line `at`: it is the newest deal of a topic of this card.
    pub fn came_true(&self, at: usize, finding: &Finding, value: &Worth) -> bool {
        let start_ms = self.lines[at].line.start_ms;
        let newest = |topic: &str| self.deals.iter().rev().find(|known| known.topic == topic);
        let is_it = |known: &CallDeal| known.after_ms >= start_ms && known.deal.as_ref().is_some_and(|deal| value::same(&self.in_code(&deal.value), &self.in_code(value)));
        self.deals.iter().filter(|known| finding.is_about(&known.topic)).any(|known| newest(&known.topic).is_some_and(is_it))
    }

    /// The newest number somebody named for a topic before line `at`.
    pub fn said_before(&self, topic: &Topic, at: usize) -> Option<&Worth> {
        self.lines[..at].iter().rev().flat_map(|seen| seen.said.iter().rev()).find(|said| said.topic.id == topic.id && said.value.kind != "text").map(|said| &said.value)
    }

    /// The same for all topics at once, by their ids.
    pub fn all_said_before(&self, at: usize) -> HashMap<&str, &Worth> {
        self.lines[..at].iter().flat_map(|seen| &seen.said).filter(|said| said.value.kind != "text").map(|said| (said.topic.id.as_str(), &said.value)).collect()
    }

    /// The value of a topic as it stands before line `at`: the deal, what was said in this call, or what the file heard last.
    pub fn value_now<'a>(&'a self, topic: &'a Topic, at: usize) -> Option<&'a Worth> {
        self.deal(topic, at).map(|deal| &deal.value).or_else(|| self.said_before(topic, at)).or(topic.last.as_ref())
    }

    /// The code of a money word in this file: "riyal" is SAR in one and QAR in another. Every other unit stays as it is.
    pub fn money<'a>(&'a self, unit: &'a str) -> &'a str {
        self.pack.as_ref().and_then(|pack| pack.money.get(unit)).map_or(unit, String::as_str)
    }

    /// The value with the code of its money in this file.
    pub fn in_code(&self, worth: &Worth) -> Worth {
        Worth { unit: worth.unit.as_deref().map(|unit| self.money(unit).to_string()), ..worth.clone() }
    }

    /// The day at that moment where our user is.
    pub fn today(&self, at_ms: u64) -> Option<Date> {
        let wall = &self.call.as_ref()?.wall;
        let mut time = wall.get(11..19)?.split(':').map(str::parse::<i64>);
        let mut next = || time.next()?.ok();
        let of_day = (next()? * 60 + next()?) * 60 + next()?;
        // No call lasts longer than a day.
        let later = (i64::try_from(at_ms).ok()? - i64::try_from(self.wall_at_ms).ok()?).clamp(-DAY_MS, DAY_MS);
        Some(Date::parse(wall.get(..10)?)?.plus(i32::try_from((of_day * 1_000 + later).div_euclid(DAY_MS)).ok()?))
    }

    /// The topics one number pays for, with those inside them.
    pub fn covered<'a>(&'a self, pointed: &'a Pointed) -> Vec<&'a Topic> {
        let own = pointed.topic.iter().filter_map(|id| self.topic(id)).flat_map(|topic| &topic.holds);
        let covers = pointed.covers.iter().flat_map(|id| {
            let holds = self.topic(id).map(|topic| topic.holds.as_slice()).unwrap_or_default();
            if holds.is_empty() { std::slice::from_ref(id) } else { holds }
        });
        let mut topics: Vec<&Topic> = Vec::new();
        for id in own.chain(covers) {
            if let Some(topic) = self.topic(id)
                && topics.iter().all(|known| known.id != topic.id)
            {
                topics.push(topic);
            }
        }
        topics
    }
}
