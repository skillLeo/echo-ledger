//! Which number counts (docs/MADAD_CHECKS.md, section 3), and what a side said for a topic with it.

use std::ops::Range;

use madad_core::text::tokens;
use madad_record::record::{Fact, Side, Topic as Label, Worth};
use serde::{Deserialize, Serialize};

use crate::known::{Known, Named};
use crate::line::Seen;
use crate::look::{Act, Answer, Is, Use};
use crate::pack::{Topic, TopicKind};
use crate::value;
use crate::words::{self, List};

/// What a side said for a topic. "Agreed in the call" lives from it.
#[derive(Clone, PartialEq, Serialize, Deserialize)]
pub struct Said {
    pub line_id: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub fact_id: Option<String>,
    pub side: Side,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub speaker: Option<String>,
    pub topic: Label,
    /// What the line says. A bare number carries the kind and the money it stands for.
    pub value: Worth,
    /// A question ("can it be the fifteenth?"). It is no offer.
    #[serde(default)]
    pub asked: bool,
}

/// A number of a line that counts, for one topic.
pub(crate) struct Counted<'a> {
    /// Its place in `line.facts`.
    pub fact: usize,
    pub topic: &'a Topic,
    pub value: Worth,
    /// All topics this one number pays for, when the line says so.
    pub covers: Vec<&'a Topic>,
}

/// The numbers of line `at` that count by the rules of section 3, and the rules that kept the others back.
pub(crate) fn counted(known: &Known, at: usize) -> (Vec<Counted<'_>>, Vec<&'static str>) {
    let seen = &known.lines[at];
    let Some(answer) = seen.answer() else { return Default::default() };
    let mut kept_back = Vec::new();
    let mut numbers = Vec::new();
    let named = known.named(seen);
    let denied = seen.denied();
    for pointed in answer.facts.iter().filter(|pointed| value::is_number(&seen.line.facts[pointed.fact])) {
        let fact = &seen.line.facts[pointed.fact];
        let covers = known.covered(pointed);
        let own = pointed.topic.as_deref().and_then(|id| known.topic(id));
        // "Everything" has no price of its own: the number belongs to what is in it.
        let has_deal = |topic: &&Topic| known.deal(topic, at).is_some();
        let own_first = own.filter(|topic| topic.holds.is_empty() || has_deal(topic));
        let Some(topic) = own_first.or_else(|| covers.iter().copied().find(has_deal)).or(own).or(covers.first().copied()) else { continue };
        // A topic word beats the first look.
        let is_chosen = |topic: &Topic| own.is_some_and(|own| own.id == topic.id) || covers.iter().any(|covered| covered.id == topic.id);
        let mut others: Vec<&str> = named.iter().filter(|named| !is_chosen(named.topic)).map(|named| named.topic.id.as_str()).collect();
        others.sort_unstable();
        others.dedup();
        let is_other_topic = others.len() == 1 && !named.iter().any(|named| is_chosen(named.topic));
        let rule = if pointed.is != Is::Total {
            Some("not_the_whole_value")
        } else if pointed.when != Use::Now {
            Some("not_now")
        } else if is_other_topic {
            Some("word_of_another_topic")
        } else if denied.contains(&pointed.fact) {
            Some("not")
        } else if fact.kind == "percent" && !is_a_share(known, at, topic) {
            Some("percent_of_a_price")
        } else {
            is_unclear(fact).or_else(|| is_no_price(seen, &named, fact, topic))
        };
        let value = if rule.is_none() { stands_for(known, at, pointed.fact, topic) } else { None };
        match value {
            Some(value) => numbers.push(Counted { fact: pointed.fact, topic, value, covers }),
            None => kept_back.push(rule.unwrap_or("number_of_an_unknown_kind")),
        }
    }
    only_one_each(known, at, &mut numbers, &mut kept_back);
    (numbers, kept_back)
}

/// Whether a percent can be the value of this topic: a payment, something both sides gave a percent to, or what its own name calls a
/// part, a change or a tax. Beside everything else it is only said in the same line ("the website is agreed, the tax is 30
/// percent"), whatever a model makes of it.
fn is_a_share(known: &Known, at: usize, topic: &Topic) -> bool {
    let is_called = |(lang, name): (&String, &String)| [List::Part, List::Change, List::Tax].into_iter().any(|list| !words::find(list, &tokens(name, lang), lang).is_empty());
    let has_percent = || topic.kind != TopicKind::Price && known.deal(topic, at).is_some_and(|deal| deal.value.kind == "percent");
    topic.kind == TopicKind::Payment || has_percent() || topic.names_as_written.iter().any(is_called)
}

fn is_unclear(fact: &Fact) -> Option<&'static str> {
    if fact.range.is_some() {
        Some("range")
    } else if fact.soft {
        Some("roughly")
    } else if !fact.also.is_empty() || !fact.two_meanings.is_empty() {
        Some("two_meanings")
    } else {
        None
    }
}

/// A part, a change, a year or a number beside a phone number is no price.
fn is_no_price(seen: &Seen, named: &[Named], fact: &Fact, topic: &Topic) -> Option<&'static str> {
    let is_bare = fact.kind == "number";
    // "A discount of 900" changes no price when the discount is the topic: then the word is only its name.
    let is_its_name = |at: &Range<usize>| named.iter().any(|named| named.topic.id == topic.id && named.words.start < at.end && at.start < named.words.end);
    let holds = |list: List| words::find(list, &seen.words, seen.lang).iter().any(|(at, _)| !is_its_name(at));
    let number = fact.value.as_ref().and_then(|value| value.as_f64()).unwrap_or_default();
    if is_bare && (1990.0..=2099.0).contains(&number) && number != 2000.0 {
        Some("year")
    } else if is_bare && seen.line.facts.iter().any(|fact| fact.kind == "code") {
        Some("beside_a_phone_number")
    } else if topic.kind == TopicKind::Price && [List::Part, List::Change, List::Sends].into_iter().any(holds) {
        Some("part_or_change")
    } else {
        None
    }
}

/// Several values for one topic in one line: the last one counts when one of them is the deal, or when all are the same.
fn only_one_each(known: &Known, at: usize, numbers: &mut Vec<Counted>, kept_back: &mut Vec<&'static str>) {
    let mut next = 0;
    while let Some(first) = numbers.get(next) {
        let all: Vec<usize> = (0..numbers.len()).filter(|i| numbers[*i].topic.id == first.topic.id).collect();
        let deal = known.deal(first.topic, at).map(|deal| &deal.value);
        let is_clear = all.iter().all(|i| value::same(&numbers[*i].value, &first.value)) || deal.is_some_and(|deal| all.iter().any(|i| value::same(&numbers[*i].value, deal)));
        let keep = if is_clear { all.last().copied() } else { None };
        kept_back.extend(all.iter().filter(|_| keep.is_none()).map(|_| "several_values"));
        for i in all.into_iter().rev().filter(|i| Some(*i) != keep) {
            numbers.remove(i);
        }
        next += usize::from(keep == Some(next));
    }
}

/// The value as a card shows it: money with the code of this file, and a bare number with the kind and the money it stands
/// for. `None`: nobody knows what this number is.
fn stands_for(known: &Known, at: usize, fact: usize, topic: &Topic) -> Option<Worth> {
    let seen = &known.lines[at];
    let money = known.pack.as_ref().map(|pack| &pack.money);
    let place = &seen.places[fact];
    let fact = &seen.line.facts[fact];
    let said = Worth { kind: fact.kind.clone(), value: fact.value.clone(), unit: fact.unit.clone(), per: fact.per.clone(), names: None };
    if fact.kind == "amount" {
        return Some(Worth { unit: said.unit.as_deref().map(|unit| known.money(unit).to_string()), ..said });
    }
    if fact.kind != "number" {
        return value::of(&said).is_some().then_some(said);
    }
    let number = value::number(&said)?;
    // "Four thousand a month": beside a bare number the "per" is a fact of its own.
    let per = seen.sentence_of(place.start).and_then(|sentence| {
        let is_here = |(fact, at): &(&Fact, &Range<usize>)| fact.kind == "per" && sentence.words.contains(&at.start);
        seen.line.facts.iter().zip(&seen.places).find(is_here).and_then(|(fact, _)| fact.value.as_ref()?.as_str().map(str::to_string))
    });
    let Some(like) = known.deal(topic, at).map(|deal| &deal.value).or_else(|| known.said_before(topic, at)) else {
        // Nobody has named a value for it yet. For a price a number is money, for a payment it may as well be a part in percent.
        return match topic.kind {
            TopicKind::Quantity => Some(Worth { per, ..said }),
            TopicKind::Price if number >= 100.0 => match money.and_then(|money| money.get("bare")) {
                Some(bare) => Some(Worth { kind: "amount".into(), unit: Some(bare.clone()), per, ..said }),
                None => Some(Worth { per, ..said }),
            },
            _ => None,
        };
    };
    let size = value::number(like).filter(|_| matches!(like.kind.as_str(), "amount" | "percent" | "number" | "duration"))?;
    let is_near = (size / 10.0..=size * 10.0).contains(&number);
    is_near.then(|| Worth { kind: like.kind.clone(), unit: like.unit.clone(), per, ..said })
}

/// All that line `at` says for its topics, as it is given out.
pub(crate) fn said(known: &Known, at: usize, numbers: &[Counted]) -> Vec<Said> {
    let seen = &known.lines[at];
    let Some(answer) = seen.answer() else { return Vec::new() };
    let is_question = answer.act == Act::Question;
    let say = |topic: &Topic, fact: Option<usize>, value: Worth, words: &Range<usize>| Said {
        line_id: seen.line.id.clone(),
        fact_id: fact.map(|fact| seen.line.facts[fact].id.clone()),
        side: seen.line.side,
        speaker: seen.line.speaker.clone(),
        topic: topic.label(),
        value,
        asked: seen.is_asked(words, is_question),
    };
    let mut all: Vec<Said> = numbers.iter().map(|number| say(number.topic, Some(number.fact), number.value.clone(), &seen.places[number.fact])).collect();
    // What else the number pays for, and what the line puts inside the price or gives for free, is included.
    let named = known.named(seen);
    let covered = numbers.iter().flat_map(|number| number.covers.iter().map(|topic| (*topic, Some(number.fact))));
    let included = included_by(known, seen, answer).into_iter().map(|topic| (topic, None));
    for (topic, fact) in covered.chain(included) {
        if all.iter().any(|said| said.topic.id == topic.id) {
            continue;
        }
        let words = named.iter().find(|named| named.topic.id == topic.id).map(|named| named.words.clone());
        let words = words.or_else(|| fact.map(|fact| seen.places[fact].clone())).unwrap_or(seen.words.len().saturating_sub(1)..seen.words.len());
        all.push(say(topic, None, value::included(), &words));
    }
    all
}

/// What the line puts inside a price. A mere question puts nothing there, whatever the first look makes of it.
fn included_by<'a>(known: &'a Known, seen: &Seen, answer: &Answer) -> Vec<&'a Topic> {
    if answer.when != Use::Now || !may_say(known, seen) {
        return Vec::new();
    }
    answer.includes.iter().filter_map(|id| known.topic(id)).collect()
}

/// Whether a line needs the first look (section 2). Most lines stop here. A question of the other side needs it also when it says
/// nothing for a topic: its answer may stand in the file.
pub(crate) fn matters(known: &Known, seen: &Seen) -> bool {
    may_say(known, seen) || (seen.line.side == Side::Them && seen.holds_a_question())
}

/// Whether a line can say something for a topic: with a number, with a topic beside "included" or "for free", or with their word
/// for something that is not in the price.
fn may_say(known: &Known, seen: &Seen) -> bool {
    if seen.numbers().next().is_some() {
        return true;
    }
    let named = known.named(seen);
    if named.is_empty() {
        return false;
    }
    let beside = |list: List| {
        let sentence_of = |word: usize| seen.sentence_of(word).map(|sentence| sentence.words.start);
        words::find(list, &seen.words, seen.lang).iter().any(|(at, _)| named.iter().any(|named| sentence_of(named.words.start) == sentence_of(at.start)))
    };
    beside(List::Included) || beside(List::ForFree) || (seen.line.side == Side::Them && named.iter().any(|named| named.topic.apart.is_some()))
}
