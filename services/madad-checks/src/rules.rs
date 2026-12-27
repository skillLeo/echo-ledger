//! Check 6: our user's own rules. They are private: no question to a model, no sentence, no count, no error and no card that is
//! not private ever holds one. So only this module can look into a rule, and nothing can print one.
//!
//! A rule speaks when a value of theirs breaks it, or one that our user offers or takes himself.

use std::cmp::Ordering;
use std::ops::Range;
use std::sync::OnceLock;

use madad_core::data::strings;
use madad_core::text::tokens;
use madad_record::record::{Card, Fact, Proof, Side, Topic as Label, Worth};
use serde::Deserialize;
use serde_json::Value;

use crate::card::{Finding, What};
use crate::checks::{Case, Found};
use crate::known::Known;
use crate::line::Seen;
use crate::look::{Act, Is, Stance, Use};
use crate::pack::{self, Topic, TopicKind, text, topic_kind};
use crate::promises;
use crate::said::{self, Counted};
use crate::value;
use crate::words::{self, List, Phrases};

/// One rule of the file. Two can be compared, so that nothing is checked again when they stayed the same. All its fields are closed: other modules can only carry it.
#[derive(PartialEq)]
pub(crate) struct Rule {
    id: String,
    /// `None`: it is about the whole file.
    topic: Option<String>,
    kind: TopicKind,
    /// `at_least`, `at_most` or `never`.
    op: &'static str,
    /// `never` has none.
    limit: Option<Worth>,
    /// What `never` forbids: a kind, and its unit or its value when they are said ("in instalments", "on Fridays"). `None`: its
    /// topic altogether.
    forbids: Option<Worth>,
    /// As our user wrote it, for his own private card only.
    text: String,
}

impl Rule {
    /// `None`: nothing in it can ever be compared, so it would stay silent for ever. Or it would forbid more than it says: "never
    /// in instalments" with a value nobody can read is no "never".
    pub fn read(entry: &Value, topics: &[Topic]) -> Option<Self> {
        let op = ["at_least", "at_most", "never"].into_iter().find(|op| entry["op"] == **op)?;
        let topic = text(entry, "topic");
        if topic.as_ref().is_some_and(|id| topics.iter().all(|known| known.id != *id)) {
            return None;
        }
        let (limit, forbids) = match op {
            "never" if entry["value"].is_null() => (None, None),
            "never" => (None, Some(Worth::deserialize(&entry["value"]).ok()?)),
            _ => (Some(pack::worth(&entry["value"])?), None),
        };
        let is_text = [&limit, &forbids].into_iter().flatten().any(|worth| worth.kind == "text");
        if is_text || (op == "never" && topic.is_none() && forbids.is_none()) {
            return None;
        }
        Some(Rule { id: text(entry, "id")?, topic, kind: topic_kind(&entry["kind"])?, op, limit, forbids, text: text(entry, "text")? })
    }
}

/// A value of the line that a rule can speak about.
struct Offer {
    topic: Option<Label>,
    fact: Option<usize>,
    value: Worth,
}

/// What the check remembers in one call: nothing. Which card comes only once is `quiet.rs`.
#[derive(Default)]
pub(crate) struct Rules;

impl Rules {
    /// Another file is open: everything it remembers belongs to the old one.
    pub fn forget(&mut self) {}

    /// No rule tells the counts that it kept something quiet: that alone would say that there is one.
    pub fn check(&mut self, case: &Case) -> Found {
        let mut found = Found::default();
        let rules = case.known.pack.as_ref().map(|pack| &pack.rules[..]).unwrap_or_default();
        let limits = if rules.is_empty() { Vec::new() } else { limits(case) };
        let numbers: Vec<&Counted> = case.numbers.iter().chain(&limits).collect();
        for rule in rules {
            let (mut breaks, mut keeps) = (None, Vec::new());
            for (offer, is_broken) in rule.offers(case, &numbers) {
                if is_broken {
                    breaks = breaks.or(Some(offer));
                } else if offer.fact.is_none_or(|fact| !case.seen.is_asked(&case.seen.places[fact], false)) {
                    keeps.push(offer.topic);
                }
            }
            match breaks {
                Some(offer) => found.cards.push(Finding {
                    topic: offer.topic,
                    fact_id: offer.fact.map(|fact| case.seen.line.facts[fact].id.clone()),
                    what: What::YourRule { op: rule.op, limit: rule.limit.clone(), now: offer.value, rule_id: rule.id.clone(), text: rule.text.clone() },
                }),
                // They came back to a value that is good for the same thing: its card has its answer.
                None if case.seen.line.side == Side::Them => found.answered.extend(rule.cards_before(case, &keeps)),
                None => {}
            }
        }
        found
    }
}

impl Rule {
    /// The values of this line that the rule can be compared with, and whether each one breaks it.
    fn offers(&self, case: &Case, numbers: &[&Counted]) -> Vec<(Offer, bool)> {
        let known = case.known;
        let of_number = |number: &Counted| Offer { topic: self.label(known).or_else(|| Some(number.topic.label())), fact: Some(number.fact), value: number.value.clone() };
        let numbers = numbers.iter().copied().filter(|number| is_offered(case, Some(number.fact)));
        match (&self.limit, &self.forbids) {
            (Some(limit), _) => numbers.filter_map(|number| Some((of_number(number), self.is_crossed(case, limit, number)?))).collect(),
            (None, Some(forbids)) => self.forbidden(case, forbids),
            // "Never the app": a price for it, the app inside another price, or they ask to get it.
            (None, None) => {
                let its = |id: &str| self.topic.as_deref() == Some(id);
                let priced = numbers.filter(|number| its(&number.topic.id) || number.covers.iter().any(|topic| its(&topic.id))).map(of_number);
                let answer = case.seen.answer().filter(|answer| answer.when == Use::Now && is_offered(case, None));
                let is_wanted = || case.seen.line.side == Side::Them && known.named(case.seen).iter().any(|named| its(&named.topic.id) && promises::is_asked_for(case.seen, &named.words, case.seen.answer().is_some_and(|answer| answer.act == Act::Question)));
                let inside = answer.filter(|answer| answer.includes.iter().any(|id| its(id)) || is_wanted()).map(|_| Offer { topic: self.label(known), fact: None, value: value::included() });
                priced.chain(inside).map(|offer| (offer, true)).collect()
            }
        }
    }

    /// The name of its own topic.
    fn label(&self, known: &Known) -> Option<Label> {
        known.topic(self.topic.as_deref()?).map(|topic| topic.label())
    }

    /// Whether the number is on the wrong side of the limit. `None`: they cannot be compared.
    fn is_crossed(&self, case: &Case, limit: &Worth, number: &Counted) -> Option<bool> {
        let is_its_own = self.topic.as_ref().is_some_and(|id| number.topic.id == *id);
        let covers = |id: &str| number.covers.iter().any(|topic| topic.id == id);
        let pays_for_more = number.covers.iter().any(|topic| Some(&topic.id) != self.topic.as_ref().or(Some(&number.topic.id)));
        let is_meant = match &self.topic {
            Some(id) => is_its_own || covers(id),
            // For the whole file: only the same kind of topic, and only a value that could be this one.
            // "No job under 1,000" says nothing about a discount of 600.
            None => number.topic.kind == self.kind && is_near(limit, &number.value) && !is_a_change(case, number),
        };
        if !is_meant || is_for_several(case, limit, number) {
            return None;
        }
        let limit = &value::with_the_next_year(limit, case.known.today(case.seen.line.start_ms))?;
        let order = value::compare(case.known, limit, &number.value)?;
        let bound = match Bound::of(case.seen, number.fact) {
            // «ما يضرني لو خلصتوا يوم 29»: the "not" is about the harm, and the day is theirs all the same.
            Bound::Denied if is_on_the_table(case.seen, number.fact) => Bound::Exact,
            bound => bound,
        };
        match (self.op, order) {
            // "5,850 is the lowest I can go", "I can't go below 5,850": now they know it. The "not" denies going there, not the number.
            (_, Ordering::Equal) | ("at_least", Ordering::Less) | ("at_most", Ordering::Greater) if tells_his_limit(case, number.fact) => Some(true),
            (_, _) if bound == Bound::Denied => None,
            // Less than the least price for one of two things is too little for both, with or without a tax in it.
            ("at_least", Ordering::Less) => (bound != Bound::AtLeast).then_some(true),
            // Whether more for two things is too much for one of them, nobody knows. The same with a tax in it.
            _ if pays_for_more || case.seen.holds(List::Tax) => None,
            ("at_most", Ordering::Greater) => (bound != Bound::AtMost).then_some(true),
            // "Up to 5,000" may still be less, "from 15 pages on" more.
            ("at_most", _) => (bound != Bound::AtLeast).then_some(false),
            _ => (bound != Bound::AtMost).then_some(false),
        }
    }

    /// "Never in instalments": a fact of this kind, whatever the first look calls it.
    fn forbidden(&self, case: &Case, forbids: &Worth) -> Vec<(Offer, bool)> {
        let seen = case.seen;
        let denied = seen.denied();
        let names_its_topic = self.topic.as_ref().is_none_or(|id| case.known.named(seen).iter().any(|named| named.topic.id == *id));
        let pointed = seen.answer().map(|answer| answer.facts.as_slice()).unwrap_or_default();
        let is_meant = |fact: &&crate::look::Pointed| {
            let is_its_own = names_its_topic || fact.topic == self.topic || self.topic.as_ref().is_some_and(|id| fact.covers.contains(id));
            fact.when == Use::Now && is_its_own && !denied.contains(&fact.fact) && is_offered(case, Some(fact.fact))
        };
        let of_fact = |fact: &crate::look::Pointed| {
            let value = as_worth(&seen.line.facts[fact.fact]);
            let topic = fact.topic.as_deref().and_then(|id| case.known.topic(id)).map(|topic| topic.label());
            is_kind_of(&value, forbids).then(|| (Offer { topic: self.label(case.known).or(topic), fact: Some(fact.fact), value }, true))
        };
        pointed.iter().filter(is_meant).filter_map(of_fact).collect()
    }

    /// Its open cards from the lines before this one.
    fn cards_before(&self, case: &Case, topics: &[Option<Label>]) -> Vec<String> {
        let is_its_own = |open: &&crate::checks::Open| matches!(&open.finding.what, What::YourRule { rule_id, .. } if *rule_id == self.id) && topics.contains(&open.finding.topic);
        let is_before = |open: &&crate::checks::Open| case.known.position(&open.line_id).is_some_and(|at| at < case.at);
        case.cards.iter().filter(is_its_own).filter(is_before).map(|open| open.id.clone()).collect()
    }
}

/// "Two bags on top, that's 190 euros": what several cost says nothing about a rule for one piece, unless it is called the price of one.
fn is_for_several(case: &Case, limit: &Worth, number: &Counted) -> bool {
    let is_of_one = || number.value.per.is_some() || case.seen.answer().is_some_and(|answer| answer.facts.iter().any(|pointed| pointed.fact == number.fact && pointed.is == Is::Unit));
    let is_a_count = |(at, fact): (usize, &Fact)| at != number.fact && fact.kind == "number" && fact.value.as_ref().and_then(Value::as_f64).is_some_and(|count| count > 1.0);
    limit.per.as_deref() == Some(said::PIECE) && !is_of_one() && case.seen.numbers().any(is_a_count)
}

/// The speaker offers this number or asks for it, by the first look: whatever a "not" or an "around" beside it is about, it can come true.
fn is_on_the_table(seen: &Seen, fact: usize) -> bool {
    matches!(seen.stance(fact), Some(Stance::Gives | Stance::Wish))
}

/// Our user says how low or how high he can go.
fn tells_his_limit(case: &Case, fact: usize) -> bool {
    let is_it = |pointed: &crate::look::Pointed| pointed.fact == fact && pointed.is == Is::Limit;
    case.seen.line.side == Side::Me && case.seen.answer().is_some_and(|answer| answer.facts.iter().any(is_it))
}

/// Whatever they say, or what our user offers or takes himself. When he only asks ("four thousand?"), explains or refuses, it is
/// not on its way to break.
fn is_offered(case: &Case, fact: Option<usize>) -> bool {
    let seen = case.seen;
    let Some(answer) = seen.answer() else { return false };
    let asks = || fact.is_some_and(|fact| seen.is_asked(&seen.places[fact], false));
    let stance = fact.and_then(|fact| seen.stance(fact));
    match (seen.line.side, stance) {
        // "What if we paid you 1,600?", "I'll give you sixty for a bag, what do you say?": he offers it, and only asks for their yes. The first
        // look has read that it is his own offer; "four thousand?" is none.
        (Side::Me, Some(Stance::Gives | Stance::Wish)) => answer.act != Act::SmallTalk,
        (_, Some(Stance::Against)) if !matches!(fact.map(|fact| Bound::of(seen, fact)), Some(Bound::AtMost | Bound::AtLeast)) => fact.is_some_and(|fact| tells_his_limit(case, fact)),
        // "We don't need 35 pages" is no offer. "No, we can't pay more than 3,000" is one.
        (Side::Them, _) => answer.act != Act::SmallTalk && (answer.act != Act::Refuse || fact.is_some_and(|fact| matches!(Bound::of(seen, fact), Bound::AtMost | Bound::AtLeast))),
        _ => (matches!(answer.act, Act::Offer | Act::Accept | Act::Promise | Act::Condition) || (answer.act != Act::SmallTalk && fact.is_some_and(|fact| tells_his_limit(case, fact)))) && !asks(),
    }
}

/// "We can't pay more than 3,000" names no price, so no other check reads it. For a rule it says enough: 5,000 is too much. The same with
/// our own limit behind a "not", and with "let's say three thousand".
fn limits<'a>(case: &Case<'a>) -> Vec<Counted<'a>> {
    let seen = case.seen;
    let counts = |fact: usize| is_on_the_table(seen, fact) || tells_his_limit(case, fact);
    let side = |fact: usize| if seen.line.side == Side::Them || counts(fact) { Bound::beside(seen, fact).map(|(at, _)| at).or_else(|| counts(fact).then(|| seen.places[fact].clone())) } else { None };
    let (mut limits, _) = said::counted_beside(case.known, case.at, &side);
    limits.retain(|limit| side(limit.fact).is_some() && case.numbers.iter().all(|number| number.fact != limit.fact));
    limits
}

/// On which side of a number the value lies that is meant.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Bound {
    Exact,
    AtMost,
    AtLeast,
    /// "Not 35 pages"
    Denied,
}

/// "We can't pay more than 4,000": behind a no, and still the most that they pay.
pub(crate) fn is_a_limit(seen: &Seen, fact: usize) -> bool {
    matches!(Bound::of(seen, fact), Bound::AtMost | Bound::AtLeast)
}

impl Bound {
    /// The words that say it, and what they say without a "not".
    fn beside(seen: &Seen, fact: usize) -> Option<(Range<usize>, Self)> {
        let place = &seen.places[fact];
        let clause = seen.clause(place);
        // "4,000 riyals or more", "4,000 ریال سے زیادہ": the money may stand between.
        let is_near = |at: &Range<usize>, is_before: bool| {
            let between = if is_before { place.start.checked_sub(at.end) } else { at.start.checked_sub(place.end) };
            clause.start <= at.start && at.end <= clause.end && between.is_some_and(|words| words <= 1)
        };
        let beside = Self::words(seen).into_iter().filter(|(at, (_, is_before))| is_near(at, *is_before));
        beside.max_by_key(|(at, _)| at.len()).map(|(at, (bound, _))| (at, bound))
    }

    fn of(seen: &Seen, fact: usize) -> Self {
        let place = &seen.places[fact];
        let clause = seen.clause(place);
        let side = Self::beside(seen, fact);
        let is_part = |not: &Range<usize>| side.as_ref().is_some_and(|(at, _)| at.start < not.end && not.start < at.end);
        // "Can't you do it for 3,000?" offers them. In Urdu the "not" stands behind the number.
        let is_denied = !seen.is_asked(place, false) && seen.every_not().any(|not| clause.contains(&not.start) && !is_part(not) && (not.end <= place.start || seen.lang.starts_with("ur")));
        match (side.as_ref().map(|(_, bound)| *bound), is_denied) {
            (None, false) => Bound::Exact,
            (None, true) => Bound::Denied,
            (Some(bound), false) => bound,
            (Some(Bound::AtMost), true) => Bound::AtLeast,
            (Some(_), true) => Bound::AtMost,
        }
    }

    /// The words of `data/rule_words.json` in the line, and whether each belongs in front of its number.
    fn words(seen: &Seen) -> Vec<(Range<usize>, (Bound, bool))> {
        Self::phrases()[WRITINGS.iter().position(|known| *known == seen.lang).unwrap_or(0)].find(&seen.words)
    }

    fn phrases() -> &'static [Phrases<(Bound, bool)>; 4] {
        static WORDS: OnceLock<[Phrases<(Bound, bool)>; 4]> = OnceLock::new();
        WORDS.get_or_init(|| {
            let table: Value = serde_json::from_str(include_str!("../data/rule_words.json")).unwrap_or_default();
            WRITINGS.map(|lang| {
                let mut phrases = Phrases::default();
                for (list, bound) in [("at_most", Bound::AtMost), ("at_least", Bound::AtLeast)] {
                    for (place, is_before) in [("before", true), ("behind", false)] {
                        for writing in if lang == "en" { vec!["en"] } else { vec!["en", lang] } {
                            strings(&table[list][place][writing]).iter().for_each(|phrase| phrases.put(phrase, lang, false, (bound, is_before)));
                        }
                    }
                }
                phrases
            })
        })
    }
}

const WRITINGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

/// Reads the words of a limit: [`crate::ready()`].
pub(crate) fn ready() {
    Bound::phrases();
}

/// The number is so much less or more and no price: "a discount of 600". Its topic says so, or a word beside it. One that the
/// first look calls a change does not come here: it is no whole value.
fn is_a_change(case: &Case, number: &Counted) -> bool {
    let seen = case.seen;
    let is_named_so = number.topic.names_as_written.iter().any(|(lang, name)| !words::find(List::Change, &tokens(name, lang), lang).is_empty());
    let clause = seen.clause(&seen.places[number.fact]);
    let bounds = Bound::words(seen);
    let is_bound = |at: &Range<usize>| bounds.iter().any(|(bound, _)| bound.start < at.end && at.start < bound.end);
    let is_beside_one = words::find(List::Change, &seen.words, seen.lang).iter().any(|(at, _)| clause.contains(&at.start) && !is_bound(at));
    is_named_so || is_beside_one
}

fn as_worth(fact: &Fact) -> Worth {
    Worth { kind: fact.kind.clone(), value: fact.value.clone(), unit: fact.unit.clone(), per: fact.per.clone(), names: None }
}

fn is_kind_of(said: &Worth, forbids: &Worth) -> bool {
    let is_unit = forbids.unit.is_none() || forbids.unit == said.unit;
    said.kind == forbids.kind && is_unit && (forbids.value.is_none() || forbids.value == said.value || value::same(said, forbids))
}

/// Between half and double.
fn is_near(limit: &Worth, said: &Worth) -> bool {
    value::number(limit).zip(value::number(said)).is_some_and(|(limit, said)| (limit / 2.0..=limit * 2.0).contains(&said))
}

/// What a private card keeps on its way to a web page (section 6.1 of the contract). Every other card goes as it is.
pub fn on_a_web_page(card: Card) -> Card {
    // A card that lost its mark on the way is private all the same.
    if !card.private && card.check != 6 {
        return card;
    }
    Card { id: card.id, check: card.check, level: card.level, title_key: card.title_key, private: true, topic: None, vars: None, proof: None, file_id: None, why: None, since_ms: None }
}

/// The second line of a rule's card as a card of its own: the number is another one than before, whoever has a rule or not. It is what
/// a sentence for the other side is made from. `None`: the card has no such line.
pub fn without_the_rule(card: &Card) -> Option<Card> {
    let vars = card.vars.as_ref().filter(|_| card.check == 6)?;
    let (check, title_key) = match (vars.get("agreed"), vars.get("before")) {
        (Some(agreed), _) if agreed["kind"] == "amount" => (1, "check.price_changed"),
        (Some(_), _) => (1, "check.deal_changed"),
        (None, Some(_)) => (2, "check.changed_in_call"),
        (None, None) => return None,
    };
    let of_the_rule = |name: &str| ["op", "limit"].contains(&name);
    let topic = match vars.get("agreed_for").and_then(|topics| serde_json::from_value::<Vec<Label>>(topics.clone()).ok()).as_deref() {
        None => card.topic.clone(),
        Some([one]) => Some(one.clone()),
        // The sum of two prices is the price of neither.
        Some(_) => None,
    };
    Some(Card {
        check,
        title_key: title_key.into(),
        topic,
        vars: Some(vars.iter().filter(|(name, _)| !of_the_rule(name)).map(|(name, value)| (name.clone(), value.clone())).collect()),
        proof: card.proof.as_ref().map(|proof| proof.iter().filter(|proof| !matches!(proof, Proof::Rule { .. })).cloned().collect()),
        private: false,
        ..card.clone()
    })
}

#[cfg(test)]
mod tests {
    use std::fmt::Debug;
    use std::marker::PhantomData;

    use super::*;
    use crate::checks::Open;
    use crate::pack::Pack;

    /// Says of a type whether it can be printed. The first answer is there only for one that can, and it goes before the second.
    struct Print<T>(PhantomData<T>);

    impl<T: Debug> Print<T> {
        fn is_possible(&self) -> bool {
            true
        }
    }

    trait Otherwise {
        fn is_possible(&self) -> bool {
            false
        }
    }

    impl<T> Otherwise for Print<T> {}

    #[test]
    fn nothing_that_holds_a_rule_can_be_printed() {
        assert!(Print::<String>(PhantomData).is_possible(), "the question itself works");
        assert!(!Print::<Rule>(PhantomData).is_possible());
        assert!(!Print::<Offer>(PhantomData).is_possible());
        assert!(!Print::<What>(PhantomData).is_possible());
        assert!(!Print::<Finding>(PhantomData).is_possible());
        assert!(!Print::<Open>(PhantomData).is_possible());
        assert!(!Print::<Pack>(PhantomData).is_possible());
    }
}
