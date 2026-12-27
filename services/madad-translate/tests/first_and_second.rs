//! "The first payment" and "the second payment" are two payments, and no number stands there that could be compared. All invented.

use madad_core::names::NameList;
use madad_translate::fault;

/// English, Arabic, Urdu, Urdu in Latin letters.
const ROWS: [[&str; 4]; 4] = [
    ["The first payment is on Monday.", "الدفعة الأولى يوم الاثنين.", "پہلی ادائیگی پیر کو ہے۔", "Pehli payment peer ko hai."],
    ["The second payment is on Monday.", "الدفعة الثانية يوم الاثنين.", "دوسری ادائیگی پیر کو ہے۔", "Doosri payment peer ko hai."],
    ["The third payment is on Monday.", "الدفعة الثالثة يوم الاثنين.", "تیسری ادائیگی پیر کو ہے۔", "Teesri payment peer ko hai."],
    ["The last payment is on Monday.", "الدفعة الأخيرة يوم الاثنين.", "آخری ادائیگی پیر کو ہے۔", "Aakhri payment peer ko hai."],
];
const LANGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

fn is(line: &str, from: &str, answer: &str, to: &str) -> Option<&'static str> {
    fault(line, None, answer, from, to, &NameList::new(&[]))
}

#[test]
fn another_payment_is_marked_in_every_direction() {
    let mut bad = Vec::new();
    for (a, from) in LANGS.iter().enumerate() {
        for (b, to) in LANGS.iter().enumerate().take(3).filter(|(b, _)| *b != a && !(a == 3 && *b == 2)) {
            for (n, said) in ROWS.iter().enumerate() {
                for (m, shown) in ROWS.iter().enumerate() {
                    let found = is(said[a], from, shown[b], to);
                    bad.extend((found.is_some() != (n != m)).then(|| format!("{from}-{to} {} | {}: {found:?}", said[a], shown[b])));
                }
            }
        }
    }
    assert!(bad.is_empty(), "{bad:#?}");
}

#[test]
fn a_second_that_is_no_number_and_a_first_in_other_words_stay_right() {
    for (from, to, line, right) in [
        ("en", "ar", "Wait a second.", "انتظر ثانية."),
        ("en", "ur", "Give me a second.", "ایک سیکنڈ دیں۔"),
        ("en", "ar", "First we sign, then we pay.", "نوقع أول، وبعدين ندفع."),
        ("en", "ur", "First we sign, then we pay.", "پہلے ہم دستخط کریں گے، پھر ادائیگی کریں گے۔"),
        ("ar", "en", "عندك لون ثاني؟", "Do you have another colour?"),
        ("ur", "en", "دوسرا رنگ دکھائیں۔", "Show me another colour."),
        ("ar", "en", "شفته آخر مرة يوم الأحد.", "I last saw him on Sunday."),
        ("en", "ar", "We met last week.", "التقينا الأسبوع الماضي."),
        ("en", "ur", "We met last week.", "ہم پچھلے ہفتے ملے تھے۔"),
        ("ar", "en", "هذي أول وآخر مرة.", "This is the first and the last time."),
        ("en", "ar", "The down payment comes first.", "الدفعة المقدمة قبل كل شي."),
        ("ar", "ur", "الدور الثاني فاضي.", "دوسری منزل خالی ہے۔"),
    ] {
        assert_eq!(is(line, from, right, to), None, "{line} | {right}");
    }
}
