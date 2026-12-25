//! What the relay's own ears heard of a line, and how far that stands for the line the app sends.
//!
//! The app sends every line as its keeper has it, with "clear" and "two ears heard it" in it. For an agreement that is not
//! enough: a changed app could write there what nobody said. So the relay remembers what it gave out itself, and a line of
//! the app goes into the agreement only as far as that stands for it. What does not is no longer clear.
//!
//! The same goes for the words on the screen ([`Written`]). They count only as the relay gave them out: "Great, thanks." in the
//! place of "No, wait." is a line that nobody said, and then the words that were heard are looked at.
//!
//! It works in one direction only. Nothing becomes clear here, and no yes comes from here.

mod written;

use madad_core::names::NameList;
use madad_record::facts::same;
use madad_record::record::{Ear, Ear2, Fact, Line, Shown, Side, State};
use serde_json::Value;

use self::written::Written;

/// Engines that heard one line one after the other. More are not asked.
const MOST_EARS: usize = 4;

/// Whose word counts for the values of a line. Nobody's word but that of our own ears ever counts for a yes.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(super) enum Trust {
    Ears,
    /// No second ear can hear now: a value stands as the app has it. Whatever is agreed then, our user confirms by hand.
    App,
}

/// A fact as the relay gave it out last.
struct Known {
    fact: Fact,
    /// The round of listening again that decided it. 0: a second ear did.
    round: u32,
}

/// What was heard of one line here.
pub(super) struct Own {
    side: Side,
    start_ms: u64,
    end_ms: u64,
    /// The words of the live engine that the ears were compared with.
    heard: String,
    /// What the second ears wrote. It never leaves the relay.
    wrote: Vec<String>,
    /// How the line may stand on the screen.
    written: Written,
    facts: Vec<Known>,
}

impl Own {
    /// The place is the one where the ears listened, and the words are those they were compared with.
    pub fn new(
        (side, start_ms, end_ms): (Side, u64, u64),
        (heard, lang): (&str, Option<&str>),
        names: &NameList,
    ) -> Self {
        Own {
            side,
            start_ms,
            end_ms,
            heard: heard.to_owned(),
            wrote: Vec::new(),
            written: Written::new(heard, lang, names),
            facts: Vec::new(),
        }
    }

    pub fn end_ms(&self) -> u64 {
        self.end_ms
    }

    /// A second ear answered: what it wrote, and the line as the app gets it. The newest answer counts, but not against what
    /// somebody decided after listening again.
    pub fn ear2(&mut self, wrote: &str, shown: &str, facts: Vec<Fact>) {
        if self.wrote.len() < MOST_EARS {
            self.wrote.push(wrote.to_owned());
            self.written.settled(shown, &facts);
        }
        let decided = std::mem::take(&mut self.facts)
            .into_iter()
            .filter(|known| known.round > 0);
        let mut all: Vec<Known> = decided.collect();
        for fact in facts {
            if find(&all, &fact).is_none() {
                all.push(Known { fact, round: 0 });
            }
        }
        self.facts = all;
    }

    /// Somebody listened again to one fact. The app gave it its id meanwhile: the fact had none when an ear found it.
    pub fn again(&mut self, fact: Fact, round: u32, words: Option<&str>) {
        self.written.again(&fact, words);
        let round = round.max(1);
        match find(&self.facts, &fact) {
            Some(at) if self.facts[at].round <= round => self.facts[at] = Known { fact, round },
            Some(_) => {}
            None => self.facts.push(Known { fact, round }),
        }
    }

    /// The same line: whose it is, when it was said, and what the live engine wrote.
    fn is_of(&self, line: &Line) -> bool {
        let heard = line.heard.as_ref().map(|heard| heard.text.as_str());
        self.side == line.side
            && self.start_ms == line.start_ms
            && line.end_ms == Some(self.end_ms)
            && heard == Some(self.heard.as_str())
    }

    /// What was heard of the line in the place of what the app says of it. Nothing in it is clear.
    fn put_into(&self, line: &mut Line) {
        (line.side, line.start_ms, line.end_ms) = (self.side, self.start_ms, Some(self.end_ms));
        line.shown.text.clone_from(&self.heard);
        for fact in &mut line.facts {
            (fact.state, fact.ears, fact.in_shown) = (State::NotChecked, Some(1), [0, 0]);
        }
        if line.state == State::Clear {
            line.state = State::NotChecked;
        }
    }

    /// The relay heard this fact too. Two ears for a yes and a "not". A value may also be one of the readings that the app
    /// was given: our user chose it, or the same side said it again.
    fn stands_for(&self, fact: &Fact) -> bool {
        let Some(Known { fact: own, .. }) = find(&self.facts, fact).map(|at| &self.facts[at])
        else {
            return false;
        };
        let two_ears = own.ears.is_some_and(|ears| ears >= 2);
        let is_same = own.kind == fact.kind && same(own, fact);
        let heard = match own.state {
            State::Clear => is_same,
            State::Held => is_same && two_ears,
            _ => false,
        };
        if turns(fact) {
            return heard && two_ears;
        }
        heard
            || own.readings.iter().any(|reading| {
                let read = Fact {
                    kind: reading.kind.clone().unwrap_or_else(|| own.kind.clone()),
                    value: reading.value.clone(),
                    unit: reading.unit.clone(),
                    ..own.clone()
                };
                read.kind == fact.kind && same(&read, fact)
            })
    }

    fn second(&self) -> Option<Ear2> {
        let wrote = self.wrote.join(" ");
        Some(second(Some(wrote).filter(|wrote| !wrote.is_empty())))
    }

    /// A second ear wrote all of this line, and the line still has every yes, no and "not" that was found in it. An app that
    /// leaves out a yes in doubt does not make it a sure one.
    fn is_whole(&self, line: &Line) -> bool {
        let has = |kind: &str| line.facts.iter().any(|fact| fact.kind == kind);
        let mut found = self.facts.iter().map(|known| &known.fact);
        !self.wrote.is_empty() && found.all(|fact| !turns(fact) || has(&fact.kind))
    }

    /// An ear heard a "not" or a no that the line of the app does not have.
    fn speaks_against(&self, line: &Line) -> bool {
        let is_no = |fact: &Fact| turns(fact) && !says_yes(fact) && !says_nothing(fact);
        self.facts
            .iter()
            .filter(|known| is_no(&known.fact))
            .any(|known| {
                let kind = &known.fact.kind;
                line.facts
                    .iter()
                    .all(|fact| fact.kind != *kind || !is_no(fact))
            })
    }
}

/// Which of the known facts this one is: the one with its id, or one without an id that says the same or stands there.
fn find(known: &[Known], fact: &Fact) -> Option<usize> {
    let has_id = |known: &Known| !fact.id.is_empty() && known.fact.id == fact.id;
    let is_it = |known: &Known| {
        let own = &known.fact;
        own.kind == fact.kind
            && (own.id.is_empty() || fact.id.is_empty())
            && (own.in_shown == fact.in_shown || same(own, fact))
    };
    known
        .iter()
        .position(has_id)
        .or_else(|| known.iter().position(is_it))
}

/// A word that turns everything around: "not", yes and no.
fn turns(fact: &Fact) -> bool {
    matches!(fact.kind.as_str(), "not" | "yesno")
}

fn says_yes(fact: &Fact) -> bool {
    fact.kind == "yesno" && fact.value.as_ref().and_then(Value::as_str) == Some("yes")
}

/// Nobody said it, as listening again found.
fn says_nothing(fact: &Fact) -> bool {
    fact.value.as_ref().is_none_or(Value::is_null)
}

/// The line as it may go into the agreement.
pub(super) fn vetted(line: &Line, own: Option<&Own>, trust: Trust) -> Line {
    let is_ours = |own: &&Own| own.is_of(line) && own.written.has(&line.shown.text);
    let known = own.filter(|own| trust == Trust::App && own.is_of(line) || is_ours(own));
    let mut line = short(line);
    if line.state == State::Moving {
        // Nothing in it counts before it has ended. That it is there does: somebody still speaks.
        return line;
    }
    if let (Some(own), None, Trust::Ears) = (own, known, trust) {
        own.put_into(&mut line);
        (line.ears, line.ear2) = (1, own.second());
        return line;
    }
    let own = known;
    // How many heard it is our own word too.
    line.ears = if own.is_some_and(|own| own.is_whole(&line)) {
        2
    } else {
        1
    };
    let is_against = own.is_some_and(|own| own.speaks_against(&line));
    let is_nobodys = |fact: &Fact| {
        if fact.state != State::Clear || matches!(fact.kind.as_str(), "word" | "name") {
            return false;
        }
        if is_against {
            return true;
        }
        let is_heard = own.is_some_and(|own| own.stands_for(fact));
        // A no needs no proof, and neither does what nobody said: they never make an agreement.
        let is_no = fact.kind == "yesno" && !says_yes(fact) || says_nothing(fact);
        let is_said = trust == Trust::App && !says_yes(fact);
        !(is_heard || is_no || is_said)
    };
    let mut is_whole = !is_against && (own.is_some() || trust == Trust::App);
    for fact in &mut line.facts {
        if is_nobodys(fact) {
            (fact.state, fact.ears, is_whole) = (State::NotChecked, Some(1), false);
        }
    }
    if line.state == State::Clear && !is_whole {
        line.state = State::NotChecked;
    }
    line.ear2 = own.map_or_else(|| Some(second(None)), Own::second);
    line
}

/// The words of the second ear must be a yes as well, not only the fact that both have. Without them nobody can say that a yes
/// was all of the line.
fn second(wrote: Option<String>) -> Ear2 {
    Ear2 {
        ms: 0,
        agrees: false,
        text: wrote,
    }
}

/// Only what an agreement is made from. A call holds these lines for as long as it runs.
pub(super) fn short(line: &Line) -> Line {
    let fact = |fact: &Fact| Fact {
        id: fact.id.clone(),
        kind: fact.kind.clone(),
        value: fact.value.clone(),
        unit: fact.unit.clone(),
        per: fact.per.clone(),
        range: fact.range.clone(),
        soft: fact.soft,
        two_meanings: fact.two_meanings.clone(),
        also: Vec::new(),
        name_id: None,
        state: fact.state,
        ears: fact.ears,
        tries: None,
        in_heard: None,
        in_shown: fact.in_shown,
        in_translation: None,
        missing: Vec::new(),
        sound: fact.sound,
        readings: Vec::new(),
        question: None,
    };
    Line {
        id: line.id.clone(),
        side: line.side,
        n: line.n,
        rev: line.rev,
        state: line.state,
        start_ms: line.start_ms,
        end_ms: line.end_ms,
        lang: line.lang.clone(),
        dialect: None,
        speaker: None,
        echo: line.echo,
        cut: line.cut,
        sound: None,
        ears: line.ears,
        ear2: line.ear2.as_ref().map(|ear2| Ear2 {
            ms: 0,
            agrees: ear2.agrees,
            text: None,
        }),
        heard: line.heard.clone(),
        shown: Shown {
            text: line.shown.text.clone(),
            from: Ear::Ear1,
            names: false,
            corrected: false,
            stable: None,
        },
        translation: None,
        facts: line.facts.iter().map(fact).collect(),
    }
}
