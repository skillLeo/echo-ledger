//! data/ready.json: every form in every direction, and what must never be turned into a yes.

mod common;

use common::{DIRECTIONS, table, texts};
use madad_core::names::NameList;
use madad_translate::{certain, ready};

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
