//! Checks 1 to 3 (docs/MADAD_CHECKS.md, sections 4 to 7): the deal changed, something else than a few minutes ago, extra work
//! inside a price.
//!
//! They keep nothing in mind. Every rule that keeps one quiet goes through `Found::stays_quiet` under a name of its own, so a
//! test can leave one out and see what it was good for.

use std::cmp::Ordering;
use std::ops::Range;

use madad_record::record::{Fact, Side, State, Worth};

use super::{Case, Found, Open};
use crate::card::{Finding, Proofs, What};
use crate::known::{Known, Named};
use crate::line::Seen;
use crate::look::{Act, Answer, Is, Looked, Pointed, Stance, Use};
use crate::pack::{Deal, FileKind, Topic, TopicKind};
use crate::quiet;
use crate::said::{self, Counted};
use crate::value::{self, Stands};
use crate::words::{self, List};

/// So near behind each other the same person corrects himself.
const CORRECTED_WITHIN: usize = 2;

pub(super) fn check(case: &Case) -> Found {
    let mut found = Found::default();
    match case.seen.answer() {
        Some(answer) => {
            if found.stays_quiet("small_talk", answer.act == Act::SmallTalk) {
                return found;
            }
            for number in case.numbers {
                Price::new(case, number).check(answer.act, &mut found);
            }
            if case.seen.line.side == Side::Them {
                extra_work(case, answer, &mut found);
            }
        }
        None if matches!(case.seen.look, Looked::Slow | Looked::Late) => without_the_model(case, &mut found),
        None => {}
    }
    found
}

/// A number of the line, with everything it pays for.
struct Price<'a> {
    case: &'a Case<'a>,
    number: &'a Counted<'a>,
    /// Its own topic first, each topic once.
    topics: Vec<&'a Topic>,
    /// Those of them that have a deal with a number.
    deals: Vec<(&'a Topic, &'a Deal)>,
}

impl<'a> Price<'a> {
    fn new(case: &'a Case<'a>, number: &'a Counted<'a>) -> Self {
        let mut topics = vec![number.topic];
        topics.extend(number.covers.iter().copied().filter(|topic| topic.id != number.topic.id));
        // "Three visits a week, and the windows, all for 3,200": the money pays for the visits, but three is no part of its sum.
        let is_paid_by_it = |topic: &&&Topic| topic.id == number.topic.id || !matches!(topic.kind, TopicKind::Quantity | TopicKind::Date);
        let deals = topics.iter().filter(is_paid_by_it).filter_map(|topic| Some((*topic, case.known.deal(topic, case.at)?))).filter(|(_, deal)| value::of(&deal.value).is_some());
        Price { case, number, deals: deals.collect(), topics }
    }

    /// What was agreed for all of it: the one deal, or the sum of all. `None`: they are not of one money or for the same time.
    fn agreed(&self) -> Option<Worth> {
        let (first, others) = self.deals.split_first()?;
        let mut sum = self.case.known.in_code(&first.1.value);
        for (_, deal) in others {
            sum = value::sum(&sum, &self.case.known.in_code(&deal.value))?;
        }
        Some(sum)
    }

    /// Several deals are only compared together when each of them is named in the line.
    fn are_all_named(&self) -> bool {
        let named = self.case.known.named(self.case.seen);
        self.deals.len() < 2 || self.deals.iter().all(|(topic, _)| named.iter().any(|named| named.topic.id == topic.id))
    }

    /// How it stands to what was agreed. `None`: nobody can compare the two.
    fn stands(&self) -> Option<Stands> {
        if self.are_all_named() { value::stands(self.case.known, &self.agreed()?, &self.number.value) } else { None }
    }

    /// Whether this change is good for our user. `None`: nobody knows whose good it is.
    fn is_good(&self, stands: Stands) -> Option<bool> {
        // Sooner money, sooner work: only the first look can say whose good it is, and all it can do is keep the card away.
        let is_read = || self.case.seen.answer()?.facts.iter().find(|pointed| pointed.fact == self.number.fact)?.is_better.then_some(true);
        is_good(self.case.known, self.number.topic, stands).or_else(is_read)
    }

    fn check(&self, act: Act, found: &mut Found) {
        let their_word = self.case.seen.line.side == Side::Them && act != Act::Refuse && !self.is_asked(act);
        if their_word {
            // They say the agreed value again, or the one from before: the card about it has its answer.
            found.answered.extend(self.answers(|open| is_answer(self.case.known, &open.finding, &self.number.value)));
        } else if self.case.seen.line.side == Side::Me && !self.is_asked(act) {
            // Our own slip, and we say it right ourselves: "sorry, five thousand", "no, five thousand".
            found.answered.extend(self.answers(|open| is_our_slip(self.case.known, open) && is_answer(self.case.known, &open.finding, &self.number.value)));
        }
        let is_over = if self.deals.is_empty() { self.changed_in_call(act, found) } else { self.changed_deal(act, found) };
        if is_over && their_word {
            // Another value that needs no card: what the open one says is not what they want any more.
            found.answered.extend(self.answers(|_| true));
        }
    }

    fn is_asked(&self, act: Act) -> bool {
        self.case.seen.is_wanted(self.number.fact, act == Act::Question)
    }

    /// The open cards about its topic from checks 1 to 3, but for those of a later line.
    fn open_cards(&self) -> impl Iterator<Item = &'a Open> {
        let (case, topic) = (self.case, &self.number.topic.id);
        let is_before = move |open: &&Open| case.known.position(&open.line_id).is_some_and(|line| line <= case.at);
        case.cards.iter().filter(move |open| open.finding.what.check() <= 3 && open.finding.is_about(topic)).filter(is_before)
    }

    /// The ids of those that came before this line and get their answer from it.
    fn answers(&self, is_it: impl Fn(&Open) -> bool) -> Vec<String> {
        self.open_cards().filter(|open| open.line_id != self.case.seen.line.id && is_it(open)).map(|open| open.id.clone()).collect()
    }

    // ---- check 1

    /// `true`: they moved on to a value that needs no card.
    fn changed_deal(&self, act: Act, found: &mut Found) -> bool {
        let (known, seen) = (self.case.known, self.case.seen);
        if found.stays_quiet("deal_not_named", !self.are_all_named()) {
            return false;
        }
        let agreed = self.agreed();
        let stands = agreed.as_ref().and_then(|agreed| value::stands(known, agreed, &self.number.value));
        let (Some(agreed), Some(stands)) = (agreed, stands) else {
            found.kept_quiet.push("not_to_be_compared");
            return false;
        };
        if stands == Stands::Same {
            return false;
        }
        let is_ours = seen.line.side == Side::Me;
        // "We agreed four thousand": our own slip. Every other value of ours is an offer, and "yes, 4,000 was last year" is none.
        let is_of_before = quiet::is_elsewhere(seen) && quiet::what_was_said(seen).is_empty();
        if found.stays_quiet("our_own_offer", is_ours && !(act == Act::Statement && seen.holds(List::Agreed) && !is_of_before)) {
            return false;
        }
        // The first look may take somebody else's price for this one. "You told me last time" is about ours.
        if found.stays_quiet("somebody_elses_price", !is_ours && self.is_somebody_elses(act) && !seen.holds(List::Agreed)) {
            return false;
        }
        // "So 4,000 does not work for you?" · "Right.": they ask, but not for this price, and our yes gives them nothing. "So it is 4,000, right?" only
        // looks like it: that question hangs on, and says the price.
        let is_no_wish = || match seen.stance(self.number.fact) {
            Some(Stance::Against) => true,
            Some(Stance::Other) => act == Act::Question || self.is_asked(act),
            _ => false,
        };
        if found.stays_quiet("not_wished", !is_ours && is_no_wish()) {
            return false;
        }
        let is_more = stands == Stands::More;
        if found.stays_quiet("more_for_more", is_more && self.topics.len() > self.deals.len()) || found.stays_quiet("tax", is_more && seen.holds(List::Tax)) {
            return false;
        }
        if found.stays_quiet("good_for_us", self.is_good(stands) == Some(true)) {
            return true;
        }
        if found.stays_quiet("takes_our_offer", !is_ours && self.is_near_our_offer(&agreed)) {
            return true;
        }
        if found.stays_quiet("deal_of_another_topic", self.is_another_deal(&agreed)) {
            return false;
        }
        let apart = self.topics.iter().filter(|topic| self.deals.iter().all(|(with_deal, _)| with_deal.id != topic.id)).filter_map(|topic| topic.apart.as_ref());
        let proofs = self.deals.iter().map(|(_, deal)| &deal.proof).chain(apart.map(|apart| &apart.proof));
        let Some(proof) = proofs.cloned().reduce(|all, more| all.and(&more)) else { return false };
        let labels = |topics: &mut dyn Iterator<Item = &'a Topic>| if self.topics.len() > 1 { topics.map(Topic::label).collect() } else { Vec::new() };
        found.cards.push(Finding {
            // The sum of two prices is the price of neither.
            topic: if let [(topic, _)] = self.deals.as_slice() { Some(topic.label()) } else { None },
            fact_id: Some(self.fact_id()),
            what: What::Deal {
                agreed,
                now: self.number.value.clone(),
                agreed_for: labels(&mut self.deals.iter().map(|(topic, _)| *topic)),
                now_for: labels(&mut self.topics.iter().copied()),
                proof,
            },
        });
        false
    }

    fn fact_id(&self) -> String {
        self.case.seen.line.facts[self.number.fact].id.clone()
    }

    /// Their value lies between the deal and one of our own offers: they take what we offered.
    fn is_near_our_offer(&self, agreed: &Worth) -> bool {
        let (known, now) = (self.case.known, &self.number.value);
        let direction = value::compare(known, agreed, now);
        our_values(self.case, 0, self.number.topic, agreed).iter().any(|offer| {
            let is_that_far = matches!(value::compare(known, offer, now), Some(from_offer) if from_offer == Ordering::Equal || Some(from_offer.reverse()) == direction);
            is_that_far && (direction.is_none() || value::compare(known, agreed, offer) == direction)
        })
    }

    /// The value is what was agreed for another topic, or for all of them together, and no word says that it is about this one.
    fn is_another_deal(&self, agreed: &Worth) -> bool {
        let (known, now) = (self.case.known, &self.number.value);
        let is_here = |topic: &Topic| self.deals.iter().any(|(own, _)| own.id == topic.id);
        if known.named(self.case.seen).iter().any(|named| is_here(named.topic)) {
            return false;
        }
        let is_it = |worth: &Worth| value::stands(known, worth, now) == Some(Stands::Same);
        let mut all = Some(agreed.clone());
        for topic in known.topics().filter(|topic| !is_here(topic)) {
            let Some(other) = known.deal(topic, self.case.at).map(|deal| known.in_code(&deal.value)) else { continue };
            if is_it(&other) {
                return true;
            }
            all = all.and_then(|all| value::sum(&all, &other).or(Some(all)));
        }
        all.is_some_and(|all| is_it(&all))
    }

    /// "Another agency takes 4,000", "another agency came to us, 4,000 for the website, what do you say?". In "the market is slow, can't you give it to us for
    /// 9,000?" they ask our user for it, and the word stands in another part of the sentence.
    fn is_somebody_elses(&self, act: Act) -> bool {
        let seen = self.case.seen;
        let clause = seen.clause(&seen.places[self.number.fact]);
        let is_here = || words::places(&[List::Elsewhere], &seen.words, seen.lang).any(|at| clause.contains(&at.start));
        let asks_for_it = || words::places(&[List::AsksFor, List::AsksFirst], &seen.words, seen.lang).any(|at| clause.contains(&at.start));
        // "They can do it for 4,000, what do you say?": what they ask stands behind the number, and the "can" is not about us.
        let is_only_told = || seen.asks_behind(&seen.places[self.number.fact]) || seen.stance(self.number.fact) == Some(Stance::Other);
        let is_asked_of_us = || act == Act::Offer && asks_for_it() && !is_only_told() && seen.sentence_of(clause.start).is_some_and(|sentence| sentence.has_question_mark());
        // "Can the website be 4,000? And can my cousin join us tomorrow?": the first look says that they wish for it, and the cousin has a sentence of his own.
        let sentence = seen.sentence_of(clause.start).map(|sentence| sentence.words.clone()).unwrap_or(clause.clone());
        let is_beside = || words::places(&[List::Elsewhere], &seen.words, seen.lang).any(|at| sentence.contains(&at.start));
        let is_wished = || seen.stance(self.number.fact) == Some(Stance::Wish) && !is_beside();
        quiet::is_elsewhere(seen) && !is_wished() && (!is_asked_of_us() || is_here())
    }

    // ---- check 2

    /// `true`: they moved on to a value that needs no card.
    fn changed_in_call(&self, act: Act, found: &mut Found) -> bool {
        let (known, seen) = (self.case.known, self.case.seen);
        if seen.line.side != Side::Them {
            return false;
        }
        // While a card is open, what they say next is compared with the same value as the card.
        let open = self.open_cards().find_map(|open| if let What::SameCall { before, proof, .. } = &open.finding.what { Some((before.clone(), proof.clone())) } else { None });
        let has_card = open.is_some();
        let earlier = self.earlier(found);
        let Some((before, proof)) = open.or_else(|| earlier.as_ref().map(|earlier| (earlier.value.clone(), earlier.proof.clone()))) else { return false };
        // "A box is 35", "so the two boxes are 65": the price of one and the price of several.
        let is_of_one = |value: &Worth| value.per.as_deref() == Some(said::PIECE);
        let is_one_and_several = is_of_one(&before) != is_of_one(&self.number.value);
        let Some(stands) = value::stands(known, &before, &self.number.value).filter(|_| !is_one_and_several) else {
            found.kept_quiet.push("not_to_be_compared");
            return false;
        };
        if stands == Stands::Same {
            return false;
        }
        let from = proof.first_line().and_then(|id| known.position(id)).unwrap_or_default();
        if found.stays_quiet("bargaining", !our_values(self.case, from + 1, self.number.topic, &before).is_empty()) {
            return true;
        }
        let is_good = self.is_good(stands);
        // About money people bargain. Another day, time or count comes without a word, and that is what our user has to see.
        let is_money = matches!(self.number.topic.kind, TopicKind::Price | TopicKind::Payment);
        if found.stays_quiet("maybe_bargaining", is_good.is_none() && (matches!(act, Act::Question | Act::Condition) || (act == Act::Offer && is_money))) {
            return false;
        }
        // "It can be on the 18th." · "The 20th works too.": they look for a day together, and nobody has fixed one yet.
        let only_offered = |at: usize| known.lines[at].act().is_some_and(|(act, _)| act == Act::Offer);
        if found.stays_quiet("this_or_that", self.number.value.kind == "date" && act == Act::Offer && only_offered(from)) {
            return false;
        }
        if found.stays_quiet("corrects_himself", !has_card && earlier.is_some_and(|earlier| self.is_corrected(earlier.at))) {
            return false;
        }
        let has_tax = |id: &str| known.line(id).is_some_and(|seen| seen.holds(List::Tax));
        if found.stays_quiet("tax", seen.holds(List::Tax) || proof.first_line().is_some_and(has_tax)) {
            return false;
        }
        if found.stays_quiet("good_for_us", is_good == Some(true)) {
            return true;
        }
        found.cards.push(Finding { topic: Some(self.number.topic.label()), fact_id: Some(self.fact_id()), what: What::SameCall { before, now: self.number.value.clone(), proof } });
        false
    }

    /// The newest value of their side for this topic that was no question, by the same person when both are known.
    fn earlier(&self, found: &mut Found) -> Option<Earlier> {
        let (known, seen) = (self.case.known, self.case.seen);
        let is_theirs = |said: &&said::Said| said.side == Side::Them && !said.asked && said.topic.id == self.number.topic.id && said.value.kind != "text";
        for (at, line) in known.lines[..self.case.at].iter().enumerate().rev() {
            let Some(said) = line.said.iter().find(is_theirs) else { continue };
            let is_another = said.speaker.as_ref().zip(seen.line.speaker.as_ref()).is_some_and(|(one, other)| one != other);
            if found.stays_quiet("another_speaker", is_another) {
                continue;
            }
            let fact = line.line.facts.iter().position(|fact| Some(&fact.id) == said.fact_id.as_ref())?;
            let pointed = line.answer()?.facts.iter().find(|pointed| pointed.fact == fact)?;
            let covers = known.covered(pointed);
            let pays_for = |id: &str| self.topics.iter().any(|topic| topic.id == id);
            let is_as_much = covers.iter().all(|topic| pays_for(&topic.id)) && self.topics.iter().all(|topic| topic.id == self.number.topic.id || covers.iter().any(|covered| covered.id == topic.id));
            if found.stays_quiet("not_for_the_same_things", !is_as_much) {
                return None;
            }
            return Some(Earlier { at, value: said.value.clone(), proof: Proofs::new(line.quote(Some(fact)))? });
        }
        None
    }

    /// The same person says it again within two lines, and our side did not speak in between, or it sounds like a correction.
    fn is_corrected(&self, from: usize) -> bool {
        let lines = &self.case.known.lines;
        // "Fifteen, all confirmed." · "Great." · "So all twenty of them": nobody corrects anything there. "Sorry, twenty" does.
        let now = self.case.seen;
        let number = now.places[self.number.fact].start;
        let sounds_like_it = words::places(&[List::TakesBack, List::No], &now.words, now.lang).any(|at| now.begins_a_part(at.start) && at.end <= number && now.sentence_of(number).is_some_and(|sentence| sentence.words.contains(&at.start)));
        let is_about_it = |seen: &Seen| seen.line.side == Side::Me && seen.is_spoken() && (!sounds_like_it || seen.said.iter().any(|said| said.topic.id == self.number.topic.id) || is_unread(seen));
        lines[from + 1..=self.case.at].iter().filter(|seen| seen.is_spoken()).count() <= CORRECTED_WITHIN && !lines[from + 1..self.case.at].iter().any(is_about_it)
    }
}

/// What their side said before for a topic.
struct Earlier {
    at: usize,
    value: Worth,
    proof: Proofs,
}

/// Money of a client is better higher, money we pay is better lower. Of everything else nobody knows.
fn is_good(known: &Known, topic: &Topic, stands: Stands) -> Option<bool> {
    let higher_is_better = match known.pack.as_ref()?.kind {
        FileKind::Client => true,
        FileKind::WePay => false,
        FileKind::Unknown => return None,
    };
    match stands {
        Stands::More if matches!(topic.kind, TopicKind::Price | TopicKind::Payment) => Some(higher_is_better),
        Stands::Less if matches!(topic.kind, TopicKind::Price | TopicKind::Payment) => Some(!higher_is_better),
        _ => None,
    }
}

/// Whether this value is what the card compares with.
fn is_answer(known: &Known, finding: &Finding, now: &Worth) -> bool {
    let asked_for = match &finding.what {
        What::Deal { agreed, .. } => Some(agreed),
        What::SameCall { before, .. } => Some(before),
        // It was inside another price, and now they name one for it.
        What::Extra { .. } => return true,
        _ => None,
    };
    asked_for.is_some_and(|value| value::stands(known, value, now) == Some(Stands::Same))
}

/// The card is about a line of our own side.
fn is_our_slip(known: &Known, open: &Open) -> bool {
    known.position(&open.line_id).and_then(|at| known.lines.get(at)).is_some_and(|seen| seen.line.side == Side::Me)
}

/// A line with numbers that no first look has read. Nobody knows what they were about.
fn is_unread(seen: &Seen) -> bool {
    seen.is_spoken() && seen.answer().is_none() && seen.numbers().next().is_some()
}

/// The numbers of the line as values that can be compared with `like`: a bare one may be anything.
fn read_like(known: &Known, seen: &Seen, like: &Worth) -> Vec<Worth> {
    let read = seen.numbers().map(|(_, fact)| match fact.kind.as_str() {
        "number" => Worth { value: fact.value.clone(), ..like.clone() },
        _ => in_code(known, fact),
    });
    read.filter(|value| value::stands(known, like, value).is_some()).collect()
}

/// What our side named for this topic from line `from` on, but for questions. A number nobody has read counts too when it can be
/// compared with `like`: it may have been our offer.
fn our_values(case: &Case, from: usize, topic: &Topic, like: &Worth) -> Vec<Worth> {
    let known = case.known;
    let mut values = Vec::new();
    for seen in known.lines.get(from..case.at).unwrap_or_default().iter().filter(|seen| seen.line.side == Side::Me) {
        let is_it = |said: &&said::Said| !said.asked && said.topic.id == topic.id && said.value.kind != "text";
        values.extend(seen.said.iter().filter(is_it).map(|said| said.value.clone()));
        if is_unread(seen) {
            values.extend(read_like(known, seen, like));
        }
    }
    values
}

/// What the fact says, with the code of its money.
fn in_code(known: &Known, fact: &Fact) -> Worth {
    known.in_code(&Worth { kind: fact.kind.clone(), value: fact.value.clone(), unit: fact.unit.clone(), per: fact.per.clone(), names: None })
}

// ---- check 3

/// Their side puts a topic inside a price, and it has a price of its own or is not included.
fn extra_work(case: &Case, answer: &Answer, found: &mut Found) {
    let known = case.known;
    let named = known.named(case.seen);
    let prices: Vec<Price> = case.numbers.iter().map(|number| Price::new(case, number)).collect();
    let mut parts: Vec<(&Topic, Option<String>)> = Vec::new();
    let included = said::included_by(known, case.seen, answer).unwrap_or_else(|rule| {
        found.kept_quiet.push(rule);
        Vec::new()
    });
    for part in included {
        // What a model says without a word in the line is a guess.
        if own_price(case, part).is_some() && !found.stays_quiet("part_not_named", !named.iter().any(|named| named.topic.id == part.id)) {
            parts.push((part, None));
        }
    }
    // An agreed price that pays for more now.
    for price in prices.iter().filter(|price| price.stands() == Some(Stands::Same)) {
        for part in price.topics.iter().filter(|topic| price.deals.iter().all(|(with_deal, _)| with_deal.id != topic.id)) {
            parts.retain(|(known, _)| known.id != part.id);
            parts.push((part, Some(price.fact_id())));
        }
    }
    for (part, fact_id) in parts {
        let Some((own_price, proof)) = own_price(case, part) else { continue };
        let is_paid = answer.facts.iter().any(|pointed| pointed.topic.as_ref() == Some(&part.id)) || prices.iter().any(|price| price.deals.iter().any(|(topic, _)| topic.id == part.id));
        if found.stays_quiet("pays_for_it", is_paid)
            || found.stays_quiet("price_changed_too", is_price_open(case, answer, &prices))
            || found.stays_quiet("given_by_us", is_given(case, part))
            || found.stays_quiet("no_other_price", part.apart.is_none() && !has_other_deal(case, part))
        {
            continue;
        }
        // Who gives something does not claim it: "the assembly is on us, a gift". With a price it is an offer to pay no more for both.
        let is_a_gift = found.stays_quiet("a_gift", fact_id.is_none() && matches!(answer.act, Act::Offer | Act::Promise));
        // The card names the part, and it is about no deal of its own.
        found.cards.push(Finding { topic: None, fact_id, what: What::Extra { part: part.label(), own_price, is_a_gift, proof } });
    }
}

/// Its own price, with the proof. `None`: nothing says that it is no part of another price.
fn own_price(case: &Case, part: &Topic) -> Option<(Option<Worth>, Proofs)> {
    if let Some(deal) = case.known.deal(part, case.at) {
        // Both sides said yes to "included".
        return (deal.value != value::included()).then(|| (Some(case.known.in_code(&deal.value)), deal.proof.clone()));
    }
    let apart = part.apart.as_ref()?;
    Some((apart.has_own_price.then(value::separate), apart.proof.clone()))
}

/// A whole price of this line is not what was agreed, or nobody can say so: then the price is the news, and not the part.
fn is_price_open(case: &Case, answer: &Answer, prices: &[Price]) -> bool {
    let has_deal = |id: &String| case.known.topic(id).is_some_and(|topic| case.known.deal(topic, case.at).is_some());
    let counts = |fact: usize, is: Is| is == Is::Total || prices.iter().any(|price| price.number.fact == fact);
    // "Three visits a week" is no price.
    let is_a_price = |pointed: &&Pointed| pointed.topic.as_ref().and_then(|id| case.known.topic(id)).is_none_or(|topic| !matches!(topic.kind, TopicKind::Quantity | TopicKind::Date));
    let mut whole = answer.facts.iter().filter(is_a_price).filter(|pointed| counts(pointed.fact, pointed.is) && pointed.when == Use::Now && value::is_number(&case.seen.line.facts[pointed.fact]));
    whole.any(|pointed| match prices.iter().find(|price| price.number.fact == pointed.fact) {
        Some(price) => !price.deals.is_empty() && price.stands() != Some(Stands::Same),
        None => pointed.topic.iter().chain(&pointed.covers).any(has_deal) && !says_the_deal(case, pointed),
    })
}

/// "You didn't write that the books are in it. Our package is 4,200 with the books": whatever kept this number back, it is the agreed
/// one, so the price is no news. Not when it is in doubt, denied or refused.
fn says_the_deal(case: &Case, pointed: &Pointed) -> bool {
    let (known, seen) = (case.known, case.seen);
    let fact = &seen.line.facts[pointed.fact];
    let is_plain = fact.state == State::Clear && !said::unclear(fact).into_iter().any(|(_, holds)| holds) && !seen.denied().contains(&pointed.fact) && said::refused(known, case.at, pointed.fact).is_none();
    let Some(topic) = pointed.topic.as_ref().and_then(|id| known.topic(id)).filter(|_| is_plain) else { return false };
    let said = said::stands_for(known, case.at, pointed.fact, topic);
    known.deal(topic, case.at).zip(said).is_some_and(|(deal, said)| value::stands(known, &known.in_code(&deal.value), &said) == Some(Stands::Same))
}

/// Our side has put it inside a price itself in this call, or perhaps did in a line that nobody has read.
fn is_given(case: &Case, part: &Topic) -> bool {
    case.known.lines[..case.at].iter().filter(|seen| seen.line.side == Side::Me).any(|seen| {
        // No list knows every way to give something, so whatever our user told about it counts.
        let is_unread = || seen.is_spoken() && seen.answer().is_none() && !seen.holds_a_question() && case.known.named(seen).iter().any(|named| named.topic.id == part.id);
        seen.said.iter().any(|said| said.topic.id == part.id && said.value == value::included() && !said.asked) || is_unread()
    })
}

fn has_other_deal(case: &Case, part: &Topic) -> bool {
    case.known.topics().any(|topic| topic.id != part.id && topic.kind == TopicKind::Price && case.known.deal(topic, case.at).is_some())
}

// ---- without the model

/// Nobody has read the line, and still it is plain: one clear number, and every word of the line is known to belong to it. No list
/// can name all that makes a price another one ("I can't afford", "my brother got", "the fridge in the kitchen"), so it is the
/// other way round, as with a yes: one word more, and nothing is said.
fn without_the_model(case: &Case, found: &mut Found) {
    let seen = case.seen;
    let Some((at, fact)) = seen.numbers().next() else { return };
    let rules = [
        ("late_in_doubt", fact.state != State::Clear || said::unclear(fact).into_iter().any(|(_, holds)| holds)),
        ("late_not", seen.denied().contains(&at)),
        ("late_asked", seen.is_asked(&seen.places[at], seen.holds_a_question())),
    ];
    for (rule, holds) in rules {
        if found.stays_quiet(rule, holds) {
            return;
        }
    }
    taken_back(case, at, found);
    late_price(case, at, fact, found);
}

/// Check 1 alone, for one deal, its word, and a change that is bad for our user.
fn late_price(case: &Case, at: usize, fact: &Fact, found: &mut Found) {
    let (known, seen) = (case.known, case.seen);
    // Without its money a number may be anything.
    if fact.kind != "amount" || fact.unit.is_none() {
        return;
    }
    let amount = in_code(known, fact);
    let is_deal = |deal: &&Deal| deal.value.kind == "amount" && known.in_code(&deal.value).unit == amount.unit;
    let deals: Vec<&Topic> = known.topics_of_file().iter().filter(|topic| known.deal(topic, case.at).as_ref().is_some_and(is_deal)).collect();
    let named = known.named(seen);
    let Some(topic) = named.iter().map(|named| named.topic).find(|topic| deals.iter().any(|deal| deal.id == topic.id)) else { return };
    let number = Counted { fact: at, topic, value: amount, covers: Vec::new() };
    let price = Price::new(case, &number);
    let Some(stands) = price.stands().filter(|stands| *stands != Stands::Same) else { return };
    let is_far = || {
        let size = |worth: Option<&Worth>| worth.and_then(value::number).unwrap_or_default();
        let (agreed, now) = (size(price.agreed().as_ref()), size(Some(&number.value)));
        now * 2.0 < agreed || now > agreed * 2.0
    };
    let rules = [
        ("late_other_words", !is_all_known(seen, at, &named, topic, &[List::Plain, List::Tags])),
        ("late_several_deals", deals.len() > 1),
        ("late_far_away", is_far()),
        ("late_not_bad_for_us", price.is_good(stands) != Some(false)),
    ];
    for (rule, holds) in rules {
        if found.stays_quiet(rule, holds) {
            return;
        }
    }
    price.changed_deal(Act::Offer, found);
}

/// "Sorry, the kitchen is twelve thousand", "fine, twelve thousand": they say the value again that the newest open card stands
/// against, so it goes, also when nobody has read this line. Our own line takes back only our own slip.
fn taken_back(case: &Case, at: usize, found: &mut Found) {
    let (known, seen) = (case.known, case.seen);
    let named = known.named(seen);
    let is_before = |open: &&Open| open.line_id != seen.line.id && known.position(&open.line_id).is_some_and(|line| line < case.at);
    let is_price = |open: &&Open| matches!(open.finding.what, What::Deal { .. } | What::SameCall { .. });
    let is_ours_to_say = |open: &&Open| seen.line.side == Side::Them || is_our_slip(known, open);
    let Some(open) = case.cards.iter().filter(is_before).filter(is_ours_to_say).rfind(is_price) else { return };
    let mut topics = known.topics().filter(|topic| open.finding.is_about(&topic.id));
    let Some(topic) = topics.find(|topic| said::stands_for(known, case.at, at, topic).is_some_and(|value| is_answer(known, &open.finding, &value))) else { return };
    let words = [List::Plain, List::Tags, List::TakesBack, List::Filler, List::No];
    if !found.stays_quiet("late_other_words_in_an_answer", !is_all_known(seen, at, &named, topic, &words)) {
        found.answered.push(open.id.clone());
    }
}

/// Every word of the line belongs to number `at`, to a name of this topic, to one of these lists, or is a yes.
fn is_all_known(seen: &Seen, at: usize, named: &[Named], topic: &Topic, lists: &[List]) -> bool {
    let is_yes = |fact: &Fact| fact.kind == "yesno" && fact.value.as_ref().and_then(|value| value.as_str()) == Some("yes");
    let is_known_yes = |fact: &Fact| lists.contains(&List::TakesBack) && is_yes(fact);
    let mut known = vec![seen.places[at].clone()];
    known.extend(named.iter().filter(|named| topic.id == named.topic.id).map(|named| named.words.clone()));
    // "Right?" hangs on at the end. "The right kitchen" is another one.
    let hangs_on = |at: &Range<usize>| seen.sentence_of(at.start).is_some_and(|sentence| sentence.words.end == at.end);
    known.extend(lists.iter().flat_map(|list| words::find(*list, &seen.words, seen.lang).into_iter().filter(|(at, _)| *list != List::Tags || hangs_on(at))).map(|(at, _)| at));
    known.extend(seen.line.facts.iter().zip(&seen.places).filter(|(fact, _)| is_known_yes(fact)).map(|(_, place)| place.clone()));
    words::are_all_in(0..seen.words.len(), &known)
}
