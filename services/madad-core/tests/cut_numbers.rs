//! "2 crore. 10 lakh": a full stop where the voice made a short break cuts one number in two, and both ears may hear the same break. The whole number
//! stands there as a question, never as sure. Every number is read as before and only loses its certainty. And two numbers for two things stay two (`data/cut_numbers.json`,
//! which the server's reader is tested with as well).

use madad_core::key_facts::{Fact, read};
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

/// A full stop only takes certainty away: the reader finds the same numbers with the same values in the line, and each of the two pieces is odd.
#[test]
fn no_value_changes_and_both_pieces_are_odd() {
    let rows = rows("cut");
    let wrong = rows.iter().filter_map(|row| {
        let found = read(words(row, "text"), Some(words(row, "lang")));
        let pieces: Vec<(f64, bool)> = found.iter().filter(|f| matches!(f.kind.as_str(), "amount" | "number")).filter_map(|f| Some((f.value.num()?, f.odd))).collect();
        // "5. thousand" is 5 and 1,000 as the reader has them. In "for a thousand. Five hundred" the first piece is no number by itself.
        let whole = row["value"].as_f64().unwrap();
        let (sum, product) = (pieces.iter().map(|(value, _)| value).sum::<f64>(), pieces.iter().map(|(value, _)| value).product::<f64>());
        let is_right = !pieces.is_empty() && pieces.iter().all(|(_, odd)| *odd) && (sum == whole || product == whole || row["alone"] == 1);
        (!is_right).then(|| format!("{} {pieces:?}", row["text"]))
    });
    check(wrong.collect(), rows.len());
}

#[test]
fn two_numbers_for_two_things_stay_two_and_sure() {
    // With a word or a coin between them. With nothing but the full stop they are asked, also when "is left" stands behind the second one.
    let rows: Vec<J> = rows("two").into_iter().filter(|row| !has_only_a_stop(words(row, "text"), words(row, "lang"))).collect();
    assert!(rows.len() > 30, "{}", rows.len());
    let wrong = rows.iter().filter_map(|row| {
        let got = numbers(words(row, "lang"), words(row, "text"), words(row, "text"));
        let is_right = got.len() == 2 && got.iter().zip(row["values"].as_array().unwrap()).all(|((clear, a, _), want)| *clear && *a == want.as_f64());
        (!is_right).then(|| format!("{} {got:?}", row["text"]))
    });
    check(wrong.collect(), rows.len());
}

/// Whether nothing but a full stop stands between the two numbers of a line.
fn has_only_a_stop(text: &str, lang: &str) -> bool {
    let found = read(text, Some(lang));
    let numbers: Vec<&Fact> = found.iter().filter(|f| matches!(f.kind.as_str(), "amount" | "number")).collect();
    let chars: Vec<char> = text.chars().collect();
    // an amount has its coin behind it: "a million riyals. Three hundred thousand"
    numbers.windows(2).any(|two| two[0].kind == "number" && chars[two[0].end as usize..two[1].start as usize].iter().all(|c| matches!(c, '.' | '۔' | '…' | ' ')))
}

#[test]
fn where_the_words_do_not_say_it_nothing_is_sure() {
    let left = rows("two").into_iter().filter(|row| has_only_a_stop(words(row, "text"), words(row, "lang")));
    for row in rows("asks").into_iter().chain(left) {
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

/// "Fifty 3 k" is 53,000 or two numbers, and a question. A number that a full stop cut in front of it changes nothing of that.
#[test]
fn what_was_a_question_behind_it_stays_one() {
    for (lang, text) in [
        ("en", "We need two lakh. Fifty 3 k for the hosting."),
        ("en", "The price is 45 hundred. Fifty 3 k."),
        ("ar", "نحتاج 3 مية. 3 20 درهم."),
        ("ar", "الإيجار ثلاثة مليون. 3 20 آلاف."),
    ] {
        assert!(numbers(lang, text, text).iter().all(|(clear, ..)| !clear), "{text}: {:?}", numbers(lang, text, text));
    }
}
