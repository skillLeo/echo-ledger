//! Is a rule about a day? While one is, nothing that our user types goes to a model, whatever it says ([`crate::tells_a_rule`]). A day can
//! be typed in too many ways: "not after Thursday" tells a Friday, and so do "the 18th", "fri/sat" and "the weekend". So nobody looks for it
//! in what was typed. What is looked at is the rule.
//!
//! Its value says it (a day of the week, a date, a month, a feast, a length of time), or its words do: "7,000 at most, and never on a
//! Friday" has a price for its value. Those words were typed in a hurry too, so they are read here in the letters that people like. In
//! doubt it is about a day. A rule without a value that a code can compare needs none of this: then everything stays anyway.

use std::collections::HashSet;
use std::sync::OnceLock;

use madad_core::data::{number_words, strings};
use madad_core::text::{fold, is_alpha, is_decimal};

use crate::check::known;
use crate::date::WEEKDAYS as WEEKDAY_NAMES;

/// The days of the week in Latin letters, as patterns ([`fits`]) for a word in small letters without its signs. Monday is 0.
const WEEKDAYS: [(usize, &str); 39] = [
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
    (4, "j[uo]+m+[aeiou]*t[uai]l.*"),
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
const IN_ARABIC: [(usize, &str); 11] =
    [(0, "[اإ]?[تث]نين"), (1, "[تث]لا[تث][اه]*"), (2, "[اإ]ربعا?"), (3, "خميس"), (4, "جو?مع?[اهيو]+(كو|تك|سي|كي)?"), (4, "جمع(ت|ون|وں|ات).*"), (4, "فرا[اي]+([ڈد][اي]+)?"), (5, "سبت"), (5, "هفت[هي]"), (6, "احد"), (6, "حد")];
/// "Somebody", "two", "four" and "per" too: "tell nobody" is a rule that many people write. One of these is a day only beside a word that
/// says so, or beside another day.
const NO_DAY_TOO: &str = "احد حد اثنين اتنين تنين ثنين ثلاث تلات ثلاثه تلاته اربع اربعا ربع per";
/// These say so, before it and behind it: قبل الأحد, "per ko nahi" for Monday.
const BEFORE_IT_STANDS: &str = "قبل بعد مغلق مسكر مقفل عطله اجازه مو مش مب ليس";
const BEHIND_IT_STANDS: &str = "ko tak se كو تك سي مغلق مسكر مقفل عطله اجازه لا";
/// "They sat on it", "near the sun" and "paise jama hone tak" are no days. Without one of these words they are.
const SAT: &str = "down with in there here together at on for";
const PERSON: &str = "i we they he she you who";
const MONEY: &str = "paise paisay paisa raqam rakam payment fees advance";
const DEPOSITED: &str = "kar karna karne karwa karwana karwane karwaye karwaya karaye ho hone hona hua hue kiye kiya";
/// و ب ل ف ك and the article, before a day.
const BEFORE_IT: &str = "[وفبلك]?(ال|ل)?";

/// A slip away from the name of a day, and words of their own: the total, the university, an association.
const NO_SLIP: &str = "الجمله الجامعه الجمعيه";
/// These speak of a day themselves, but for a price: "7,000 a day".
const DAY: &str = "day days din دن دنوں يوم ايام اليوم";
const EACH: &str = "per a each every fi har في لكل كل فی ہر";
const CURRENCY: &str = "riyal riyals sar sr rs rupees rupay rupaye pkr dollar dollars usd euro euros dirham dirhams aed for ريال درهم دولار دينار جنيه يورو روپے";
/// A part of a week, a month or a year: "the end of the month", مہینے کے آخر, نهاية الشهر. "7,000 a month" is a price.
const PERIOD: &str = "week weeks month months year years quarter اسبوع الاسبوع شهر الشهر سنه السنه العام hafta hafte haftay mahina mahine mahinay saal ہفتہ ہفتے مہینہ مہینے ماہ سال";
const EDGE: &str = "راس end ends start beginning middle mid first last early late next this coming الاول الاولي الاخير الاخيره الاخر نهايه اخر آخر اول بدايه منتصف القادم الجاي هذا akhir aakhir akhri aakhri shuru shuroo pehla pehle pehli agla agle آخر آخری شروع درمیان پہلا پہلے پہلی اگلا اگلے اس";
/// Days with a name of their own, and free days.
const NAMED: &str = "weekend weekends wknd weekday weekdays holiday holidays tomorrow tmrw tmr 2moro tonight today ramadan ramzan ramadhan eid christmas xmas easter hajj ashura vacation vacations leave payday midweek tonite fortnight mwf wks hrs eoy eom eow eod summer winter autumn spring \
     newyear newyears garmiyon sardiyon گرمیوں سردیوں الصيف الشتاء الربيع الخريف اجازات الاجازات عطلات العطلات عطل العطل الحج عاشوراء عاشورا حج \
     ويكند الويكند الويك ويك عطله العطله اجازه الاجازه بكره بكرا غدا باكر باچر الليله رمضان عيد العيد \
     chutti chutthi chuti parson parso aaj چھٹی چھٹیوں ویکینڈ پرسوں آج رمضان عید";
/// "Week end", "week-end", "wkend"
const WEEKEND: &str = "(w[eia]+k|wk)([eiy]*nd|n)s?";
/// The months of the Levant and of the moon. Many are names of people and of cars too, so they count only beside a number, the word month, or a word such as "in".
const MORE_MONTHS: &str = "كانون شباط آذار اذار نيسان ايار حزيران تموز آب ايلول تشرين محرم صفر ربيع جمادي رجب شعبان شوال القعده الحجه \
     kanun shubat azar nisan ayyar haziran tammuz aylul tishreen muharram safar rabi rajab shaban shawwal";
const MONTH: &str = "month in before after until till since شهر في قبل بعد mahina mahine mahinay mein pehle baad ماہ مہینہ مہینے میں پہلے";

/// "Not before the 20", "20 ko nahi", قبل ٢٠: a number from 1 to 31 beside one of these is a day.
const BEFORE_A_NUMBER: &str = "on by before b4 after until till قبل بعد يوم تاريخ";
const BEHIND_A_NUMBER: &str = "ko tak tareekh tarikh كو تك تاريخ";

/// Whether the words of a rule speak of a day.
pub(crate) fn is_about_a_day(text: &str) -> bool {
    static LISTS: OnceLock<[Vec<String>; 10]> = OnceLock::new();
    let lists = LISTS.get_or_init(|| [NO_DAY_TOO, BEFORE_IT_STANDS, BEHIND_IT_STANDS, DAY, EACH, CURRENCY, PERIOD, EDGE, NAMED, MORE_MONTHS].map(folded));
    let [no_day_too, before, behind, day, each, currency, period, edge, named, months] = lists;
    let parts = parts_of(text);
    let words = words_in(&parts);
    let word = |at: usize| words.get(at).map_or("", String::as_str);
    let is = |list: &[String], at: usize| words.get(at).is_some_and(|w| list.contains(w));
    let back = |at: usize| at.checked_sub(1).unwrap_or(usize::MAX);
    let any_form = |list: &[String], at: usize| forms(word(at)).any(|form| list.iter().any(|w| w == form));
    let days = weekdays(&words);
    // "7,000 a day", "7000 riyals per week", "har hafte 7000": what it costs, and no day.
    let is_amount = |at: usize| word(at).parse::<u64>().is_ok();
    let is_price = |at: usize| is(each, back(at)) && (is_amount(back(back(at))) || (is(currency, back(back(at))) && is_amount(back(back(back(at))))) || is_amount(at + 1));
    // لأحد is "for one of", as احد is "one of".
    let is_small = |at: usize| any_form(no_day_too, at);
    let other_day = |at: usize| days.iter().any(|(other, name)| (*other == back(at) || *other == at + 1) && days.iter().any(|(own, day)| *own == at && day != name));
    let says_so = |at: usize| any_form(before, back(at)) || is(behind, at + 1) || is(day, back(at)) || is(day, at + 1) || other_day(at);
    let is_other_word = |at: usize| match word(at) {
        "sat" => word(at + 1) == "down" || (listed(PERSON, word(back(at))) && listed(SAT, word(at + 1))),
        // "The sun" of a picture; "on the sun" is the day.
        "sun" => word(back(at)) == "the" && !listed(BEFORE_A_NUMBER, word(back(back(at)))),
        // "Paise jama hone tak" is money. "Payment jama ko nahi" is the day.
        "jama" | "jamah" | "jamaa" => !says_so(at) && (listed(MONEY, word(back(at))) || listed(DEPOSITED, word(at + 1))),
        // "7000 har hafte" is a price for a week. "Not every fri 7000" is a day.
        "hafta" | "hafte" | "haftay" | "ہفتہ" | "ہفتے" | "هفته" | "هفتي" => is_price(at),
        _ => false,
    };
    let is_sure = |at: usize| !is_other_word(at) && (!is_small(at) || says_so(at));
    let is_number = |at: usize| word(at).parse::<u32>().is_ok_and(|n| (1..=31).contains(&n));
    let is_day_number = |at: usize| {
        let before = if word(back(at)) == "the" { back(back(at)) } else { back(at) };
        let behind = word(at + 1);
        (is_number(at) || day_number(word(at))) && (listed(BEFORE_A_NUMBER, word(before)) || listed(BEHIND_A_NUMBER, behind) || (behind == "se" || behind == "سي") && ["pehle", "pehlay", "پهلي", "baad"].contains(&word(at + 2)))
    };
    let near = |at: usize, list: &[String]| (at.saturating_sub(3)..at + 4).any(|i| i != at && is(list, i));
    is_date(&parts)
        || days.iter().any(|(at, _)| is_sure(*at))
        || (0..words.len()).any(|at| {
            is(named, at)
                || (!is_small(at) && (slip(word(at)) || holds_a_day(word(at))))
                || fits(WEEKEND, word(at))
                || fits(WEEKEND, &format!("{}{}", word(at), word(at + 1)))
                || is_day_number(at)
                || (is(day, at) && !is_price(at))
                // "7,000 a month is our last price" has no part of a month in it.
                || (is(period, at) && near(at, edge) && !(is_price(at) && word(at).is_ascii() && word(back(at)) != "har"))
                || (is(period, at) && word(back(at)) == "new")
                || (is(period, at) && word(back(at)) == "is" && !word(at).ends_with(['k', 'h', 'r']))
                || (is(months, at) && (is_number(back(at)) || is_number(at + 1) || near(at, &folded(MONTH))))
        })
}

/// "Twenty", "twentieth", bees, بيس, العشرين: a number word from 1 to 31.
fn day_number(word: &str) -> bool {
    static WORDS: OnceLock<HashSet<String>> = OnceLock::new();
    let words = WORDS.get_or_init(|| {
        let own = ["first", "second", "third", "fifth", "eighth", "ninth", "twelfth", "twentieth", "thirtieth"].map(String::from);
        let all = number_words()["numbers"].as_object().into_iter().flatten().flat_map(|(_, lang)| words_of_numbers(lang));
        all.filter(|(n, _)| (1..=31).contains(n)).map(|(_, w)| fold(&w, "ur")).chain(own).collect()
    });
    let stem = word.strip_prefix("ال").unwrap_or(word);
    words.contains(stem) || stem.strip_suffix("th").or_else(|| stem.strip_suffix("وين")).is_some_and(|w| words.contains(w))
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

fn folded(list: &str) -> Vec<String> {
    list.split_whitespace().map(|w| fold(w, "ur")).collect()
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

/// A date in digits that is no price and no share: 20.01.27, 20/1, 20-01-2027. "50/50", "1/2" and "24/7" are none.
fn is_date(parts: &[Part]) -> bool {
    let n = |p: &Part| if p.is_number && p.text.len() <= 4 { p.text.parse::<u32>().unwrap_or(0) } else { 0 };
    let sign = |p: &Part| ["/", "-", ".", " / ", " - "].contains(&p.gap.as_str());
    let day_and_month = |a: u32, b: u32| ((1..=31).contains(&a) && (1..=12).contains(&b)) || ((1..=12).contains(&a) && (1..=31).contains(&b));
    let whole = |w: &[Part]| sign(&w[1]) && sign(&w[2]) && (day_and_month(n(&w[0]), n(&w[1])) || day_and_month(n(&w[1]), n(&w[2])));
    let short = |w: &[Part]| ["/", "-"].contains(&w[1].gap.as_str()) && day_and_month(n(&w[0]), n(&w[1])) && n(&w[0]).max(n(&w[1])) > 12 && (n(&w[0]), n(&w[1])) != (24, 7);
    parts.windows(3).any(whole) || parts.windows(2).any(short)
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

// ---------------------------------------------------------------- the names

/// "Fridaymorning", "everyfriday", "FriSat", يومالجمعة: written without the space.
fn holds_a_day(word: &str) -> bool {
    if known(word) {
        return false;
    }
    let of_two = || word.char_indices().skip(2).any(|(at, _)| weekday(&word[..at]).is_some() && weekday(&word[at..]).is_some());
    WEEKDAY_NAMES.iter().chain(&["جمعه", "جمعرات", "خميس", "الاحد", "السبت", "الاثنين", "الثلاثا", "الاربعا", "اتوار"]).any(|name| word.contains(name)) || of_two()
}

/// One letter wrong in the name of a day or a month, in a word that nobody knows: "monady", "thursay", "janury".
fn slip(word: &str) -> bool {
    static NAMES: OnceLock<Vec<String>> = OnceLock::new();
    let names = NAMES.get_or_init(|| {
        let all = number_words()["when"]["weekday"].as_object().expect("the days of the week");
        let own = ["khamees", "jumuah", "itwaar", "jumeraat"].map(String::from);
        let months = number_words()["when"]["month"].as_object().expect("the months");
        let long = |name: &String| name.chars().count() > 5 && !name.contains(' ');
        all.iter().flat_map(|(day, names)| std::iter::once(day.clone()).chain(strings(names))).chain(months.values().flat_map(strings)).map(|name| fold(&name, "ur")).filter(long).chain(own).chain([String::from("tomorrow")]).collect()
    });
    let glued = word.strip_prefix("not").or_else(|| word.strip_prefix("no")).or_else(|| word.strip_prefix("on"));
    let is = |w: &str| w.chars().count() > 3 && !known(w) && !listed(NO_SLIP, w) && names.iter().any(|name| one_apart(name, w));
    is(word) || is(word.strip_suffix('s').unwrap_or(word)) || glued.is_some_and(is)
}

fn weekday(word: &str) -> Option<usize> {
    // "Nofri", "onfri"
    let glued = word.strip_prefix("not").or_else(|| word.strip_prefix("no")).or_else(|| word.strip_prefix("on")).filter(|w| w.len() > 2 && *w != "per");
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

fn listed(list: &str, word: &str) -> bool {
    list.split_whitespace().any(|w| w == word)
}

/// One letter more, less, another one, or two that changed places.
fn one_apart(a: &str, b: &str) -> bool {
    let (a, b): (Vec<char>, Vec<char>) = (a.chars().collect(), b.chars().collect());
    let same = a.iter().zip(&b).take_while(|(x, y)| x == y).count();
    let (a, b) = (&a[same..], &b[same..]);
    match a.len().cmp(&b.len()) {
        std::cmp::Ordering::Equal => a.is_empty() || a[1..] == b[1..] || (a.len() > 1 && a[0] == b[1] && a[1] == b[0] && a[2..] == b[2..]),
        std::cmp::Ordering::Less => *a == b[1..],
        std::cmp::Ordering::Greater => a[1..] == *b,
    }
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
