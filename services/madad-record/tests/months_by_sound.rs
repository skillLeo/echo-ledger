//! One ear has a day and the other one has the same day with a word beside it that is no word but sounds like a month: "until the 9" and
//! "until the 9 Ogust". Nobody knows then which of the two was said, so it is asked and never sure.

mod facts_help;

use facts_help::{ear2, job, names, value, words};
use madad_core::names::NameList;
use madad_record::facts::{Ear2Words, answers, with_ear2, with_late_ear2};
use madad_record::input::Settled;
use madad_record::output::SecondEar;
use madad_record::record::{Fact, State};

type Hears = fn(&SecondEar, &Ear2Words, &NameList) -> Settled;

/// The line as both ears left it: each fact with its state and its readings, the first ear's first.
fn both(lang: &str, one: &str, two: &str, hears: Hears) -> Vec<(State, Vec<String>)> {
    let settled = hears(&job(one, lang, words(one, &[]), &names()), &ear2(two), &names());
    let said = |f: &Fact| f.readings.iter().map(|r| format!("{} {}", r.kind.as_deref().unwrap_or(&f.kind), value(r.value.as_ref()))).collect();
    settled.facts.iter().map(|f| (f.state, said(f))).collect()
}

/// Language, the ear with the day alone, the ear with the word beside it, the day, the month that the word sounds like.
const A_MONTH: [(&str, &str, &str, u8, u8); 38] = [
    ("ar", "نسلمك الشقة قبل 9.", "نسلمك الشقة قبل تسعة أقصطس.", 9, 8),
    ("ar", "العقد يخلص يوم 12.", "العقد يخلص يوم 12 سبتمبل.", 12, 9),
    ("ar", "نبدأ يوم 3 إن شاء الله.", "نبدأ يوم 3 نوفمبل إن شاء الله.", 3, 11),
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of Ogust.", 14, 8),
    ("en", "We open on the 20th, not before.", "We open on the 20th Septembre, not before.", 20, 9),
    ("en", "They come back on the 7th.", "They come back on Oktober 7th.", 7, 10),
    ("en", "Please pay by the 5th.", "Please pay by the 5th of Desember.", 5, 12),
    ("ur", "ہم 12 تک دے دیں گے۔", "ہم 12 اکٹوبر تک دے دیں گے۔", 12, 10),
    ("ur", "شادی 25 کو ہے۔", "شادی 25 ڈیسمبر کو ہے۔", 25, 12),
    ("ur", "دکان 6 کو کھلے گی۔", "دکان 6 آگسٹ کو کھلے گی۔", 6, 8),
    ("ur", "Hum 12 tak de denge.", "Hum 12 aktobr tak de denge.", 12, 10),
    ("ar", "الـ delivery يوم 5.", "الـ delivery يوم 5 ديسمبل.", 5, 12),
    ("ar", "الـ handover قبل 18.", "الـ handover قبل 18 Ogust.", 18, 8),
    ("en", "The handover is يوم 9.", "The handover is يوم 9 أقصطس.", 9, 8),
    ("ur", "پیمنٹ 10 کو آئے گی۔", "پیمنٹ 10 Oktober کو آئے گی۔", 10, 10),
    // A month that the lists know, in one ear only.
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", 14, 8),
    ("ar", "التسليم يوم 7.", "التسليم يوم 7 ليونيو.", 7, 6),
    ("ur", "شادی 25 تاریخ کو ہے۔", "شادی 25 دسمبر کو ہے۔", 25, 12),
    ("ar", "الـ launch يوم 3.", "الـ launch يوم 3 يونيو.", 3, 6),
    ("en", "The payment is 11 ko.", "The payment is 11 Novembar ko.", 11, 11),
    // A plain word beside the day has the sounds of the month: "me" and "my" are no May. Both ears have written it.
    ("en", "You owe me by the 5th.", "You owe me by the 5th of May.", 5, 5),
    ("en", "Call me on the 5th.", "Call me on the 5th of May.", 5, 5),
    ("en", "My rent, the 5th.", "My rent, the 5th of May.", 5, 5),
    ("en", "We join on the 7th.", "We join on the 7th of June.", 7, 6),
    ("en", "You may pay on the 5th.", "You may pay on the 5th of May.", 5, 5),
    ("en", "On the 9th apparel orders close.", "On the 9th of April apparel orders close.", 9, 4),
    ("ar", "نبدأ يوم 5 مع أحمد.", "نبدأ يوم 5 مايو مع أحمد.", 5, 5),
    ("ar", "يوم 5 ما أقدر أجي.", "يوم 5 مايو ما أقدر أجي.", 5, 5),
    ("ar", "الـ meeting يوم 5 مع الـ team.", "الـ meeting يوم 5 مايو مع الـ team.", 5, 5),
    ("ur", "میں 5 کو آؤں گا۔", "میں 5 مئی کو آؤں گا۔", 5, 5),
    ("ur", "میری rent 5 کو ہے۔", "میری rent 5 مئی کو ہے۔", 5, 5),
    ("en", "On the 9th apparel orders close.", "On the 9th of Abril apparel orders close.", 9, 4),
    // The same month, or the same day, stands somewhere else in the line too.
    ("en", "From 9 August to the 12th.", "From 9 August to the 12th of Ogust.", 12, 8),
    ("en", "We start on the 3rd of August and end on the 9th.", "We start on the 3rd of August and end on the 9th of Ogust.", 9, 8),
    ("en", "We start on the 9th and pay on the 9th.", "We start on the 9th and pay on the 9th of Ogust.", 9, 8),
    ("en", "We start on the 9th of August and pay on the 9th.", "We start on the 9th of August and pay on the 9th of Ogust.", 9, 8),
    ("ar", "من 3 أغسطس إلى 9.", "من 3 أغسطس إلى 9 أقصطس.", 9, 8),
    ("ur", "3 اگست کو شروع اور 9 کو ختم۔", "3 اگست کو شروع اور 9 آگسٹ کو ختم۔", 9, 8),
];

#[test]
fn a_word_beside_the_day_that_sounds_like_a_month_is_asked() {
    let mut wrong = Vec::new();
    for (lang, day_alone, with_month, day, month) in A_MONTH {
        for (one, two) in [(day_alone, with_month), (with_month, day_alone)] {
            for (when, hears) in [("in time", with_ear2 as Hears), ("late", with_late_ear2 as Hears)] {
                let facts = both(lang, one, two, hears);
                let is_it = |(state, said): &(State, Vec<String>)| {
                    let (plain, whole) = (format!(" {day}"), format!("date {day}.{month}"));
                    *state == State::Checking && said.len() == 2 && said.contains(&whole) && said.iter().any(|s| s.ends_with(&plain))
                };
                if facts.iter().filter(|f| is_it(f)).count() != 1 {
                    wrong.push(format!("{when}: {one} / {two}: {facts:?}"));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), A_MONTH.len() * 4, wrong.join("\n"));
}

/// Two strange words for two different months are two readings too.
#[test]
fn two_strange_months_that_are_not_one_are_asked() {
    for (lang, one, two) in [("en", "Pay on the 9th of Ogust.", "Pay on the 9th of Oktober."), ("ar", "ادفع يوم 9 أقصطس.", "ادفع يوم 9 سبتمبل."), ("ur", "9 آگسٹ کو دیں۔", "9 اکٹوبر کو دیں۔")] {
        let facts = both(lang, one, two, with_ear2);
        assert!(facts.iter().any(|(state, said)| *state == State::Checking && said.len() == 2), "{one} / {two}: {facts:?}");
    }
}

/// Nothing here says a month in one ear only: the line stays as it was without this rule.
const NO_MONTH: [(&str, &str, &str); 26] = [
    ("en", "On the 5th we start.", "On the 5th, we start."),
    ("en", "Call me on the 5th.", "Call me on the 5th again."),
    ("en", "There are 8 agents here.", "There are 8 agents here"),
    ("en", "We need 3 guests.", "We need 3 guest."),
    ("en", "Bring 9 chairs.", "Bring 9 chairs, driver."),
    ("en", "It is flat 11.", "It is flat number 11."),
    ("en", "Keep server 2 on.", "Keep the server 2 on."),
    ("en", "Pay on the 9th of Ogust.", "Pay on the 9th of Ogust."),
    ("en", "Pay on the 9th of Ogust.", "Pay on the 9th Ogost."),
    ("ar", "نبدأ يوم خمسة بعد الظهر.", "نبدأ يوم خمسة بعد الظهر"),
    ("ar", "نبدأ يوم 5.", "نبدأ يوم 5 بعدين."),
    ("ar", "عندنا 9 أشخاص.", "عندنا 9 أشخاص أكثر."),
    ("ar", "نحتاج 8.", "نحتاج 8 أكثر."),
    ("ar", "ادفع يوم 9 أقصطس.", "ادفع يوم 9 أقصطس."),
    ("ar", "الباب 4 السبت.", "الباب 4 السبت"),
    ("ur", "ہم 5 کو آئیں گے۔", "ہم 5 کو آہستہ آئیں گے۔"),
    ("ur", "فلیٹ 11 ہے۔", "فلیٹ نمبر 11 ہے۔"),
    ("ur", "8 لوگ ہیں۔", "8 لوگ ہیں، ایجنٹ۔"),
    ("ur", "ہمیں 8 چاہیے۔", "ہمیں 8 ایکسٹرا چاہیے۔"),
    ("ur", "شادی 25 ڈیسمبر کو ہے۔", "شادی 25 ڈسمبر کو ہے۔"),
    // Both have heard the month, one of them in its own way.
    ("ar", "التسليم يوم 7 يونيو.", "التسليم يوم 7 اليونيو."),
    ("ar", "التسليم يوم 12 سبتمبر.", "التسليم يوم 12 سبتنبر."),
    ("ur", "شادی 25 دسمبر کو ہے۔", "شادی 25 دیسیمبر کو ہے۔"),
    ("en", "We open on the 20th of September.", "We open on the 20th Septembre."),
    ("ar", "الـ meeting يوم 6.", "الـ meeting يوم 6 مع الـ agent."),
    ("ur", "ٹیم 4 کو آئے گی۔", "ٹیم 4 کو آئے گی، approve کریں۔"),
];

#[test]
fn a_plain_word_beside_a_day_changes_nothing() {
    let mut wrong = Vec::new();
    for (lang, a, b) in NO_MONTH {
        for (one, two) in [(a, b), (b, a)] {
            let facts = both(lang, one, two, with_ear2);
            if facts.iter().any(|(state, said)| *state != State::Clear || said.len() != 1) {
                wrong.push(format!("{one} / {two}: {facts:?}"));
            }
        }
    }
    assert!(wrong.is_empty(), "{} of {}:\n{}", wrong.len(), NO_MONTH.len() * 2, wrong.join("\n"));
}

/// Language, the two ears, the next line, and the reading that it says. The month is only an answer when somebody says it, and never the day of
/// another month.
const ANSWERS: [(&str, &str, &str, &str, Option<usize>); 12] = [
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of Ogust.", "The 14th of August.", Some(1)),
    ("en", "The tenant leaves on the 14th of August.", "The tenant leaves on the 14th.", "The 14th of August.", Some(0)),
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of Ogust.", "The 14th of May.", None),
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of Ogust.", "The 14th.", Some(0)),
    ("ar", "نسلمك الشقة قبل 9.", "نسلمك الشقة قبل تسعة أقصطس.", "تسعة أغسطس.", Some(1)),
    ("ar", "نسلمك الشقة قبل 9.", "نسلمك الشقة قبل تسعة أقصطس.", "تسعة مايو.", None),
    ("ur", "شادی 25 تاریخ کو ہے۔", "شادی 25 دسمبر کو ہے۔", "25 دسمبر۔", Some(1)),
    ("ar", "الـ launch يوم 3.", "الـ launch يوم 3 نوفمبل.", "3 نوفمبر.", Some(1)),
    // The doubt is about the day: then the day alone is enough.
    ("en", "The tenant leaves on January 15.", "The tenant leaves on January 16.", "The 15th.", Some(0)),
    ("en", "The tenant leaves on January 15.", "The tenant leaves on January 16.", "The 16th.", Some(1)),
    ("ar", "نسلمك الشقة يوم 15 يناير.", "نسلمك الشقة يوم 16 يناير.", "يوم 16.", Some(1)),
    ("ur", "شادی 15 جنوری کو ہے۔", "شادی 16 جنوری کو ہے۔", "15 تاریخ۔", Some(0)),
];

#[test]
fn a_question_about_the_month_is_answered_with_the_month() {
    let mut wrong = Vec::new();
    for (lang, one, two, next, wanted) in ANSWERS {
        let hear = |one: &str, two: &str| with_ear2(&job(one, lang, words(one, &[]), &names()), &ear2(two), &names()).facts;
        let open = hear(one, two).into_iter().find(|fact| fact.state == State::Checking).map(|fact| Fact { state: State::Ask, ..fact });
        let got = open.map(|open| answers(&open, next, lang, &hear(next, next), &names()));
        if got != Some(wanted) {
            wrong.push(format!("{one} / {two} -> {next}: wanted {wanted:?}, got {got:?}"));
        }
    }
    assert!(wrong.is_empty(), "{} wrong:\n{}", wrong.len(), wrong.join("\n"));
}
