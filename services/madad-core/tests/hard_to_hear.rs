//! Which lines are hard to hear: a word that the engine was not sure of, or talk that is faster than usual. All words here are made up.

use madad_core::hard_to_hear::{Hard, HardToHear, Said};

const NOTHING: Hard = Hard { not_sure: false, not_known: false, fast: false };

/// The words of `text`, one after the other, each `ms` long, all as sure as `conf`.
fn said(text: &str, ms: u64, conf: f64) -> Vec<Said<'_>> {
    let word = |(at, text)| Said { text, start_ms: Some(1_000 + at as u64 * ms), end_ms: Some(1_000 + at as u64 * ms + 60), conf: Some(conf) };
    text.split_whitespace().enumerate().map(word).collect()
}

const EN: &str = "we can send the whole order before the end of the week";
const UR: &str = "ہم پورا سامان اس ہفتے کے آخر سے پہلے بھیج سکتے ہیں";
const AR: &str = "نقدر نرسل الطلب كامل قبل نهاية الاسبوع ان شاء الله";
/// So long is a word of these lines when somebody speaks as people usually do, and so long when they are in a hurry.
const USUAL: [(&str, u64, u64); 3] = [(EN, 300, 200), (UR, 340, 270), (AR, 420, 330)];

#[test]
fn closed_nothing_is_hard_whatever_comes() {
    let mut closed = HardToHear::default();
    for (text, _, fast) in USUAL {
        assert_eq!(closed.line(&said(text, fast, 0.1)), NOTHING);
    }
    let nobody_knows: Vec<Said> = said(EN, 300, 1.0).into_iter().map(|word| Said { conf: None, ..word }).collect();
    assert_eq!(closed.line(&nobody_knows), NOTHING);
}

#[test]
fn one_word_that_the_engine_was_not_sure_of_is_enough_without_any_number() {
    for (text, usual, _) in USUAL {
        let mut person = HardToHear::open();
        let mut words = said(text, usual, 0.99);
        assert_eq!(person.line(&words), NOTHING, "{text}");
        words[4].conf = Some(0.79);
        assert_eq!(person.line(&words), Hard { not_sure: true, ..NOTHING }, "{text}");
        // As everywhere else: 0.80 is sure.
        words[4].conf = Some(0.80);
        assert_eq!(person.line(&words), NOTHING, "{text}");
    }
}

#[test]
fn an_unsure_mark_is_no_unsure_word() {
    let mut person = HardToHear::open();
    let mut words = said("yes , that is right .", 320, 0.99);
    words[1].conf = Some(0.2);
    words[5].conf = Some(0.2);
    assert_eq!(person.line(&words), NOTHING);
}

#[test]
fn an_engine_that_does_not_say_how_sure_it_was_is_never_taken_for_sure() {
    let mut person = HardToHear::open();
    let nobody_knows: Vec<Said> = said(EN, 320, 1.0).into_iter().map(|word| Said { conf: None, ..word }).collect();
    assert_eq!(person.line(&nobody_knows), Hard { not_known: true, ..NOTHING });
    // Broken numbers are no number.
    let broken: Vec<Said> = nobody_knows.iter().map(|word| Said { conf: Some(f64::NAN), ..*word }).collect();
    assert_eq!(person.line(&broken), Hard { not_known: true, ..NOTHING });
    // One word without it among others that have it: those speak for the line.
    let mut one = said(EN, 320, 0.99);
    one[3].conf = None;
    assert_eq!(person.line(&one), NOTHING);
}

#[test]
fn the_very_first_line_of_a_call_can_be_fast_already() {
    for (text, usual, fast) in USUAL {
        assert_eq!(HardToHear::open().line(&said(text, usual, 0.99)), NOTHING, "{text}");
        assert_eq!(HardToHear::open().line(&said(text, fast, 0.99)), Hard { fast: true, ..NOTHING }, "{text}");
    }
}

#[test]
fn somebody_who_speaks_slowly_is_fast_when_they_hurry() {
    let mut slow = HardToHear::open();
    for _ in 0..6 {
        assert_eq!(slow.line(&said(EN, 480, 0.99)), NOTHING);
    }
    // For anybody else this would be usual.
    assert_eq!(slow.line(&said(EN, 320, 0.99)), Hard { fast: true, ..NOTHING });
}

#[test]
fn somebody_who_always_speaks_fast_stays_hard_for_three_hours() {
    let mut hurried = HardToHear::open();
    for line in 0..3_000 {
        assert!(hurried.line(&said(EN, 190, 0.99)).fast, "line {line}");
    }
    // What is kept of a call doesn't grow with it.
    let kept = format!("{hurried:?}").len();
    for _ in 0..3_000 {
        hurried.line(&said(EN, 190, 0.99));
    }
    assert!(format!("{hurried:?}").len() <= kept + 40);
}

#[test]
fn a_pause_in_a_line_does_not_hide_that_it_was_fast_and_makes_no_line_fast() {
    let paused = |ms| {
        let mut words = said(EN, ms, 0.99);
        for word in &mut words[6..] {
            word.start_ms = word.start_ms.map(|at| at + 4_000);
            word.end_ms = word.end_ms.map(|at| at + 4_000);
        }
        words
    };
    assert_eq!(HardToHear::open().line(&paused(190)), Hard { fast: true, ..NOTHING });
    assert_eq!(HardToHear::open().line(&paused(320)), NOTHING);
}

#[test]
fn a_breath_before_the_first_word_does_not_hide_that_the_line_was_fast() {
    // The engine puts the first word where the breath begins, a second before it is said.
    let breath = |ms| {
        let mut words = said(EN, ms, 0.99);
        words[0].start_ms = Some(0);
        words[0].end_ms = Some(60);
        words
    };
    assert_eq!(HardToHear::open().line(&breath(200)), Hard { fast: true, ..NOTHING });
    assert_eq!(HardToHear::open().line(&breath(300)), NOTHING);
}

#[test]
fn two_people_at_once_in_one_line_are_hard() {
    // The engine writes both down as one line: twice as many words in the same time.
    let mut both = said(EN, 300, 0.99);
    both.extend(said("no that is not what they said to us on the phone", 300, 0.99));
    both.sort_by_key(|word| word.start_ms);
    assert_eq!(HardToHear::open().line(&both), Hard { fast: true, ..NOTHING });
}

#[test]
fn nobody_measures_the_speed_of_a_word_or_two() {
    for text in ["yes", "نہیں", "لا", "yes yes", "5"] {
        assert_eq!(HardToHear::open().line(&said(text, 60, 0.99)), NOTHING, "{text}");
    }
    assert_eq!(HardToHear::open().line(&said("no", 60, 0.5)), Hard { not_sure: true, ..NOTHING });
    assert_eq!(HardToHear::open().line(&[]), NOTHING);
}

#[test]
fn times_that_are_missing_or_wrong_make_nobody_fast_and_stop_nothing() {
    let without: Vec<Said> = said(EN, 100, 0.99).into_iter().map(|word| Said { start_ms: None, end_ms: None, ..word }).collect();
    assert_eq!(HardToHear::open().line(&without), NOTHING);
    let same: Vec<Said> = said(EN, 100, 0.99).into_iter().map(|word| Said { start_ms: Some(5_000), end_ms: Some(5_000), ..word }).collect();
    assert_eq!(HardToHear::open().line(&same), NOTHING);
    let mut back = said(EN, 320, 0.99);
    back.reverse();
    assert_eq!(HardToHear::open().line(&back), NOTHING);
    let late: Vec<Said> = said(EN, 320, 0.99).into_iter().map(|word| Said { start_ms: Some(u64::MAX), end_ms: Some(0), ..word }).collect();
    assert_eq!(HardToHear::open().line(&late), NOTHING);
}

#[test]
fn digits_are_as_long_as_the_words_they_are_said_with() {
    // "250,000" is one short word to look at, and two seconds of speech.
    let line = |ms: u64, number_ms: u64| {
        let mut words = said("that makes 250,000 riyals for both", ms, 0.99);
        words[2].end_ms = words[2].start_ms.map(|at| at + number_ms - 60);
        for word in &mut words[3..] {
            word.start_ms = word.start_ms.map(|at| at + number_ms - ms);
            word.end_ms = word.end_ms.map(|at| at + number_ms - ms);
        }
        words
    };
    assert_eq!(HardToHear::open().line(&line(330, 1_900)), NOTHING);
    assert_eq!(HardToHear::open().line(&line(230, 900)), Hard { fast: true, ..NOTHING });
}
