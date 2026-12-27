//! When a card stays away although its check is right (docs/MADAD_CHECKS.md, section 8). Which card stands on the screen, one at a
//! time, is the part of the recording app.
//!
//! A person hears of one thing once: of a topic, a promise, a rule, a day or a word. A new value changes the open card. When it
//! is closed, also with "not important", only a value still farther away from the deal is worth another one. And a value is no
//! news while it is only asked for: our user is about to answer, and his yes makes it one.

use std::collections::HashSet;
use std::ops::Range;

use madad_core::text::Token;
use madad_record::input::Reason;
use madad_record::record::{Fact, Side, Worth};

use crate::card::{Finding, What};
use crate::checks::Tap;
use crate::known::Known;
use crate::line::{Seen, Sentence};
use crate::look::{Act, Use};
use crate::value;
use crate::words::{self, List};

/// So many lines of talk behind a question, and one of them is its answer, when that is a yes alone.
const ANSWERED_WITHIN: usize = 2;

/// Whoever goes on so soon is still in the same breath.
const GOES_ON_WITHIN_MS: u64 = 4_000;

/// Whether a rule keeps a check quiet. Every such rule comes through here under its own name, so that a test can take out one of
/// them and see which dialogue goes wrong.
pub(crate) fn quiet_when(rule: &'static str, holds: bool) -> bool {
    #[cfg(test)]
    if LEFT_OUT.get() == Some(rule) {
        return false;
    }
    #[cfg(test)]
    MET.with_borrow_mut(|met| *met.entry(rule).or_default() |= holds);
    let _ = rule;
    holds
}

#[cfg(test)]
thread_local! {
    /// The one rule that a test has taken out.
    pub(crate) static LEFT_OUT: std::cell::Cell<Option<&'static str>> = const { std::cell::Cell::new(None) };
    /// Every rule that was asked, and whether it held.
    pub(crate) static MET: std::cell::RefCell<std::collections::BTreeMap<&'static str, bool>> = const { std::cell::RefCell::new(std::collections::BTreeMap::new()) };
}

/// The cards of this call, and what our user said to them.
#[derive(Default)]
pub(crate) struct Quiet {
    kept: Vec<Kept>,
}

/// What a card is about. Checks 1 to 3 speak about the same thing when they name the same topics.
#[derive(Clone, PartialEq)]
enum About {
    Topics(Vec<String>),
    Day(String),
    Promise(Side, String),
    Rule(String),
    Words(String),
}

/// The newest card about one thing.
struct Kept {
    about: About,
    id: String,
    check: u8,
    /// Its line, or the later one that answered it, in the order of speech. What was said before that is no news.
    line: (u64, u32),
    /// The value that the first card about it compared with.
    from: Option<Worth>,
    now: Option<Worth>,
    /// The user has seen it.
    is_shown: bool,
    is_open: bool,
    /// It had to go for a number that may be the newer one. When it stands again, or the newer one comes, it is the same card.
    is_away: bool,
    /// How far from `from` the farthest value was that the user has seen.
    farthest: Option<f64>,
    tapped: Option<Tap>,
}

fn order(seen: &Seen) -> (u64, u32) {
    (seen.line.start_ms, seen.line.n)
}

impl About {
    fn new(finding: &Finding) -> Self {
        match &finding.what {
            // "The website and the app" and "the app and the website" are one deal.
            What::Deal { agreed_for, .. } if !agreed_for.is_empty() => {
                let mut topics: Vec<String> = agreed_for.iter().map(|topic| topic.id.clone()).collect();
                topics.sort_unstable();
                About::Topics(topics)
            }
            What::Deal { .. } | What::SameCall { .. } => About::Topics(finding.topic.iter().map(|topic| topic.id.clone()).collect()),
            What::Extra { part, .. } => About::Topics(vec![part.id.clone()]),
            What::DayOff(day, _) => About::Day(day.date.clone()),
            What::Promise { by, what, .. } => About::Promise(*by, what.en.clone()),
            What::YourRule { rule_id, .. } => About::Rule(rule_id.clone()),
            What::OtherWords { said, .. } => About::Words(said.clone()),
        }
    }
}

/// What the value is compared with, and the value.
fn values(finding: &Finding) -> (Option<&Worth>, Option<&Worth>) {
    match &finding.what {
        What::Deal { agreed, now, .. } => (Some(agreed), Some(now)),
        What::SameCall { before, now, .. } => (Some(before), Some(now)),
        What::YourRule { limit, now, .. } => (limit.as_ref(), Some(now)),
        _ => (None, None),
    }
}

fn is_same(a: Option<&Worth>, b: Option<&Worth>) -> bool {
    match (a, b) {
        (Some(a), Some(b)) => a == b || value::same(a, b),
        (a, b) => a.is_none() && b.is_none(),
    }
}

/// "Could it be six weeks?", "What if we take a hundred?": nobody says that it was agreed. The value is said when our side answers
/// with a yes, or when "Agreed in the call" says so.
pub(crate) fn is_only_asked(known: &Known, at: usize, finding: &Finding) -> bool {
    is_asked_for(known, &known.lines[at], finding) && !has_our_yes(known, at, finding) && !values(finding).1.is_some_and(|now| known.came_true(at, finding, now))
}

/// A value of checks 1 and 2 in a question that wants it. "So it is six weeks, right?" only hangs a question on, and "wasn't it six
/// weeks?" is about what was agreed: both say it.
pub(crate) fn is_asked_for(known: &Known, seen: &Seen, finding: &Finding) -> bool {
    let is_value = matches!(finding.what, What::Deal { .. } | What::SameCall { .. });
    let Some(fact) = seen.line.facts.iter().position(|fact| Some(&fact.id) == finding.fact_id.as_ref()).filter(|_| is_value) else { return false };
    let number = &seen.places[fact];
    let is_question = seen.answer().is_some_and(|answer| answer.act == Act::Question) && !is_told(seen, number);
    seen.is_asked(number, is_question) && !is_about_what_was_said(seen, fact) && !was_given(known, seen, fact)
}

/// "Your email says 4,000 for the website." The first look may call it a question, but the ear wrote a full stop behind it, a word in
/// it tells what was said, and none asks, wants or judges. The full stop alone is not enough: an ear loses a question mark.
fn is_told(seen: &Seen, number: &Range<usize>) -> bool {
    const ASKS: [List; 7] = [List::Asks, List::AsksFor, List::AsksWhatWas, List::Judges, List::When, List::Condition, List::Maybe];
    let Some(sentence) = seen.sentence_of(number.start).filter(|sentence| sentence.has_full_stop()) else { return false };
    let holds = |lists: &[List]| words::places(lists, &seen.words, seen.lang).any(|at| sentence.words.contains(&at.start));
    // "That's what you wrote" asks nothing with its "what".
    let begins_to_ask = words::places(&[List::AsksFirst], &seen.words, seen.lang).any(|at| sentence.words.contains(&at.start) && seen.begins_a_part(at.start));
    // "You never said 4,000", "nobody wrote 4,000".
    let denies = seen.every_not().any(|not| sentence.words.contains(&not.start)) || seen.words[sentence.words.clone()].iter().any(|word| matches!(word.word.as_str(), "never" | "nobody" | "none"));
    holds(&[List::Tells]) && !holds(&ASKS) && !begins_to_ask && !denies
}

/// The words about what was said, also with a "not" among them: "did you not say", "نہیں کہے تھے" and "کہے نہیں تھے". In English
/// only when it is asked: "we never agreed on 4,000" says the opposite.
pub(crate) fn what_was_said(seen: &Seen) -> Vec<Range<usize>> {
    [List::AsksWhatWasSaid, List::AsksWhatWasGiven].into_iter().flat_map(|list| also_with_a_not(seen, list)).collect()
}

fn also_with_a_not(seen: &Seen, list: List) -> Vec<Range<usize>> {
    let mut places: Vec<Range<usize>> = words::places(&[list], &seen.words, seen.lang).collect();
    let (words, at) = seen.without_its_nots();
    if words.len() < seen.words.len() {
        let is_verb = |word: &Token| matches!(word.word.as_str(), "did" | "have" | "was" | "were");
        // "Did you not say", "have you not offered me".
        let is_asked = |phrase: &Range<usize>| seen.lang != "en" || words[phrase.start.saturating_sub(1)..=phrase.start].iter().any(is_verb);
        places.extend(words::places(&[list], &words, seen.lang).filter(is_asked).map(|phrase| at[phrase.start]..at[phrase.end - 1] + 1));
    }
    places
}

/// "You gave us the website for 4,000?" is about the number and about us: every word of the part is known. "My friend" and a name
/// are not, and no list can hold all who may have got it. Nothing in the part wants or supposes, and no "and" begins something else.
fn was_given(known: &Known, seen: &Seen, fact: usize) -> bool {
    let is_judged = seen.has_a_not(fact) && seen.holds(List::Judges);
    !is_judged && also_with_a_not(seen, List::AsksWhatWasGiven).iter().any(|given| gives_it(known, seen, given, &seen.places[fact]))
}

fn gives_it(known: &Known, seen: &Seen, given: &Range<usize>, number: &Range<usize>) -> bool {
    // "My friend" may be the one who got it.
    const WISHES: [List; 4] = [List::AsksFor, List::Condition, List::Maybe, List::CallsYou];
    const KNOWN: [List; 8] = [List::AsksWhatWasGiven, List::WithYes, List::Links, List::Filler, List::Plain, List::Fee, List::Tells, List::Tags];
    let part = seen.clause(number);
    // As `fold` writes them.
    let is_and = |at: usize| matches!(seen.words[at].word.as_str(), "and" | "but" | "so" | "aur" | "lekin" | "magar" | "اور" | "ليكن" | "مگر" | "بس" | "لكن");
    let wishes = words::places(&WISHES, &seen.words, seen.lang).any(|at| part.contains(&at.start) && !given.contains(&at.start));
    let mut places: Vec<Range<usize>> = words::places(&KNOWN, &seen.words, seen.lang).chain([given.clone()]).chain(seen.every_not().cloned()).collect();
    places.extend(seen.numbers().map(|(fact, _)| seen.places[fact].clone()));
    places.extend(known.named(seen).into_iter().map(|named| named.words));
    // "Kya" only makes a question of it.
    let is_kya = |at: usize| matches!(seen.words[at].word.as_str(), "kya" | "كيا" | "هل");
    part.start <= given.start && given.end <= part.end && !wishes && !(given.end..number.start).any(is_and) && part.clone().all(|at| is_kya(at) || words::are_all_in(at..at + 1, &places))
}

/// Another company, another year. "You offered me 4,000" is about ours, though "offered me" alone is somebody else's price. "If you
/// offered me 4,000" is about nobody's.
pub(crate) fn is_elsewhere(seen: &Seen) -> bool {
    let said: Vec<Range<usize>> = what_was_said(seen).into_iter().filter(|said| !is_supposed(seen, said)).collect();
    words::places(&[List::Elsewhere], &seen.words, seen.lang).any(|at| !said.iter().any(|said| said.start < at.start && at.start < said.end))
}

/// So many words may stand between an "if" and what it supposes: "if only you gave us".
const SUPPOSED_WITHIN: usize = 2;

/// "What if you gave us the website for 4,000?", «لو عطيتني», "I wish you offered": it is supposed, nobody has said it. "If I remember right, you said" is
/// no such "if".
fn is_supposed(seen: &Seen, said: &Range<usize>) -> bool {
    let is_near = |when: &Range<usize>| when.end <= said.start && said.start - when.end <= SUPPOSED_WITHIN && !(when.end..=said.start).any(|word| seen.begins_a_part(word));
    let remembers = |when: &Range<usize>| words::places(&[List::Tells], &seen.words, seen.lang).any(|at| when.end <= at.start && at.end <= said.start);
    // "Okay, you said" wishes nothing with its "okay".
    let weak: Vec<Range<usize>> = words::places(&[List::YesWeak], &seen.words, seen.lang).collect();
    words::places(&[List::Condition, List::AsksFor], &seen.words, seen.lang).any(|when| !weak.contains(&when) && is_near(&when) && !remembers(&when))
}

/// "You gave me a good offer, can the website be 4,000?": behind what was said it begins to ask for the value. "You said it could be
/// 4,000" does not.
fn asks_anew_behind(seen: &Seen, said: &Range<usize>, number: &Range<usize>) -> bool {
    let places = |list: List| -> Vec<Range<usize>> { words::places(&[list], &seen.words, seen.lang).collect() };
    let (wants, weak) = (places(List::AsksFor), places(List::YesWeak));
    // "Can the website", "could it": in English the verb stands first.
    let is_turned = |at: &Range<usize>| at.len() > 1 && said.end <= at.start && at.end <= number.start && wants.iter().any(|want| at.contains(&want.start));
    let part = (said.end..=number.start).rev().find(|word| seen.begins_a_part(*word));
    let begins = |part: usize| [List::Asks, List::AsksFor].into_iter().flat_map(places).any(|at| at.start == part && !weak.contains(&at));
    let part_wants = |part: usize| seen.sentence_of(part).is_some_and(|sentence| wants.iter().any(|want| part <= want.start && want.start < sentence.words.end));
    // "…, but may the website": a small word may stand before it.
    let is_but = |part: usize| words::places(&[List::Links, List::Filler], &seen.words, seen.lang).any(|at| at.start == part && at.len() == 1);
    places(List::AsksFirst).iter().any(is_turned) || part.is_some_and(|part| (begins(part) || (is_but(part) && begins(part + 1))) && part_wants(part))
}

/// "You said it could be 4,000, didn't you?" asks about what was said, whatever else stands in it. "You said 5,000, could it be
/// 4,000?" does not: "you said" belongs to the number before. "Is it 4,000?" asks how it stands, unless something in it wants the
/// value: "is it possible for 4,000?". A "not" asks for a yes, so "isn't 4,000 what you told me?" says it too, but "isn't 4,000
/// enough?" only asks for an opinion.
pub(crate) fn is_about_what_was_said(seen: &Seen, fact: usize) -> bool {
    let number = &seen.places[fact];
    let Some(sentence) = seen.sentence_of(number.start) else { return false };
    let places = |list: List| words::find(list, &seen.words, seen.lang).into_iter().map(|(at, _)| at).filter(|at| sentence.words.contains(&at.start));
    // "What do you say?" is no "you said", although the same word is in it.
    let tags: Vec<Range<usize>> = places(List::Tags).chain(places(List::AsksFor)).collect();
    let is_free = |at: &Range<usize>| !tags.iter().any(|tag| tag.start <= at.start && at.end <= tag.end && tag.len() > at.len());
    let is_not = seen.has_a_not(fact);
    if is_not && places(List::Judges).next().is_some() {
        return false;
    }
    let said: Vec<Range<usize>> = also_with_a_not(seen, List::AsksWhatWasSaid).into_iter().filter(|at| sentence.words.contains(&at.start) && is_free(at) && !is_supposed(seen, at) && !asks_anew_behind(seen, at, number)).collect();
    let own_part = seen.numbers().map(|(fact, _)| seen.places[fact].end).filter(|end| *end <= number.start && sentence.words.contains(end)).max().unwrap_or(sentence.words.start);
    if said.iter().any(|at| at.start >= own_part) {
        return true;
    }
    // "Okay, so the website is 4,000?" wants nothing with its "okay".
    let is_opening = |at: &Range<usize>| at.start == sentence.words.start && places(List::YesWeak).any(|yes| yes == *at);
    let wants = places(List::AsksFor).any(|at| !is_opening(&at));
    let speaks_of_it = || !said.is_empty() || places(List::Agreed).chain(places(List::AsksWhatWas)).any(|at| is_free(&at));
    !wants && (seen.opens_with_a_not(fact) || speaks_of_it() || hangs_on(seen, sentence, number))
}

/// So many words behind the last comma of a question only hang on, whichever they are: people have more of them than any list.
const HANGS_ON: usize = 3;

/// "4,000 for the website, or am I wrong?". With "my friend" behind the comma it is still a plain question, and so it is with "why not?".
fn hangs_on(seen: &Seen, sentence: &Sentence, number: &Range<usize>) -> bool {
    let places = |list: List| -> Vec<Range<usize>> { words::places(&[list], &seen.words, seen.lang).collect() };
    let (calls, judges) = (places(List::CallsYou), places(List::Judges));
    let is_open = |tail: &Range<usize>| judges.iter().any(|at| tail.contains(&at.start));
    // "What do I get for 4,000, only the website?": it asked before the comma.
    if [List::Asks, List::AsksFirst].iter().any(|list| places(*list).iter().any(|at| at.start == sentence.words.start && at.end <= number.start)) {
        return false;
    }
    seen.tail(sentence, number.end).is_some_and(|tail| tail.len() <= HANGS_ON && !is_open(&tail) && !words::are_all_in(tail, &calls))
}

/// Our side says yes to it within two lines, or later when it names the number again. Their next number ends it, because a yes is one
/// to the newest number only, and behind another question of theirs a plain yes is an answer to that.
fn has_our_yes(known: &Known, at: usize, finding: &Finding) -> bool {
    let mut is_near = true;
    for (n, seen) in known.lines[at + 1..].iter().filter(|line| line.is_spoken()).enumerate() {
        is_near &= n < ANSWERED_WITHIN;
        let has_number = seen.numbers().next().is_some();
        if seen.line.side == Side::Me {
            if (is_near || has_number) && is_a_yes_to(known, seen, finding) && !is_taken_back(known, seen, finding) {
                return true;
            }
        } else if has_number {
            return false;
        } else {
            is_near &= !seen.asks_anew();
        }
    }
    false
}

/// Our line says yes to the value of this card: in the words of our lists, or as the first look has read it.
pub(crate) fn is_a_yes_to(known: &Known, seen: &Seen, finding: &Finding) -> bool {
    seen.line.side == Side::Me && (is_our_yes(known, seen, finding) || is_read_as_a_yes(known, seen, finding))
}

/// "Consider it done", «ولا يهمك، بمشيها هيك», "نہیں یار ناراض کیوں، کر دیں": no list holds every yes, so what the first look calls one
/// is one. Not when it names another number, asks at its end, waits for something, or may be the answer to something else.
fn is_read_as_a_yes(known: &Known, seen: &Seen, finding: &Finding) -> bool {
    let is_read = matches!(seen.act(), Some((Act::Accept, Use::Now)));
    let is_open = || [List::Hesitates, List::Condition, List::Maybe].iter().any(|list| seen.holds(*list));
    is_read && seen.words.len() > 1 && seen.counts() && names_no_other(seen, finding) && !is_open() && !tells_how_it_is(seen) && is_about_it(known, seen, finding)
}

/// "Okay, that is the price", "okay, let's settle on the website", «طيب، خلها», "ہم ایسے ہی کرتے ہیں", "okay, let's do it this way": our lists
/// know why this is no yes, or not to what. The first look often reads one in it all the same.
fn tells_how_it_is(seen: &Seen) -> bool {
    let marks = |lists: &[List]| words::marks(seen.words.len(), words::places(lists, &seen.words, seen.lang));
    let around = marks(&[&YES[..], &BESIDE[..]].concat());
    // "Let's settle on" and "leave it at" want their number.
    let wants_a_number = || seen.numbers().next().is_none() && words::places(&[List::BesideOurNumber], &seen.words, seen.lang).any(|at| !at.clone().all(|word| around[word]));
    let says_how = || {
        let is_our_yes = words::places(&[List::OurYes], &seen.words, seen.lang).next().is_some();
        is_our_yes && clear_yeses(seen).is_some_and(|yeses| yeses.is_empty())
    };
    let is_this_way = || seen.words.iter().zip(seen.words.iter().skip(1)).any(|(word, next)| matches!((word.word.as_str(), next.word.as_str()), ("this" | "that", "way") | ("نسوي" | "نسويها", "كذا")));
    clear_yeses(seen).is_none() || wants_a_number() || says_how() || is_this_way()
}

/// Whether our line answers this number. A yes that only a model has read says yes to something, and nobody knows to what: "Can the
/// website be 4,000? And please send me the contract." · "Sure, I will send it tonight." So it has to name the thing or its number, or
/// they said nothing behind the number that it may answer. A reason is nothing to answer: "Could we load on the 31st? It's a Thursday."
fn is_about_it(known: &Known, seen: &Seen, finding: &Finding) -> bool {
    let named = known.named(seen);
    if seen.numbers().next().is_some() || named.iter().any(|named| finding.is_about(&named.topic.id)) {
        return true;
    }
    let Some((asked, fact)) = finding.fact_id.as_deref().and_then(|id| known.fact(id)) else { return false };
    let between = known.lines.iter().skip_while(|line| line.line.id != asked.line.id).skip(1).take_while(|line| line.line.id != seen.line.id);
    let is_silent = between.filter(|line| line.is_spoken()).all(|line| line.line.side == Side::Me);
    named.is_empty() && is_silent && !asks_more_behind(asked, asked.places[fact].start, seen)
}

/// Behind the sentence of this word they ask for something else too: with a question, with a word like "please" or "can", or our answer
/// takes up a word of it ("… the contract by email." · "Sure, I will send the contract tonight.").
fn asks_more_behind(asked: &Seen, number: usize, answer: &Seen) -> bool {
    const SMALL: [List; 11] = [List::Plain, List::Links, List::Filler, List::WithYes, List::BesideAYes, List::BesideOurYes, List::OurYes, List::YesWeak, List::YesStrong, List::YesToAWish, List::CallsYou];
    let Some(from) = asked.sentence_of(number).map(|sentence| sentence.words.end) else { return true };
    let is_a_question = asked.sentences.iter().any(|sentence| sentence.words.start >= from && sentence.has_question_mark());
    let asks_for = words::places(&[List::AsksFor], &asked.words, asked.lang).any(|at| at.start >= from);
    // A number or a day that both say is the value they talk about.
    let small = |seen: &Seen| words::marks(seen.words.len(), words::places(&SMALL, &seen.words, seen.lang).chain(seen.places.iter().filter(|place| !place.is_empty()).cloned()));
    let (theirs, ours) = (small(asked), small(answer));
    let said: HashSet<&str> = (from..asked.words.len()).filter(|at| !theirs[*at]).map(|at| asked.words[at].word.as_str()).collect();
    is_a_question || asks_for || answer.words.iter().zip(&ours).any(|(word, is_small)| !is_small && said.contains(word.word.as_str()))
}

/// Whether this line of ours may be the yes to a value that they only asked for a moment ago, and our lists cannot say it: then the
/// first look has to read it. Before their line was read itself, a question in it is enough.
pub(crate) fn may_be_our_yes(known: &Known, at: usize, only_asked: &'static str) -> bool {
    let seen = &known.lines[at];
    let before = known.lines[..at].iter().rev().filter(|line| line.is_spoken()).take(ANSWERED_WITHIN);
    let Some(theirs) = before.filter(|line| line.line.side == Side::Them).find(|line| line.numbers().next().is_some()) else { return false };
    let is_asked = theirs.kept_quiet.contains(&only_asked) || (theirs.answer().is_none() && theirs.holds_a_question());
    let is_theirs = |fact: &Fact| theirs.numbers().any(|(_, other)| other.value == fact.value);
    let is_about = |topic: &str| known.named(theirs).iter().any(|named| named.topic.id == topic);
    let is_known = || is_yes_in_words(known, seen, seen.numbers().all(|(_, fact)| is_theirs(fact)), is_about);
    seen.line.side == Side::Me && seen.counts() && is_asked && !is_known()
}

/// It holds no number but the one that was asked for, whole or as people shorten it: "seventeen" for 17,000.
fn names_no_other(seen: &Seen, finding: &Finding) -> bool {
    let now = values(finding).1;
    let is_it = |fact: &Fact, now: &Worth| fact.value == now.value || (fact.kind == "number" && now.kind == "amount" && value::is_short_for(fact.value.as_ref(), now));
    seen.numbers().all(|(_, fact)| now.is_some_and(|now| is_it(fact, now)))
}

/// "Okay." · "I will ask my boss.": who goes on like this at once has not said yes.
fn is_taken_back(known: &Known, yes: &Seen, finding: &Finding) -> bool {
    let next = known.lines.iter().skip_while(|line| line.line.id != yes.line.id).skip(1).find(|line| line.is_spoken());
    let goes_on = |next: &&Seen| next.line.side == yes.line.side && next.line.start_ms <= yes.end_ms() + GOES_ON_WITHIN_MS;
    let takes_back = |next: &Seen| [List::Hesitates, List::Condition, List::Rejected].iter().any(|list| next.holds(*list)) || !names_no_other(next, finding);
    next.filter(goes_on).is_some_and(takes_back)
}

/// "Okay, fine", also "okay, six weeks": a yes, and every word of the answer belongs to it. "Okay, I will ask my boss" is none, and
/// no list can name all that may stand behind an "okay".
fn is_our_yes(known: &Known, seen: &Seen, finding: &Finding) -> bool {
    is_yes_in_words(known, seen, names_no_other(seen, finding), |topic| finding.is_about(topic))
}

const YES: [List; 4] = [List::YesWeak, List::YesStrong, List::YesToAWish, List::OurYes];
/// What may stand around a yes.
const BESIDE: [List; 5] = [List::WithYes, List::BesideAYes, List::BesideOurYes, List::Plain, List::CallsYou];

/// The words of a yes in this line. `None`: something in it says that the line is no yes at all, whoever reads one in it.
fn clear_yeses(seen: &Seen) -> Option<Vec<Range<usize>>> {
    // "Okay, can you give me that": the ear lost its question mark.
    let asks_us = words::places(&[List::AsksFirst], &seen.words, seen.lang).any(|at| at.len() > 1 && seen.begins_a_part(at.start));
    let is_asking = asks_us || seen.sentences.iter().any(Sentence::has_question_mark);
    // "Haan, kyun nahi" is a yes, "aap kyun nahi maante hain" asks why. "Haan, aise hi karte hain" is one, "hum aise hi karte hain"
    // tells how we always do it.
    let whys: Vec<Range<usize>> = words::places(&[List::Asks], &seen.words, seen.lang).collect();
    // "ایسے" as `fold` writes it.
    let is_so = |at: &Range<usize>| matches!(seen.words[at.start].word.as_str(), "aise" | "aisa" | "ايسي" | "ايسا");
    let is_alone = |at: &Range<usize>| seen.begins_a_part(at.start) && (at.end == seen.words.len() || seen.begins_a_part(at.end));
    // "Aap ko qubool hai", «أنت قبلت»: it is about them, perhaps a question that lost its mark.
    let is_you = |at: usize| match seen.lang {
        "ar" => seen.words[at].word == "انت",
        "en" => false,
        _ => matches!(seen.words[at].word.as_str(), "aap" | "ap" | "tum" | "آپ" | "تم"),
    };
    let ours: Vec<Range<usize>> = words::places(&[List::OurYes], &seen.words, seen.lang).collect();
    let is_yours = |at: &Range<usize>| ours.contains(at) && (seen.clause(at).start..at.start).any(is_you);
    let is_none = |at: &Range<usize>| is_yours(at) || (!is_alone(at) && (is_so(at) || whys.iter().any(|why| at.contains(&why.start))));
    // «ہیں» is written like the Arabic word for "easy": a word inside of what is no yes is none either.
    let is_in_none = |at: &Range<usize>| ours.iter().any(|ours| ours.len() > at.len() && ours.start <= at.start && at.end <= ours.end && is_none(ours));
    let yeses: Vec<Range<usize>> = words::places(&YES, &seen.words, seen.lang).filter(|at| !is_none(at) && !is_in_none(at)).collect();
    // "Got it" alone is no yes, "you've got it" is one.
    let is_part_of_a_yes = |never: &Range<usize>| yeses.iter().any(|yes| yes.len() > never.len() && yes.start <= never.start && never.end <= yes.end);
    let is_never = seen.numbers().next().is_none() && words::places(&[List::NeverYes], &seen.words, seen.lang).any(|never| !is_part_of_a_yes(&never));
    // "Okay, that is the price", "جی، قیمت یہی ہے": which price, theirs or ours? "For that price" and "4,000 is a good price" say it.
    let phrases: Vec<Range<usize>> = words::places(&BESIDE, &seen.words, seen.lang).filter(|at| at.len() > 1).collect();
    // "The price for neighbours is another one" says more than that, and no list knows what.
    let around = words::marks(seen.words.len(), words::places(&[&YES[..], &BESIDE[..]].concat(), &seen.words, seen.lang));
    let is_this_very = |word: usize| matches!(seen.words[word].word.as_str(), "يهي" | "yehi" | "yahi");
    let is_all_it_says = |at: &Range<usize>| seen.clause(at).all(|word| at.contains(&word) || around[word] || is_this_very(word));
    let is_open_price = |at: Range<usize>| is_all_it_says(&at) && !phrases.iter().any(|phrase| phrase.start <= at.start && at.end <= phrase.end);
    let is_a_price = seen.numbers().next().is_none() && words::places(&[List::Fee], &seen.words, seen.lang).any(is_open_price);
    (!is_asking && !is_never && !is_a_price).then_some(yeses)
}

/// `names_no_other`: every number in it is the one that was asked for. `is_about`: these topics may be named in a yes.
fn is_yes_in_words(known: &Known, seen: &Seen, names_no_other: bool, is_about: impl Fn(&str) -> bool) -> bool {
    let Some(yeses) = clear_yeses(seen).filter(|_| seen.counts() && names_no_other) else { return false };
    let is_yes = |fact: &Fact| fact.kind == "yesno" && fact.value.as_ref().and_then(|value| value.as_str()) == Some("yes");
    let facts = seen.line.facts.iter().zip(&seen.places).filter(|(fact, _)| is_yes(fact)).map(|(_, place)| place.clone());
    let mut places: Vec<Range<usize>> = yeses.into_iter().chain(facts).collect();
    // «طيب» alone may be a mere "well": with the number behind it, it is an "okay".
    let is_well = seen.lang == "ar" && seen.numbers().next().is_some() && seen.words.first().is_some_and(|word| word.word == "طيب");
    let has_a_yes = !places.is_empty() || is_well;
    places.extend(words::places(&BESIDE, &seen.words, seen.lang));
    if seen.numbers().next().is_some() {
        places.extend(words::places(&[List::BesideOurNumber], &seen.words, seen.lang));
    }
    places.extend(seen.numbers().map(|(fact, _)| seen.places[fact].clone()));
    places.extend(known.named(seen).into_iter().filter(|named| is_about(&named.topic.id)).map(|named| named.words));
    places.extend(with_its_object(seen, &[&YES[..], &BESIDE[..]].concat()));
    has_a_yes && words::are_all_in(0..seen.words.len(), &places)
}

/// «نعتمدها», «نمشيه»: in Arabic the "it" grows onto the end of the word, and the word stays the same one. Only what I or we
/// do can carry it: the end of «حلوة» looks the same and is none.
fn with_its_object(seen: &Seen, lists: &[List]) -> Vec<Range<usize>> {
    if seen.lang != "ar" {
        return Vec::new();
    }
    let bare = |word: &Token| ["ها", "ه"].iter().find_map(|it| word.word.strip_suffix(it)).filter(|rest| rest.starts_with(['ن', 'ا']) && rest.chars().count() > 2).map(str::to_string);
    let is_known = |word: String, token: &Token| words::places(lists, &[Token { word, ..token.clone() }], seen.lang).next().is_some();
    seen.words.iter().enumerate().filter(|(_, word)| bare(word).is_some_and(|rest| is_known(rest, word))).map(|(at, _)| at..at + 1).collect()
}

/// Both are about the same topic, day, promise, rule or word.
pub(crate) fn is_about_the_same(one: &Finding, other: &Finding) -> bool {
    About::new(one) == About::new(other)
}

/// Everything for nothing is as far away as it gets.
fn distance(known: &Known, check: u8, from: Option<&Worth>, now: Option<&Worth>) -> Option<f64> {
    if check == 3 { Some(f64::INFINITY) } else { value::distance(known, from?, now?) }
}

impl Quiet {
    /// Another file is open.
    pub fn forget(&mut self) {
        self.kept.clear();
    }

    /// The newest card about it is from a later line, or a later line has answered it.
    pub fn is_said_before(&self, seen: &Seen, finding: &Finding) -> bool {
        let about = About::new(finding);
        self.kept.iter().any(|kept| kept.about == about && order(seen) < kept.line)
    }

    /// Whether this card may come. `Ok(Some(id))`: it takes the place of the card with this id. `Err`: the rule that keeps it back,
    /// for the counts.
    pub fn speaks(&mut self, known: &Known, seen: &Seen, finding: &Finding) -> Result<Option<String>, &'static str> {
        let about = About::new(finding);
        let Some(kept) = self.kept.iter().find(|kept| kept.about == about) else { return Ok(None) };
        let (from, now) = values(finding);
        let check = finding.what.check();
        let is_same_value = kept.check == check && is_same(kept.now.as_ref(), now);
        // Both sides said yes to another value since: a new story.
        let is_new_deal = check == 1 && kept.check == 1 && !is_same(kept.from.as_ref(), from);
        let is_farther = || match (distance(known, check, kept.from.as_ref().or(from), now), kept.farthest) {
            (Some(distance), Some(farthest)) => distance > farthest,
            _ => false,
        };
        if quiet_when("called_wrong", kept.tapped == Some(Tap::Wrong)) {
            Err("called_wrong")
        } else if quiet_when("said_before_that", order(seen) < kept.line) {
            Err("said_before_that")
        } else if is_new_deal {
            Ok(None)
        } else if kept.is_away {
            Ok(Some(kept.id.clone()))
        } else if is_same_value && quiet_when("shown_already", kept.is_shown) {
            Err("shown_already")
        } else if kept.is_open || !kept.is_shown {
            Ok(Some(kept.id.clone()))
        } else if quiet_when("not_farther_away", !is_farther()) {
            Err("not_farther_away")
        } else {
            Ok(None)
        }
    }

    /// The card was given out under this id.
    pub fn given(&mut self, card_id: &str, seen: &Seen, finding: &Finding) {
        let about = About::new(finding);
        let (from, now) = values(finding);
        let old = self.kept.iter().position(|kept| kept.about == about).map(|at| self.kept.swap_remove(at));
        let is_new_deal = finding.what.check() == 1 && old.as_ref().is_some_and(|old| old.check == 1 && !is_same(old.from.as_ref(), from));
        let old = old.filter(|_| !is_new_deal);
        self.kept.push(Kept {
            about,
            id: card_id.into(),
            check: finding.what.check(),
            line: order(seen),
            now: now.cloned(),
            is_shown: old.as_ref().is_some_and(|old| old.is_shown && old.id == card_id),
            is_open: true,
            is_away: false,
            farthest: old.as_ref().and_then(|old| old.farthest),
            from: old.and_then(|old| old.from).or(from.cloned()),
            tapped: None,
        });
    }

    /// The user can see it now.
    pub fn shown(&mut self, known: &Known, card_id: &str) {
        if let Some(kept) = self.kept.iter_mut().find(|kept| kept.id == card_id) {
            kept.is_shown = true;
            let distance = distance(known, kept.check, kept.from.as_ref(), kept.now.as_ref());
            kept.farthest = kept.farthest.into_iter().chain(distance).reduce(f64::max);
        }
    }

    pub fn tapped(&mut self, known: &Known, card_id: &str, tap: Tap) {
        // Nobody taps what he cannot see.
        self.shown(known, card_id);
        if let Some(kept) = self.kept.iter_mut().find(|kept| kept.id == card_id) {
            let was_away = kept.is_away;
            (kept.is_open, kept.is_away, kept.tapped) = (false, false, Some(tap));
            // The card of a value and that of a limit are one on the screen, and both had to go.
            let (line, now) = (kept.line, kept.now.clone());
            let is_its_other_half = |other: &&mut Kept| was_away && other.is_away && other.line == line && is_same(other.now.as_ref(), now.as_ref());
            let others: Vec<String> = self.kept.iter_mut().filter(is_its_other_half).map(|other| other.id.clone()).collect();
            others.iter().for_each(|id| self.tapped(known, id, tap));
        }
    }

    /// It goes for a number that may be the newer one, and may stand there again.
    pub fn makes_way(&mut self, card_id: &str) {
        self.kept.iter_mut().filter(|kept| kept.id == card_id).for_each(|kept| kept.is_away = true);
    }

    /// The very card that had to go.
    pub fn is_away(&self, seen: &Seen, finding: &Finding) -> bool {
        let about = About::new(finding);
        self.kept.iter().any(|kept| kept.is_away && kept.about == about && kept.line == order(seen) && kept.check == finding.what.check() && is_same(kept.now.as_ref(), values(finding).1))
    }

    /// The words of its line are other ones now.
    pub fn is_not_away(&mut self, seen: &Seen) {
        self.kept.retain(|kept| !(kept.is_away && kept.line == order(seen)));
    }

    /// The checks took it back. `by`: the line that did it, when it was one.
    pub fn gone(&mut self, card_id: &str, reason: Reason, by: Option<&Seen>) {
        let Some(at) = self.kept.iter().position(|kept| kept.id == card_id) else { return };
        let kept = &mut self.kept[at];
        kept.is_open = false;
        if kept.is_away && reason == Reason::FactChanged {
            // Nothing of what it stood on was wrong.
        } else if reason == Reason::Answered {
            kept.line = by.map_or(kept.line, order).max(kept.line);
        } else if kept.is_shown || reason == Reason::LineGone {
            // It stood on something that was never said, so it was no news either. And no card is named after a line that is gone.
            self.kept.swap_remove(at);
        } else {
            kept.line = (0, 0);
        }
    }
}
