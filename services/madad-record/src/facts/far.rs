//! A number that may be ten times too large or too small: "5,000 riyals", and "500" somewhere before it in the same call. Both ears may have heard it
//! wrong in the same way, so it gets a mark, and our user is asked for this number alone. No other number is ever offered, and nothing changes.
//!
//! One question decides: was a number of the same kind said before in this call that
//!
//! | | Example |
//! |---|---|
//! | has the same digits but for the zeros or the place of the point, whatever it was for | 5,000 and 500, 5% and 50%, 1.5 and 15 |
//! | or is 8 to 12 times as large or as small, for the same thing or with no thing named beside one of them | 5,000 and "okay, 450" |
//!
//! The kinds are a price, a percent, a time that something takes, and a count. A number without a coin may be a price that lost it, so it is compared
//! with prices too, but not a small one with its thing right behind it, "5 pages", and not "fifty" after "fifty percent", which is that percent.
//!
//! After our user has chosen a number, the same number for the same thing is quiet, until another one that is ten times away from it is said again.

use std::cell::OnceCell;

use serde_json::Value;

use madad_translate::about;

use super::ears;
use super::text::{Text, has_lists};
use super::value::to_core;
use super::words::lists;
use crate::record::{Fact, Reading, State};

/// So many times is about ten times.
const TEN: std::ops::RangeInclusive<f64> = 8.0..=12.0;
/// A smaller number with its thing right behind it is a count and no price.
const SMALL: f64 = 100.0;

/// A line of the call as the record has it now. `chosen`: its numbers that our user tapped, or that the one who said them said again as the answer.
#[derive(Clone, Copy)]
pub struct SaidLine<'a> {
    pub text: &'a str,
    pub lang: &'a str,
    pub facts: &'a [Fact],
    pub chosen: &'a [String],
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

    fn is_same(&self, other: &Number) -> bool {
        (self.value - other.value).abs() < 1e-6 * self.value.max(1.0)
    }

    fn times(&self, other: &Number) -> f64 {
        self.value.max(other.value) / self.value.min(other.value)
    }

    /// Whether both can be for one thing at all.
    fn is_of_kind(&self, other: &Number) -> bool {
        match (self.kind, other.kind) {
            ("percent", "percent") => true,
            ("duration", "duration") => self.unit == other.unit,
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
/// last "and" between two numbers is for the second one. None in a language whose small words we do not know.
fn things_beside(line: &SaidLine, fact: &Fact) -> Vec<String> {
    let text = Text::new(line.text, line.lang);
    let Some(at) = text.span(fact.in_shown).filter(|_| has_lists(line.lang)) else { return Vec::new() };
    let places: Vec<_> = line.facts.iter().filter_map(|fact| text.span(fact.in_shown)).collect();
    let is_in_a_fact = |k: usize| places.iter().any(|(from, to)| (*from..*to).contains(&k));
    let ends = |k: usize| matches!(text.chars[k], '.' | ',' | ';' | ':' | '!' | '?' | '،' | '؛' | '؟' | '۔' | '\n') && !is_in_a_fact(k);
    let from = (0..at.0).rev().find(|k| ends(*k)).map_or(0, |k| k + 1);
    let to = (at.1..text.chars.len()).find(|k| ends(*k)).unwrap_or(text.chars.len());
    let others: Vec<_> = line.facts.iter().filter(|fact| Number::of(fact).is_some()).filter_map(|fact| text.span(fact.in_shown)).collect();
    let and = |from: usize, to: usize| text.words.iter().rev().find(|word| word.start >= from && word.end <= to && lists().is_and(&word.word, line.lang)).map(|word| word.start);
    let from = others.iter().map(|other| other.1).filter(|end| *end <= at.0).max().and_then(|end| and(end, at.0)).map_or(from, |and| and.max(from));
    let to = others.iter().map(|other| other.0).filter(|start| *start >= at.1).min().and_then(|start| and(at.1, start)).map_or(to, |and| and.min(to));
    let is_ours = |start: usize, end: usize| start >= from && end <= to && !is_in_a_fact(start);
    text.words.iter().filter(|word| is_ours(word.start, word.end) && !word.word.contains(|c: char| c.is_ascii_digit())).filter_map(|word| thing(&word.text)).collect()
}

/// "5 pages": a small number without a coin, and right behind it the thing that is counted.
fn is_count(line: &SaidLine, fact: &Fact) -> bool {
    let is_small = fact.kind == "number" && fact.unit.is_none() && fact.value.as_ref().and_then(Value::as_f64).is_some_and(|value| value < SMALL);
    is_small && has_lists(line.lang) && {
        let text = Text::new(line.text, line.lang);
        let end = text.span(fact.in_shown).map(|at| at.1);
        let next = end.and_then(|end| text.words.iter().find(|word| word.start >= end).filter(|word| text.chars[end..word.start].iter().all(|c| c.is_whitespace())));
        next.is_some_and(|word| thing(&word.text).is_some())
    }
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

// ---------------------------------------------------------------- the question

/// Number `k` of a line, and the numbers that were said before it.
pub struct TenTimes<'a> {
    line: SaidLine<'a>,
    fact: &'a Fact,
    new: Number<'a>,
    things: OnceCell<Vec<String>>,
    is_count: OnceCell<bool>,
}

impl<'a> TenTimes<'a> {
    /// `None`: it is no number that can be ten times too large.
    pub fn new(line: SaidLine<'a>, k: usize) -> Option<Self> {
        if NOFAR.with(std::cell::Cell::get) {
            return None;
        }
        let fact = line.facts.get(k)?;
        Some(TenTimes { line, fact, new: Number::of(fact)?, things: OnceCell::new(), is_count: OnceCell::new() })
    }

    /// What its own line says before it. Not the other end of its range: "50 to 500".
    pub fn said_here(&self) -> Option<bool> {
        let is_before = |old: &&Fact| old.in_shown[1] <= self.fact.in_shown[0] && old.range.as_ref().is_none_or(|range| range.with != self.fact.id);
        self.says(&self.line, &self.line.facts.iter().filter(is_before).collect::<Vec<_>>())
    }

    /// What an older line says, when they are asked one after the other, its own line first and then the newest. `Some(true)`: one of its numbers is ten
    /// times away. `Some(false)`: the same number for the same thing was chosen there, or it is a percent of that line, and nothing since then says
    /// another one. `None`: ask the next one.
    pub fn said_in(&self, old_line: &SaidLine) -> Option<bool> {
        self.says(old_line, &old_line.facts.iter().collect::<Vec<_>>())
    }

    fn says(&self, old_line: &SaidLine, facts: &[&Fact]) -> Option<bool> {
        let is_bare = self.new.kind == "number" && self.new.unit.is_none();
        // "5,000 riyals, and fifty percent first." "Fifty?"
        if is_bare && facts.iter().any(|old| numbers(old).iter().any(|old| old.kind == "percent" && old.is_same(&self.new))) {
            return Some(false);
        }
        if facts.iter().any(|old| self.is_far_from(old_line, old)) {
            return Some(true);
        }
        let is_chosen = |old: &Fact| old.state == State::Clear && old_line.chosen.contains(&old.id) && Number::of(old).is_some_and(|old| old.is_same(&self.new) && old.is_of_kind(&self.new));
        facts.iter().any(|old| is_chosen(old) && self.is_for_the_same(old_line, old)).then_some(false)
    }

    fn things(&self) -> &[String] {
        self.things.get_or_init(|| things_beside(&self.line, self.fact))
    }

    fn is_far_from(&self, old_line: &SaidLine, old: &Fact) -> bool {
        numbers(old).iter().any(|number| {
            if number.is_same(&self.new) || !number.is_of_kind(&self.new) {
                return false;
            }
            let times = number.times(&self.new);
            let has_same_digits = is_power_of_ten(times);
            (has_same_digits || TEN.contains(&times)) && !self.is_count_beside_a_price(old_line, old, number) && ((has_same_digits && !STRICT.with(std::cell::Cell::get)) || !self.is_for_another(old_line, old))
        })
    }

    fn is_count_beside_a_price(&self, old_line: &SaidLine, old: &Fact, number: &Number) -> bool {
        (number.kind == "amount" && *self.is_count.get_or_init(|| is_count(&self.line, self.fact))) || (self.new.kind == "amount" && is_count(old_line, old))
    }

    /// Both name a thing, in one language, and it is not the same one. Two languages have two words for one thing.
    fn is_for_another(&self, old_line: &SaidLine, old: &Fact) -> bool {
        let theirs = if self.things().is_empty() || old_line.lang != self.line.lang { Vec::new() } else { things_beside(old_line, old) };
        !theirs.is_empty() && !self.has_one_of(&theirs)
    }

    /// Both name the same thing, or none.
    fn is_for_the_same(&self, old_line: &SaidLine, old: &Fact) -> bool {
        let theirs = things_beside(old_line, old);
        (theirs.is_empty() && self.things().is_empty()) || self.has_one_of(&theirs)
    }

    fn has_one_of(&self, theirs: &[String]) -> bool {
        self.things().iter().any(|word| theirs.iter().any(|other| is_one_word(word, other)))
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
        let mut said: Vec<SaidLine> = lines.iter().map(|(text, facts)| SaidLine { text, lang, facts, chosen: &[] }).collect();
        let last = said.pop().unwrap();
        let is_far = |k: &usize| TenTimes::new(last, *k).is_some_and(|number| number.said_here().or_else(|| said.iter().rev().find_map(|old| number.said_in(old))) == Some(true));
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
            ("en", &["The website is 16,000 riyals.", "Okay, sixteen."], &[16.0]),
            ("en", &["The bag is 1.5 riyals.", "So 15 riyals."], &[15.0]),
            ("en", &["The website is 5,000 riyals.", "Okay, 450 riyals."], &[450.0]),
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
            // It is a percent only until the price is said once more.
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
            ("en", &["The website is 5,000 riyals.", "It has 5 pages."], &[]),
            ("en", &["The website is 5,000 riyals.", "It takes 5 days."], &[]),
            ("en", &["The website is 5,000 riyals.", "The website is 500 US dollars."], &[]),
            ("en", &["The website is 5,000 riyals.", "The logo costs 450 riyals."], &[]),
            ("en", &["The website is 50 to 500 riyals."], &[]),
            ("en", &["The website is 5,000 riyals, and you pay fifty percent first.", "Fifty?"], &[]),
            ("ar", &["الموقع بـ 5,000 ريال، وتدفع 50% أول.", "خمسين؟"], &[]),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے، اور 50% پہلے۔", "پچاس؟"], &[]),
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

thread_local! { pub static NOFAR: std::cell::Cell<bool> = const { std::cell::Cell::new(false) }; pub static STRICT: std::cell::Cell<bool> = const { std::cell::Cell::new(false) }; }
