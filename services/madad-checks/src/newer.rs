//! The newest number wins: while the same side has said a later one that may be about the same thing, no card about the older one
//! comes, is sent again or stays. No card is better than one with an old price.

use madad_record::record::{Fact, State, Worth};

use crate::card::Finding;
use crate::known::Known;
use crate::line::Seen;
use crate::look::{Act, Is, Looked, Use};
use crate::value;

/// Which card asks.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Card {
    /// It is on the screen. It changes in place when the first look at the later line comes in time, so it waits for that. What they
    /// only ask for is no price, the value it compares with is for the checks (it is an answer, or "5,000 is too much"), and a number
    /// in doubt takes nothing away.
    Open,
    New,
    /// Its line was understood late: here a number of the other side counts too.
    Late,
}

/// In one of these lines behind line `at` its side has said another number for what this card is about, or perhaps it has.
/// `Some(true)`: nobody has read that number yet, so it may still turn out to be about something else.
///
/// It counts when nobody ever reads it, and also when a rule keeps the number itself from having a card: "around 4,500", "4,500 to
/// 4,600", "not 4,000", 4,500 of another money.
pub(crate) fn number<'a>(known: &Known, at: usize, later: impl Iterator<Item = &'a Seen>, finding: &Finding, card: Card) -> Option<bool> {
    let now = finding.what.now()?;
    let side = known.lines[at].line.side;
    let later = later.filter(|later| later.is_spoken() && (later.line.side == side || card == Card::Late));
    let mut newer = later.filter(|later| says_another(known, later, finding, now, card)).peekable();
    newer.peek()?;
    let is_unread = |later: &Seen| match later.look {
        Looked::NotAsked => later.line.state == State::Checking,
        Looked::Waiting | Looked::Slow | Looked::Fits(_) => true,
        _ => false,
    };
    Some(newer.all(is_unread))
}

fn says_another(known: &Known, later: &Seen, finding: &Finding, now: &Worth, card: Card) -> bool {
    if card == Card::Open && matches!(later.look, Looked::Waiting) {
        return false;
    }
    let denied = later.denied();
    let is_question = later.answer().is_some_and(|answer| answer.act == Act::Question);
    let is_another = |fact: usize, takes_back: bool| {
        let (said, value) = (&later.line.facts[fact], as_like(known, &later.line.facts[fact], now));
        let is_open = said.range.is_some() || !said.also.is_empty() || !said.two_meanings.is_empty();
        let is_for_the_checks = || finding.what.before().is_some_and(|before| value::same(&known.in_code(before), &value)) && said.range.is_none();
        let is_out = match card {
            Card::Open => said.state != State::Clear || later.is_asked(&later.places[fact], is_question) || is_for_the_checks(),
            Card::New => later.is_asked(&later.places[fact], is_question),
            Card::Late => false,
        };
        // "Not 4,000" takes back the 4,000 of the card and says nothing about any other number of it.
        !is_out && could_be(known, said, now) && if takes_back { value::same(now, &value) } else { is_open || !value::same(now, &value) }
    };
    if let Some(answer) = later.answer() {
        return answer.facts.iter().any(|pointed| {
            let is_about_it = pointed.topic.iter().chain(&pointed.covers).any(|topic| finding.is_about(topic));
            let takes_back = pointed.when == Use::NotThis || denied.contains(&pointed.fact);
            is_about_it && matches!(pointed.when, Use::Now | Use::NotThis) && !matches!(pointed.is, Is::Part | Is::Tax) && is_another(pointed.fact, takes_back)
        });
    }
    // Nobody has read it: a number beside the name of another thing belongs to that thing, every other one may be about this.
    let mut names: Vec<&str> = known.named(later).iter().map(|named| named.topic.id.as_str()).collect();
    names.sort_unstable();
    names.dedup();
    let others = names.iter().filter(|name| !finding.is_about(name)).count();
    // Both ends of "4,500 to 4,600" are one number.
    let mut numbers: Vec<&str> = later.numbers().filter(|(fact, _)| is_another(*fact, denied.contains(fact))).map(|(_, fact)| fact.range.as_ref().map_or(fact.id.as_str(), |range| range.with.as_str().min(&fact.id))).collect();
    numbers.dedup();
    let numbers = numbers.len();
    numbers > others || (numbers > 0 && others < names.len())
}

/// Of one kind, and not so far away that it is hardly about the same thing. Another money or another time is still a price.
fn could_be(known: &Known, said: &Fact, now: &Worth) -> bool {
    let is_date = |kind: &str| matches!(kind, "date" | "month");
    let value = as_like(known, said, now);
    (said.kind == "number" || said.kind == now.kind || (is_date(&said.kind) && is_date(&now.kind))) && !value::is_out_of_reach(known, now, &value)
}

/// A bare number is one of what it is compared with.
fn as_like(known: &Known, said: &Fact, like: &Worth) -> Worth {
    if said.kind == "number" {
        return Worth { value: said.value.clone(), ..like.clone() };
    }
    known.in_code(&Worth { kind: said.kind.clone(), value: said.value.clone(), unit: said.unit.clone(), per: said.per.clone(), names: None })
}
