//! Whether a translation says something else than the one of the same line that stood there before. Both are in the same language, and no
//! model is asked. Whoever read the first one may have said it already, so one mark too many is better than a change that nobody sees.
//!
//! In English numbers, days and times, names and "not" are held against each other, and other words for the same thing are no change. A word
//! that nobody can place is one: it is in no list, and the other text does not have it.
//!
//! Into every other language nothing is compared, and every other word is a change. Arabic and Urdu write a name like any word, without a
//! capital letter, and nobody has a list of all their everyday words: a short name was taken for one of them (28 December 2026).

use std::collections::{HashMap, HashSet};
use std::ops::Range;
use std::sync::LazyLock;

use madad_core::compare::same;
use madad_core::data::{number_words, strings};
use madad_core::key_facts::{Fact, language, read, read_digits};
use madad_core::names::{KnownName, NameList, are_one_name, are_two_people, known_names, sounds};
use madad_core::text::{Token, arabic_letters, fold, tokens};
use madad_core::value::Value;
use serde_json::Value as J;

use crate::check::{counts_differ, without_what};
use crate::lang::{LANGS, Lang};
use crate::words::{Answers, Group, Hit, Level, Text, WORDS, is_pause};

/// The line as it was heard.
#[derive(Clone, Copy, Debug)]
pub struct Said<'a> {
    pub text: &'a str,
    pub lang: &'a str,
}

/// "number", "day", "name", "not" or "word": the first thing that the two say differently. `None`: only other words for the same, and in
/// every language but English only other signs.
pub fn changed(line: Said<'_>, before: &str, now: &str, lang: &str, names: &NameList) -> Option<&'static str> {
    if before == now {
        return None;
    }
    if language(lang) != "en" {
        return (without_signs(before) != without_signs(now)).then_some("word");
    }
    let (was, is) = (Read::new(before, lang), Read::new(now, lang));
    was.lacks(&is)
        .or_else(|| is.lacks(&was))
        .or_else(|| {
            let (before, now) = (was.order(&is), is.order(&was));
            let what = |(kind, _): &(String, Vec<Says>)| if IN_DAYS.iter().any(|day| kind.starts_with(day)) { "day" } else { "number" };
            before.iter().find(|one| !now.contains(one)).map(what)
        })
        .or_else(|| have_swapped(&was, &is).then_some("number"))
        .or_else(|| (was.unread != is.unread).then_some("number"))
        .or_else(|| turned(&was, &is))
        .or_else(|| only_one_says(&was, &is))
        .or_else(|| are_opposite(before, now, lang))
        .or_else(|| was.leaves_out(&is).or_else(|| is.leaves_out(&was)))
        .or_else(|| in_names(line, before, now, &was, &is, names).then_some("name"))
        .or_else(|| in_nots(line, before, now, lang, explained(&was, &is)).then_some("not"))
        .or_else(|| {
            let spoken = Spoken::new(line);
            (was.has_a_word_of_its_own(&is, &spoken) || is.has_a_word_of_its_own(&was, &spoken)).then_some("word")
        })
}

/// The text without spaces and the signs of a sentence. A sign right in front of a digit stays, "1.5" is not "15", and so does a space
/// between two digits. "%" and "/" always stay.
fn without_signs(text: &str) -> String {
    const SIGNS: &str = ".,;:!?…'\"’‘“”«»()[]-–—،؛؟۔ـ";
    let is_unseen = |c: char| c.is_whitespace() || c.is_control() || matches!(c, '\u{200b}'..='\u{200f}' | '\u{202a}'..='\u{202e}' | '\u{2066}'..='\u{2069}' | '\u{feff}');
    let mut all = String::new();
    let mut is_apart = false;
    let mut chars = text.chars().peekable();
    while let Some(c) = chars.next() {
        if is_unseen(c) || (SIGNS.contains(c) && !chars.peek().is_some_and(|next| next.is_numeric())) {
            is_apart = true;
            continue;
        }
        if is_apart && c.is_numeric() && all.ends_with(char::is_numeric) {
            all.push(' ');
        }
        all.push(c);
        is_apart = false;
    }
    all
}

/// "5/6" and "3:4": digits with such a sign between them. Each with its place.
fn signed(chars: &[char]) -> Vec<Range<usize>> {
    let mut all = Vec::new();
    let mut i = 0;
    while i < chars.len() {
        let len = chars[i..].iter().take_while(|c| c.is_numeric() || matches!(c, '/' | ':')).count();
        let run = &chars[i..i + len];
        if let (Some(from), Some(to)) = (run.iter().position(|c| c.is_numeric()), run.iter().rposition(|c| c.is_numeric()))
            && run[from..to].iter().any(|c| !c.is_numeric())
        {
            all.push(i + from..i + to + 1);
        }
        i += len.max(1);
    }
    all
}

const IN_DAYS: [&str; 7] = ["time", "date", "month", "weekday", "day", "prayer", "event"];

/// One thing that a fact says: "18 November at 4:30" says 18, a month and 4.5.
#[derive(Clone, Debug, PartialEq)]
enum Says {
    Number(f64),
    Word(String),
}

/// A text and what the rule needs of it.
struct Read {
    lang: &'static str,
    facts: Vec<(Fact, Vec<Says>)>,
    /// "One day" and "a day", which are left out of the facts.
    ones: Vec<Fact>,
    /// "5/6" can be a day in May or in June, and "3:4" is no time: nobody reads them for sure, so they have to be the same,
    /// in the same order.
    unread: Vec<String>,
    toks: Vec<Word>,
}

/// "Hamza's late" and "eighty-five's too much" without the "'s". Everything else stays at its place.
fn without_s(text: &str) -> String {
    let mut chars: Vec<char> = text.chars().collect();
    for i in 1..chars.len().saturating_sub(1) {
        if matches!(chars[i], '\'' | '’') && chars[i + 1] == 's' && chars[i - 1].is_alphanumeric() && chars.get(i + 2).is_none_or(|c| !c.is_alphanumeric()) {
            chars[i] = ' ';
            chars[i + 1] = ' ';
        }
    }
    chars.into_iter().collect()
}

fn place(fact: &Fact) -> (usize, usize) {
    let at = |n: i64| usize::try_from(n).unwrap_or_default();
    (at(fact.start), at(fact.end))
}

struct Word {
    tok: Token,
    /// The first one of a sentence: it has a capital letter in any case.
    is_first: bool,
    is_not: bool,
    known: Option<KnownName>,
    /// The word, and what is left of it without what Arabic writes in front of it.
    ways: Vec<String>,
    /// A day of the week, or a word for a day, a week, a month or a year.
    is_time: bool,
    /// How it sounds, and how it does without the small words that Arabic writes in front of it.
    sounds: Vec<Vec<String>>,
}

impl Read {
    fn new(text: &str, lang: &str) -> Self {
        let lang = match language(lang) {
            "ar" => "ar",
            "ur" => "ur",
            "ur-Latn" => "ur-Latn",
            _ => "en",
        };
        // "Hamza's late", "eighty-five's too much": what stands before the sign is the name or the number
        let text = if lang == "en" { without_s(text) } else { text.to_string() };
        let (facts, ones): (Vec<_>, Vec<_>) = read(&text, Some(lang)).into_iter().map(|fact| (says(&fact), fact)).map(|(says, fact)| (fact, says)).partition(|(_, says)| !says.is_empty());
        let ones = ones.into_iter().map(|(fact, _)| fact).filter(|fact| fact.unit.is_some()).collect();
        let nots: HashSet<usize> = Lang::of(lang).map(|lang| WORDS.read(&text, lang)).map(|text| (0..text.toks.len()).filter(|i| WORDS.is_not_at(&text, *i) && text.toks[*i].word != "ولا").map(|i| text.toks[i].start).collect()).unwrap_or_default();
        let chars: Vec<char> = text.chars().collect();
        let ends = |c: &char| matches!(c, '.' | '۔' | '!' | '?' | '؟' | ':' | '…' | '—' | '–' | '"' | '“' | '\n');
        let mut known: HashMap<usize, KnownName> = known_names(&text, lang).into_iter().map(|name| (name.start, name)).collect();
        let word = |tok: Token| {
            let is_first = chars[..tok.start].iter().rev().find(|c| !c.is_whitespace()).is_none_or(ends);
            let ways = ways_of(&tok.word, lang);
            let is_time = ways.iter().any(|own| TIMES[lang].contains(own));
            Word { ways, is_time, is_first, is_not: nots.contains(&tok.start), known: known.remove(&tok.start), sounds: sounds_of(&tok, lang), tok }
        };
        let toks = tokens(&text, lang).into_iter().filter(|tok| !tok.word.is_empty()).map(word).collect();
        let is_read = |run: &Range<usize>| facts.iter().any(|(fact, _): &(Fact, Vec<Says>)| !fact.weak && place(fact).0 <= run.start && run.end <= place(fact).1);
        let unread: Vec<String> = signed(&chars).into_iter().filter(|run| !is_read(run)).map(|run| chars[run].iter().collect()).collect();
        let mut read = Read { lang, facts, ones, unread, toks };
        read.join_hundreds(&chars);
        read.take_out_holds();
        read
    }

    /// "A hundred and 15" is 115.
    fn join_hundreds(&mut self, chars: &[char]) {
        let mut i = 0;
        while self.lang == "en" && i + 1 < self.facts.len() {
            let between: String = chars.get(place(&self.facts[i].0).1..place(&self.facts[i + 1].0).0).unwrap_or_default().iter().collect();
            if let ([Says::Number(hundreds)], [Says::Number(rest)], " and ") = (&self.facts[i].1[..], &self.facts[i + 1].1[..], between.as_str())
                && (100.0..1000.0).contains(hundreds) && hundreds % 100.0 == 0.0 && *rest < 100.0 && self.facts[i].0.text.ends_with("hundred")
            {
                let whole = hundreds + rest;
                self.facts.remove(i);
                self.facts[i].1 = vec![Says::Number(whole)];
            }
            i += 1;
        }
    }

    /// "القاعة تسع 120 ضيف": the hall holds 120 guests. تسع is a nine only before what it counts, never before a number or a word with "the".
    fn take_out_holds(&mut self) {
        let is_next = |tok: &Token| tok.word.starts_with("ال") || tok.word.starts_with(|c: char| c.is_ascii_digit());
        let holds: Vec<i64> = self.toks.windows(2).filter(|two| self.lang == "ar" && two[0].tok.word == "تسع" && is_next(&two[1].tok)).map(|two| two[0].tok.start as i64).collect();
        self.facts.retain(|(fact, _)| fact.text != "تسع" || !holds.contains(&fact.start));
    }

    /// The kind of the first thing in it that the other one does not have.
    fn lacks(&self, other: &Read) -> Option<&'static str> {
        self.facts.iter().find(|(fact, says)| !other.has(fact, says, self)).map(|(fact, _)| if IN_DAYS.contains(&fact.kind.as_str()) { "day" } else { "number" })
    }

    fn has(&self, fact: &Fact, wanted: &[Says], other: &Read) -> bool {
        if self.facts.iter().any(|(own, _)| same(own, fact)) {
            return true;
        }
        let is_percent = |one: &Fact| one.kind == "percent";
        let units_fit = |own: &Fact| own.unit == fact.unit && is_percent(own) == is_percent(fact) || (own.unit.is_none() && !is_percent(own)) || (fact.unit.is_none() && !is_percent(fact));
        let is_there = |one: &Says| match one {
            Says::Number(number) => self.facts.iter().any(|(own, all)| all.contains(one) && units_fit(own)) || self.has_word_for(*number),
            Says::Word(_) => self.facts.iter().any(|(_, all)| all.contains(one)) || self.has_words_of(fact, other),
        };
        wanted.iter().all(is_there)
    }

    /// "The third floor" and "floor 3", "half of it" and "50%": a word that alone is no number for the reader.
    fn has_word_for(&self, number: f64) -> bool {
        self.toks.iter().filter(|word| !self.is_in_a_fact(&word.tok) && !self.ones.iter().any(|one| touches(one, &word.tok))).any(|word| number_of(&word.tok.word, self.lang).any(|own| own == number))
    }

    /// "ہفتے کے دن" is the Saturday of "ہفتے کو", and only the second one is read as one. When this text has a day of its own that the other
    /// one does not have, nothing is the same.
    fn has_words_of(&self, fact: &Fact, other: &Read) -> bool {
        let is_new = |own: &Fact| own.kind == fact.kind && !other.facts.iter().any(|(theirs, _)| same(theirs, own));
        !self.facts.iter().any(|(own, _)| is_new(own)) && {
            let words: Vec<String> = tokens(&fact.text, self.lang).iter().map(|tok| bare(&tok.word, self.lang)).filter(|word| word.chars().count() > 1).collect();
            // the "tomorrow" of "the day after tomorrow" is none
            let is_another = |own: &Word| self.facts.iter().any(|(theirs, _)| theirs.kind == fact.kind && touches(theirs, &own.tok));
            words.iter().any(|word| self.toks.iter().any(|own| bare(&own.tok.word, self.lang) == *word && !is_another(own)))
        }
    }

    /// What the other one has too, in the order in which it comes the first time: the numbers of one kind, and the days. "99 dollars for 4
    /// people" is "for 4 people 99 dollars", and "10, no, 15" is not "15, no, 10".
    fn order(&self, other: &Read) -> Vec<(String, Vec<Says>)> {
        let mut all: Vec<(String, Vec<Says>)> = Vec::new();
        for (fact, says) in &self.facts {
            let kind = kind_of(fact);
            if fact.kind == "per" || !other.facts.iter().any(|(theirs, all)| kind_of(theirs) == kind && all.contains(&says[0])) {
                continue;
            }
            let at = all.iter().position(|(known, _)| *known == kind).unwrap_or_else(|| {
                all.push((kind, Vec::new()));
                all.len() - 1
            });
            if !all[at].1.contains(&says[0]) {
                all[at].1.push(says[0].clone());
            }
        }
        all.sort_by(|a, b| a.0.cmp(&b.0));
        all
    }
}

fn touches(fact: &Fact, tok: &Token) -> bool {
    fact.start < tok.end as i64 && fact.end > tok.start as i64
}

/// What `one` has more often than `other`: "next week" of "next week, and next week" against "this week, and next week".
fn left_of<T: PartialEq>(one: &[T], other: &[T]) -> Vec<usize> {
    let mut theirs: Vec<&T> = other.iter().collect();
    let mut left = Vec::new();
    for (i, own) in one.iter().enumerate() {
        match theirs.iter().position(|their| *their == own) {
            Some(at) => drop(theirs.swap_remove(at)),
            None => left.push(i),
        }
    }
    left
}

fn kind_of(fact: &Fact) -> String {
    format!("{} {}", fact.kind, fact.unit.as_deref().unwrap_or_default())
}

/// "5 boxes for 10 dollars" and "10 boxes for 5 dollars": every number is in both, and the money is another one.
fn have_swapped(was: &Read, is: &Read) -> bool {
    let only_in = |one: &Read, other: &Read| -> Vec<String> {
        one.facts.iter().filter(|(fact, says)| fact.unit.is_some() && matches!(says[0], Says::Number(_)) && !other.facts.iter().any(|(theirs, _)| theirs.unit.is_some() && same(theirs, fact))).map(|(fact, _)| kind_of(fact)).collect()
    };
    let gone = only_in(was, is);
    only_in(is, was).iter().any(|kind| gone.contains(kind))
}

/// Without the small words that Arabic writes in front of a word: باليوم, اليوم and يوما.
fn bare(word: &str, lang: &str) -> String {
    if lang != "ar" {
        return word.to_string();
    }
    let short = ["وال", "بال", "فال", "كال", "هال", "لل", "ال"].iter().find_map(|small| word.strip_prefix(small)).filter(|rest| rest.chars().count() > 1);
    let short = short.unwrap_or(word);
    short.strip_suffix('ا').filter(|rest| rest.chars().count() > 1).unwrap_or(short).to_string()
}

/// Nothing for "a" and "one", which every translation may say or leave out, and for "a piece". What it is one of counts: [`turned`].
fn says(fact: &Fact) -> Vec<Says> {
    let word = |what: &str| vec![Says::Word(format!("{} {what}", fact.kind))];
    match (fact.kind.as_str(), &fact.value) {
        ("amount" | "number" | "duration", Value::Num(1.0)) => Vec::new(),
        ("amount" | "percent" | "number" | "duration", Value::Num(number)) => vec![Says::Number(*number)],
        ("time", Value::Num(minutes)) => {
            let hour = (minutes / 60.0).rem_euclid(12.0);
            vec![Says::Number(if hour < 1.0 { hour + 12.0 } else { hour })]
        }
        ("date", Value::Str(date)) => {
            let mut parts = date.split('-');
            let number = |part: Option<&str>| part.and_then(|part| part.parse().ok()).map(Says::Number);
            let day = number(parts.next());
            let month = parts.next().filter(|month| !month.is_empty()).map(|month| Says::Word(format!("month {month}")));
            day.into_iter().chain(month).chain(number(parts.next())).collect()
        }
        ("per", Value::Str(what)) if what == "piece" => Vec::new(),
        ("month" | "weekday" | "day" | "prayer" | "event" | "per" | "code", Value::Str(what)) => word(what),
        ("month" | "code", Value::Num(what)) => word(&what.to_string()),
        _ => Vec::new(),
    }
}

/// "One day" and "one week", "this week" and "next week", "the second floor" and "the third floor": no number of the two differs for the reader,
/// but where one text has one side of a set, the other one has another side.
fn turned(was: &Read, is: &Read) -> Option<&'static str> {
    // "10 now and 10 later" and "20 now and 10 later". "December, on the 20th" is "20 December"
    let all = |read: &Read| -> Vec<(String, Says)> {
        let kind = |fact: &Fact| if fact.kind == "month" { "date ".to_string() } else { kind_of(fact) };
        read.facts.iter().flat_map(|(fact, says)| says.iter().map(|one| (kind(fact), one.clone())).collect::<Vec<_>>()).collect()
    };
    let (one, two) = (all(was), all(is));
    let come = left_of(&two, &one);
    let is_like = |(kind, says): &(String, Says), (theirs, new): &(String, Says)| kind == theirs && matches!(says, Says::Number(_)) == matches!(new, Says::Number(_));
    if let Some(at) = left_of(&one, &two).into_iter().find(|at| come.iter().any(|new| is_like(&one[*at], &two[*new]))) {
        return Some(if IN_DAYS.iter().any(|day| one[at].0.starts_with(day)) { "day" } else { "number" });
    }
    let what = |one: &Fact| (one.kind.clone(), one.unit.clone());
    let ones = |read: &Read| read.ones.iter().map(what).collect::<Vec<_>>();
    if are_turned(&ones(was), &ones(is)) {
        return Some("number");
    }
    WAYS[was.lang].turns.iter().find(|set| {
        let (one, two) = (set.sides_of(was), set.sides_of(is));
        are_turned(&one, &two) && !(set.has_any_order && left_of(&one, &two).is_empty())
    }).map(|set| set.what)
}

/// "Double the old price", "we rarely deliver": where only one of the two says so, it is something else.
fn only_one_says(was: &Read, is: &Read) -> Option<&'static str> {
    let says = |read: &Read, words: &[Vec<String>]| (0..read.toks.len()).any(|i| words.iter().any(|phrase| read.has_at(i, phrase)));
    WAYS[was.lang].in_both.iter().find(|(_, words)| says(was, words) != says(is, words)).map(|(what, _)| *what)
}

/// Whether one of these stands in the place of another one: "a week, and a week" and "a day, and a week", or both the other way round.
fn are_turned<T: PartialEq>(was: &[T], is: &[T]) -> bool {
    let (gone, come) = (left_of(was, is), left_of(is, was));
    if gone.is_empty() && come.is_empty() { was != is } else { !gone.is_empty() && !come.is_empty() }
}

impl Read {
    /// "Before Sunday" and "on Sunday", "more than 500" and "500": the word beside the day or the number stands in only one of the two.
    fn leaves_out(&self, other: &Read) -> Option<&'static str> {
        let has = |phrases: &[Vec<String>]| (0..other.toks.len()).any(|i| phrases.iter().any(|phrase| other.has_at(i, phrase)));
        let is_missing = |set: &&LeftOut| self.says_beside(&set.words, set.of) && !has(&set.words) && !(set.is_anywhere && has(&set.also)) && !other.says_beside(&set.also, set.of);
        WAYS[self.lang].left_out.iter().find(is_missing).map(|set| if set.of == Of::Number { "number" } else { "day" })
    }

    fn has_at(&self, i: usize, phrase: &[String]) -> bool {
        self.toks[i..].len() >= phrase.len() && self.toks[i..].iter().zip(phrase).all(|(word, wanted)| word.ways.contains(wanted))
    }

    /// Whether one of these stands beside a day, or beside a number: with at most one word between them, and no pause.
    fn says_beside(&self, phrases: &[Vec<String>], of: Of) -> bool {
        let is_one = |fact: &Fact| match (IN_DAYS.contains(&fact.kind.as_str()), of) {
            (is_day, Of::Day) => is_day,
            (is_day, Of::Time) => is_day || fact.kind == "duration",
            (_, Of::Long) => fact.kind == "duration",
            (is_day, Of::Number) => !is_day,
        };
        let facts: Vec<Range<usize>> = self.facts.iter().filter(|(fact, _)| is_one(fact)).filter_map(|(fact, _)| {
            let inside = |word: &Word| touches(fact, &word.tok);
            Some(self.toks.iter().position(inside)?..self.toks.iter().rposition(inside)? + 1)
        }).collect();
        let is_fluent = |from: usize, to: usize| from <= to && to - from <= 1 && (from..=to).all(|k| self.toks.get(k).is_none_or(|word| !is_pause(&word.tok.gap, false)));
        (0..self.toks.len()).any(|i| {
            phrases.iter().filter(|phrase| self.has_at(i, phrase)).any(|phrase| {
                let end = i + phrase.len();
                facts.iter().any(|fact| is_fluent(end, fact.start) || is_fluent(fact.end, i) || (fact.start < end && i < fact.end))
            })
        })
    }
}

/// What a word stands beside.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Of {
    Day,
    /// A day, or how long: "after 3 days".
    Time,
    /// Only how long: "3 days ago".
    Long,
    Number,
}

/// Words that only one of two texts may have beside a day or a number.
struct LeftOut {
    of: Of,
    words: Vec<Vec<String>>,
    /// Another way to say it, beside the day or the number of the other text.
    also: Vec<Vec<String>>,
    /// Then at any place of the other text.
    is_anywhere: bool,
}

/// How many "not"s of each text say what the other one says without one: "not open" and "closed".
fn explained(was: &Read, is: &Read) -> [usize; 2] {
    let all = WAYS[was.lang].turns.iter().filter(|set| set.is_denied).map(|set| [set.places_in(was), set.places_in(is)]);
    all.filter(|[one, two]| one.iter().map(|(side, _)| side).eq(two.iter().map(|(side, _)| side))).fold([0, 0], |sum, both| {
        let nots = both.map(|places| places.iter().filter(|(_, is_turned)| *is_turned).count());
        [sum[0] + nots[0], sum[1] + nots[1]]
    })
}

/// "Before Sunday" and "after Sunday", "more than 500" and "less than 500", "no, we can" and "yes, we can". What both say in the same words
/// is taken away first: "by Sunday, then we start" and "after Sunday, then we start".
fn are_opposite(before: &str, now: &str, lang: &str) -> Option<&'static str> {
    let lang = Lang::of(lang)?;
    let (was, is) = (WORDS.read(before, lang), WORDS.read(now, lang));
    let differs = |(at, sides): (usize, &[Group; 2])| {
        // each word of a side, and whether a "not" turns it round: "it takes not more than 10 days" is "10 days at most"
        let words = |side: usize, text: &Text| -> Vec<(usize, Vec<String>, Level)> {
            let hits = |group: &Group, denied: bool| {
                let is_there = move |hit: &Hit| hit.level > Level::Other && (OF_A_LIMIT.contains(&at) && is_denied(text, hit)) == denied;
                let word = |hit: Hit| (hit.at, std::iter::once(denied.to_string()).chain(text.toks[hit.at..hit.at + hit.len].iter().map(|tok| tok.word.clone())).collect(), hit.level);
                group.hits(text).into_iter().filter(is_there).map(word).collect::<Vec<_>>()
            };
            hits(&sides[side], false).into_iter().chain(hits(&sides[1 - side], true)).collect()
        };
        // the best level of a side among the words that the other text does not have as often
        let own = |side: usize, text: &Text, other: &Text| {
            let [mine, theirs] = [text, other].map(|text| words(side, text).into_iter().map(|(_, word, level)| (word, level)).collect::<Vec<_>>());
            left_of(&mine, &theirs).into_iter().map(|at| mine[at].1).max()
        };
        // "less than 500 and more than 300", and the other way round
        let order = |text: &Text| {
            let mut all: Vec<(usize, usize)> = (0..2).flat_map(|side| words(side, text).into_iter().filter(|(_, _, level)| *level == Level::Sure).map(move |(at, ..)| (at, side))).collect();
            all.sort_unstable();
            all.into_iter().map(|(_, side)| side).collect::<Vec<_>>()
        };
        let (one, two) = (order(&was), order(&is));
        let have_swapped = one != two && left_of(&one, &two).is_empty() && left_of(&two, &one).is_empty();
        have_swapped || (0..2).any(|side| {
            let (gone, come) = (own(side, &was, &is), own(1 - side, &is, &was));
            gone.max(come) == Some(Level::Sure) && gone.is_some() && come.is_some() && own(side, &is, &was).is_none() && own(1 - side, &was, &is).is_none()
        })
    };
    if let Some(at) = WORDS.opposites.iter().enumerate().position(differs) {
        return Some(if at == 0 { "day" } else { "number" });
    }
    let says_no = |text: &Text| WORDS.answers(text).iter().any(|answer| *answer != Answers::Not);
    let says_yes = |text: &Text| WAYS[lang.tag()].yes.iter().any(|yes| text.toks.windows(yes.len()).any(|toks| toks.iter().zip(yes).all(|(tok, word)| tok.word == *word)));
    let (no, yes) = ([says_no(&was), says_no(&is)], [says_yes(&was), says_yes(&is)]);
    (no[0] != no[1] && yes[0] != yes[1] && no[0] != yes[0]).then_some("not")
}

/// The pairs of data/words.json that a "not" turns round: "more" and "less", "at least" and "at most".
const OF_A_LIMIT: [usize; 2] = [1, 2];

/// Whether a "not" stands in front of it, in Urdu behind it, without a pause between the two. "At least 15 of them do not eat meat" are 15 or
/// more all the same.
fn is_denied(text: &Text, hit: &Hit) -> bool {
    const NEAR: usize = 8;
    let toks = &text.toks;
    let is_not = |at: usize| WORDS.is_not_at(text, at);
    let is_whole = WORDS.opposites[OF_A_LIMIT[1]].iter().any(|side| side.hits(text).iter().any(|own| {
        let mut words = own.at..own.at + own.len;
        own.level == Level::Sure && words.contains(&hit.at) && !words.any(is_not)
    }));
    !is_whole
        && if matches!(text.lang, Lang::Ur | Lang::UrLatn) {
            (hit.at + hit.len..toks.len()).take(NEAR).take_while(|at| !is_pause(&toks[*at].gap, false)).any(is_not)
        } else {
            (0..hit.at).rev().take(NEAR).take_while(|at| !is_pause(&toks[at + 1].gap, false)).any(is_not)
        }
}

/// Words of which each says something else than the others: "this", "next" and "last" week.
struct Turn {
    what: &'static str,
    /// Only so many words from a day, a week, a month or a year: "next week", and not "the next box".
    beside: Option<usize>,
    /// Of two sides a "not" makes the other one: "not open" is "closed".
    is_denied: bool,
    /// Two of them may change places: "at 3 o'clock on that day".
    has_any_order: bool,
    /// Not inside of a date or a time: "the second floor", and not "the second of May".
    is_alone: bool,
    sides: Vec<Vec<Vec<String>>>,
}

impl Turn {
    fn sides_of(&self, text: &Read) -> Vec<usize> {
        self.places_in(text).into_iter().map(|(side, _)| side).collect()
    }

    /// The sides that a text has, and whether a "not" makes it that one. The longest words first: "بعد الظهر" is no "الظهر".
    fn places_in(&self, text: &Read) -> Vec<(usize, bool)> {
        let toks = &text.toks;
        let is_time = |i: Option<usize>| i.and_then(|i| toks.get(i)).is_some_and(|word| word.is_time || text.is_in_a_day(&word.tok));
        let mut all = Vec::new();
        let mut i = 0;
        while i < toks.len() {
            let found = self.sides.iter().enumerate().flat_map(|(side, phrases)| phrases.iter().filter(|phrase| text.has_at(i, phrase)).map(move |phrase| (phrase.len(), side))).max_by_key(|(len, _)| *len);
            let Some((len, side)) = found else {
                i += 1;
                continue;
            };
            let is_right_place = self.beside.is_none_or(|far| is_time(Some(i)) || (1..=far).any(|k| is_time(i.checked_sub(k)) || is_time(Some(i + len + k - 1))));
            if is_right_place && !(self.is_alone && text.is_in_a_date(&toks[i].tok)) {
                let is_turned = self.is_denied && text.is_denied(i..i + len);
                all.push((if is_turned { 1 - side } else { side }, is_turned));
            }
            i += len;
        }
        all
    }
}

/// A word, and what is left of it without what Arabic writes in front of it.
fn ways_of(word: &str, lang: &str) -> Vec<String> {
    let mut all = vec![word.to_string(), bare(word, lang)];
    if lang == "ar" {
        let rest = |small: char| word.strip_prefix(small).filter(|rest| rest.chars().count() > 2);
        all.extend(['و', 'ف', 'ب', 'ل', 'ك'].into_iter().filter_map(rest).flat_map(|rest| [rest.to_string(), bare(rest, lang)]));
    }
    all
}

/// The days of the week, and the words for a day, a week, a month and a year.
static TIMES: LazyLock<HashMap<&'static str, HashSet<String>>> = LazyLock::new(|| {
    let table = number_words();
    let lists = [&table["units"]["duration"], &table["when"]["weekday"]];
    let all: Vec<String> = lists.into_iter().filter_map(J::as_object).flat_map(|list| list.values().flat_map(strings)).collect();
    let times = |lang: Lang| (lang.tag(), all.iter().chain(&strings(&TABLE["times"])).filter(|word| !word.contains(' ')).flat_map(|word| ways_of(&fold(word, lang.tag()), lang.tag())).collect());
    LANGS.into_iter().map(times).collect()
});

/// The numbers that a word can be which alone counts for nothing: "both", "second", "half", الثالث, and every one in digits.
fn number_of<'a>(word: &'a str, lang: &'a str) -> impl Iterator<Item = f64> + 'a {
    let table = &number_words()["numbers"][lang];
    let short = bare(word, lang);
    let is_it = move |name: &str| {
        let name = fold(name, lang);
        name == word || name == short
    };
    let find = |list: &J| list.as_object().into_iter().flatten().find(|(name, _)| is_it(name)).and_then(|(_, number)| number.as_f64());
    let has = |list: &J| strings(list).iter().any(|name| is_it(name));
    let part = |name: &str, number: f64| has(&table[name]).then_some([number, number * 100.0]);
    let both = ["both", "couple", "كلا", "كلتا", "دونوں"].contains(&word).then_some(2.0);
    let digits = read_digits(word).map(|(number, _)| number);
    let all = [digits, both, find(&table["ordinal"]), find(&table["value"])];
    all.into_iter().flatten().chain(part("half", 0.5).into_iter().flatten()).chain(part("quarter", 0.25).into_iter().flatten()).collect::<Vec<_>>().into_iter()
}

/// Whether one denies what the other does not. The line itself tells which of the two ways is only another way of saying it: "nothing
/// serious" for a line that has a "not" as well. Never for a limit: "only half" and "not half" both have a part of "nothing but half".
fn in_nots(line: Said<'_>, before: &str, now: &str, lang: &str, explained: [usize; 2]) -> bool {
    let Some(lang) = Lang::of(lang) else { return false };
    let (was, is) = (WORDS.read(before, lang), WORDS.read(now, lang));
    let (mut gone, mut come) = (Nots::of(&without_what(&was, &is), Some(&is)), Nots::of(&without_what(&is, &was), Some(&was)));
    (gone.count, come.count) = (gone.count.saturating_sub(explained[0]), come.count.saturating_sub(explained[1]));
    if gone.says_the_same(&come) {
        return denies_another_word(&was, &is);
    }
    let Some(said) = Lang::of(line.lang).map(|lang| WORDS.read(line.text, lang)) else { return true };
    let has_limit = [&gone, &come, &Nots::of(&said, None)].iter().any(|nots| nots.is_limit);
    has_limit || gone.without_one != come.without_one || counts_differ(&said, &was) || counts_differ(&said, &is)
}

/// "We cannot deliver, but we can pay" and "we can deliver, but we cannot pay": as many "not"s, and each text says without one what the other
/// one denies.
fn denies_another_word(was: &Text, is: &Text) -> bool {
    /// So many words beside a "not" can be what it denies: "cannot deliver", "Omar can't".
    const NEAR: usize = 2;
    let nots = |text: &Text| -> Vec<usize> { (0..text.toks.len()).filter(|i| WORDS.is_not_at(text, *i)).collect() };
    let (gone, come) = (nots(was), nots(is));
    // Something else is said between the two: behind a pause, or a "but".
    let is_apart = |text: &Text, one: usize, two: usize| {
        let and = &WAYS[text.lang.tag()].and;
        (one.min(two) + 1..=one.max(two)).any(|k| {
            let tok = &text.toks[k];
            tok.gap.contains([',', '،', '.', '۔', ';', '؛', '?', '؟', '—', '–']) || and.iter().any(|word| word[..] == [tok.word.clone()]) || (text.lang == Lang::Ar && tok.word.starts_with('و') && tok.word.chars().count() > 3 && !SHARED.contains(&tok.word) && number_of(&tok.word, "ar").next().is_none())
        })
    };
    let is_near = |text: &Text, nots: &[usize], i: usize| nots.iter().any(|not| i.abs_diff(*not) <= NEAR && !is_apart(text, i, *not));
    let denied = |text: &Text, nots: &[usize]| -> HashSet<String> {
        (0..text.toks.len()).filter(|i| !nots.contains(i) && is_near(text, nots, *i)).map(|i| text.toks[i].word.clone()).filter(|word| word.chars().count() > 2).collect()
    };
    let (in_was, in_is) = (denied(was, &gone), denied(is, &come));
    let is_free = |word: &String, text: &Text, nots: &[usize]| {
        let mut places = (0..text.toks.len()).filter(|i| text.toks[*i].word == *word).peekable();
        places.peek().is_some() && places.all(|i| nots.iter().all(|not| is_apart(text, i, *not)))
    };
    in_was.difference(&in_is).any(|word| is_free(word, is, &come)) && in_is.difference(&in_was).any(|word| is_free(word, was, &gone))
}

/// The "not"s of a text.
struct Nots {
    /// Those that deny something.
    count: usize,
    /// The ones of these that are no "not" for the tables: "failed", "disagreed".
    without_one: usize,
    /// "We do not start unless you pay" is "we start only if you pay": this "not" is not counted, and the other text needs such a limit too.
    is_limit: bool,
    can_be_one: bool,
}

impl Nots {
    fn says_the_same(&self, other: &Self) -> bool {
        self.count == other.count && (!self.is_limit || other.is_limit || other.can_be_one) && (!other.is_limit || self.is_limit || self.can_be_one)
    }

    /// `other`: the text that it is held against. "Unsafe" is a "not" when that one says "safe".
    fn of(text: &Text, other: Option<&Text>) -> Self {
        let table = &WAYS[text.lang.tag()];
        let mut toks = text.toks.clone();
        let has = |toks: &[Token], phrases: &[Vec<String>]| -> Vec<Range<usize>> {
            let at = |i: usize| phrases.iter().filter(|phrase| toks[i..].len() >= phrase.len() && toks[i..].iter().zip(*phrase).all(|(tok, word)| tok.word == *word)).map(|phrase| i..i + phrase.len()).max_by_key(|range| range.len());
            (0..toks.len()).filter_map(at).collect()
        };
        for range in has(&toks, &table.harmless) {
            toks[range].iter_mut().for_each(|tok| tok.word = "=nothing".to_string());
        }
        let denies = has(&toks, &table.denies);
        denies.iter().flat_map(Clone::clone).for_each(|k| toks[k].word = "=denies".to_string());
        let mut without_one = denies.len();
        let says = |text: &Text, word: &str| text.toks.iter().any(|tok| tok.word == word);
        for tok in &mut toks {
            if other.is_some_and(|other| without_un(&tok.word, text.lang).any(|word| says(other, word) && !says(text, word))) {
                tok.word = "=denies".to_string();
                without_one += 1;
            }
        }
        for i in 0..toks.len() {
            // "وماء" is "and water", and "we can't, not until you pay" has one "not"
            let is_water = text.lang == Lang::Ar && toks[i].text.ends_with("ماء");
            let is_again = toks[i].word == "not" && toks.get(i + 1).is_some_and(|next| ["until", "till", "unless"].contains(&next.word.as_str())) && (0..i).any(|k| WORDS.is_not_at(text, k));
            if is_water || is_again {
                toks[i].word = "=nothing".to_string();
            }
            // "14؟ ولا 40؟" and "مشمولة ولا إضافية؟" ask "or", and "وما راح" is "and will not"
            let is_asked = text.asks.get(i) == Some(&true) && !toks[..i].iter().any(|tok| ["لا", "ما", "مو", "مب", "لم", "لن", "ليس"].contains(&tok.word.as_str()));
            if toks[i].word == "ولا" && (is_asked || toks[i].gap.contains(['؟', '?'])) {
                toks[i].word = "=or".to_string();
            }
            if let Some(not) = toks[i].word.strip_prefix('و').filter(|_| text.lang == Lang::Ar).filter(|rest| ["ما", "مو", "مب", "لم", "لن", "ليس"].contains(rest)) {
                toks[i].word = not.to_string();
            }
        }
        let without = has(&toks, &table.without);
        without.iter().flat_map(Clone::clone).for_each(|k| toks[k].word = "=without".to_string());
        let with = has(&toks, &table.with);
        let mut left = Text { lang: text.lang, toks, asks: text.asks.clone(), marked: Vec::new() };
        let count = WORDS.noes(&left) + without_one;
        let is_limit = !without.is_empty();
        let can_be_one = !has(&left.toks, &table.also).is_empty();
        if !with.is_empty() {
            // "unless" is a "not" of its own for the tables
            with.iter().flat_map(Clone::clone).for_each(|k| left.toks[k].word = "=limit".to_string());
            let without = WORDS.noes(&left);
            let is_tied = without > 0;
            return Self { count: if is_tied { without + without_one - 1 } else { count }, without_one, is_limit: is_limit || is_tied, can_be_one };
        }
        Self { count, without_one, is_limit, can_be_one }
    }
}

/// "Safe" of "unsafe", and "come" not of "income".
fn without_un(word: &str, lang: Lang) -> impl Iterator<Item = &str> {
    let small: &[&str] = match lang {
        Lang::En => &["un", "in", "im", "ir", "il", "dis", "non", "non-"],
        Lang::Ur => &["نا", "بے"],
        Lang::Ar | Lang::UrLatn => &[],
    };
    let is_whole = lang == Lang::En && EVERYDAY.contains(word) && (!word.starts_with("un") || word == "unless");
    small.iter().filter(move |_| !is_whole).filter_map(|small| word.strip_prefix(small)).filter(|rest| rest.chars().count() > 2)
}

/// What data/changed.json says for one language, in the words of the tables.
#[derive(Default)]
struct Ways {
    harmless: Vec<Vec<String>>,
    with: Vec<Vec<String>>,
    also: Vec<Vec<String>>,
    without: Vec<Vec<String>>,
    and: Vec<Vec<String>>,
    denies: Vec<Vec<String>>,
    yes: Vec<Vec<String>>,
    turns: Vec<Turn>,
    left_out: Vec<LeftOut>,
    in_both: Vec<(&'static str, Vec<Vec<String>>)>,
}

static TABLE: LazyLock<J> = LazyLock::new(|| serde_json::from_str(include_str!("../data/changed.json")).expect("data/changed.json"));

static WAYS: LazyLock<HashMap<&'static str, Ways>> = LazyLock::new(|| {
    let phrases = |list: &J, lang: Lang| -> Vec<Vec<String>> { strings(list).iter().map(|phrase| tokens(phrase, lang.tag()).into_iter().map(|tok| tok.word).filter(|word| !word.is_empty()).collect()).filter(|words: &Vec<String>| !words.is_empty()).collect() };
    let left_out = |lang: Lang| -> Vec<LeftOut> {
        let of = |set: &J| match set["of"].as_str() {
            Some("day") => Of::Day,
            Some("time") => Of::Time,
            Some("long") => Of::Long,
            _ => Of::Number,
        };
        let set = |set: &J| LeftOut { of: of(set), is_anywhere: set["anywhere"] == true, words: phrases(&set["words"][lang.tag()], lang), also: phrases(&set["also"][lang.tag()], lang) };
        TABLE["left_out"].as_array().into_iter().flatten().map(set).collect()
    };
    let turns = |lang: Lang| -> Vec<Turn> {
        let sides = |set: &J| set["sides"].as_array().into_iter().flatten().map(|side| phrases(&side[lang.tag()], lang)).collect();
        let what = |set: &J| ["day", "not"].into_iter().find(|what| set["what"] == *what).unwrap_or("number");
        let beside = |set: &J| set["beside"].as_u64().and_then(|far| usize::try_from(far).ok());
        TABLE["turns"].as_array().into_iter().flatten().map(|set| Turn { what: what(set), beside: beside(set), is_denied: set["denied"] == true, has_any_order: set["any_order"] == true, is_alone: set["alone"] == true, sides: sides(set) }).collect()
    };
    let in_both = |lang: Lang| -> Vec<(&'static str, Vec<Vec<String>>)> {
        let what = |set: &J| if set["what"] == "not" { "not" } else { "number" };
        TABLE["in_both"].as_array().into_iter().flatten().map(|set| (what(set), phrases(&set["words"][lang.tag()], lang))).collect()
    };
    let ways = |lang: Lang| {
        let words = |list: &J| -> Vec<Vec<String>> { strings(list).iter().map(|phrase| WORDS.read(phrase, lang).toks.into_iter().map(|tok| tok.word).collect()).collect() };
        let (harmless, limits) = (&TABLE["harmless"][lang.tag()], &TABLE["limits"][lang.tag()]);
        (lang.tag(), Ways { harmless: words(harmless), with: words(&limits["with"]), also: words(&limits["also"]), without: words(&TABLE["without"][lang.tag()]), and: words(&TABLE["and"][lang.tag()]), denies: words(&TABLE["denies"][lang.tag()]), yes: words(&TABLE["yes"][lang.tag()]), turns: turns(lang), left_out: left_out(lang), in_both: in_both(lang) })
    };
    LANGS.into_iter().map(ways).collect()
});

static NO_NAMES: LazyLock<HashSet<String>> = LazyLock::new(|| strings(&TABLE["no_names"]).iter().map(|word| fold(word, if arabic_letters(word) { "ar" } else { "en" })).collect());

/// Every English word of the lists in data/changed.json.
static LISTED: LazyLock<HashSet<String>> = LazyLock::new(|| {
    fn collect(value: &J, all: &mut Vec<String>) {
        match value {
            J::Object(map) => {
                map.get("en").into_iter().for_each(|list| all.extend(strings(list)));
                map.values().for_each(|value| collect(value, all));
            }
            J::Array(list) => list.iter().for_each(|value| collect(value, all)),
            _ => {}
        }
    }
    let mut all = Vec::new();
    collect(&TABLE, &mut all);
    all.iter().flat_map(|phrase| tokens(phrase, "en")).map(|tok| tok.word).filter(|word| !word.is_empty()).collect()
});

static SHARED: LazyLock<HashSet<String>> = LazyLock::new(|| strings(&TABLE["shared"]).iter().flat_map(|word| ["ar", "ur"].map(|lang| ways_of(&fold(word, lang), lang))).flatten().collect());

/// Whether somebody or something with a name stands in only one of the two.
fn in_names(line: Said<'_>, before: &str, now: &str, was: &Read, is: &Read, names: &NameList) -> bool {
    let ids = |text: &str| -> HashSet<Vec<String>> { names.find(text, was.lang).into_iter().map(|found| found.ids).collect() };
    let spoken = Spoken::new(line);
    ids(before) != ids(now) || was.lacks_a_name(is, &spoken) || is.lacks_a_name(was, &spoken) || are_two(was, is, &spoken) || have_changed_places(was, is, &spoken)
}

fn sounds_of(tok: &Token, lang: &str) -> Vec<Vec<String>> {
    let mut all = vec![sounds(&tok.text)];
    if lang == "ar" {
        let without = |small: &&str| tok.text.strip_prefix(*small).filter(|rest| rest.chars().count() > 2).map(sounds);
        all.extend(["و", "ف", "ب", "ل", "ك", "ال", "وال", "بال", "لل", "وب", "ول"].iter().filter_map(without));
    }
    all.retain(|sounds| !sounds.is_empty());
    all
}

impl Read {
    /// Whether this one has a name that the other one does not have, neither in another spelling.
    fn lacks_a_name(&self, other: &Read, spoken: &Spoken) -> bool {
        let is_same = |own: &Word, theirs: &Word| {
            // سلمان and سلیمان sound alike for the lists of Urdu, and both are in them: two names
            let differ = |one: &str, two: &str| are_two_people(one, two, self.lang) || (self.lang == "ur" && fold(one, "ur") != fold(two, "ur"));
            // and so they are when only one of them is in a list. The last letter is written in many ways: نادیہ, نادیا
            let end = |word: &str| fold(word, "ur").trim_end_matches(['ا', 'ہ', 'ی', 'ے']).to_string();
            let is_latin = !arabic_letters(&own.tok.text) && !arabic_letters(&theirs.tok.text);
            let are_two = || match (&own.known, &theirs.known) {
                // Tim and Tom, Maya and Maha: the same sounds, and other vowels
                _ if is_latin => !are_one_name(&spelling(&own.tok.text), &spelling(&theirs.tok.text)),
                _ if have_other_vowels(&own.tok.word, &theirs.tok.word) => true,
                // هادي and هدى, ناصر and نصر: everybody knows both
                (Some(one), Some(two)) => differ(&one.name, &two.name) || (self.lang == "ar" && long_vowels(&one.name) != long_vowels(&two.name)),
                (Some(_), None) => self.lang == "ur" && end(&own.tok.text) != end(&theirs.tok.text),
                _ => false,
            };
            // جو and جا have the same one sound
            let is_short = || arabic_letters(&own.tok.text) && spoken.says_short(own);
            let is_spelled_alike = is_latin && spelling(&own.tok.text) == spelling(&theirs.tok.text);
            own.tok.word == theirs.tok.word || is_spelled_alike || (!is_short() && own.sounds.iter().any(|sounds| theirs.sounds.contains(sounds)) && !are_two())
        };
        self.toks.iter().any(|word| (self.is_name(word, spoken) || self.may_be_name(word, spoken)) && !other.toks.iter().any(|theirs| is_same(word, theirs)))
    }

    /// "The fifth of May" and "the second hour", and not "the fifth": that can be the fifth floor.
    fn is_in_a_date(&self, tok: &Token) -> bool {
        self.facts.iter().any(|(fact, says)| (fact.kind != "date" || says.len() > 1) && touches(fact, tok))
    }

    fn is_in_a_day(&self, tok: &Token) -> bool {
        self.facts.iter().any(|(fact, _)| IN_DAYS.contains(&fact.kind.as_str()) && touches(fact, tok))
    }

    /// Whether a "not" stands a few words in front of it, in Urdu behind it or right in front, without a pause between the two.
    fn is_denied(&self, words: Range<usize>) -> bool {
        const NEAR: usize = 4;
        let is_whole = |at: usize| self.toks.get(at).is_some_and(|word| !is_pause(&word.tok.gap, false));
        if self.lang.starts_with("ur") {
            (words.end..self.toks.len()).take(NEAR).take_while(|at| is_whole(*at)).any(|at| self.toks[at].is_not) || words.start.checked_sub(1).is_some_and(|at| is_whole(words.start) && self.toks[at].is_not)
        } else {
            (0..words.start).rev().take(NEAR).take_while(|at| is_whole(at + 1)).any(|at| self.toks[at].is_not)
        }
    }

    fn is_in_a_fact(&self, tok: &Token) -> bool {
        self.facts.iter().any(|(fact, _)| touches(fact, tok))
    }

    fn is_none(&self, word: &Word, spoken: &Spoken) -> bool {
        let is_short = word.sounds.iter().all(|sounds| sounds.len() < 2) && !has_capital(&word.tok) && !spoken.says_short(word);
        self.is_in_a_fact(&word.tok) || is_short || NO_NAMES.contains(&word.tok.word) || word.known.as_ref().is_some_and(|name| NO_NAMES.contains(&fold(&name.name, self.lang)))
    }

    /// A word that nobody here can place: it is no name, which is held against those of the other text, it is in no list, and the other
    /// text does not have it.
    fn has_a_word_of_its_own(&self, other: &Read, spoken: &Spoken) -> bool {
        let is_there = |word: &Word| other.toks.iter().any(|theirs| theirs.tok.word == word.tok.word);
        // "60%", "$99": the sign is a word of its own for the reader, and stands in the fact like the digits
        let is_sign = |tok: &Token| tok.word.ends_with(|c: char| !c.is_alphabetic()) && (self.is_in_a_fact(tok) || self.ones.iter().any(|one| touches(one, tok)));
        let is_number = |tok: &Token| is_sign(tok) || number_of(&tok.word, self.lang).next().is_some();
        let is_listed = |tok: &Token| is_everyday(&tok.word) || LISTED.contains(&tok.word) || NO_NAMES.contains(&tok.word) || is_number(tok);
        self.toks.iter().any(|word| !is_there(word) && !self.is_name(word, spoken) && !is_listed(&word.tok))
    }

    fn is_name(&self, word: &Word, spoken: &Spoken) -> bool {
        if self.is_none(word, spoken) {
            return false;
        }
        match &word.known {
            Some(name) if !name.is_word => return true,
            // زين is "good" as well, and صالح is a man when the line says it too
            Some(_) if spoken.says(word) => return true,
            _ => {}
        }
        if arabic_letters(&word.tok.text) { spoken.lang == "en" && (spoken.says(word) || spoken.says_short(word)) } else { can_be_name(word) }
    }
}

/// A name in no list between Arabic and Urdu, where no capital letter tells it from another word. The line says it as it sounds, and it is
/// none of the many everyday words that both languages write alike.
impl Read {
    fn may_be_name(&self, word: &Word, spoken: &Spoken) -> bool {
        let is_long = word.sounds.first().is_some_and(|sounds| sounds.len() > 2);
        let are_both = arabic_letters(&word.tok.text) && spoken.lang != "en" && spoken.lang != self.lang;
        are_both && is_long && !self.is_none(word, spoken) && spoken.says(word) && !word.ways.iter().any(|own| SHARED.contains(own))
    }
}

/// "Riyadh" and "Riyad", "Alnoor" and "Al Noor".
fn spelling(name: &str) -> String {
    without_al(name).replace("dh", "d")
}

/// "Alnoor" and "Al Noor".
fn without_al(name: &str) -> &str {
    let rest = ["Al-", "El-", "al-", "el-", "Al", "El"].iter().find_map(|small| name.strip_prefix(small));
    rest.filter(|rest| rest.chars().count() > 2).unwrap_or(name)
}

/// An English word with a capital letter: every one inside of a sentence, and at its beginning one that is no everyday word.
fn can_be_name(word: &Word) -> bool {
    has_capital(&word.tok) && !(word.is_first && is_everyday(&word.tok.word))
}

fn is_everyday(word: &str) -> bool {
    EVERYDAY.contains(word) || ["s", "es", "d", "ed", "ing"].iter().filter_map(|end| word.strip_suffix(end)).any(|rest| rest.len() > 2 && EVERYDAY.contains(rest))
}

static EVERYDAY: LazyLock<HashSet<&'static str>> = LazyLock::new(|| include_str!("../data/everyday_en.txt").lines().collect());

/// A short name with its vowels: Joe and جو, Bob and بوب. An "a" is left out, because Arabic letters write only a long one.
fn letter_by_letter(name: &str) -> Vec<String> {
    let mut all: Vec<String> = Vec::new();
    let mut is_vowel = false;
    for c in name.chars().flat_map(char::to_lowercase) {
        let vowel = match c {
            'o' | 'u' | 'w' | 'و' => Some("O"),
            'e' | 'i' | 'y' | 'ي' | 'ی' | 'ے' => Some("I"),
            'a' | 'ا' | 'أ' | 'آ' | 'ى' => Some(""),
            _ => None,
        };
        match (vowel, c) {
            (Some(""), _) => {}
            // "oe" and "oy" are one
            (Some(sound), _) if !is_vowel => all.push(sound.to_string()),
            (Some(_), _) => {}
            (None, 'h' | 'ه' | 'ہ' | 'ح') => all.push("H".to_string()),
            (None, _) => all.extend(sounds(&c.to_string())),
        }
        is_vowel = vowel.is_some();
    }
    all
}

/// The long vowels of a word behind each of its consonants.
fn long_vowels(word: &str) -> Vec<Vec<char>> {
    let mut all = vec![Vec::new()];
    for c in word.chars() {
        let vowel = match c {
            'و' => 'O',
            'ي' | 'ی' | 'ے' => 'I',
            'ا' | 'أ' | 'إ' | 'آ' | 'ى' | 'ة' | 'ه' | 'ہ' => 'A',
            _ => {
                all.push(Vec::new());
                continue;
            }
        };
        if let Some(last) = all.last_mut() {
            last.push(vowel);
        }
    }
    all
}

/// تيم and توم, سامر and سمير: Arabic letters write only the long vowels, and here they are others or stand at another place. One more or one
/// less is the same name in another spelling: برندن, براندن.
fn have_other_vowels(one: &str, two: &str) -> bool {
    let (one, two) = (long_vowels(one), long_vowels(two));
    let more = |one: &[Vec<char>], two: &[Vec<char>]| one.iter().zip(two).any(|(a, b)| a.len() > b.len());
    let is_another = one.iter().zip(&two).any(|(a, b)| !a.is_empty() && !b.is_empty() && a.iter().all(|vowel| !b.contains(vowel)));
    one.len() == two.len() && (is_another || (more(&one, &two) && more(&two, &one)))
}

/// "Khalid pays Omar" and "Omar pays Khalid": the same names, and each does what the other one did. Only for two that everybody knows or that the
/// line says as names; when more than two stand there, any other order counts.
fn have_changed_places(was: &Read, is: &Read, spoken: &Spoken) -> bool {
    let names = |read: &Read| -> Vec<Vec<String>> {
        let mut all: Vec<Vec<String>> = Vec::new();
        for word in read.toks.iter().filter(|word| read.is_name(word, spoken)) {
            // a word in letters that nobody here reads aloud has no sounds: then it is known by its letters
            let sounds = word.known.as_ref().map(|name| sounds(&name.name)).or_else(|| word.sounds.first().cloned()).unwrap_or_else(|| vec![word.tok.word.clone()]);
            if !all.contains(&sounds) {
                all.push(sounds);
            }
        }
        all
    };
    let (was, is) = (names(was), names(is));
    let common = |one: &[Vec<String>], other: &[Vec<String>]| -> Vec<Vec<String>> { one.iter().filter(|name| other.contains(name)).cloned().collect() };
    common(&was, &is) != common(&is, &was)
}

/// "I'm" and "I'll" have one letter before the sign, a name has more.
fn has_capital(tok: &Token) -> bool {
    let mut letters = tok.text.chars();
    letters.next().is_some_and(char::is_uppercase) && letters.next().is_some_and(char::is_alphabetic)
}

/// The letters of a sound are those that it can be: ب is a "b" or a "p". So a name in two alphabets has the same sounds when each pair has
/// a letter in common.
fn are_alike(one: &[String], two: &[String]) -> bool {
    one.len() == two.len() && one.iter().zip(two).all(|(a, b)| a.chars().any(|c| b.contains(c)))
}

/// The words of the line as they sound.
struct Spoken {
    lang: &'static str,
    /// Those that can be a name: of an English line only the ones with a capital letter.
    names: Vec<Vec<String>>,
    /// The names of an English line that have only one sound, letter by letter: Joe, Lee, Bob.
    short: Vec<Vec<String>>,
}

impl Spoken {
    fn new(line: Said<'_>) -> Self {
        let read = Read::new(line.text, line.lang);
        let is_name = |word: &&Word| read.lang != "en" || (!NO_NAMES.contains(&word.tok.word) && (word.known.is_some() || can_be_name(word)));
        let (names, short): (Vec<&Word>, Vec<&Word>) = read.toks.iter().filter(is_name).partition(|word| word.sounds.iter().any(|sounds| sounds.len() > 1));
        let names = names.into_iter().flat_map(|word| &word.sounds).filter(|sounds| sounds.len() > 1).cloned().collect();
        Spoken { lang: read.lang, names, short: if read.lang == "en" { short.into_iter().map(|word| letter_by_letter(&word.tok.text)).filter(|name| name.len() > 1).collect() } else { Vec::new() } }
    }

    fn says(&self, word: &Word) -> bool {
        word.sounds.iter().any(|sounds| self.names.iter().any(|name| are_alike(sounds, name)))
    }

    fn says_short(&self, word: &Word) -> bool {
        !self.short.is_empty() && self.short.iter().any(|name| are_alike(name, &letter_by_letter(&word.tok.text)))
    }
}

/// Arabic and Urdu write a name with the same letters as every other word, and most names are in no list. But when both have a word that
/// the other one lacks beside the same word, one of the two is a word of the line as it sounds, and they sound nearly alike, then a name
/// was heard in two ways. An English line writes a name with a capital letter, so "part" is none: پرزہ, پارٹ.
fn are_two(was: &Read, is: &Read, spoken: &Spoken) -> bool {
    let own = |one: &Read, other: &Read| -> Vec<(Vec<String>, [Option<String>; 2])> {
        let theirs: HashSet<&Vec<String>> = other.toks.iter().flat_map(|word| &word.sounds).collect();
        let near = |i: Option<usize>| i.and_then(|i| one.toks.get(i)).map(|word| word.tok.word.clone());
        let is_alone = |word: &Word| arabic_letters(&word.tok.text) && word.sounds.first().is_some_and(|sounds| sounds.len() > 2) && !word.sounds.iter().any(|sounds| theirs.contains(sounds));
        let beside = |i: usize| [near(i.checked_sub(1)), near(Some(i + 1))];
        one.toks.iter().enumerate().filter(|(_, word)| is_alone(word)).filter_map(|(i, word)| Some((word.sounds.first()?.clone(), beside(i)))).collect()
    };
    let is_beside_the_same = |one: &[Option<String>; 2], two: &[Option<String>; 2]| one[0] == two[0] || one[1] == two[1];
    let (was, is) = (own(was, is), own(is, was));
    was.iter().any(|(one, at)| is.iter().any(|(two, there)| is_beside_the_same(at, there) && spoken.names.iter().any(|heard| are_alike(heard, one) || are_alike(heard, two)) && is_near(one, two)))
}

/// One sound more, less or another one. An "s" more is only the English plural: پیمنٹس.
fn is_near(one: &[String], two: &[String]) -> bool {
    let plural = |longer: &[String], shorter: &[String]| longer.last().is_some_and(|last| last == "s") && longer[..longer.len() - 1] == *shorter;
    if plural(one, two) || plural(two, one) {
        return false;
    }
    let same = one.iter().zip(two).take_while(|(a, b)| a == b).count();
    let (one, two) = (&one[same..], &two[same..]);
    match (one.len(), two.len()) {
        (a, b) if a == b => a > 0 && one[1..] == two[1..],
        (a, b) if a == b + 1 => one[1..] == *two,
        (a, b) if b == a + 1 => two[1..] == *one,
        _ => false,
    }
}
