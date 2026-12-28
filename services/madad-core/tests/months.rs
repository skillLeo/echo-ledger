//! A month that only one ear heard: two readings when a line is settled, and one day for everything else that compares two texts.

use madad_core::key_facts::compare;
use madad_core::settle::{State, settle};

const LINES: [(&str, &str, &str, [&str; 2]); 5] = [
    ("en", "The tenant leaves on the 14th.", "The tenant leaves on the 14th of August.", ["14", "14-8"]),
    ("ar", "العقد يخلص يوم 12.", "العقد يخلص يوم 12 سبتمبر.", ["12", "12-9"]),
    ("ar", "الـ handover يوم 18.", "الـ handover يوم 18 August.", ["18", "18-8"]),
    ("ur", "شادی 25 تاریخ کو ہے۔", "شادی 25 دسمبر کو ہے۔", ["25", "25-12"]),
    ("ur-Latn", "Shaadi 25 tareekh ko hai.", "Shaadi 25 December ko hai.", ["25", "25-12"]),
];

/// Kind and value of both sides of each doubt.
fn doubts(one: &str, two: &str, lang: &str) -> Vec<[Option<String>; 2]> {
    let settled = settle(one, Some(two), lang, &[], None, None);
    assert!(settled.facts.iter().all(|row| row.state != State::Clear) || settled.doubts.is_empty(), "{one} / {two}");
    settled.doubts.iter().map(|doubt| [&doubt.first, &doubt.second].map(|fact| fact.as_ref().map(|fact| fact.value.py_str()))).collect()
}

#[test]
fn a_month_of_one_ear_is_a_doubt_of_the_line() {
    for (lang, alone, month, [day, date]) in LINES {
        let [day, date] = [day, date].map(|value| Some(value.to_owned()));
        assert_eq!(doubts(alone, month, lang), [[day.clone(), date.clone()]], "{alone} / {month}");
        assert_eq!(doubts(month, alone, lang), [[date, day]], "{month} / {alone}");
        for same in [alone, month] {
            assert!(doubts(same, same, lang).is_empty(), "{same}");
        }
    }
}

#[test]
fn a_month_that_moved_is_a_doubt_about_both_days() {
    let some = |value: &str| Some(value.to_owned());
    let (one, two) = ("Pay on the 9th of August, 12th.", "Pay on the 9th, 12th of August.");
    assert_eq!(doubts(one, two, "en"), [[some("9-8"), some("9")], [some("12"), some("12-8")]]);
    assert_eq!(doubts(two, one, "en"), [[some("9"), some("9-8")], [some("12-8"), some("12")]]);
}

/// A translation may leave the month out, and a deal about the 14th is the one of 14 August.
#[test]
fn everywhere_else_it_is_one_day() {
    for (lang, alone, month, _) in LINES {
        for (one, two) in [(alone, month), (month, alone)] {
            assert!(compare(one, two, Some(lang), None).is_empty(), "{one} / {two}");
        }
    }
}

/// Language, the date with its year, the same date without it.
const YEARS: [(&str, &str, &str); 4] = [
    ("en", "Pay on 21 August 2026.", "Pay on 21 August."),
    ("en", "Pay on 21/8/2026.", "Pay on 21 August."),
    ("ar", "العرض لين 21 أغسطس 2026 ثابت.", "العرض لين 21 أغسطس ثابت."),
    ("ur", "21 اگست 2026 تک دے دیں۔", "21 اگست تک دے دیں۔"),
];

#[test]
fn a_year_of_one_ear_is_a_doubt_of_the_line_and_nowhere_else() {
    for (lang, year, none) in YEARS {
        let date = Some("21-8".to_owned());
        for (one, two) in [(year, none), (none, year)] {
            assert_eq!(doubts(one, two, lang), [[date.clone(), date.clone()]], "{one} / {two}");
            assert!(compare(one, two, Some(lang), None).is_empty(), "{one} / {two}");
        }
        for same in [year, none] {
            assert!(doubts(same, same, lang).is_empty(), "{same}");
        }
    }
    assert!(doubts("Pay on 21/8/2026.", "Pay on 21 August 2026.", "en").is_empty(), "one year, written in two ways");
}
