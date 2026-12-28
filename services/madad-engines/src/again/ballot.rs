//! The votes, as facts. The rules of [`madad_core::listen_again`] count plain values; here each fact becomes the value of
//! its group, and a group holds what `madad_core::compare` calls the same: 9,000 and 9,000 riyals are one, 9,000 riyals
//! and 9,000 dollars are two.
//!
//! A bare "9,000" between these two fits both of them, so it is a vote for neither.
//!
//! "The 14th" and "14 August" are two as long as only one engine has heard the month. Who leaves the month out has heard the day and says nothing
//! about the month, so any number of them is one voice for the day alone, and it never wins. Once two engines wrote the month, "the 14th" is a vote
//! for it. The same goes for an engine that listens once more and leaves out the month or the year that it wrote before: that takes nothing back.

use madad_core::compare::{is_month_in_one, month_of};
use madad_core::key_facts::Fact;
use madad_core::value::Value;

use super::news::Reading;
use super::place::Sameness;

/// The judge's name among the voters, as in the rules.
pub(super) const JUDGE: &str = "judge";

/// The value of words that stand on the screen and that no vote is for.
const NOBODY: f64 = -1.0;

type Vote = Option<Fact>;

pub(super) struct Ballot<'a> {
    votes: Vec<(String, Vote)>,
    sameness: Sameness<'a>,
}

/// One reading and who heard it.
pub(super) struct Group<'b> {
    /// The place of its first vote: its value for the rules.
    first: usize,
    pub(super) facts: Vec<&'b Fact>,
    pub(super) voters: Vec<&'b str>,
}

impl Group<'_> {
    fn value(&self) -> Option<Value> {
        (!self.facts.is_empty()).then_some(Value::Num(self.first as f64))
    }

    /// The reading as at least two of its voters heard it: a "riyals", a "pm" or a month that only one of them heard is
    /// not in it.
    pub(super) fn fact(&self, sameness: Sameness<'_>) -> Vote {
        let heard_by = |fact: &Fact| self.facts.iter().filter(|other| sameness.same(other, fact) && says_all(other, fact)).count();
        let full = self.facts.iter().rev().copied().max_by_key(|fact| (heard_by(fact).min(2), details(fact)))?;
        if self.facts.len() == 1 || heard_by(full) > 1 {
            return Some(full.clone());
        }
        // Each says something that no other one says: "before the 15th" and "15 January". What both say is the 15th.
        let mut fact = self.facts.iter().min_by_key(|fact| days(fact)).map(|fact| (*fact).clone())?;
        fact.unit = None;
        Some(fact)
    }

    /// Whether all who heard it wrote words that sound like something else too, "with 150" or 750: nobody has heard which.
    pub(super) fn is_guess(&self) -> bool {
        !self.facts.is_empty() && self.facts.iter().all(|fact| fact.alike)
    }

    pub(super) fn reading(&self) -> Reading {
        Reading { fact: self.facts.first().map(|fact| (*fact).clone()), ears: self.voters.len() }
    }
}

fn days(fact: &Fact) -> usize {
    if fact.kind == "date" { fact.value.py_str().split('-').count() } else { 0 }
}

/// How much a fact says beside its value.
fn details(fact: &Fact) -> usize {
    usize::from(fact.unit.is_some()) + days(fact) + usize::from(fact.two_meanings.is_empty()) + usize::from(fact.also.is_empty())
}

/// Whether `now` is the date `before` and leaves out its month or its year.
fn leaves_out(now: &Fact, before: &Fact) -> bool {
    now.kind == "date" && before.kind == "date" && days(now) <= days(before) && (is_month_in_one(now, before) || (now.value == before.value && now.unit.is_none() && before.unit.is_some()))
}

/// Whether `heard` says everything that `fact` says, when the two are the same.
fn says_all(heard: &Fact, fact: &Fact) -> bool {
    (fact.unit.is_none() || heard.unit.is_some())
        && days(heard) >= days(fact)
        && (heard.two_meanings.is_empty() || !fact.two_meanings.is_empty())
}

impl<'a> Ballot<'a> {
    pub(super) fn new(sameness: Sameness<'a>) -> Self {
        Ballot { votes: Vec::new(), sameness }
    }

    /// One vote for each voter: a new one takes the place of the old one. False when it stays the old one: see [`leaves_out`].
    pub(super) fn put(&mut self, voter: &str, vote: Vote) -> bool {
        match self.votes.iter_mut().find(|(name, _)| name == voter) {
            Some((_, Some(before))) if vote.as_ref().is_some_and(|now| leaves_out(now, before)) => return false,
            Some(slot) => slot.1 = vote,
            None => self.votes.push((voter.to_owned(), vote)),
        }
        true
    }

    /// Whether this voter has said something about the place.
    pub(super) fn has(&self, voter: &str) -> bool {
        self.votes.iter().any(|(name, _)| name == voter)
    }

    fn same(&self, one: &Vote, two: &Vote) -> bool {
        match (one, two) {
            (None, None) => true,
            (Some(one), Some(two)) => self.sameness.same(one, two),
            _ => false,
        }
    }

    /// How many engines wrote this month, beside whatever day. The judge has only chosen between readings that others wrote.
    fn wrote_month(&self, month: &str) -> usize {
        self.votes.iter().filter(|(voter, vote)| voter != JUDGE && vote.as_ref().and_then(month_of).as_deref() == Some(month)).count()
    }

    /// How many engines wrote this day with this month, the judge left out as in [`Self::wrote_month`].
    fn wrote_date(&self, date: &Fact) -> usize {
        self.votes.iter().filter(|(voter, vote)| voter != JUDGE && vote.as_ref().is_some_and(|own| own.kind == "date" && own.value == date.value)).count()
    }

    /// Whether the votes at these places are for one reading. Ear 1's own day without a month never becomes the date with it: the words on the
    /// screen have to change then.
    fn is_one(&self, i: usize, j: usize) -> bool {
        let (Some((_, one)), Some((_, two))) = (self.votes.get(i), self.votes.get(j)) else { return false };
        let is_apart = || {
            let (Some(one), Some(two)) = (one, two) else { return false };
            let (alone, month) = if let Some(month) = month_of(one) { (j, month) } else { (i, month_of(two).unwrap_or_default()) };
            is_month_in_one(one, two) && (alone == 0 || self.wrote_month(&month) < 2)
        };
        self.same(one, two) && !is_apart()
    }

    /// Whether this is one more voice that has the day, while only one engine has its month.
    fn is_one_more_day(&self, at: usize) -> bool {
        let day = |at: usize| self.votes.get(at).and_then(|(_, vote)| vote.as_ref());
        let Some(own) = day(at).filter(|own| own.kind == "date" && month_of(own).is_none()) else { return false };
        let all = 0..self.votes.len();
        let has_month = all.clone().any(|k| day(k).is_some_and(|other| is_month_in_one(own, other)) && !self.is_one(at, k));
        has_month && all.take(at).any(|k| day(k).is_some_and(|other| other.kind == "date" && other.value == own.value))
    }

    /// The readings in the order they came. A vote that fits two readings which are not the same is in none.
    pub(super) fn groups(&self) -> Vec<Group<'_>> {
        let mut out: Vec<Group<'_>> = Vec::new();
        for (at, (voter, vote)) in self.votes.iter().enumerate() {
            let fits: Vec<usize> = (0..self.votes.len()).filter(|other| self.is_one(at, *other)).collect();
            if fits.iter().enumerate().any(|(i, one)| fits.iter().skip(i + 1).any(|two| !self.is_one(*one, *two))) || self.is_one_more_day(at) {
                continue;
            }
            match out.iter_mut().find(|group| self.is_one(group.first, at)) {
                Some(group) => {
                    group.voters.push(voter);
                    group.facts.extend(vote);
                }
                None => out.push(Group { first: at, facts: vote.iter().collect(), voters: vec![voter.as_str()] }),
            }
        }
        out
    }

    /// Every vote as a value for the rules, in the order of the voters.
    pub(super) fn values(&self) -> Vec<(String, Option<Value>)> {
        let groups = self.groups();
        let value = |voter: &str| groups.iter().find(|group| group.voters.contains(&voter)).map(Group::value);
        self.votes.iter().filter_map(|(voter, _)| Some((voter.clone(), value(voter)?))).collect()
    }

    /// The value of the words on the screen.
    pub(super) fn value_of(&self, shown: &Vote) -> Option<Value> {
        let is_it = |group: &&Group<'_>| {
            let first = group.facts.first().map(|fact| (*fact).clone());
            self.same(&first, shown) && !first.as_ref().zip(shown.as_ref()).is_some_and(|(first, shown)| is_month_in_one(first, shown))
        };
        let fits: Vec<Option<Value>> = self.groups().iter().filter(is_it).map(Group::value).collect();
        match fits.as_slice() {
            [value] => value.clone(),
            _ => shown.as_ref().map(|_| Value::Num(NOBODY)),
        }
    }

    /// The reading with this value.
    pub(super) fn group(&self, value: &Option<Value>) -> Option<Group<'_>> {
        self.groups().into_iter().find(|group| group.value() == *value)
    }

    /// The reading as its voters heard it ([`Group::fact`]), with the month when two engines wrote that, also beside another day.
    pub(super) fn fact(&self, group: &Group<'_>) -> Vote {
        let fact = group.fact(self.sameness)?;
        let has_month = |own: &&&Fact| is_month_in_one(own, &fact) && month_of(own).is_some_and(|month| self.wrote_month(&month) > 1);
        let with_month = group.facts.iter().find(has_month).map(|own| Fact { unit: None, ..(**own).clone() });
        with_month.or(Some(fact))
    }

    /// Whether the month or the year of this date is still a question. A month is one until two engines wrote it, and the judge is none of them: who
    /// chooses between two readings has not heard a third one. A year is one when a single engine wrote it and somebody has the day without it.
    /// `ears`: what the two ears have at the place, also when one of them has listened again since; an engine can stand in for the second one. A year
    /// that only a later engine wrote is not on the screen.
    pub(super) fn is_open(&self, group: &Group<'_>, ears: &[&Fact]) -> bool {
        let Some(date) = self.fact(group) else { return false };
        // "Until 9" is a number for the reader, and one ear wrote "until 9 August".
        if date.kind == "number" && date.unit.is_none() {
            return ears.iter().any(|ear| month_of(ear).is_some() && ear.value.py_str().split('-').next() == Some(&date.value.py_str()));
        }
        if date.kind != "date" {
            return false;
        }
        let votes = self.votes.iter().filter_map(|(_, vote)| vote.as_ref());
        let dates: Vec<&Fact> = ears.iter().copied().chain(votes).filter(|fact| fact.kind == "date").collect();
        let is_month_open = match month_of(&date) {
            None => dates.iter().any(|fact| month_of(fact).is_some()),
            // At most one ear has a month here, whatever the other one wrote: "the 1st", "until 1", an hour, nothing. Then two engines have to write
            // this whole date.
            Some(_) if ears.iter().filter(|ear| month_of(ear).is_some()).count() < 2 => self.wrote_date(&date) < 2,
            Some(month) => self.wrote_month(&month) < 2,
        };
        let wrote_year = |year: &str| group.voters.iter().zip(&group.facts).filter(|(voter, fact)| **voter != JUDGE && fact.unit.as_deref() == Some(year)).count();
        let is_one_year = |ear: &&Fact| ear.unit.as_deref().is_some_and(|year| wrote_year(year) == 1);
        let is_year_open = group.facts.iter().any(|fact| fact.unit.is_none()) && ears.iter().any(is_one_year);
        is_month_open || is_year_open
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn what_only_one_of_two_voters_heard_is_not_in_the_reading() {
        let riyals = Fact::new("amount", 9_000.0, Some("riyal"));
        let bare = Fact::new("amount", 9_000.0, None);
        let before = Fact::new("date", "15", Some("before"));
        let month = Fact::new("date", "15-1", None);
        let read = |facts: &[&Fact]| {
            let group = Group { first: 0, facts: facts.to_vec(), voters: vec!["voter"; facts.len()] };
            group.fact(Sameness::plain("en")).map(|fact| (fact.value.py_str(), fact.unit))
        };
        let is = |value: &str, unit: Option<&str>| Some((value.to_owned(), unit.map(str::to_owned)));
        for (facts, want) in [
            (vec![&riyals], is("9000", Some("riyal"))),
            (vec![&riyals, &bare], is("9000", None)),
            (vec![&bare, &riyals, &riyals], is("9000", Some("riyal"))),
            (vec![&month, &month, &before], is("15-1", None)),
            // Neither of the two says all that the other one says.
            (vec![&month, &before], is("15", None)),
            (vec![&before, &month], is("15", None)),
        ] {
            assert_eq!(read(&facts), want, "{facts:?}");
        }
    }
}
