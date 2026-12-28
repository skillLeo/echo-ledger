//! What a line means for a read back: is it their yes, does it take a yes back, is it our user reading the points aloud.
//!
//! A yes is counted by the whole answer (docs/MADAD_CHECKS.md, section 9). "Okay, I will ask my boss" begins with a yes, "he
//! agrees" is somebody else's, and no list can name everything that takes a yes back. So the line must be a known form of a
//! yes from its first word to its last (`forms.rs`), and so must be what the same person says right behind it.

use std::ops::Range;

use madad_core::key_facts::{Fact as Core, guess_lang, read, same};
use madad_core::short_answers::{self, Short};
use madad_record::record::{Fact, Line, State, Topic, Worth};

use crate::forms::{self, Read, Spots};
use crate::lines::{is_open, is_spoken};
use crate::proof::place;
use crate::value;
use crate::words::{Known, List, Said};

/// What was read back, and who talks.
pub struct Asked<'a> {
    /// The frozen points.
    pub points: Vec<(&'a Topic, &'a Worth)>,
    /// The other points of the call.
    pub others: Vec<&'a Topic>,
    pub my_name: Option<&'a str>,
    pub their_name: Option<&'a str>,
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Verdict {
    /// The ears have not finished.
    Wait,
    Yes,
    /// The words are a yes, but the ears did not compare one: a plain "yes" behind it counts.
    NotCompared,
    /// It is no yes, and nothing against one: "perfect", "hmm", or something that was not heard well. Our user can ask again.
    Unclear,
    No,
}

/// Whether a line may stand between the press on "Read back" and the tap on "I said it".
#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Numbers {
    /// None, or only those that were read back.
    Same,
    /// One of them is still an open question.
    Asked,
    Other,
}

impl Asked<'_> {
    fn values(&self) -> impl Iterator<Item = &Worth> {
        self.points.iter().map(|(_, worth)| *worth)
    }

    /// Their answer.
    pub fn answer(&self, line: &Line) -> Verdict {
        if is_open(line) {
            return Verdict::Wait;
        }
        let lang = line.lang.as_deref();
        // "Yeah, no" and جی بالکل نہیں are a no, and what "ok نہیں" is nobody knows: our user asks again.
        match short_answers::of(&line.shown.text, lang) {
            Some(Short::No) => return Verdict::No,
            Some(Short::Ask) => return Verdict::Unclear,
            Some(Short::Yes | Short::WhyNot | Short::GoesOn) | None => {}
        }
        let read = self.read(&Said::new(&line.shown.text, lang));
        if is_marked(&line.shown.text) || !(read.is_yes() || read.is_open()) {
            return Verdict::No;
        }
        // A yes comes from the sound: words without one were heard by nobody.
        let has_sound = |[from, to]: [u64; 2]| to > from;
        if !line.end_ms.is_some_and(|end| has_sound([line.start_ms, end])) || line.state != State::Clear {
            return Verdict::Unclear;
        }
        let answers: Vec<&Fact> = line.facts.iter().filter(|fact| fact.kind == "yesno").collect();
        let is_heard = |fact: &&Fact| {
            fact.value.as_ref().and_then(|v| v.as_str()) == Some("yes")
                && fact.ears.is_some_and(|ears| ears >= 2)
                && fact.sound.is_some_and(has_sound)
        };
        // Ear 2 heard other words. Which ones is known only in test calls.
        let other = line.ear2.as_ref().map(|ear| (ear.agrees, ear.text.as_deref()));
        let is_same = match other {
            None | Some((true, None)) => true,
            Some((false, None)) => false,
            Some((_, Some(text))) if short_answers::of(text, lang) == Some(Short::Ask) => false,
            Some((_, Some(text))) => {
                let other = self.read(&Said::new(text, lang));
                if is_marked(text) || !(other.is_yes() || other.is_open()) {
                    return Verdict::No;
                }
                other.is_yes() == read.is_yes()
            }
        };
        // "Sounds good to me" has no word that makes a fact, so the ears never compared one. Then both must have written a
        // whole yes.
        let both_wrote_it = line.ears >= 2 && other.is_some_and(|(_, text)| text.is_some());
        if !is_same || !read.is_yes() || !answers.iter().all(is_heard) {
            Verdict::Unclear
        } else if answers.is_empty() && !both_wrote_it {
            Verdict::NotCompared
        } else {
            Verdict::Yes
        }
    }

    /// The line, word by word.
    fn read(&self, said: &Said) -> Read {
        Read::new(said, self.spots(said))
    }

    /// The places that name what was read back.
    fn spots(&self, said: &Said) -> Spots {
        let facts = read(said.text, Some(said.lang));
        let count = said.words.len();
        let mut spots = Spots {
            points: self.points.len().try_into().unwrap_or(u32::MAX),
            me: self.my_name.iter().flat_map(|name| said.places(name)).collect(),
            ..Spots::default()
        };
        let ends = |at: &Range<usize>| at.end == count;
        let numbers = facts.iter().filter(|fact| value::counts(&fact.kind));
        spots.number = numbers.map(|fact| said.words_at(chars(fact))).find(ends).map(|at| at.start);
        for (k, (topic, worth)) in self.points.iter().enumerate().take(64) {
            let add = |places: &mut Vec<(Range<usize>, u64)>, at: Range<usize>| match places
                .iter_mut()
                .find(|(known, _)| *known == at)
            {
                Some((_, points)) => *points |= 1 << k,
                None => places.push((at, 1 << k)),
            };
            for at in names(topic).into_iter().flat_map(|name| said.places(name)) {
                add(&mut spots.topics, at);
            }
            let of_facts = facts.iter().filter(|fact| is_said(worth, fact));
            let of_facts = of_facts.map(|fact| said.words_at(chars(fact)));
            for at in of_facts.chain(said_words(said, worth)) {
                add(&mut spots.values, at);
            }
        }
        spots
    }

    /// What the same side says right behind its yes must add nothing: a thank you, the same value, "when can you start?".
    /// Everything else opens it again. `by_ear`: the yes was heard, so this must be heard as well.
    pub fn takes_back(&self, line: &Line, by_ear: bool) -> bool {
        let minor = |fact: &Fact| matches!(fact.kind.as_str(), "word" | "name");
        let is_unclear = by_ear
            && !is_open(line)
            && line
                .facts
                .iter()
                .any(|fact| fact.state != State::Clear && !minor(fact));
        if is_unclear {
            return true;
        }
        // While they still speak only the words count that will not change any more, and they may be the begin of more.
        let is_spoken = is_spoken(line);
        let stable = line.shown.stable.filter(|_| !is_spoken);
        let text = stable.map_or(line.shown.text.as_str(), |units| start(&line.shown.text, units));
        // The other ear may have heard the "too much" that is not on the screen.
        let ear2 = line.ear2.as_ref().and_then(|ear2| ear2.text.as_deref()).filter(|_| by_ear);
        [Some(text), ear2].into_iter().flatten().any(|text| {
            let read = self.read(&Said::new(text, line.lang.as_deref()));
            let adds_nothing = read.adds_nothing() && (read.has_next() || !is_marked(text));
            !adds_nothing && (is_spoken || !read.is_begun)
        })
    }

    /// The numbers of a line that was said while our user read the points aloud, when only his tap says that he did.
    pub fn numbers(&self, line: &Line) -> Numbers {
        let numbers = || line.facts.iter().filter(|fact| value::counts(&fact.kind));
        let is_same = |fact: &Fact| self.values().any(|worth| value::is_exact(fact, worth, &line.facts));
        if numbers().any(|fact| fact.state == State::Ask) {
            Numbers::Asked
        } else if numbers().all(is_same) {
            Numbers::Same
        } else {
            Numbers::Other
        }
    }

    /// The question with which our user ends this line is about something else: "okay, do you need the hosting?" A "no"
    /// behind it is his answer. It must name such a thing, and no word of it may be unknown: "do you want to move forward?"
    /// is about the deal, and so is one about the hosting when the deal has one, in a point or in what he read aloud.
    pub fn asks_else<'l>(&self, line: &Line, mut aloud: impl Iterator<Item = &'l Line>) -> bool {
        let said = Said::new(&line.shown.text, line.lang.as_deref());
        let Some(last) = said.sentences().pop() else {
            return false;
        };
        let more = said.hits(List::AnythingElse);
        let begins = said.hits(List::AsksElse).into_iter().chain(more.clone()).map(|hit| hit.start);
        let Some(asks) = begins.filter(|start| last.words.start <= *start).min() else {
            return false;
        };
        let is_asked = |hit: &Range<usize>| last.words.start <= hit.start;
        let has_thing = |text: &str, lang: Option<&str>| !Said::new(text, lang).hits(List::OtherThing).is_empty();
        let mut things = more.clone();
        if !self.own_names().any(|name| has_thing(name, Some(said.lang)))
            && !aloud.any(|line| has_thing(&line.shown.text, line.lang.as_deref()))
        {
            things.extend(said.hits(List::OtherThing));
        }
        let is_apart = |topic: &&&Topic| {
            let of_other = names(topic);
            !self.own_names().any(|own| of_other.iter().any(|name| said.is_like(own, name)))
        };
        let others = self.others.iter().filter(is_apart);
        things.extend(others.flat_map(|topic| names(topic)).flat_map(|name| said.places(name)));
        let names_thing = things.iter().any(is_asked);
        things.extend(self.their_name.iter().flat_map(|name| said.places(name)));
        // "We have a deal, do you need the hosting?" may still be answered with a no to the deal.
        let mut before = Known::new(&said, &[List::BeforeElse, List::Filler, List::Thanks, List::Asks]);
        let mut behind = Known::new(&said, &[List::AsksElse, List::ElseWords, List::Asks]);
        before.add(things.clone());
        behind.add(things);
        if more.iter().any(is_asked) {
            // "Any questions about the website?"
            behind.add(self.own_names().flat_map(|name| said.places(name)));
        }
        names_thing && before.all(last.words.start..asks) && behind.all(asks..last.words.end)
    }

    /// Our user names one of the points in this line.
    pub fn names_one(&self, line: &Line) -> bool {
        let said = Said::new(&line.shown.text, line.lang.as_deref());
        self.own_names().any(|name| !said.places(name).is_empty())
    }

    /// What the points and their values are called.
    fn own_names(&self) -> impl Iterator<Item = &str> {
        self.points.iter().flat_map(|(topic, worth)| {
            let of_value = worth.names.as_ref().map(|names| [&names.en, &names.ar, &names.ur].map(String::as_str));
            names(topic).into_iter().chain(of_value.into_iter().flatten())
        })
    }

    /// "Okay, James?" after the reading still asks about the points. Anything else gets a yes of its own: "can you hear me?"
    pub fn asks_again(&self, line: &Line) -> bool {
        let said = Said::new(&line.shown.text, line.lang.as_deref());
        self.tags(&said).all(0..said.words.len())
    }

    /// Where the points are named.
    fn named(&self, said: &Said) -> Vec<Range<usize>> {
        self.points
            .iter()
            .flat_map(|(topic, _)| names(topic))
            .flat_map(|name| said.places(name))
            .collect()
    }

    fn tags(&self, said: &Said) -> Known {
        let mut known = Known::new(said, &[List::Tags, List::Filler, List::Yes]);
        known.add(self.their_name.iter().flat_map(|name| said.places(name)));
        known
    }

    /// The last thing that our user asks in the line of the reading is about the points: "…on 14 January. Is that right?" or
    /// "5,000 for the website?", and not "is 5,000 too much?".
    pub fn ends_well(&self, line: &Line) -> bool {
        let said = Said::new(&line.shown.text, line.lang.as_deref());
        let sentences = said.sentences();
        let Some(last) = sentences.last() else {
            return false;
        };
        let mut known = self.tags(&said);
        if known.all(last.words.clone()) || !(last.marked || said.asks(&last.words, &known)) {
            return true;
        }
        known.add(said.hits(List::WithYes));
        for (topic, worth) in &self.points {
            known.add(names(topic).into_iter().flat_map(|name| said.places(name)));
            known.add(said_words(&said, worth));
            let facts = line
                .facts
                .iter()
                .filter(|fact| value::stands(fact, worth) || fact.kind == "per");
            known.add(facts.map(|fact| said.words_at(place(line, fact))));
        }
        known.all(last.words.clone())
    }

    /// Our user reads all the points aloud in this line: where each value stands, with its fact. Every value needs its own
    /// words. No other number, no "not", no "if" and no "too much" may stand in it.
    pub fn reading(&self, line: &Line) -> Option<Vec<(Option<String>, Range<usize>)>> {
        let turns = |fact: &&Fact| matches!(fact.kind.as_str(), "not" | "yesno");
        if line.end_ms.is_none()
            || line
                .facts
                .iter()
                .filter(turns)
                .any(|fact| fact.state != State::Clear)
        {
            return None;
        }
        let said = Said::new(&line.shown.text, line.lang.as_deref());
        let mut used = vec![false; line.facts.len()];
        let mut out = Vec::new();
        // "Not included", "included for one year": the words of a value are not held against it.
        let mut own: Vec<Range<usize>> = Vec::new();
        for (topic, worth) in &self.points {
            if worth.kind == "text" {
                out.push((None, in_words(&said, worth, topic)?));
                own.extend(said_words(&said, worth));
                continue;
            }
            let k = (0..used.len())
                .find(|k| !used[*k] && value::is_read(&line.facts[*k], worth, &line.facts))?;
            used[k] = true;
            let at = place(line, &line.facts[k]);
            if said.is_rough(&said.words_at(at.clone()), is_day(worth)) {
                return None;
            }
            out.push((Some(line.facts[k].id.clone()), at));
        }
        let is_own = |words: Range<usize>| {
            own.iter()
                .any(|hit| hit.start <= words.start && words.end <= hit.end)
        };
        let is_other = |k: usize| {
            let fact = &line.facts[k];
            let is_known = self
                .values()
                .any(|worth| value::is_read(fact, worth, &line.facts));
            value::counts(&fact.kind)
                && !used[k]
                && !is_known
                && !is_own(said.words_at(place(line, fact)))
        };
        let is_not = |fact: &Fact| fact.kind == "not" && !is_own(said.words_at(place(line, fact)));
        let has_not = || {
            readings(&said)
                .into_iter()
                .flat_map(|lang| read(said.text, Some(lang)))
                .any(|fact| fact.kind == "not" && !is_own(said.words_at(chars(&fact))))
        };
        let against = [List::Rejected, List::Condition, List::Maybe];
        let is_against = said.speaks_against(&against, &self.named(&said))
            || line.facts.iter().any(is_not)
            || has_not()
            || (0..used.len()).any(is_other);
        let is_settled =
            line.state == State::Clear || line.facts.iter().any(|fact| fact.state == State::Clear);
        (is_settled && !is_against && self.ends_well(line)).then_some(out)
    }
}

/// The languages in which a line may be meant: its own first. One Urdu letter in an Arabic line, or Urdu in Latin letters,
/// and the engine or the guess says another one. What speaks against a yes counts in each of them.
fn readings<'a>(said: &Said<'a>) -> Vec<&'a str> {
    let is_arabic = said
        .text
        .chars()
        .any(|c| ('\u{0600}'..='\u{06ff}').contains(&c));
    let others = match (is_arabic, guess_lang(said.text)) {
        (true, _) => ["ar", "ur"].as_slice(),
        (false, "en") => &["en"],
        (false, _) => &["en", "ur-Latn"],
    };
    let mut out = vec![said.lang];
    out.extend(others.iter().filter(|lang| **lang != said.lang));
    out
}

fn is_day(worth: &Worth) -> bool {
    matches!(
        worth.kind.as_str(),
        "date" | "time" | "weekday" | "day" | "month"
    )
}

/// "5,000", "per month", "Thursday" for the 14th.
fn is_said(worth: &Worth, fact: &Core) -> bool {
    match fact.kind.as_str() {
        "per" => worth.per.as_deref() == fact.value.as_str(),
        "weekday" => value::weekday(worth).is_some_and(|day| Some(day) == fact.value.as_str()),
        _ => value::of_worth(worth).is_some_and(|wanted| same(&wanted, fact)),
    }
}

/// Where a value without a number is said: "separate", "not included", and its own name.
fn said_words(said: &Said, worth: &Worth) -> Vec<Range<usize>> {
    let names = worth
        .names
        .iter()
        .flat_map(|names| [&names.en, &names.ar, &names.ur]);
    let mut hits: Vec<_> = names.flat_map(|name| said.places(name)).collect();
    let class = value::class(worth);
    hits.extend(class.into_iter().flat_map(|list| said.hits(list)));
    if class == Some(List::Included) {
        let not = said.hits(List::NotIncluded);
        hits.retain(|hit| !not.iter().any(|n| n.start < hit.end && hit.start < n.end));
    }
    hits
}

/// Where a line says a value that has no number: "the app is separate".
pub fn said_in_words(line: &Line, worth: &Worth, topic: &Topic) -> Option<Range<usize>> {
    in_words(
        &Said::new(&line.shown.text, line.lang.as_deref()),
        worth,
        topic,
    )
}

/// The words of the value, in one sentence with a word of its topic.
fn in_words(said: &Said, worth: &Worth, topic: &Topic) -> Option<Range<usize>> {
    let hits = said_words(said, worth);
    let words: Vec<&str> = names(topic)
        .into_iter()
        .flat_map(str::split_whitespace)
        .collect();
    let sentence = said.sentences().into_iter().find(|s| {
        let inside = |hit: &Range<usize>| s.words.start <= hit.start && hit.end <= s.words.end;
        hits.iter().any(inside)
            && words
                .iter()
                .any(|word| said.places(word).iter().any(inside))
    })?;
    Some(sentence.chars)
}

/// "I take that back", at any time.
pub fn takes_all_back(line: &Line) -> bool {
    forms::takes_all_back(&Said::new(&line.shown.text, line.lang.as_deref()))
}

/// "No.", "Sorry, no."
pub fn is_no(line: &Line) -> bool {
    !is_marked(&line.shown.text) && forms::is_no(&Said::new(&line.shown.text, line.lang.as_deref()))
}

fn is_marked(text: &str) -> bool {
    text.contains(['?', '؟'])
}

/// The first `units` of a text, counted as the contract does.
fn start(text: &str, units: usize) -> &str {
    let mut count = 0;
    let end = text.char_indices().find(|(_, c)| {
        count += c.len_utf16();
        count > units
    });
    end.map_or(text, |(at, _)| &text[..at])
}

fn names(topic: &Topic) -> [&str; 3] {
    [&topic.names.en, &topic.names.ar, &topic.names.ur].map(String::as_str)
}

fn chars(fact: &Core) -> Range<usize> {
    let at = |n: i64| usize::try_from(n).unwrap_or(0);
    at(fact.start)..at(fact.end)
}
