//! A call that does not end, and an app that sends whatever it wants: what the checks remember of it stays small, and they go on
//! speaking about what is said now.

mod talk;

use std::alloc::{GlobalAlloc, Layout, System};
use std::cell::Cell;

use madad_checks::{Checks, Step, ready};
use madad_record::record::{Fact, Line, State};
use serde_json::{Value, json};
use talk::{answer, json as sent, later, line, open_call, say};

/// Counts what this thread holds.
struct Counting;

thread_local! {
    static HELD: Cell<isize> = const { Cell::new(0) };
}

fn count(bytes: usize, sign: isize) {
    let _ = HELD.try_with(|held| held.set(held.get() + sign * bytes.cast_signed()));
}

// SAFETY: everything is passed on to the system's allocator as it came.
unsafe impl GlobalAlloc for Counting {
    unsafe fn alloc(&self, layout: Layout) -> *mut u8 {
        count(layout.size(), 1);
        // SAFETY: the caller's promise, passed on.
        unsafe { System.alloc(layout) }
    }

    unsafe fn dealloc(&self, block: *mut u8, layout: Layout) {
        count(layout.size(), -1);
        // SAFETY: the caller's promise, passed on.
        unsafe { System.dealloc(block, layout) }
    }
}

#[global_allocator]
static COUNTING: Counting = Counting;

/// Line `n` of a call that says such lines.
type Lines = Box<dyn Fn(u64) -> Line>;

/// No call may hold more, whatever is in its lines.
const MOST: isize = 40_000_000;
/// What the checks hold beside the lines.
const EMPTY: isize = 100_000;

/// Says these lines and gives the most that was held at one time. Whoever has many calls counts on what the checks say of it.
fn most_held(checks: &mut Checks, lines: impl Iterator<Item = Line>) -> isize {
    // The lists of words belong to the program, not to a call: whoever has calls has read them before the first one.
    ready();
    let before = HELD.get();
    let mut most = 0;
    let mut said = 0;
    for line in lines {
        if let (Step::Look(id), _) = checks.line(&line) {
            checks.no_look(&id);
        }
        most = most.max(HELD.get() - before);
        said = said.max(checks.kept_bytes().cast_signed());
    }
    println!("held {} KB, said {} KB", most / 1_000, said / 1_000);
    assert!(most <= said + EMPTY, "{most} bytes are held, and the checks say {said}");
    most
}

fn quick_talk(n: u64) -> Line {
    let text = match n % 4 {
        0 => format!("So the app is {} riyals and we start in May, right?", 3_000 + n),
        1 => "Yes, I looked at the pictures again with my team and we like them.".into(),
        2 => format!("The first payment is {} percent, and the rest comes later.", 10 + n % 60),
        _ => "وكيف الجو عندكم اليوم؟ إن شاء الله كل شيء تمام.".into(),
    };
    line(&format!("{}-{n}", if n.is_multiple_of(3) { "me" } else { "them" }), n * 4_000, &text)
}

/// They say less for the website than the agreed 5,000.
fn new_price(checks: &mut Checks, n: u64) -> Value {
    let cards = say(checks, &line(&format!("them-{n}"), n * 4_000, "The website is 4,000 riyals."), answer("offer", &[("f1", "t-website")]));
    cards.into_iter().find(|out| out["card"]["item"]["check"] == 1).unwrap_or_else(|| panic!("line {n} has no card"))
}

#[test]
fn a_call_without_an_end_stays_small_and_its_newest_price_has_a_card() {
    let mut checks = open_call();
    let most = most_held(&mut checks, (1..=10_000).map(quick_talk));
    println!("10,000 lines: at most {} KB", most / 1_000);
    assert!(most < MOST, "{most} bytes");
    let card = new_price(&mut checks, 10_001);
    assert_eq!(card["card"]["item"]["vars"]["now"]["value"], 4_000);

    // Three hours of quick talk lose nothing.
    let mut checks = open_call();
    let of_a_call = most_held(&mut checks, (1..=2_160).map(quick_talk));
    println!("2,160 lines, three hours: {} KB", of_a_call / 1_000);
    assert!(of_a_call * 2 < most, "{of_a_call} of {most} bytes");
}

#[test]
fn lines_that_nobody_says_stay_small_too() {
    let fact = |more: Value| -> Fact {
        let mut fact = json!({"id": "", "kind": "number", "state": "a new one", "in_shown": [0, 1]});
        fact.as_object_mut().expect("an object").extend(more.as_object().expect("an object").clone());
        serde_json::from_value(fact).expect("a fact")
    };
    let of = |text: String, facts: Vec<Fact>| {
        move |n: u64| Line { facts: facts.clone(), shown: serde_json::from_value(json!({"text": text, "from": "ear1"})).expect("a text"), ..line(&format!("them-{n}"), n * 4_000, "Yes.") }
    };
    let kinds: [(&str, Lines); 6] = [
        ("one long word", Box::new(of("a".repeat(60_000), vec![]))),
        ("many short words", Box::new(of("a ".repeat(2_000), vec![]))),
        ("many facts", Box::new(of("1".into(), vec![fact(json!({"state": "unsure"})); 500]))),
        ("facts with long lists", Box::new(of("1".into(), vec![fact(json!({"value": vec![1; 5_000]}))]))),
        ("other values with long lists", Box::new(of("1".into(), vec![fact(json!({"also": [{"kind": "number", "value": vec![1; 5_000]}]}))]))),
        ("facts with many meanings", Box::new(of("1".into(), vec![fact(json!({"two_meanings": vec![""; 5_000]}))]))),
    ];
    for (what, one) in kinds {
        let mut checks = open_call();
        let most = most_held(&mut checks, (1..=500).map(one));
        println!("{what}: at most {} KB", most / 1_000);
        assert!(most < MOST, "{what}: {most} bytes");
        new_price(&mut checks, 501);
    }
}

/// Nothing could take back a card whose line is forgotten. And a line that is forgotten does not come back as a new one.
#[test]
fn a_card_goes_with_its_line_when_that_is_forgotten() {
    let mut checks = open_call();
    let first = line("them-1", 4_000, "The website is 3,000 riyals.");
    let card = say(&mut checks, &first, answer("offer", &[("f1", "t-website")]));
    let id = card.iter().find_map(|out| out["card"]["item"]["id"].as_str()).expect("a card").to_owned();
    let mut gone = Vec::new();
    for n in 2..=10_000 {
        let (step, out) = checks.line(&quick_talk(n));
        gone.extend(sent(out).into_iter().filter(|out| out["gone"]["id"] == id.as_str()));
        if let Step::Look(id) = step {
            checks.no_look(&id);
        }
    }
    assert_eq!(gone, [json!({"gone": {"id": id, "reason": "line_gone"}})]);
    for state in [State::Checking, State::Clear] {
        let (step, out) = checks.line(&later(&first, 2, state));
        assert!(step == Step::Quiet && out.is_empty(), "{state:?}");
    }
}
