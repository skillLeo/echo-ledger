//! Which number counts (docs/MADAD_CHECKS.md, section 3), and what a side said for a topic with it.

use std::cell::LazyCell;
use std::ops::Range;

use madad_core::text::tokens;
use madad_days::said::{When, fact as day_of};
use madad_record::record::{Fact, Side, State, Topic as Label, Worth};
use serde::{Deserialize, Serialize};
use serde_json::json;

use crate::known::{Known, Named};
use crate::line::Seen;
use crate::look::{Act, Answer, Is, Pointed, Use};
use crate::pack::{Topic, TopicKind};
use crate::quiet::{self, quiet_when};
use crate::rules;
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
    /// What the line does, in the word of the first look: `offer`, `refuse`, `accept` and so on. "Four thousand is too little for
    /// us" says a value too, and it is no offer.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub act: Option<String>,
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

/// A number for a topic that cannot be used: nobody knows what it is, or it is a range, "around" something or has two meanings. It
/// stands in the line all the same, so what is left beside it is not the whole of what was said: "nine, ten thousand riyals".
struct Open<'a> {
    fact: usize,
    topic: &'a Topic,
    value: Option<Worth>,
}

/// "Per" of a price for one of many.
pub(crate) const PIECE: &str = "piece";

/// The rules of `unclear`.
const UNCLEAR: [&str; 3] = ["range", "roughly", "two_meanings"];

/// The numbers of line `at` that count by the rules of section 3, and the rules that kept the others back.
pub(crate) fn counted(known: &Known, at: usize) -> (Vec<Counted<'_>>, Vec<&'static str>) {
    counted_beside(known, at, &|_| None)
}

/// The same with the words that say on which side of a number the value lies: "more than", "at most". Such a number is no price,
/// but a limit, and for the caller neither these words nor a "not" nor an "around" keep it back.
pub(crate) fn counted_beside<'a>(known: &'a Known, at: usize, side: &dyn Fn(usize) -> Option<Range<usize>>) -> (Vec<Counted<'a>>, Vec<&'static str>) {
    let seen = &known.lines[at];
    let Some(answer) = seen.answer() else { return Default::default() };
    let mut kept_back = Vec::new();
    let mut numbers = Vec::new();
    let mut open = Vec::new();
    let named = known.named(seen);
    let denied = seen.denied();
    let is_of_the_past = LazyCell::new(|| is_of_the_past(seen));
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
        // "Fifty. Can it be live on the fifteenth?": the day is what "live" is about.
        let sentence = |word: usize| seen.sentence_of(word).map(|sentence| sentence.words.start);
        let has_its_own = |named: &Named| {
            let place = sentence(named.words.start);
            let is_there = |other: &Pointed| other.topic.as_ref() == Some(&named.topic.id) && sentence(seen.places[other.fact].start) == place;
            place != sentence(seen.places[pointed.fact].start) && answer.facts.iter().any(is_there)
        };
        let mut others: Vec<&str> = named.iter().filter(|named| !is_chosen(named.topic) && !has_its_own(named)).map(|named| named.topic.id.as_str()).collect();
        others.sort_unstable();
        others.dedup();
        // "How long for the photos? You said two weeks after the event": a time is no price of the event.
        // "Can we put up 44 panels for the same money?": the word is the name of the panels and of their price, and a bare number that counts
        // them is none of the two prices.
        let is_a_count = topic.kind == TopicKind::Quantity && fact.kind == "number";
        let could_be_its = |id: &&str| known.topic(id).is_none_or(|other| known.deal(other, at).is_none_or(|deal| deal.value.kind == fact.kind || matches!(fact.kind.as_str(), "number" | "percent")) && !(is_a_count && other.kind == TopicKind::Price));
        others.retain(could_be_its);
        let is_other_topic = others.len() == 1 && !named.iter().any(|named| is_chosen(named.topic));
        let rules = [
            ("in_doubt", fact.state != State::Clear),
            ("not_the_whole_value", !is_the_whole(known, at, pointed, topic) || is_a_sum(known, at, pointed, topic)),
            ("not_now", pointed.when != Use::Now),
            ("word_of_another_topic", is_other_topic),
            ("not", denied.contains(&pointed.fact) && side(pointed.fact).is_none()),
            ("refused", refused(known, at, pointed.fact).is_some()),
            ("percent_of_a_price", fact.kind == "percent" && !is_a_share(known, at, topic)),
            ("day_in_the_past", fact.kind == "date" && *is_of_the_past),
        ];
        let is_rough = |rule: &(&str, bool)| rule.0 != "roughly" || side(pointed.fact).is_none();
        let mut rules = rules.into_iter().chain(unclear(fact).into_iter().filter(is_rough)).chain(no_price(known, at, &named, pointed.fact, topic, side(pointed.fact)));
        if let Some((rule, _)) = rules.find(|(rule, holds)| quiet_when(rule, *holds)) {
            kept_back.push(rule);
            if UNCLEAR.contains(&rule) {
                open.push(Open { fact: pointed.fact, topic, value: stands_for(known, at, pointed.fact, topic) });
            }
            continue;
        }
        // Nobody has agreed a price for it: "35 a box" and then "140 for the four boxes" is no other price.
        let of_a_piece = |value: Worth| if pointed.is == Is::Unit && value.per.is_none() && known.deal(topic, at).is_none() { Worth { per: Some(PIECE.into()), ..value } } else { value };
        match stands_for(known, at, pointed.fact, topic).map(of_a_piece) {
            Some(value) if quiet_when("for_another_time", is_for_another_time(known, at, topic, &value)) => kept_back.push("for_another_time"),
            Some(value) if quiet_when("another_value_in_doubt", seen.has_a_rival(pointed.fact, &value.kind)) => kept_back.push("another_value_in_doubt"),
            Some(value) => numbers.push(Counted { fact: pointed.fact, topic, value, covers }),
            None => {
                kept_back.push("number_of_an_unknown_kind");
                open.push(Open { fact: pointed.fact, topic, value: None });
            }
        }
    }
    only_one_each(known, at, &mut numbers, &open, &mut kept_back);
    (numbers, kept_back)
}

/// "The launch was on the 25th." In "we said from the start that it was the 25th" the day may still be ahead.
fn is_of_the_past(seen: &Seen) -> bool {
    // How long the longest word of the past is that covers each word of the line: found once, however often it is said.
    let mut past = vec![0; seen.words.len()];
    for word in words::places(&[List::Past], &seen.words, seen.lang) {
        past[word.clone()].iter_mut().for_each(|longest| *longest = word.len().max(*longest));
    }
    let is_told = words::places(&[List::Agreed], &seen.words, seen.lang).any(|told| past[told.clone()].iter().all(|longest| *longest < told.len()));
    past.iter().any(|longest| *longest > 0) && !is_told && quiet::what_was_said(seen).is_empty()
}

/// The number is the whole value of the topic. "A chair is 135 riyals", when the file has a price for one chair, is one too. Of a
/// thing with one price for all of it, or with a price a month, nobody knows what one piece costs. The most or the least that our
/// user takes is a value of it too.
pub(crate) fn is_the_whole(known: &Known, at: usize, pointed: &Pointed, topic: &Topic) -> bool {
    let per = known.lines[at].line.facts[pointed.fact].per.as_deref();
    // Without a deal a price of one piece is only news of its own: later in the call they may name another one.
    let has_a_piece = || known.deal(topic, at).map_or(topic.kind == TopicKind::Price, |deal| deal.value.per.as_deref() == Some(PIECE));
    matches!(pointed.is, Is::Total | Is::Limit) || (pointed.is == Is::Unit && has_a_piece() && per.is_none_or(|per| per == PIECE))
}

/// So many words may stand between "send" and what is sent: "send you right now the first 2,000".
const SENT_WITHIN: usize = 5;

/// "Two trips are 3,800, 1,900 a trip as always": the agreed price stands beside it as the price of one, so this is what several cost.
fn is_a_sum(known: &Known, at: usize, pointed: &Pointed, topic: &Topic) -> bool {
    let Some(deal) = known.deal(topic, at).map(|deal| known.in_code(&deal.value)) else { return false };
    let is_the_deal = |fact: usize| stands_for(known, at, fact, topic).is_some_and(|value| value::same(&value, &deal));
    let is_of_one = |other: &Pointed| other.fact != pointed.fact && other.is == Is::Unit && other.topic == pointed.topic && is_the_deal(other.fact);
    pointed.is == Is::Total && known.lines[at].answer().is_some_and(|answer| answer.facts.iter().any(is_of_one))
}

/// So many words may stand between a "not" and its "forget": "don't you ever forget".
const NOT_BEFORE_IT: usize = 2;

/// They name a number only because they do not take it, or perhaps they do.
#[derive(Clone, Copy, Debug)]
pub(crate) struct Refusal {
    /// The whole line only refuses this number: "4,500 riyals is too much for me". What they want is what it was before. "4,500 is a lot but
    /// I will pay it" and "4,500 is too much but I like your work" are not: no code can tell the two apart. Such a number says nothing and
    /// answers nothing, and all it does is take an older price off the screen, because it may be the newer one.
    pub is_sure: bool,
    pub by: By,
}

/// The word that refuses it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum By {
    /// "No, 4,500", to a number of ours.
    No,
    /// "4,500 is too much"
    TooMuch,
    /// "forget the 4,500", "4,500 is wrong": when it was their own price, they take it back.
    TakenBack,
}

/// "Too much", "impossible" and "we can't pay you" that belong to the number say so whatever the first look makes of the line, and before
/// anybody has read it. A plain no to a number of ours does it only when the first look calls the line a refusal.
pub(crate) fn refused(known: &Known, at: usize, fact: usize) -> Option<Refusal> {
    let seen = &known.lines[at];
    let act = seen.answer().map(|answer| answer.act);
    // This comes first, because everything below reads the whole line again for each of its numbers.
    if seen.line.side != Side::Them || !matches!(act, None | Some(Act::Refuse | Act::Statement | Act::Question)) {
        return None;
    }
    let place = &seen.places[fact];
    let topic = seen.answer().and_then(|answer| answer.facts.iter().find(|pointed| pointed.fact == fact)?.topic.as_ref());
    let named = known.named(seen);
    let is_one_topic = named.windows(2).all(|two| two[0].topic.id == two[1].topic.id);
    let is_its_own = |name: &Named| topic.map_or(is_one_topic, |topic| name.topic.id == *topic);
    // "5,000 is too much, what is your best price?", and not "…, can you do the app for less?"
    let better_price = seen.asks_for_a_better_price(place).filter(|from| named.iter().all(|name| name.words.start < *from || is_its_own(name)));
    let can_refuse = matches!(act, None | Some(Act::Refuse | Act::Statement)) || (act == Some(Act::Question) && better_price.is_some());
    if !can_refuse || rules::is_a_limit(seen, fact) {
        return None;
    }
    let is_a_no = act == Some(Act::Refuse);
    let clause = seen.clause(place);
    // A line may be of any length: every list is read once, and no word of it is compared with all others.
    let count = seen.words.len();
    let places = |lists: &[List]| -> Vec<Range<usize>> { words::places(lists, &seen.words, seen.lang).collect() };
    let marks = |lists: &[List]| words::marks(count, places(lists));
    // "135 riyals because wood is expensive", "4,500 the app is too expensive": the word belongs to something else.
    let mut ties = marks(&[List::Plain, List::Links, List::Fee]);
    named.iter().filter(|name| is_its_own(name)).for_each(|name| ties[name.words.clone()].fill(true));
    let reach = (place.end..clause.end).find(|word| !ties[*word]).unwrap_or(clause.end);
    let is_tied = |word: &Range<usize>| (place.end..=reach).contains(&word.start) && word.start < clause.end;
    let is_before = |word: &Range<usize>| word.end == place.start;
    let (rejected, judges, nos) = (places(&[List::Rejected]), places(&[List::Judges]), marks(&[List::No]));
    let judged = words::marks(count, judges.iter().cloned());
    // "4,500 زیادہ نہیں": in Urdu the "not" of the word stands behind it.
    let is_turned_at = |word: &Range<usize>| nos.get(word.end) == Some(&true) && !seen.begins_a_part(word.end);
    let is_too_much = rejected.iter().any(|word| is_tied(word) && judged[word.clone()].contains(&true)) || judges.iter().any(|judge| is_tied(judge) && is_turned_at(judge));
    // Not "4,500 I can't pay more", and not "that is wrong, it is 4,500". "4,500 won't work for me" ends with the refusal too.
    let beside = marks(&[List::BesideARefusal]);
    let its_end = (place.end..clause.end).rev().take_while(|word| beside[*word]).last().unwrap_or(clause.end);
    let is_the_last_word = |word: &Range<usize>| is_tied(word) && (its_end..=clause.end).contains(&word.end);
    // "You can't pay 4,500" is no "we can't", and "I won't forget the 4,500", "let's not forget it" no "forget".
    let not_theirs = places(&[List::NotTheirNo]);
    let is_kept = |word: &Range<usize>| seen.every_not().any(|not| clause.contains(&not.start) && not.end <= word.start && word.start - not.end <= NOT_BEFORE_IT && !nos[not.start]);
    let mut befores = places(&[List::RefusedBefore]);
    befores.retain(|word| is_before(word) && !not_theirs.iter().any(|you| you.end == word.start));
    befores.extend(places(&[List::Forget]).into_iter().filter(|word| is_before(word) && !is_kept(word)));
    // "Can you go higher than 4,500?", "No, 4,500": to a number that we only asked for a plain no is never sure.
    let (by, is_plain) = if places(&[List::RefusedBehind]).iter().any(is_the_last_word) || !befores.is_empty() {
        (By::TakenBack, true)
    } else if is_too_much {
        (By::TooMuch, true)
    } else {
        match our_number(known, at, fact, topic).filter(|_| is_a_no)? {
            Ours::Said => (By::No, true),
            Ours::Asked => (By::No, false),
        }
    };
    // One word more, and it may be anything: "but", "I'll pay it", "if", "that much we can't pay, 4,500". In front of the number only a
    // "no" is sure: with "so now it's" or the name of the thing it is a price first of all.
    let is_right_behind_it = !befores.is_empty() && !seen.begins_a_part(place.start);
    let mut front = marks(if is_right_behind_it { &[List::No, List::BesideARefusal] } else { &[List::No] });
    befores.iter().filter(|_| is_right_behind_it).for_each(|word| front[word.clone()].fill(true));
    let mut behind = marks(&[List::Rejected, List::RefusedBehind, List::BesideARefusal, List::No, List::Filler]);
    behind.iter_mut().zip(&ties).for_each(|(is, tie)| *is |= *tie);
    // "Is it a lot? No.", "زیادہ نہیں": the word itself is taken back.
    let is_turned = (better_price.is_none() && seen.holds_a_question()) || rejected.iter().chain(&judges).any(is_turned_at);
    let is_all = front[..place.start].iter().chain(&behind[place.end..better_price.unwrap_or(count)]).all(|is| *is);
    Some(Refusal { is_sure: is_plain && is_all && !is_turned, by })
}

/// How we named a number that they refuse.
enum Ours {
    Said,
    /// "Would 4,500 work for you?" offers it, and "is 4,500 the most you can pay?" does not. No code can tell the two apart.
    Asked,
}

/// Our newest number for the same thing, when it is this one. In a line of ours that nobody has read it may be for this one. What we deny
/// is none, and neither is what we only ask back ("is it 3,500 now?") or ask them to go beyond ("can you pay more than 3,500?").
fn our_number(known: &Known, at: usize, fact: usize, topic: Option<&String>) -> Option<Ours> {
    let number = &known.lines[at].line.facts[fact];
    let ours = |before: &Seen| {
        let is_no_offer = |fact: usize| quiet::is_about_what_was_said(before, fact) || rules::is_a_limit(before, fact);
        let how = |is_asked: bool| if is_asked { Ours::Asked } else { Ours::Said };
        if before.answer().is_some() {
            let its_fact = |said: &Said| before.line.facts.iter().position(|own| Some(&own.id) == said.fact_id.as_ref());
            let mut same = before.said.iter().filter(|said| topic == Some(&said.topic.id) && !(said.asked && its_fact(said).is_none_or(is_no_offer))).peekable();
            same.peek()?;
            return Some(same.find(|said| said.value.value == number.value).map(|said| how(said.asked)));
        }
        let denied = before.denied();
        let is_asked = |at: usize| before.is_asked(&before.places[at], false);
        let mut same = before.numbers().filter(|(at, ours)| ours.kind == number.kind && ours.value == number.value && !denied.contains(at) && !(is_asked(*at) && is_no_offer(*at)));
        same.next().map(|(at, _)| Some(how(is_asked(at))))
    };
    known.lines[..at].iter().rev().filter(|before| before.line.side == Side::Me).find_map(ours).flatten()
}

/// Whether a percent can be the value of this topic: a payment, something both sides gave a percent to, or what its own name calls a
/// part, a change or a tax. Beside everything else it is only said in the same line ("the website is agreed, the tax is 30
/// percent"), whatever a model makes of it.
fn is_a_share(known: &Known, at: usize, topic: &Topic) -> bool {
    let is_called = |(lang, name): (&String, &String)| [List::Part, List::Change, List::Tax].into_iter().any(|list| !words::find(list, &tokens(name, lang), lang).is_empty());
    let has_percent = || topic.kind != TopicKind::Price && known.deal(topic, at).is_some_and(|deal| deal.value.kind == "percent");
    topic.kind == TopicKind::Payment || has_percent() || topic.names_as_written.iter().any(is_called)
}

/// The number itself leaves open what it is.
pub(crate) fn unclear(fact: &Fact) -> [(&'static str, bool); 3] {
    [("range", fact.range.is_some()), ("roughly", fact.soft), ("two_meanings", !fact.also.is_empty() || !fact.two_meanings.is_empty())]
}

/// A part, a change, a year or a number beside a phone number is no price.
pub(crate) fn no_price(known: &Known, line: usize, named: &[Named], at: usize, topic: &Topic, side: Option<Range<usize>>) -> [(&'static str, bool); 3] {
    let seen = &known.lines[line];
    let (fact, place) = (&seen.line.facts[at], &seen.places[at]);
    let is_bare = fact.kind == "number";
    // "A discount of 900" changes no price when the discount is the topic: then the word is only its name.
    let is_its_name = |at: &Range<usize>| named.iter().any(|named| named.topic.id == topic.id && named.words.start < at.end && at.start < named.words.end);
    let is_its_side = |at: &Range<usize>| side.as_ref().is_some_and(|side| side.start < at.end && at.start < side.end);
    // "5,000 riyals, 50% in advance", when 5,000 is the agreed price: this word belongs to the percent. Of another number nobody
    // knows it, it may be the advance itself.
    let is_agreed = || known.deal(topic, line).zip(stands_for(known, line, at, topic)).is_some_and(|(deal, value)| value::same(&known.in_code(&deal.value), &value));
    let between = |a: &Range<usize>, b: &Range<usize>| a.start.max(b.start).saturating_sub(a.end.min(b.end));
    let is_of_a_percent = |word: &Range<usize>| {
        let mut percents = seen.numbers().filter(|(other, fact)| *other != at && fact.kind == "percent").map(|(other, _)| between(&seen.places[other], word));
        percents.any(|words| words <= 1 && words < between(place, word))
    };
    // "5,000 riyals, 50 percent now and the rest on Thursday": they only say how they pay it. With "is too much" behind it they say no yes.
    let (is_agreed, shares) = (LazyCell::new(is_agreed), LazyCell::new(|| if seen.holds(List::Rejected) || seen.holds(List::RefusedBehind) { vec![false; seen.words.len()] } else { seen.shares_of(at) }));
    // "I'm putting in the second day at 2,700 and sending the order up": an offer of all of it, and something else is sent. "I can send
    // 2,000 today" sends the money, whatever the first look makes of the line: the word stands right before the number, in Urdu behind it.
    let is_offered = seen.act().is_some_and(|(act, _)| matches!(act, Act::Offer | Act::Accept));
    let is_beside = |word: &Range<usize>| (word.end <= place.start && place.start - word.end <= SENT_WITHIN && seen.clause(place).contains(&word.start)) || (seen.lang == "ur" && word.start == place.end);
    // "I can send today, 2,000 riyals for the website": nothing is named that is sent, so it is the money behind the comma.
    let is_day = |word: usize| seen.line.facts.iter().zip(&seen.places).any(|(fact, at)| matches!(fact.kind.as_str(), "date" | "day" | "weekday" | "time" | "month") && at.contains(&word));
    let beside_the_sending = LazyCell::new(|| words::marks(seen.words.len(), words::places(&[List::Filler, List::Plain, List::CallsYou, List::AsksFor], &seen.words, seen.lang)));
    let is_same_sentence = |word: &Range<usize>| seen.sentence_of(place.start).is_some_and(|sentence| sentence.words.contains(&word.start));
    let is_right_before = |word: &Range<usize>| {
        let own = seen.clause(place);
        own.start == place.start && word.end <= own.start && seen.clause(word).end == own.start && is_same_sentence(word) && (word.end..own.start).all(|word| is_day(word) || beside_the_sending[word])
    };
    let sends_it = |list: List, word: &Range<usize>| list != List::Sends || !is_offered || is_beside(word) || is_right_before(word);
    let is_of_a_part = |list: List, word: &Range<usize>| list != List::Change && *is_agreed && ((list == List::Part && is_of_a_percent(word)) || shares[word.start]);
    // The first look has called the number the whole value. A word takes that back only in the same part of the sentence: "I put six
    // thousand on it, you just sign it and send it back" sends no money.
    // "Give us a discount on the website, 1,000 riyals": a part that holds nothing but the number belongs to the words around it.
    let small = words::marks(seen.words.len(), words::places(&[List::Filler, List::Plain, List::CallsYou], &seen.words, seen.lang));
    let says_more = |clause: &Range<usize>| clause.clone().any(|word| !place.contains(&word) && !small[word]);
    let clause = Some(seen.clause(place)).filter(says_more).or_else(|| seen.sentence_of(place.start).map(|sentence| sentence.words.clone())).unwrap_or_default();
    let is_here = |at: &Range<usize>| seen.answer().is_none() || (clause.start <= at.start && at.end <= clause.end);
    // How it is paid in parts may stand anywhere in the line. That something is sent ("I'll send it. And do the website for 4,000")
    // may be about anything, so it has to stand beside the number.
    let sent = LazyCell::new(|| words::marks(seen.words.len(), words::places(&[List::Sends], &seen.words, seen.lang)));
    let is_of_parts = |list: List, at: &Range<usize>| list == List::Part && !sent[at.clone()].contains(&true);
    let holds = |list: List| words::find(list, &seen.words, seen.lang).iter().any(|(at, _)| sends_it(list, at) && (is_of_parts(list, at) || is_here(at) || (list == List::Sends && is_right_before(at))) && !is_its_name(at) && !is_its_side(at) && !is_of_a_part(list, at));
    let number = fact.value.as_ref().and_then(|value| value.as_f64()).unwrap_or_default();
    [
        ("year", is_bare && (1990.0..=2099.0).contains(&number) && number != 2000.0),
        ("beside_a_phone_number", is_bare && seen.line.facts.iter().any(|fact| fact.kind == "code")),
        ("part_or_change", topic.kind == TopicKind::Price && [List::Part, List::Change, List::Sends].into_iter().any(holds)),
    ]
}

/// Several values for one topic in one line: the last one counts when one of them is the deal, or when all are the same. "Twelve or
/// ten?" says neither of the two.
fn only_one_each(known: &Known, at: usize, numbers: &mut Vec<Counted>, open: &[Open], kept_back: &mut Vec<&'static str>) {
    let seen = &known.lines[at];
    let nos = words::find(List::No, &seen.words, seen.lang);
    let mut next = 0;
    while let Some(first) = numbers.get(next) {
        let all: Vec<usize> = (0..numbers.len()).filter(|i| numbers[*i].topic.id == first.topic.id).collect();
        let last = all.last().map(|i| numbers[*i].fact);
        // "Three, no, four thousand": the first one is taken back. "Three, no more than four thousand" takes nothing back.
        let is_taken_back = |open: &&Open| last.is_some_and(|last| nos.iter().any(|(no, _)| seen.places[open.fact].end <= no.start && no.end == seen.places[last].start));
        let beside: Vec<&Open> = open.iter().filter(|open| open.topic.id == first.topic.id && !is_taken_back(open)).collect();
        let deal = known.deal(first.topic, at).map(|deal| known.in_code(&deal.value));
        let is_deal = |value: &Worth| deal.as_ref().is_some_and(|deal| value::same(value, deal));
        let has_deal = all.iter().any(|i| is_deal(&numbers[*i].value)) || beside.iter().any(|open| open.value.as_ref().is_some_and(is_deal));
        let is_clear = has_deal || all.iter().all(|i| value::same(&numbers[*i].value, &first.value));
        let is_beside_an_open_one = !beside.is_empty() && !(has_deal && beside.iter().all(|open| Some(open.fact) < last));
        let facts: Vec<usize> = all.iter().map(|i| numbers[*i].fact).chain(beside.iter().map(|open| open.fact)).collect();
        let rules = [("this_or_that", is_this_or_that(&known.lines[at], &facts)), ("several_values", !is_clear), ("beside_an_open_number", is_beside_an_open_one)];
        let rule = rules.into_iter().find(|(rule, holds)| quiet_when(rule, *holds)).map(|(rule, _)| rule);
        let keep = if rule.is_some() { None } else { all.last().copied() };
        kept_back.extend(all.iter().filter_map(|_| rule));
        for i in all.into_iter().rev().filter(|i| Some(*i) != keep) {
            numbers.remove(i);
        }
        next += usize::from(keep == Some(next));
    }
}

/// An "or" stands between two of these facts.
fn is_this_or_that(seen: &Seen, facts: &[usize]) -> bool {
    let places = || facts.iter().map(|fact| &seen.places[*fact]);
    let (Some(from), Some(to)) = (places().map(|place| place.end).min(), places().map(|place| place.start).max()) else { return false };
    words::find(List::Or, &seen.words, seen.lang).iter().any(|(at, _)| from <= at.start && at.end <= to)
}

/// What was agreed is a price a month, and this line speaks of two weeks, of a year or of a day without a "per" at its number:
/// nobody can compare the two.
fn is_for_another_time(known: &Known, at: usize, topic: &Topic, value: &Worth) -> bool {
    let seen = &known.lines[at];
    let Some(per) = known.deal(topic, at).and_then(|deal| deal.value.per.as_deref()) else { return false };
    let is_other = |fact: &Fact| fact.kind == "duration" || (fact.kind == "per" && fact.value.as_ref().and_then(|value| value.as_str()) != Some(per));
    value.per.is_none() && (seen.line.facts.iter().any(is_other) || seen.holds(List::Times))
}

/// The value as a card shows it: money with the code of this file, and a bare number with the kind and the money it stands
/// for. `None`: nobody knows what this number is, because it is less than a tenth of the deal or more than ten times as much.
pub(crate) fn stands_for(known: &Known, at: usize, fact: usize, topic: &Topic) -> Option<Worth> {
    let seen = &known.lines[at];
    let money = known.pack.as_ref().map(|pack| &pack.money);
    let place = &seen.places[fact];
    let fact = &seen.line.facts[fact];
    let deal = known.deal(topic, at).map(|deal| &deal.value);
    let said = Worth { kind: fact.kind.clone(), value: fact.value.clone(), unit: fact.unit.clone(), per: fact.per.clone(), names: None };
    if deal.is_some_and(|deal| value::is_out_of_reach(known, deal, &said)) {
        return None;
    }
    if fact.kind == "amount" {
        // "دوسرے دن کے دو ہزار": the day is the name of what is paid, and no "a day".
        let time = |per: &str| -> &[&str] {
            match per {
                "day" => &["day", "يوم", "اليوم", "دن", "din"],
                "week" => &["week", "اسبوع", "الاسبوع", "هفته", "هفتي", "hafta", "hafte"],
                "month" => &["month", "شهر", "الشهر", "مهينه", "مهيني", "mahina", "mahine"],
                "year" => &["year", "سنه", "السنه", "سال", "saal"],
                _ => &[],
            }
        };
        let names_a_time = |name: &Range<usize>| said.per.as_deref().is_some_and(|per| seen.words[name.clone()].iter().any(|word| time(per).contains(&word.word.as_str())));
        let is_beside = |name: &Range<usize>| name.start < place.end && place.start <= name.end + 1 && names_a_time(name);
        let is_its_name = || known.named(seen).iter().any(|named| named.topic.id == topic.id && is_beside(&named.words));
        let has_a_time = || deal.or_else(|| known.said_before(topic, at)).is_some_and(|like| like.per.is_some());
        let said = if said.per.is_some() && !has_a_time() && is_its_name() { Worth { per: None, ..said } } else { said };
        return Some(Worth { unit: said.unit.as_deref().map(|unit| known.money(unit).to_string()), ..said });
    }
    if fact.kind == "date" {
        return Some(with_its_year(known, seen, said));
    }
    // "Ten hours", when the file says 8 and calls it "Hours of photography": the word behind the number is the name of what is counted.
    let is_its_unit = |unit: &str| topic.names_as_written.get("en").is_some_and(|name| tokens(name, "en").iter().any(|word| word.word.strip_suffix('s').unwrap_or(&word.word) == unit));
    if fact.kind == "duration" && deal.is_some_and(|deal| deal.kind == "number") && fact.unit.as_deref().is_some_and(is_its_unit) {
        return Some(Worth { kind: "number".into(), unit: None, ..said });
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
    let Some(like) = deal.or_else(|| known.said_before(topic, at)) else {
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
    let as_said = || Worth { kind: like.kind.clone(), unit: like.unit.clone(), per: per.clone(), ..said.clone() };
    if value::is_near(size, number) {
        return Some(known.in_code(&as_said()));
    }
    // "Seventeen it is", when 18,000 was agreed. In "three, four thousand" the thousand is said for both.
    let sentence = seen.sentence_of(place.start)?;
    let is_alone = seen.numbers().filter(|(fact, _)| sentence.words.contains(&seen.places[*fact].start)).count() == 1;
    let whole = value::as_a_short_one(size, number).filter(|_| is_alone && like.kind == "amount")?;
    Some(known.in_code(&Worth { value: Some(value::plain(whole)), ..as_said() }))
}

/// "The fifteenth" with the month and the year it means on the day of the call, for the one who says it. As it was said when that is
/// not sure.
fn with_its_year(known: &Known, seen: &Seen, date: Worth) -> Worth {
    let country = known.call().and_then(|call| if seen.line.side == Side::Me { &call.sides.me } else { &call.sides.them }.country.as_deref());
    let day = known.today(seen.line.start_ms).zip(date.value.as_ref()).map(|(today, value)| day_of(&date.kind, value, date.unit.as_deref(), today, country));
    match day.map(|day| (day.when, day.open)) {
        Some((When::Day(day), false)) => {
            let (year, month, day) = day.ymd();
            Worth { value: Some(json!({"day": day, "month": month, "year": year})), ..date }
        }
        _ => date,
    }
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
        asked: fact.map_or_else(|| seen.is_asked(words, is_question), |fact| seen.is_wanted(fact, is_question)),
        act: Some(answer.act.word().to_owned()),
    };
    let mut all: Vec<Said> = numbers.iter().map(|number| say(number.topic, Some(number.fact), number.value.clone(), &seen.places[number.fact])).collect();
    // What else the number pays for, and what the line puts inside the price or gives for free, is included.
    let named = known.named(seen);
    let covered = numbers.iter().flat_map(|number| number.covers.iter().map(|topic| (*topic, Some(number.fact))));
    let included = included_by(known, seen, answer).unwrap_or_default().into_iter().map(|topic| (topic, None));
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

/// What the line puts inside a price. A mere question puts nothing there, and neither does "not included", whatever the first look
/// makes of it. `Err`: the rule that keeps it out.
pub(crate) fn included_by<'a>(known: &'a Known, seen: &Seen, answer: &Answer) -> Result<Vec<&'a Topic>, &'static str> {
    let for_free = words::find(List::ForFree, &seen.words, seen.lang);
    // بدون is "without", and بدون مقابل is "for free".
    let is_free = |at: &Range<usize>| for_free.iter().any(|(free, _)| free.start < at.end && at.start < free.end);
    let is_out = words::find(List::NotIncluded, &seen.words, seen.lang).iter().any(|(at, _)| !is_free(at));
    if answer.includes.is_empty() || !may_say(known, seen) {
        return Ok(Vec::new());
    }
    for (rule, holds) in [("inside_another_story", answer.when != Use::Now), ("not_included", is_out)] {
        if quiet_when(rule, holds) {
            return Err(rule);
        }
    }
    Ok(answer.includes.iter().filter_map(|id| known.topic(id)).collect())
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
