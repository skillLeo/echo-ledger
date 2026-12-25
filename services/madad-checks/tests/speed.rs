//! How long the checks take for one line: a long call, a file with a hundred topics, and a deal in every second line. Ignored by
//! default; run in a release build:
//!     cargo test --release --test speed -- --ignored --nocapture
//! The budget is under 1 ms a line, the slowest line included.

mod talk;

use std::time::{Duration, Instant};

use madad_checks::{Checks, Look, Step};
use serde_json::{Value, json};
use talk::{answer, call, give_pack, line, pack, state};

const LINES: usize = 600;

fn large_pack() -> Value {
    let mut pack = pack();
    let topics = pack["topics"].as_array_mut().expect("topics");
    for i in topics.len()..100 {
        let mut topic = topics[0].clone();
        let name = format!("page {} {}", ["alpha", "beta", "gamma", "delta", "omega"][i % 5], ["one", "two", "red", "blue"][i / 5 % 4]);
        (topic["id"], topic["names"], topic["words"]) = (json!(format!("t-{i}")), json!({"en": name}), json!({"en": [name]}));
        topics.push(topic);
    }
    pack
}

fn text(n: usize) -> String {
    match n % 4 {
        0 => format!("So the website is {} riyals and the app is extra, right?", 3_000 + n),
        1 => "Yes, I looked at the pictures again with my team and we like them.".into(),
        2 => format!("The first payment is {} percent, and the rest comes later.", 10 + n % 60),
        _ => "And how is the weather over there today?".into(),
    }
}

/// How long each line of the call takes, with the answer of the first look.
fn play(pack: &Value) -> Vec<Duration> {
    let mut checks = Checks::new();
    state(&mut checks, &call(Some("p_test")), 0);
    give_pack(&mut checks, pack);
    let mut times = Vec::new();
    for n in 1..=LINES {
        let side = if n % 3 == 0 { "me" } else { "them" };
        let said = line(&format!("{side}-{n}"), 4_000 * n as u64, &text(n));
        let facts = [("f1", if n % 4 == 0 { "t-website" } else { "t-first-payment" })];
        let looked = Look::new(answer("offer", &facts[..facts.len() * usize::from(n % 2 == 0)]));
        let from = Instant::now();
        let (step, out) = checks.line(&said);
        let answered = if let Step::Look(id) = step { checks.look(&id, looked) } else { Vec::new() };
        times.push(from.elapsed());
        // What the user sees.
        for card in talk::json(out.into_iter().chain(answered).collect()) {
            if let Some(id) = card["card"]["item"]["id"].as_str() {
                checks.shown(id);
            }
        }
    }
    let counts = checks.counts();
    assert!(counts.lies == 0 && counts.cards > 0, "it measures the checks at work");
    times
}

#[test]
#[ignore = "a measurement: run it in a release build"]
fn a_line_takes_less_than_a_millisecond() {
    let pack = large_pack();
    // The first line of all reads the lists of words, once for as long as the program runs. And another program may take the
    // processor away in the middle of a line, but hardly in the same line every time.
    play(&pack);
    let runs: Vec<Vec<Duration>> = (0..5).map(|_| play(&pack)).collect();
    let mut times: Vec<Duration> = (0..LINES).filter_map(|line| runs.iter().map(|run| run[line]).min()).collect();
    times.sort_unstable();
    println!("{LINES} lines: middle {:?}, slowest {:?}", times[LINES / 2], times[LINES - 1]);
    assert!(times[LINES - 1] < Duration::from_millis(1), "the slowest line took {:?}", times[LINES - 1]);
}
