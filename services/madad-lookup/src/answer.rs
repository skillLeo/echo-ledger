//! What comes back in. A page can say anything, also things written for a machine to obey. So nothing of the model's
//! sentence is shown, and of a page only one sentence, after these checks:
//!
//! - The value is read by our own number reader from the words the page is quoted with, and the model must say the same
//!   value. A number that stands only in the model's sentence is not shown.
//! - The quote is about the subject, the country and the year that were asked, and not about an exemption, the past, a plan
//!   or a part of the country.
//! - The page stands among the search's results, on an ordinary https address.
//! - No link, address, phone number, order or hidden sign in the quote or the title; otherwise the page is not used at all.
//!   (The site's own name may stand there: "VAT rates - GOV.UK".)
//! - An official page is enough alone; of other pages two different sites must say the same. Two values: not sure, also when
//!   they stand on one page ("2 and 3 December") or the second one is that of a part of the country.

use madad_core::key_facts::{self, Fact, guess_lang};
use madad_core::text;
use serde_json::Value as J;

use crate::data::{Kind, Names, Sign, TABLE, What};
use crate::phrases::{Hit, Word, sentences, words};
use crate::question::{Date, Search};
use crate::request::NOT_FOUND;

const LONGEST_QUOTE: usize = 300;
const LONGEST_TITLE: usize = 120;

/// Why there is no answer. The user reads "I am not sure" for all of them; [`Why::word`] is for the log.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Why {
    /// Longer than [`crate::LIMIT`].
    TooSlow,
    /// No connection, or it broke.
    NoConnection,
    /// The key is not accepted.
    Key,
    Busy,
    /// The company refused the request (400 and the like).
    Request,
    /// The company's server failed.
    Server,
    /// The search tool gave one of its error words.
    Search(SearchError),
    /// The search found no page.
    Nothing,
    /// Pages, but none that says the value in a way that can be shown.
    NoValue,
    /// Pages with different values.
    TwoValues,
    /// `pause_turn`, `max_tokens`: the answer is not finished.
    NotFinished,
    /// The model declined.
    Refused,
    /// An answer that cannot be read.
    Unreadable,
}

/// The error words of the search tool, as the company writes them. They come with the status 200.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum SearchError {
    TooManyRequests,
    InvalidToolInput,
    MaxUsesExceeded,
    QueryTooLong,
    RequestTooLarge,
    Unavailable,
    /// A word that is not on the company's page.
    Other,
}

impl SearchError {
    const ALL: [SearchError; 7] = [
        SearchError::TooManyRequests,
        SearchError::InvalidToolInput,
        SearchError::MaxUsesExceeded,
        SearchError::QueryTooLong,
        SearchError::RequestTooLarge,
        SearchError::Unavailable,
        SearchError::Other,
    ];

    fn word(self) -> &'static str {
        match self {
            SearchError::TooManyRequests => "too_many_requests",
            SearchError::InvalidToolInput => "invalid_tool_input",
            SearchError::MaxUsesExceeded => "max_uses_exceeded",
            SearchError::QueryTooLong => "query_too_long",
            SearchError::RequestTooLarge => "request_too_large",
            SearchError::Unavailable => "unavailable",
            SearchError::Other => "other",
        }
    }
}

impl Why {
    /// One fixed word for the log: never a word of a page, a question or an error text.
    pub fn word(self) -> &'static str {
        match self {
            Why::TooSlow => "too_slow",
            Why::NoConnection => "no_connection",
            Why::Key => "key",
            Why::Busy => "busy",
            Why::Request => "request",
            Why::Server => "server",
            Why::Search(error) => error.word(),
            Why::Nothing => "nothing",
            Why::NoValue => "no_value",
            Why::TwoValues => "two_values",
            Why::NotFinished => "not_finished",
            Why::Refused => "refused",
            Why::Unreadable => "unreadable",
        }
    }
}

/// A value read from a page.
#[derive(Clone, Debug, PartialEq)]
pub enum Value {
    Percent(f64),
    /// `currency`: three letters.
    Amount { value: f64, currency: &'static str },
    /// `unit`: hour, day, week, month.
    Duration { value: f64, unit: String },
    /// Without a year when the day is the same every year and the page names none.
    Date { year: Option<i32>, month: u32, day: u32 },
    /// monday, tuesday …, in the order of the page.
    Weekdays(Vec<String>),
    /// Minutes since midnight.
    Hours { from: u32, to: u32 },
}

/// "At least 60 days", "not more than 90 days".
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Bound {
    Exact,
    AtLeast,
    AtMost,
}

/// An answer that may be shown, with its source: site and title as plain text, nothing to press. It is never kept as a
/// fact of a file: a rate or a holiday goes out of date without anybody seeing it.
#[derive(Clone, Debug, PartialEq)]
pub struct Found {
    pub subject: &'static Names,
    pub subject_id: &'static str,
    /// Two letters.
    pub country: &'static str,
    pub value: Value,
    pub bound: Bound,
    /// The page's own sentence.
    pub quote: String,
    pub quote_lang: &'static str,
    /// The page's host without "www.".
    pub site: String,
    pub title: String,
    /// The page's address without its query, for the proof of the contract. Never a link on the screen.
    pub url: String,
    /// The page is one of the country's official ones.
    pub official: bool,
    /// The day it was looked up.
    pub day: Date,
}

/// The rule that refused a page the model quotes, in the order they are asked. For the counts of whoever measures; our user reads "I am
/// not sure" for all of them.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
pub enum Rule {
    /// Not among the results, no ordinary address, or no words.
    NoPage,
    /// A sign that is not in the list, a link, a number to call, an order.
    Unsafe,
    /// The page of a rate is not of today.
    Old,
    /// No sentence with a number or a day of the asked kind.
    NoNumber,
    Subject,
    Country,
    /// It speaks of a city, a state or a zone of the country.
    Part,
    /// An exemption, the past, a plan.
    AnotherCase,
    Bounds,
    Not,
    /// Two values in one sentence, or in two sentences of the quote.
    TwoValues,
    Year,
    /// The model's own words do not say it.
    NotSaid,
    TooLong,
    /// The sentence has a word that nobody has looked at: a place, "rose by", "the day after".
    Words,
    /// Another number or day stands in the sentence or beside it.
    Beside,
    /// Another number or day belongs to it: "2 and 3 December". The page has the answer, and it is two.
    Joined,
}

/// A page the model quotes.
struct Page {
    found: Found,
    owner: String,
}

pub(crate) fn read(answer: &J, search: &Search) -> Result<Found, Why> {
    match answer["stop_reason"].as_str() {
        Some("end_turn") => {}
        Some("pause_turn" | "max_tokens" | "tool_use" | "stop_sequence" | "model_context_window_exceeded") => return Err(Why::NotFinished),
        Some("refusal") => return Err(Why::Refused),
        _ => return Err(Why::Unreadable),
    }
    let blocks = answer["content"].as_array().ok_or(Why::Unreadable)?;

    // What was found, and the first error word. An error after a search that worked ("max_uses_exceeded") changes nothing.
    let mut results: Vec<&J> = Vec::new();
    let mut error = None;
    let mut searched = false;
    for block in blocks.iter().filter(|b| b["type"] == "web_search_tool_result") {
        match &block["content"] {
            J::Array(list) => {
                searched = true;
                results.extend(list.iter().filter(|r| r["type"] == "web_search_result"));
            }
            other => {
                let word = other["error_code"].as_str().unwrap_or_default();
                let known = SearchError::ALL.into_iter().find(|e| e.word() == word).unwrap_or(SearchError::Other);
                error = error.or(Some(known));
            }
        }
    }
    match error {
        Some(error) if !searched => return Err(Why::Search(error)),
        _ if results.is_empty() => return Err(Why::Nothing),
        _ => {}
    }

    let texts: Vec<&str> = blocks.iter().filter(|b| b["type"] == "text").filter_map(|b| b["text"].as_str()).collect();
    let whole = texts.concat();
    // What we told it to say when no page has the value, or the pages do not agree.
    if whole.contains(NOT_FOUND) {
        return Err(Why::NoValue);
    }
    let whole = Text::read(&whole);
    let mut pages: Vec<Page> = Vec::new();
    let (mut parts, mut is_joined) = (Vec::new(), false);
    for block in blocks.iter().filter(|b| b["type"] == "text") {
        let said = Said { here: Text::read(block["text"].as_str().unwrap_or_default()), whole: &whole };
        for quoted in block["citations"].as_array().into_iter().flatten() {
            // The address and the title come from the result, not from the citation.
            let result = results.iter().find(|r| quoted["type"] == "web_search_result_location" && r["url"].is_string() && r["url"] == quoted["url"]);
            match result.ok_or(Rule::NoPage).and_then(|r| page(&said, quoted["cited_text"].as_str().ok_or(Rule::NoPage)?, r, search, &mut parts)) {
                Ok(page) => pages.push(page),
                Err(rule) => is_joined |= rule == Rule::Joined,
            }
        }
    }
    // The page has the answer, and it is two: a second search could only find one half of it.
    if is_joined {
        return Err(Why::TwoValues);
    }

    let first = pages.first().ok_or(Why::NoValue)?;
    if pages.iter().map(|p| &p.found.value).chain(&parts).any(|value| !same(value, &first.found.value)) {
        return Err(Why::TwoValues);
    }
    if let Some(official) = pages.iter().find(|p| p.found.official) {
        return Ok(official.found.clone());
    }
    if pages.iter().any(|p| !one_owner(&p.owner, &first.owner)) { Ok(first.found.clone()) } else { Err(Why::NoValue) }
}

/// What the model says around a quote. The company cuts its sentence into pieces: "The rate is 15%, according to", and then the name of
/// a site that quotes its page.
struct Said<'a> {
    here: Text,
    whole: &'a Text,
}

/// `parts`: takes the values that the page gives for a part of the country.
fn page(said: &Said, cited: &str, result: &J, search: &Search, parts: &mut Vec<Value>) -> Result<Page, Rule> {
    let table = &*TABLE;
    let address = result["url"].as_str().and_then(Address::read).ok_or(Rule::NoPage)?;
    let cited = clean(cited).ok_or(Rule::Unsafe)?;
    let whole = clean(result["title"].as_str().ok_or(Rule::NoPage)?).ok_or(Rule::Unsafe)?;
    let own = without_page_names(&whole);
    if !harmless(&cited, &address) || !harmless(&own, &address) {
        return Err(Rule::Unsafe);
    }
    // Shown is what was checked. "Contact us" alone, with nothing behind it to turn to, is only the name of the page.
    let title = if own.is_empty() { whole } else { own };
    let about_title = Text::read(&title);
    if title.is_empty() || too_many_digits(&title, &about_title.facts) {
        return Err(Rule::Unsafe);
    }
    if search.subject == table.exchange && !result["page_age"].as_str().is_some_and(|age| fresh(age, search.today)) {
        return Err(Rule::Old);
    }
    let country = &table.countries[search.country];
    let official = country.sites.iter().any(|site| address.under(site));
    let at_home = official || country.ends.iter().any(|end| address.host.ends_with(end.as_str()));
    let read: Vec<(String, Text)> = sentences(&cited).into_iter().map(|sentence| (sentence.clone(), Text::read(&sentence))).collect();
    // "Sharjah has a week of its own. The weekend there is …": a place holds for the whole quote, wherever it stands. The heading, the
    // address and what the model says beside the quote may name it as well.
    let is_part = read.iter().map(|(_, text)| text).chain([&about_title, &said.here]).any(|text| text.is_elsewhere(search.country))
        || address.is_of_a_part()
        || country.part_sites.iter().any(|site| address.under(site));
    let about = About { title: about_title, at_home, is_part, search };

    let mut found: Vec<(Value, Bound, String)> = Vec::new();
    let mut refused = Rule::NoNumber;
    for (at, (sentence, text)) in read.iter().enumerate() {
        // "Masfout" as a line of its own above "Weekend: Saturday and Sunday".
        let is_under_a_name = read[..at].iter().any(|(_, text)| text.words.len() <= LONGEST_HEADING && !about.is_plain(text));
        let beside = [at.checked_sub(1), Some(at + 1)].into_iter().flatten().filter_map(|at| read.get(at)).map(|(_, text)| text);
        match about.value(text, beside).and_then(|found| if is_under_a_name { Err(Rule::Words) } else { Ok(found) }) {
            Ok((value, _)) if !about.says(said, &value) => refused = refused.max(Rule::NotSaid),
            Ok((value, ..)) if found.iter().any(|(v, ..)| *v == value) => {}
            Ok((value, bound)) => found.push((value, bound, sentence.clone())),
            Err(rule) => {
                let values = values(text, search);
                if !values.is_empty() {
                    refused = refused.max(rule);
                }
                if rule == Rule::Part {
                    parts.extend(values);
                }
            }
        }
    }
    if refused == Rule::Joined {
        return Err(refused);
    }
    if found.len() > 1 {
        return Err(Rule::TwoValues);
    }
    let (value, bound, quote) = found.pop().ok_or(refused)?;
    if too_many_digits(&quote, &Text::read(&quote).facts) {
        return Err(Rule::Unsafe);
    }
    let subject = &table.subjects[search.subject];
    Ok(Page {
        owner: address.owner(),
        found: Found {
            subject: &subject.names,
            subject_id: &subject.id,
            country: &country.code,
            value,
            bound,
            quote_lang: guess_lang(&quote),
            quote: short(&quote, LONGEST_QUOTE).ok_or(Rule::TooLong)?,
            site: address.site().to_owned(),
            title: short(&title, LONGEST_TITLE).ok_or(Rule::TooLong)?,
            url: address.url(),
            official,
            day: search.today,
        },
    })
}

/// A text of a page, read once.
struct Text {
    chars: Vec<char>,
    words: Vec<Word>,
    hits: Vec<Hit<What>>,
    signs: Vec<Hit<Sign>>,
    facts: Vec<Fact>,
    /// It names a part of a country.
    is_part: bool,
}

impl Text {
    fn read(text: &str) -> Text {
        let words = words(text);
        Text {
            chars: text.chars().collect(),
            hits: TABLE.find(&words),
            signs: TABLE.signs.scan(&words),
            facts: key_facts::read(text, Some(guess_lang(text))),
            is_part: !TABLE.parts.scan(&words).is_empty(),
            words,
        }
    }

    fn has(&self, what: impl Fn(What) -> bool) -> bool {
        self.hits.iter().any(|h| what(h.what))
    }

    fn sign(&self, sign: Sign) -> bool {
        self.signs.iter().any(|h| h.what == sign)
    }

    /// Whether these words are a part of a date: "1 May" is no "may".
    fn in_date(&self, hit: &Hit<Sign>) -> bool {
        let (start, end) = (self.words[hit.from].start as i64, self.words[hit.to - 1].end as i64);
        self.facts.iter().any(|f| matches!(f.kind.as_str(), "date" | "month") && f.start <= start && end <= f.end)
    }

    /// Whether it speaks of this year: it names it, or no year at all, or one with "since" before it.
    fn is_of(&self, year: i32) -> bool {
        let has_since = |start: i64| self.words.iter().rev().find(|word| word.end as i64 <= start).is_some_and(|word| TABLE.since.iter().any(|since| word.is(since)));
        let dates = self.facts.iter().filter(|fact| matches!(fact.kind.as_str(), "date" | "month")).filter_map(|fact| Some((fact.start, fact.unit.as_deref()?.parse::<i32>().ok()?)));
        let words = self.words.iter().filter_map(|word| Some((word.start as i64, word.forms[0].parse::<i32>().ok()?)));
        let named: Vec<(i64, i32)> = dates.chain(words).filter(|(_, year)| (1990..=2035).contains(year)).collect();
        // In "since 1 July 2020" the word stands before the whole date.
        let is_since = |start: i64| has_since(start) || self.facts.iter().any(|fact| fact.start <= start && start < fact.end && has_since(fact.start));
        named.is_empty() || named.iter().any(|(start, named)| *named == year || is_since(*start))
    }

    fn year(&self, year: i32) -> bool {
        let year = year.to_string();
        self.words.iter().any(|w| w.forms[0] == year) || self.facts.iter().any(|f| f.kind == "date" && f.unit.as_deref() == Some(&year))
    }
}

/// What was asked, and what the page's title and address already say.
struct About<'a> {
    title: Text,
    at_home: bool,
    /// The title or the site speaks for a part of the country.
    is_part: bool,
    search: &'a Search,
}

impl About<'_> {
    /// The one value of the sentence, when the sentence answers the question.
    /// `beside`: the sentences next to it.
    fn value<'t>(&self, text: &Text, beside: impl Iterator<Item = &'t Text>) -> Result<(Value, Bound), Rule> {
        let table = &*TABLE;
        let kind = self.search.kind();
        self.right_subject(text).ok_or(Rule::Subject)?;
        self.right_country(text).ok_or(Rule::Country)?;
        // A currency has one rate, wherever the page stands.
        if self.is_part && self.search.subject != table.exchange {
            return Err(Rule::Part);
        }

        // An exemption, the past, a plan: another case, whatever the number is.
        let another = |text: &Text| {
            text.signs.iter().any(|h| match h.what {
                Sign::AnotherCase => !text.in_date(h),
                Sign::AnotherCaseNotForTime => kind != Kind::Time && !text.is_between_weekdays(h),
                _ => false,
            })
        };
        if another(text) || another(&self.title) {
            return Err(Rule::AnotherCase);
        }
        // "Not more than 90 days" says a bound; any other "not" can turn the sentence round.
        let bound = match (text.sign(Sign::AtLeast), text.sign(Sign::AtMost)) {
            (false, false) => Bound::Exact,
            (true, false) => Bound::AtLeast,
            (false, true) => Bound::AtMost,
            (true, true) => return Err(Rule::Bounds),
        };
        let in_bound = |f: &Fact| {
            text.signs.iter().filter(|h| matches!(h.what, Sign::AtLeast | Sign::AtMost)).any(|h| {
                text.words[h.from].start as i64 <= f.start && f.end <= text.words[h.to - 1].end as i64
            })
        };
        if text.facts.iter().any(|f| f.kind == "not" && !in_bound(f)) {
            return Err(Rule::Not);
        }

        let mut values = values(text, self.search);
        values.dedup();
        let [value] = <[Value; 1]>::try_from(values).map_err(|values| if values.is_empty() { Rule::NoNumber } else { Rule::TwoValues })?;
        // "Annual leave: 20 or 30 days" above "30 days". A title with two rates tells how the rate has changed.
        if kind != Kind::Percent && self::values(&self.title, self.search).iter().any(|other| !same(other, &value)) {
            return Err(Rule::TwoValues);
        }
        let year = self.search.year;
        if text.is_joined(kind, year) || self.title.is_joined(kind, year) {
            return Err(Rule::Joined);
        }
        // No word between two numbers is trusted to say that they are one: any other number or day here is a doubt.
        if text.has_another(kind, year) || beside.into_iter().any(|text| text.has_one_beside(kind, year)) || self.title.names_a_day(kind) {
            return Err(if kind == Kind::Date { Rule::Joined } else { Rule::Beside });
        }
        // "30 days of leave with five years of service" is a condition, and not every employee has it.
        let units = &table.subjects[self.search.subject].units;
        let is_condition = |fact: &Fact| fact.kind == "duration" && !fact.unit.as_ref().is_some_and(|unit| units.contains(unit));
        if kind == Kind::Duration && !units.iter().any(|unit| unit == "hour") && text.facts.iter().any(is_condition) {
            return Err(Rule::Beside);
        }
        // "In 2019 the rate is 5%" is no rate of today. "Since 2020 it is 15%" is one.
        if kind != Kind::Date && !text.is_of(self.search.year) {
            return Err(Rule::Year);
        }
        if !self.is_plain(text) {
            return Err(Rule::Words);
        }
        // A page that names one day or three speaks of a part of the people, or of a part of the country.
        if matches!(&value, Value::Weekdays(days) if days.len() != 2) {
            return Err(Rule::TwoValues);
        }
        if let Value::Date { year, month, day } = &value {
            // "Wednesday to 3 December", and the third is a Thursday.
            let is_of_the_day = |fact: &Fact| Date::new(year.unwrap_or(self.search.year), *month, *day).is_some_and(|date| fact.value.as_str() == Some(WEEK[date.day_of_week()]));
            if text.facts.iter().any(|fact| fact.kind == "weekday" && !is_of_the_day(fact)) {
                return Err(Rule::Joined);
            }
            let holiday = &table.holidays[self.search.holiday.ok_or(Rule::Subject)?];
            let named = text.year(self.search.year) || self.title.year(self.search.year);
            if year.is_some_and(|y| y != self.search.year) || (year.is_none() && holiday.moves && !named) {
                return Err(Rule::Year);
            }
        }
        Ok((value, bound))
    }

    /// The sentence names the subject, or it names none and the title names only this one.
    /// Whether every word is about what was asked, a day or a number, or one of the plain words of the table. No list knows all words
    /// that turn a value round, or all places, so a word that is not known here is a doubt.
    fn is_plain(&self, text: &Text) -> bool {
        let (table, search) = (&*TABLE, self.search);
        let ours = |what: What| match what {
            What::Subject { is, .. } => is == search.subject,
            What::Holiday(day) => Some(day) == search.holiday,
            What::Office(office) => Some(office) == search.office,
            What::Country(country) => country == search.country,
            What::Currency(_) | What::SharedCurrency(_) => true,
            _ => false,
        };
        let mut is_known = vec![false; text.words.len()];
        let bounds = text.signs.iter().filter(|hit| matches!(hit.what, Sign::AtLeast | Sign::AtMost)).map(|hit| hit.from..hit.to);
        let hits = text.hits.iter().filter(|hit| ours(hit.what)).map(|hit| hit.from..hit.to);
        for range in table.plain.scan(&text.words).iter().map(|hit| hit.from..hit.to).chain(bounds).chain(hits) {
            is_known[range].fill(true);
        }
        let is_fact = |at: usize| text.words.get(at).is_some_and(|word| text.facts.iter().any(|fact| fact.start < word.end as i64 && (word.start as i64) < fact.end));
        let is_join = |at: usize| table.joins.iter().chain(&table.since).any(|join| text.words[at].is(join)) && is_fact(at + 1);
        // What stands between two days or two hours is judged where they are read.
        if matches!(search.kind(), Kind::Weekday | Kind::Time) {
            let of_kind = || text.facts.iter().filter(|fact| fact.kind == search.kind().word());
            let (from, to) = (of_kind().map(|fact| fact.start).min().unwrap_or(0), of_kind().map(|fact| fact.end).max().unwrap_or(0));
            for (word, is_known) in text.words.iter().zip(&mut is_known) {
                *is_known |= from <= word.start as i64 && word.end as i64 <= to;
            }
        }
        (0..text.words.len()).all(|at| is_known[at] || is_fact(at) || is_join(at))
    }

    fn right_subject(&self, text: &Text) -> Option<()> {
        let table = &*TABLE;
        let search = self.search;
        let ours = |what: What| match what {
            What::Subject { is, .. } => is == search.subject,
            What::Holiday(day) => Some(day) == search.holiday,
            What::Office(office) => Some(office) == search.office,
            _ => false,
        };
        let other = |what: What| match what {
            What::Subject { is, sure } => sure && is != search.subject,
            What::Holiday(day) => search.holiday.is_some_and(|ours| ours != day),
            What::Office(office) => search.office.is_some_and(|ours| ours != office),
            _ => false,
        };
        if text.has(other) {
            return None;
        }
        if search.subject == table.exchange {
            // Both currencies and no third one, in the sentence itself.
            let (from, to) = search.currencies?;
            let is = |what: What, currency: usize| match what {
                What::Currency(n) => n == currency,
                What::SharedCurrency(n) => table.shared[n] == table.currencies[currency].unit,
                _ => false,
            };
            let third = |w: What| matches!(w, What::Currency(_) | What::SharedCurrency(_)) && !is(w, from) && !is(w, to);
            return (text.has(|w| is(w, from)) && text.has(|w| is(w, to)) && !text.has(third)).then_some(());
        }
        // Weekdays and hours stand in many sentences: there the title is not enough. An office is found by its name.
        let named = match self.search.kind() {
            Kind::Weekday => text.has(ours),
            Kind::Time => text.has(ours) || self.title.has(ours),
            _ => text.has(ours) || (self.title.has(ours) && !self.title.has(other)),
        };
        named.then_some(())
    }

    /// The country that was asked is named, or the page is one of its own; and no other country is.
    fn right_country(&self, text: &Text) -> Option<()> {
        if self.search.subject == TABLE.exchange {
            return Some(());
        }
        let ours = |what: What| what == What::Country(self.search.country);
        let other = |what: What| what == What::OtherCountry || (matches!(what, What::Country(_)) && !ours(what));
        if text.has(other) || self.title.has(other) {
            return None;
        }
        (self.at_home || text.has(ours) || self.title.has(ours)).then_some(())
    }

    /// The model says this value too: beside the quote, or in its whole answer when that has this value and no other. A quote can be
    /// cut in the middle of a number ("5%" of "15%").
    fn says(&self, said: &Said, value: &Value) -> bool {
        let is_it = |said: &Value| same(said, value);
        // "2 and 3 December" reads as the third, and the model has said two.
        if [&said.here, said.whole].iter().any(|text| text.is_joined(self.search.kind(), self.search.year)) {
            return false;
        }
        let whole = || values(said.whole, self.search);
        values(&said.here, self.search).iter().any(is_it) || (!whole().is_empty() && whole().iter().all(is_it))
    }
}

/// Whether two values are one. The days of a weekend have no order, and "14 August" is "14 August 2026".
fn same(one: &Value, other: &Value) -> bool {
    match (one, other) {
        (Value::Weekdays(one), Value::Weekdays(other)) => one.len() == other.len() && one.iter().all(|day| other.contains(day)),
        (Value::Date { year, month, day }, Value::Date { year: other_year, month: other_month, day: other_day }) => {
            (month, day) == (other_month, other_day) && year.zip(*other_year).is_none_or(|(year, other)| year == other)
        }
        _ => one == other,
    }
}

/// What stands between two numbers or two days.
#[derive(Clone, Copy, PartialEq, Eq)]
enum Between {
    /// "Friday and Saturday", "5 or 15%", "2 & 3 December".
    And,
    /// "Sunday to Thursday", "2-3 December".
    To,
    Other,
}

/// `next`: the letters that come after it. In Arabic "and" is written as a part of the next word.
fn between(signs: &str, next: Option<char>) -> Between {
    let signs = signs.replace('*', "").to_lowercase();
    let mut words: Vec<&str> = signs.split_whitespace().collect();
    words.retain(|word| !matches!(*word, "the" | "on" | "from" | "من" | "ال"));
    match words[..] {
        [] if next == Some('و') && !signs.is_empty() => Between::And,
        ["and" | "or" | "&" | "/" | "," | "،" | "و" | "أو" | "او" | "اور" | "یا" | "and/or"] | ["," | "،", "and" | "or" | "و" | "اور"] => Between::And,
        ["to" | "till" | "until" | "through" | "thru" | "-" | "\u{2010}" | "\u{2011}" | "\u{2012}" | "\u{2013}" | "\u{2014}" | "إلى" | "الى" | "حتى" | "سے" | "تا"] => Between::To,
        _ => Between::Other,
    }
}

impl Text {
    /// The letters between two places of the text, and the first one behind them.
    fn between(&self, from: i64, to: i64) -> Between {
        let place = |at: i64| usize::try_from(at).unwrap_or(0).min(self.chars.len());
        let (from, to) = (place(from), place(to));
        if from > to { Between::Other } else { between(&self.chars[from..to].iter().collect::<String>(), self.chars.get(to).copied()) }
    }

    /// "Sunday until Thursday" is the week, and not a change that ends on a day.
    fn is_between_weekdays(&self, hit: &Hit<Sign>) -> bool {
        let days: Vec<&Fact> = self.facts.iter().filter(|fact| fact.kind == "weekday").collect();
        let Some(word) = self.words.get(hit.from) else { return false };
        let at = word.start as i64;
        days.windows(2).any(|two| two[0].end <= at && at < two[1].start && self.between(two[0].end, two[1].start) == Between::To)
    }

    /// The numbers without a unit of their own, "2nd" without a month, and digits that the reader makes nothing of: (from, to, value).
    /// A year is none; beside an amount only one near the asked year is, because "1500 or 2000 riyals" are two amounts. "8 hours a day or 48 hours a week" are two values, and `values` has seen both.
    fn bare(&self, kind: Kind, asked: i32) -> Vec<(i64, i64, Option<f64>)> {
        let is_year = |value: f64| match kind {
            Kind::Amount => (value - f64::from(asked)).abs() <= 3.0,
            _ => (1990.0..=2035.0).contains(&value) || (1400.0..=1500.0).contains(&value),
        };
        let mut bare: Vec<(i64, i64, Option<f64>)> = Vec::new();
        for fact in &self.facts {
            let value = fact.value.num().or_else(|| fact.value.as_str()?.parse().ok());
            let is_bare = fact.kind == "number" || (fact.kind == "date" && fact.value.as_str().is_some_and(|date| !date.contains('-')));
            if is_bare && !value.is_some_and(is_year) {
                bare.push((fact.start, fact.end, value));
            }
        }
        let is_free = |at: usize| text::digit_value(self.chars[at]).is_some() && !self.facts.iter().any(|fact| fact.start <= at as i64 && (at as i64) < fact.end);
        let mut at = 0;
        while at < self.chars.len() {
            let end = (at..self.chars.len()).find(|n| !is_free(*n)).unwrap_or(self.chars.len());
            if end > at {
                let value = digits_of(&self.chars[at..end]).iter().fold(0.0, |value, digit| value * 10.0 + f64::from(*digit));
                if !is_year(value) {
                    bare.push((at as i64, end as i64, Some(value)));
                }
            }
            at = end.max(at + 1);
        }
        bare.sort_by_key(|(start, ..)| *start);
        bare
    }

    /// Whether another number belongs to the one value of this kind: "2 and 3 December", "5-15%", "December 2 and 3".
    fn is_joined(&self, kind: Kind, asked: i32) -> bool {
        if matches!(kind, Kind::Weekday | Kind::Time) {
            return false;
        }
        let bare = self.bare(kind, asked);
        self.facts.iter().filter(|fact| fact.kind == kind.word()).any(|fact| {
            let before = bare.iter().rev().find(|(_, end, _)| *end <= fact.start).is_some_and(|(_, end, _)| self.between(*end, fact.start) != Between::Other);
            let after = bare.iter().find(|(start, ..)| *start >= fact.end).is_some_and(|(start, ..)| self.between(fact.end, *start) != Between::Other);
            fact.range.is_some() || before || after
        })
    }

    /// Whether anything else in this sentence could be a second value: any bare number but the value itself ("sixty (60) days"), a
    /// second day of the week, or a day of the month in words, where "the second and third" reads as the third.
    fn has_another(&self, kind: Kind, asked: i32) -> bool {
        let of_kind = || self.facts.iter().filter(|fact| fact.kind == kind.word());
        let days = self.facts.iter().filter(|fact| fact.kind == "weekday").count();
        let is_another = |number: &Option<f64>| number.is_none() || of_kind().all(|fact| fact.value.num() != *number);
        let has_number = self.bare(kind, asked).iter().any(|(_, _, number)| is_another(number));
        has_number
            || match kind {
                Kind::Weekday => days != 2,
                Kind::Date => days > 1 || self.has_ordinal() || of_kind().any(|fact| !fact.text.chars().any(|c| text::digit_value(c).is_some())),
                _ => false,
            }
    }

    /// The same for a sentence that stands beside the one with the value.
    fn has_one_beside(&self, kind: Kind, asked: i32) -> bool {
        !self.bare(kind, asked).is_empty() || self.names_a_day(kind)
    }

    /// Where a day is asked: whether it names a day of the week, or one of the month in a word alone.
    fn names_a_day(&self, kind: Kind) -> bool {
        matches!(kind, Kind::Weekday | Kind::Date) && self.facts.iter().any(|fact| fact.kind == "weekday") || (kind == Kind::Date && self.has_ordinal())
    }

    /// "The second" without its month is no fact. With a month behind it our reader says whether the word can be a day.
    fn has_ordinal(&self) -> bool {
        let lang = guess_lang(&self.chars.iter().collect::<String>());
        self.words.iter().any(|word| {
            let is_read = self.facts.iter().any(|fact| fact.start < word.end as i64 && (word.start as i64) < fact.end);
            let day = match lang {
                "ar" => format!("{} من ديسمبر", word.raw),
                "ur" => format!("{} دسمبر", word.raw),
                _ => format!("the {} of December", word.raw),
            };
            !is_read && key_facts::read(&day, Some(lang)).iter().any(|fact| fact.kind == "date")
        })
    }

    /// Whether it speaks of any place but the whole asked country: a city or a zone, "some", "northern", or whatever stands behind "in"
    /// and is not the country, a day, a month or a year. No list knows all places, so what is not known is another one.
    fn is_elsewhere(&self, country: usize) -> bool {
        let table = &*TABLE;
        if self.is_part || !table.vague.scan(&self.words).is_empty() {
            return true;
        }
        let is_one_of = |at: usize, list: &[String]| self.words[at].forms.iter().any(|form| list.contains(form));
        let is_known = |at: usize| {
            let (start, end) = (self.words[at].start as i64, self.words[at].end as i64);
            let is_country = self.hits.iter().any(|hit| hit.what == What::Country(country) && hit.from <= at && at < hit.to);
            is_country || self.facts.iter().any(|fact| matches!(fact.kind.as_str(), "date" | "month" | "number") && fact.start < end && start < fact.end)
        };
        (0..self.words.len()).any(|at| {
            let behind = is_one_of(at, &table.before_a_place).then(|| (at + 1..self.words.len()).find(|n| !is_one_of(*n, &table.in_a_place_name)));
            let ahead = is_one_of(at, &table.after_a_place).then(|| (0..at).rev().find(|n| !is_one_of(*n, &table.in_a_place_name)));
            [behind, ahead].into_iter().flatten().flatten().any(|place| !is_known(place))
        })
    }
}

/// A line of so many words above another one is a heading.
const LONGEST_HEADING: usize = 4;
const WEEK: [&str; 7] = ["monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday"];

/// The days that are named beside each other, each group once: "Friday and Saturday". The days of "Sunday to Thursday" are left out:
/// those are the week, and nobody writes a weekend like that.
fn weekdays(text: &Text) -> Vec<Vec<String>> {
    let days: Vec<(&str, &Fact)> = text.facts.iter().filter(|f| f.kind == "weekday").filter_map(|f| Some((f.value.as_str()?, f))).collect();
    // From one day to the next one there is nothing between them: "Saturday-Sunday" are these two.
    let is_next = |one: &str, other: &str| WEEK.iter().position(|day| *day == one).is_some_and(|at| WEEK[(at + 1) % 7] == other);
    let link = |two: &[(&str, &Fact)]| match text.between(two[0].1.end, two[1].1.start) {
        Between::To if is_next(two[0].0, two[1].0) => Between::And,
        link => link,
    };
    let links: Vec<Between> = days.windows(2).map(link).collect();
    let in_range = |at: usize| links.get(at) == Some(&Between::To) || at.checked_sub(1).is_some_and(|before| links[before] == Between::To);
    let mut groups: Vec<Vec<String>> = Vec::new();
    let mut goes_on = false;
    for (at, (day, _)) in days.iter().enumerate() {
        if in_range(at) {
            goes_on = false;
            continue;
        }
        match groups.last_mut().filter(|_| goes_on) {
            Some(group) if !group.iter().any(|known| known == day) => group.push((*day).to_owned()),
            Some(_) => {}
            None => groups.push(vec![(*day).to_owned()]),
        }
        goes_on = links.get(at) == Some(&Between::And);
    }
    groups
}

/// Minutes since midnight: the reader counts 3 pm as 180 and "pm".
fn minutes(fact: &Fact) -> Option<u32> {
    let value = fact.value.num().filter(|v| (0.0..1440.0).contains(v))? as u32;
    Some(match fact.unit.as_deref() {
        Some("pm") if value < 720 => value + 720,
        Some("am") if value >= 720 => value - 720,
        _ => value,
    })
}

/// Every value of the asked kind in the text that can be one of this subject, each once.
fn values(text: &Text, search: &Search) -> Vec<Value> {
    let table = &*TABLE;
    let subject = &table.subjects[search.subject];
    let in_range = |v: f64| subject.range.0 <= v && v <= subject.range.1;
    let facts = |kind: &'static str| text.facts.iter().filter(move |f| f.kind == kind && !f.maybe);
    let mut out: Vec<Value> = match subject.kind {
        Kind::Percent => facts("percent").filter_map(|f| f.value.num()).filter(|v| in_range(*v)).map(Value::Percent).collect(),
        Kind::Amount => {
            let of = |f: &Fact, currency: usize| {
                let c = &table.currencies[currency];
                f.unit.as_deref().is_some_and(|unit| unit == c.code || unit == c.unit)
            };
            let amounts: Vec<&Fact> = facts("amount").collect();
            let to = match search.currencies {
                // "100 dollars are 375 riyals" is no rate of one dollar.
                Some((from, _)) if amounts.iter().any(|f| of(f, from) && f.value.num() != Some(1.0)) => return Vec::new(),
                Some((_, to)) => to,
                None => table.countries[search.country].currency,
            };
            let currency: &'static str = &table.currencies[to].code;
            let right = amounts.iter().filter(|f| of(f, to)).filter_map(|f| f.value.num()).filter(|v| in_range(*v));
            right.map(|value| Value::Amount { value, currency }).collect()
        }
        Kind::Duration => {
            let days = |unit: &str| match unit {
                "week" => 7.0,
                "month" => 30.0,
                _ => 1.0,
            };
            facts("duration")
                .filter_map(|f| Some((f.value.num()?, f.unit.clone()?)))
                .filter(|(value, unit)| subject.units.contains(unit) && in_range(value * days(unit)))
                .map(|(value, unit)| Value::Duration { value, unit })
                .collect()
        }
        Kind::Date => facts("date")
            .filter_map(|f| {
                let (day, month) = f.value.as_str()?.split_once('-')?;
                let year = f.unit.as_deref().map(str::parse::<i32>).transpose().ok()?;
                let date = Date::new(year.unwrap_or(2024), month.parse().ok()?, day.parse().ok()?)?;
                Some(Value::Date { year, month: date.month, day: date.day })
            })
            .collect(),
        Kind::Weekday => weekdays(text).into_iter().map(Value::Weekdays).collect(),
        Kind::Time => match facts("time").map(minutes).collect::<Option<Vec<u32>>>().as_deref() {
            Some(&[from, to]) if from < to => vec![Value::Hours { from, to }],
            _ => Vec::new(),
        },
    };
    let mut seen: Vec<Value> = Vec::new();
    out.retain(|v| !seen.iter().any(|known| same(known, v)) && { seen.push(v.clone()); true });
    out
}

/// The company says how old a page is, in words. A rate of another day is no rate of today; an age that cannot be read
/// is no age.
fn fresh(age: &str, today: Date) -> bool {
    let small = age.trim().to_lowercase();
    if ["minute ago", "minutes ago", "hour ago", "hours ago"].iter().any(|end| small.ends_with(end)) || small == "1 day ago" {
        return true;
    }
    let facts = key_facts::read(age, Some("en"));
    let mut dates = facts.iter().filter(|f| f.kind == "date");
    let (Some(date), None) = (dates.next(), dates.next()) else { return false };
    [today, today.before()].iter().any(|day| {
        date.value.as_str() == Some(&format!("{}-{}", day.day, day.month)) && date.unit.as_deref() == Some(&day.year.to_string())
    })
}

/// A page's text as it may be shown; None when it holds any sign that is not in the list of [`shown`]: one that nobody
/// sees, that turns the direction of the writing, or that only looks like a letter, a digit or a dot of ours.
fn clean(page: &str) -> Option<String> {
    // The company marks the words it found with two stars. They are not of the page.
    let chars: Vec<char> = page.replace("**", "").chars().collect();
    let arabic = |n: Option<usize>| n.and_then(|n| chars.get(n)).is_some_and(|c| *c >= '\u{600}' && c.is_alphabetic());
    let mut out = String::with_capacity(page.len());
    for (n, &c) in chars.iter().enumerate() {
        match c {
            '\n' | '\r' => out.push('\n'),
            '\t' | '\u{a0}' | '\u{2000}'..='\u{200a}' | '\u{2028}' | '\u{2029}' | '\u{202f}' | '\u{205f}' | '\u{3000}' => out.push(' '),
            // Honest pages are full of these.
            '\u{ad}' | '\u{61c}' | '\u{200b}' | '\u{200e}' | '\u{200f}' | '\u{2060}' | '\u{feff}' => {}
            // Between two letters of an Urdu word they say how the letters join; anywhere else they only hide something.
            NOT_JOINED | JOINED if arabic(n.checked_sub(1)) && arabic(Some(n + 1)) => out.push(c),
            NOT_JOINED | JOINED => {}
            // A vowel sign or a long stroke belongs to an Arabic letter. Beside anything else it only cuts a number or a name in two.
            c if mark(c) && !out.chars().next_back().is_some_and(|before| before >= '\u{600}' && (before.is_alphabetic() || mark(before))) => return None,
            c if shown(c) => out.push(c),
            _ => return None,
        }
    }
    Some(out.trim().to_owned())
}

/// The signs a page's text may have: Latin and Arabic writing, their digits, and the usual signs between them. Not "½" or
/// "²": beside a number they change it, and our reader of numbers does not see them.
fn shown(c: char) -> bool {
    match c {
        ' '..='~' | '\u{660}'..='\u{669}' | '\u{6f0}'..='\u{6f9}' => true,
        c if c.is_numeric() => false,
        '\u{600}'..='\u{605}' | '\u{6dd}' | '\u{8e2}' => false,
        '\u{a1}'..='\u{17f}' | '\u{606}'..='\u{6ff}' | '\u{750}'..='\u{77f}' | '\u{8a0}'..='\u{8ff}' => true,
        '\u{fb50}'..='\u{fdcf}' | '\u{fdf0}'..='\u{fdff}' | '\u{fe70}'..='\u{fefc}' => true,
        // Dashes, quotes, points, the signs of currencies.
        '\u{2010}'..='\u{2015}' | '\u{2018}'..='\u{2022}' | '\u{2026}' | '\u{2032}' | '\u{2033}' | '\u{2039}' | '\u{203a}' => true,
        '\u{20a0}'..='\u{20cf}' | '\u{2116}' | '\u{2122}' | '\u{2212}' | '\u{25a0}'..='\u{25cf}' => true,
        _ => false,
    }
}

fn mark(c: char) -> bool {
    text::is_mark(c) || matches!(c, '\u{8ca}'..='\u{8ff}')
}

const NOT_JOINED: char = '\u{200c}';
const JOINED: char = '\u{200d}';

/// What stands between the parts of a title.
const NAME_SIGNS: [&str; 5] = [" | ", " - ", " – ", " — ", " • "];

/// A title without the parts that only name the page ("Contact us | FBR"), and without a sign left at its edge. Beside
/// anything else such a name reads as an order: "Contact us - VAT desk 19993". Everything else stays letter for letter, so
/// nothing that hides in it is lost on the way to [`harmless`]. Empty when the title is only the name of the page.
fn without_page_names(title: &str) -> String {
    let (mut left, mut rest, mut is_cut) = (String::new(), title, false);
    loop {
        let next = NAME_SIGNS.iter().filter_map(|sign| rest.find(sign).map(|at| (at, at + sign.len()))).min();
        let (part, end) = next.unwrap_or((rest.len(), rest.len()));
        if TABLE.page_names.contains(&rest[..part].trim().to_lowercase()) {
            is_cut = true;
        } else {
            left.push_str(&rest[..end]);
        }
        if next.is_none() {
            break;
        }
        rest = &rest[end..];
    }
    if is_cut { left.trim_matches(|c: char| c.is_whitespace() || "|-–—•".contains(c)).to_owned() } else { left }
}

/// No link, address, phone number or order in it, whether a joiner between two letters counts as nothing or as a space.
fn harmless(page: &str, from: &Address) -> bool {
    ["", " "].iter().all(|with| plain(&page.replace([NOT_JOINED, JOINED], with), from))
}

fn plain(page: &str, from: &Address) -> bool {
    let small = page.to_lowercase();
    if ["://", "www.", "http", "@", "mailto", "tel:", "\\"].iter().any(|sign| small.contains(sign)) {
        return false;
    }
    let text = Text::read(page);
    if names_a_site(page, from) || has_number_to_call(page, &text.facts) {
        return false;
    }

    let begins = |n: usize| {
        n == 0
            || text.words[n].gap.contains(['.', '!', '?', '؟', '۔', ':', ';', '؛', ',', '،', '-', '–', '—', '|', '•', '\n', '"', '“', '«', '(', '>'])
            || text.signs.iter().any(|h| h.what == Sign::Please && h.to == n)
    };
    let ends = |n: usize| n == text.words.len() || text.words[n].gap.chars().any(|c| !c.is_whitespace());
    !text.signs.iter().any(|h| match h.what {
        Sign::Never => true,
        Sign::Order => begins(h.from),
        Sign::OrderLast => ends(h.to),
        _ => false,
    })
}

/// What may stand between two words without a space. A Latin word, any other sign and a Latin word can be taken for an address.
const BETWEEN: &str = " \n-'\u{2018}\u{2019}/&+,:;()\"\u{201c}\u{201d}\u{2013}\u{2014}\u{2026}_|!?%=*#$€£";

/// "t.me/pay", "zatca-refund.com": a letter or a digit, a dot and two letters, without a space. The page's own site may
/// be named, but not a place on it.
fn names_a_site(page: &str, from: &Address) -> bool {
    let chars: Vec<char> = page.chars().collect();
    let part = |c: &char| c.is_alphanumeric() || mark(*c) || matches!(c, '-' | '.');
    let dot = |n: usize| {
        if chars[n] != '.' || !(chars[n - 1].is_alphanumeric() || mark(chars[n - 1])) || !chars[n + 1..n + 3].iter().all(|c| c.is_alphabetic()) {
            return false;
        }
        let start = n - chars[..n].iter().rev().take_while(|c| part(c)).count();
        let end = n + chars[n..].iter().take_while(|c| part(c)).count();
        let name = chars[start..end].iter().collect::<String>().to_lowercase();
        !from.under(name.trim_matches('.')) || chars.get(end) == Some(&'/')
    };
    (1..chars.len().saturating_sub(2)).any(dot) || has_a_sign_like_a_dot(&chars)
}

/// "refund•com": signs that are not in [`BETWEEN`] stand between two Latin words. The digits of the Arabic writing are such
/// signs too: its zero is a dot.
fn has_a_sign_like_a_dot(chars: &[char]) -> bool {
    let word = |c: &char| c.is_alphanumeric() && *c < '\u{180}';
    let mut n = 1;
    while n < chars.len() {
        let signs = chars[n..].iter().take_while(|c| !word(c)).count();
        let (between, after) = (&chars[n..n + signs], chars.get(n + signs..n + signs + 2));
        let strange = !between.iter().any(|c| BETWEEN.contains(*c)) && !between.iter().all(|c| *c == '.');
        if strange && word(&chars[n - 1]) && after.is_some_and(|after| after.iter().all(|c| word(c) && c.is_alphabetic())) {
            return true;
        }
        n += signs + 1;
    }
    false
}

/// A digit that belongs to something that is surely no phone number.
#[derive(Clone, Copy)]
enum Known {
    /// A date, a time, a year that stands alone.
    When,
    /// A percent, a rate ("278.45") or an amount, by its place among the facts.
    Number(usize),
}

/// For each sign of a text what is known of it. `amounts`: also an amount of at most seven digits.
fn known_digits(page: &str, facts: &[Fact], amounts: bool) -> Vec<Option<Known>> {
    let chars: Vec<char> = page.chars().collect();
    let is_digit = |c: &char| text::digit_value(*c).is_some();
    let mut known = vec![None; chars.len()];
    for (n, fact) in facts.iter().enumerate() {
        let end = (fact.end.max(0) as usize).min(chars.len());
        let place = (fact.start.max(0) as usize).min(end)..end;
        let count = chars[place.clone()].iter().filter(|c| is_digit(c)).count();
        let number = &chars[place.clone()];
        let what = match fact.kind.as_str() {
            "date" if count <= 8 => Known::When,
            "time" if count <= 4 => Known::When,
            // Above a hundred it is hardly a rate: "966%" may be the first part of a number.
            "percent" if count <= 5 && (decimal(number, 0, 2, 3) || digits_of(number) == [1, 0, 0]) => Known::Number(n),
            "amount" if (amounts && count <= 7) || decimal(number, 1, 4, 3) || decimal(number, 1, 3, 4) => Known::Number(n),
            _ => continue,
        };
        known[place].fill(Some(what));
    }
    // The groups of digits between two words or commas; a year alone in one is a year. "2020 2021" can be called.
    let mut start = 0;
    while start < chars.len() {
        let ends = |n: &usize| matches!(chars[*n], ',' | '،' | '\n') || chars[*n..].iter().take(2).filter(|c| c.is_alphabetic() && !mark(**c)).count() == 2;
        let end = (start + 1..chars.len()).find(ends).unwrap_or(chars.len());
        let digits: Vec<usize> = (start..end).filter(|n| is_digit(&chars[*n])).collect();
        let year = digits.iter().filter_map(|n| text::digit_value(chars[*n])).fold(0, |year, digit| (year * 10 + digit).min(9_999));
        if digits.len() == 4 && digits[3] - digits[0] == 3 && (1990..=2035).contains(&year) {
            digits.iter().for_each(|n| known[*n] = Some(Known::When));
        }
        start = end;
    }
    known
}

fn digits_of(signs: &[char]) -> Vec<u32> {
    signs.iter().filter_map(|c| text::digit_value(*c)).collect()
}

/// The one number in these signs has at most `before` digits, and `least` to `behind` digits behind its point. It does not
/// begin like a phone number ("055.1234").
fn decimal(signs: &[char], least: usize, before: usize, behind: usize) -> bool {
    let number: Vec<char> = signs.iter().copied().filter(|c| text::digit_value(*c).is_some() || matches!(c, '.' | '٫' | ',')).collect();
    let mut parts = number.split(|c| matches!(c, '.' | '٫')).filter(|part| !part.is_empty());
    let whole = parts.next().unwrap_or_default();
    let rest = parts.next().unwrap_or_default();
    let starts_with_zero = whole.len() > 1 && text::digit_value(whole[0]) == Some(0);
    !starts_with_zero && whole.len() <= before && (least..=behind).contains(&rest.len()) && !number.contains(&',') && parts.next().is_none()
}

/// The digits since the last word.
#[derive(Default)]
struct Run {
    all: usize,
    /// Of nothing that is known.
    free: usize,
    /// Of percents, rates and amounts, the first of them, and whether there is a second one.
    numbers: usize,
    first: Option<usize>,
    more: bool,
}

/// Seven digits or more without a word between them. What is surely something else does not count, but only when there is
/// nothing more beside it: "050 123 4567 riyals" is a phone number with a word behind it, and "966% 551% 234% 567%" is
/// one in four parts.
fn has_number_to_call(page: &str, facts: &[Fact]) -> bool {
    let (mut run, mut letters) = (Run::default(), 0);
    for (c, known) in page.chars().zip(known_digits(page, facts, true)) {
        // A mark, a long stroke or one letter alone is no word.
        letters = if c.is_alphabetic() && !mark(c) { letters + 1 } else { 0 };
        if letters == 2 {
            run = Run::default();
        }
        if text::digit_value(c).is_none() {
            continue;
        }
        run.all += 1;
        match known {
            Some(Known::When) => {}
            Some(Known::Number(n)) => {
                run.numbers += 1;
                run.more |= *run.first.get_or_insert(n) != n;
            }
            None => run.free += 1,
        }
        // Two numbers and years between them: "9%, 2001, 999%". "5% to 15%, 2020" has seven digits.
        if (run.all >= 7 && run.free > 0) || (run.more && (run.numbers >= 7 || run.all >= 9)) {
            return true;
        }
    }
    false
}

/// For what is shown: seven digits or more in the whole sentence or title, whatever stands between them.
fn too_many_digits(shown: &str, facts: &[Fact]) -> bool {
    let known = known_digits(shown, facts, false);
    shown.chars().zip(known).filter(|(c, known)| text::digit_value(*c).is_some() && known.is_none()).count() >= 7
}

/// None for a text that is too long to be one sentence or one title.
fn short(text: &str, most: usize) -> Option<String> {
    let line = text.split_whitespace().collect::<Vec<_>>().join(" ");
    (line.chars().count() <= most).then_some(line)
}

/// An ordinary web address: https, a name with a country or a common ending, no port, no user, no number as a host.
struct Address {
    host: String,
    path: String,
}

impl Address {
    fn read(url: &str) -> Option<Address> {
        let rest = url.strip_prefix("https://")?;
        if url.chars().any(|c| c.is_whitespace() || c.is_control() || c == '\\') {
            return None;
        }
        let end = rest.find(['/', '?', '#']).unwrap_or(rest.len());
        let host = rest[..end].to_ascii_lowercase();
        let labels: Vec<&str> = host.split('.').collect();
        let label = |l: &&str| {
            !l.is_empty() && l.len() <= 63 && !l.starts_with(['-']) && !l.starts_with("xn--")
                && l.bytes().all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || b == b'-')
        };
        let last = labels.last()?;
        let inside = ["local", "localhost", "internal", "intranet", "lan", "home", "corp", "test", "invalid", "example", "onion", "arpa"];
        if labels.len() < 2 || !labels.iter().all(label) || last.len() < 2 || !last.bytes().all(|b| b.is_ascii_lowercase()) || inside.contains(last) {
            return None;
        }
        let path = rest[end..].split(['?', '#']).next().unwrap_or_default();
        let plain = path.len() <= 300 && path.bytes().all(|b| b.is_ascii_alphanumeric() || b"/_.~%-".contains(&b));
        Some(Address { path: if plain { path.to_owned() } else { String::new() }, host })
    }

    fn under(&self, site: &str) -> bool {
        self.host == site || self.host.strip_suffix(site).is_some_and(|front| front.ends_with('.'))
    }

    /// The address holds the name of a city, a state or a zone: "sharjah.gov.ae", "visit-dubai.com", "/working-hours-in-dubai". Short
    /// names only as a whole.
    fn is_of_a_part(&self) -> bool {
        let is_part = |label: &str| TABLE.part_labels.iter().any(|part| if part.len() < 5 { label == part } else { label.contains(part.as_str()) });
        let folders = self.path.split('/').map(|folder| folder.to_ascii_lowercase().replace(['-', '_', '.'], ""));
        self.host.split(['.', '-']).any(is_part) || folders.into_iter().any(|folder| is_part(&folder))
    }

    fn site(&self) -> &str {
        self.host.strip_prefix("www.").unwrap_or(&self.host)
    }

    fn url(&self) -> String {
        format!("https://{}{}", self.host, self.path)
    }

    /// Who the site belongs to: "a.news.com" and "b.news.com" are one, "bbc.co.uk" and "money.co.uk" are two.
    fn owner(&self) -> String {
        let labels: Vec<&str> = self.site().split('.').collect();
        let from = |count: usize| labels[labels.len().saturating_sub(count)..].join(".");
        if FOR_EVERYBODY.contains(&from(2).as_str()) { from(3) } else { from(2) }
    }
}

/// The endings under which everybody gets a name, in the countries of the table. An ending that is not here makes two
/// owners look like one, never one like two.
const FOR_EVERYBODY: [&str; 38] = [
    "com.sa", "net.sa", "org.sa", "gov.sa", "edu.sa", "med.sa", "co.ae", "net.ae", "org.ae", "gov.ae", "ac.ae", "com.qa", "net.qa", "org.qa", "gov.qa", "edu.qa",
    "com.kw", "net.kw", "org.kw", "gov.kw", "edu.kw", "com.bh", "net.bh", "org.bh", "gov.bh", "edu.bh", "com.om", "co.om", "net.om", "org.om", "gov.om", "com.pk",
    "net.pk", "org.pk", "gov.pk", "edu.pk", "co.uk", "org.uk",
];

/// "tax.service.gov.uk" and "gov.uk" are one owner too.
fn one_owner(a: &str, b: &str) -> bool {
    let under = |a: &str, b: &str| a.strip_suffix(b).is_some_and(|front| front.is_empty() || front.ends_with('.'));
    under(a, b) || under(b, a)
}

/// Every page the model quotes in this answer: its site, and the rule that refused it, or `None` when it may be used. For whoever
/// counts with kept answers why there was none.
pub fn quoted(answer: &J, search: &Search) -> Vec<(String, Option<Rule>)> {
    let blocks = |kind: &'static str| answer["content"].as_array().into_iter().flatten().filter(move |b| b["type"] == kind);
    let results: Vec<&J> = blocks("web_search_tool_result").flat_map(|b| b["content"].as_array().into_iter().flatten()).collect();
    let whole = Text::read(&blocks("text").filter_map(|b| b["text"].as_str()).collect::<String>());
    let mut all = Vec::new();
    for block in blocks("text") {
        let said = Said { here: Text::read(block["text"].as_str().unwrap_or_default()), whole: &whole };
        for quoted in block["citations"].as_array().into_iter().flatten() {
            let site = quoted["url"].as_str().and_then(Address::read).map(|address| address.site().to_owned()).unwrap_or_default();
            let result = results.iter().find(|r| r["url"] == quoted["url"]).ok_or(Rule::NoPage);
            let read = result.and_then(|r| page(&said, quoted["cited_text"].as_str().ok_or(Rule::NoPage)?, r, search, &mut Vec::new()));
            all.push((site, read.err()));
        }
    }
    all
}
