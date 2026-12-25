//! How long one line takes, with 100 names on the list. Ignored by default; run in a release build:
//!     cargo test --release --test speed -- --ignored --nocapture
//! The budget is 1 ms for the slowest line.

mod common;

use std::hint::black_box;
use std::time::{Duration, Instant};

use common::{DIRECTIONS, table, text, texts};
use madad_core::names::{NameIn, NameList};
use madad_translate::{believable, certain, ready};

fn report(what: &str, mut times: Vec<Duration>) {
    times.sort();
    let at = |share: usize| times[(times.len() * share / 100).min(times.len() - 1)].as_secs_f64() * 1000.0;
    println!("{what}: {} lines, half under {:.3} ms, 95 of 100 under {:.3} ms, slowest {:.3} ms", times.len(), at(50), at(95), at(100));
    assert!(at(100) < 1.0, "{what} is over its budget");
}

/// The shortest of five, so that another program on this machine does not count.
fn time(mut work: impl FnMut()) -> Duration {
    (0..5)
        .map(|_| {
            let start = Instant::now();
            work();
            start.elapsed()
        })
        .min()
        .unwrap()
}

#[test]
#[ignore = "times, in a release build"]
fn one_line() {
    let first = ["Tariq", "Rania", "Bilal", "Huda", "Faisal", "Layla", "Omar", "Samira", "Ziad", "Nadia"];
    let family = ["Al Qasimi", "Haddad", "Al Najjar", "Barakat", "Al Shamsi", "Khoury", "Al Tamimi", "Saleh", "Darwish", "Al Marri"];
    let hundred: Vec<NameIn> = (0..100)
        .map(|n| NameIn { id: n.to_string(), kind: Some("person".to_string()), forms: vec![format!("{} {}", first[n % 10], family[n / 10])] })
        .collect();
    let names = NameList::new(&hundred);
    let start = Instant::now();
    black_box((certain("yes", None, "نعم", "en", "ar", &names), ready("yes", "en", "ar")));
    println!("the tables: {:.1} ms, once", start.elapsed().as_secs_f64() * 1000.0);

    let table = table("translation_cases.json");
    let (mut one, mut two) = (Vec::new(), Vec::new());
    for row in table["cases"].as_array().unwrap() {
        let (line, answer, from, to) = (text(row, "source"), text(row, "translation"), text(row, "lang"), text(row, "to"));
        one.push(time(|| {
            black_box(certain(black_box(line), Some(answer), answer, from, to, &names));
        }));
        two.push(time(|| {
            black_box(believable(black_box(line), Some(answer), answer, from, to, &names));
        }));
    }
    report("certain", one);
    report("believable", two);

    let mut times = Vec::new();
    for row in common::table("ready.json")["lines"].as_array().unwrap() {
        for (from, to) in DIRECTIONS {
            for form in texts(&row["said"][from]) {
                times.push(time(|| {
                    black_box(ready(black_box(form), from, to));
                }));
            }
        }
    }
    report("ready", times);
}
