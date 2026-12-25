//! "Inshallah", "we will see", "God willing, next week": it sounds like a yes, it is none, and it names no day. Our user can then
//! have the question for one at hand ("Which day is good for you?"): for everybody, without a card, and once for each topic.
//!
//! Beside check 8, which explains the word to somebody who may not know it (`days`): this one is about the day that is missing.
//! These words are said in every talk ("get well soon", "inshallah"), so it speaks only when they answer something about the work
//! or name a topic of the file, and never when a day was named a moment ago or is named soon after.

use std::ops::Range;
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_record::record::{Fact, Side};
use serde_json::Value;

use crate::checks::Case;
use crate::known::Known;
use crate::line::Seen;
use crate::words::{self, List, Phrases, WRITINGS};

/// What a soft yes answers, and the day it is for, stand in one of so many lines before it.
const LINES_BACK: usize = 3;

/// A soft yes without a day.
#[derive(Clone, PartialEq, Eq)]
pub(crate) struct NoDay {
    /// `None`: nobody here knows what it is for.
    pub topic: Option<String>,
}

/// What it remembers in one call.
#[derive(Default)]
pub(crate) struct SoftYes {
    /// What was asked for already, each with its line.
    told: Vec<(NoDay, String)>,
}

// ---- the words

#[derive(Clone, Copy, PartialEq, Eq)]
enum Word {
    /// It counts wherever it stands in the line.
    GodWilling,
    /// "We will see the design" is no answer: nothing else of weight may stand beside it.
    WeWillSee,
    /// "Later", "soon": beside a soft yes they say once more that there is no day.
    Later,
}

/// For lines in English, Arabic, Urdu and Urdu in Latin letters.
fn phrases(lang: &str) -> &'static Phrases<Word> {
    static WORDS: OnceLock<[Phrases<Word>; 4]> = OnceLock::new();
    let all = WORDS.get_or_init(|| {
        let table: Value = serde_json::from_str(include_str!("../data/day_words.json")).unwrap_or_default();
        WRITINGS.map(|lang| {
            let mut phrases = Phrases::default();
            for (list, word) in [("god_willing", Word::GodWilling), ("soft_yes", Word::GodWilling), ("we_will_see", Word::WeWillSee), ("later", Word::Later)] {
                for writing in ["en", lang] {
                    strings(&table[list][writing]).iter().for_each(|phrase| phrases.put(phrase, lang, false, word));
                }
            }
            phrases
        })
    });
    &all[WRITINGS.iter().position(|known| *known == lang).unwrap_or(0)]
}

/// Reads them: [`crate::ready()`].
pub(crate) fn ready() {
    phrases("en");
}

/// Words that say nothing beside a soft yes: "yes, my friend, we will do it, inshallah".
const LIGHT: [List; 10] = [
    List::YesWeak,
    List::YesStrong,
    List::YesToAWish,
    List::WithYes,
    List::BesideAYes,
    List::CallsYou,
    List::Filler,
    List::Maybe,
    List::Sends,
    List::Times,
];

/// Those of them that may stand behind "we will see". "We will see you" is another sentence.
const BEHIND: [List; 6] = [List::YesWeak, List::BesideAYes, List::CallsYou, List::Filler, List::Maybe, List::Times];

/// Words that make another answer of it: a no, a "let me ask first", an "if", or that it is done already.
const NO_YES: [List; 4] = [List::Rejected, List::Hesitates, List::Condition, List::HasDone];

// ---- the days

/// A week or a month is no day.
fn is_wide(fact: &Fact) -> bool {
    let value = fact.value.as_ref().and_then(Value::as_str);
    fact.kind == "month" || (fact.kind == "day" && matches!(value, Some("next week" | "next month")))
}

/// A day, an hour or a length of time. In doubt too: then nobody asks for one.
fn is_a_day(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "date" | "day" | "weekday" | "event" | "time" | "duration" | "prayer") && !is_wide(fact)
}

pub(crate) fn names_a_day(seen: &Seen) -> bool {
    seen.line.facts.iter().any(is_a_day)
}

// ---- the line

/// The soft words of a line, as places among its words. Empty: it holds no soft yes.
fn soft_words(seen: &Seen) -> Vec<Range<usize>> {
    let found = phrases(seen.lang).find(&seen.words);
    let soft: Vec<Range<usize>> = found.iter().map(|(at, _)| at.clone()).collect();
    let (light, behind) = (light_words(seen, &LIGHT, &soft), light_words(seen, &BEHIND, &soft));
    // From the last sign up to each word, and from each word up to the next sign: nothing but such words.
    let words = seen.words.len();
    let (mut up_to, mut from) = (vec![true; words + 1], vec![true; words + 1]);
    for at in 1..words {
        up_to[at] = seen.begins_a_part(at) || (up_to[at - 1] && light[at - 1]);
    }
    for at in (1..words).rev() {
        from[at] = seen.begins_a_part(at) || (behind[at] && from[at + 1]);
    }
    let is_one = |(at, word): &(Range<usize>, Word)| match word {
        Word::GodWilling => true,
        Word::WeWillSee => up_to[at.start] && from[at.end],
        Word::Later => false,
    };
    if found.iter().any(is_one) { soft } else { Vec::new() }
}

/// Which words of the line belong to these lists, to the soft ones, or to a week or a month.
fn light_words(seen: &Seen, lists: &[List], soft: &[Range<usize>]) -> Vec<bool> {
    let wide = seen.line.facts.iter().zip(&seen.places).filter(|(fact, _)| is_wide(fact)).map(|(_, place)| place.clone());
    words::marks(seen.words.len(), words::places(lists, &seen.words, seen.lang).chain(wide).chain(soft.iter().cloned()))
}

/// It says something else than a kind yes.
fn is_another_answer(seen: &Seen, soft: &[Range<usize>]) -> bool {
    let is_no = |fact: &Fact| fact.kind == "not" || (fact.kind == "yesno" && fact.value.as_ref().and_then(Value::as_str) == Some("no"));
    // "Maybe" and "later" are words of somebody who hesitates, and still a soft yes.
    let known = light_words(seen, &[List::Maybe], soft);
    let is_of_weight = |at: Range<usize>| known[at].contains(&false);
    let asked = words::marks(seen.words.len(), seen.questions().map(|sentence| sentence.words.clone()));
    seen.line.facts.iter().any(is_no) || words::places(&NO_YES, &seen.words, seen.lang).any(is_of_weight) || soft.iter().any(|at| asked[at.start])
}

/// Somebody speaks about work here: a number, a payment, something sent, a week, or a wish that is asked for.
fn is_about_work(seen: &Seen) -> bool {
    seen.numbers().next().is_some() || seen.line.facts.iter().any(is_wide) || seen.holds(List::Sends) || (seen.holds_a_question() && seen.holds(List::AsksFor))
}

/// The one topic these lines are about, the nearest line first. `None`: no line names one, or the nearest names two.
fn topic_of<'s>(known: &Known, mut lines: impl Iterator<Item = &'s Seen>) -> Option<String> {
    let topics = |seen: &Seen| {
        let mut ids: Vec<String> = known.named(seen).into_iter().map(|named| named.topic.id.clone()).collect();
        ids.sort_unstable();
        ids.dedup();
        ids
    };
    let mut nearest = lines.find_map(|seen| Some(topics(seen)).filter(|ids| !ids.is_empty()))?;
    (nearest.len() == 1).then(|| nearest.remove(0))
}

impl SoftYes {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {
        self.told.clear();
    }

    /// Whether our user needs the question for a day because of this line. The same line comes again when something it stands on has
    /// changed, and then the answer is what is right now.
    pub fn check(&mut self, case: &Case, kept_quiet: &mut Vec<&'static str>) -> Option<NoDay> {
        let (known, seen) = (case.known, case.seen);
        self.told.retain(|(_, line_id)| *line_id != seen.line.id && known.line(line_id).is_some());
        if seen.line.side != Side::Them {
            return None;
        }
        let soft = soft_words(seen);
        if soft.is_empty() || names_a_day(seen) || is_another_answer(seen, &soft) {
            return None;
        }
        let before = || known.lines[..case.at].iter().rev().filter(|seen| seen.is_spoken()).take(LINES_BACK);
        // "Thursday suits me." "Inshallah."
        if before().any(names_a_day) {
            kept_quiet.push("soft_yes_has_its_day");
            return None;
        }
        let names_a_topic = !known.named(seen).is_empty();
        let topic = topic_of(known, std::iter::once(seen).chain(before()));
        let is_an_answer = || {
            let is_light = !light_words(seen, &LIGHT, &soft).contains(&false);
            is_light && (topic.is_some() || before().next().is_none() || before().any(is_about_work))
        };
        if !names_a_topic && !is_an_answer() {
            kept_quiet.push("soft_yes_is_only_talk");
            return None;
        }
        let no_day = NoDay { topic };
        if self.told.iter().any(|(told, _)| *told == no_day) {
            kept_quiet.push("soft_yes_told_before");
            return None;
        }
        self.told.push((no_day.clone(), seen.line.id.clone()));
        // Somebody has named a day since then: there is nothing left to ask.
        if known.lines[case.at + 1..].iter().any(|later| later.is_spoken() && names_a_day(later)) {
            kept_quiet.push("soft_yes_has_its_day");
            return None;
        }
        Some(no_day)
    }
}
