//! "2 crore. 10 lakh": a full stop where the voice made a short break cuts one number in two, and both ears may hear the same break. The whole number
//! stands there as a question, never as sure, until one ear wrote it in one piece. And two numbers for two things stay two (`data/cut_numbers.json`,
//! which the server's reader is tested with as well).

use madad_core::key_facts::Fact;
use madad_core::settle::{State, settle};
use madad_core::value::Value;
use serde_json::Value as J;

fn rows(name: &str) -> Vec<J> {
    let table: J = serde_json::from_str(include_str!("../data/cut_numbers.json")).expect("cut_numbers.json parses");
    table[name].as_array().expect("rows").clone()
}

fn words<'a>(row: &'a J, key: &str) -> &'a str {
    row[key].as_str().expect("a text")
}

fn value(fact: &Option<Fact>) -> Option<f64> {
    fact.as_ref().and_then(|f| if let Value::Num(v) = f.value { Some(v) } else { None })
}

/// The numbers of a line: whether each is clear, and the value of each ear.
fn numbers(lang: &str, ear1: &str, ear2: &str) -> Vec<(bool, Option<f64>, Option<f64>)> {
    let counts = |f: &Fact| matches!(f.kind.as_str(), "amount" | "number");
    let settled = settle(ear1, Some(ear2), lang, &[], None, None);
    let found = settled.facts.iter().filter(|row| row.ear1.as_ref().or(row.ear2.as_ref()).is_some_and(counts));
    found.map(|row| (row.state == State::Clear, value(&row.ear1), value(&row.ear2))).collect()
}

/// The same words without the full stop: the ear that heard no break.
fn in_one(text: &str) -> String {
    let (stops, end) = (['.', '…', '۔', '،'], text.trim_end_matches(['.', '۔']).len());
    let inside: String = text[..end].char_indices().filter(|(at, c)| !(stops.contains(c) && text[at + c.len_utf8()..].starts_with([' ', '.']))).map(|(_, c)| c).collect();
    inside + &text[end..]
}

fn check(wrong: Vec<String>, of: usize) {
    assert!(wrong.is_empty(), "{} of {of}:\n{}", wrong.len(), wrong.join("\n"));
}

#[test]
fn a_cut_number_is_whole_and_never_sure_when_both_ears_cut_it() {
    let rows = rows("cut");
    let wrong = rows.iter().filter_map(|row| {
        let got = numbers(words(row, "lang"), words(row, "text"), words(row, "text"));
        let is_right = matches!(got.as_slice(), [(false, whole, _)] if *whole == row["value"].as_f64());
        (!is_right).then(|| format!("{} {got:?}", row["text"]))
    });
    check(wrong.collect(), rows.len());
}

/// The other ear heard no break. Then it is this number, or still a question: where a new sentence may begin with the second piece, an ear that writes
/// no full stop proves nothing.
#[test]
fn beside_the_whole_number_it_is_that_one_or_a_question() {
    let rows = rows("cut");
    let wrong = rows.iter().filter_map(|row| {
        let (lang, cut, whole) = (words(row, "lang"), words(row, "text"), in_one(words(row, "text")));
        let want = row["value"].as_f64();
        let got = [numbers(lang, cut, &whole), numbers(lang, &whole, cut)];
        let is_right = got.iter().flatten().all(|(clear, a, b)| !clear || *a == want && *b == want);
        (!is_right).then(|| format!("{} / {whole} {got:?}", row["text"]))
    });
    check(wrong.collect(), rows.len());
}

#[test]
fn it_is_sure_when_the_other_ear_wrote_the_whole_number_in_the_same_sentence() {
    for (lang, cut, whole, value, is_sure) in [
        ("ur", "مالک 2 کروڑ. 10 لاکھ پر مان جائے گا۔", "مالک دو کروڑ دس لاکھ پر مان جائے گا", 21_000_000.0, true),
        ("ur", "پلاٹ دو کروڑ. دس لاکھ کا ہے۔", "پلاٹ دو کروڑ دس لاکھ کا ہے", 21_000_000.0, true),
        ("ur", "کرایہ ایک لاکھ. دس ہزار ہے۔", "کرایہ ایک لاکھ دس ہزار ہے", 110_000.0, true),
        ("ur-Latn", "qeemat do crore. das lakh hai", "qeemat do crore das lakh hai", 21_000_000.0, true),
        ("ar", "السعر 2 مليون. 500 ألف ريال.", "السعر مليونين وخمسمية ألف ريال", 2_500_000.0, true),
        ("ar", "التصميم بألف. خمسمية ريال.", "التصميم بألف وخمسمية ريال", 1_500.0, true),
        ("en", "The price is 2 million. 500 thousand riyals.", "The price is 2,500,000 riyals.", 2_500_000.0, true),
        // without its last word it is 21,000,000 already
        ("en", "The plot is 2 crore 10. lakh.", "The plot is 2 crore 10. lakh.", 21_000_000.0, true),
        ("en", "The website is 5. thousand riyals for this month.", "The website is 5 thousand riyals for this month.", 5_000.0, true),
        // the same number, or a deposit and the rent: nobody can tell it from the words
        ("en", "The website is 5 thousand. 600 riyals a month.", "The website is 5,600 riyals a month.", 5_600.0, false),
        ("ur", "کرایہ ایک لاکھ۔ دس ہزار بجلی کے ہیں۔", "کرایہ ایک لاکھ دس ہزار بجلی کے ہیں", 110_000.0, false),
        ("en", "I got three thousand. Two hundred went to the driver.", "I got three thousand two hundred went to the driver", 3_200.0, false),
    ] {
        for (one, other) in [(cut, whole), (whole, cut)] {
            let got = numbers(lang, one, other);
            let is_right = got.iter().all(|(clear, a, b)| *clear == is_sure && (!is_sure || (*a, *b) == (Some(value), Some(value))));
            assert!(is_right && !got.is_empty(), "{one} / {other}: {got:?}");
        }
    }
}

#[test]
fn two_numbers_for_two_things_stay_two_and_sure() {
    let rows = rows("two");
    let wrong = rows.iter().filter_map(|row| {
        let got = numbers(words(row, "lang"), words(row, "text"), words(row, "text"));
        let is_right = got.len() == 2 && got.iter().zip(row["values"].as_array().unwrap()).all(|((clear, a, _), want)| *clear && *a == want.as_f64());
        (!is_right).then(|| format!("{} {got:?}", row["text"]))
    });
    check(wrong.collect(), rows.len());
}

#[test]
fn where_the_words_do_not_say_it_nothing_is_sure() {
    for row in rows("asks") {
        assert!(numbers(words(&row, "lang"), words(&row, "text"), words(&row, "text")).iter().all(|(clear, ..)| !clear), "{}", row["text"]);
    }
}

/// "I got 3 thousand. 2 hundred went to the driver": the ear that writes no full stop makes 3,200 of it. That is no proof of 3,200.
#[test]
fn an_ear_without_a_full_stop_never_makes_one_sure_number_of_two() {
    let rows: Vec<J> = ["two", "asks"].into_iter().flat_map(rows).collect();
    let wrong = rows.iter().filter_map(|row| {
        let (lang, text, without) = (words(row, "lang"), words(row, "text"), in_one(words(row, "text")));
        let values: Vec<Option<f64>> = row["values"].as_array().unwrap().iter().map(J::as_f64).collect();
        let got = [numbers(lang, text, &without), numbers(lang, &without, text)];
        let is_wrong = got.iter().flatten().any(|(clear, a, _)| *clear && !values.contains(a));
        is_wrong.then(|| format!("{} {got:?}", row["text"]))
    });
    check(wrong.collect(), rows.len());
}
