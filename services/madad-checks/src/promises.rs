//! Check 5: a promise that was not kept. Its last day is over and it comes up again, or it gets a later day.
//!
//! The card says that somebody did not keep their word, so every doubt keeps it away. That a promise was kept can be said in
//! many ways and by both sides; code reads that by itself (`data/promise_words.json`), also in a line no model has seen.

use std::collections::HashSet;
use std::ops::Range;
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::text::tokens;
use madad_days::date::Date;
use madad_days::said::last_moment;
use madad_record::record::{Names, Side};
use serde_json::Value;

use crate::card::{Finding, Proofs, What};
use crate::checks::{Case, Found};
use crate::days::{Places, said_days};
use crate::known::Known;
use crate::line::Seen;
use crate::look::{Act, Answer, Is, Use};
use crate::pack::{self, TopicKind, TopicWords, text};
use crate::words::{self, List, Phrases};

/// "I'll do it next week": what "it" is must have been named in one of so many lines before.
const LINES_BACK: usize = 3;
/// "I have not yet paid": so many words may stand between a "not" and the word it takes back.
const WORDS_BETWEEN: usize = 2;
/// "Pay you for the logo": so many other words may stand among those of a name.
const WORDS_BESIDE: usize = 4;

/// An open promise of the file.
pub(crate) struct Promise {
    pub id: String,
    pub by: Side,
    pub what: Names,
    /// The last day that fits the words, worked out on the day it was said. Without one nobody can say that it is late.
    pub due: Date,
    /// How often it was promised.
    pub times: Option<u32>,
    /// Without one nothing tells when somebody speaks about it.
    pub topic: Option<String>,
    pub proof: Proofs,
    /// Its names as they are written, beside the words of its topic.
    named: TopicWords,
    /// The same names word by word: "I will pay for the logo" is "Logo payment".
    in_parts: Vec<InParts>,
}

/// The words of a name that say what it is about, each with its other forms, and how many they are.
struct InParts {
    words: TopicWords,
    count: usize,
}

impl InParts {
    fn new(name: &str, lang: &str) -> Option<Self> {
        let table = NameWords::of(lang);
        let (mut words, mut count) = (TopicWords::default(), 0);
        for word in tokens(name, lang).into_iter().map(|token| token.word) {
            let bare = word.strip_prefix("ال").unwrap_or(&word);
            if table.small.contains(&word) || table.small.contains(bare) {
                continue;
            }
            words.put(&word, count);
            if lang == "en" {
                words.put(&word.strip_suffix('s').map_or_else(|| format!("{word}s"), str::to_string), count);
            }
            for (_, family) in table.families.iter().filter(|(folded, _)| folded.contains(&word) || folded.contains(bare)) {
                family.iter().for_each(|other| words.put(other, count));
            }
            count += 1;
        }
        (count > 0).then_some(InParts { words, count })
    }

    /// All of them close together in one sentence, in any order.
    fn find(&self, seen: &Seen) -> Option<Range<usize>> {
        let found = self.words.of(seen.lang).find(&seen.words);
        found.iter().find_map(|(first, _)| {
            let sentence = seen.sentence_of(first.start)?.words.end;
            let end = sentence.min(first.start + self.count + WORDS_BESIDE);
            let near: Vec<_> = found.iter().filter(|(at, _)| first.start <= at.start && at.end <= end).collect();
            let last = (0..self.count).map(|part| near.iter().filter(|(_, is)| *is == part).map(|(at, _)| at.end).min()).collect::<Option<Vec<_>>>()?;
            Some(first.start..last.into_iter().max()?).filter(|words| seen.is_sure(words))
        })
    }
}

/// The words that a name is read with, made ready once for each way of writing: a file may hold a hundred promises.
struct NameWords {
    /// "The", "of": they say nothing about what it is.
    small: HashSet<String>,
    /// Words for one thing, folded to compare with and as they are written.
    families: Vec<(HashSet<String>, Vec<String>)>,
}

impl NameWords {
    fn of(lang: &str) -> &'static Self {
        static ALL: OnceLock<[NameWords; 4]> = OnceLock::new();
        let all = ALL.get_or_init(|| {
            WRITINGS.map(|lang| {
                let fold = |text: &String| tokens(text, lang).into_iter().map(|token| token.word).collect::<Vec<_>>().join(" ");
                let family = |words: &Value| (strings(words).iter().map(fold).collect(), strings(words));
                NameWords { small: strings(&table()["small"]).iter().map(fold).collect(), families: pack::list(&table()["families"]).map(family).collect() }
            })
        });
        &all[WRITINGS.iter().position(|known| *known == lang).unwrap_or(0)]
    }
}

/// How a line names a promise.
#[derive(Clone)]
enum Named {
    /// A word of its topic, or its whole name.
    Whole(Range<usize>),
    /// The words of its name, in another order or another form. That may be something else, so it needs more beside it.
    InParts(Range<usize>),
}

impl Named {
    fn words(&self) -> &Range<usize> {
        let (Named::Whole(words) | Named::InParts(words)) = self;
        words
    }
}

impl Promise {
    pub fn read(entry: &Value) -> Option<Self> {
        let (what, as_written) = pack::names(&entry["what"])?;
        let mut named = TopicWords::default();
        as_written.values().for_each(|name| named.put(name, 0));
        Some(Promise {
            id: text(entry, "id")?,
            by: match entry["by"].as_str()? {
                "me" => Side::Me,
                "them" => Side::Them,
                _ => return None,
            },
            what,
            due: Date::parse(entry["due"].as_str()?)?,
            times: entry["times"].as_u64().and_then(|times| times.try_into().ok()),
            topic: text(entry, "topic"),
            proof: pack::proofs(&entry["proof"])?,
            named,
            in_parts: as_written.iter().filter_map(|(lang, name)| InParts::new(name, lang)).collect(),
        })
    }

    /// Where the line names it.
    fn named_in(&self, known: &Known, seen: &Seen) -> Option<Named> {
        let topic = self.topic.as_deref()?;
        let topics = known.named(seen);
        // "The photos on the website": that is not the draft of the website, which was promised.
        let by_topic = topics.iter().find(|named| named.topic.id == topic && self.is_all_there_is_to_its_topic(known)).map(|named| named.words.clone());
        let whole = by_topic.or_else(|| self.named.of(seen.lang).find(&seen.words).into_iter().map(|(at, _)| at).find(|at| seen.is_sure(at)));
        // "The payment for the website, and the logo": the word of another topic in between.
        let is_only_this = |words: &Range<usize>| topics.iter().all(|other| other.topic.id == topic || other.words.end <= words.start || words.end <= other.words.start);
        let in_parts = || self.in_parts.iter().filter_map(|name| name.find(seen)).find(is_only_this);
        whole.map(Named::Whole).or_else(|| in_parts().map(Named::InParts))
    }

    /// Named in this line or just before it.
    fn came_up(&self, known: &Known, at: usize) -> bool {
        known.lines[at.saturating_sub(LINES_BACK)..=at].iter().any(|seen| self.named_in(known, seen).is_some())
    }

    /// "Did you get the photos?" from the one who promised them: he means that he sent them, so a day after that is for something else.
    fn sounded_kept(&self, known: &Known, at: usize) -> bool {
        let is_so = |seen: &Seen| seen.line.side == self.by && self.named_in(known, seen).is_some() && kept(seen) != Kept::No;
        known.lines[at.saturating_sub(LINES_BACK)..at].iter().any(is_so)
    }

    /// People speak of their website for many reasons, but of their "logo payment" only when they mean the promise.
    fn is_all_there_is_to_its_topic(&self, known: &Known) -> bool {
        let topic = self.topic.as_deref().and_then(|id| known.topic(id));
        topic.is_some_and(|topic| matches!(topic.kind, TopicKind::Promise | TopicKind::Payment))
    }

    fn is_pointed_at(&self, answer: &Answer) -> bool {
        answer.facts.iter().any(|pointed| pointed.topic == self.topic)
    }

    /// The one who waits asks for it.
    fn is_asked_for(&self, seen: &Seen, words: &Range<usize>) -> bool {
        seen.line.side != self.by && seen.is_asked(words, seen.answer().is_some_and(|answer| answer.act == Act::Question))
    }

    /// The later day its own side promises in this line, with the fact that names it. `None` as soon as anything about it is
    /// open: two days, "maybe", a "not", a question, or only a part of it.
    fn new_day(&self, case: &Case, answer: &Answer, places: &Places) -> Option<(Date, usize)> {
        let seen = case.seen;
        let is_promised = matches!(answer.act, Act::Promise | Act::Accept) && answer.when == Use::Now;
        if seen.line.side != self.by || !is_promised || seen.holds(List::Maybe) || !self.came_up(case.known, case.at) || self.sounded_kept(case.known, case.at) {
            return None;
        }
        let its: Vec<_> = answer.facts.iter().filter(|pointed| pointed.topic == self.topic).collect();
        if its.iter().any(|pointed| pointed.when != Use::Now || matches!(pointed.is, Is::Part | Is::Change)) {
            return None;
        }
        let days: Vec<usize> = its.iter().map(|pointed| pointed.fact).filter(|fact| says_a_day(seen, *fact)).collect();
        let (first, last) = (*days.first()?, *days.last()?);
        let words = seen.sentence_of(seen.places[first].start)?.words.start..seen.sentence_of(seen.places[last].end.checked_sub(1)?)?.words.end;
        // "No, next week" is a day. "I can't do it next week" is none.
        let clause = clause(seen, &(seen.places[first].start..seen.places[last].end));
        if nots(seen).any(|not| clause.start <= not.start && not.end <= clause.end) || seen.is_asked(&seen.places[last], false) {
            return None;
        }
        let day = last_moment(&said_days(seen, &words, places.of(self.by))?)?;
        (day > self.due).then_some((day, first))
    }
}

/// The kinds that can name a day.
fn says_a_day(seen: &Seen, fact: usize) -> bool {
    matches!(seen.line.facts[fact].kind.as_str(), "date" | "month" | "weekday" | "day" | "event" | "duration")
}

// ---- was it kept?

#[derive(Clone, Copy, PartialEq, Eq)]
enum Word {
    Kept,
    PerhapsKept,
    Ahead,
    Waits,
    Wants,
    Happened,
}

const WRITINGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

fn table() -> &'static Value {
    static TABLE: OnceLock<Value> = OnceLock::new();
    TABLE.get_or_init(|| serde_json::from_str(include_str!("../data/promise_words.json")).unwrap_or_default())
}

pub(crate) fn ready() {
    NameWords::of("en");
    phrases();
}

/// For lines in English, Arabic, Urdu and Urdu in Latin letters. English words count in every language.
fn phrases() -> &'static [Phrases<Word>; 4] {
    static WORDS: OnceLock<[Phrases<Word>; 4]> = OnceLock::new();
    WORDS.get_or_init(|| {
        let table = table();
        WRITINGS.map(|lang| {
            let mut phrases = Phrases::default();
            for (list, word) in [("kept", Word::Kept), ("perhaps_kept", Word::PerhapsKept), ("ahead", Word::Ahead), ("waits", Word::Waits), ("wants", Word::Wants), ("happened", Word::Happened)] {
                for writing in if lang == "en" { vec!["en"] } else { vec!["en", lang] } {
                    strings(&table[list][writing]).iter().for_each(|phrase| phrases.put(phrase, lang, false, word));
                }
            }
            phrases
        })
    })
}

/// Where words of this kind stand. Of two phrases, one inside the other, the longer one counts: "کب ملے گا" is "when will it
/// come", and "کب ملے" alone "when did it come".
fn find(seen: &Seen, word: Word) -> Vec<Range<usize>> {
    let lang = WRITINGS.iter().position(|known| *known == seen.lang).unwrap_or(0);
    let found = phrases()[lang].find(&seen.words);
    let is_inside = |at: &Range<usize>| found.iter().any(|(other, _)| other.start <= at.start && at.end <= other.end && other.len() > at.len());
    found.iter().filter(|(at, is)| *is == word && !is_inside(at)).map(|(at, _)| at.clone()).collect()
}

/// What a line says about any promise it speaks of.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Kept {
    /// Nothing that sounds like it.
    No,
    /// Something in it is over or done. No card, but nobody knows for sure.
    Perhaps,
    Yes,
}

fn kept(seen: &Seen) -> Kept {
    let is_question = seen.answer().is_some_and(|answer| answer.act == Act::Question);
    let ahead = find(seen, Word::Ahead);
    let is_over = |at: &Range<usize>| !is_taken_back(seen, at);
    let is_sure = |at: &Range<usize>| {
        let clause = clause(seen, at);
        !seen.is_asked(at, is_question) && !ahead.iter().any(|word| clause.start <= word.start && word.end <= clause.end)
    };
    let surely: Vec<_> = find(seen, Word::Kept).into_iter().filter(is_over).collect();
    if surely.iter().any(is_sure) {
        return Kept::Yes;
    }
    // "I was going to pay" is no past of the promise.
    let undone = words::find(List::LeftUndone, &seen.words, seen.lang);
    let is_past = |at: &Range<usize>| !is_taken_back(seen, at) && !undone.iter().any(|(word, _)| word.start < at.end && at.start < word.end);
    let past = [List::Past, List::HasDone].into_iter().flat_map(|list| words::find(list, &seen.words, seen.lang)).any(|(at, _)| is_past(&at));
    let perhaps = !surely.is_empty() || find(seen, Word::PerhapsKept).iter().any(is_over) || !find(seen, Word::Happened).is_empty();
    if past || perhaps { Kept::Perhaps } else { Kept::No }
}

/// The words around these without a sign between them.
fn clause(seen: &Seen, at: &Range<usize>) -> Range<usize> {
    let breaks = |word: usize| seen.words[word].gap.contains([',', '،', ';', '؛', '.', '!', '?', '؟', '۔', '…', '\n', ':']);
    let start = (1..=at.start).rev().find(|word| breaks(*word)).unwrap_or(0);
    let end = (at.end..seen.words.len()).find(|word| breaks(*word)).unwrap_or(seen.words.len());
    start..end
}

/// Every "not" and "no" of the line.
fn nots(seen: &Seen) -> impl Iterator<Item = &Range<usize>> {
    let is_not = |fact: &madad_record::record::Fact| fact.kind == "not" || (fact.kind == "yesno" && fact.value.as_ref().is_some_and(|value| value == "no"));
    seen.line.facts.iter().zip(&seen.places).filter(move |(fact, place)| is_not(fact) && !place.is_empty()).map(|(_, place)| place)
}

/// "Not paid", "ما وصلت", "نہیں بھیجی": a "not" close to these words and in the same part of the sentence.
fn is_taken_back(seen: &Seen, at: &Range<usize>) -> bool {
    let clause = clause(seen, at);
    nots(seen).any(|not| {
        let between = if not.end <= at.start { at.start - not.end } else { not.start.saturating_sub(at.end) };
        clause.start <= not.start && not.end <= clause.end && between <= WORDS_BETWEEN
    })
}

// ---- the check

/// What the check remembers in one call: promises by their id, each with the line it was.
#[derive(Default)]
pub(crate) struct Promises {
    /// They had their card.
    told: Vec<(String, String)>,
    /// Somebody said that it was kept.
    kept: Vec<(String, String)>,
}

impl Promises {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {
        *self = Self::default();
    }

    /// Whether this line needs the first look because of a promise: one that is over is named, or its own side names a day
    /// while it is spoken of.
    pub fn asks(&self, known: &Known, seen: &Seen) -> bool {
        let Some((pack, places)) = known.pack.as_ref().zip(Places::new(known, seen.line.start_ms)).filter(|_| known.may_speak()) else { return false };
        let Some(at) = known.position(&seen.line.id) else { return false };
        let has_day = (0..seen.line.facts.len()).any(|fact| says_a_day(seen, fact));
        // As in `check`: a line that went away, and this line as it was heard before, have told nothing.
        let still_says = |line: &str| line != seen.line.id && known.line(line).is_some();
        let is_open = |promise: &&Promise| self.told.iter().chain(&self.kept).all(|(id, line)| *id != promise.id || !still_says(line));
        kept(seen) != Kept::Yes
            && pack.promises.iter().filter(is_open).any(|promise| {
                let is_over = places.of(promise.by).today.0 > promise.due;
                (is_over && promise.named_in(known, seen).is_some()) || (has_day && seen.line.side == promise.by && promise.came_up(known, at))
            })
    }

    pub fn check(&mut self, case: &Case) -> Found {
        let mut found = Found::default();
        let (known, seen) = (case.known, case.seen);
        let line_id = &seen.line.id;
        for known_by_line in [&mut self.told, &mut self.kept] {
            known_by_line.retain(|(_, line)| line != line_id && known.line(line).is_some());
        }
        let Some((pack, places)) = known.pack.as_ref().zip(Places::new(known, seen.line.start_ms)) else { return found };
        let mut spoken_of: Vec<&str> = Vec::new();
        for promise in in_order(&pack.promises, seen) {
            let Some(topic) = promise.topic.as_deref() else { continue };
            if says_it_was_kept(promise, case) {
                let card = self.told.iter().find(|(id, _)| *id == promise.id).map(|(_, line)| line);
                let is_its_card = |open: &&crate::checks::Open| Some(&open.line_id) == card && matches!(open.finding.what, What::Promise { .. });
                found.answered.extend(case.cards.iter().filter(is_its_card).map(|open| open.id.clone()));
                self.kept.push((promise.id.clone(), line_id.clone()));
                continue;
            }
            match finding(promise, case, &places) {
                // Both sides promised something for one topic: one card a line.
                Ok(_) if spoken_of.contains(&topic) => {}
                Ok(_) if self.kept.iter().any(|(id, _)| *id == promise.id) => found.kept_quiet.push("promise_was_kept"),
                Ok(_) if self.told.iter().any(|(id, _)| *id == promise.id) => found.kept_quiet.push("promise_told_before"),
                Ok(finding) => {
                    spoken_of.push(topic);
                    self.told.push((promise.id.clone(), line_id.clone()));
                    found.cards.push(finding);
                }
                Err(rule) => found.kept_quiet.extend(rule),
            }
        }
        found
    }
}

/// A question is about the other side's promise first, everything else about the speaker's own.
fn in_order<'a>(promises: &'a [Promise], seen: &Seen) -> Vec<&'a Promise> {
    let is_question = seen.answer().is_some_and(|answer| answer.act == Act::Question);
    let mut all: Vec<&Promise> = promises.iter().collect();
    all.sort_by_key(|promise| (promise.by == seen.line.side) == is_question);
    all
}

/// "I paid it yesterday", "Got the photos, thanks": from the one who promised or the one who waited.
fn says_it_was_kept(promise: &Promise, case: &Case) -> bool {
    let (known, seen) = (case.known, case.seen);
    if kept(seen) != Kept::Yes {
        return false;
    }
    let is_meant = promise.named_in(known, seen).is_some() || seen.answer().is_some_and(|answer| promise.is_pointed_at(answer));
    // "It", and nothing else is named: what the lines before were about.
    is_meant || (known.named(seen).is_empty() && promise.came_up(known, case.at))
}

/// The card for this promise, or the rule that keeps it away. `Err(None)`: the line has nothing to do with it.
fn finding(promise: &Promise, case: &Case, places: &Places) -> Result<Finding, Option<&'static str>> {
    let (known, seen) = (case.known, case.seen);
    let Some(answer) = seen.answer() else { return Err(None) };
    let card = |new: Option<(Date, usize)>| Finding {
        topic: None,
        fact_id: new.map(|(_, fact)| seen.line.facts[fact].id.clone()),
        what: What::Promise {
            by: promise.by,
            what: promise.what.clone(),
            due: promise.due.to_string(),
            new_due: new.map(|(day, _)| day.to_string()),
            times: promise.times.map(|times| times + u32::from(new.is_some())),
            proof: promise.proof.clone(),
        },
    };
    if let Some(new) = promise.new_day(case, answer, places) {
        return Ok(card(Some(new)));
    }
    let is_over = places.of(promise.by).today.0 > promise.due;
    let Some(named) = promise.named_in(known, seen).filter(|_| is_over) else { return Err(None) };
    let is_whole = matches!(named, Named::Whole(_));
    let is_asked_for = promise.is_asked_for(seen, named.words());
    // The one who promised speaks of nothing else by that name. The one who waits may speak of what he has: "the new photos are great".
    let is_its_own = is_whole && seen.line.side == promise.by && promise.is_all_there_is_to_its_topic(known);
    let is_waited_for = [Word::Waits, Word::Wants].into_iter().take(if is_whole { 2 } else { 1 }).any(|word| !find(seen, word).is_empty());
    let is_another_time = answer.facts.iter().any(|pointed| pointed.topic == promise.topic && pointed.when != Use::Now);
    if answer.act == Act::SmallTalk || answer.when != Use::Now || is_another_time {
        Err(Some("promise_not_meant"))
    } else if (!(is_asked_for && is_whole) || !find(seen, Word::Happened).is_empty()) && kept(seen) != Kept::No {
        Err(Some("promise_perhaps_kept"))
    } else if seen.line.side == Side::Me && !is_asked_for {
        // Our user knows it, and may be speaking to somebody beside him.
        Err(Some("promise_said_by_us"))
    } else if !is_its_own && !is_waited_for {
        Err(Some("promise_not_spoken_of"))
    } else {
        Ok(card(None))
    }
}
