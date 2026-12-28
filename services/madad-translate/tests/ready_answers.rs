//! data/ready.json: every form in every direction, and what must never be turned into a yes.

mod common;

use common::{DIRECTIONS, table, texts};
use madad_core::names::NameList;
use madad_translate::{certain, ready, ready_for};

#[test]
fn every_form_in_every_direction() {
    let table = table("ready.json");
    let none = NameList::new(&[]);
    let mut forms = 0;
    for row in table["lines"].as_array().unwrap() {
        let id = row["id"].as_str().unwrap();
        for (from, to) in DIRECTIONS {
            let want = row["write"][to].as_str().unwrap();
            for form in texts(&row["said"][from]) {
                forms += 1;
                for line in [form.to_string(), format!("{form}."), format!("  {}! ", form.to_uppercase())] {
                    assert_eq!(ready(&line, from, to), Some(want), "{id} {from}-{to}");
                }
                assert!(certain(form, None, want, from, to, &none), "{id} {from}-{to}: the check does not believe {form:?}");
            }
        }
    }
    assert!(forms > 500, "{forms}");
}

/// "How are you?" is another sentence to a woman, and "sorry" another word from one. Only what our user has said changes it.
#[test]
fn a_ready_line_has_the_form_of_the_one_who_speaks_and_of_the_one_who_hears_it() {
    let none = NameList::new(&[]);
    let rows = [
        ("How are you?", "en", "ur", [false, true], "آپ کیسی ہیں؟"),
        ("كيف حالك؟", "ar", "ur", [false, true], "آپ کیسی ہیں؟"),
        ("How are you?", "en", "ar", [false, true], "كيف حالك؟"),
        ("Can you hear me?", "en", "ur", [false, true], "کیا آپ مجھے سن سکتی ہیں؟"),
        ("Can you hear me?", "en", "ar", [false, true], "هل تسمعينني؟"),
        ("کیا آپ مجھے سن سکتے ہیں؟", "ur", "ar", [false, true], "هل تسمعينني؟"),
        ("Sorry.", "en", "ar", [true, false], "آسفة"),
        ("معذرت", "ur", "ar", [true, false], "آسفة"),
        ("Sorry.", "en", "ur", [true, false], "معذرت"),
    ];
    for (line, from, to, forms, want) in rows {
        assert_eq!(ready_for(line, from, to, forms), Some(want), "{line} {to}");
        assert!(certain(line, None, want, from, to, &none), "{line} {to}: the check does not believe it");
        // The other one's form says nothing here, and without a form all is as before.
        let [by, to_whom] = forms;
        assert_eq!(ready_for(line, from, to, [to_whom, by]), ready(line, from, to), "{line} {to}");
        assert_eq!(ready_for(line, from, to, [false, false]), ready(line, from, to), "{line} {to}");
    }
    assert_eq!(ready_for("Yes?", "en", "ur", [true, true]), None);
}

#[test]
fn nothing_else_is_ready() {
    for (line, from) in [
        ("Yes, but", "en"),
        ("Yes, but not today", "en"),
        ("Let me see", "en"),
        ("Yes?", "en"),
        ("No?", "en"),
        ("Okay, so the price is", "en"),
        ("Sure", "en"),
        ("Done", "en"),
        ("نعم، لكن", "ar"),
        ("خلاص", "ar"),
        ("خلنا نشوف", "ar"),
        ("نعم؟", "ar"),
        ("تم", "ar"),
        ("ہاں، لیکن", "ur"),
        ("اچھا", "ur"),
        ("جی", "ur"),
        ("دیکھتے ہیں", "ur"),
        ("haan, lekin", "ur-Latn"),
        ("acha", "ur-Latn"),
        ("dekhte hain", "ur-Latn"),
        ("", "en"),
        ("…", "ar"),
    ] {
        for to in ["en", "ar", "ur"] {
            assert_eq!(ready(line, from, to), None, "{from}-{to}");
        }
    }
    assert_eq!(ready("yes", "hi", "en"), None);
    assert_eq!(ready("yes", "en", "fr"), None);
}

#[test]
fn god_willing_is_never_a_yes() {
    for (line, from) in [("إن شاء الله", "ar"), ("ان شاء اللہ", "ur"), ("inshallah", "ur-Latn"), ("Inshallah", "en")] {
        for (to, want) in [("en", "God willing"), ("ar", "إن شاء الله"), ("ur", "ان شاء اللہ")] {
            assert_eq!(ready(line, from, to), Some(want));
        }
    }
}
