//! The votes, as facts. The rules of [`madad_core::listen_again`] count plain values; here each fact becomes the value of
//! its group, and a group holds what `madad_core::compare` calls the same: 9,000 and 9,000 riyals are one, 9,000 riyals
//! and 9,000 dollars are two.
//!
//! A bare "9,000" between these two fits both of them, so it is a vote for neither.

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

    /// One vote for each voter: a new one takes the place of the old one.
    pub(super) fn put(&mut self, voter: &str, vote: Vote) {
        match self.votes.iter_mut().find(|(name, _)| name == voter) {
            Some(slot) => slot.1 = vote,
            None => self.votes.push((voter.to_owned(), vote)),
        }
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

    /// The readings in the order they came. A vote that fits two readings which are not the same is in none.
    pub(super) fn groups(&self) -> Vec<Group<'_>> {
        let mut out: Vec<Group<'_>> = Vec::new();
        for (at, (voter, vote)) in self.votes.iter().enumerate() {
            let fits: Vec<&Vote> = self.votes.iter().map(|(_, other)| other).filter(|other| self.same(vote, other)).collect();
            if fits.iter().enumerate().any(|(i, one)| fits.iter().skip(i + 1).any(|two| !self.same(one, two))) {
                continue;
            }
            match out.iter_mut().find(|group| self.votes.get(group.first).is_some_and(|(_, first)| self.same(first, vote))) {
                Some(group) => {
                    group.voters.push(voter);
                    group.facts.extend(vote);
                }
                None => out.push(Group { first: at, facts: vote.iter().collect(), voters: vec![voter.as_str()] }),
            }
        }
        out
    }

    /// How many votes more than its strongest rival the leading reading needs, so that it has a lead of two over each one that sounds like
    /// it (`is_alike`), and of one over the others. It is asked anew at each vote: 15 against 12, and then somebody hears 50.
    pub(super) fn need_lead(&self, is_alike: impl Fn(Option<&Fact>, Option<&Fact>) -> bool) -> usize {
        let groups = self.groups();
        let votes: Vec<(usize, Option<&Fact>)> = groups.iter().map(|group| (group.voters.len(), group.facts.first().copied())).collect();
        // As the rules do it: of two that are as strong, the first one.
        let most = votes.iter().map(|(votes, _)| *votes).max();
        let Some(best) = votes.iter().position(|(votes, _)| Some(*votes) == most) else { return 1 };
        let Some((_, leads)) = votes.get(best).copied() else { return 1 };
        let rivals = || votes.iter().enumerate().filter(|(at, _)| *at != best).map(|(_, rival)| *rival);
        let strongest = rivals().map(|(votes, _)| votes).max().unwrap_or(0);
        let need = |(votes, rival): (usize, Option<&Fact>)| votes + if is_alike(leads, rival) { 2 } else { 1 };
        rivals().map(need).max().map_or(1, |need| need - strongest)
    }

    /// Every vote as a value for the rules, in the order of the voters.
    pub(super) fn values(&self) -> Vec<(String, Option<Value>)> {
        let groups = self.groups();
        let value = |voter: &str| groups.iter().find(|group| group.voters.contains(&voter)).map(Group::value);
        self.votes.iter().filter_map(|(voter, _)| Some((voter.clone(), value(voter)?))).collect()
    }

    /// The value of the words on the screen.
    pub(super) fn value_of(&self, shown: &Vote) -> Option<Value> {
        let fits: Vec<Option<Value>> =
            self.groups().iter().filter(|group| self.same(&group.facts.first().map(|fact| (*fact).clone()), shown)).map(Group::value).collect();
        match fits.as_slice() {
            [value] => value.clone(),
            _ => shown.as_ref().map(|_| Value::Num(NOBODY)),
        }
    }

    /// The reading with this value.
    pub(super) fn group(&self, value: &Option<Value>) -> Option<Group<'_>> {
        self.groups().into_iter().find(|group| group.value() == *value)
    }

    pub(super) fn sameness(&self) -> Sameness<'a> {
        self.sameness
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
