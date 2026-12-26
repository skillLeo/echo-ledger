//! A day as people type it: "fri/sat", "Fri-Sat", "20.01.27", "jume ko", "jum3a". The shared reader knows how a day is spoken and
//! written well. Here somebody types in a hurry, in the letters they like, and what they type may tell a day of their own rules. So this
//! reader is strict: while a rule tells a day, every date and every row of days counts as that day, and so does a word that nobody knows
//! where a day would stand. It only ever keeps a text here. It reads nothing for a sentence or for a card.

use std::sync::OnceLock;

use madad_core::data::{number_words, strings};
use madad_core::text::{fold, is_alpha, is_decimal};

use crate::check::known;
use crate::rule::{Calendar, in_days, names_day, tells};
use crate::value::What;
use crate::view::typed_short;

/// The days of the week in Latin letters, as patterns ([`fits`]) for a word in small letters without its signs. Monday is 0.
const WEEKDAYS: [(usize, &str); 38] = [
    (0, "mons?"),
    (0, "m[aeiouy]+n+d+[aeiy]+s?"),
    (0, "p[ei]+[ae]?r"),
    (0, "s[aou]+m[wvb][aeiou]+r"),
    (0, "[ae]?[lt]?[aei]*t+h?n[aeiy]+n"),
    (0, "[ae]?l?[ie]s+n[aeiy]+n"),
    (1, "tues?"),
    (1, "t[aeiouhw]+[sz]d[aeiy]+s?"),
    (1, "m[aou]+n+g+[aeiou]*l.*"),
    (1, "[ae]?[lt]?t+h?[aou]*l[ae]+t+h?[ae]*2?"),
    (1, "[ae]?[ls]?s[aou]l[ae]+s[ae]*"),
    (2, "weds?"),
    (2, "w[aeiou]+d?n*[aeiou]*[sz]d[aeiy]+s?"),
    (2, "b[ou]+d+h*"),
    (2, "b[ou]+d+h*[wv].*"),
    (2, "[ae]?l?[ae]r+[aeiou]*b[aeiou3h]+"),
    (3, "thu?r?s?"),
    (3, "th[aeiouy]*r*[aeiouy]*r*[sz]d[aeiy]+s?"),
    (3, "[jg][aeou]*m+[aeiouyh3]*r+[aeiou]*t+h?.*"),
    (3, "[ae]?l?[k57x]'?h?[aeiou]+m+[aeiouy]+s"),
    (4, "(f|ph)r[iy]*s?"),
    (4, "(f|ph)[aeiouy]*r+[aeiouy]*d[aeiy]+s?"),
    (4, "fr[aeiy]+d"),
    (4, "[ae]?l?[jg][uo]+m+[aeiouyh3t]*"),
    (4, "[ae]?l?[jg][uo]+m+[aeiouyh3]*(k[aeiou]+|tak|se|par|pe|w[aeiou]l[aeiou]).*"),
    (4, "jm+[ae3h]+"),
    (4, "jh?[aei]m+[aeiou3]+h?"),
    (5, "sats?"),
    (5, "s[aeiou]+t+[aeiou]*r*[aeiou]*r*d[aeiy]+s?"),
    (5, "haft[aeiouyn]*"),
    (5, "s+h?[ae]+n[aeiy]+(ch|w|v).*"),
    (5, "s+h?[ae]mb[aeiy]+h?"),
    (5, "[ae]?[ls]?s+[ae]bt"),
    (6, "suns?"),
    (6, "s[aou]+n+d+[aeiy]+s?"),
    (6, "[iea]+t+[aeiou]*[wv][aeiou]+r"),
    (6, "r[ae]+[wv][iy][wv][aeiou]+r"),
    (6, "([ae]?l)?[ae]*[h7]ad"),
];

/// Friday and the others in Arabic letters, as [`fold`] writes them, where the shared reader wants a word before it: جمعة alone.
const IN_ARABIC: [(usize, &str); 9] =
    [(0, "[اإ]?[تث]نين"), (1, "[تث]لا[تث][اه]*"), (2, "[اإ]ربعا?"), (3, "خميس"), (4, "جو?مع?[اهيو]+(كو|تك|سي|كي)?"), (4, "فرا[اي]+([ڈد][اي]+)?"), (5, "سبت"), (6, "احد"), (6, "حد")];
/// "Somebody" too, so it counts only for a rule about a Sunday and makes no row of days.
const SOMEBODY: [&str; 2] = ["احد", "حد"];
/// و ب ل ف ك and the article, before a day.
const BEFORE_IT: &str = "[وفبلك]?(ال|ل)?";

/// The week ends on another day in each country.
const WEEKEND: &str = "(w[eia]+k|wk)-?([eiy]*nd|n)s?";
const TOMORROW: [&str; 5] = ["tm+r*[wo]?[wo]?", "(2|t[ou]*)m+[aou]+r+[aeiou]*w*s?", "(2|t[ou]*)m+r[ow]+", "b[ou]+k+r[aeio]+h?", "g?h?[ae]?ghad+[ae]n?"];
const TODAY: [&str; 3] = ["tod+[aeiy]+", "2d[aeiy]+", "[ae]+j"];
const EID: &str = "[3ai]?[ei]+d+s?";

/// Behind these words a day can stand, and before those: "on friday", "jumma ko".
const BEFORE_A_DAY: &str = "on by until untill till til before after this next every each since not never no yoom youm yom yawm al el";
const BEHIND_A_DAY: &str = "ko tak tk se say pe par per wale wala wali walay din";
/// They stand there and are no day. English words that everybody knows ([`known`]) need no place here.
const NO_DAY: &str = "un in is us unn inn iss uss jin jis kin kis kisi sab aap ap tum hum ham mujh tujh log logon client clients customer customers \
     team boss sir madam bhai website app logo design photo photos video videos file files email invoice contract draft kaam kam paise paisay \
     price qeemat jaldi abhi ab baad bad pehle pehlay phir kahan yahan wahan yahin wahin jahan kab jab tab ke ka ki kay se ko hai hain ho hoga \
     ne na nahi nahin kuch kuchh aur ya bhi hi to agar lekin magar main mein mai meri mera mere hamara hamari hamare unka unki unke apna apni \
     apne ghar office daftar whatsapp sms pdf ok okay ready ur ny fyi asap eta btw pls plz thx";
/// Words beside a day that turn "Thursday" into the days before or behind it.
const AWAY_FROM: &str = "before after until untill till til from since to but except besides between through thru baad bad bbad pehle pehlay pehley \
     tak tk siwa siwaye magar qabl gabl ba3d baed illa ila hatta se say قبل بعد حتي الي من الا عدا غير پهلي تك سوا سوايي مگر سي";

/// Whether a text could tell one of these days.
pub(crate) fn could_tell(text: &str, rules: &[What], cal: &Calendar) -> bool {
    // "Not in the next three days" tells a day too, and "20 hours" is today or tomorrow.
    let rules: Vec<&What> = rules.iter().filter(|rule| names_day(rule)).collect();
    if rules.is_empty() {
        return false;
    }
    // "Half an hour at most" says nothing about a day that nobody knows. A day that is typed is compared with it all the same.
    let is_strict = rules.iter().any(|rule| in_days(rule).is_none_or(|days| days >= 1.0));
    let told = |what: &What| rules.iter().any(|rule| tells(rule, what, cal));
    let parts = parts_of(text);
    if is_date(&parts) || numbers(&parts).iter().any(|n| rules.iter().any(|rule| is_number_of(rule, *n))) {
        return true;
    }
    let words = words_in(&parts);
    let days = weekdays(&words);
    let sure: Vec<_> = days.iter().filter(|(at, _)| !SOMEBODY.contains(&words[*at].as_str())).collect();
    // "Before the friday", "jumeraat ke baad"
    let small = |w: &String| ["the", "ke", "kay", "كي"].contains(&w.as_str());
    let beside = |w: Option<&String>, next: Option<&String>| w.is_some_and(|w| listed(AWAY_FROM, w) || (small(w) && next.is_some_and(|w| listed(AWAY_FROM, w))));
    let before = |at: usize| beside(at.checked_sub(1).and_then(|i| words.get(i)), at.checked_sub(2).and_then(|i| words.get(i)));
    let row = sure.iter().any(|(at, day)| *day != sure[0].1 || before(*at) || beside(words.get(at + 1), words.get(at + 2)));
    let is_strange = || row || close_to_a_date(&parts) || words.iter().any(|w| fits(WEEKEND, w)) || is_of_the_week(&words) || strange_day(&words);
    (is_strict && is_strange())
        || days.iter().any(|(_, day)| told(&What::Weekday(*day)))
        || (rules.iter().any(|rule| matches!(rule, What::Near { .. })) && words.iter().any(|w| fits(EID, w)))
        || words.iter().any(|w| (is_one_of(&TOMORROW, w) && told(&What::Rel(1))) || (is_one_of(&TODAY, w) && told(&What::Rel(0))))
        || months(&words).into_iter().any(|m| told(&What::Month(m)))
        || rules.iter().any(|rule| matches!(rule, What::Date { d, .. } if says_number(*d, &words)))
}

/// "The fifth day of the week"
fn is_of_the_week(words: &[String]) -> bool {
    ["day", "week"].iter().all(|wanted| words.iter().any(|w| w == wanted))
}

/// The days of the week in the words of a rule that was typed the same way: "jume ko kabhi nahi".
pub(crate) fn said_in(text: &str) -> Vec<What> {
    weekdays(&words_in(&parts_of(text))).into_iter().map(|(_, day)| What::Weekday(day)).collect()
}

/// "20", "20th" and "٢٠" for the 20th. A month can be meant by its number only in a date, and [`is_date`] knows those.
fn is_number_of(rule: &What, n: u32) -> bool {
    matches!(rule, What::Date { d, .. } if *d == n)
}

// ---------------------------------------------------------------- the pieces of a text

/// Letters or digits without anything between them, and what stands before them.
#[derive(Clone)]
struct Part {
    /// In small letters and with the digits 0 to 9.
    text: String,
    is_number: bool,
    gap: String,
}

fn parts_of(text: &str) -> Vec<Part> {
    let mut parts: Vec<Part> = Vec::new();
    let mut gap = String::new();
    let text = with_zeros(&fold(text, "ur"));
    // Every word alone: the signs inside of it are gone then, and "jum'a" is one word.
    for ch in text.chars().filter(|ch| !['\'', '’', '‘', 'ʿ', 'ʾ', '`', '´'].contains(ch)) {
        let is_number = is_decimal(ch);
        if !is_number && !is_alpha(ch) {
            gap.push(ch);
            continue;
        }
        match parts.last_mut().filter(|last| gap.is_empty() && last.is_number == is_number) {
            Some(last) => last.text.push(ch),
            None => parts.push(Part { text: ch.to_string(), is_number, gap: std::mem::take(&mut gap) }),
        }
    }
    parts
}

/// "2oth" and "2O" with the letter O.
fn with_zeros(text: &str) -> String {
    let all: Vec<char> = text.chars().collect();
    let is_zero = |i: usize| {
        let behind: String = all[i + 1..].iter().take_while(|ch| is_alpha(**ch)).collect();
        all[i] == 'o' && i > 0 && is_decimal(all[i - 1]) && ["", "th"].contains(&behind.as_str())
    };
    (0..all.len()).map(|i| if is_zero(i) { '0' } else { all[i] }).collect()
}

/// 5,000 and 12 500 and 5.000 are one number: three digits behind one sign.
fn is_thousands(first: &Part, next: &Part) -> bool {
    first.is_number && next.is_number && first.text.len() <= 3 && next.text.len() == 3 && [" ", ",", ".", "٬", "،", "'"].contains(&next.gap.as_str())
}

/// A date in digits, in any order: 20.01.27, 1/20, 20-01, 20 1 27, 200127. Also "24/7" and "4-5": nobody can tell them apart.
fn is_date(parts: &[Part]) -> bool {
    let short = |p: &Part| p.is_number && (p.text.len() <= 2 || (p.text.len() == 4 && ["19", "20"].contains(&&p.text[..2])));
    let sign = |gap: &str| {
        let signs: String = gap.chars().filter(|ch| !ch.is_whitespace()).collect();
        signs.chars().count() == 1 && !["%", "$", "€", "£", "?", "!"].contains(&signs.as_str())
    };
    let next_to = |a: &Part, b: &Part| short(a) && short(b);
    let pair = |w: &[Part]| next_to(&w[0], &w[1]) && sign(&w[1].gap) && w[1].gap.trim() != ":" && !w[1].gap.trim().starts_with(',');
    let three = |w: &[Part]| next_to(&w[0], &w[1]) && next_to(&w[1], &w[2]);
    // "20.1." is a day too, and "20. We" is the end of a sentence.
    parts.windows(2).any(pair) || parts.windows(3).any(three) || parts.iter().any(|p| p.is_number && is_one_piece(&p.text))
}

/// "Not after the 19th", "between 19 and 21": the day beside it.
fn close_to_a_date(parts: &[Part]) -> bool {
    let word = |at: usize| parts.get(at).map_or("", |p| p.text.as_str());
    let is_day = |at: usize| parts[at].is_number && word(at).parse::<u32>().is_ok_and(|n| (1..=31).contains(&n));
    (1..parts.len()).filter(|at| is_day(*at)).any(|at| {
        let before = if word(at - 1) == "the" && at > 1 { word(at - 2) } else { word(at - 1) };
        listed(AWAY_FROM, before) && ["", "st", "nd", "rd", "th", "and", "to", "or", "tak", "ko", "se", "of"].contains(&word(at + 1))
    })
}

/// 200127, 20012027, 20270120 and 270120.
fn is_one_piece(digits: &str) -> bool {
    let two = |at: usize| digits.get(at..at + 2).and_then(|d| d.parse::<u32>().ok()).unwrap_or(0);
    let day_and_month = |a: u32, b: u32| ((1..=31).contains(&a) && (1..=12).contains(&b)) || ((1..=12).contains(&a) && (1..=31).contains(&b));
    match digits.len() {
        6 => day_and_month(two(0), two(2)) || day_and_month(two(2), two(4)),
        8 => (two(4) == 20 && day_and_month(two(0), two(2))) || (two(0) == 20 && day_and_month(two(4), two(6))),
        _ => false,
    }
}

/// Every number that could be a day of the month. The year 2001 is one too: 20.01. without its signs.
fn numbers(parts: &[Part]) -> Vec<u32> {
    let mut out = Vec::new();
    for (i, p) in parts.iter().enumerate().filter(|(_, p)| p.is_number) {
        let is_of_thousands = parts.get(i + 1).is_some_and(|next| next.gap != "." && is_thousands(p, next)) || (i > 0 && is_thousands(&parts[i - 1], p));
        if !is_of_thousands && p.text.len() <= 3 {
            out.extend(p.text.parse::<u32>().ok());
        }
        if p.text.len() == 4 && is_one_piece(&format!("{}20", p.text)) {
            out.extend([&p.text[..2], &p.text[2..]].iter().filter_map(|half| half.parse::<u32>().ok()));
        }
    }
    out
}

/// The words in all the ways they can be meant: alone, with their digits ("jum3a", "fr1day"), single letters together ("f.r.i"), and two
/// that belong together ("fri day").
fn words_in(parts: &[Part]) -> Vec<String> {
    let mut words: Vec<String> = Vec::new();
    let mut i = 0;
    while i < parts.len() {
        let mut to = i + 1;
        while to < parts.len() && parts[to].gap.is_empty() {
            to += 1;
        }
        // f.r.i. and F R I
        if parts[i].text.chars().count() == 1 && !parts[i].is_number {
            while to < parts.len() && !parts[to].is_number && parts[to].text.chars().count() == 1 && parts[to].gap.chars().count() == 1 {
                to += 1;
            }
        }
        let whole: String = parts[i..to].iter().map(|p| p.text.as_str()).collect();
        if parts[i..to].iter().any(|p| p.is_number) && parts[i..to].iter().any(|p| !p.is_number) {
            words.push(whole.chars().map(|ch| match ch { '1' => 'i', '0' => 'o', '4' => 'a', '3' => 'e', ch => ch }).collect());
            words.extend(parts[i..to].iter().filter(|p| !p.is_number).map(|p| p.text.clone()));
        }
        words.push(whole);
        i = to;
    }
    words
}

fn listed(list: &str, word: &str) -> bool {
    list.split_whitespace().any(|w| w == word)
}

fn is_one_of(patterns: &[&str], word: &str) -> bool {
    patterns.iter().any(|pattern| fits(pattern, word))
}

// ---------------------------------------------------------------- days, months and numbers

fn weekday(word: &str) -> Option<usize> {
    // "Nofri", "onfri"
    let glued = word.strip_prefix("not").or_else(|| word.strip_prefix("no")).or_else(|| word.strip_prefix("on")).filter(|w| w.len() > 2);
    let has = |(_, pattern): &&(usize, &str)| fits(pattern, word) || glued.is_some_and(|w| fits(pattern, w));
    let arabic = || IN_ARABIC.iter().find(|(_, pattern)| fits(&format!("{BEFORE_IT}{pattern}"), word));
    // "The" and "had" are no days, though they have their letters.
    let is_name = |word: &str| ["mon", "tue", "wed", "thu", "fri", "sat", "sun"].iter().any(|short| word == *short || (word.starts_with(short) && word.ends_with("day")));
    let is_word = known(word) && !is_name(word.strip_suffix('s').unwrap_or(word));
    if is_word { None } else { WEEKDAYS.iter().find(has).or_else(arabic).map(|(day, _)| *day) }
}

/// The place and the day of each word, and of two that were one: "fri day", "jume raat".
fn weekdays(words: &[String]) -> Vec<(usize, usize)> {
    let article = |w: &str| ["al", "el", "il", "as", "es", "et", "ath"].contains(&w);
    let two = |w: &[String]| if article(&w[0]) || w.iter().all(|w| w.chars().count() > 2) { weekday(&w.concat()) } else { None };
    let alone = words.iter().enumerate().filter_map(|(at, w)| Some((at, weekday(w)?)));
    alone.chain(words.windows(2).enumerate().filter_map(|(at, w)| Some((at, two(w)?)))).collect()
}

/// The months in Latin letters, also with one letter wrong. "May" and "march" are small words too and count only for a rule about them.
fn months(words: &[String]) -> Vec<u32> {
    static MONTHS: OnceLock<Vec<(u32, String)>> = OnceLock::new();
    let months = MONTHS.get_or_init(|| {
        let all = number_words()["when"]["month"].as_object().expect("the months");
        all.iter().flat_map(|(n, words)| strings(words).into_iter().map(|w| (n.parse().expect("a month"), fold(&w, "ur")))).collect()
    });
    let same = |name: &str, word: &str| name == word || (name.is_ascii() && name.len() > 4 && word.is_ascii() && !known(word) && one_apart(name, word));
    let sound = |name: &str, word: &str| name.is_ascii() && name.len() > 5 && !known(word) && one_apart(&bones(name), &bones(word));
    let of = |word: &String| months.iter().filter(|(_, name)| same(name, word) || sound(name, word)).map(|(n, _)| *n).collect::<Vec<_>>();
    let may = words.iter().any(|w| fits("ma+[iy]+[iy]*e?", w)).then_some(5);
    words.iter().flat_map(of).chain(may).collect()
}

fn says_number(day: u32, words: &[String]) -> bool {
    // "Ek" and "do" are small words too: "do ko", "do tareekh"
    let small = |w: &[String]| matches!((day, w[0].as_str()), (1, "ek" | "aik" | "one") | (2, "do" | "two")) && (w[1] == "ko" || w[1] == "tak" || w[1].starts_with("tar"));
    words.iter().any(|w| sounds_like(day, w)) || words.windows(2).any(small)
}

/// A number word for this day of the month as it sounds: "beess" and "biis" for bees, "twentyth".
fn sounds_like(day: u32, word: &str) -> bool {
    static NUMBERS: OnceLock<Vec<(u32, String)>> = OnceLock::new();
    let numbers = NUMBERS.get_or_init(|| {
        let own = [(1, "first"), (2, "second"), (3, "third"), (5, "fifth"), (9, "ninth"), (12, "twelfth"), (20, "twentieth"), (30, "thirtieth")];
        let all = number_words()["numbers"].as_object().into_iter().flatten().flat_map(|(_, lang)| words_of_numbers(lang));
        all.chain(own.map(|(n, w)| (n, w.to_string()))).filter(|(n, w)| (1..=31).contains(n) && w.is_ascii() && w.len() > 2).collect()
    });
    let is_word = known(word) && !numbers.iter().any(|(n, w)| *n == day && w == word);
    let stem = word.strip_suffix("th").or_else(|| word.strip_suffix("ve")).unwrap_or(word);
    let is = |name: &str| name == word || name == stem || (name.len() > 3 && bones(name) == bones(stem));
    !is_word && word.is_ascii() && numbers.iter().any(|(n, name)| *n == day && is(name))
}

/// The words of a list that stand for a whole number, however deep the list is.
fn words_of_numbers(list: &serde_json::Value) -> Vec<(u32, String)> {
    let Some(all) = list.as_object() else { return Vec::new() };
    all.iter()
        .flat_map(|(key, value)| match (value.as_u64(), key.parse::<u32>()) {
            (Some(n), _) => vec![(n as u32, key.to_lowercase())],
            (None, Ok(n)) => strings(value).into_iter().map(|w| (n, w.to_lowercase())).collect(),
            _ => words_of_numbers(value),
        })
        .collect()
}

/// A word as it sounds: no letter twice, y is i, w is v, no h, and only the kind of its vowels.
fn bones(word: &str) -> String {
    let mut out = String::new();
    for ch in word.chars().filter(|ch| *ch != 'h') {
        let ch = match ch {
            'e' | 'y' => 'i',
            'u' => 'o',
            'w' => 'v',
            'z' => 's',
            ch => ch,
        };
        let is_vowel = |ch: char| ['a', 'i', 'o'].contains(&ch);
        if !out.ends_with(|last: char| last == ch || (is_vowel(last) && is_vowel(ch))) {
            out.push(ch);
        }
    }
    out
}

/// One letter more, less, another one, or two that changed places.
fn one_apart(a: &str, b: &str) -> bool {
    let (a, b) = (a.as_bytes(), b.as_bytes());
    let same = a.iter().zip(b).take_while(|(x, y)| x == y).count();
    let (a, b) = (&a[same..], &b[same..]);
    match a.len().cmp(&b.len()) {
        std::cmp::Ordering::Equal => a.is_empty() || a[1..] == b[1..] || (a.len() > 1 && a[0] == b[1] && a[1] == b[0] && a[2..] == b[2..]),
        std::cmp::Ordering::Less => a == &b[1..],
        std::cmp::Ordering::Greater => &a[1..] == b,
    }
}

/// "Not on friyae", "jhuma ko": a word in Latin letters that nobody knows, where a day would stand.
fn strange_day(words: &[String]) -> bool {
    let strange = |w: &String| w.is_ascii() && w.len() > 1 && !w.bytes().any(|b| b.is_ascii_digit()) && !known(w) && !typed_short(w) && !listed(NO_DAY, w) && !listed(BEFORE_A_DAY, w) && !listed(BEHIND_A_DAY, w);
    words.windows(2).any(|w| (listed(BEFORE_A_DAY, &w[0]) && strange(&w[1])) || (listed(BEHIND_A_DAY, &w[1]) && strange(&w[0])))
}

// ---------------------------------------------------------------- patterns

/// Whether the whole word fits. In a pattern stand letters, `.` for any of them, `[ab]` for one of these, `(ab|c)` for one of these
/// words, and `?`, `*` and `+` behind each of them.
fn fits(pattern: &str, word: &str) -> bool {
    let pattern: Vec<char> = pattern.chars().collect();
    let word: Vec<char> = word.chars().collect();
    ends(&pattern, &word, &mut |rest| rest.is_empty())
}

/// Calls `then` with what is left of the word, for each way in which the pattern takes the beginning of it.
fn ends(pattern: &[char], word: &[char], then: &mut dyn FnMut(&[char]) -> bool) -> bool {
    let Some(first) = pattern.first() else { return then(word) };
    let close = |sign: char| pattern.iter().position(|ch| *ch == sign).expect("a pattern of ours is closed");
    let size = match first {
        '[' => close(']') + 1,
        '(' => close(')') + 1,
        _ => 1,
    };
    let (one, rest) = pattern.split_at(size);
    let (least, most, rest) = match rest.first() {
        Some('?') => (0, 1, &rest[1..]),
        Some('*') => (0, usize::MAX, &rest[1..]),
        Some('+') => (1, usize::MAX, &rest[1..]),
        _ => (1, 1, rest),
    };
    again(one, (least, most), rest, word, then)
}

fn again(one: &[char], (least, most): (usize, usize), rest: &[char], word: &[char], then: &mut dyn FnMut(&[char]) -> bool) -> bool {
    if least == 0 && ends(rest, word, then) {
        return true;
    }
    if most == 0 {
        return false;
    }
    let left = (least.saturating_sub(1), if most == usize::MAX { most } else { most - 1 });
    if one[0] == '(' {
        return one[1..one.len() - 1].split(|ch| *ch == '|').any(|way| ends(way, word, &mut |after| after.len() < word.len() && again(one, left, rest, after, then)));
    }
    let Some((ch, after)) = word.split_first() else { return false };
    let is = match one[0] {
        '.' => true,
        '[' => one[1..one.len() - 1].contains(ch),
        letter => letter == *ch,
    };
    is && again(one, left, rest, after, then)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_pattern_takes_the_whole_word() {
        for (pattern, yes, no) in [
            ("a", "a", "b"),
            ("ab?c", "ac", "abbc"),
            ("a[bc]+", "abcb", "a"),
            ("a.*", "axyz", "xa"),
            ("(ab|c)+d", "abcd", "abc"),
            ("(ab|c)?d", "d", "abcd"),
            ("a*", "", "b"),
        ] {
            assert!(fits(pattern, yes) && !fits(pattern, no), "{pattern}");
        }
    }

    #[test]
    fn every_day_of_the_week_is_found_under_its_own_name_only() {
        for (day, names) in number_words()["when"]["weekday"].as_object().expect("the days") {
            let wanted = crate::date::WEEKDAYS.iter().position(|name| name == day);
            for name in strings(names).into_iter().filter(|name| name.is_ascii()) {
                assert_eq!(weekday(&fold(&name, "ur")), wanted, "{name}");
            }
        }
    }

    #[test]
    fn one_letter_apart_is_one_letter() {
        for (a, b, wanted) in [("january", "janury", true), ("january", "januray", true), ("january", "janvary", true), ("january", "jaunry", false), ("may", "may", true), ("april", "aprill", true)] {
            assert_eq!(one_apart(a, b), wanted, "{a} {b}");
        }
    }
}
