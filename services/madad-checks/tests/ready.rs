//! The first line of a call is as fast as every other one once the lists of words are read. Alone in this file: a list is read
//! once for as long as the program runs, so another test in it would have read them already.

mod talk;

use std::time::{Duration, Instant};

use madad_checks::{Look, Step, ready};
use talk::{answer, line, open_call};

/// How long this line takes as the first one of a call, with the answer of the first look.
fn first_line(text: &str) -> Duration {
    let mut checks = open_call();
    let said = line("them-1", 4_000, text);
    let from = Instant::now();
    if let (Step::Look(id), _) = checks.line(&said) {
        checks.look(&id, Look::new(answer("offer", &[("f1", "t-website")])));
    }
    from.elapsed()
}

#[test]
fn the_first_line_does_not_wait_for_the_lists() {
    let texts = [
        "The website is 4,000 riyals until Monday evening.",
        "الموقع بـ 4,000 ريال لحد يوم الاثنين.",
        "ویب سائٹ پیر تک 4,000 ریال کی ہے۔",
        "Website somvaar tak 4,000 riyal ki hai.",
    ];
    let from = Instant::now();
    ready();
    let reading = from.elapsed();
    let from = Instant::now();
    ready();
    let again = from.elapsed();

    let first: Duration = texts.into_iter().map(first_line).sum();
    let later: Duration = (0..20).map(|_| texts.into_iter().map(first_line).sum()).min().expect("twenty times");
    println!("the lists: {reading:?}, once more: {again:?}. The first four lines: {first:?}, the same later: {later:?}");
    // Another program may take the processor away for a moment, so this is measured against the lists and not against a clock.
    assert!(again < reading / 10, "read a second time: {again:?} of {reading:?}");
    assert!(first.saturating_sub(later) < reading / 5, "the first four lines took {first:?}, later {later:?}, and the lists {reading:?}");
}
