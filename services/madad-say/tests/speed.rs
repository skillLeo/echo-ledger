//! One check takes less than 2 ms: `cargo test --release --test speed -- --ignored --nocapture`

use std::collections::BTreeMap;
use std::time::{Duration, Instant};

use madad_say::{Allowed, Card, Lang, Rule, Sentence, check, ready};
use serde_json::json;

/// The fastest of so many runs: the rest is the other work of this machine.
const RUNS: usize = 30;

/// As many rules as a call can have, of every kind that has a day, an hour, a length or a number, each with words of its own.
fn fifty_rules() -> Vec<Rule> {
    let value = |i: u32| match i % 7 {
        0 => json!({"kind": "date", "value": {"day": 1 + i % 28, "month": 5, "year": 2031}}),
        1 => json!({"kind": "date", "value": {"day": 1 + i % 28, "month": 5}}),
        2 => json!({"kind": "month", "value": 5}),
        3 => json!({"kind": "time", "value": {"min": 60 + i, "half": "am"}}),
        4 => json!({"kind": "percent", "value": 60.5 + f64::from(i)}),
        5 => json!({"kind": "duration", "value": 400 + i, "unit": "day"}),
        _ => json!({"kind": "amount", "value": 7000 + i, "unit": "SAR"}),
    };
    let rule = |i: u32| json!({"op": "never", "topic": "t-website", "value": value(i), "text": format!("we'll never tell anybody about number {} of this long list", 7000 + i)});
    serde_json::from_value((0..50).map(rule).collect()).unwrap()
}

#[test]
#[ignore = "only a release build is as fast as the app"]
fn one_check_takes_less_than_two_milliseconds() {
    let file: serde_json::Value = serde_json::from_str(include_str!("cards.json")).unwrap();
    let today = file["today"].as_str().unwrap();
    let cards: BTreeMap<String, Card> = serde_json::from_value(file["cards"].clone()).unwrap();
    // A number that no sentence has: then the whole check runs, and all four languages are read for the rule.
    let rules: Vec<Rule> = serde_json::from_value(json!([{"op": "at_least", "value": {"kind": "amount", "value": 7777, "unit": "SAR"}}])).unwrap();

    let first = Instant::now();
    let _ = check(&Sentence::new(Lang::En, "Which day is good for you?"), &Allowed::new(today), &rules);
    println!("the first check, with all tables: {:?}", first.elapsed());

    for (what, rules, most) in [("one rule", rules, 0), ("fifty rules", fifty_rules(), 200)] {
        let (mut times, mut told) = (Vec::new(), 0);
        for (name, card) in &cards {
            for (speak, read) in [(Lang::En, Lang::Ar), (Lang::Ar, Lang::Ur), (Lang::Ur, Lang::En)] {
                for r in ready(card, speak, read, today) {
                    let allowed = Allowed::new(today).card(card);
                    let one = || {
                        let start = Instant::now();
                        let shown = check(&r.say, &allowed, &rules).is_ok();
                        (start.elapsed(), shown)
                    };
                    // A sentence that tells one of the rules is refused at once: only a check that runs to its end is measured.
                    if !one().1 {
                        told += 1;
                        continue;
                    }
                    times.push(((0..RUNS).map(|_| one().0).min().unwrap(), format!("{name} {} {}", r.key, speak.code())));
                }
            }
        }
        times.sort();
        let slowest = times.last().unwrap();
        println!("{what}: {} sentences with their meaning, half of them below {:?}; {told} tell a rule", times.len(), times[times.len() / 2].0);
        println!("the slowest ones: {:?}", times.iter().rev().take(5).collect::<Vec<_>>());
        assert!(slowest.0 < Duration::from_millis(2), "{what}: {slowest:?}");
        assert!(told <= most, "{what}: {told} sentences are not measured");
    }
}
