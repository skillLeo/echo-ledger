//! The newest number wins: while the same side has said a later one that may be about the same thing, no card about the older one
//! comes, is sent again or stays. No card is better than one with an old price.

use std::cell::LazyCell;

use std::ops::Range;

use madad_record::record::{Fact, State, Worth};

use crate::card::Finding;
use crate::known::Known;
use crate::look::{Act, Is, Looked, Use};
use crate::pack::TopicKind;
use crate::said::{self, By};
use crate::value;
use crate::words::{self, List};

/// Nobody says more numbers than this in one line and means one price.
const MANY_NUMBERS: usize = 20;

/// Which card asks.
#[derive(Clone, Copy, PartialEq, Eq)]
pub(crate) enum Card {
    /// It is on the screen. It changes in place when the first look at the later line comes in time, so it waits for that. What they
    /// only ask for is no price, the value it compares with is for the checks (it is an answer, or "5,000 is too much"), and a number
    /// in doubt takes nothing away.
    Open,
    /// It was on the screen and had to go for such a number. It stands there again as soon as none is left.
    Away,
    New,
    /// Its line was understood late: here a number of the other side counts too.
    Late,
}

/// In one of these lines behind line `at` its side has said another number for what this card is about, or perhaps it has.
/// `Some(true)`: nobody has read that number yet, so it may still turn out to be about something else.
///
/// A card that is or was on the screen goes only for a price of its own kind: for no difference, no price of one page beside a total, and
/// for nothing the first look is not sure of. As long as nobody has read the number, it has to have a coin or a word for a price.
///
/// It counts when nobody ever reads it, and also when a rule keeps the number itself from having a card: "around 4,500", "4,500 to
/// 4,600", "not 4,000", 4,500 of another money.
pub(crate) fn number(known: &Known, at: usize, later: impl Iterator<Item = usize>, finding: &Finding, card: Card) -> Option<bool> {
    let now = finding.what.now()?;
    let side = known.lines[at].line.side;
    let later = later.filter(|later| known.lines[*later].is_spoken() && (known.lines[*later].line.side == side || card == Card::Late));
    let mut newer = later.filter(|later| says_another(known, *later, finding, now, card)).peekable();
    newer.peek()?;
    let is_unread = |later: usize| match known.lines[later].look {
        Looked::NotAsked => known.lines[later].line.state == State::Checking,
        Looked::Waiting | Looked::Slow | Looked::Fits(_) => true,
        _ => false,
    };
    Some(newer.all(is_unread))
}

fn says_another(known: &Known, at: usize, finding: &Finding, now: &Worth, card: Card) -> bool {
    let later = &known.lines[at];
    let is_on_the_screen = matches!(card, Card::Open | Card::Away);
    if card == Card::Open && matches!(later.look, Looked::Waiting) {
        return false;
    }
    let denied = later.denied();
    let is_question = later.answer().is_some_and(|answer| answer.act == Act::Question);
    let is_another = |fact: usize, is_not_this: bool| {
        let refusal = said::refused(known, at, fact);
        let is_in_doubt = refusal.is_some_and(|refusal| !refusal.is_sure);
        let (said, value) = (&later.line.facts[fact], as_like(known, &later.line.facts[fact], now));
        let is_open = said.range.is_some() || !said.also.is_empty() || !said.two_meanings.is_empty();
        let is_for_the_checks = || finding.what.before().is_some_and(|before| value::same(&known.in_code(before), &value)) && said.range.is_none();
        // "Is it a lot? No." says something behind its question.
        let is_the_end = || later.sentence_of(later.places[fact].start).is_some_and(|sentence| sentence.words.end == later.words.len());
        let asks_behind = LazyCell::new(|| later.asks_behind(&later.places[fact]));
        let is_asked = || later.is_asked(&later.places[fact], is_question) && !*asks_behind && (!is_in_doubt || is_the_end());
        // "Okay, 5,000, when can you start?": the checks see a question and answer no card with it, and "5,000, half now and half later" they
        // only know when it is read. "5,000, can you do 4,000?" is about 4,000.
        let is_for_a_question = || later.is_asked(&later.places[fact], is_question) && *asks_behind;
        let says_it_again = || later.numbers().any(|(at, other)| at > fact && value::same(now, &as_like(known, other, now)));
        let is_left_to_them = || !(is_for_a_question() || later.is_paid_in_parts(fact)) || says_it_again();
        let is_out = match card {
            Card::Open => said.state != State::Clear || is_asked() || (!is_in_doubt && is_for_the_checks() && is_left_to_them()),
            Card::Away | Card::New => is_asked(),
            Card::Late => false,
        };
        // "Not 4,000" and "forget the 4,000" take back the 4,000 of the card and say nothing about any other number of it.
        let (is_the_same, is_denied) = (value::same(now, &value), denied.contains(&fact));
        let is_newer = match refusal {
            _ if is_not_this => is_the_same,
            None if is_denied => is_the_same,
            None => is_open || !is_the_same,
            // "4,500 is a lot but I will pay it": it may be the newer price, whatever else it is.
            Some(refusal) if !is_the_same => !refusal.is_sure,
            // "No, 4,000" to our "I can't do 4,000" insists on it, and "4,000 is a lot but I will pay it" takes nothing back.
            Some(refusal) => is_denied || refusal.by == By::TakenBack || (refusal.is_sure && refusal.by == By::TooMuch),
        };
        !is_out && could_be(known, said, now) && is_newer
    };
    if let Some(answer) = later.answer() {
        return answer.facts.iter().any(|pointed| {
            let Some(topic) = pointed.topic.iter().chain(&pointed.covers).find(|topic| finding.is_about(topic)) else { return false };
            let is_not_this = pointed.when == Use::NotThis;
            let is_the_whole = || known.topic(topic).map_or(pointed.is == Is::Total, |topic| said::is_the_whole(known, at, pointed, topic));
            // Only a new card is careful with a number of which nobody knows what it is.
            let is_of_its_kind = is_not_this || denied.contains(&pointed.fact) || is_the_whole() || (pointed.is == Is::Other && !is_on_the_screen);
            matches!(pointed.when, Use::Now | Use::NotThis) && !matches!(pointed.is, Is::Part | Is::Tax) && is_of_its_kind && is_another(pointed.fact, is_not_this)
        });
    }
    // So many numbers that nobody can tell which one is about this, and to look at each would hold up the call.
    if later.numbers().nth(MANY_NUMBERS).is_some() {
        return true;
    }
    // Nobody has read it: a number beside the name of another thing belongs to that thing, every other one may be about this.
    let mut names: Vec<&str> = known.named(later).iter().map(|named| named.topic.id.as_str()).collect();
    names.sort_unstable();
    names.dedup();
    let others = names.iter().filter(|name| !finding.is_about(name)).count();
    // Both ends of "4,500 to 4,600" are one number.
    let mut numbers: Vec<&str> = later.numbers().filter(|(fact, _)| (!is_on_the_screen || is_a_price(known, at, finding, now, *fact)) && is_another(*fact, false)).map(|(_, fact)| fact.range.as_ref().map_or(fact.id.as_str(), |range| range.with.as_str().min(&fact.id))).collect();
    numbers.dedup();
    let numbers = numbers.len();
    numbers > others || (numbers > 0 && others < names.len())
}

/// Nobody has read it, and it has a coin or a word for a price beside it, or it is the agreed price. A year, a count and an extension
/// have none, and "1,000 less than before" is no price: the word stands right beside the number. In doubt it is one.
fn is_a_price(known: &Known, at: usize, finding: &Finding, now: &Worth, fact: usize) -> bool {
    let (seen, said) = (&known.lines[at], &known.lines[at].line.facts[fact]);
    let (place, named) = (&seen.places[fact], known.named(seen));
    let clause = seen.clause(place);
    let has_a_word = || words::places(&[List::Fee], &seen.words, seen.lang).any(|word| clause.contains(&word.start));
    let Some(topic) = finding.topic.iter().find_map(|topic| known.topic(&topic.id)) else { return said.kind != "number" || has_a_word() };
    // "Yes, you are right, five thousand."
    let is_the_deal = || known.deal(topic, at).is_some_and(|deal| value::same(&known.in_code(&deal.value), &as_like(known, said, now)));
    let [year, phone, _] = said::no_price(known, at, &named, fact, topic, None);
    let is_its_name = |word: &Range<usize>| named.iter().any(|named| named.words.start < word.end && word.start < named.words.end);
    let is_beside = |word: &Range<usize>| clause.contains(&word.start) && (word.end == place.start || word.start == place.end);
    let is_one = |word: &Range<usize>| is_beside(word) && !is_its_name(word);
    // "4,500 more or less" is about 4,500. "3,500 at the end" and "4,500 upfront" may be all of it, "a deposit of 2,000" and "2,000
    // upfront and the rest later" are not.
    let parts: &[List] = if seen.holds(List::TheRest) { &[List::Change, List::OnlyAPart, List::Part] } else { &[List::Change, List::OnlyAPart] };
    // And "4,500 زیادہ نہیں" is no "4,500 more".
    let is_no_whole = || !said.soft && said::refused(known, at, fact).is_none() && topic.kind == TopicKind::Price && words::places(parts, &seen.words, seen.lang).any(|word| is_one(&word));
    (matches!(said.kind.as_str(), "amount" | "percent") || has_a_word() || is_the_deal()) && !year.1 && !phone.1 && !is_no_whole()
}

/// Of one kind, and not so far away that it is hardly about the same thing. Another money or another time is still a price.
fn could_be(known: &Known, said: &Fact, now: &Worth) -> bool {
    let is_date = |kind: &str| matches!(kind, "date" | "month");
    let value = as_like(known, said, now);
    (said.kind == "number" || said.kind == now.kind || (is_date(&said.kind) && is_date(&now.kind))) && !value::is_out_of_reach(known, now, &value)
}

/// Both may be values of one thing: 4,500 beside 4,000 riyals, and no "3 weeks" and no "5 pages".
pub(crate) fn is_like(known: &Known, said: &Fact, wished: &Fact) -> bool {
    let worth = |fact: &Fact| known.in_code(&Worth { kind: fact.kind.clone(), value: fact.value.clone(), unit: fact.unit.clone(), per: fact.per.clone(), names: None });
    could_be(known, said, &as_like(known, wished, &worth(said)))
}

/// A bare number is one of what it is compared with.
fn as_like(known: &Known, said: &Fact, like: &Worth) -> Worth {
    if said.kind == "number" {
        return Worth { value: said.value.clone(), ..like.clone() };
    }
    known.in_code(&Worth { kind: said.kind.clone(), value: said.value.clone(), unit: said.unit.clone(), per: said.per.clone(), names: None })
}
