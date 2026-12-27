//! The list of a person's file holds full names. A name of two words is there only when both of its words are.

use madad_core::names::{NameIn, NameList};
use madad_translate::fault;

fn list(names: &[&[&str]]) -> NameList {
    let one = |(n, forms): (usize, &&[&str])| NameIn { id: format!("n{n}"), kind: Some("person".into()), forms: forms.iter().map(|form| form.to_string()).collect() };
    NameList::new(&names.iter().enumerate().map(one).collect::<Vec<_>>())
}

#[test]
fn a_name_of_two_words_with_another_word_is_another_name() {
    let names = list(&[&["Ahmed Khan", "أحمد خان", "احمد خان"], &["Khalid Mansoori", "خالد المنصوري", "خالد منصوری"]]);
    let (en, ar, ur) = (
        ["Send the contract to Ahmed Khan.", "Send the contract to Ahmed Ali.", "Khalid Mansoori is coming on Monday.", "Fahad Mansoori is coming on Monday."],
        ["أرسل العقد لأحمد خان.", "أرسل العقد لأحمد علي.", "خالد المنصوري جاي يوم الاثنين.", "فهد المنصوري جاي يوم الاثنين."],
        ["احمد خان کو معاہدہ بھیج دیں۔", "احمد علی کو معاہدہ بھیج دیں۔", "خالد منصوری پیر کو آ رہے ہیں۔", "فہد منصوری پیر کو آ رہے ہیں۔"],
    );
    let mut bad = Vec::new();
    for (from, said) in [("en", en), ("ar", ar), ("ur", ur)] {
        for (to, answer) in [("en", en), ("ar", ar), ("ur", ur)].into_iter().filter(|(to, _)| *to != from) {
            for n in [0, 2] {
                for (text, must) in [(answer[n], None), (answer[n + 1], Some("name"))] {
                    let is = fault(said[n], None, text, from, to, &names);
                    bad.extend((is != must).then(|| format!("{from}-{to} {} | {text}: {is:?}", said[n])));
                }
            }
        }
    }
    assert!(bad.is_empty(), "{bad:#?}");
}

/// People say one of the two words, and a name is not written with as many letters everywhere.
#[test]
fn one_word_of_a_name_and_other_spellings_stay_right() {
    let names = list(&[&["Ahmed Khan", "أحمد خان", "احمد خان"], &["Abdulrahman Al Futtaim", "عبد الرحمن الفطيم", "عبدالرحمان الفطیم"], &["Mohammed Yusuf", "محمد يوسف", "محمد یوسف"]]);
    for (from, to, line, right) in [
        ("en", "ar", "Ask Ahmed about the paper.", "اسأل أحمد عن الورقة."),
        ("en", "ur", "Khan will sign on Monday.", "خان پیر کو دستخط کریں گے۔"),
        ("ar", "en", "عبدالرحمن الفطيم وقع العقد.", "Abdul Rahman Al-Futtaim signed the contract."),
        ("ur", "en", "محمد یوسف کل آئیں گے۔", "Muhammad Yousuf will come tomorrow."),
        ("ar", "ur", "محمد يوسف موافق.", "محمد یوسف راضی ہیں۔"),
    ] {
        assert_eq!(fault(line, None, right, from, to, &names), None, "{line} | {right}");
    }
}
