//! The names list an engine gets, checked in one place for all engines.
//!
//! A price in a hint makes an engine hear the old price, and then no second engine can find the mistake. So a term that
//! holds a digit of any script, or in which the key-facts reader finds an amount, a percent, a number, a duration, a
//! time, a date or a code in any of its languages, is never sent. Nor is one with a day, a month, a price or any other
//! word of `hint_words` in it (Monday, April Johnson, Khalid Three, سبعة). The server has taken all of them out before
//! (`HintNumbers` and `HintWords` in web/app/Stt); this is the second lock, and both are held to the same terms,
//! `hint_terms.json` of madad-core.

use std::fmt;

use madad_core::key_facts::{self, Fact, LANGS};
use madad_core::text::{digit_value, is_alpha, is_decimal, is_word_letter, tokens};
use madad_core::value::is_int;

use crate::hint_words;

/// Longer than this is no name.
const MAX_CHARS: usize = 50;
/// More words than this are a sentence.
pub(crate) const MAX_WORDS: usize = 5;
/// Characters at least one vendor refuses the whole request for.
const FORBIDDEN: &str = "<>{}[]\\";
/// The facts that must never stand in a hint.
const FACTS: [&str; 7] = ["amount", "percent", "number", "duration", "time", "date", "code"];
/// Up to here a number of one word is left to `hint_words`.
const SMALL: f64 = 10.0;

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

/// Checks `terms` for one engine. Left out are: terms with a number, a day, a month or a price in them, blank ones, ones
/// given twice, sentences, and everything past the engine's limits.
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
        && !hint_words::holds(term)
}

/// A digit in any script (also ², ½, Ⅷ, ①), or a number, price, time or date in words.
pub fn holds_a_number(term: &str) -> bool {
    let digit = |c: char| is_decimal(c) || digit_value(c).is_some() || (is_word_letter(c) && !is_alpha(c));
    let in_words = |term: &str| {
        LANGS.iter().any(|lang| key_facts::read(term, Some(lang)).iter().any(|fact| never_in_a_hint(fact, term, lang)))
    };
    // For the reader خمسمية\u{200C}درهم is one word: once more with a space there.
    term.chars().any(digit) || in_words(term) || hint_words::spaced(term).is_some_and(|term| in_words(&term))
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
    fn no_day_month_price_or_small_number_goes_out_with_a_name() {
        let terms = list(&[
            "Monday", "tomorrow", "half price", "Deposit", "شباط", "الخميس", "نصف السعر", "پرسوں", "قیمت", "budhwar", "April Johnson", "Khalid Three",
            "مطعم سبعة", "Al Noor Trading", "Mars", "مي زيادة", "رابعہ خان",
        ]);
        assert_eq!(check(&terms, &TermRules::up_to(20)).terms, ["Al Noor Trading", "Mars", "مي زيادة", "رابعہ خان"]);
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
