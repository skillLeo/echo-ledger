//! No text makes it panic, whatever an engine or a model sends.

mod common;

use common::{DIRECTIONS, Dice, table, text};
use madad_core::names::{NameIn, NameList};
use madad_translate::{Request, believable, certain, fault, ready, suspicion, tidy};

const ODD: [&str; 34] = [
    "\u{200f}", "\u{200e}", "\u{202b}", "\u{202c}", "\u{200d}", "\u{feff}", "\u{0}", "\u{64b}", "\u{651}", "\u{670}", "\u{301}", "😀", "👨‍👩‍👧",
    "?", "؟", "۔", "!", ".", "…", ",", "،", "'", "’", "\"", "<", ">", "\n", " ", "ﷺ", "İ", "ß", "٣", "۳", "3.5",
];

#[test]
fn random_texts() {
    let (cases, orders) = (table("translation_cases.json"), table("orders.json"));
    let mut words: Vec<&str> = Vec::new();
    for row in cases["cases"].as_array().unwrap() {
        words.extend(text(row, "source").split(' ').chain(text(row, "translation").split(' ')));
    }
    for row in orders["lines"].as_array().unwrap() {
        words.extend(text(row, "line").split(' '));
    }
    let names = NameList::new(&[NameIn { id: "1".to_string(), kind: Some("person".to_string()), forms: vec!["Khalid".to_string(), "خالد".to_string()] }]);
    let mut dice = Dice(7);
    let some = |dice: &mut Dice| {
        let mut out = String::new();
        for _ in 0..dice.below(12) {
            out.push_str(if dice.below(3) == 0 { dice.of(&ODD) } else { dice.of(&words) });
            if dice.below(4) > 0 {
                out.push(' ');
            }
        }
        out
    };
    for _ in 0..10_000 {
        let (line, live, answer) = (some(&mut dice), some(&mut dice), some(&mut dice));
        let (from, to) = *dice.of(&DIRECTIONS);
        let live = (dice.below(2) == 0).then_some(live.as_str());
        let bad = fault(&line, live, &answer, from, to, &names);
        assert_eq!(believable(&line, live, &answer, from, to, &names), bad.is_none());
        if certain(&line, live, &answer, from, to, &names) {
            assert!(bad.is_none(), "an answer that is certain is believable");
        }
        // what is reported is a word of this crate, never one of the call
        let known = ["empty", "language", "letters", "length", "name", "live"];
        if let Some(what) = suspicion(&line, live, &answer, from, to, &names) {
            assert!(known.contains(&what) || (what.is_ascii() && what.len() < 12));
        }
        let _ = ready(&line, from, to);
        let _ = tidy(&answer);
        let _ = Request::new(&line, from, to).before(&[&answer]).keep(&[&answer]).text();
    }
}

/// A caption comes letter by letter: every beginning of every line.
#[test]
fn every_beginning() {
    let table = table("translation_cases.json");
    let none = NameList::new(&[]);
    for row in table["cases"].as_array().unwrap() {
        let (line, answer) = (text(row, "source"), text(row, "translation"));
        for (at, _) in line.char_indices() {
            let _ = suspicion(&line[..at], Some(answer), answer, text(row, "lang"), text(row, "to"), &none);
        }
        for (at, _) in answer.char_indices() {
            let _ = suspicion(line, Some(answer), &answer[..at], text(row, "lang"), text(row, "to"), &none);
        }
    }
}

#[test]
fn a_tidy_answer() {
    for (answer, want) in [
        ("We need it today.", "We need it today."),
        ("  \"We need it today.\"\n", "We need it today."),
        ("Translation: We need it today.", "We need it today."),
        ("<line>\nWe need it today.\n</line>", "We need it today."),
        ("“ہمیں آج چاہیے”", "ہمیں آج چاہیے"),
        ("ترجمہ: ہمیں آج چاہیے", "ہمیں آج چاہیے"),
        // these quotes belong to the sentence
        ("\"Yes\" and \"no\"", "\"Yes\" and \"no\""),
        ("", ""),
        ("\"", "\""),
    ] {
        assert_eq!(tidy(answer), want);
    }
}
