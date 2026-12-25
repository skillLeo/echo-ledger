//! What comes back in. A page can say anything, also things written for a machine to obey. So nothing of the model's
//! sentence is shown, and of a page only one sentence, after these checks:
//!
//! - The value is read by our own number reader from the words the page is quoted with, and the model's sentence must say
//!   the same value. A number that stands only in the model's sentence is not shown.
//! - The quote is about the subject, the country and the year that were asked, and not about an exemption, the past or a plan.
//! - The page stands among the search's results, on an ordinary https address.
//! - No link, address, phone number, order or hidden sign in the quote or the title; otherwise the page is not used at all.
//!   (The site's own name may stand there: "VAT rates - GOV.UK".)
//! - An official page is enough alone; of other pages two different sites must say the same. Two values: not sure.

use madad_core::key_facts::{self, Fact, guess_lang};
use madad_core::text;
use serde_json::Value as J;

use crate::data::{Kind, Names, Sign, TABLE, What};
use crate::phrases::{Hit, Word, sentences, words};
use crate::question::{Date, Search};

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

    let mut pages: Vec<Page> = Vec::new();
    for block in blocks.iter().filter(|b| b["type"] == "text") {
        let said = block["text"].as_str().unwrap_or_default();
        for quoted in block["citations"].as_array().into_iter().flatten() {
            // The address and the title come from the result, not from the citation.
            let result = results.iter().find(|r| quoted["type"] == "web_search_result_location" && r["url"].is_string() && r["url"] == quoted["url"]);
            if let Some(page) = result.and_then(|r| page(said, quoted["cited_text"].as_str()?, r, search)) {
                pages.push(page);
            }
        }
    }

    let first = pages.first().ok_or(Why::NoValue)?;
    if pages.iter().any(|p| p.found.value != first.found.value) {
        return Err(Why::TwoValues);
    }
    if let Some(official) = pages.iter().find(|p| p.found.official) {
        return Ok(official.found.clone());
    }
    if pages.iter().any(|p| !one_owner(&p.owner, &first.owner)) { Ok(first.found.clone()) } else { Err(Why::NoValue) }
}

fn page(said: &str, cited: &str, result: &J, search: &Search) -> Option<Page> {
    let table = &*TABLE;
    let address = Address::read(result["url"].as_str()?)?;
    let cited = clean(cited)?;
    let whole = clean(result["title"].as_str()?)?;
    let own = without_page_names(&whole);
    if !harmless(&cited, &address) || !harmless(&own, &address) {
        return None;
    }
    // Shown is what was checked. "Contact us" alone, with nothing behind it to turn to, is only the name of the page.
    let title = if own.is_empty() { whole } else { own };
    let about_title = Text::read(&title);
    if title.is_empty() || too_many_digits(&title, &about_title.facts) {
        return None;
    }
    if search.subject == table.exchange && !fresh(result["page_age"].as_str()?, search.today) {
        return None;
    }
    let country = &table.countries[search.country];
    let official = country.sites.iter().any(|site| address.under(site));
    let at_home = official || country.ends.iter().any(|end| address.host.ends_with(end.as_str()));
    let about = About { title: about_title, at_home, search };
    let said = Text::read(said);

    let mut found: Vec<(Value, Bound, String)> = Vec::new();
    for sentence in sentences(&cited) {
        let text = Text::read(&sentence);
        if let Some((value, bound)) = about.value(&text)
            && about.says(&said, &value)
            && !found.iter().any(|(v, ..)| *v == value)
        {
            found.push((value, bound, sentence));
        }
    }
    let [(value, bound, quote)] = <[_; 1]>::try_from(found).ok()?;
    if too_many_digits(&quote, &Text::read(&quote).facts) {
        return None;
    }
    let subject = &table.subjects[search.subject];
    Some(Page {
        owner: address.owner(),
        found: Found {
            subject: &subject.names,
            subject_id: &subject.id,
            country: &country.code,
            value,
            bound,
            quote_lang: guess_lang(&quote),
            quote: short(&quote, LONGEST_QUOTE)?,
            site: address.site().to_owned(),
            title: short(&title, LONGEST_TITLE)?,
            url: address.url(),
            official,
            day: search.today,
        },
    })
}

/// A text of a page, read once.
struct Text {
    words: Vec<Word>,
    hits: Vec<Hit<What>>,
    signs: Vec<Hit<Sign>>,
    facts: Vec<Fact>,
}

impl Text {
    fn read(text: &str) -> Text {
        let words = words(text);
        Text {
            hits: TABLE.find(&words),
            signs: TABLE.signs.scan(&words),
            facts: key_facts::read(text, Some(guess_lang(text))),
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

    fn year(&self, year: i32) -> bool {
        let year = year.to_string();
        self.words.iter().any(|w| w.forms[0] == year) || self.facts.iter().any(|f| f.kind == "date" && f.unit.as_deref() == Some(&year))
    }
}

/// What was asked, and what the page's title and address already say.
struct About<'a> {
    title: Text,
    at_home: bool,
    search: &'a Search,
}

impl About<'_> {
    /// The one value of the sentence, when the sentence answers the question.
    fn value(&self, text: &Text) -> Option<(Value, Bound)> {
        let table = &*TABLE;
        let kind = self.search.kind();
        self.right_subject(text)?;
        self.right_country(text)?;

        // An exemption, the past, a plan: another case, whatever the number is.
        let another = |text: &Text| {
            text.signs.iter().any(|h| match h.what {
                Sign::AnotherCase => !text.in_date(h),
                Sign::AnotherCaseNotForTime => kind != Kind::Time,
                _ => false,
            })
        };
        if another(text) || another(&self.title) {
            return None;
        }
        // "Not more than 90 days" says a bound; any other "not" can turn the sentence round.
        let bound = match (text.sign(Sign::AtLeast), text.sign(Sign::AtMost)) {
            (false, false) => Bound::Exact,
            (true, false) => Bound::AtLeast,
            (false, true) => Bound::AtMost,
            (true, true) => return None,
        };
        let in_bound = |f: &Fact| {
            text.signs.iter().filter(|h| matches!(h.what, Sign::AtLeast | Sign::AtMost)).any(|h| {
                text.words[h.from].start as i64 <= f.start && f.end <= text.words[h.to - 1].end as i64
            })
        };
        if text.facts.iter().any(|f| f.kind == "not" && !in_bound(f)) {
            return None;
        }

        let mut values = values(text, self.search);
        values.dedup();
        let [value] = <[Value; 1]>::try_from(values).ok()?;
        if let Value::Date { year, .. } = &value {
            let holiday = &table.holidays[self.search.holiday?];
            let named = text.year(self.search.year) || self.title.year(self.search.year);
            if year.is_some_and(|y| y != self.search.year) || (year.is_none() && holiday.moves && !named) {
                return None;
            }
        }
        Some((value, bound))
    }

    /// The sentence names the subject, or it names none and the title names only this one.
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

    /// The model's sentence says this value too. A quote can be cut in the middle of a number ("5%" of "15%").
    fn says(&self, said: &Text, value: &Value) -> bool {
        match value {
            Value::Weekdays(days) => {
                let mut said = weekdays(said);
                let mut days = days.clone();
                said.sort();
                days.sort();
                said == days
            }
            Value::Date { month, day, .. } => {
                values(said, self.search).iter().any(|v| matches!(v, Value::Date { month: m, day: d, .. } if m == month && d == day))
            }
            _ => values(said, self.search).contains(value),
        }
    }
}

fn weekdays(text: &Text) -> Vec<String> {
    let mut out: Vec<String> = Vec::new();
    for day in text.facts.iter().filter(|f| f.kind == "weekday").filter_map(|f| f.value.as_str()) {
        if !out.iter().any(|d| d == day) {
            out.push(day.to_owned());
        }
    }
    out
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
        Kind::Weekday => match weekdays(text) {
            days if (1..=3).contains(&days.len()) => vec![Value::Weekdays(days)],
            _ => Vec::new(),
        },
        Kind::Time => match facts("time").map(minutes).collect::<Option<Vec<u32>>>().as_deref() {
            Some(&[from, to]) if from < to => vec![Value::Hours { from, to }],
            _ => Vec::new(),
        },
    };
    let mut seen: Vec<Value> = Vec::new();
    out.retain(|v| !seen.contains(v) && { seen.push(v.clone()); true });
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
    let chars: Vec<char> = page.chars().collect();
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
