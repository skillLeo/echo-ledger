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

/// "Khan" and "Shah" are short beside "Abdulrahman", and they are two families all the same.
#[test]
fn a_short_last_name_counts_as_much_as_a_long_one() {
    let names = list(&[&["Abdulrahman Khan", "عبدالرحمن خان", "عبدالرحمان خان"], &["Abdullah Shah", "عبدالله شاه", "عبداللہ شاہ"]]);
    for (from, to, line, right, wrong) in [
        ("en", "ar", "Send it to Abdulrahman Khan.", "أرسله لعبدالرحمن خان.", "أرسله لعبدالرحمن شاه."),
        ("ar", "en", "أرسله لعبدالرحمن خان.", "Send it to Abdulrahman Khan.", "Send it to Abdulrahman Shah."),
        ("en", "ur", "Abdullah Shah will call.", "عبداللہ شاہ فون کریں گے۔", "عبداللہ خان فون کریں گے۔"),
        ("ur", "en", "عبداللہ شاہ فون کریں گے۔", "Abdullah Shah will call.", "Abdullah Khan will call."),
        ("ar", "ur", "عبدالله شاه بيتصل.", "عبداللہ شاہ فون کریں گے۔", "عبداللہ خان فون کریں گے۔"),
        ("ur", "ar", "عبداللہ شاہ فون کریں گے۔", "عبدالله شاه بيتصل.", "عبدالله خان بيتصل."),
    ] {
        assert_eq!(fault(line, None, right, from, to, &names), None, "{line} | {right}");
        assert_eq!(fault(line, None, wrong, from, to, &names), Some("name"), "{line} | {wrong}");
    }
}

/// A name of many words is found in pieces, and one that was said two times may be a "he" the second time.
#[test]
fn a_right_full_name_has_no_mark() {
    let names = list(&[
        &["Fahad bin Saeed Al Ketbi", "فهد بن سعيد الكتبي", "فہد بن سعید الکتبی"],
        &["George Wright", "جورج رايت", "جارج رائٹ"],
        &["Ahmed Khan", "أحمد خان", "احمد خان"],
        // One word in one language and two in another one.
        &["Abu Dhabi", "أبوظبي", "أبو ظبي", "ابوظہبی"],
        &["BrightDesk", "برايت ديسك", "برائٹ ڈیسک"],
    ]);
    for (en, ar, ur) in [
        ("The paper goes to Abu Dhabi.", "الورقة تروح أبوظبي.", "کاغذ ابوظہبی جائے گا۔"),
        ("The paper goes to Abu Dhabi.", "الورقة تروح أبو ظبي.", "کاغذ ابوظہبی جائے گا۔"),
        ("BrightDesk called.", "برايت ديسك اتصلت.", "برائٹ ڈیسک نے فون کیا۔"),
        ("Fahad bin Saeed Al Ketbi called.", "فهد بن سعيد الكتبي اتصل.", "فہد بن سعید الکتبی نے فون کیا۔"),
        ("George Wright is here.", "جورج رايت هنا.", "جارج رائٹ یہاں ہیں۔"),
        ("Ahmed Khan is here and Ahmed will sign.", "أحمد خان هنا وهو سيوقع.", "احمد خان یہاں ہیں اور وہ دستخط کریں گے۔"),
    ] {
        let all = [("en", en), ("ar", ar), ("ur", ur)];
        for (from, line) in all {
            for (to, right) in all.into_iter().filter(|(to, _)| *to != from) {
                assert_eq!(fault(line, None, right, from, to, &names), None, "{line} | {right}");
            }
        }
    }
}
