//! One ear has a day with its month, and the other one the same day alone: "the 14th of August" and "the 14th". Both can be one day, and still only
//! one ear has heard the month, so it is asked with both and never clear. Only what stands in a text as a month counts. A word that sounds like
//! one says nothing: the 8 of "8 agents" is a number and stays one.

mod facts_help;

use facts_help::{ear2, job, names, value, words};
use madad_core::names::NameList;
use madad_record::facts::{Ear2Words, answers, question, with_ear2, with_late_ear2};
use madad_record::input::Settled;
use madad_record::output::SecondEar;
use madad_record::record::{Fact, Reading, State};
use serde_json::json;

type Hears = fn(&SecondEar, &Ear2Words, &NameList) -> Settled;
const WHEN: [(&str, Hears); 2] = [("in time", with_ear2 as Hears), ("late", with_late_ear2 as Hears)];

fn both(lang: &str, one: &str, two: &str, hears: Hears) -> Vec<Fact> {
    hears(&job(one, lang, words(one, &[]), &names()), &ear2(two), &names()).facts
}

/// Each reading with its kind, the first ear's first: `date 14.8`.
fn said(fact: &Fact) -> Vec<String> {
    fact.readings.iter().map(|r| format!("{} {}", r.kind.as_deref().unwrap_or(&fact.kind), value(r.value.as_ref()))).collect()
}

fn told(facts: &[Fact]) -> String {
    facts.iter().map(|fact| format!("{:?} [{}]", fact.state, said(fact).join(" | "))).collect::<Vec<_>>().join("; ")
}

/// Language, the ear with the day alone, the ear with the month too, the day, the month.
const IN_ONE: [(&str, &str, &str, u8, &str); 33] = [
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", 14, "8"),
    ("en", "Please pay by the 5th.", "Please pay by the 5th of December.", 5, "12"),
    ("en", "They come back on the 7th.", "They come back on October 7th.", 7, "10"),
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on 14/8.", 14, "8"),
    ("en", "Pay on the 14th.", "Pay on the 14th of August 2027.", 14, "8.2027"),
    ("en", "Friday the 9th works.", "Friday 9 August works.", 9, "8"),
    ("ar", "التسليم يوم 7.", "التسليم يوم 7 يونيو.", 7, "6"),
    ("ar", "نبدأ يوم 3 إن شاء الله.", "نبدأ يوم 3 نوفمبر إن شاء الله.", 3, "11"),
    ("ar", "العقد يخلص يوم 12.", "العقد يخلص يوم 12 سبتمبر.", 12, "9"),
    ("ar", "الـ launch يوم 3.", "الـ launch يوم 3 يونيو.", 3, "6"),
    ("ar", "الـ handover يوم 18.", "الـ handover يوم 18 August.", 18, "8"),
    ("ur", "شادی 25 تاریخ کو ہے۔", "شادی 25 دسمبر کو ہے۔", 25, "12"),
    ("ur", "پیمنٹ 10 تاریخ کو آئے گی۔", "پیمنٹ 10 اکتوبر کو آئے گی۔", 10, "10"),
    ("ur", "میٹنگ 6 تاریخ کو ہے۔", "میٹنگ 6 August کو ہے۔", 6, "8"),
    // The words beside the day sound like the month, or like another one. That is no month, and it takes no question away.
    ("en", "You owe me by the 5th.", "You owe me by the 5th of May.", 5, "5"),
    ("en", "Call me on the 5th.", "Call me on the 5th of May.", 5, "5"),
    ("en", "My rent, the 5th.", "My rent, the 5th of May.", 5, "5"),
    ("en", "We join on the 7th.", "We join on the 7th of June.", 7, "6"),
    ("en", "On the 9th accounts close.", "On the 9th of August account closes.", 9, "8"),
    ("en", "On the 9th agents come.", "On the 9th of August agents come.", 9, "8"),
    ("en", "The tenant leaves on the 14th of Ogust.", "The tenant leaves on the 14th of August.", 14, "8"),
    ("ar", "نبدأ يوم 5 مع أحمد.", "نبدأ يوم 5 مايو مع أحمد.", 5, "5"),
    ("ar", "يوم 5 ما أقدر أجي.", "يوم 5 مايو ما أقدر أجي.", 5, "5"),
    ("ar", "السعر يوم 9 ثابت.", "السعر يوم 9 سبتمبر ثابتة.", 9, "9"),
    ("ar", "يوم 9 أستطيع الحضور.", "يوم 9 أكتوبر نستطيع الحضور.", 9, "10"),
    ("ar", "ندفع يوم 9 أقساط.", "ندفع يوم 9 أغسطس الأقساط.", 9, "8"),
    ("ur", "میں 5 تاریخ کو آؤں گا۔", "میں 5 مئی کو آؤں گا۔", 5, "5"),
    // The same month, or the same day, stands somewhere else in the line too.
    ("en", "From 9 August to the 12th.", "From 9 August to the 12th of August.", 12, "8"),
    ("en", "We start on the 3rd of August and end on the 9th.", "We start on the 3rd of August and end on the 9th of August.", 9, "8"),
    ("en", "We start on the 9th and pay on the 9th.", "We start on the 9th and pay on the 9th of August.", 9, "8"),
    ("en", "We start on the 9th of August and pay on the 9th.", "We start on the 9th of August and pay on the 9th of August.", 9, "8"),
    ("en", "In August we pay on the 9th.", "In August we pay on the 9th of August.", 9, "8"),
    ("en", "The 9th 2026 is fine.", "The 9th of August 2026 is fine.", 9, "8.2026"),
];

#[test]
fn a_month_that_only_one_ear_heard_is_asked_with_both() {
    let mut wrong = Vec::new();
    for (lang, day_alone, with_month, day, month) in IN_ONE {
        for (one, two) in [(day_alone, with_month), (with_month, day_alone)] {
            for (when, hears) in WHEN {
                let facts = both(lang, one, two, hears);
                let whole = format!("date {day}.{month}");
                let is_it = |fact: &&Fact| {
                    let said = said(fact);
                    let is_day = |own: &String| own.split_once(' ').is_some_and(|(_, own)| own.split('.').next() == Some(&day.to_string())) && *own != whole;
                    fact.state == State::Checking && said.len() == 2 && said.contains(&whole) && said.iter().any(is_day)
                };
                if facts.iter().filter(is_it).count() != 1 {
                    wrong.push(format!("{when}: {one} / {two}: {}", told(&facts)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), IN_ONE.len() * 4, wrong.join("\n"));
}

/// For the reader Ramadan is an event beside the day and no month in it. Then the doubt stands at Ramadan itself, and never is the line without one.
#[test]
fn ramadan_in_one_ear_is_red_too() {
    for (lang, day_alone, with_month) in [
        ("en", "The report is due on the 20th.", "The report is due on the 20th of Ramadan."),
        ("ar", "التقرير يوم 20.", "التقرير يوم 20 رمضان."),
        ("ur", "رپورٹ 20 تاریخ کو ہے۔", "رپورٹ 20 رمضان کو ہے۔"),
    ] {
        for (one, two) in [(day_alone, with_month), (with_month, day_alone)] {
            for (when, hears) in WHEN {
                let facts = both(lang, one, two, hears);
                let is_red = facts.iter().any(|fact| fact.state == State::Checking && said(fact).iter().any(|own| own.contains("ramadan")));
                assert!(is_red, "{when}: {one} / {two}: {}", told(&facts));
            }
        }
    }
}

/// The month moved from one day of the line to the other. Nobody has heard both days whole, so both are asked.
const TWO_DAYS: [(&str, &str, &str); 12] = [
    ("en", "Pay on the 9th of August, 12th.", "Pay on the 9th, 12th of August."),
    ("en", "Pay on the 9th of August, 12th for agents.", "Pay on the 9th, 12th of August for agents."),
    ("en", "Pay on the 9th of August, the 12th.", "Pay on the 9th, the 12th of August."),
    ("en", "Pay on the 9th of August, 12th is free.", "Pay on the 9th, 12th of August is free."),
    ("en", "Pay on the 9th of August. The 12th is free.", "Pay on the 9th. The 12th of August is free."),
    ("en", "Pay on the 9th of August or 12th.", "Pay on the 9th or 12th of August."),
    ("en", "Pay on the 9th of August, not 12th.", "Pay on the 9th, not 12th of August."),
    ("en", "We start on the 9th of August and pay on the 9th.", "We start on the 9th and pay on the 9th of August."),
    ("ar", "ندفع يوم 9 أغسطس، يوم 12.", "ندفع يوم 9، يوم 12 أغسطس."),
    ("ar", "نبدأ يوم 9 أغسطس ونخلص يوم 12.", "نبدأ يوم 9 ونخلص يوم 12 أغسطس."),
    ("ur", "9 اگست کو شروع، 12 تاریخ کو ختم۔", "9 تاریخ کو شروع، 12 اگست کو ختم۔"),
    ("ur-Latn", "Hum 9 August ko aur 12 tareekh ko denge.", "Hum 9 tareekh ko aur 12 August ko denge."),
];

#[test]
fn a_month_that_moved_to_the_other_day_makes_both_a_question() {
    let mut wrong = Vec::new();
    for (lang, a, b) in TWO_DAYS {
        for (one, two) in [(a, b), (b, a)] {
            for (when, hears) in WHEN {
                let facts = both(lang, one, two, hears);
                let is_day = |fact: &&Fact| said(fact).iter().any(|own| own.starts_with("date"));
                let has_month = |fact: &&Fact| said(fact).iter().any(|own| own.contains('.')) && said(fact).iter().any(|own| !own.contains('.'));
                let days: Vec<&Fact> = facts.iter().filter(is_day).collect();
                if days.len() != 2 || !days.iter().all(|fact| fact.state == State::Checking && has_month(fact)) {
                    wrong.push(format!("{when}: {one} / {two}: {}", told(&facts)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), TWO_DAYS.len() * 4, wrong.join("\n"));
}

/// Nobody wrote a month in one ear only: no question comes from this rule, and no date from a word that sounds like one.
const NO_MONTH: [(&str, &str, &str); 34] = [
    ("en", "We need 8 agents.", "We need 8 agent."),
    ("en", "We have 9 accounts.", "We have 9 account."),
    ("en", "We got 12 requests today.", "We got 12 request today."),
    ("en", "Open 3 accounts for me.", "Open 3 account for me."),
    ("en", "We need 7 spot checks.", "We need 7 sport checks."),
    ("en", "Come to gate 9 east side.", "Come to gate 9 each side."),
    ("en", "On the 9th accounts close.", "On the 9th account closes."),
    ("en", "On the 9th agents come.", "On the 9th engines come."),
    ("en", "On the 5th we start.", "On the 5th, we start."),
    ("en", "Pay on the 9th of Ogust.", "Pay on the 9th Ogost."),
    ("en", "Pay on the 14th of August.", "Pay on 14 August."),
    ("en", "Pay on the 14th of August.", "Pay on 14/8."),
    ("en", "Come from 9 to 12 August.", "Come from 9 August to 12 August."),
    ("ar", "يوم 9 أستطيع الحضور.", "يوم 9 نستطيع الحضور."),
    ("ar", "الموعد يوم 9 ثابت.", "الموعد يوم 9 تابت."),
    ("ar", "عندنا 9 أقساط.", "عندنا 9 قسط."),
    ("ar", "عندنا 5 أوقات.", "عندنا 5 وقت."),
    ("ar", "رقم 5 اكتبها.", "رقم 5 كتبها."),
    ("ar", "نبدأ يوم 5.", "نبدأ يوم 5 بعدين."),
    ("ar", "التسليم يوم 7 يونيو.", "التسليم 7 يونيو."),
    ("ur", "ہمارے 9 اکاؤنٹس ہیں۔", "ہمارے 9 اکاؤنٹ ہیں۔"),
    ("ur", "9 تاریخ ثابت ہے۔", "9 تاریخ ثبوت ہے۔"),
    ("ur", "9 اپروول باقی ہیں۔", "9 اپرول باقی ہیں۔"),
    ("ur", "شادی 25 دسمبر کو ہے۔", "شادی 25 دسمبر، کو ہے۔"),
    ("ur-Latn", "Main 9 ko accounts dunga.", "Main 9 ko account dunga."),
    // What nobody reads as a month is none: both ears have the day, and one of them a word that no list has.
    ("en", "Pay on the 9th.", "Pay on the 9th of Ogust."),
    ("ar", "ادفع يوم 9.", "ادفع يوم 9 أقصطس."),
    // Two numbers without a day.
    ("en", "There are 9 assets.", "There are 9 asset."),
    ("en", "I want 9 exact copies.", "I want 9 extra copies."),
    ("en", "It is unit 9 east.", "It is unit 9 is."),
    ("en", "Bring 9 chairs.", "Bring 9 chairs, driver."),
    ("en", "It is flat 11.", "It is flat number 11."),
    ("ur", "8 لوگ ہیں۔", "8 لوگ ہیں، ایجنٹ۔"),
    ("ar", "السعر 9 ثابت.", "السعر 9 ثابتة."),
];

#[test]
fn without_a_month_in_one_ear_nothing_is_asked_and_no_date_is_made() {
    let mut wrong = Vec::new();
    for (lang, a, b) in NO_MONTH {
        for (one, two) in [(a, b), (b, a)] {
            for (when, hears) in WHEN {
                let facts = both(lang, one, two, hears);
                let is_asked = facts.iter().any(|fact| fact.readings.len() != 1);
                let has_month = [one, two].iter().any(|text| ["August", "8", "يونيو", "دسمبر"].iter().any(|month| text.contains(month)));
                let is_new = facts.iter().flat_map(said).any(|own| own.starts_with("date") && own.contains('.')) && !has_month;
                if is_asked || is_new {
                    wrong.push(format!("{when}: {one} / {two}: {}", told(&facts)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), NO_MONTH.len() * 4, wrong.join("\n"));
}

/// The month is only an answer when somebody says it, and the day of another month is none.
const ANSWERS: [(&str, &str, &str, &str, Option<usize>); 27] = [
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", "The 14th of August.", Some(1)),
    ("en", "The tenant leaves on the 14th of August.", "The tenant leaves on the 14th.", "The 14th of August.", Some(0)),
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", "The 14th of May.", None),
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", "The 14th.", None),
    ("en", "The tenant leaves on the 14th of August.", "The tenant leaves on the 14th.", "The 14th.", None),
    ("ar", "التسليم يوم 7.", "التسليم يوم 7 يونيو.", "يوم 7 يونيو.", Some(1)),
    ("ar", "التسليم يوم 7.", "التسليم يوم 7 يونيو.", "يوم 7 مايو.", None),
    ("ur", "شادی 25 تاریخ کو ہے۔", "شادی 25 دسمبر کو ہے۔", "25 دسمبر۔", Some(1)),
    // Who says the year too has said the month.
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", "14 August 2026.", Some(1)),
    ("en", "The tenant leaves on the 14th of August.", "The tenant leaves on the 14th.", "14 August 2026.", Some(0)),
    ("ar", "التسليم يوم 7.", "التسليم يوم 7 يونيو.", "يوم 7 يونيو 2026.", Some(1)),
    ("ur", "شادی 25 تاریخ کو ہے۔", "شادی 25 دسمبر کو ہے۔", "25 دسمبر 2026۔", Some(1)),
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", "14 May 2026.", None),
    // The year of one ear stays open when only the month is said.
    ("en", "Pay on the 14th.", "Pay on the 14th of August 2027.", "14 August.", None),
    // The doubt is about the day: then the day alone is enough, as before.
    ("en", "The tenant leaves on January 15.", "The tenant leaves on January 16.", "The 15th.", Some(0)),
    ("en", "The tenant leaves on January 15.", "The tenant leaves on January 16.", "The 16th.", Some(1)),
    ("ar", "نسلمك الشقة يوم 15 يناير.", "نسلمك الشقة يوم 16 يناير.", "يوم 16.", Some(1)),
    ("ur", "شادی 15 جنوری کو ہے۔", "شادی 16 جنوری کو ہے۔", "15 تاریخ۔", Some(0)),
    // Only one ear has the year: who says it has answered, and nobody else.
    ("en", "Pay on 21 August 2026.", "Pay on 21 August.", "21 August 2026.", Some(0)),
    ("en", "Pay on 21 August.", "Pay on 21 August 2026.", "21 August 2026.", Some(1)),
    ("en", "Pay on 21 August 2026.", "Pay on 21 August.", "21 August.", None),
    ("en", "Pay on 21 August 2026.", "Pay on 21 August.", "21 August 2027.", None),
    ("ar", "العرض لين 21 أغسطس 2026 ثابت.", "العرض لين 21 أغسطس ثابت.", "21 أغسطس 2026.", Some(0)),
    ("ur", "21 اگست 2026 تک دے دیں۔", "21 اگست تک دے دیں۔", "21 اگست 2026۔", Some(0)),
    // Both ears have the year, and the doubt is about the day: the date without the year is enough, as before.
    ("en", "Pay on 15 January 2027.", "Pay on 16 January 2027.", "15 January.", Some(0)),
    ("en", "Pay on 15 January 2027.", "Pay on 16 January 2027.", "The 16th.", Some(1)),
    // Another month beside the same day is another date.
    ("en", "The tenant leaves on January 15.", "The tenant leaves on January 16.", "The 15th of May.", None),
];

#[test]
fn a_question_about_the_month_is_answered_with_the_month() {
    let mut wrong = Vec::new();
    for (lang, one, two, next, wanted) in ANSWERS {
        let open = both(lang, one, two, with_ear2).into_iter().find(|fact| fact.state == State::Checking).map(|fact| Fact { state: State::Ask, ..fact });
        let got = open.map(|open| answers(&open, next, lang, &both(lang, next, next, with_ear2), &names()));
        if got != Some(wanted) {
            wrong.push(format!("{one} / {two} -> {next}: wanted {wanted:?}, got {got:?}"));
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Language, both ears, and the question about each day of the line. The month of "from 9 to 12 August" belongs to the 9 too.
const QUESTIONS: [(&str, &str, &str, &[&str]); 12] = [
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", &["14th or 14th of August?"]),
    ("en", "The tenant leaves on the 14th of August.", "The tenant leaves on the 14th.", &["14th of August or 14th?"]),
    ("en", "Come from 9 to 12.", "Come from 9 to 12 August.", &["9 or 9 August?", "12 or 12 August?"]),
    ("en", "Come from 9 to 12 August.", "Come from 9 to 12.", &["9 August or 9?", "12 August or 12?"]),
    ("en", "Come from 9 to 12 August.", "Come from 9 to 12 September.", &["August or September?", "August or September?"]),
    ("en", "Come from 9 to 12 August 2026.", "Come from 9 to 12 August 2027.", &["9 August 2026 or 9 August 2027?", "12 August 2026 or 12 August 2027?"]),
    ("ar", "من 9 إلى 12.", "من 9 إلى 12 أغسطس.", &["9 أو 9 أغسطس؟", "12 أو 12 أغسطس؟"]),
    ("ar", "من 9 إلى 12 أغسطس.", "من 9 إلى 12.", &["9 أغسطس أو 9؟", "12 أغسطس أو 12؟"]),
    ("ur", "9 سے 12 تک۔", "9 سے 12 اگست تک۔", &["9 یا 9 اگست؟", "12 یا 12 اگست؟"]),
    ("ur", "9 سے 12 اگست تک۔", "9 سے 12 تک۔", &["9 اگست یا 9؟", "12 اگست یا 12؟"]),
    ("ur-Latn", "9 se 12 tak.", "9 se 12 August tak.", &["9 ya 9 August?", "12 ya 12 August?"]),
    ("en", "From 9 August to the 12th.", "From 9 August to the 12th of August.", &["12th or 12th of August?"]),
];

#[test]
fn the_question_says_the_month_of_each_day() {
    let mut wrong = Vec::new();
    for (lang, one, two, wanted) in QUESTIONS {
        for (when, hears) in WHEN {
            let facts = both(lang, one, two, hears);
            let asked: Vec<String> = facts.iter().filter(|fact| fact.readings.len() > 1).filter_map(|fact| question(&fact.kind, &fact.readings, lang, "en")).map(|asked| asked.text).collect();
            if asked.iter().map(|text| text.to_lowercase()).ne(wanted.iter().map(|text| text.to_lowercase())) {
                wrong.push(format!("{when}: {one} / {two}: wanted {wanted:?}, got {asked:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// What one reading says: its words, day, month, year, and how many ears heard it.
type Heard = (&'static str, u32, Option<u32>, Option<u32>, u32);

/// The question about these three readings, word for word.
fn asks_so(rows: &[(&str, [Heard; 3], &str)]) {
    let reading = |(text, day, month, year, ears): Heard| {
        let mut value = json!({ "day": day });
        for (part, number) in [("month", month), ("year", year)] {
            if let Some(number) = number {
                value[part] = json!(number);
            }
        }
        Reading { kind: None, value: Some(value), unit: None, text: text.to_owned(), ears }
    };
    let mut wrong = Vec::new();
    for (lang, heard, wanted) in rows {
        let asked = question("date", &heard.map(reading), lang, "en").map(|asked| asked.text);
        if asked.as_deref() != Some(*wanted) {
            wrong.push(format!("{:?}: wanted {wanted}, got {asked:?}", heard.map(|one| one.0)));
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}

/// Three readings, and two of them are whole dates: the question names these two, also when more ears have the day alone. Two days of one month are
/// said in words, so that nobody can mix them up again. When the months differ, both stand there.
#[test]
fn the_question_names_the_whole_dates_that_somebody_wrote() {
    asks_so(&[
        ("en", [("15 January", 15, Some(1), None, 1), ("the 15th", 15, None, None, 2), ("16 January", 16, Some(1), None, 1)], "Fifteen or sixteen?"),
        ("en", [("the 22nd", 22, None, None, 2), ("21 August", 21, Some(8), None, 1), ("22 August", 22, Some(8), None, 1)], "Twenty-one or twenty-two?"),
        ("ar", [("21 أغسطس", 21, Some(8), None, 1), ("يوم 21", 21, None, None, 2), ("22 أغسطس", 22, Some(8), None, 1)], "واحد وعشرون أو اثنان وعشرون؟"),
        ("ur", [("21 اگست", 21, Some(8), None, 1), ("21 تاریخ", 21, None, None, 2), ("22 اگست", 22, Some(8), None, 1)], "اکیس یا بائیس؟"),
        ("en", [("21 August", 21, Some(8), None, 1), ("the 21st", 21, None, None, 2), ("21 September", 21, Some(9), None, 1)], "August or September?"),
        ("ar", [("21 أغسطس", 21, Some(8), None, 1), ("يوم 21", 21, None, None, 2), ("21 سبتمبر", 21, Some(9), None, 1)], "أغسطس أو سبتمبر؟"),
        ("ur", [("21 اگست", 21, Some(8), None, 1), ("21 تاریخ", 21, None, None, 2), ("21 ستمبر", 21, Some(9), None, 1)], "اگست یا ستمبر؟"),
        ("en", [("21 August", 21, Some(8), None, 1), ("the 21st", 21, None, None, 2), ("22 September", 22, Some(9), None, 1)], "21 August or 22 September?"),
        ("ar", [("21 أغسطس", 21, Some(8), None, 1), ("يوم 21", 21, None, None, 2), ("22 سبتمبر", 22, Some(9), None, 1)], "21 أغسطس أو 22 سبتمبر؟"),
        ("ur", [("21 اگست", 21, Some(8), None, 1), ("21 تاریخ", 21, None, None, 2), ("22 ستمبر", 22, Some(9), None, 1)], "21 اگست یا 22 ستمبر؟"),
    ]);
}

/// Two years: both stand in the question, also when the days or the months differ too, and when the first reading has no year and fits both of them.
#[test]
fn the_question_names_both_years() {
    let (en, ar, ur) = (("21 August", 21, Some(8), None, 2), ("21 أغسطس", 21, Some(8), None, 2), ("21 اگست", 21, Some(8), None, 2));
    let first: [Heard; 3] = [("21 August 2026", 21, Some(8), Some(2026), 1), ("21 أغسطس 2026", 21, Some(8), Some(2026), 1), ("21 اگست 2026", 21, Some(8), Some(2026), 1)];
    let second: [Heard; 3] = [("21 August 2027", 21, Some(8), Some(2027), 1), ("21 أغسطس 2027", 21, Some(8), Some(2027), 1), ("21 اگست 2027", 21, Some(8), Some(2027), 1)];
    let next_day: [Heard; 3] = [("22 August 2027", 22, Some(8), Some(2027), 1), ("22 أغسطس 2027", 22, Some(8), Some(2027), 1), ("22 اگست 2027", 22, Some(8), Some(2027), 1)];
    let next_month: [Heard; 3] = [("21 September 2027", 21, Some(9), Some(2027), 1), ("21 سبتمبر 2027", 21, Some(9), Some(2027), 1), ("21 ستمبر 2027", 21, Some(9), Some(2027), 1)];
    asks_so(&[
        ("en", [first[0], en, second[0]], "21 August 2026 or 21 August 2027?"),
        ("ar", [first[1], ar, second[1]], "21 أغسطس 2026 أو 21 أغسطس 2027؟"),
        ("ur", [first[2], ur, second[2]], "21 اگست 2026 یا 21 اگست 2027؟"),
        ("en", [en, first[0], second[0]], "21 August 2026 or 21 August 2027?"),
        ("ar", [ar, first[1], second[1]], "21 أغسطس 2026 أو 21 أغسطس 2027؟"),
        ("ur", [ur, first[2], second[2]], "21 اگست 2026 یا 21 اگست 2027؟"),
        ("en", [first[0], en, next_day[0]], "21 August 2026 or 22 August 2027?"),
        ("ar", [first[1], ar, next_day[1]], "21 أغسطس 2026 أو 22 أغسطس 2027؟"),
        ("ur", [first[2], ur, next_day[2]], "21 اگست 2026 یا 22 اگست 2027؟"),
        ("en", [first[0], en, next_month[0]], "21 August 2026 or 21 September 2027?"),
        ("ar", [first[1], ar, next_month[1]], "21 أغسطس 2026 أو 21 سبتمبر 2027؟"),
        ("ur", [first[2], ur, next_month[2]], "21 اگست 2026 یا 21 ستمبر 2027؟"),
    ]);
}

/// Language, the ear with the year, the ear without it, the question.
const YEAR_IN_ONE: [(&str, &str, &str, &str); 3] = [
    ("en", "Pay on 21 August 2026.", "Pay on 21 August.", "Did you say 21 August 2026?"),
    ("ar", "العرض لين 21 أغسطس 2026 ثابت.", "العرض لين 21 أغسطس ثابت.", "هل قلت 21 أغسطس 2026؟"),
    ("ur", "21 اگست 2026 تک دے دیں۔", "21 اگست تک دے دیں۔", "کیا آپ نے 21 اگست 2026 کہا؟"),
];

#[test]
fn a_year_that_only_one_ear_heard_is_asked() {
    let mut wrong = Vec::new();
    for (lang, year, none, wanted) in YEAR_IN_ONE {
        for (one, two) in [(year, none), (none, year)] {
            for (when, hears) in WHEN {
                let facts = both(lang, one, two, hears);
                let dates: Vec<&Fact> = facts.iter().filter(|fact| said(fact).iter().any(|own| own.starts_with("date"))).collect();
                let has_both = |fact: &&Fact| ["date 21.8.2026", "date 21.8"].iter().all(|own| said(fact).iter().any(|heard| heard == own));
                let asked = |fact: &&Fact| question(&fact.kind, &fact.readings, lang, "en").map(|asked| asked.text);
                let is_it = |fact: &&Fact| fact.state == State::Checking && fact.readings.len() == 2 && has_both(fact) && asked(fact).as_deref() == Some(wanted);
                if dates.len() != 1 || !dates.iter().all(is_it) {
                    wrong.push(format!("{when}: {one} / {two}: {} {:?}", told(&facts), dates.iter().map(asked).collect::<Vec<_>>()));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), YEAR_IN_ONE.len() * 4, wrong.join("\n"));
}

/// The other ear has the month right before its day, and the reader takes the two for two facts. The year is asked all the same, one time.
#[test]
fn a_year_is_asked_also_where_the_other_ear_has_the_month_before_its_day() {
    let mut wrong = Vec::new();
    let ar = ["16 مايو 2026 أو 16؟", "16 أو 16 مايو 2026؟"];
    for (lang, year, turned, questions) in [
        ("ar", "العقد يخلص 16 مايو 2026 ونبي تجديد.", "العقد يخلص مايو 16 ونبي تجديد.", ar),
        ("ar", "العقد يخلص 16 مايو 2026 ونبي تجديد.", "العقد يخلص مايو يوم 16 ونبي تجديد.", ["16 مايو 2026 أو يوم 16؟", "يوم 16 أو 16 مايو 2026؟"]),
        ("ar", "العقد يخلص 16 مايو 2026 ونبي تجديد.", "العقد يخلص ماي 16 ونبي تجديد.", ar),
        ("ur", "معاہدہ 16 مئی 2026 کو ختم ہے۔", "معاہدہ مئی کی 16 کو ختم ہے۔", ["16 مئی 2026 یا 16؟", "16 یا 16 مئی 2026؟"]),
        // The 2026 of something else is no year of the date.
        ("ar", "العقد يخلص 16 مايو 2026 وميزانية 2026 جاهزة.", "العقد يخلص مايو 16 وميزانية 2026 جاهزة.", ar),
        ("ur", "معاہدہ 16 مئی 2026 کو ختم ہے، بجٹ 2026 تیار ہے۔", "معاہدہ مئی کی 16 کو ختم ہے، بجٹ 2026 تیار ہے۔", ["16 مئی 2026 یا 16؟", "16 یا 16 مئی 2026؟"]),
        ("ar", "العقد يخلص 16 مايو 2026 وميزانية 2026 جاهزة.", "العقد يخلص 16 مايو وميزانية 2026 جاهزة.", ["هل قلت 16 مايو 2026؟", "هل قلت 16 مايو 2026؟"]),
    ] {
        for (one, two, wanted) in [(year, turned, questions[0]), (turned, year, questions[1])] {
            for (when, hears) in WHEN {
                let facts = both(lang, one, two, hears);
                let open = facts.iter().filter(|fact| fact.state == State::Checking);
                let asked: Vec<String> = open.filter_map(|fact| Some(question(&fact.kind, &fact.readings, lang, "en")?.text)).collect();
                if asked != [wanted] {
                    wrong.push(format!("{when}: {one} / {two}: {} {asked:?}", told(&facts)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of 28:\n{}", wrong.len(), wrong.join("\n"));
}

/// Both ears have the year, and one of them wrote it behind its word, behind a turned date or behind a stray letter. Nobody has to say it again.
#[test]
fn a_year_behind_a_turned_or_a_torn_date_is_heard_too() {
    let mut wrong = Vec::new();
    for (lang, year, other) in [
        ("ur", "معاہدہ 16 مئی 2026 کو ختم ہے۔", "معاہدہ مئی کی 16 سن 2026 کو ختم ہے۔"),
        ("ar", "العقد يخلص 16 مايو 2026 ونبي تجديد.", "العقد يخلص مايو 16 2026 ونبي تجديد."),
        ("ur", "سامان 28 نومبر 2026 تک چاہیے۔", "سامان 28 آ نومبر 2026 تک چاہیے۔"),
        ("ar", "العقد يخلص 16 مايو 2026 ونبي تجديد.", "العقد يخلص 16 مايو سنة 2026 ونبي تجديد."),
        ("ur", "معاہدہ 16 مئی 2026 کو ختم ہے۔", "معاہدہ 16 مئی سن 2026 کو ختم ہے۔"),
        ("ur-Latn", "Muahida 16 May 2026 ko khatam hai.", "Muahida 16 May san 2026 ko khatam hai."),
    ] {
        for (one, two) in [(year, other), (other, year)] {
            for (when, hears) in WHEN {
                let facts = both(lang, one, two, hears);
                if facts.is_empty() || facts.iter().any(|fact| fact.readings.len() > 1 || !matches!(fact.state, State::Clear | State::Held)) {
                    wrong.push(format!("{when}: {one} / {two}: {}", told(&facts)));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of 24:\n{}", wrong.len(), wrong.join("\n"));
}

/// The other side: both ears have the year, or none of them has one. Then the year asks nothing.
#[test]
fn a_year_that_both_ears_heard_or_none_is_no_question() {
    let mut wrong = Vec::new();
    let in_digits = ("en", "Pay on 21/8/2026.", "Pay on 21 August 2026.");
    let same = YEAR_IN_ONE.iter().flat_map(|(lang, year, none, _)| [(*lang, *year, *year), (*lang, *none, *none)]);
    for (lang, one, two) in same.chain([in_digits, (in_digits.0, in_digits.2, in_digits.1)]) {
        for (when, hears) in WHEN {
            let facts = both(lang, one, two, hears);
            if facts.is_empty() || facts.iter().any(|fact| fact.readings.len() != 1 || fact.state != State::Clear) {
                wrong.push(format!("{when}: {one} / {two}: {}", told(&facts)));
            }
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}
