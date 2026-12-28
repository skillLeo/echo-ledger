//! A number that may be ten times too large or too small: "5,000 riyals", and "500" somewhere before it in the same call. Both ears may have heard it
//! wrong in the same way, so it gets a mark, and our user is asked for this number alone. No other number is ever offered, and nothing changes.
//!
//! One question decides: was a number of the same kind said before in this call that
//!
//! | | Example |
//! |---|---|
//! | has the same digits but for the zeros or the place of the point, whatever it was for | 5,000 and 500, 5% and 50%, 1.5 and 15 |
//! | or is 8 to 12 times as large or as small, in another line that names the same thing | "the website is 5,000", "the website is 450" |
//!
//! An ear loses a zero or a "thousand", but it makes no 450 of 5,000. So other digits count only for the thing that both lines name.
//!
//! The kinds are a price, a percent, a time that something takes, and a count. A bare number may be any of them that lost its word, so it is compared with
//! all: "500 riyals" or "5 percent", and then "okay, fifty".
//!
//! Nothing explains such a number away: not what it counts, not what else is named, not a percent of the same size, and no answer. Only our user does,
//! with a tap, and only in the line in which he taps.

use std::borrow::Cow;
use std::cell::OnceCell;

use serde_json::Value;

use madad_core::key_facts::said_numbers;
use madad_core::text::fold;
use madad_translate::about;

use super::answer::scale;
use super::ears;
use super::text::{Text, has_lists};
use super::value::to_core;
use super::words::lists;
use crate::record::{Fact, Reading, State};

/// What may stand beside a bare number that answers or asks a question, besides the small words, in all languages: "just to be sure", "shall we keep".
const BESIDE: [&str; 24] = [
    "just", "be", "shall", "we", "keep", "فقط", "للتأكد", "أم", "هل", "نبقي", "نبقيها", "نخلي", "نخليها", "صرف", "تصدیق", "کے", "لیے", "کیا", "ہی", "رکھیں", "sirf", "kya", "hi",
    "rakhein",
];
/// And behind the number that was just said with its word: "fifty percent first".
const FIRST: [&str; 4] = ["first", "أولا", "پہلے", "pehle"];

/// So many times is about ten times.
const TEN: std::ops::RangeInclusive<f64> = 8.0..=12.0;

/// A line of the call as the record has it now.
pub struct SaidLine<'a> {
    pub text: Cow<'a, str>,
    pub lang: String,
    pub facts: Cow<'a, [Fact]>,
}

/// The second reading of such a question, as if an ear had heard no number there: "5,000 riyals or …?", "Did you say 5,000 riyals?".
pub fn nothing_else() -> Reading {
    Reading { kind: None, value: Some(Value::Null), unit: None, text: "…".into(), ears: 1 }
}

/// A number with its kind and its coin or measure.
struct Number<'a> {
    kind: &'a str,
    unit: Option<&'a str>,
    value: f64,
}

impl<'a> Number<'a> {
    fn new(kind: &'a str, unit: Option<&'a str>, value: Option<&Value>) -> Option<Self> {
        let value = value?.as_f64()?;
        (matches!(kind, "amount" | "number" | "percent" | "duration") && value > 0.0).then_some(Number { kind, unit, value })
    }

    fn of(fact: &'a Fact) -> Option<Self> {
        Number::new(&fact.kind, fact.unit.as_deref(), fact.value.as_ref())
    }

    /// Nobody said a coin with it, or what it counts.
    fn is_bare(&self) -> bool {
        self.kind == "number" && self.unit.is_none()
    }

    fn is_same(&self, other: &Number) -> bool {
        (self.value - other.value).abs() < 1e-6 * self.value.max(1.0)
    }

    fn times(&self, other: &Number) -> f64 {
        self.value.max(other.value) / self.value.min(other.value)
    }

    /// By the numbers alone: other zeros, or 8 to 12 times.
    fn is_about_ten_times(&self, other: &Number) -> bool {
        let times = self.times(other);
        is_power_of_ten(times) || TEN.contains(&times)
    }

    /// Whether both can be for one thing at all. A bare number may be a price, a percent or a time that lost its word.
    fn is_of_kind(&self, other: &Number) -> bool {
        match (self.kind, other.kind) {
            ("percent", "percent") => true,
            ("duration", "duration") => self.unit == other.unit,
            ("percent" | "duration", "number") => other.is_bare(),
            ("number", "percent" | "duration") => self.is_bare(),
            ("amount" | "number", "amount" | "number") => match (self.unit, other.unit) {
                (Some(a), Some(b)) => a == b || is_one_money(a, b),
                _ => true,
            },
            _ => false,
        }
    }
}

/// What a fact may be: all of its readings while it is open, and afterwards only the one that it has.
fn numbers(fact: &Fact) -> Vec<Number<'_>> {
    let is_open = matches!(fact.state, State::Held | State::Checking | State::Ask);
    let readings = fact.readings.iter().filter(|_| is_open).filter_map(|one| Number::new(one.kind.as_deref().unwrap_or(&fact.kind), one.unit.as_deref(), one.value.as_ref()));
    Number::of(fact).into_iter().chain(readings).collect()
}

/// 10, 100 and so on: 5,000 and 500 and 0.5 have the same digits.
fn is_power_of_ten(times: f64) -> bool {
    let zeros = times.log10();
    zeros > 0.5 && (zeros - zeros.round()).abs() < 1e-9
}

/// "Riyals" and "Saudi riyals" are one money, Saudi riyals and Qatari riyals are two.
fn is_one_money(a: &str, b: &str) -> bool {
    let one = |unit: &str| to_core("amount", &1.into(), Some(unit));
    one(a).zip(one(b)).is_some_and(|(a, b)| ears::same(&a, &b))
}

// ---------------------------------------------------------------- the words side by side

/// What a word names. `None` for a small word, a coin, "yes" or "about": they stand beside every number.
fn thing(word: &str) -> Option<String> {
    if lists().is_small(word) { None } else { about(word) }
}

/// The things that are named in the part of the line in which the fact stands. "The website is 5,000 and the hosting is 500": what stands behind the
/// last "and" between two numbers is for the second one. "For the website, 450": a comma hides the thing only where another number stands in the same
/// sentence. None in a language whose small words we do not know.
fn things_beside(line: &SaidLine, fact: &Fact) -> Vec<String> {
    let text = Text::new(&line.text, &line.lang);
    let Some(at) = text.span(fact.in_shown).filter(|_| has_lists(&line.lang)) else { return Vec::new() };
    let places: Vec<_> = line.facts.iter().filter_map(|fact| text.span(fact.in_shown)).collect();
    let is_in_a_fact = |k: usize| places.iter().any(|(from, to)| (*from..*to).contains(&k));
    let part = |signs: &[char]| {
        let ends = |k: usize| signs.contains(&text.chars[k]) && !is_in_a_fact(k);
        ((0..at.0).rev().find(|k| ends(*k)).map_or(0, |k| k + 1), (at.1..text.chars.len()).find(|k| ends(*k)).unwrap_or(text.chars.len()))
    };
    let others: Vec<_> = line.facts.iter().filter(|fact| Number::of(fact).is_some()).filter_map(|fact| text.span(fact.in_shown)).collect();
    let before = others.iter().map(|other| other.1).filter(|end| *end <= at.0).max();
    let behind = others.iter().map(|other| other.0).filter(|start| *start >= at.1).min();
    let and = |from: usize, to: usize| text.words.iter().rev().find(|word| word.start >= from && word.end <= to && lists().is_and(&word.word, &line.lang)).map(|word| word.start);
    let (from, to) = part(&['.', ',', ';', ':', '!', '?', '،', '؛', '؟', '۔', '\n']);
    let from = before.and_then(|end| and(end, at.0)).map_or(from, |and| and.max(from));
    let to = behind.and_then(|start| and(at.1, start)).map_or(to, |and| and.min(to));
    let named = |from: usize, to: usize| -> Vec<String> {
        let is_ours = |start: usize, end: usize| start >= from && end <= to && !is_in_a_fact(start);
        text.words.iter().filter(|word| is_ours(word.start, word.end) && !word.word.contains(|c: char| c.is_ascii_digit())).filter_map(|word| thing(&word.text)).collect()
    };
    let things = named(from, to);
    if !things.is_empty() {
        return things;
    }
    let whole = part(&['.', ';', '!', '?', '؛', '؟', '۔', '\n']);
    named(if before.is_some_and(|end| end > whole.0) { from } else { whole.0 }, if behind.is_some_and(|start| start < whole.1) { to } else { whole.1 })
}

fn have_one_word(ours: &[String], theirs: &[String]) -> bool {
    ours.iter().any(|word| theirs.iter().any(|other| is_one_word(word, other)))
}

fn is_one_word(a: &str, b: &str) -> bool {
    let is_long = a.chars().count().min(b.chars().count()) >= 4;
    a == b || (is_long && (a.starts_with(b) || b.starts_with(a))) || is_one_short_word(a, b)
}

/// ڈبہ, ڈبے and ڈبوں are a box, boxes and "of the boxes". Such short words of Arabic and Urdu keep their endings elsewhere.
fn is_one_short_word(a: &str, b: &str) -> bool {
    const ENDS: [&str; 11] = ["", "ه", "ة", "ہ", "ے", "ي", "ی", "ا", "وں", "ون", "ات"];
    let same: usize = a.chars().zip(b.chars()).take_while(|(a, b)| a == b).map(|(a, _)| a.len_utf8()).sum();
    !a.is_ascii() && !b.is_ascii() && a[..same].chars().count() >= 2 && ENDS.contains(&&a[same..]) && ENDS.contains(&&b[same..])
}

// ---------------------------------------------------------------- the answer to another question
//
// "15% or 50%?", and then "fifty": that is fifty percent and no price that lost two zeros. But "fifty, for the delivery" may be one. So a bare number is
// taken for an answer only when the line says nothing else, and what may stand beside it is a list: every word that is not in it leaves the mark.

/// Whether nobody said a coin with a number, or what it counts.
pub fn is_bare_number(fact: &Fact) -> bool {
    Number::of(fact).is_some_and(|number| number.is_bare())
}

/// What a bare number says when it is one of the readings of a question: that reading, with its kind, its coin and its thousand.
pub fn as_reading_of(line: &SaidLine, k: usize, question: &Fact) -> Option<Fact> {
    let fact = line.facts.get(k)?;
    let said: Vec<&Reading> = readings_of(question).filter(|one| says(fact, one, question)).collect();
    let [reading] = said[..] else { return None };
    let kind = reading.kind.clone().unwrap_or_else(|| question.kind.clone());
    (readings_of(question).count() > 1).then(|| Fact { kind, unit: reading.unit.clone(), value: reading.value.clone(), ..fact.clone() })
}

fn readings_of(question: &Fact) -> impl Iterator<Item = &Reading> {
    question.readings.iter().filter(|one| one.value.as_ref().is_some_and(Value::is_number))
}

/// The thousand that all readings share may be left out: "fifteen or fifty thousand?", "fifty".
fn says(fact: &Fact, reading: &Reading, question: &Fact) -> bool {
    let value = reading.value.as_ref().and_then(Value::as_f64);
    Number::of(fact).filter(Number::is_bare).is_some_and(|new| value == Some(new.value) || value == Some(new.value * scale(question)))
}

/// "Just to be sure: fifteen or fifty?": whoever asks for all readings asks the question once more, and nothing else.
pub fn asks_again(line: &SaidLine, question: &Fact) -> bool {
    let said: Vec<usize> = (0..line.facts.len()).filter(|k| as_reading_of(line, *k, question).is_some()).collect();
    let has_all = readings_of(question).all(|one| said.iter().any(|k| says(&line.facts[*k], one, question)));
    let all: Vec<f64> = readings_of(question).filter_map(|one| one.value.as_ref()?.as_f64()).flat_map(|value| [value, value / scale(question)]).collect();
    !said.is_empty() && has_all && said.iter().all(|k| says_only(line, *k, &all) && is_asked(line, &line.facts[*k]))
}

/// Whether number `k` is all that the line says. Nothing but small words stands there up to the end of its sentence, and a sentence behind it has no
/// others either or asks for the next thing: "Fifty. Can it be live on Friday?".
pub fn says_nothing_else(line: &SaidLine, k: usize) -> bool {
    let value = line.facts.get(k).and_then(|fact| fact.value.as_ref()?.as_f64());
    value.is_some_and(|value| says_only(line, k, &[value]))
}

/// `numbers`: the only ones that may stand there. "Two hundred. Fifty." is no answer to "15% or 50%?".
fn says_only(line: &SaidLine, k: usize, numbers: &[f64]) -> bool {
    let Some(words) = Words::of(line) else { return false };
    let Some((_, end)) = line.facts.get(k).and_then(|fact| words.text.span(fact.in_shown)) else { return false };
    words.is_small(0, words.end(end), &[], numbers) && words.goes_on_with_questions(words.end(end), numbers)
}

/// Whether nothing is said any more behind the sentence in which a fact stands.
pub fn is_in_the_last_sentence(line: &SaidLine, fact: &Fact) -> bool {
    let Some(words) = Words::of(line) else { return false };
    words.text.span(fact.in_shown).is_some_and(|(_, end)| words.text.words.iter().all(|word| word.start < words.end(end)))
}

/// Whether the sentence in which a fact stands is a question.
fn is_asked(line: &SaidLine, fact: &Fact) -> bool {
    let Some(words) = Words::of(line) else { return false };
    words.text.span(fact.in_shown).is_some_and(|(_, end)| words.asks(words.end(end)))
}

/// "Shall we keep it at 50%?", and then "yes, fifty". `asked` is the line just before this one, of the other side, and this question is the last that it says.
pub fn as_just_asked(line: &SaidLine, k: usize, asked: &SaidLine) -> Option<Fact> {
    let fact = line.facts.get(k)?;
    let is_it = |one: &&Fact| one.state == State::Clear && is_with_its_word(one, fact) && is_asked(asked, one) && is_in_the_last_sentence(asked, one);
    let one = asked.facts.iter().find(is_it).filter(|_| says_nothing_else(line, k))?;
    Some(Fact { kind: one.kind.clone(), unit: one.unit.clone(), ..fact.clone() })
}

/// "You said fifty percent first. Shall we keep fifty?": the number stands just before it with its word, and nothing is named between the two.
pub fn as_said_just_before(line: &SaidLine, k: usize) -> Option<Fact> {
    let fact = line.facts.get(k)?;
    let is_before = |one: &&Fact| one.in_shown[1] <= fact.in_shown[0] && Number::of(one).is_some();
    let one = line.facts.iter().filter(is_before).max_by_key(|one| one.in_shown[1]).filter(|one| one.readings.len() < 2 && is_with_its_word(one, fact))?;
    let words = Words::of(line)?;
    let (from, end) = (words.text.span(one.in_shown)?.1, words.end(words.text.span(fact.in_shown)?.1));
    let value = [fact.value.as_ref()?.as_f64()?];
    let is_it = words.asks(end) && words.is_small(from, end, &FIRST, &value) && words.goes_on_with_questions(end, &value);
    is_it.then(|| Fact { kind: one.kind.clone(), unit: one.unit.clone(), ..fact.clone() })
}

/// The same number as the bare one, with its percent, its time or its coin.
fn is_with_its_word(one: &Fact, bare: &Fact) -> bool {
    Number::of(one).zip(Number::of(bare)).is_some_and(|(one, bare)| bare.is_bare() && !one.is_bare() && one.is_same(&bare))
}

/// Whether a word that names something stands in both lines.
pub fn share_a_thing(a: &SaidLine, b: &SaidLine) -> bool {
    let named = |line: &SaidLine| Words::of(line).map(|words| words.named()).unwrap_or_default();
    have_one_word(&named(a), &named(b))
}

/// The words of a line, and the places and kinds of its facts.
struct Words<'a> {
    text: Text<'a>,
    facts: Vec<((usize, usize), &'a str)>,
}

impl<'a> Words<'a> {
    /// `None` in a language whose small words we do not know.
    fn of(line: &'a SaidLine) -> Option<Self> {
        let text = Text::new(&line.text, &line.lang);
        let facts = line.facts.iter().filter_map(|fact| Some((text.span(fact.in_shown)?, fact.kind.as_str()))).collect();
        has_lists(&line.lang).then_some(Words { text, facts })
    }

    /// The kinds of the facts in which a character stands.
    fn kinds(&self, at: usize) -> impl Iterator<Item = &'a str> {
        self.facts.iter().filter(move |((from, to), _)| (*from..*to).contains(&at)).map(|(_, kind)| *kind)
    }

    /// Where the sentence ends that goes on at `from`: its sign, or the end of the line.
    fn end(&self, from: usize) -> usize {
        let chars = &self.text.chars;
        let is_sign = |k: &usize| matches!(chars[*k], '.' | ';' | '!' | '?' | '؛' | '؟' | '۔' | '…' | '\n') && self.kinds(*k).next().is_none();
        (from..chars.len()).find(is_sign).unwrap_or(chars.len())
    }

    fn asks(&self, end: usize) -> bool {
        self.text.chars.get(end).is_some_and(|sign| Text::asks(std::slice::from_ref(sign)))
    }

    /// Whether nothing but small words, these numbers and a yes stands there. `also`: what may stand there too.
    fn is_small(&self, from: usize, to: usize, also: &[&str], numbers: &[f64]) -> bool {
        let is_one = |said: &f64| numbers.iter().any(|one| (one - said).abs() < 1e-6 * one.max(1.0));
        let part: String = self.text.chars[from.min(to)..to].iter().collect();
        said_numbers(&part, Some(self.text.lang)).iter().all(is_one) && self.text.words.iter().filter(|word| (from..to).contains(&word.start)).all(|word| {
            if self.kinds(word.start).next().is_some() {
                return self.kinds(word.start).all(|kind| matches!(kind, "number" | "percent" | "yesno"));
            }
            let is_it = |one: &&str| fold(one, "ar") == fold(&word.text, "ar");
            lists().is_small(&word.text) || lists().is_a_number(&word.text) || BESIDE.iter().any(is_it) || also.iter().any(is_it)
        })
    }

    /// Whether every sentence behind `end` is small too, or a question.
    fn goes_on_with_questions(&self, end: usize, numbers: &[f64]) -> bool {
        let mut from = end + 1;
        while from < self.text.chars.len() {
            let to = self.end(from);
            if !self.is_small(from, to, &[], numbers) && !self.asks(to) {
                return false;
            }
            from = to + 1;
        }
        true
    }

    fn named(&self) -> Vec<String> {
        let is_word = |word: &&madad_core::text::Token| self.kinds(word.start).next().is_none() && !word.word.contains(|c: char| c.is_ascii_digit()) && !lists().is_a_number(&word.text);
        self.text.words.iter().filter(is_word).filter_map(|word| thing(&word.text)).collect()
    }
}

// ---------------------------------------------------------------- the question

/// "Is the hosting 500 or 5,000?": two of its readings are ten times apart, in whatever money or measure. No later number answers that, whatever it is for.
pub fn is_ten_times_question(asked: &Fact) -> bool {
    let readings = numbers(asked);
    readings.iter().any(|a| readings.iter().any(|b| a.is_about_ten_times(b)))
}

/// The quick look before [`is_ten_times_away`]: whether one of these facts has a reading about ten times or a power of ten away from `fact`, of any kind.
pub fn may_be_ten_times_away(fact: &Fact, old: &[Fact]) -> bool {
    Number::of(fact).is_some_and(|new| old.iter().flat_map(numbers).any(|old| old.is_about_ten_times(&new)))
}

/// Whether number `k` of line `at` is ten times away from another one that was said before it in this call. `older`: the lines before it by their
/// place in the call, and `None` for one that does not count.
pub fn is_ten_times_away<'a>(line: &SaidLine, k: usize, at: usize, older: &dyn Fn(usize) -> Option<SaidLine<'a>>) -> bool {
    TenTimes::new(line, k).is_some_and(|number| number.is_far_here() || (0..at).rev().filter_map(older).any(|old| number.is_far_in(&old)))
}

/// Number `k` of a line.
struct TenTimes<'a> {
    line: &'a SaidLine<'a>,
    fact: &'a Fact,
    new: Number<'a>,
    things: OnceCell<Vec<String>>,
}

impl<'a> TenTimes<'a> {
    /// `None`: it is no number that can be ten times too large.
    fn new(line: &'a SaidLine<'a>, k: usize) -> Option<Self> {
        let fact = line.facts.get(k)?;
        Some(TenTimes { line, fact, new: Number::of(fact)?, things: OnceCell::new() })
    }

    /// What stands before it in its own line, and not the other end of its range: "50 to 500". "37 boxes for 400 riyals" in one breath are two things,
    /// so here only the same digits count.
    fn is_far_here(&self) -> bool {
        let is_before = |old: &&Fact| old.in_shown[1] <= self.fact.in_shown[0] && old.range.as_ref().is_none_or(|range| range.with != self.fact.id);
        self.line.facts.iter().filter(is_before).any(|old| self.is_far_from(self.line, old, true))
    }

    fn is_far_in(&self, old_line: &SaidLine) -> bool {
        old_line.facts.iter().any(|old| self.is_far_from(old_line, old, false))
    }

    /// `only_digits`: only the same digits are ten times away.
    fn is_far_from(&self, old_line: &SaidLine, old: &Fact, only_digits: bool) -> bool {
        numbers(old).iter().any(|number| {
            if number.is_same(&self.new) || !number.is_of_kind(&self.new) {
                return false;
            }
            let times = number.times(&self.new);
            let (has_same_digits, is_near_ten) = (is_power_of_ten(times), TEN.contains(&times));
            if self.has_lost_its_word(number) {
                has_same_digits && is_near_ten
            } else {
                has_same_digits || (is_near_ten && !only_digits && self.names_one_of(&things_beside(old_line, old)))
            }
        })
    }

    /// One of the two is a percent or a time, and the other one a bare number.
    fn has_lost_its_word(&self, number: &Number) -> bool {
        number.kind != self.new.kind && [number.kind, self.new.kind].iter().any(|kind| matches!(*kind, "percent" | "duration"))
    }

    fn names_one_of(&self, theirs: &[String]) -> bool {
        have_one_word(self.things.get_or_init(|| things_beside(self.line, self.fact)), theirs)
    }
}

#[cfg(test)]
mod tests {
    use madad_core::names::NameList;

    use super::*;
    use crate::facts::{HeardLine, finished};

    /// The numbers of the last line of a talk that get the mark.
    fn marked(lang: &str, talk: &[&str]) -> Vec<f64> {
        let names = NameList::new(&[]);
        let lines: Vec<(String, Vec<Fact>)> = talk
            .iter()
            .map(|text| finished(&HeardLine { text, lang, start_ms: 0, end_ms: 1_000, words: &[] }, &names))
            .map(|(shown, mut facts)| {
                // With the names by which the ends of a range know each other.
                facts.iter_mut().enumerate().for_each(|(k, fact)| fact.id = format!("#{k}"));
                (shown.text, facts)
            })
            .collect();
        let said = |at: usize| SaidLine { text: lines[at].0.as_str().into(), lang: lang.into(), facts: lines[at].1.as_slice().into() };
        let at = lines.len() - 1;
        let last = said(at);
        let is_far = |k: &usize| is_ten_times_away(&last, *k, at, &|at| Some(said(at)));
        (0..last.facts.len()).filter(is_far).filter_map(|k| last.facts[k].value.as_ref()?.as_f64()).collect()
    }

    fn check(rows: &[(&str, &[&str], &[f64])]) {
        let wrong: Vec<String> = rows.iter().map(|(lang, talk, wanted)| (lang, talk, wanted, marked(lang, talk))).filter(|(_, _, wanted, got)| got != *wanted).map(|(lang, talk, wanted, got)| format!("{lang} {talk:#?}\n  wanted {wanted:?}, got {got:?}")).collect();
        assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), rows.len(), wrong.join("\n"));
    }

    /// The price of a friend, a number that was said before, another count in between, no thing named, small prices: nothing takes the mark away.
    #[test]
    fn ten_times_a_number_of_this_call_gets_a_mark() {
        check(&[
            ("en", &["The hosting is 500 riyals.", "The website is 5,000 riyals.", "So the website is 500 riyals."], &[500.0]),
            ("en", &["The website is 5,000 riyals.", "The website needs 700 photos.", "So the website is 500 riyals."], &[500.0]),
            ("en", &["The delivery is 5 riyals.", "Okay, 50 riyals."], &[50.0]),
            ("en", &["The discount is 5 percent.", "So 50 percent."], &[50.0]),
            ("en", &["It takes 3 days.", "Okay, 30 days."], &[30.0]),
            ("en", &["It takes 2 months.", "So 20 months."], &[20.0]),
            ("en", &["The website is 5,000 riyals.", "Then we agree on 500."], &[500.0]),
            // A comma or a colon stands between the thing and its price.
            ("en", &["The website is 5,000 riyals.", "For the website, 450 riyals."], &[450.0]),
            ("en", &["The website is 5,000 riyals.", "Website: 450 riyals."], &[450.0]),
            ("en", &["For the website, 5,000 riyals.", "The website is 450 riyals."], &[450.0]),
            ("en", &["The website is 5,000 riyals.", "It is 450 riyals, the website."], &[450.0]),
            ("ar", &["الموقع بـ 5,000 ريال.", "الموقع، 450 ريال."], &[450.0]),
            ("ur", &["ویب سائٹ 5,000 روپے کی ہے۔", "ویب سائٹ، 450 روپے۔"], &[450.0]),
            // Fifty chairs are not the fifty percent.
            ("en", &["We need 5 chairs.", "You pay 50 percent first.", "Okay, we need 50 chairs."], &[50.0]),
            ("en", &["We need 5 fans.", "You pay 50 percent first.", "Okay, we need 50 fans."], &[50.0]),
            ("ar", &["نحتاج 5 كراسي.", "تدفع 50% أول.", "طيب، نحتاج 50 كرسي."], &[50.0]),
            ("ur", &["ہمیں 5 کرسیاں چاہئیں۔", "50% پہلے دیں۔", "ٹھیک ہے، ہمیں 50 کرسیاں چاہئیں۔"], &[50.0]),
            // Nothing is counted here: the next sentence begins behind the number.
            ("en", &["The delivery is 500 riyals.", "Okay fifty email me the invoice."], &[50.0]),
            ("en", &["The website is 16,000 riyals.", "Okay sixteen book it."], &[16.0]),
            ("en", &["The delivery is 500 riyals.", "Okay fifty log it please."], &[50.0]),
            ("en", &["The website is 16,000 riyals.", "Okay, sixteen."], &[16.0]),
            ("en", &["The bag is 1.5 riyals.", "So 15 riyals."], &[15.0]),
            ("en", &["The website is 5,000 riyals, okay, 500 riyals."], &[500.0]),
            ("en", &["The website is 5,000 Saudi riyals.", "So the website is 500 riyals."], &[500.0]),
            ("ar", &["الاستضافة بـ 500 ريال.", "الموقع بـ 5,000 ريال.", "يعني الموقع بـ 500 ريال."], &[500.0]),
            ("ar", &["الموقع بـ 5,000 ريال.", "الموقع يحتاج 700 صورة.", "يعني الموقع بـ 500 ريال."], &[500.0]),
            ("ar", &["التوصيل بـ 5 ريال.", "تمام، 50 ريال."], &[50.0]),
            ("ar", &["الخصم 5 بالمية.", "يعني 50 بالمية."], &[50.0]),
            ("ar", &["يحتاج 3 أيام.", "تمام، 30 يوم."], &[30.0]),
            ("ar", &["التطبيق بستة عشر ألف ريال.", "أوكي، ستة عشر."], &[16.0]),
            ("ur", &["ہوسٹنگ 500 ریال کی ہے۔", "ویب سائٹ 5,000 ریال کی ہے۔", "تو ویب سائٹ 500 ریال کی ہے۔"], &[500.0]),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے۔", "ویب سائٹ کو 700 تصویریں چاہئیں۔", "تو ویب سائٹ 500 ریال کی ہے۔"], &[500.0]),
            ("ur", &["ڈیلیوری 5 ریال کی ہے۔", "ٹھیک ہے، 50 ریال۔"], &[50.0]),
            ("ur", &["رعایت 5 فیصد ہے۔", "تو 50 فیصد۔"], &[50.0]),
            ("ur", &["اس میں 3 دن لگیں گے۔", "ٹھیک ہے، 30 دن۔"], &[30.0]),
            ("ur", &["ایپ کے سولہ ہزار ریال ہیں۔", "ٹھیک ہے، سولہ۔"], &[16.0]),
            // What stands behind it is no thing that is counted, or nobody knows. And a bare number may be a percent or a time that lost its word.
            ("en", &["The delivery is 500 riyals.", "Okay, fifty works."], &[50.0]),
            ("ar", &["التوصيل بـ 500 ريال.", "تمام، خمسين يكفي."], &[50.0]),
            ("ur", &["ڈیلیوری 500 ریال کی ہے۔", "ٹھیک ہے، پچاس چلے گا۔"], &[50.0]),
            ("en", &["The discount is 5 percent.", "Okay, fifty."], &[50.0]),
            ("en", &["Okay, five.", "The discount is 50 percent."], &[50.0]),
            ("en", &["It takes 3 days.", "Thirty?"], &[30.0]),
            ("ar", &["الخصم 5 بالمية.", "تمام، خمسين."], &[50.0]),
            ("ar", &["يحتاج 3 أيام.", "ثلاثين؟"], &[30.0]),
            ("ur", &["رعایت 5 فیصد ہے۔", "ٹھیک ہے، پچاس۔"], &[50.0]),
            ("ur", &["اس میں 3 دن لگیں گے۔", "تیس؟"], &[30.0]),
            ("en", &["The website is 16,000 riyals.", "Okay, sixteen cash."], &[16.0]),
            ("en", &["The website is 16,000 riyals.", "Sixteen in total, sir."], &[16.0]),
            ("en", &["The delivery is 500 riyals.", "Okay, fifty sir."], &[50.0]),
            ("en", &["The discount is 5 percent.", "Okay, fifty maximum."], &[50.0]),
            ("en", &["Fifty today.", "So 500 riyals."], &[500.0]),
            ("ar", &["الموقع بـ 16,000 ريال.", "تمام، ستة عشر كاش."], &[16.0]),
            ("ar", &["التوصيل بـ 500 ريال.", "تمام، خمسين حبيبي."], &[50.0]),
            ("ur", &["ویب سائٹ 50 ہزار روپے کی ہے۔", "ٹھیک ہے، پچاس بھائی۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 ریال کی ہے۔", "ٹھیک ہے، پچاس ابھی۔"], &[50.0]),
            ("ar", &["الخصم 40 بالمية.", "نحتاج 4 خزانات."], &[4.0]),
            ("ur", &["رعایت 40 فیصد ہے۔", "ہمیں چار ڈبے چاہئیں۔"], &[4.0]),
            // Endings say nothing: a verb, a name and "very" are no things. Only words of the list are.
            ("en", &["The delivery is 500 riyals.", "Okay, fifty suits me."], &[50.0]),
            ("en", &["The delivery is 500 riyals.", "Fifty includes delivery."], &[50.0]),
            ("en", &["The delivery is 500 riyals.", "Fifty covers everything."], &[50.0]),
            ("en", &["The delivery is 500 riyals.", "Okay, fifty seems fine."], &[50.0]),
            ("en", &["The delivery is 500 riyals.", "Okay, fifty looks good."], &[50.0]),
            ("en", &["The delivery is 500 riyals.", "Okay, fifty guys."], &[50.0]),
            ("en", &["The delivery is 500 riyals.", "Okay, fifty Abbas."], &[50.0]),
            ("en", &["The discount is 5 percent.", "Okay, fifty makes sense."], &[50.0]),
            ("en", &["Okay, fifty looks good.", "The delivery is 500 riyals."], &[500.0]),
            ("ar", &["الموقع بـ 16,000 ريال.", "ستة عشر مرة غالي."], &[16.0]),
            ("ar", &["التوصيل بـ 250 ريال.", "25 مرة كثير."], &[25.0]),
            ("ar", &["التوصيل بـ 500 ريال.", "تمام، خمسين طلب أخير."], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "ٹھیک ہے، پچاس رکھیں۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "پچاس کردیں۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "پچاس لکھیں۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "پچاس بھیجیں۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "پچاس لگائیں۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "پچاس بتائیں۔"], &[50.0]),
            ("ur", &["ویب سائٹ 16 ہزار روپے کی ہے۔", "سولہ رکھیں۔"], &[16.0]),
            ("ur", &["رعایت 5 فیصد ہے۔", "پچاس رکھیں۔"], &[50.0]),
            ("ur", &["اس میں 3 دن لگیں گے۔", "تیس رکھیں۔"], &[30.0]),
            ("ur", &["پچاس رکھیں۔", "ڈیلیوری 500 روپے کی ہے۔"], &[500.0]),
            // One room, one man, a kilo: fifty for it, and not fifty of them.
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "ٹھیک ہے، پچاس کمرے کے۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "پچاس بندے کو دیں۔"], &[50.0]),
            ("ur", &["ڈیلیوری 500 روپے کی ہے۔", "پچاس کلو کے۔"], &[50.0]),
            ("ur-Latn", &["delivery 500 rupay ki hai.", "pachas bande ko dein."], &[50.0]),
            ("en", &["The delivery is 500 riyals.", "Okay, fifty kilo price."], &[50.0]),
            // Neither what is counted nor a percent of the same size explains it away.
            ("en", &["The website is 5,000 riyals.", "It has 5 pages."], &[5.0]),
            ("en", &["The discount is 40 percent.", "We need four boxes."], &[4.0]),
            ("ar", &["الخصم 40 بالمية.", "نحتاج 4 غرف."], &[4.0]),
            ("ur", &["رعایت 40 فیصد ہے۔", "ہمیں چار کرسیاں چاہئیں۔"], &[4.0]),
            ("ar", &["الخصم 40 بالمية.", "نحتاج 4 صناديق."], &[4.0]),
            ("ar", &["الموقع بـ 5,000 ريال.", "فيه 5 صفحات."], &[5.0]),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے۔", "اس میں 5 صفحات ہیں۔"], &[5.0]),
            ("ur-Latn", &["website 5000 riyal ki hai.", "hamein 5 kursiyan chahiye."], &[5.0]),
            ("en", &["The website is 5,000 riyals, and you pay fifty percent first.", "Fifty?"], &[50.0]),
            ("ar", &["الموقع بـ 5,000 ريال، وتدفع 50% أول.", "خمسين؟"], &[50.0]),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے، اور 50% پہلے۔", "پچاس؟"], &[50.0]),
            ("en", &["The website is 5,000 riyals, and you pay fifty percent first.", "Just to be sure: fifteen or fifty?"], &[50.0]),
            ("ar", &["الموقع بـ 5,000 ريال، وتدفع 50% أول.", "للتأكد فقط: خمسة عشر أم خمسون؟"], &[50.0]),
            ("en", &["You pay fifty percent first.", "Fifty?", "Yes. And the website is 5,000 riyals."], &[5_000.0]),
            ("ar", &["تدفع 50% أول.", "خمسين؟", "نعم، والموقع بـ 5,000 ريال."], &[5_000.0]),
            ("ur", &["50% پہلے دیں۔", "پچاس؟", "جی، اور ویب سائٹ 5,000 ریال کی ہے۔"], &[5_000.0]),
            // Other digits, 8 to 12 times: only for the thing that both lines name.
            ("en", &["The website is 5,000 riyals.", "So the website is 450 riyals."], &[450.0]),
            ("en", &["The delivery is 40 riyals.", "Delivery is 350 riyals."], &[350.0]),
            ("ar", &["الموقع بـ 5,000 ريال.", "يعني الموقع بـ 450 ريال."], &[450.0]),
            ("ur", &["ویب سائٹ 5,000 روپے کی ہے۔", "تو ویب سائٹ 450 روپے کی ہے۔"], &[450.0]),
            // The same digits need no thing, and another one that is named changes nothing.
            ("en", &["The website is 5,000 riyals.", "The logo costs 500 riyals."], &[500.0]),
            ("ar", &["الموقع بـ 5,000 ريال.", "الشعار بـ 500 ريال."], &[500.0]),
            ("ur", &["ویب سائٹ 5,000 روپے کی ہے۔", "لوگو 500 روپے کا ہے۔"], &[500.0]),
            // It is a percent only until the price is said once more, and one without a percent before it may be a price.
            ("en", &["How much is the delivery?", "Fifty.", "Okay, 500 riyals."], &[500.0]),
            ("en", &["Fifty?", "You pay fifty percent first.", "The delivery is 500 riyals."], &[500.0]),
            ("en", &["The website is 5,000 riyals, and you pay fifty percent first.", "So 5,000 riyals.", "Fifty?"], &[50.0]),
            ("en", &["You pay fifty percent first.", "The website is 5,000 riyals.", "Fifty riyals?"], &[50.0]),
            ("ur-Latn", &["website ke 5000 riyal honge.", "theek hai, website ke 500 riyal."], &[500.0]),
        ]);
    }

    /// It does not matter how long ago it was said, and in which language.
    #[test]
    fn the_whole_call_counts() {
        let mut talk = vec!["The website is 5,000 riyals."];
        talk.extend(["Good, and how is the family?"; 400]);
        talk.push("So the website is 500 riyals.");
        assert_eq!(marked("en", &talk), [500.0]);
    }

    #[test]
    fn what_is_near_or_of_another_kind_gets_no_mark() {
        check(&[
            ("en", &["The website is 5,000 riyals.", "So the website is 5,000 riyals."], &[]),
            ("en", &["The website is 5,000 riyals.", "The website is 4,000 riyals."], &[]),
            ("en", &["The website is 5,000 riyals.", "It takes 5 days."], &[]),
            ("en", &["The tax is 15 percent.", "The website is 1,500 riyals."], &[]),
            ("en", &["The tax is 15 percent.", "So fifteen hundred."], &[]),
            ("en", &["It takes 5 days.", "Okay, 5,000."], &[]),
            // Other digits, and nobody named the same thing: an ear loses a zero, but it makes no 450 of 5,000.
            ("en", &["The website is 5,000 riyals.", "Okay, 450 riyals."], &[]),
            ("en", &["The website is 5,000 riyals.", "The logo costs 450 riyals."], &[]),
            ("en", &["The website is 5,000 riyals.", "My last price is 450 riyals."], &[]),
            ("en", &["The website is 5,000 riyals, the logo, 450 riyals."], &[]),
            ("en", &["The website is 5,000 riyals.", "For the logo, 450 riyals."], &[]),
            ("en", &["The website is 5,000 riyals.", "The website is fine, the logo is 450 riyals."], &[]),
            ("ar", &["الموقع بـ 5,000 ريال.", "الشعار بـ 450 ريال."], &[]),
            ("ar", &["الموقع بـ 5,000 ريال.", "آخر كلام 450 ريال."], &[]),
            ("ur", &["ویب سائٹ 5,000 روپے کی ہے۔", "لوگو 450 روپے کا ہے۔"], &[]),
            ("ur", &["ویب سائٹ 5,000 روپے کی ہے۔", "میری آخری قیمت 450 روپے ہے۔"], &[]),
            ("en", &["The discount is 5 percent.", "Okay, 55."], &[]),
            ("en", &["The website is 5,000 riyals.", "The website is 500 US dollars."], &[]),
            ("en", &["The website is 50 to 500 riyals."], &[]),
            ("en", &["We need 37 boxes, and we pay 400 riyals."], &[]),
            ("en", &["We pay 400 riyals for 37."], &[]),
            ("en", &["The 37 tanks are 400 riyals."], &[]),
            ("ar", &["سعر 37 خزان 400 ريال."], &[]),
            ("ur", &["37 ٹینک 400 ریال کے۔"], &[]),
            ("ar", &["نبغى 37 كرتون بـ 400 ريال."], &[]),
            ("ur", &["37 ڈبے، 400 ریال۔"], &[]),
            ("ar", &["الموقع بـ 5,000 ريال.", "يحتاج 5 أيام."], &[]),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے۔", "اس میں 5 دن لگیں گے۔"], &[]),
        ]);
    }

    /// Words that nobody can read say nothing, and change nothing.
    #[test]
    fn strange_words_stop_nothing() {
        for text in ["", "٥٠٠", "🙂 500 🙂 5,000", "ß漢 500 riyals", "500 riyals 5,000 riyals 50,000 riyals", "0 riyals 0.0 riyals"] {
            for lang in ["en", "ar", "ur", "ur-Latn", "hi", ""] {
                marked(lang, &[text, text, "The website is 5,000 riyals.", text]);
            }
        }
    }
}
