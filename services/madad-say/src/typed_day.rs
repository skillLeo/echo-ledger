//! A day as people type it: "fri/sat", "Fri-Sat", "20.01.27", "jume ko", "jum3a". The shared reader knows how a day is spoken and
//! written well. Here somebody types in a hurry, in the letters they like, and what they type may tell a day of their own rules. So this
//! reader is strict: while a rule tells a day, every date and every row of days counts as that day, and so does a word that nobody knows
//! where a day would stand, a number beside a month or before "ko", and two days in one text. It only ever keeps a text here. It reads nothing for a sentence or for a card.

use std::collections::HashSet;
use std::sync::OnceLock;

use madad_core::data::{number_words, strings};
use madad_core::text::{fold, is_alpha, is_decimal};

use crate::check::known;
use crate::date::WEEKDAYS as WEEKDAY_NAMES;
use crate::rule::{Calendar, in_days, names_day, tells};
use crate::value::{RAMADAN, What};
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
const IN_ARABIC: [(usize, &str); 10] =
    [(0, "[اإ]?[تث]نين"), (1, "[تث]لا[تث][اه]*"), (2, "[اإ]ربعا?"), (3, "خميس"), (4, "جو?مع?[اهيو]+(كو|تك|سي|كي)?"), (4, "فرا[اي]+([ڈد][اي]+)?"), (5, "سبت"), (5, "هفت[هي]"), (6, "احد"), (6, "حد")];
/// "Somebody", "two" and "four" too. One of them alone counts only for a rule about its day, whatever stands beside it.
const NO_DAY_TOO: [&str; 9] = ["احد", "حد", "اثنين", "اتنين", "تنين", "ثنين", "اربع", "اربعا", "ربع"];
/// و ب ل ف ك and the article, before a day.
const BEFORE_IT: &str = "[وفبلك]?(ال|ل)?";

/// The week ends on another day in each country.
const WEEKEND: &str = "(w[eia]+k|wk)-?([eiy]*nd|n)s?";
/// The week ends in two words too: "week end", نهاية الأسبوع, ہفتے کے آخر.
const WEEK: &str = "week weeks wk اسبوع الاسبوع هفته هفتي ويك الويك hafta hafte haftay";
const END: &str = "end ends day days نهايه اخر آخر اينڈ انڈ اند akhir aakhir";
/// "Our day off", چھٹی کے دن, يوم العطلة: the free day of a week is a day that somebody can work out.
const DAY: &str = "day days din دن دنوں يوم ايام";
const OFF: &str = "off chutti chutthi chuti چهٹي عطله العطله عطلتنا اجازه الاجازه اجازتنا";
const WEEKEND_IN_ARABIC: &str = "(ال)?وي*كي?ا?ي?ن[دڈ]";
const TOMORROW: [&str; 6] = ["k[ae]*l+", "tm+r*[wo]?[wo]?", "(2|t[ou]*)m+[aou]+r+[aeiou]*w*s?", "(2|t[ou]*)m+r[ow]+", "b[ou]+k+r[aeio]+h?", "g?h?[ae]?ghad+[ae]n?"];
const OVERMORROW: &str = "p[aeu]*r+s+[oun]+";
/// "The next day", "agle din"
const NEXT_DAY: [(&str, &str); 4] = [("next|following|coming", "day"), ("agl[aeiy]+|dusr[aeiy]+", "din"), ("اگل[اي]+", "دن"), ("اليوم", "التالي|القادم|الجاي")];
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
     apne ghar office daftar whatsapp sms pdf ok okay ready ur ny fyi asap eta btw pls plz thx instagram facebook youtube google gmail \
     linkedin tiktok twitter snapchat telegram zoom teams paypal stripe shopify wordpress android iphone figma canva excel";
/// Words beside a day that turn "Thursday" into the days before or behind it.
const AWAY_FROM: &str = "b4 be4 bfr befor aftr afta aft past following preceding upto before after until untill till til from since to but except besides between through thru baad bad bbad pehle pehlay pehley \
     tak tk siwa siwaye magar qabl gabl ba3d baed illa ila hatta se say قبل بعد حتي الي من الا عدا غير پهلي تك سوا سوايي مگر سي تا علاوه";
/// Between a number and its month.
const OF: &str = "of the st nd rd th ve ka ki ke kay من في كي كا";
/// A number before one of these is a day, and so is one behind one of those.
const DAY_BEFORE: &str = "ko tareekh tarikh tarik taarikh tareek taareekh taarekh date كو تاريخ";
const DAY_BEHIND: &str = "يوم تاريخ بتاريخ tareekh tarikh tarik date dated";
/// The months of the Levant, and those of the moon ([`RAMADAN`] stands for all of them: nobody can compare them).
const MORE_MONTHS: [(u32, &str); 13] = [
    (1, "كانون kanun kanoon"),
    (12, "كانون kanun kanoon"),
    (2, "شباط shubat shbat"),
    (3, "آذار اذار athar azar"),
    (4, "نيسان nisan nissan"),
    (5, "ايار ayyar ayar"),
    (6, "حزيران haziran huzairan"),
    (7, "تموز tammuz tamuz"),
    (8, "آب"),
    (9, "ايلول aylul eylul"),
    (10, "تشرين tishreen tishrin"),
    (11, "تشرين tishreen tishrin"),
    (RAMADAN, "محرم muharram ربيع rabi جمادي jumada jamadi رجب rajab شعبان shaban shaaban shabaan شوال shawwal shawal القعده القعدة الحجه zulhijjah zilhaj"),
];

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
    let has = |list: &str| words.iter().any(|w| listed(list, w));
    // "Before the friday", "jumeraat ke baad", جمعرات کے بعد
    let small = |w: &String| ["the", "ke", "kay", "كي"].contains(&w.as_str());
    let beside = |w: Option<&String>, next: Option<&String>| w.is_some_and(|w| listed(AWAY_FROM, w) || (small(w) && next.is_some_and(|w| listed(AWAY_FROM, w))));
    let before = |at: usize| beside(at.checked_sub(1).and_then(|i| words.get(i)), at.checked_sub(2).and_then(|i| words.get(i)));
    let behind = |at: usize| beside(words.get(at + 1), words.get(at + 2)) || beside(words.get(at + 2), words.get(at + 3));
    let is_sure = |at: usize| !NO_DAY_TOO.contains(&words[at].as_str());
    // Two days are a row of days, and one that stands beside "after" or "the day" is another one.
    let row = days.iter().any(|(at, day)| *day != days[0].1 || (is_sure(*at) && (before(*at) || behind(*at) || has("day days"))));
    let is_weekend = || words.iter().any(|w| fits(WEEKEND, w) || fits(WEEKEND_IN_ARABIC, w)) || words.windows(2).any(|w| fits(WEEKEND, &w.concat())) || (has(WEEK) && has(END)) || (has(DAY) && has(OFF));
    let next_day = || words.windows(2).any(|w| NEXT_DAY.iter().any(|(a, b)| is_one_of(&a.split('|').collect::<Vec<_>>(), &w[0]) && is_one_of(&b.split('|').collect::<Vec<_>>(), &w[1])));
    // "The next day" beside a day is the one after it: جمعرات کے اگلے دن.
    let is_strange = || row || (!days.is_empty() && next_day()) || is_weekend() || close_to_a_date(&parts) || has_its_month(&parts) || strange_day(&words);
    let is_rel = |n: i64| told(&What::Rel(n));
    (is_strict && is_strange())
        || days.iter().any(|(_, day)| told(&What::Weekday(*day)))
        || (rules.iter().any(|rule| matches!(rule, What::Near { .. })) && words.iter().any(|w| fits(EID, w)))
        || (words.iter().any(|w| is_one_of(&TOMORROW, w)) && (is_rel(1) || is_rel(-1)))
        || (next_day() && is_rel(1))
        || (words.iter().any(|w| fits(OVERMORROW, w) && !known(w)) && (is_rel(2) || is_rel(-2)))
        || (words.iter().any(|w| is_one_of(&TODAY, w)) && is_rel(0))
        || months(&words).into_iter().any(|m| told(&What::Month(m)))
        || rules.iter().any(|rule| matches!(rule, What::Date { d, .. } if says_number(*d, &words)))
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
    // "50/50" is no date, and of "24/7" everybody knows what it is.
    let at = |p: &Part| if p.text.len() == 4 { 1 } else { p.text.parse::<u32>().unwrap_or(0) };
    let next_to = |a: &Part, b: &Part| short(a) && short(b) && (1..=31).contains(&at(a)) && (1..=31).contains(&at(b)) && (a.text.as_str(), b.text.as_str()) != ("24", "7");
    let pair = |w: &[Part]| next_to(&w[0], &w[1]) && (sign(&w[1].gap) || (at(&w[0]).min(at(&w[1])) <= 12 && w[1].gap.chars().all(char::is_whitespace))) && w[1].gap.trim() != ":";
    let three = |w: &[Part]| short(&w[0]) && short(&w[1]) && short(&w[2]);
    parts.windows(2).any(pair) || parts.windows(3).any(three) || parts.iter().any(|p| p.is_number && is_one_piece(&p.text))
}

/// A number from 1 to 31 beside a month, before "ko" or behind "on": "15.jan", "15 of january", "pandrah ko", يوم ١٥. A Friday has a date
/// too, and nobody here asks which one it is.
fn has_its_month(parts: &[Part]) -> bool {
    let word = |at: usize| parts.get(at).map(|p| p.text.as_str());
    let is_end = |at: usize| word(at).is_none_or(|w| ["st", "nd", "rd", "th", "and", "or", "to"].contains(&w));
    let is_day = |at: usize| if parts[at].is_number { parts[at].text.parse::<u32>().is_ok_and(|n| (1..=31).contains(&n)) } else { day_number(&parts[at].text) };
    // The next word on this side that is not "of the".
    let skip = |mut at: usize, step: isize| {
        for _ in 0..3 {
            at = at.checked_add_signed(step)?;
            if !listed(OF, word(at)?) {
                return word(at);
            }
        }
        None
    };
    (0..parts.len()).filter(|at| is_day(*at)).any(|at| {
        let (before, behind) = (skip(at, -1), skip(at, 1));
        let month = |w: Option<&str>| w.is_some_and(|w| !month_of(w).is_empty());
        // "The 22nd": whoever counts pages like that is not asked either.
        let is_nth = parts[at].is_number && parts.get(at + 1).is_some_and(|p| p.gap.is_empty() && ["st", "nd", "rd", "th"].contains(&p.text.as_str()));
        let is_on = parts[at].is_number && before.is_some_and(|w| ["on", "by"].contains(&w)) && is_end(at + 1);
        month(before) || month(behind) || behind.is_some_and(|w| listed(DAY_BEFORE, w)) || before.is_some_and(|w| listed(DAY_BEHIND, w)) || is_nth || is_on
    })
}

/// "Pandrah", "five", پندرہ: a number word from 1 to 31 in any language.
fn day_number(word: &str) -> bool {
    static WORDS: OnceLock<HashSet<String>> = OnceLock::new();
    let words = WORDS.get_or_init(|| {
        let all = number_words()["numbers"].as_object().into_iter().flatten().flat_map(|(_, lang)| words_of_numbers(lang));
        all.filter(|(n, _)| (1..=31).contains(n)).map(|(_, w)| fold(&w, "ur")).collect()
    });
    words.contains(word)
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

/// 200127, 20012027, 20270120, 270120, and 2001 for the 20th of January.
fn is_one_piece(digits: &str) -> bool {
    let two = |at: usize| digits.get(at..at + 2).and_then(|d| d.parse::<u32>().ok()).unwrap_or(0);
    let day_and_month = |a: u32, b: u32| ((1..=31).contains(&a) && (1..=12).contains(&b)) || ((1..=12).contains(&a) && (1..=31).contains(&b));
    match digits.len() {
        4 => day_and_month(two(0), two(2)),
        6 => day_and_month(two(0), two(2)) || day_and_month(two(2), two(4)),
        8 => (two(4) == 20 && day_and_month(two(0), two(2))) || (two(0) == 20 && day_and_month(two(4), two(6))),
        _ => false,
    }
}

/// Every number that could be a day of the month.
fn numbers(parts: &[Part]) -> Vec<u32> {
    let mut out = Vec::new();
    for (i, p) in parts.iter().enumerate().filter(|(_, p)| p.is_number) {
        let is_of_thousands = parts.get(i + 1).is_some_and(|next| next.gap != "." && is_thousands(p, next)) || (i > 0 && is_thousands(&parts[i - 1], p));
        if !is_of_thousands && p.text.len() <= 3 {
            out.extend(p.text.parse::<u32>().ok());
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
    let arabic = || IN_ARABIC.iter().find(|(_, pattern)| fits(&format!("{BEFORE_IT}{pattern}"), word)).map(|(day, _)| *day).or_else(|| shared_day(word));
    // "The" and "had" are no days, though they have their letters.
    let is_name = |word: &str| ["mon", "tue", "wed", "thu", "fri", "sat", "sun"].iter().any(|short| word == *short || (word.starts_with(short) && word.ends_with("day")));
    let is_word = known(word) && !is_name(word.strip_suffix('s').unwrap_or(word));
    if is_word { None } else { WEEKDAYS.iter().find(has).map(|(day, _)| *day).or_else(arabic) }
}

/// The names of the shared reader in Arabic and Urdu letters: جمعرات, پیر, منڈے. "من ڈے" is one word here.
fn shared_day(word: &str) -> Option<usize> {
    static DAYS: OnceLock<Vec<(usize, String)>> = OnceLock::new();
    let days = DAYS.get_or_init(|| {
        let all = number_words()["when"]["weekday"].as_object().expect("the days of the week");
        let one = |name: &str| fold(name, "ur").replace("يوم ", "").replace("كل ", "").replace(' ', "");
        let of = |name: &String| WEEKDAY_NAMES.iter().position(|day| day == name).expect("a day of the week");
        all.iter().flat_map(|(day, names)| strings(names).into_iter().map(move |name| (of(day), one(&name)))).filter(|(_, name)| !name.is_ascii()).collect()
    });
    forms(word).find_map(|form| days.iter().find(|(_, name)| name == form).map(|(day, _)| *day))
}

/// The word, and without و ب ل ف ك before it.
fn forms(word: &str) -> impl Iterator<Item = &str> {
    std::iter::once(word).chain(word.strip_prefix(['و', 'ف', 'ب', 'ل', 'ك']))
}

/// The place and the day of each word, and of two that were one: "fri day", "jume raat".
fn weekdays(words: &[String]) -> Vec<(usize, usize)> {
    let article = |w: &str| ["al", "el", "il", "as", "es", "et", "ath"].contains(&w);
    let two = |w: &[String]| if article(&w[0]) || w.iter().all(|w| w.chars().count() > 2) { weekday(&w.concat()) } else { shared_day(&w.concat()) };
    let alone = words.iter().enumerate().filter_map(|(at, w)| Some((at, weekday(w)?)));
    alone.chain(words.windows(2).enumerate().filter_map(|(at, w)| Some((at, two(w)?)))).collect()
}

fn months(words: &[String]) -> Vec<u32> {
    words.iter().flat_map(|w| month_of(w)).collect()
}

/// The month of this word, also with one letter wrong. "May" and "march" are small words too: they count only for a rule about them, or
/// beside a number.
fn month_of(word: &str) -> Vec<u32> {
    // The names of [`MORE_MONTHS`] stand there as people write them: with a letter wrong "kanun" is "kahun", so they count as they are.
    static MONTHS: OnceLock<Vec<(u32, String, String, bool)>> = OnceLock::new();
    let months = MONTHS.get_or_init(|| {
        let all = number_words()["when"]["month"].as_object().expect("the months");
        let own = MORE_MONTHS.iter().flat_map(|(n, words)| words.split_whitespace().map(|w| (*n, fold(w, "ur"), String::new(), true)));
        all.iter().flat_map(|(n, words)| strings(words).into_iter().map(|w| (n.parse().expect("a month"), fold(&w, "ur"), bones(&fold(&w, "ur")), false))).chain(own).collect()
    });
    // Each of these is worked out once for the word, not once for each month.
    let (is_known, heard) = (known(word), bones(word));
    let same = |name: &str, form: &str| name == form || (name.is_ascii() && name.len() > 4 && form.is_ascii() && !(if form == word { is_known } else { known(form) }) && one_apart(name, form));
    let sound = |name: &str, sounds: &str| name.is_ascii() && name.len() > 5 && !is_known && one_apart(sounds, &heard);
    let is = |name: &str, sounds: &str, as_it_is: bool| if as_it_is { forms(word).any(|form| form == name) } else { forms(word).any(|form| same(name, form)) || sound(name, sounds) };
    let may = fits("ma+[iy]+[iy]*e?", word).then_some(5);
    months.iter().filter(|(_, name, sounds, as_it_is)| is(name, sounds, *as_it_is)).map(|(n, ..)| *n).chain(may).collect()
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
