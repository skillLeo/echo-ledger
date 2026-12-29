//! The names list an engine gets, checked in one place for all engines.
//!
//! A price in a hint makes an engine hear the old price, and then no second engine can find the mistake. So a term that
//! holds a digit of any script, or in which the key-facts reader finds an amount, a percent, a number, a duration, a
//! time, a date or a code in any of its languages, is never sent. One number word from zero to ten is mostly a name
//! (Khalid Three, سبعة) and stays. The server has taken the numbers out before (`HintNumbers` in web/app/Stt); this is the
//! second lock, and both are held to the same terms, `hint_terms.json` of madad-core.
//!
//! A line of help ([`line`]: what the call is about, the open project) is a sentence and no name, so nothing stays in it
//! that a name may keep: no number at all, no month, no weekday, no "tomorrow", no percent. Such a line is not sent.

use std::fmt;

use madad_core::key_facts::{self, Fact, LANGS};
use madad_core::text::{digit_value, is_alpha, is_decimal, is_word_letter, tokens};
use madad_core::value::is_int;

/// Longer than this is no name.
const MAX_CHARS: usize = 50;
/// More words than this are a sentence.
const MAX_WORDS: usize = 5;
/// Characters at least one vendor refuses the whole request for.
const FORBIDDEN: &str = "<>{}[]\\";
/// The facts that must never stand in a hint.
const FACTS: [&str; 7] = ["amount", "percent", "number", "duration", "time", "date", "code"];
/// Up to here a number of one word stays.
const SMALL: f64 = 10.0;
/// The most characters of one line of help. With all names beside it, far under what every vendor takes.
pub const MAX_LINE_CHARS: usize = 200;
/// What is longer than this is a page and no line: nobody reads it for numbers, it is not sent.
const MAX_LINE_READ: usize = 10 * MAX_LINE_CHARS;
/// Everything the reader finds that says how much, how long or when. A line of help holds none of it.
const NEVER_IN_A_LINE: [&str; 13] =
    ["amount", "percent", "number", "duration", "time", "date", "code", "per", "month", "weekday", "day", "prayer", "event"];
/// Words the reader only knows beside a number, or not as one: a share, a part, a place in a row, a length of time, a day.
/// Whole words, folded to small letters.
const NEVER_WORDS: &[&str] = &[
    "percent", "percentage", "per cent", "half", "quarter", "double", "twice", "dozen", "first", "second", "third", "fourth", "fifth",
    "week", "weeks", "weekly", "month", "months", "monthly", "year", "years", "yearly", "daily", "today", "tonight",
    "tomorrow", "yesterday", "weekend", "fisad", "feesad", "fi sad", "aadha", "adha", "derh", "dedh", "dhai", "pehla", "pehli", "doosra",
    "dusra", "teesra", "kal", "parson", "aaj", "hafta", "hafte", "mahina", "mahine", "saal", "juma", "jumma",
    "بالمية", "بالمئة", "بالمائة", "نصف", "ربع", "الأول", "الأولى", "الاولى", "الثاني", "الثانية", "الثالث", "اليوم", "غدا", "غداً",
    "بكرة", "بكره", "أمس", "امس", "أسبوع", "اسبوع", "شهر", "سنة",
    "فیصد", "آدھا", "آدھی", "پہلا", "پہلی", "دوسرا", "دوسری", "تیسرا", "آج", "ہفتہ",
    // Months and weekdays, also where the reader takes one for a name or a verb ("the March invoice").
    "january", "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december",
    "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday",
    "يناير", "فبراير", "مارس", "أبريل", "ابريل", "مايو", "يونيو", "يوليو", "أغسطس", "اغسطس", "سبتمبر", "أكتوبر", "اكتوبر", "نوفمبر", "ديسمبر",
    "الأحد", "الاحد", "الاثنين", "الإثنين", "الثلاثاء", "الأربعاء", "الاربعاء", "الخميس", "الجمعة", "السبت",
    "جنوری", "فروری", "مارچ", "اپریل", "مئی", "جون", "جولائی", "اگست", "ستمبر", "اکتوبر", "نومبر", "دسمبر",
    "پیر", "منگل", "بدھ", "جمعرات", "جمعہ", "اتوار", "سوموار", "jumerat", "jumeraat", "itwar", "somwar", "mangal", "budh",
];

/// How much one engine takes.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct TermRules {
    /// At most this many terms; 0 for an engine that takes none.
    pub max_terms: usize,
    /// At most this many words in all terms together.
    pub max_words: usize,
    /// At most this many characters in all terms together.
    pub max_chars: usize,
    /// More characters this engine cannot take in a term (a comma, where commas part the list).
    pub forbidden: &'static str,
}

impl TermRules {
    /// An engine that takes no names.
    pub const NONE: TermRules = TermRules::up_to(0);

    pub const fn up_to(max_terms: usize) -> TermRules {
        TermRules { max_terms, max_words: usize::MAX, max_chars: usize::MAX, forbidden: "" }
    }
}

/// The terms that may be sent, in the order given (the likeliest first), and how many were left out. Which ones is
/// never told.
#[derive(Clone, PartialEq, Eq)]
pub struct Checked {
    pub terms: Vec<String>,
    pub dropped: usize,
}

impl fmt::Debug for Checked {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        write!(f, "Checked({} kept, {} dropped)", self.terms.len(), self.dropped)
    }
}

/// Checks `terms` for one engine. Left out are: terms with a number in them, blank ones, ones given twice, sentences,
/// and everything past the engine's limits.
pub fn check(terms: &[String], rules: &TermRules) -> Checked {
    let mut kept: Vec<String> = Vec::new();
    let (mut words, mut chars) = (0, 0);
    for term in terms {
        if kept.len() >= rules.max_terms {
            break;
        }
        let term = term.trim();
        let (term_words, term_chars) = (term.split_whitespace().count(), term.chars().count());
        let fits = words + term_words <= rules.max_words && chars + term_chars <= rules.max_chars;
        if fits && is_a_name(term, rules.forbidden) && !kept.iter().any(|k| k == term) {
            words += term_words;
            chars += term_chars;
            kept.push(term.to_owned());
        }
    }
    Checked { dropped: terms.len() - kept.len(), terms: kept }
}

fn is_a_name(term: &str, forbidden: &str) -> bool {
    !term.is_empty()
        && term.chars().count() <= MAX_CHARS
        && term.split_whitespace().count() <= MAX_WORDS
        && !term.chars().any(|c| c.is_control() || FORBIDDEN.contains(c) || forbidden.contains(c))
        && !holds_a_number(term)
}

/// A line of help in plain words, as it may be sent: one line with single spaces, cut at a word when it is long. `None`: it is
/// empty, a page, has a character a vendor refuses a whole request for, or says how much, how long or when anywhere in it. No
/// part of such a line is sent: a number that was taken out leaves a sentence nobody wrote.
pub fn line(text: &str) -> Option<String> {
    if text.chars().count() > MAX_LINE_READ {
        return None;
    }
    let words: Vec<&str> = text.split_whitespace().collect();
    let whole = words.join(" ");
    if whole.chars().any(|c| c.is_control() || FORBIDDEN.contains(c)) || says_how_much_or_when(&whole) {
        return None;
    }
    let mut line = String::new();
    let mut chars = 0;
    for word in words {
        let more = word.chars().count() + usize::from(chars > 0);
        if chars + more > MAX_LINE_CHARS {
            break;
        }
        if chars > 0 {
            line.push(' ');
        }
        line.push_str(word);
        chars += more;
    }
    (!line.is_empty()).then_some(line)
}

/// How many names a line of help counts as, for a vendor that takes money for what it is told: never less than it takes.
pub fn line_as_terms(line: &str) -> usize {
    line.chars().count().div_ceil(6)
}

fn is_digit(c: char) -> bool {
    is_decimal(c) || digit_value(c).is_some() || (is_word_letter(c) && !is_alpha(c))
}

/// The strict look for a sentence: a digit or a percent sign, any fact of [`NEVER_IN_A_LINE`] in any language, also a soft or
/// a small one, or one of [`NEVER_WORDS`].
fn says_how_much_or_when(line: &str) -> bool {
    let low = line.to_lowercase();
    let words: Vec<&str> = low.split(|c: char| !(c.is_alphanumeric() || is_word_letter(c))).filter(|word| !word.is_empty()).collect();
    let said = |never: &str| {
        let never: Vec<&str> = never.split(' ').collect();
        words.windows(never.len()).any(|here| here == never.as_slice())
    };
    line.chars().any(|c| is_digit(c) || "%٪‰".contains(c))
        || LANGS.iter().any(|lang| key_facts::read(line, Some(lang)).iter().any(|fact| NEVER_IN_A_LINE.contains(&fact.kind.as_str())))
        || NEVER_WORDS.iter().any(|never| said(never))
}

/// A digit in any script (also ², ½, Ⅷ, ①), or a number, price, time or date in words.
pub fn holds_a_number(term: &str) -> bool {
    term.chars().any(is_digit)
        || LANGS.iter().any(|lang| key_facts::read(term, Some(lang)).iter().any(|fact| never_in_a_hint(fact, term, lang)))
}

/// The rule of `HintNumbers::goes()` in web/app/Stt/HintNumbers.php. "A week" is no length anybody could mishear.
fn never_in_a_hint(fact: &Fact, term: &str, lang: &str) -> bool {
    let one_word = || tokens(&fact.text, lang).len() == 1;
    let small = || fact.value.num().is_some_and(|value| value <= SMALL && is_int(value)) && one_word();
    let stays = match fact.kind.as_str() {
        "number" => small(),
        "time" => one_word() && is_written_as_a_name(fact, term),
        _ => false,
    };
    !fact.soft && FACTS.contains(&fact.kind.as_str()) && !stays
}

/// Noon, Noon Academy, Cafe Noon: a time of one word with a capital. Not "noon", and not behind a small word: "Lunch at Noon".
fn is_written_as_a_name(fact: &Fact, term: &str) -> bool {
    let first = |word: &str| word.chars().find(|c| is_alpha(*c));
    let before: String = term.chars().take(usize::try_from(fact.start).unwrap_or(0)).collect();
    let small_before = before.split_whitespace().last().and_then(first).is_some_and(char::is_lowercase);
    first(&fact.text).is_some_and(char::is_uppercase) && !small_before
}

#[cfg(test)]
mod tests {
    use super::*;

    fn list(terms: &[&str]) -> Vec<String> {
        terms.iter().map(|term| (*term).to_owned()).collect()
    }

    #[test]
    fn prices_dates_and_numbers_are_dropped_in_every_language() {
        for term in [
            // Arabic, standard and Gulf
            "تسعة آلاف ريال", "خمستعش", "عشرين بالمية", "٩٠٠٠ ريال", "الساعة ثلاث", "ثلاثة أشهر",
            // Urdu
            "ڈیڑھ لاکھ", "پندرہ ہزار روپے", "۱۵ جنوری", "دس فیصد", "تین بجے",
            // Roman Urdu
            "pandrah hazar", "dhai lakh rupay", "teen baje", "das fisad",
            // English
            "nine thousand", "fifteen percent", "3 March", "15 January 2027", "SAR 9,000", "half past three", "INV-2041",
            // Digits of other scripts, and characters that stand for a number
            "९००", "x²", "½ share", "Ⅷ", "①", "７",
        ] {
            assert!(holds_a_number(term), "{term} must not be sent");
        }
    }

    #[test]
    fn names_places_and_products_stay() {
        for term in ["Khalid", "خالد", "حمدان", "Al Noor Trading", "شركة النور", "Fatima Zahra", "فاطمہ", "Riyadh", "الرياض", "لاہور", "EchoLedger", "Bilal Sahib"] {
            assert!(!holds_a_number(term), "{term} is a name");
        }
    }

    #[test]
    fn the_likeliest_come_first_and_the_rest_is_counted_not_named() {
        let terms = list(&["Khalid", " خالد ", "nine thousand", "Khalid", "", "Noor", "Riyadh"]);
        let checked = check(&terms, &TermRules::up_to(3));
        assert_eq!(checked.terms, ["Khalid", "خالد", "Noor"]);
        assert_eq!(checked.dropped, 4);
        assert_eq!(check(&terms, &TermRules::NONE), Checked { terms: vec![], dropped: 7 });
        assert_eq!(check(&[], &TermRules::up_to(3)), Checked { terms: vec![], dropped: 0 });
    }

    #[test]
    fn what_a_vendor_refuses_is_dropped() {
        let rules = TermRules { max_terms: 100, max_words: 4, max_chars: 20, forbidden: "," };
        let long = "a".repeat(51);
        let terms = list(&["<b>", "line\nbreak", &long, "one long sentence that is no name at all", "Noor, Trading", "Al Noor Trading", "Omar Said", "Omar"]);
        let checked = check(&terms, &rules);
        assert_eq!(checked.terms, ["Al Noor Trading", "Omar"], "3 + 2 words are too many, 3 + 1 fit");
        assert_eq!(checked.dropped, 6);
        let rules = TermRules { max_words: 100, ..rules };
        assert_eq!(check(&terms, &rules).terms, ["Al Noor Trading", "Omar"], "15 + 9 characters are too many");
    }
}
