//! Urdu that a second ear wrote in Hindi letters: it may only vote when no number, no "not", no day and no name of the call can be another
//! one than the letters say. All sentences and names are invented.

use madad_core::hindi::{HINDI_WORDS, for_a_vote, has_hindi_letters, in_urdu_letters};
use madad_core::key_facts::{read, said_numbers, wrong_script};
use madad_core::settle::{State, settle};
use madad_core::value::Value;
use serde_json::Value as J;

fn list() -> J {
    serde_json::from_str(HINDI_WORDS).expect("hindi_words.json parses")
}

/// (the Urdu word, one way to write it in Hindi letters)
fn words(kind: &str) -> Vec<(String, String)> {
    let list = list();
    let pairs = list[kind].as_object().expect(kind).iter();
    pairs.flat_map(|(urdu, hindi)| hindi.as_array().expect(urdu).iter().map(|hindi| (urdu.clone(), hindi.as_str().expect(urdu).to_owned()))).collect()
}

fn vote(hindi: &str) -> Option<String> {
    for_a_vote(hindi, &[])
}

fn facts(text: &str) -> Vec<(String, Value, Option<String>)> {
    read(text, Some("ur")).into_iter().map(|fact| (fact.kind, fact.value, fact.unit)).collect()
}

#[test]
fn every_word_of_the_list_comes_out_as_its_urdu_word() {
    for (urdu, hindi) in words("facts").into_iter().chain(words("ordinary")) {
        assert_eq!(vote(&hindi).as_deref(), Some(urdu.as_str()), "{hindi}");
        assert_eq!(vote(&format!("वह {hindi}।")).as_deref(), Some(format!("وہ {urdu}۔").as_str()), "{hindi}");
        assert!(!wrong_script(&urdu, "ur") && hindi.chars().all(|c| ('\u{0900}'..='\u{097f}').contains(&c)), "{urdu}: {hindi}");
    }
}

#[test]
fn every_number_to_a_hundred_is_that_number() {
    // With money behind it: بہتر is 72 or "better", and اسی 80 or "this very".
    let price = |number: &str| said_numbers(&format!("{number} روپے"), Some("ur"));
    let words = words("facts");
    for number in (0..=100).map(f64::from) {
        let written: Vec<_> = words.iter().filter(|(urdu, _)| price(urdu) == [number]).collect();
        assert!(!written.is_empty(), "{number} has no word");
        for (_, hindi) in written {
            let line = vote(&format!("{hindi} रुपये")).expect(hindi);
            assert_eq!(said_numbers(&line, Some("ur")), [number], "{hindi}: {line}");
        }
    }
}

#[test]
fn seventy_is_never_seventy_seven() {
    assert_eq!(said_numbers(&in_urdu_letters("सत्तर हज़ार"), Some("ur")), [77_000.0], "letter by letter it is wrong: this is why there is a list");
    for (hindi, number) in [("सत्तर हज़ार", 70_000.0), ("सत्तर हजार", 70_000.0), ("सतहत्तर हज़ार", 77_000.0), ("७० हज़ार", 70_000.0), ("70 हज़ार", 70_000.0)] {
        assert_eq!(said_numbers(&vote(hindi).expect(hindi), Some("ur")), [number], "{hindi}");
    }
}

#[test]
fn a_number_in_a_spelling_that_nobody_knows_never_becomes_another_number() {
    let swaps = [('\u{093f}', '\u{0940}'), ('\u{0941}', '\u{0942}'), ('\u{0947}', '\u{0948}'), ('\u{094b}', '\u{094c}')];
    let mut tried = 0;
    for (urdu, hindi) in words("facts") {
        let right = said_numbers(&urdu, Some("ur"));
        if right.is_empty() {
            continue;
        }
        let signs: Vec<char> = hindi.chars().collect();
        for at in 0..signs.len() {
            for (long, short) in swaps {
                let other = if signs[at] == long { short } else if signs[at] == short { long } else { continue };
                let mut changed = signs.clone();
                changed[at] = other;
                let changed: String = changed.into_iter().collect();
                tried += 1;
                if let Some(line) = vote(&changed) {
                    let heard = said_numbers(&line, Some("ur"));
                    assert!(heard.is_empty() || heard == right, "{hindi} written {changed}: {line} is {heard:?}, not {right:?}");
                }
            }
        }
    }
    assert!(tried > 150, "{tried}");
}

#[test]
fn a_not_stays_a_not() {
    for (hindi, urdu) in [("मैं नहीं आऊँगा", "نہیں"), ("न जाना", "نہ"), ("मत भेजना", "مت"), ("बग़ैर रसीद", "بغیر"), ("बिना रसीद", "بغیر")] {
        let line = vote(hindi).expect(hindi);
        assert!(line.split_whitespace().any(|word| word == urdu), "{hindi}: {line}");
        assert!(facts(&line).iter().any(|(kind, ..)| kind == "not"), "{hindi}: {line}");
    }
}

#[test]
fn a_word_that_may_be_a_number_a_day_or_a_not_gives_no_vote() {
    for (hindi, why) in [
        ("है ना", "نہ, or only 'right?'"),
        ("मना किया", "forbidden, or persuaded"),
        ("नो प्रॉब्लम", "نو is 9"),
        ("वो सो हज़ार", "سو is 100"),
        ("पैर में दर्द", "پیر is Monday"),
        ("सतर हज़ार", "70 with a letter too few"),
        ("ॐ", "a sign that has no Urdu letter"),
    ] {
        assert_eq!(vote(hindi), None, "{hindi}: {why}");
        assert_eq!(vote(&format!("ठीक है {hindi} जी")), None, "{hindi} inside a line");
    }
}

#[test]
fn a_name_of_the_call_that_may_have_lost_its_dot_gives_no_vote() {
    let vote = |hindi: &str, names: &[&str]| for_a_vote(hindi, &names.iter().map(|name| (*name).to_owned()).collect::<Vec<_>>());
    for names in [["کاظم"], ["Kazim"], ["کاظم رضا"]] {
        assert_eq!(vote("काजिम ने कहा", &names), None, "Kajim, or the Kazim of this call: {names:?}");
        assert!(vote("काज़िम ने कहा", &names).is_some(), "with its dot it is clear: {names:?}");
    }
    assert!(vote("काजिम ने कहा", &[]).is_some());
    assert!(vote("खाना खाया", &["کاظم", "Sara"]).is_some(), "no name of this call");
    assert!(vote("काजिम ने कहा", &["کاجم"]).is_some(), "the name as its letters say it");
}

#[test]
fn half_hindi_and_half_urdu_is_one_urdu_line() {
    assert_eq!(vote("قیمت सत्तर हज़ार روپے ہے۔").as_deref(), Some("قیمت ستر ہزار روپے ہے۔"));
    assert_eq!(vote("launch के बाद 70 हज़ार।").as_deref(), Some("launch کے بعد 70 ہزار۔"));
    for text in ["قیمت سات ہزار روپے ہے۔", "seven thousand", "", " ۔ "] {
        assert_eq!(vote(text).as_deref(), Some(text), "nothing of Hindi in it");
    }
}

#[test]
fn whatever_comes_no_hindi_letter_goes_on() {
    let signs = ('\u{0900}'..='\u{097f}').chain('\u{1cd0}'..='\u{1cff}').chain('\u{a8e0}'..='\u{a8ff}');
    for c in signs {
        for text in [format!("{c}"), format!("क{c}"), format!("{c}क"), format!("क{c}क"), format!("سات {c} hello"), format!("क\u{200c}{c}\u{200d}")] {
            if let Some(line) = vote(&text) {
                assert!(!has_hindi_letters(&line) && !wrong_script(&line, "ur"), "{text}: {line}");
            }
        }
    }
}

#[test]
fn the_vote_is_the_same_as_that_of_an_answer_in_urdu_letters() {
    let states = |ear1: &str, hindi: &str| -> Vec<State> {
        let ear2 = vote(hindi).expect(hindi);
        let line = settle(ear1, Some(&ear2), "ur", &[], None, None);
        line.facts.iter().filter(|fact| fact.ear1.as_ref().is_some_and(|fact| fact.kind == "amount")).map(|fact| fact.state).collect()
    };
    assert_eq!(states("قیمت ستر ہزار روپے ہے", "कीमत सत्तर हज़ार रुपये है"), [State::Clear]);
    assert_eq!(states("قیمت ستتر ہزار روپے ہے", "कीमत सत्तर हज़ार रुपये है"), [State::Checking], "ear 1 heard another number");
}

#[test]
fn no_word_stands_in_two_places() {
    let list = list();
    let open = list["open"].as_array().expect("open").iter().map(|word| (String::from("open"), word.as_str().expect("a word").to_owned()));
    let mut seen = std::collections::HashMap::new();
    for (urdu, hindi) in words("facts").into_iter().chain(words("ordinary")).chain(open) {
        if let Some(first) = seen.insert(hindi.clone(), urdu.clone()) {
            panic!("{hindi} is {first} and {urdu}");
        }
    }
}
