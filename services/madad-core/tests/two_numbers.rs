//! One sound with two numbers: صبح تین لاکھ is 300,000, or سوا تین لاکھ, 325,000. Both ears may write the same and be wrong, so the line is a question with
//! both numbers, and none of them is ever put in place of the other one.

use madad_core::settle::{State, settle};
use madad_core::value::Value;

/// The number of each ear at the only number of the line, and whether it is clear.
fn numbers(ear1: &str, ear2: &str, lang: &str) -> (bool, Option<f64>, Option<f64>) {
    let settled = settle(ear1, Some(ear2), lang, &[], None, None);
    let counts = |kind: &str| matches!(kind, "amount" | "number");
    let found: Vec<_> = settled.facts.iter().filter(|row| row.ear1.as_ref().or(row.ear2.as_ref()).is_some_and(|f| counts(&f.kind))).collect();
    let [row] = found.as_slice() else { panic!("one number in {ear1} / {ear2}: {}", found.len()) };
    let value = |f: &Option<madad_core::key_facts::Fact>| f.as_ref().and_then(|f| match f.value {
        Value::Num(v) => Some(v),
        Value::Str(_) => None,
    });
    (row.state == State::Clear, value(&row.ear1), value(&row.ear2))
}

#[test]
fn two_ears_that_wrote_the_same_have_both_readings() {
    for (lang, line, heard, other) in [
        ("ur", "کیا آپ صبح تین لاکھ روپے دیں گے؟", 300_000.0, 325_000.0),
        ("ur", "کل صبح دو سو روپے ملے تھے۔", 200.0, 225.0),
        ("ur", "آج صبح ہزار روپے لیے تھے۔", 1_000.0, 1_250.0),
        ("ur", "آج صبح کروڑ روپے کا سودا ہوا ہے۔", 10_000_000.0, 12_500_000.0),
        ("ur", "کل صبح سو لوگ آئے تھے۔", 100.0, 125.0),
        ("ur", "ایک ڈبے کے سوا سو روپے لگیں گے۔", 100.0, 125.0),
        ("ur", "ڈبے کے سوا لاکھ روپے لگیں گے۔", 125_000.0, 100_000.0),
        ("ur", "قیمت سو لاکھ روپے ہے۔", 10_000_000.0, 125_000.0),
        ("ur", "قیمت سالے سات سو روپے ہے۔", 700.0, 750.0),
        ("ur", "قیمت ڈیل ہزار روپے ہے۔", 1_000.0, 1_500.0),
        // a quarter of the million that was said, and no quarter of a lakh
        ("ur", "کل صبح دو ملین روپے ملے تھے۔", 2_000_000.0, 2_250_000.0),
        ("ur", "کل صبح دو سو ملین روپے ملے تھے۔", 200_000_000.0, 225_000_000.0),
        ("ur", "کل صبح ایک بلین روپے ملے تھے۔", 1_000_000_000.0, 1_250_000_000.0),
        ("ur", "قیمت سالے دو ملین روپے ہے۔", 2_000_000.0, 2_500_000.0),
        ("ur", "کل صبح بیس لاکھ روپے ملے تھے۔", 2_000_000.0, 2_025_000.0),
        ("ur-Latn", "Aap kal subah teen lakh rupay dein ge.", 300_000.0, 325_000.0),
        ("ur-Latn", "Kal subah do million rupay mile.", 2_000_000.0, 2_250_000.0),
        ("ar", "السعر 204 درهم.", 204.0, 225.0),
        ("ar", "السعر 2,004 ريال.", 2_004.0, 2_250.0),
        ("ar", "السعر 5 ملايين و 4 درهم.", 5_000_004.0, 5_250_000.0),
        ("ar", "السعر 100.4 درهم.", 100.4, 125.0),
        ("ar", "السعر 2000 ونص ريال.", 2_000.5, 2_500.0),
        ("ar", "السعر 1,000.5 ريال.", 1_000.5, 1_500.0),
        ("ar", "السعر 3,000 إلا ربع دولار.", 2_999.75, 2_750.0),
        ("ar", "السعر مية ونص درهم.", 100.5, 150.0),
    ] {
        assert_eq!(numbers(line, line, lang), (false, Some(heard), Some(other)), "{line}");
    }
}

#[test]
fn the_two_ears_differ_in_it_and_nobody_takes_one_of_them() {
    let (subah, sawa) = ("کیا آپ صبح تین لاکھ روپے دیں گے؟", "کیا آپ سوا تین لاکھ روپے دیں گے؟");
    assert_eq!(numbers(subah, sawa, "ur"), (false, Some(300_000.0), Some(325_000.0)));
    assert_eq!(numbers(sawa, subah, "ur"), (false, Some(325_000.0), Some(300_000.0)));
    assert_eq!(numbers("السعر ألفين وربع ريال.", "السعر 2,004 ريال.", "ar"), (false, Some(2_250.0), Some(2_004.0)));
    // seven thirty is 730 and 7.30: a question with both, also when the other ear wrote it with its coin
    assert_eq!(numbers("The price is seven thirty.", "The price is 7.30.", "en"), (false, Some(730.0), Some(7.3)));
    assert_eq!(numbers("It costs 9.50 dollars.", "It costs nine fifty dollars.", "en"), (false, Some(9.5), Some(950.0)));
    assert_eq!(numbers("The price is seven thirty.", "The price is 730.", "en"), (true, Some(730.0), Some(730.0)));
    for (lang, words, dots, whole, small) in [
        ("en", "The price is one twenty.", "The price is 1.20.", 120.0, 1.2),
        ("en", "It costs two fifty dollars.", "It costs 2.50 dollars.", 250.0, 2.5),
        ("ar", "السعر سبعمية وثلاثين درهم.", "السعر 7.30 درهم.", 730.0, 7.3),
        ("ar", "السعر ميتين وخمسين درهم.", "السعر 2.50 درهم.", 250.0, 2.5),
        ("ur", "قیمت سات سو تیس روپے ہے۔", "قیمت 7.30 روپے ہے۔", 730.0, 7.3),
        ("ur", "قیمت ڈھائی سو روپے ہے۔", "قیمت 2.50 روپے ہے۔", 250.0, 2.5),
    ] {
        assert_eq!(numbers(words, dots, lang), (false, Some(whole), Some(small)), "{words}");
        assert_eq!(numbers(dots, words, lang), (false, Some(small), Some(whole)), "{dots}");
    }
}

/// "8 و40,000" is 48,000 and "48. 000" too: when both ears cut a number in two, no piece of it is sure.
#[test]
fn no_piece_of_a_number_that_was_cut_in_two_is_clear() {
    for (lang, line) in [
        ("ar", "السعر 8 و40,000 درهم."),
        ("ar", "السعر 8 و 40 ألف."),
        ("ar", "السعر 3 و100,000 درهم."),
        ("ar", "السعر 100 و3,000 درهم."),
        ("ar", "السعر 100 و8 و40,000 درهم."),
        ("ar", "السعر 100 و40 درهم."),
        ("ar", "السعر 48. 000 درهم."),
        ("ar", "السعر 48 .000 درهم."),
        ("en", "The price is 48. 000 dollars."),
        ("ur", "قیمت 48. 000 روپے ہے۔"),
    ] {
        let settled = settle(line, Some(line), lang, &[], None, None);
        let sure: Vec<_> = settled.facts.iter().filter(|row| row.state == State::Clear).filter_map(|row| row.ear1.as_ref()).map(|f| f.value.clone()).collect();
        assert!(sure.is_empty() && !settled.facts.is_empty(), "{line}: {sure:?}");
    }
    assert_eq!(numbers("السعر 48, 000 درهم.", "السعر 48, 000 درهم.", "ar"), (true, Some(48_000.0), Some(48_000.0)));
    // beside the whole number the pieces are one question
    assert_eq!(numbers("السعر 8 و40,000 درهم.", "السعر 48,000 درهم.", "ar"), (false, Some(40_000.0), Some(48_000.0)));
    // an ear that wrote it whole answers what the pieces are
    assert_eq!(numbers("السعر 100 و40 درهم.", "السعر 140 درهم.", "ar"), (true, Some(140.0), Some(140.0)));
    assert_eq!(numbers("السعر 200 و50 ألف درهم الآن.", "السعر 250,000 درهم الآن.", "ar"), (true, Some(250_000.0), Some(250_000.0)));
    // eight people, a plot, a day, a meeting: the first number has its own thing
    for line in ["عندنا 8 موظفين و40,000 درهم.", "قطعة 8 و60 ألف درهم.", "ندفع في 7 و20 ألف درهم.", "الاجتماع 4 و20 ألف درهم.", "بكرة 4 و20 ألف درهم."] {
        let two = settle(line, Some(line), "ar", &[], None, None);
        assert!(two.facts.len() >= 2 && two.facts.iter().all(|row| row.state == State::Clear), "{line}: {:?}", two.facts);
    }
}

/// The number in two pieces has its own question; here it only counts that it is one.
#[test]
fn a_quarter_or_a_half_written_apart_is_never_clear() {
    for line in ["السعر 200 و4 درهم.", "السعر 3,000 و5 دولار.", "السعر 1,000,000 و5 درهم.", "السعر 3,005 دولار."] {
        let settled = settle(line, Some(line), "ar", &[], None, None);
        let sure: Vec<_> = settled.facts.iter().filter(|row| row.state == State::Clear).filter_map(|row| row.ear1.as_ref()).map(|f| f.value.clone()).collect();
        assert!(sure.is_empty(), "{line}: {sure:?}");
    }
}

#[test]
fn a_morning_a_four_and_a_price_that_are_nothing_else_stay_clear() {
    for (lang, line, value) in [
        ("ur", "میں صبح آؤں گا، تین لاکھ روپے لاؤں گا۔", 300_000.0),
        ("ur", "قیمت سوا تین لاکھ روپے ہے۔", 325_000.0),
        ("ur", "صبح 9:30 بجے 500 روپے ملے۔", 500.0),
        ("en", "The price is two-fifty a month.", 250.0),
        ("en", "The rent is two fifty a week.", 250.0),
        ("ar", "السعر ميتين وأربعة درهم.", 204.0),
        ("ar", "السعر ألف وخمسة درهم.", 1_005.0),
        ("ar", "السعر 100.50 درهم.", 100.5),
        ("ar", "السعر 1,504 درهم.", 1_504.0),
        ("ar", "السعر مية درهم ونص.", 100.5),
        ("ar", "السعر ألفين ونص درهم.", 2_500.0),
    ] {
        assert_eq!(numbers(line, line, lang), (true, Some(value), Some(value)), "{line}");
    }
}
