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
//! all: "500 riyals" or "5 percent", and then "okay, fifty". But not a small one with its thing right behind it, "5 pages", and not "fifty" after "fifty
//! percent", which is that percent. The things are words of a list and never guessed: what is not known there is asked.
//!
//! After our user has chosen a number, the same number for the same thing is quiet, until another one that is ten times away from it is said again.

use std::borrow::Cow;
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
pub struct SaidLine<'a> {
    pub text: Cow<'a, str>,
    pub lang: String,
    pub facts: Cow<'a, [Fact]>,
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

/// "5 pages": a small number without a coin, and right behind it a word of our list of things. "Sixteen cash", "fifty suits me" and "fifty, brother" count nothing.
fn is_count(line: &SaidLine, fact: &Fact) -> bool {
    let is_small = fact.kind == "number" && fact.unit.is_none() && fact.value.as_ref().and_then(Value::as_f64).is_some_and(|value| value < SMALL);
    is_small && is_before(line, fact, |_, word| lists().things.contains(word))
}

/// Whether such a word stands right behind the number, as it is written and as the lists have it. No sign may stand between the two.
fn is_before(line: &SaidLine, fact: &Fact, is_such: impl Fn(&str, &str) -> bool) -> bool {
    let text = Text::new(&line.text, &line.lang);
    let end = text.span(fact.in_shown).filter(|_| has_lists(&line.lang)).map(|at| at.1);
    let next = end.and_then(|end| text.words.iter().find(|word| word.start >= end).filter(|word| text.chars[end..word.start].iter().all(|c| c.is_whitespace())));
    next.is_some_and(|word| is_such(&word.text, &word.word))
}

fn have_one_word(ours: &[String], theirs: &[String]) -> bool {
    ours.iter().any(|word| theirs.iter().any(|other| is_one_word(word, other)))
}

/// Whether all that the first one names stands in the other one too. "I paid 5,000 for the website" and "I paid 500 for the hosting" have one word, and
/// are two things.
fn are_all_in(ours: &[String], theirs: &[String]) -> bool {
    ours.iter().all(|word| theirs.iter().any(|other| is_one_word(word, other)))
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

/// "The hosting is 500 or 5,000?", and then "the website is 5,000": the answer names a thing that the question does not, so it is none. `asked` stands in the line of the
/// question, and `said` in the other one. Between readings that are not ten times apart this asks nothing.
pub fn is_for_another(question: &SaidLine, asked: &Fact, answer: &SaidLine, said: &Fact) -> bool {
    let readings = numbers(asked);
    let is_far = |a: &Number, b: &Number| a.is_of_kind(b) && !a.is_same(b) && (is_power_of_ten(a.times(b)) || TEN.contains(&a.times(b)));
    if !readings.iter().any(|a| readings.iter().any(|b| is_far(a, b))) {
        return false;
    }
    let mut named = things_beside(answer, said);
    if named.is_empty() {
        // "And the website, as I said, 5,000."
        named = Text::new(&answer.text, &answer.lang).words.iter().filter(|word| !word.word.contains(|c: char| c.is_ascii_digit())).filter_map(|word| thing(&word.text)).collect();
    }
    !named.is_empty() && !are_all_in(&named, &things_beside(question, asked))
}

/// What a line says about a number that comes behind it.
enum Said {
    /// It has another one that is ten times away.
    Far,
    /// These are, but they have no coin. Any of them may be a percent without its word, and then it is no price.
    Bare(Vec<usize>),
    /// The same number for the same thing was chosen there.
    Chosen,
    /// The number is a percent of this line, without its word: "5,000 riyals, and fifty percent first." "Fifty?"
    Percent,
}

/// Whether number `k` of line `at` is ten times away from another one that was said before it in this call. `older`: the lines before it by their
/// place in the call, and `None` for one that does not count.
pub fn is_ten_times_away<'a>(line: &SaidLine, k: usize, at: usize, older: &dyn Fn(usize) -> Option<SaidLine<'a>>) -> bool {
    matches!(before(line, k, at, older), Some(Said::Far))
}

/// The first line that says something about it: its own one, and then the newest. What was said before that one does not count any more.
fn before<'a>(line: &SaidLine, k: usize, at: usize, older: &dyn Fn(usize) -> Option<SaidLine<'a>>) -> Option<Said> {
    let number = TenTimes::new(line, k)?;
    let is_price = |line: &SaidLine, one: usize, at: usize| !matches!(before(line, one, at, older), Some(Said::Percent));
    let decided = |line: &SaidLine, at: usize, said: Said| match said {
        Said::Bare(ones) => ones.into_iter().any(|one| is_price(line, one, at)).then_some(Said::Far),
        said => Some(said),
    };
    let here = number.said_here().and_then(|said| decided(line, at, said));
    here.or_else(|| {
        (0..at).rev().find_map(|at| {
            let old = older(at)?;
            number.said_in(&old).and_then(|said| decided(&old, at, said))
        })
    })
}

/// Number `k` of a line.
struct TenTimes<'a> {
    line: &'a SaidLine<'a>,
    fact: &'a Fact,
    new: Number<'a>,
    things: OnceCell<Vec<String>>,
    is_count: OnceCell<bool>,
}

impl<'a> TenTimes<'a> {
    /// `None`: it is no number that can be ten times too large.
    fn new(line: &'a SaidLine<'a>, k: usize) -> Option<Self> {
        let fact = line.facts.get(k)?;
        Some(TenTimes { line, fact, new: Number::of(fact)?, things: OnceCell::new(), is_count: OnceCell::new() })
    }

    /// What stands before it in its own line, and not the other end of its range: "50 to 500". "37 boxes for 400 riyals" in one breath are two things,
    /// so here only the same digits count.
    fn said_here(&self) -> Option<Said> {
        let is_before = |old: &Fact| old.in_shown[1] <= self.fact.in_shown[0] && old.range.as_ref().is_none_or(|range| range.with != self.fact.id);
        self.says(self.line, &is_before, true)
    }

    fn said_in(&self, old_line: &SaidLine) -> Option<Said> {
        self.says(old_line, &|_| true, false)
    }

    /// `counts`: which facts of the line. `only_digits`: only the ones with the same digits are ten times away.
    fn says(&self, line: &SaidLine, counts: &dyn Fn(&Fact) -> bool, only_digits: bool) -> Option<Said> {
        let facts = || line.facts.iter().enumerate().filter(|(_, old)| counts(old));
        let is_percent = |old: &Fact| numbers(old).iter().any(|old| old.kind == "percent" && old.is_same(&self.new));
        // "Fifteen or fifty?", and not "we need 50 chairs"
        let is_of_a_thing = || self.counts() || is_before(self.line, self.fact, |word, _| thing(word).is_some());
        if self.new.is_bare() && facts().any(|(_, old)| is_percent(old)) && !is_of_a_thing() {
            return Some(Said::Percent);
        }
        let far: Vec<usize> = facts().filter(|(_, old)| self.is_far_from(line, old, only_digits)).map(|(k, _)| k).collect();
        let is_bare = |k: &usize| numbers(&line.facts[*k]).iter().all(Number::is_bare);
        if !far.is_empty() {
            return Some(if !self.new.is_bare() && far.iter().all(is_bare) { Said::Bare(far) } else { Said::Far });
        }
        let is_chosen = |old: &Fact| old.state == State::Clear && line.chosen.contains(&old.id) && Number::of(old).is_some_and(|old| old.is_same(&self.new) && old.is_of_kind(&self.new));
        facts().any(|(_, old)| is_chosen(old) && self.is_for_the_same(line, old)).then_some(Said::Chosen)
    }

    fn things(&self) -> &[String] {
        self.things.get_or_init(|| things_beside(self.line, self.fact))
    }

    fn counts(&self) -> bool {
        *self.is_count.get_or_init(|| is_count(self.line, self.fact))
    }

    fn is_far_from(&self, old_line: &SaidLine, old: &Fact, only_digits: bool) -> bool {
        numbers(old).iter().any(|number| {
            if number.is_same(&self.new) || !number.is_of_kind(&self.new) {
                return false;
            }
            let times = number.times(&self.new);
            let (has_same_digits, is_near_ten) = (is_power_of_ten(times), TEN.contains(&times));
            let is_far = if self.has_lost_its_word(number) {
                has_same_digits && is_near_ten
            } else {
                has_same_digits || (is_near_ten && !only_digits && self.has_one_of(&things_beside(old_line, old)))
            };
            is_far && !self.is_count_beside_a_price(old_line, old, number)
        })
    }

    /// One of the two is a percent or a time, and the other one a bare number.
    fn has_lost_its_word(&self, number: &Number) -> bool {
        number.kind != self.new.kind && [number.kind, self.new.kind].iter().any(|kind| matches!(*kind, "percent" | "duration"))
    }

    /// One of them counts things, and the other one is a price, a percent or a time.
    fn is_count_beside_a_price(&self, old_line: &SaidLine, old: &Fact, number: &Number) -> bool {
        number.kind != self.new.kind && (self.counts() || is_count(old_line, old))
    }

    /// All that this line names stands in the old one, or both name nothing.
    fn is_for_the_same(&self, old_line: &SaidLine, old: &Fact) -> bool {
        let theirs = things_beside(old_line, old);
        theirs.is_empty() == self.things().is_empty() && are_all_in(self.things(), &theirs)
    }

    fn has_one_of(&self, theirs: &[String]) -> bool {
        have_one_word(self.things(), theirs)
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
        let said = |at: usize| SaidLine { text: lines[at].0.as_str().into(), lang: lang.into(), facts: lines[at].1.as_slice().into(), chosen: &[] };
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
            ("en", &["The website is 5,000 riyals.", "It has 5 pages."], &[]),
            ("en", &["The website is 5,000 riyals.", "It takes 5 days."], &[]),
            ("en", &["The tax is 15 percent.", "The website is 1,500 riyals."], &[]),
            ("en", &["The tax is 15 percent.", "So fifteen hundred."], &[]),
            ("en", &["It takes 5 days.", "Okay, 5,000."], &[]),
            ("en", &["The discount is 40 percent.", "We need four boxes."], &[]),
            ("ar", &["الخصم 40 بالمية.", "نحتاج 4 غرف."], &[]),
            ("ur", &["رعایت 40 فیصد ہے۔", "ہمیں چار کرسیاں چاہئیں۔"], &[]),
            ("ar", &["الخصم 40 بالمية.", "نحتاج 4 صناديق."], &[]),
            ("ar", &["الموقع بـ 5,000 ريال.", "فيه 5 صفحات."], &[]),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے۔", "اس میں 5 صفحات ہیں۔"], &[]),
            ("ur-Latn", &["website 5000 riyal ki hai.", "hamein 5 kursiyan chahiye."], &[]),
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
            ("ar", &["نبغى 37 كرتون بـ 400 ريال."], &[]),
            ("ur", &["37 ڈبے، 400 ریال۔"], &[]),
            ("en", &["The website is 5,000 riyals, and you pay fifty percent first.", "Fifty?"], &[]),
            ("ar", &["الموقع بـ 5,000 ريال، وتدفع 50% أول.", "خمسين؟"], &[]),
            ("ur", &["ویب سائٹ 5,000 ریال کی ہے، اور 50% پہلے۔", "پچاس؟"], &[]),
            ("en", &["The website is 5,000 riyals, and you pay fifty percent first.", "Just to be sure: fifteen or fifty?"], &[]),
            ("ar", &["الموقع بـ 5,000 ريال، وتدفع 50% أول.", "للتأكد فقط: خمسة عشر أم خمسون؟"], &[]),
            ("en", &["You pay fifty percent first.", "Fifty?", "Yes. And the website is 5,000 riyals."], &[]),
            ("ar", &["تدفع 50% أول.", "خمسين؟", "نعم، والموقع بـ 5,000 ريال."], &[]),
            ("ur", &["50% پہلے دیں۔", "پچاس؟", "جی، اور ویب سائٹ 5,000 ریال کی ہے۔"], &[]),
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
