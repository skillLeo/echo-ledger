//! What goes out. A question is not cleaned of private words: nobody can do that for sure, because a name that was first
//! said in this call stands on no list. It is only recognised. When every word of it is known and it asks for one of the
//! public subjects of `data/public.json`, the search is written from the English words of that table. So nothing of the
//! call can leave, and a question with a word nobody knows here starts no search.
//!
//! This module takes no pack, no lines, no names and no rules: there is no way to hand them in.

use std::fmt;

use madad_core::key_facts::{self, Fact, guess_lang};

use crate::data::{Kind, Names, TABLE, What};
use crate::phrases::{Hit, Word, sentences, words};

/// A longer text is not a question for the web.
const LONGEST: usize = 1_000;

/// A day of the calendar, without a time zone: the caller knows which day it is for the user.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Date {
    pub year: i32,
    pub month: u32,
    pub day: u32,
}

const MONTHS: [&str; 12] =
    ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];

impl Date {
    /// None for a day no calendar has.
    pub fn new(year: i32, month: u32, day: u32) -> Option<Date> {
        ((2000..=2199).contains(&year) && (1..=12).contains(&month) && day >= 1 && day <= Self::length(year, month))
            .then_some(Date { year, month, day })
    }

    /// 0 is Monday.
    pub(crate) fn day_of_week(self) -> usize {
        let days = (1..self.month).map(|month| Date::length(self.year, month)).sum::<u32>() + self.day;
        let before = i64::from(self.year - 1);
        ((before * 365 + before / 4 - before / 100 + before / 400 + i64::from(days) + 6) % 7) as usize
    }

    pub(crate) fn length(year: i32, month: u32) -> u32 {
        match month {
            2 if year % 4 == 0 && (year % 100 != 0 || year % 400 == 0) => 29,
            2 => 28,
            4 | 6 | 9 | 11 => 30,
            _ => 31,
        }
    }

    pub(crate) fn before(self) -> Date {
        match (self.month, self.day) {
            (1, 1) => Date { year: self.year - 1, month: 12, day: 31 },
            (month, 1) => Date { month: month - 1, day: Self::length(self.year, month - 1), ..self },
            (_, day) => Date { day: day - 1, ..self },
        }
    }
}

impl fmt::Display for Date {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "{} {} {}", self.day, MONTHS[(self.month as usize - 1).min(11)], self.year)
    }
}

/// Why a question starts no search. A closed list without any word of the question, so it can go into a log.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NoSearch {
    /// The user's own country is not one of the nine.
    Home,
    TooLong,
    /// None of the public subjects.
    NoSubject,
    TwoSubjects,
    /// It asks what the two sides said, paid or agreed: that is in the file, not on the web.
    ThisDeal,
    /// It says something, or asks for a yes or a no.
    NotAsked,
    /// "When do I pay VAT": the subject is public, but the table has no search for this.
    AnotherKind,
    OtherCountry,
    TwoCountries,
    OtherYear,
    OtherDay,
    /// A rate without two known currencies.
    Currencies,
    /// Opening hours without an office.
    NoOffice,
    /// A word that is not known here. It may be a name.
    UnknownWord,
}

impl NoSearch {
    pub fn word(self) -> &'static str {
        match self {
            NoSearch::Home => "home",
            NoSearch::TooLong => "too_long",
            NoSearch::NoSubject => "no_subject",
            NoSearch::TwoSubjects => "two_subjects",
            NoSearch::ThisDeal => "this_deal",
            NoSearch::NotAsked => "not_asked",
            NoSearch::AnotherKind => "another_kind",
            NoSearch::OtherCountry => "other_country",
            NoSearch::TwoCountries => "two_countries",
            NoSearch::OtherYear => "other_year",
            NoSearch::OtherDay => "other_day",
            NoSearch::Currencies => "currencies",
            NoSearch::NoOffice => "no_office",
            NoSearch::UnknownWord => "unknown_word",
        }
    }
}

/// A search that may go out. It holds places in the table, a year and a day, and no text of the question.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Search {
    pub(crate) subject: usize,
    pub(crate) country: usize,
    pub(crate) year: i32,
    pub(crate) holiday: Option<usize>,
    pub(crate) office: Option<usize>,
    /// From and to.
    pub(crate) currencies: Option<(usize, usize)>,
    pub(crate) today: Date,
    /// The question names a city, a state or a zone. What holds there no page of the country can say, so nothing is looked up.
    pub(crate) is_about_a_part: bool,
}

impl Search {
    /// `home`: the two letters of the user's country. `lang`: the language of the question, when it is known.
    pub fn from_question(text: &str, lang: Option<&str>, home: &str, today: Date) -> Result<Search, NoSearch> {
        let home = TABLE.countries.iter().position(|c| c.code == home).ok_or(NoSearch::Home)?;
        if text.chars().count() > LONGEST {
            return Err(NoSearch::TooLong);
        }
        let sentences: Vec<Sentence> = sentences(text).iter().map(|s| Sentence::read(s, lang)).collect();
        // The last sentence that names a subject is the question; the ones around it can only name the country.
        let asked = sentences.iter().rposition(|s| s.subject().is_some()).ok_or(NoSearch::NoSubject)?;
        let around: Vec<usize> =
            sentences.iter().enumerate().filter(|(n, _)| *n != asked).flat_map(|(_, s)| s.countries().map(|(c, _)| c)).collect();
        let around = around.first().copied().filter(|first| around.iter().all(|c| c == first));
        let is_about_a_part = sentences.iter().any(|sentence| !TABLE.parts.scan(&sentence.words).is_empty());
        Ok(Search { is_about_a_part, ..sentences[asked].search(home, around, today)? })
    }

    /// The words that go to the web, all of them from the table.
    pub fn text(&self) -> String {
        let table = &*TABLE;
        let currency = |of: fn((usize, usize)) -> usize| self.currencies.map_or("", |c| table.currencies[of(c)].name.as_str());
        table.subjects[self.subject]
            .ask
            .replace("{country}", &table.countries[self.country].name)
            .replace("{year}", &self.year.to_string())
            .replace("{day}", self.holiday.map_or("", |d| &table.holidays[d].name))
            .replace("{office}", self.office.map_or("", |o| &table.offices[o]))
            .replace("{from}", currency(|c| c.0))
            .replace("{to}", currency(|c| c.1))
            .replace("{day_today}", &self.today.to_string())
    }

    /// The subject's fixed name in the table, for a log or a counter.
    pub fn subject_id(&self) -> &'static str {
        &TABLE.subjects[self.subject].id
    }

    pub fn subject(&self) -> &'static Names {
        &TABLE.subjects[self.subject].names
    }

    pub fn kind(&self) -> Kind {
        TABLE.subjects[self.subject].kind
    }

    /// The two letters of the country it asks about.
    pub fn country(&self) -> &'static str {
        &TABLE.countries[self.country].code
    }

    /// The official sites the first try is limited to.
    pub fn sites(&self) -> &'static [String] {
        &TABLE.countries[self.country].sites
    }
}

struct Sentence {
    words: Vec<Word>,
    hits: Vec<Hit<What>>,
    facts: Vec<Fact>,
}

impl Sentence {
    fn read(text: &str, lang: Option<&str>) -> Sentence {
        let words = words(text);
        Sentence { hits: TABLE.find(&words), words, facts: key_facts::read(text, Some(lang.unwrap_or_else(|| guess_lang(text)))) }
    }

    fn has(&self, what: What) -> bool {
        self.hits.iter().any(|h| h.what == what)
    }

    fn countries(&self) -> impl Iterator<Item = (usize, usize)> {
        self.hits.iter().filter_map(|h| match h.what {
            What::Country(n) => Some((n, h.from)),
            _ => None,
        })
    }

    fn currencies(&self) -> Vec<What> {
        let mut out: Vec<What> = Vec::new();
        for hit in self.hits.iter().filter(|h| matches!(h.what, What::Currency(_) | What::SharedCurrency(_))) {
            if !out.contains(&hit.what) {
                out.push(hit.what);
            }
        }
        out
    }

    /// The public subject this sentence names, with its first word: Err for two of them.
    fn subject(&self) -> Option<Result<(usize, usize), NoSearch>> {
        let named = |h: &Hit<What>| match h.what {
            What::Subject { is, .. } => Some((is, h.from)),
            What::Holiday(_) => Some((TABLE.holiday, h.from)),
            _ => None,
        };
        let mut found = self.hits.iter().filter_map(named);
        let Some(first) = found.next() else {
            // "How many rupees is one dollar": two currencies are the subject.
            let first = self.hits.iter().find(|h| matches!(h.what, What::Currency(_) | What::SharedCurrency(_)))?;
            return (self.currencies().len() == 2).then_some(Ok((TABLE.exchange, first.from)));
        };
        Some(if found.all(|(is, _)| is == first.0) { Ok(first) } else { Err(NoSearch::TwoSubjects) })
    }

    /// Whether the word belongs to a number, an amount, a time or a day.
    fn in_fact(&self, word: usize, kinds: &[&str]) -> bool {
        let (start, end) = (self.words[word].start as i64, self.words[word].end as i64);
        self.facts.iter().any(|f| kinds.contains(&f.kind.as_str()) && f.start <= start && end <= f.end)
    }

    fn search(&self, home: usize, around: Option<usize>, today: Date) -> Result<Search, NoSearch> {
        const NUMBERS: [&str; 6] = ["amount", "percent", "number", "duration", "time", "per"];
        let table = &*TABLE;
        let (subject, at) = self.subject().ok_or(NoSearch::NoSubject)??;
        if self.has(What::ThisDeal) {
            return Err(NoSearch::ThisDeal);
        }
        if self.has(What::OtherCountry) {
            return Err(NoSearch::OtherCountry);
        }

        // Every word must be known: from the table, a part of a number, the year, or the name somebody is called by.
        let known = |n: usize| self.hits.iter().any(|h| h.from <= n && n < h.to);
        let called = self.called(&known);
        let mut year = None;
        for (n, word) in self.words.iter().enumerate() {
            if let Some(y) = word.forms[0].parse::<i32>().ok().filter(|y| word.forms[0].len() == 4 && (1900..2200).contains(y)) {
                year = Some(y);
            } else if !known(n) && !called.contains(&n) && !self.in_fact(n, &NUMBERS) {
                return Err(NoSearch::UnknownWord);
            }
        }

        self.asked(subject)?;

        let by_word = self.has(What::NextYear).then_some(today.year + 1).or(self.has(What::ThisYear).then_some(today.year));
        let year = match (year, by_word) {
            (Some(a), Some(b)) if a != b => return Err(NoSearch::OtherYear),
            (a, b) => a.or(b).unwrap_or(today.year),
        };
        let dated = table.subjects[subject].ask.contains("{year}");
        if year != today.year && !(dated && year == today.year + 1) {
            return Err(NoSearch::OtherYear);
        }

        let named = self.country(at)?.or(around);
        let mut search =
            Search { subject, country: named.unwrap_or(home), year, holiday: None, office: None, currencies: None, today, is_about_a_part: false };
        if subject == table.exchange {
            if self.has(What::OtherDay) {
                return Err(NoSearch::OtherDay);
            }
            search.currencies = Some(self.exchange(search.country, home).ok_or(NoSearch::Currencies)?);
        } else if subject == table.holiday {
            search.holiday = self.one(|w| if let What::Holiday(n) = w { Some(n) } else { None });
            if search.holiday.is_none() {
                return Err(NoSearch::TwoSubjects);
            }
        } else if subject == table.hours {
            search.office = Some(self.one(|w| if let What::Office(n) = w { Some(n) } else { None }).ok_or(NoSearch::NoOffice)?);
        }
        Ok(search)
    }

    /// The one thing of a sort this sentence names; None for none and for two.
    fn one(&self, sort: impl Fn(What) -> Option<usize>) -> Option<usize> {
        let mut all = self.hits.iter().filter_map(|h| sort(h.what));
        let first = all.next()?;
        all.all(|n| n == first).then_some(first)
    }

    /// "Ali, what is …" and "يا علي كم …": the words that only call somebody. Never a word that could change the
    /// question: at most two before the first comma, none of them known here, and none that means another case.
    fn called(&self, known: &impl Fn(usize) -> bool) -> std::ops::Range<usize> {
        let table = &*TABLE;
        let calls = |n: usize| self.words[n].forms.iter().any(|f| table.calls.contains(f));
        let from = (0..self.words.len()).find(|n| !calls(*n)).unwrap_or(0);
        let comma = self.words.iter().skip(1).position(|w| w.gap.contains([',', '،'])).map(|n| n + 1);
        let to = match comma {
            Some(comma) if comma > from && comma - from <= 2 => comma,
            _ if from > 0 && matches!(self.words[from - 1].forms[0].as_str(), "يا") => from + 1,
            _ => return 0..0,
        };
        let changes = !table.signs.scan(&self.words[from..to]).is_empty();
        if changes || (from..to).any(known) { 0..0 } else { from..to }
    }

    /// Whether it asks for this subject's kind of value: "how much", "when", "what is", or only the subject and a country.
    fn asked(&self, subject: usize) -> Result<(), NoSearch> {
        const VALUES: [&str; 6] = ["amount", "percent", "number", "duration", "time", "date"];
        let table = &*TABLE;
        let kind = table.subjects[subject].kind;
        // The value stands in the sentence already: "VAT is 15%", "Is VAT 15%?".
        if subject != table.exchange && self.facts.iter().any(|f| f.kind == kind.word()) {
            return Err(NoSearch::NotAsked);
        }
        let kinds: Vec<&Hit<What>> =
            self.hits.iter().filter(|h| matches!(h.what, What::Kind(_)) && !self.in_fact(h.from, &VALUES)).collect();
        if !kinds.is_empty() {
            return if kinds.iter().any(|h| h.what == What::Kind(kind)) { Ok(()) } else { Err(NoSearch::AnotherKind) };
        }
        // Urdu "kya" asks for a yes or a no when it stands first.
        let yes_no = |h: &Hit<What>| h.from == 0 && self.words[0].forms.iter().any(|f| table.yes_no_first.contains(f));
        if self.hits.iter().any(|h| h.what == What::Asks && !yes_no(h)) {
            return Ok(());
        }
        let bare = |h: &Hit<What>| {
            h.what != What::Filler || (h.from..h.to).all(|n| self.words[n].forms.iter().any(|f| table.links.contains(f)))
        };
        let yes_no = self.hits.iter().any(yes_no);
        if !yes_no && self.hits.iter().all(bare) { Ok(()) } else { Err(NoSearch::NotAsked) }
    }

    /// The country the sentence names. Of two, the one that stands nearer to the subject; two side by side ("in Saudi and
    /// Oman") are both asked about, and one of them would be half an answer.
    fn country(&self, at: usize) -> Result<Option<usize>, NoSearch> {
        let named: Vec<&Hit<What>> = self.hits.iter().filter(|h| matches!(h.what, What::Country(_))).collect();
        if named.windows(2).any(|two| two[0].what != two[1].what && two[1].from <= two[0].to + 1) {
            return Err(NoSearch::TwoCountries);
        }
        let near = |c: usize| self.countries().filter(|(n, _)| *n == c).map(|(_, from)| from.abs_diff(at)).min();
        let Some(best) = self.countries().map(|(_, from)| from.abs_diff(at)).min() else { return Ok(None) };
        let mut nearest = self.countries().map(|(c, _)| c).filter(|c| near(*c) == Some(best));
        let first = nearest.next();
        if nearest.all(|c| Some(c) == first) { Ok(first) } else { Err(NoSearch::TwoCountries) }
    }

    /// From and to. One currency alone is asked for in the country's own; "riyal" is the one of the named country or of
    /// the user's.
    fn exchange(&self, country: usize, home: usize) -> Option<(usize, usize)> {
        let table = &*TABLE;
        let own = |c: usize| table.countries[c].currency;
        let one = |what: What| match what {
            What::Currency(n) => Some(n),
            What::SharedCurrency(n) => [own(country), own(home)].into_iter().find(|c| table.currencies[*c].unit == table.shared[n]),
            _ => None,
        };
        let named = self.currencies().into_iter().map(one).collect::<Option<Vec<usize>>>()?;
        let (from, to) = match named[..] {
            [from] => (from, own(country)),
            [a, b] => {
                // "How many rupees is one dollar": what is counted is what it comes to.
                let first = self.hits.iter().find(|h| matches!(h.what, What::Currency(_) | What::SharedCurrency(_)))?.from;
                let counted = self.hits.iter().any(|h| matches!(h.what, What::Kind(_)) && h.to == first);
                if counted { (b, a) } else { (a, b) }
            }
            _ => return None,
        };
        (from != to).then_some((from, to))
    }
}
