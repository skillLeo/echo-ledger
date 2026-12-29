//! The votes, as facts. The rules of [`madad_core::listen_again`] count plain values; here each fact becomes the value of
//! its group, and a group holds what `madad_core::compare` calls the same: 9,000 and 9,000 riyals are one, 9,000 riyals
//! and 9,000 dollars are two.
//!
//! A bare "9,000" between these two fits both of them, so it is a vote for neither.
//!
//! "The 14th" and "14 August" are two as long as only one engine has heard the month. Who leaves the month out has heard the day and says nothing
//! about the month, so any number of them is one voice for the day alone, and it never wins. Once two engines wrote the month, "the 14th" is a vote
//! for it, and still the date is sure only when two of them wrote the whole of it ([`Ballot::is_open`]). An engine that listens once more and leaves
//! out the month or the year that it wrote before takes nothing back.
//!
//! "14 August" and "14 August 2026" are two by the same rule, when one of the two ears has written a year at the place. Where both ears have none, a
//! year that comes later says nothing against the date.

use madad_core::compare::{is_month_in_one, is_year_in_one, month_of, year_of};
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
    /// One of the two ears wrote a year at the place.
    has_year: bool,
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
    pub(super) fn new(sameness: Sameness<'a>, has_year: bool) -> Self {
        Ballot { votes: Vec::new(), sameness, has_year }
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

    /// The same for a year.
    fn wrote_year(&self, year: i64) -> usize {
        self.votes.iter().filter(|(voter, vote)| voter != JUDGE && vote.as_ref().and_then(year_of) == Some(year)).count()
    }

    /// Whether one of the two is the other one without its month, or without a year that is asked for here.
    fn is_part_in_one(&self, one: &Fact, two: &Fact) -> bool {
        is_month_in_one(one, two) || (self.has_year && is_year_in_one(one, two))
    }

    /// How many engines wrote this day with this month, the judge left out as in [`Self::wrote_month`].
    fn wrote_date(&self, date: &Fact) -> usize {
        self.votes.iter().filter(|(voter, vote)| voter != JUDGE && vote.as_ref().is_some_and(|own| own.kind == "date" && own.value == date.value)).count()
    }

    /// Whether the votes at these places are for one reading. Ear 1's own day without a month or a year never becomes the date with it: the words on
    /// the screen have to change then.
    fn is_one(&self, i: usize, j: usize) -> bool {
        let (Some((_, one)), Some((_, two))) = (self.votes.get(i), self.votes.get(j)) else { return false };
        let is_apart = || {
            let (Some(one), Some(two)) = (one, two) else { return false };
            if is_month_in_one(one, two) {
                let (alone, month) = if let Some(month) = month_of(one) { (j, month) } else { (i, month_of(two).unwrap_or_default()) };
                return alone == 0 || self.wrote_month(&month) < 2;
            }
            let (alone, year) = if let Some(year) = year_of(one) { (j, year) } else { (i, year_of(two).unwrap_or_default()) };
            self.is_part_in_one(one, two) && (alone == 0 || self.wrote_year(year) < 2)
        };
        self.same(one, two) && !is_apart()
    }

    /// Whether this is one more voice that has the day, while only one engine has its month. So it is with a date and its year.
    fn is_one_more_day(&self, at: usize) -> bool {
        let date = |at: usize| self.votes.get(at).and_then(|(_, vote)| vote.as_ref()).filter(|own| own.kind == "date");
        let Some(own) = date(at) else { return false };
        let all = 0..self.votes.len();
        let is_less = |other: &Fact| self.is_part_in_one(own, other) && leaves_out(own, other);
        let has_more = all.clone().any(|k| date(k).is_some_and(is_less) && !self.is_one(at, k));
        has_more && all.take(at).any(|k| date(k).is_some_and(|other| other.value == own.value && year_of(other) == year_of(own)))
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
            self.same(&first, shown) && !first.as_ref().zip(shown.as_ref()).is_some_and(|(first, shown)| self.is_part_in_one(first, shown))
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

    /// Whether this date is still a question. Once somebody wrote a month at the place, a day is sure only when two engines wrote the whole of it, the
    /// same day with the same month. Who stands in for the second ear is one engine like any other, and the judge is none: who chooses between two
    /// readings has not heard a third one. "Until 9" is a number for the reader, and here it is a day without its month.
    ///
    /// A year is a question as long as no two engines wrote it, by the same rule. `ears`: what the two ears have at the place, also when one of them
    /// has listened again since. A year that only a later engine wrote is not on the screen.
    pub(super) fn is_open(&self, group: &Group<'_>, ears: &[&Fact]) -> bool {
        let Some(day) = self.fact(group) else { return false };
        let is_number = day.kind == "number" && day.unit.is_none() && day.value.is_int() && day.value.num().is_some_and(|day| (1.0..=31.0).contains(&day));
        if day.kind != "date" && !is_number {
            return false;
        }
        let has_month = |fact: &Fact| month_of(fact).is_some();
        let is_whole = has_month(&day) && self.wrote_date(&day) > 1;
        let votes = self.votes.iter().filter_map(|(_, vote)| vote.as_ref());
        let wrote_a_month = ears.iter().copied().chain(votes).any(has_month);
        let wrote_year = |year: i64| group.voters.iter().zip(&group.facts).filter(|(voter, fact)| **voter != JUDGE && year_of(fact) == Some(year)).count();
        let is_year_sure = || group.facts.iter().copied().filter_map(year_of).any(|year| wrote_year(year) > 1);
        let is_year_open = day.kind == "date" && ears.iter().any(|ear| year_of(ear).is_some()) && !is_year_sure();
        (wrote_a_month && !is_whole) || is_year_open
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
