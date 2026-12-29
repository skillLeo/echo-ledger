//! Which lines are hard to hear: those with a word that the engine was not sure of. All words here are made up.

use madad_core::hard_to_hear::{Why, hard_to_hear};
use madad_core::settle::NOT_SURE;

const LINES: [&str; 4] = [
    "we can send the whole order before the end of the week",
    "ہم پورا سامان اس ہفتے کے آخر سے پہلے بھیج سکتے ہیں",
    "نقدر نرسل الطلب كامل قبل نهاية الاسبوع ان شاء الله",
    "ہم order کل confirm کریں گے",
];

/// The words of `text`, all as sure as `conf`.
fn said(text: &str, conf: f64) -> Vec<(&str, Option<f64>)> {
    text.split_whitespace().map(|word| (word, Some(conf))).collect()
}

#[test]
fn one_word_that_the_engine_was_not_sure_of_is_enough_without_any_number() {
    for text in LINES {
        assert_eq!(hard_to_hear(said(text, 0.99)), None, "{text}");
        for at in 0..text.split_whitespace().count() {
            // The first word after a breath, the quiet last one, and each between them.
            let mut words = said(text, 0.99);
            words[at].1 = Some(NOT_SURE - 0.01);
            assert_eq!(hard_to_hear(words.clone()), Some(Why::NotSure), "{text}: {at}");
            // As everywhere else, 0.80 is sure.
            words[at].1 = Some(NOT_SURE);
            assert_eq!(hard_to_hear(words), None, "{text}: {at}");
        }
    }
}

#[test]
fn one_word_alone_is_a_line_too() {
    for text in ["no", "نہیں", "لا", "5", "50%"] {
        assert_eq!(hard_to_hear(said(text, 0.5)), Some(Why::NotSure), "{text}");
        assert_eq!(hard_to_hear(said(text, 0.95)), None, "{text}");
    }
}

#[test]
fn a_mark_that_the_engine_was_not_sure_of_is_no_word() {
    let mut words = said("yes , that is right ۔", 0.99);
    words[1].1 = Some(0.2);
    words[5].1 = Some(0.2);
    assert_eq!(hard_to_hear(words), None);
    assert_eq!(hard_to_hear(said(", . ؟ ۔", 0.1)), None, "nothing was said");
    assert_eq!(hard_to_hear([]), None);
}

#[test]
fn an_engine_that_does_not_say_how_sure_it_was_is_never_taken_for_sure() {
    let unknown = |conf: Option<f64>| hard_to_hear(LINES[0].split_whitespace().map(|word| (word, conf)));
    for broken in [None, Some(f64::NAN), Some(f64::INFINITY), Some(-0.1), Some(87.0)] {
        assert_eq!(unknown(broken), Some(Why::NotKnown), "{broken:?}");
    }
    // The mark of the line has a number and no word has one.
    assert_eq!(hard_to_hear([("yes", None), (".", Some(1.0))]), Some(Why::NotKnown));
    // One word without a number among others that have one: those speak for the line, whatever they say.
    for (conf, why) in [(0.99, None), (0.3, Some(Why::NotSure))] {
        let mut words = said(LINES[0], conf);
        words[3].1 = None;
        assert_eq!(hard_to_hear(words), why);
    }
}
