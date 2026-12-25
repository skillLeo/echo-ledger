//! Check 6: our user's own rules. They are private: no question to a model, no sentence, no count, no error and no card that is
//! not private ever holds one. So only this module can look into a rule, and nothing can print one.
//!
//! A rule speaks when a value of theirs breaks it, or one that our user offers or takes himself.

use std::cmp::Ordering;

use madad_record::record::{Card, Fact, Proof, Side, Topic as Label, Worth};
use serde::Deserialize;
use serde_json::Value;

use crate::card::{Finding, What};
use crate::checks::{Case, Found};
use crate::known::Known;
use crate::look::{Act, Use};
use crate::pack::{self, TopicKind, text, topic_kind};
use crate::said::Counted;
use crate::value;
use crate::words::List;

/// One rule of the file. All its fields are closed: other modules can only carry it.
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
    /// `None`: nothing in it can ever be compared, so it would stay silent for ever.
    pub fn read(entry: &Value) -> Option<Self> {
        let op = ["at_least", "at_most", "never"].into_iter().find(|op| entry["op"] == **op)?;
        let topic = text(entry, "topic");
        let (limit, forbids) = if op == "never" { (None, Worth::deserialize(&entry["value"]).ok()) } else { (Some(pack::worth(&entry["value"])?), None) };
        if op == "never" && topic.is_none() && forbids.is_none() {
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
        for rule in case.known.pack.iter().flat_map(|pack| &pack.rules) {
            let (mut breaks, mut keeps) = (None, false);
            for (offer, is_broken) in rule.offers(case) {
                if is_broken {
                    breaks = breaks.or(Some(offer));
                } else {
                    keeps = true;
                }
            }
            match breaks {
                Some(offer) => found.cards.push(Finding {
                    topic: offer.topic,
                    fact_id: offer.fact.map(|fact| case.seen.line.facts[fact].id.clone()),
                    what: What::YourRule { op: rule.op, limit: rule.limit.clone(), now: offer.value, rule_id: rule.id.clone(), text: rule.text.clone() },
                }),
                // They came back to a value that is good: its card has its answer.
                None if keeps && case.seen.line.side == Side::Them => found.answered.extend(rule.cards_before(case)),
                None => {}
            }
        }
        found
    }
}

impl Rule {
    /// The values of this line that the rule can be compared with, and whether each one breaks it.
    fn offers(&self, case: &Case) -> Vec<(Offer, bool)> {
        let known = case.known;
        let of_number = |number: &Counted| Offer { topic: self.label(known).or_else(|| Some(number.topic.label())), fact: Some(number.fact), value: number.value.clone() };
        let numbers = case.numbers.iter().filter(|number| is_offered(case, Some(number.fact)));
        match (&self.limit, &self.forbids) {
            (Some(limit), _) => numbers.filter_map(|number| Some((of_number(number), self.is_crossed(case, limit, number)?))).collect(),
            (None, Some(forbids)) => self.forbidden(case, forbids),
            // "Never the app": a price for it, or the app inside another price.
            (None, None) => {
                let its = |id: &str| self.topic.as_deref() == Some(id);
                let priced = numbers.filter(|number| its(&number.topic.id) || number.covers.iter().any(|topic| its(&topic.id))).map(of_number);
                let answer = case.seen.answer().filter(|answer| answer.when == Use::Now && is_offered(case, None));
                let inside = answer.filter(|answer| answer.includes.iter().any(|id| its(id))).map(|_| Offer { topic: self.label(known), fact: None, value: value::included() });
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
            None => number.topic.kind == self.kind && is_near(limit, &number.value),
        };
        if !is_meant {
            return None;
        }
        let order = value::compare(case.known, limit, &number.value)?;
        match self.op {
            // Less than the least price for one of two things is too little for both, with or without a tax in it.
            "at_least" if order == Ordering::Less => Some(true),
            // Whether more for two things is too much for one of them, nobody knows. The same with a tax in it.
            _ if pays_for_more || case.seen.holds(List::Tax) => None,
            "at_most" => Some(order == Ordering::Greater),
            _ => Some(false),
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
    fn cards_before(&self, case: &Case) -> Vec<String> {
        let is_its_own = |open: &&crate::checks::Open| matches!(&open.finding.what, What::YourRule { rule_id, .. } if *rule_id == self.id);
        let is_before = |open: &&crate::checks::Open| case.known.position(&open.line_id).is_some_and(|at| at < case.at);
        case.cards.iter().filter(is_its_own).filter(is_before).map(|open| open.id.clone()).collect()
    }
}

/// Whatever they say, or what our user offers or takes himself. When he only asks ("four thousand?"), explains or refuses, it is
/// not on its way to break.
fn is_offered(case: &Case, fact: Option<usize>) -> bool {
    let seen = case.seen;
    let Some(answer) = seen.answer() else { return false };
    let asks = || fact.is_some_and(|fact| seen.is_asked(&seen.places[fact], false));
    match seen.line.side {
        Side::Them => answer.act != Act::SmallTalk,
        _ => matches!(answer.act, Act::Offer | Act::Accept | Act::Promise | Act::Condition) && !asks(),
    }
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
    if !card.private {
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
