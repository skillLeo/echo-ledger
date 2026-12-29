//! The names list an engine gets, checked in one place for all engines.
//!
//! A price in a hint makes an engine hear the old price, and then no second engine can find the mistake. So a term that
//! holds a digit of any script, or in which the key-facts reader finds an amount, a percent, a number, a duration, a
//! time, a date or a code in any of its languages, is never sent. One number word from zero to ten is mostly a name
//! (Khalid Three, سبعة) and stays. The server has taken the numbers out before (`HintNumbers` in web/app/Stt); this is the
//! second lock, and both are held to the same terms, `hint_terms.json` of madad-core.
//!
//! A line of help ([`line`]: what the call is about, the open project) is a sentence and no name, so nothing stays in it
//! that a name may keep: no number at all, no place in a row, no month, no weekday, no "tomorrow", no percent. Such a line
//! is not sent. Digits and what the key-facts reader finds are caught as such; every other word of that kind stands in a
//! list here, so the lock is as good as that list, and a list cannot hold "never": Arabic writes "two" into any noun
//! (موقعين), English says "both" and "tenfold", and each language writes the words of the others in its own letters (فرسٹ,
//! ویک). Nothing sends a line yet. Before anything does, the owner decides whether a list is rule enough, or whether a
//! line may only be a sentence that a person has checked.

use std::fmt;
use std::sync::LazyLock;

use madad_core::key_facts::{self, Fact, LANGS, arabic_prefixes};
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
/// Words the reader only knows beside a number, or not as one: a share, a part, a place in a row, a length of time, a month,
/// a day. Whole words in small letters, compared as [`forms`] reads a word. A list and no reader: it holds what we know people
/// write in the three languages and in Roman Urdu, and a word that is not in it gets through. It errs to the careful side:
/// "Sun Trading", "peer review" and "مدير عام" are not sent either.
const NEVER_WORDS: &[&str] = &[
    // English: shares and parts
    "percent", "percentage", "per cent", "pct", "hundred", "thousand", "million", "billion", "trillion", "lac", "half", "halves", "quarter", "quarterly", "double", "twice", "thrice", "triple", "dozen", "zero",
    // places in a row
    "first", "second", "third", "fourth", "fifth", "sixth", "seventh", "eighth", "ninth", "tenth", "eleventh", "twelfth", "thirteenth",
    "fourteenth", "fifteenth", "sixteenth", "seventeenth", "eighteenth", "nineteenth", "twentieth", "thirtieth", "fortieth", "fiftieth",
    "sixtieth", "seventieth", "eightieth", "ninetieth", "hundredth", "thousandth", "millionth",
    // lengths of time and days
    "week", "weekly", "weekday", "weekend", "fortnight", "fortnightly", "biweekly", "month", "monthly", "year", "yearly", "annual",
    "annually", "decade", "century", "daily", "today", "tonight", "tomorrow", "yesterday",
    // months and weekdays, also short, also where the reader takes one for a name or a verb ("the March invoice")
    "january", "february", "march", "april", "may", "june", "july", "august", "september", "october", "november", "december",
    "jan", "feb", "mar", "apr", "jun", "jul", "aug", "sep", "sept", "oct", "nov", "dec",
    "monday", "tuesday", "wednesday", "thursday", "friday", "saturday", "sunday",
    "mon", "tue", "tues", "wed", "weds", "thu", "thur", "thurs", "fri", "sat", "sun",
    "ramadan", "ramadhan", "ramzan", "eid", "christmas", "xmas", "easter", "diwali",
    // Roman Urdu where it is an English word too: the rest stands in [`NEVER_ROMAN`]
    "peer", "pir",
    // Arabic, without what is written inside it from the word before ("ال", "وال", "بال", "لل"): [`forms`] takes that off
    "مية", "مئة", "مائة", "مئات", "مئتين", "ألف", "ألفين", "آلاف", "ألوف", "عشرات", "مليون", "ملايين", "مليار", "نصف", "ربع", "ثلث", "خمس", "سدس", "عشر", "أضعاف", "مضاعف", "مرتين",
    "أول", "أولى", "ثاني", "ثانية", "ثان", "ثالث", "ثالثة", "رابع", "رابعة", "خامس", "خامسة", "سادس", "سادسة", "سابع", "سابعة",
    "ثامن", "ثامنة", "تاسع", "تاسعة", "عاشر", "عاشرة", "حادي", "حادية",
    "اليوم", "الليلة", "غد", "غدا", "بكرة", "أمس", "البارحة",
    "أسبوع", "أسبوعين", "أسبوعان", "أسابيع", "أسبوعي", "أسبوعيا", "شهر", "شهرين", "شهران", "أشهر", "شهور", "شهري", "شهريا",
    "سنة", "سنتين", "سنتان", "سنوات", "سنين", "سنوي", "سنويا", "عام", "عامين", "أعوام", "يومين", "يومان", "يومي", "يوميا",
    "يناير", "فبراير", "مارس", "أبريل", "مايو", "يونيو", "يوليو", "أغسطس", "سبتمبر", "أكتوبر", "نوفمبر", "ديسمبر",
    "كانون", "شباط", "آذار", "اذار", "نيسان", "أيار", "حزيران", "تموز", "آب", "أيلول", "تشرين",
    "محرم", "صفر", "رجب", "شعبان", "رمضان", "شوال", "عيد", "بكرا", "امبارح", "مبارح", "النهاردة",
    "أحد", "اثنين", "ثلاثاء", "أربعاء", "خميس", "جمعة", "سبت",
    // Urdu
    "فیصد", "فیصدی", "فی صد", "پرسنٹ", "آدھا", "آدھی", "آدھے", "ڈیڑھ", "ڈھائی", "پونے", "پونا", "ساڑھے", "چوتھائی", "تہائی", "دگنا",
    "دگنی", "دوگنا", "تگنا", "درجن", "درجنوں", "گنا", "سہ ماہی", "شش ماہی", "ششماہی", "ہزار", "ہزاروں", "لاکھ", "لاکھوں", "کروڑ", "کروڑوں", "سینکڑوں", "سیکڑوں",
    "پہلا", "پہلی", "پہلے", "دوسرا", "دوسری", "دوسرے", "تیسرا", "تیسری", "تیسرے", "چوتھا", "چوتھی", "چوتھے", "چھٹا", "چھٹی", "چھٹے",
    "نواں", "نویں",
    "آج", "\u{6a9}\u{644}", "پرسوں", "ترسوں", "ہفتہ", "ہفتے", "ہفتوں", "مہینہ", "مہینے", "مہینوں", "ماہ", "ماہانہ", "سال", "سالوں",
    "سالانہ", "روزانہ",
    "جنوری", "فروری", "مارچ", "اپریل", "مئی", "جون", "جولائی", "اگست", "ستمبر", "اکتوبر", "نومبر", "دسمبر",
    "پیر", "منگل", "بدھ", "جمعرات", "اتوار", "سوموار", "سنیچر",
];
/// Roman Urdu, which nobody spells in one way: compared as [`as_it_sounds`] hears a word, so "jumerat", "jumayraat" and "jumairat"
/// are one word here, and "teesri" and "tisri". As careful as the list above: "seal" and "pony" sound like one of them.
const NEVER_ROMAN: &[&str] = &[
    "fisad", "fisadi", "fi sad", "aadha", "aadhi", "derh", "dedh", "dhai", "saarhe", "paune", "pauna", "chauthai", "tihai", "dugna", "duguna",
    "tigna", "guna", "darjan", "hazar", "hazaron", "lakh", "lakhon", "karor", "karoron", "crore", "sainkron", "saikron",
    "pehla", "pehli", "pahla", "pahli", "doosra", "doosri", "teesra", "teesri", "chautha", "chauthi", "panchwan", "panchwin", "panchwa",
    "panchwi", "chhata", "chhati", "satwan", "satwin", "aathwan", "aathwin", "nawan", "nawin", "daswan", "daswin", "beeswan", "beeswin",
    "kal", "parson", "parso", "tarson", "aaj", "hafta", "hafte", "hafton", "mahina", "mahine", "mahinon", "mahana", "maah", "saal", "salana",
    "rozana", "juma", "jumah", "jumay", "jumerat", "jumarat", "itwar", "somwar", "mangal", "mungal", "budh", "sanichar",
];
/// [`NEVER_ROMAN`] as it is compared: word by word, as each sounds.
static NEVER_AS_SOUNDS: LazyLock<Vec<Vec<String>>> =
    LazyLock::new(|| NEVER_ROMAN.iter().map(|never| never.split(' ').map(as_it_sounds).collect()).collect());
/// [`NEVER_WORDS`] as they are compared: word by word, each with the letters of [`same_letters`].
static NEVER_AS_READ: LazyLock<Vec<Vec<String>>> =
    LazyLock::new(|| NEVER_WORDS.iter().map(|never| never.split(' ').map(same_letters).collect()).collect());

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
    let seen: String = line.chars().filter(|c| !is_unseen(*c)).collect();
    let low = seen.to_lowercase();
    // Each word as the list may hold it, and as it sounds when it is in Latin letters.
    let words: Vec<(Vec<String>, String)> = low
        .split(|c: char| !(c.is_alphanumeric() || is_word_letter(c)))
        .filter(|word| !word.is_empty())
        .map(|word| (forms(word), if word.is_ascii() { as_it_sounds(word) } else { String::new() }))
        .collect();
    let said = |never: &Vec<String>| words.windows(never.len()).any(|here| here.iter().zip(never).all(|((forms, _), never)| forms.contains(never)));
    let sounded = |never: &Vec<String>| words.windows(never.len()).any(|here| here.iter().zip(never).all(|((_, sound), never)| sound == never));
    line.chars().any(|c| is_digit(c) || "%٪‰".contains(c))
        || LANGS.iter().any(|lang| key_facts::read(&seen, Some(lang)).iter().any(|fact| NEVER_IN_A_LINE.contains(&fact.kind.as_str())))
        || NEVER_AS_READ.iter().any(said)
        || NEVER_AS_SOUNDS.iter().any(sounded)
        || words.iter().flat_map(|(forms, _)| forms).any(|word| is_urdu_place_in_a_row(word))
}

/// The marks above and below a letter, the line that stretches a word, and the signs nobody sees. With them a word is the same
/// word, so it is read without them.
fn is_unseen(c: char) -> bool {
    matches!(
        c,
        '\u{ad}' | '\u{610}'..='\u{61a}' | '\u{61c}' | '\u{640}' | '\u{64b}'..='\u{65f}' | '\u{670}' | '\u{6d6}'..='\u{6dc}' | '\u{6df}'..='\u{6e8}'
            | '\u{6ea}'..='\u{6ed}' | '\u{200b}'..='\u{200f}' | '\u{202a}'..='\u{202e}' | '\u{2060}'..='\u{2064}' | '\u{feff}'
    )
}

/// The letters that are typed in more than one way, as one: an alef with a hamza is an alef, and the ya and the he of Urdu are
/// those of Arabic. An alef with a madda stays as it is ("آب" is a month, "اب" is "now"), and so does the kaf of Urdu ("کل" is
/// tomorrow, the Arabic "كل" is "every").
fn same_letters(word: &str) -> String {
    word.chars()
        .map(|c| match c {
            '\u{623}' | '\u{625}' | '\u{671}' => '\u{627}',
            '\u{649}' | '\u{6cc}' => '\u{64a}',
            '\u{629}' | '\u{6c1}' | '\u{6c2}' | '\u{6c3}' => '\u{647}',
            c => c,
        })
        .collect()
}

/// A word as the list may hold it: itself, without the "s" of more than one, and without what Arabic writes inside it from the
/// word before ("والخميس", "بالغد", "للأسبوع").
fn forms(word: &str) -> Vec<String> {
    let word = same_letters(word);
    let mut forms: Vec<String> = if word.is_ascii() {
        word.strip_suffix('s').filter(|one| one.len() > 2).map(str::to_owned).into_iter().collect()
    } else {
        arabic_prefixes(&word).into_iter().map(|(_, rest)| rest).collect()
    };
    forms.push(word);
    forms
}

/// A word of Roman Urdu as it sounds: every run of vowels is one letter, the one of its last vowel ("aa" is "a"; "ee", "i", "ay" and
/// "ai" are "e"; "oo", "u" and "au" are "o"), a letter written twice is written once, and "v" is "w".
fn as_it_sounds(word: &str) -> String {
    let mut sound = String::new();
    let mut vowel = None;
    for c in word.chars() {
        match c {
            'a' => vowel = Some('a'),
            'e' | 'i' | 'y' => vowel = Some('e'),
            'o' | 'u' => vowel = Some('o'),
            c => {
                sound.extend(vowel.take());
                let c = if c == 'v' { 'w' } else { c };
                if !sound.ends_with(c) {
                    sound.push(c);
                }
            }
        }
    }
    sound.extend(vowel);
    sound
}

/// "پانچویں", "دسواں": Urdu makes a place in a row from any number with one of these two endings. Longer words only: "رواں" is
/// none. The word comes with the letters of [`same_letters`].
fn is_urdu_place_in_a_row(word: &str) -> bool {
    word.chars().count() >= 5 && (word.ends_with("\u{648}\u{627}\u{6ba}") || word.ends_with("\u{648}\u{64a}\u{6ba}"))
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
