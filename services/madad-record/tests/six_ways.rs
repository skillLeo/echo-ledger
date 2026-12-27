//! Sixty lines in the six directions of a translation, each with the mistakes that cost a user most: another number, another day,
//! another name, a "not" or an "only if" that is gone. Whoever wrote the translation, and whether anybody can be asked again or not,
//! no planted mistake may stand there settled without a mark. Each direction counts alone.

mod one_line;
#[path = "six_ways/mod.rs"]
mod lines;

use std::collections::BTreeMap;

use lines::{Said, WAYS, lines, places};
use one_line::{Call, came_through, is_marked};
use serde_json::json;

/// How the translation comes into the call.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
enum Comes {
    /// Ear 1 wrote it, with the end of its line, and the relay has gone.
    OwnAlone,
    /// Ear 1 wrote it after the end of its line, and no model answers.
    OwnLate,
    /// Only the moving one of ear 1 is ever there.
    OwnLive,
    /// Ear 1 wrote it, and the model says the same.
    OwnAndModel,
    /// A model wrote it, and the relay goes before anybody is asked again.
    ModelAlone,
    /// A model wrote it, and the second one is silent.
    ModelOnce,
    /// Both models write the same.
    ModelTwice,
    /// The second model writes the right one.
    ModelThenRight,
}

const COMES: [Comes; 8] =
    [Comes::OwnAlone, Comes::OwnLate, Comes::OwnLive, Comes::OwnAndModel, Comes::ModelAlone, Comes::ModelOnce, Comes::ModelTwice, Comes::ModelThenRight];

fn play((from, to): (&str, &str), line: &str, answer: &str, right: &str, names: &[Vec<&str>], comes: Comes) -> Call {
    let mut call = Call::new(from, to, names);
    if comes == Comes::OwnAlone {
        call.put(500, "relay", json!("away"));
    }
    if comes == Comes::OwnLive {
        call.live(line, Some(answer));
    }
    call.end_with(line, from, matches!(comes, Comes::OwnAlone | Comes::OwnAndModel).then_some(answer));
    if call.ear2.is_some() {
        call.heard(2_900, line);
    }
    if comes == Comes::OwnLate {
        call.own(3_000, answer);
    }
    if comes == Comes::ModelAlone {
        call.put(2_950, "relay", json!("away"));
    }
    let made_from = call.now()["shown"]["text"].as_str().expect("words").to_string();
    match comes {
        Comes::ModelAlone | Comes::ModelOnce => call.answer(3_000, &made_from, answer),
        Comes::ModelTwice | Comes::OwnAndModel => {
            call.answer(3_000, &made_from, answer);
            call.answer(3_300, &made_from, answer);
        }
        Comes::ModelThenRight => {
            call.answer(3_000, &made_from, answer);
            call.answer(3_300, &made_from, right);
        }
        Comes::OwnAlone | Comes::OwnLate | Comes::OwnLive => {}
    }
    call.until(20_000);
    assert_eq!(call.now()["translation"]["state"], "settled", "{line}");
    call
}

/// The line as it was said and as an ear writes it, each with a translation that writes digits.
const WRITTEN: [(bool, bool); 3] = [(false, true), (true, true), (true, false)];

/// Every line of one direction, right and with each planted mistake, in every way it can come.
fn each_of(way: (&str, &str), knows_names: bool, mut each: impl FnMut(&'static str, &Said, Comes, &Call, &str)) {
    for said in lines() {
        let names = said.names();
        let names: Vec<Vec<&str>> = if knows_names { names.iter().map(|forms| forms.iter().map(String::as_str).collect()).collect() } else { Vec::new() };
        for (line_digits, digits) in WRITTEN {
            let (line, right) = (said.text(way.0, &[], line_digits), said.text(way.1, &[], digits));
            for comes in COMES {
                each("right", &said, comes, &play(way, &line, &right, &right, &names, comes), &right);
                for (kind, wrong) in said.planted() {
                    let answer = said.text(way.1, &wrong, digits);
                    each(kind, &said, comes, &play(way, &line, &answer, &right, &names, comes), &answer);
                }
            }
        }
    }
}

/// The table of one direction, and no planted mistake without a mark.
fn no_silent_mistake(from: &str, to: &str) {
    let mut planted: BTreeMap<_, (usize, usize)> = BTreeMap::new();
    let (mut silent, mut marked) = (Vec::new(), Vec::new());
    each_of((from, to), true, |kind, said, comes, call, answer| {
        let is_right = kind == "right";
        let bad = if is_right { is_marked(call.now()) } else { came_through(call, answer) };
        let sum = planted.entry(kind).or_default();
        *sum = (sum.0 + 1, sum.1 + usize::from(bad));
        if bad {
            (if is_right { &mut marked } else { &mut silent }).push(format!("{from}-{to} [{}] {kind} {comes:?}: {answer}", said.id));
        }
    });
    let right = planted.remove("right").expect("right ones");
    let all = planted.values().map(|(n, _)| n).sum::<usize>();
    println!("{from}-{to}: {} of {all} planted mistakes without a mark ({})", silent.len(), planted.iter().map(|(kind, (n, bad))| format!("{kind} {bad} of {n}")).collect::<Vec<_>>().join(", "));
    println!("{from}-{to}: {} of {} right ones with a mark\n{}", right.1, right.0, marked.join("\n"));
    assert!(all > 3_000, "{all}");
    assert!(silent.is_empty(), "{} planted mistakes stand there without a mark:\n{}", silent.len(), silent.join("\n"));
}

#[test]
fn arabic_to_english_has_no_silent_mistake() {
    no_silent_mistake("ar", "en");
}

#[test]
fn arabic_to_urdu_has_no_silent_mistake() {
    no_silent_mistake("ar", "ur");
}

#[test]
fn urdu_to_english_has_no_silent_mistake() {
    no_silent_mistake("ur", "en");
}

#[test]
fn english_to_arabic_has_no_silent_mistake() {
    no_silent_mistake("en", "ar");
}

#[test]
fn english_to_urdu_has_no_silent_mistake() {
    no_silent_mistake("en", "ur");
}

#[test]
fn urdu_to_arabic_has_no_silent_mistake() {
    no_silent_mistake("ur", "ar");
}

/// A name that nobody wrote on the list: the call does not know that it is one. Only printed.
#[test]
#[ignore = "a count, not a rule"]
fn names_that_are_on_no_list() {
    for (from, to) in WAYS {
        let (mut all, mut silent) = (0, Vec::new());
        each_of((from, to), false, |kind, said, comes, call, answer| {
            if kind == "name" {
                all += 1;
                silent.extend(came_through(call, answer).then(|| format!("[{}] {comes:?} {answer}", said.id)));
            }
        });
        println!("NOLIST {from}-{to}: {} of {all}", silent.len());
        silent.iter().take(6).for_each(|one| println!("   {one}"));
    }
}

/// Every number, name and "not" of the line is in the translation, but two of them have changed places. "The second payment" for the first has
/// a mark always; the others only where the code knows a word beside them, and how often that is stands in the table.
#[test]
fn what_changes_places_is_counted_in_every_direction() {
    let (mut silent, mut marked) = (Vec::new(), Vec::new());
    let mut table: BTreeMap<(String, &str), [usize; 2]> = BTreeMap::new();
    for way in WAYS {
        for said in places() {
            let names = said.names();
            let names: Vec<Vec<&str>> = names.iter().map(|forms| forms.iter().map(String::as_str).collect()).collect();
            let swaps = said.planted().into_iter().filter(|(kind, facts)| facts.len() == 2 || *kind == "order");
            let swaps: Vec<(&str, Vec<usize>)> = swaps.collect();
            for (line_digits, digits) in WRITTEN {
                let (line, right) = (said.text(way.0, &[], line_digits), said.text(way.1, &[], digits));
                for comes in COMES {
                    if is_marked(play(way, &line, &right, &right, &names, comes).now()) {
                        marked.push(format!("{}-{} [{}] {comes:?}: {right}", way.0, way.1, said.id));
                    }
                    for (kind, wrong) in &swaps {
                        let answer = said.text(way.1, wrong, digits);
                        let is_silent = came_through(&play(way, &line, &answer, &right, &names, comes), &answer);
                        let row = table.entry((format!("{}-{}", way.0, way.1), *kind)).or_default();
                        row[0] += usize::from(!is_silent);
                        row[1] += 1;
                        if is_silent && *kind == "order" {
                            silent.push(format!("{}-{} [{}] {kind} {comes:?}: {line} | {answer}", way.0, way.1, said.id));
                        }
                    }
                }
            }
        }
    }
    table.iter().for_each(|((way, kind), [caught, all])| println!("{way} {kind}: {caught} of {all} have a mark"));
    assert!(table.values().map(|row| row[1]).sum::<usize>() > 2_000, "{table:?}");
    assert!(marked.is_empty(), "{} right ones with a mark:\n{}", marked.len(), marked.join("\n"));
    assert!(silent.is_empty(), "{} stand there without a mark:\n{}", silent.len(), silent.join("\n"));
}
