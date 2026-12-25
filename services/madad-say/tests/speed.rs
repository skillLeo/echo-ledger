//! One check takes less than 2 ms: `cargo test --release --test speed -- --ignored --nocapture`

use std::collections::BTreeMap;
use std::time::{Duration, Instant};

use madad_say::{Allowed, Card, Lang, Rule, Sentence, check, ready};

/// The fastest of so many runs: the rest is the other work of this machine.
const RUNS: usize = 30;

#[test]
#[ignore = "only a release build is as fast as the app"]
fn one_check_takes_less_than_two_milliseconds() {
    let file: serde_json::Value = serde_json::from_str(include_str!("cards.json")).unwrap();
    let today = file["today"].as_str().unwrap();
    let cards: BTreeMap<String, Card> = serde_json::from_value(file["cards"].clone()).unwrap();
    // A number that no sentence has: then the whole check runs, and all four languages are read for the rule.
    let rules: Vec<Rule> = serde_json::from_value(serde_json::json!([{"op": "at_least", "value": {"kind": "amount", "value": 7777, "unit": "SAR"}}])).unwrap();

    let first = Instant::now();
    let _ = check(&Sentence::new(Lang::En, "Which day is good for you?"), &Allowed::new(today), &rules);
    println!("the first check, with all tables: {:?}", first.elapsed());

    let mut times = Vec::new();
    for (name, card) in &cards {
        for (speak, read) in [(Lang::En, Lang::Ar), (Lang::Ar, Lang::Ur), (Lang::Ur, Lang::En)] {
            for r in ready(card, speak, read, today) {
                let allowed = Allowed::new(today).card(card);
                let one = || {
                    let start = Instant::now();
                    assert!(check(&r.say, &allowed, &rules).is_ok(), "{name}: {}", r.say.text());
                    start.elapsed()
                };
                times.push(((0..RUNS).map(|_| one()).min().unwrap(), format!("{name} {} {}", r.key, speak.code())));
            }
        }
    }
    times.sort();
    let slowest = times.last().unwrap();
    println!("{} sentences with their meaning: half of them below {:?}", times.len(), times[times.len() / 2].0);
    println!("the slowest ones: {:?}", times.iter().rev().take(5).collect::<Vec<_>>());
    assert!(slowest.0 < Duration::from_millis(2), "{slowest:?}");
}
