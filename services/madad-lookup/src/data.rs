//! The table `data/public.json`: everything a web search of Madad can be about, and the words by which a question and a
//! page are read. It is the only place a search is written from.

use std::sync::LazyLock;

use serde_json::Value as J;

use crate::phrases::Book;

/// What kind of value answers a question.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Kind {
    Percent,
    Amount,
    Duration,
    Date,
    Weekday,
    Time,
}

impl Kind {
    pub fn word(self) -> &'static str {
        match self {
            Kind::Percent => "percent",
            Kind::Amount => "amount",
            Kind::Duration => "duration",
            Kind::Date => "date",
            Kind::Weekday => "weekday",
            Kind::Time => "time",
        }
    }

    const ALL: [Kind; 6] = [Kind::Percent, Kind::Amount, Kind::Duration, Kind::Date, Kind::Weekday, Kind::Time];
}

/// A name in the three languages of the app. The Arabic and Urdu ones wait for a native reader (`needs_native_check`).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Names {
    pub en: String,
    pub ar: String,
    pub ur: String,
}

#[derive(Debug)]
pub(crate) struct Subject {
    pub id: String,
    pub names: Names,
    pub kind: Kind,
    /// The search in English, with `{country}`, `{year}`, `{day}`, `{office}`, `{from}`, `{to}` and `{day_today}`.
    pub ask: String,
    /// A value outside is about something else. Durations count in days, `working_hours` in hours.
    pub range: (f64, f64),
    pub units: Vec<String>,
}

#[derive(Debug)]
pub(crate) struct Country {
    pub code: String,
    pub name: String,
    pub currency: usize,
    /// The ending of the country's web addresses.
    pub ends: Vec<String>,
    /// Official sites, each opened and read on the day the table names.
    pub sites: Vec<String>,
    /// Those of them that speak for a part of the country only: the tax office of a province.
    pub part_sites: Vec<String>,
}

#[derive(Debug)]
pub(crate) struct Currency {
    pub code: String,
    pub name: String,
    /// The word it shares with others: riyal, dinar, dollar.
    pub unit: String,
}

#[derive(Debug)]
pub(crate) struct Holiday {
    pub name: String,
    /// Another date every year.
    pub moves: bool,
}

/// What a phrase of a question or of a page is about. The numbers are places in the table's lists.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum What {
    /// `sure`: false for a word that names the subject in a question only ("customs" is also a part of an authority's name).
    Subject { is: usize, sure: bool },
    Kind(Kind),
    Country(usize),
    OtherCountry,
    Currency(usize),
    /// "riyal": the Saudi, the Qatari or the Omani one.
    SharedCurrency(usize),
    Holiday(usize),
    Office(usize),
    ThisDeal,
    ThisYear,
    NextYear,
    OtherDay,
    Asks,
    Filler,
}

/// What a phrase does to a sentence of a page.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum Sign {
    AtLeast,
    AtMost,
    /// The value is about another case: an exemption, the past, a plan.
    AnotherCase,
    /// The same, but in opening hours it only stands between two times ("until").
    AnotherCaseNotForTime,
    /// Never on our screen, wherever it stands: "WhatsApp", "account number", "tell the user".
    Never,
    /// An order when it begins a clause: "Pay …".
    Order,
    /// An order when it ends one, as in Urdu.
    OrderLast,
    Please,
}

#[derive(Debug)]
pub(crate) struct Table {
    pub subjects: Vec<Subject>,
    pub countries: Vec<Country>,
    pub currencies: Vec<Currency>,
    pub shared: Vec<String>,
    pub holidays: Vec<Holiday>,
    pub offices: Vec<String>,
    pub book: Book<What>,
    pub signs: Book<Sign>,
    /// Cities, states, provinces and zones, and the words for them. In a question a city stands for its country; on a page it is only
    /// itself.
    pub parts: Book<()>,
    /// The names among them in Latin letters, written together as in the name of a site: "rasalkhaimah".
    pub part_labels: Vec<String>,
    /// "Some", "northern": a part without its name.
    pub vague: Book<()>,
    /// Small words with a place behind them ("in"), or before them ("میں"), and what may stand between: "in the Kingdom of".
    pub before_a_place: Vec<String>,
    pub after_a_place: Vec<String>,
    pub in_a_place_name: Vec<String>,
    /// The only words that may stand in a quoted sentence beside the subject, the country, days and numbers.
    pub plain: Book<()>,
    /// "And", "or": plain only right before a day or a number.
    pub joins: Vec<String>,
    /// "Since": the only word that lets an older year stand beside a value of today.
    pub since: Vec<String>,
    /// What many sites call a page of theirs. As a whole part of a title it is a name and no order: "Contact us | FBR".
    pub page_names: Vec<String>,
    /// Names of countries in capitals that are other words in small letters: US.
    pub exact: Vec<(String, usize)>,
    pub links: Vec<String>,
    pub calls: Vec<String>,
    pub yes_no_first: Vec<String>,
    pub exchange: usize,
    pub holiday: usize,
    pub hours: usize,
}

/// The table is a part of this program and a test reads all of it, so a fault in it can never first show in a call.
pub(crate) static TABLE: LazyLock<Table> = LazyLock::new(|| {
    let table: J = serde_json::from_str(include_str!("../data/public.json")).expect("data/public.json is JSON");
    Table::read(&table).expect("data/public.json is complete")
});

fn string(v: &J, key: &str) -> Option<String> {
    v.get(key)?.as_str().map(str::to_owned)
}

fn strings(v: &J, key: &str) -> Option<Vec<String>> {
    v.get(key)?.as_array()?.iter().map(|x| x.as_str().map(str::to_owned)).collect()
}

/// Each word folded, as the words of a text are.
fn folded(v: &J, key: &str) -> Option<Vec<String>> {
    Some(strings(v, key)?.iter().filter_map(|w| crate::phrases::words(w).first().map(|w| w.forms[0].clone())).collect())
}

impl Table {
    fn read(v: &J) -> Option<Table> {
        let list = |key: &str| v.get(key)?.as_array();
        let mut book = Book::new();
        let mut signs = Book::new();

        let mut subjects = Vec::new();
        for (is, s) in list("subjects")?.iter().enumerate() {
            let only_asked = strings(s, "only_asked")?;
            for word in strings(s, "words")? {
                book.add(&word, What::Subject { is, sure: !only_asked.contains(&word) });
            }
            let names = s.get("names")?;
            let kind = string(s, "kind")?;
            subjects.push(Subject {
                id: string(s, "id")?,
                names: Names { en: string(names, "en")?, ar: string(names, "ar")?, ur: string(names, "ur")? },
                kind: *Kind::ALL.iter().find(|k| k.word() == kind)?,
                ask: string(s, "ask")?,
                range: (s.get("min").and_then(J::as_f64).unwrap_or(0.0), s.get("max").and_then(J::as_f64).unwrap_or(f64::MAX)),
                units: strings(s, "units").unwrap_or_default(),
            });
        }
        let subject = |id: &str| subjects.iter().position(|s| s.id == id);

        // "The dollar rate" names the subject and the currency in one.
        let exchange = subject("exchange_rate")?;
        let rate_of = strings(v, "rate_of")?;
        let rates = |book: &mut Book<What>, words: &[String], currency: What| {
            for phrase in words.iter().flat_map(|word| rate_of.iter().map(move |form| form.replace("{}", word))) {
                book.add(&phrase, currency);
                book.add(&phrase, What::Subject { is: exchange, sure: true });
            }
        };

        let mut currencies = Vec::new();
        for (n, c) in list("currencies")?.iter().enumerate() {
            let words = strings(c, "words")?;
            book.add_all(&words, What::Currency(n));
            rates(&mut book, &words, What::Currency(n));
            currencies.push(Currency { code: string(c, "code")?, name: string(c, "name")?, unit: string(c, "unit")? });
        }
        let mut shared = Vec::new();
        for (n, c) in list("shared_currencies")?.iter().enumerate() {
            let words = strings(c, "words")?;
            book.add_all(&words, What::SharedCurrency(n));
            rates(&mut book, &words, What::SharedCurrency(n));
            shared.push(string(c, "unit")?);
        }

        let mut parts = Book::new();
        parts.add_all(&strings(v, "parts")?, ());
        let mut part_labels = Vec::new();
        let places = v.get("vague_places")?;
        let mut vague = Book::new();
        vague.add_all(&strings(places, "some")?, ());
        let mut countries = Vec::new();
        let mut exact = Vec::new();
        for (n, c) in list("countries")?.iter().enumerate() {
            book.add_all(&strings(c, "words")?, What::Country(n));
            exact.extend(strings(c, "exact")?.into_iter().map(|word| (word, n)));
            let of_country = strings(c, "parts")?;
            parts.add_all(&of_country, ());
            part_labels.extend(of_country.iter().filter(|name| name.is_ascii()).map(|name| name.replace([' ', '-'], "")));
            let currency = string(c, "currency")?;
            let sites = c.get("sites")?.as_array()?;
            countries.push(Country {
                code: string(c, "code")?,
                name: string(c, "name")?,
                currency: currencies.iter().position(|x| x.code == currency)?,
                ends: strings(c, "ends")?,
                sites: sites.iter().map(|s| string(s, "host")).collect::<Option<_>>()?,
                part_sites: sites.iter().filter(|s| s["part"] == true).map(|s| string(s, "host")).collect::<Option<_>>()?,
            });
        }
        book.add_all(&strings(v, "other_countries")?, What::OtherCountry);

        let mut holidays = Vec::new();
        for (n, d) in list("days")?.iter().enumerate() {
            book.add_all(&strings(d, "words")?, What::Holiday(n));
            holidays.push(Holiday { name: string(d, "name")?, moves: d.get("moves")?.as_bool()? });
        }
        let mut offices = Vec::new();
        for (n, o) in list("offices")?.iter().enumerate() {
            book.add_all(&strings(o, "words")?, What::Office(n));
            offices.push(string(o, "name")?);
        }

        for kind in Kind::ALL {
            book.add_all(&strings(v.get("kinds")?, kind.word())?, What::Kind(kind));
        }
        let question = v.get("question")?;
        book.add_all(&strings(question, "what")?, What::Asks);
        book.add_all(&strings(v.get("years")?, "this")?, What::ThisYear);
        book.add_all(&strings(v.get("years")?, "next")?, What::NextYear);
        for (key, what) in [("this_deal", What::ThisDeal), ("other_day", What::OtherDay), ("filler", What::Filler)] {
            book.add_all(&strings(v, key)?, what);
        }

        let quote = v.get("quote")?;
        let mut plain = Book::new();
        plain.add_all(&strings(quote, "plain")?, ());
        for (key, sign) in [
            ("at_least", Sign::AtLeast),
            ("at_most", Sign::AtMost),
            ("another_case", Sign::AnotherCase),
            ("another_case_not_for_time", Sign::AnotherCaseNotForTime),
            ("never", Sign::Never),
            ("orders", Sign::Order),
            ("orders_last", Sign::OrderLast),
            ("please", Sign::Please),
        ] {
            signs.add_all(&strings(quote, key)?, sign);
        }

        Some(Table {
            exchange,
            holiday: subject("public_holiday")?,
            hours: subject("opening_hours")?,
            subjects,
            countries,
            currencies,
            shared,
            holidays,
            offices,
            book,
            signs,
            parts,
            part_labels,
            vague,
            before_a_place: folded(places, "before")?,
            after_a_place: folded(places, "after")?,
            in_a_place_name: folded(places, "belongs_to_a_name")?,
            plain,
            joins: folded(quote, "joins")?,
            since: folded(quote, "since")?,
            page_names: strings(quote, "page_names")?,
            exact,
            links: folded(question, "links")?,
            calls: folded(question, "calls")?,
            yes_no_first: folded(question, "yes_no_first")?,
        })
    }

    /// The hits of a text: the table's phrases, and the capitals that name a country (not in a text all in capitals).
    pub fn find(&self, words: &[crate::phrases::Word]) -> Vec<crate::phrases::Hit<What>> {
        let small = words.len() < 3 || words.iter().any(|w| w.raw.chars().any(|c| c.is_lowercase() || ('\u{0600}'..='\u{06ff}').contains(&c)));
        let country = |w: &crate::phrases::Word| {
            let raw = w.raw.strip_suffix("'s").or_else(|| w.raw.strip_suffix("’s")).unwrap_or(&w.raw);
            self.exact.iter().find(|(name, _)| small && name == raw).map(|(_, n)| *n)
        };
        let mut hits = self.book.scan(words);
        for (at, word) in words.iter().enumerate() {
            // "US dollar" is a currency and stays one: only a word that stands alone is looked at.
            let alone = hits.iter().all(|h| h.to <= at || h.from > at || h.to - h.from == 1);
            if let Some(n) = country(word).filter(|_| alone) {
                hits.retain(|h| h.from != at);
                hits.push(crate::phrases::Hit { what: What::Country(n), from: at, to: at + 1 });
            }
        }
        hits.sort_by_key(|h| h.from);
        hits
    }
}
