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

/// Three hours in which we deny a number in every line, in some of them fifty times, and nobody reads it. Then they refuse that number in a
/// line that is full of it: for each one all our lines are looked at. The first look has 1,000 tokens for its answer, and that is room for
/// about 33 numbers.
#[test]
#[ignore = "a measurement: run it in a release build"]
fn a_refusal_behind_three_hours_does_not_hold_up_the_relay() {
    let mut checks = talk::open_call();
    talk::say(&mut checks, &line("them-1", 0, "The website is 4,000 riyals."), answer("offer", &[("f1", "t-website")]));
    checks.shown("card-them-1-1");
    for n in 2..2_000 {
        let ours = "It is not 4500 riyals, ".repeat(if n % 50 == 0 { 50 } else { 1 });
        if let (Step::Look(id), _) = checks.line(&line(&format!("me-{n}"), 5_000 * n, &ours)) {
            checks.no_look(&id);
        }
    }
    let theirs = line("them-2000", 5_000 * 2_000, &"No, 4500 riyals, ".repeat(33));
    let prices: Vec<String> = theirs.facts.iter().enumerate().filter(|(_, fact)| fact.kind == "amount").map(|(at, _)| format!("f{}", at + 1)).collect();
    let read = answer("refuse", &prices.iter().map(|price| (price.as_str(), "t-website")).collect::<Vec<_>>());
    let from = Instant::now();
    let (Step::Look(id), _) = checks.line(&theirs) else { panic!("it is asked") };
    checks.look(&id, Look::new(read));
    let took = from.elapsed();
    println!("{} prices behind 1,998 lines of ours: {took:?}", prices.len());
    assert!(prices.len() == 33 && took < Duration::from_millis(100), "{took:?}");
}

/// Nobody speaks such lines, but a line comes from outside: words that a check compares with each other, and no end of them.
/// Three times as long may take three times as long and a little more, never nine or twenty-seven times.
#[test]
#[ignore = "a measurement: run it in a release build"]
fn a_line_without_end_does_not_hold_up_the_relay() {
    let words = ["we will see ", "👍 we will see 5 ", "inshallah maybe later ", "is it good. ", "yes, okay, inshallah. ", "how much is 5 ", "the website is 4000 riyals, ", "you said the app is included, ", "if ", "you ", "you 5 ", "4500 riyals is too much ", "forget the 4500 riyals, ", "5000 riyals, half now and the rest later, "];
    let mut slow = Vec::new();
    for word in words {
        for bytes in [2_000, 6_000, 18_000, 60_000] {
            let text = format!("{}design", word.repeat(bytes / word.len()));
            let said = line("them-2", 4_000, &text);
            let mut checks = talk::open_call();
            // Every number of the line may be the newer price of the card on the screen.
            talk::say(&mut checks, &line("them-1", 0, "The website is 4,000 riyals."), talk::answer("offer", &[("f1", "t-website")]));
            checks.shown("card-them-1-1");
            checks.line(&line("me-1", 0, "Can you send the first payment?"));
            let from = Instant::now();
            if let (Step::Look(id), _) = checks.line(&said) {
                checks.no_look(&id);
            }
            let took = from.elapsed();
            println!("{word:?} {bytes} bytes, {} facts: {took:?}", said.facts.len());
            if took > Duration::from_millis(100) {
                slow.push(format!("{word:?} {bytes}: {took:?}"));
            }
            if took > Duration::from_secs(2) {
                break;
            }
        }
    }
    assert!(slow.is_empty(), "{slow:#?}");
}
