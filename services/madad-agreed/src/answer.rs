//! What a line means for a read back: is it their yes, does it take a yes back, is it our user reading the points aloud.
//!
//! A yes is counted by every word of the answer (docs/MADAD_CHECKS.md, section 9). "Okay, I will ask my boss" begins with a
//! yes, and no list can name everything that takes a yes back. So every word must be known to belong to a yes.

use std::ops::Range;

use madad_core::key_facts::{Fact as Core, answer, answer_at, guess_lang, read, same};
use madad_record::record::{Fact, Line, State, Topic, Worth};

use crate::lines::is_open;
use crate::proof::place;
use crate::value;
use crate::words::{Known, List, Said};

/// What was read back, and who talks.
pub struct Asked<'a> {
    /// The frozen points.
    pub points: Vec<(&'a Topic, &'a Worth)>,
    pub my_name: Option<&'a str>,
    pub their_name: Option<&'a str>,
}

#[derive(Clone, Copy, PartialEq, Eq)]
pub enum Verdict {
    /// The ears have not finished.
    Wait,
    Yes,
    /// Something was not heard well. It is no yes, and nothing against one: our user can ask again.
    Unclear,
    No,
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
        if !self.is_only_yes(&line.shown.text, lang) {
            return if is_filler(&line.shown.text, lang) {
                Verdict::Unclear
            } else {
                Verdict::No
            };
        }
        let mut answers = line
            .facts
            .iter()
            .filter(|fact| fact.kind == "yesno")
            .peekable();
        let is_heard = |fact: &Fact| {
            fact.value.as_ref().and_then(|v| v.as_str()) == Some("yes")
                && fact.ears.is_some_and(|ears| ears >= 2)
        };
        // "Sounds good to me" has no word that makes a fact, so the ears never compared one. Then both must have written a
        // whole yes.
        let both_wrote_it = || {
            let wrote = line.ear2.as_ref().and_then(|ear| ear.text.as_deref());
            line.ears >= 2 && wrote.is_some_and(|text| self.is_only_yes(text, lang))
        };
        if line.state != State::Clear
            || (answers.peek().is_none() && !both_wrote_it())
            || !answers.all(is_heard)
        {
            return Verdict::Unclear;
        }
        // Ear 2 heard other words. Which ones is known only in test calls.
        match line
            .ear2
            .as_ref()
            .filter(|ear| !ear.agrees || ear.text.is_some())
        {
            None => Verdict::Yes,
            Some(ear) => match &ear.text {
                Some(text) if self.is_only_yes(text, lang) => Verdict::Yes,
                Some(_) => Verdict::No,
                None => Verdict::Unclear,
            },
        }
    }

    /// Every word is known to belong to a yes: the yes itself, the same value again, what it is about, our user's name,
    /// "that works for me". And it is a whole answer: no question, not cut off, and not about one of several points only.
    pub fn is_only_yes(&self, text: &str, lang: Option<&str>) -> bool {
        let said = Said::new(text, lang);
        // The shared reader takes "great" alone for a yes. Here it is only polite.
        let praise = said.hits(List::Praise);
        let is_praise = |words: Range<usize>| {
            let holds = |hit: &Range<usize>| hit.start <= words.start && words.end <= hit.end;
            praise.iter().any(holds)
        };
        let has_yes = answer_at(text, Some(said.lang)).is_some_and(|(answer, from, to)| {
            answer == "yes" && !is_praise(said.words_at(from..to))
        }) || !said.hits(List::Yes).is_empty();
        let is_other = |lang| {
            answer(text, Some(lang)).is_some_and(|answer| answer != "yes")
                || Said::new(text, Some(lang)).sounds_like_yes()
        };
        if !has_yes || readings(&said).into_iter().any(is_other) {
            return false;
        }
        let all = 0..said.words.len();
        // "Yes, that" goes on in a moment. "I agree on that" does not.
        let is_at_end = |hit: &Range<usize>| hit.end == all.end;
        let ends_whole = [List::Yes, List::WithYes]
            .into_iter()
            .flat_map(|list| said.hits(list))
            .any(|hit| hit.len() > 1 && is_at_end(&hit));
        let ends_open = !ends_whole && said.hits(List::Unfinished).iter().any(is_at_end);
        if text.contains(['?', '؟'])
            || said.asks(&all, &Known::new(&said, &[List::Yes, List::Filler]))
            || ends_open
        {
            return false;
        }
        let mut known = Known::new(&said, &[List::Yes, List::WithYes, List::Thanks]);
        // "Hmm, yes" is a yes. "Yes, hmm" is somebody who thinks about it.
        let fillers = said.hits(List::Filler);
        let mut begin = 0;
        while let Some(filler) = fillers.iter().find(|filler| filler.start == begin) {
            known.add([filler.clone()]);
            begin = filler.end;
        }
        known.add(self.my_name.iter().flat_map(|name| said.places(name)));
        let facts = read(text, Some(said.lang));
        let mut named = 0;
        for (topic, worth) in &self.points {
            let of_topic = names(topic).into_iter().flat_map(|name| said.places(name));
            let of_fact: Vec<_> = facts
                .iter()
                .filter(|fact| is_said(worth, fact))
                .map(|fact| said.words_at(chars(fact)))
                .collect();
            if of_fact.iter().any(|at| said.is_rough(at, is_day(worth))) {
                return false;
            }
            let places: Vec<_> = of_topic
                .chain(of_fact)
                .chain(said_words(&said, worth))
                .collect();
            named += usize::from(!places.is_empty());
            known.add(places);
        }
        known.all(all) && (named == 0 || named == self.points.len())
    }

    /// One of the frozen values, said again.
    fn says_again(&self, fact: &Core) -> bool {
        self.values().any(|worth| is_said(worth, fact))
    }

    /// What the same side says right after its yes takes it back: a no, a but, any question. Only "when can you start?" and
    /// "send me the contract" are what people say who agree. `by_ear`: the yes was heard, so this must be heard as well.
    pub fn takes_back(&self, yes: &str, line: &Line, by_ear: bool) -> bool {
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
        // The other ear may have heard the "too much" that is not on the screen.
        let ear2 = line.ear2.as_ref().and_then(|ear2| ear2.text.as_deref());
        [Some(line.shown.text.as_str()), ear2.filter(|_| by_ear)]
            .into_iter()
            .flatten()
            .any(|text| self.speaks_against(yes, text, line.lang.as_deref()))
    }

    fn speaks_against(&self, yes: &str, text: &str, lang: Option<&str>) -> bool {
        let said = Said::new(text, lang);
        let then = said.hits(List::ThenNext);
        if !then.is_empty() {
            let mut known = Known::new(&said, &[List::Yes, List::Filler, List::Thanks]);
            known.add(then);
            if known.all(0..said.words.len()) {
                return false;
            }
        }
        let both = format!(
            "{} {}",
            yes.trim_end_matches(['?', '؟']),
            said.text.trim_end_matches(['?', '؟'])
        );
        for lang in readings(&said) {
            let again = Said::new(said.text, Some(lang));
            let is_no = answer(&both, Some(lang)).is_some_and(|answer| answer != "yes");
            let against = [
                List::Rejected,
                List::Condition,
                List::But,
                List::Except,
                List::Hesitates,
                List::Maybe,
                List::Wished,
                List::TakeBack,
            ];
            let asks = again.text.contains(['?', '؟'])
                || again.asks(
                    &(0..again.words.len()),
                    &Known::new(&again, &[List::Yes, List::Filler]),
                );
            if is_no || asks || again.speaks_against(&against, &self.named(&again)) {
                return true;
            }
        }
        let has_day = self.values().any(is_day);
        let is_new = |fact: &Core| match fact.kind.as_str() {
            "amount" | "percent" | "number" | "duration" => true,
            "date" | "time" | "weekday" | "day" | "month" => has_day,
            _ => false,
        };
        readings(&said)
            .into_iter()
            .flat_map(|lang| read(said.text, Some(lang)))
            .any(|fact| is_new(&fact) && !self.says_again(&fact))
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

/// "Hmm": neither a yes nor anything against one.
fn is_filler(text: &str, lang: Option<&str>) -> bool {
    let said = Said::new(text, lang);
    !text.contains(['?', '؟']) && Known::new(&said, &[List::Filler]).all(0..said.words.len())
}

fn names(topic: &Topic) -> [&str; 3] {
    [&topic.names.en, &topic.names.ar, &topic.names.ur].map(String::as_str)
}

fn chars(fact: &Core) -> Range<usize> {
    let at = |n: i64| usize::try_from(n).unwrap_or(0);
    at(fact.start)..at(fact.end)
}
