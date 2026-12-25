//! The shared cases for a line and its translation (`data/translation_cases.json`): what the translation must not lose.

use madad_core::compare::{compare, limit_without_its_not};
use madad_core::value::Value;
use serde_json::Value as J;

fn value(v: Option<&Value>) -> J {
    match v {
        None => J::Null,
        Some(Value::Num(x)) if x.fract() == 0.0 => J::from(*x as i64),
        Some(Value::Num(x)) => J::from(*x),
        Some(Value::Str(s)) => J::from(s.as_str()),
    }
}

#[test]
fn cases() {
    let d: J = serde_json::from_str(include_str!("../data/translation_cases.json")).unwrap();
    let rows = d["cases"].as_array().unwrap();
    assert!(rows.len() >= 253, "the table lost cases: {}", rows.len());
    let mut bad = Vec::new();
    for r in rows {
        let text = |k: &str| r[k].as_str().unwrap();
        let got = compare(text("source"), text("translation"), r["lang"].as_str(), r["to"].as_str());
        let got: Vec<J> = got.iter().map(|d| J::from(vec![J::from(d.kind.as_str()), value(d.first.as_ref().map(|f| &f.value)), value(d.second.as_ref().map(|f| &f.value))])).collect();
        if J::from(got.clone()) != r["doubts"] {
            bad.push(format!("{} {} | {}\n   got  {}\n   want {}", r["id"], text("source"), text("translation"), J::from(got), r["doubts"]));
        }
    }
    assert!(bad.is_empty(), "{} of {} translations differ:\n{}", bad.len(), rows.len(), bad.join("\n"));
}

/// Whoever takes no doubt of the kind "not" from `compare` hears of a limit that lost its "not" in words: with it, and without.
#[test]
fn a_limit_without_its_not() {
    let words = |line, translation, lang, to| limit_without_its_not(line, translation, lang, to).map(|(a, b)| (a.text, b.text));
    let both = |a: &str, b: &str| Some((a.to_string(), b.to_string()));
    assert_eq!(words("المبلغ لا يزيد عن 5,000 ريال", "The amount is more than 5,000 riyals", "ar", "en"), both("لا يزيد عن", "more than"));
    assert_eq!(words("The amount is not more than 5,000 riyals", "رقم 5,000 ریال سے زیادہ ہے", "en", "ur"), both("not more than", "سے زیادہ"));
    assert_eq!(words("رقم 5,000 ریال سے زیادہ نہیں ہے", "The amount is more than 5,000 riyals", "ur", "en"), both("سے زیادہ نہیں", "more than"));
    // The نہیں that ends the sentence is the "not" of the limit and no answer
    assert_eq!(words("رعایت 15% سے زیادہ نہیں۔", "The discount is more than 15%.", "ur", "en"), both("سے زیادہ نہیں", "more than"));
    for (line, translation, lang, to) in [
        ("المبلغ لا يزيد عن 5,000 ريال", "The amount is at most 5,000 riyals", "ar", "en"),
        ("المبلغ لا يزيد عن 5,000 ريال", "The amount is not more than 5,000 riyals", "ar", "en"),
        // `compare` says these itself: no "not" is lost, or one that belongs to no limit
        ("We pay at least 5,000 riyals", "ندفع على الأكثر 5,000 ريال", "en", "ar"),
        ("We can't pay more than 5,000 riyals and won't sign", "ما نقدر ندفع أكثر من 5,000 ريال ونوقع", "en", "ar"),
    ] {
        assert_eq!(words(line, translation, lang, to), None, "{line}");
    }
}

/// رعایت 15% سے زیادہ نہیں۔: the نہیں that ends the sentence is the "not" of the limit. Behind a question it is an answer.
#[test]
fn a_not_that_ends_the_sentence_belongs_to_its_limit() {
    for (line, translation, lang, to) in [
        ("الخصم ما يزيد عن 15%", "رعایت 15% سے زیادہ نہیں", "ar", "ur"),
        ("The discount is at most 15%.", "رعایت 15% سے زیادہ نہیں۔", "en", "ur"),
        ("رعایت 15% سے زیادہ نہیں۔", "The discount is not more than 15%.", "ur", "en"),
        ("More than 5,000? No.", "5,000 سے زیادہ؟ نہیں۔", "en", "ur"),
    ] {
        let kinds: Vec<String> = compare(line, translation, Some(lang), Some(to)).into_iter().map(|d| d.kind).collect();
        assert!(kinds.is_empty(), "{line} | {translation}: {kinds:?}");
    }
    for (line, translation, lang, to) in [
        ("The discount is more than 15%.", "رعایت 15% سے زیادہ نہیں۔", "en", "ur"),
        ("رعایت 15% سے زیادہ نہیں۔", "The discount is more than 15%.", "ur", "en"),
        ("The discount is at least 15%.", "رعایت 15% سے زیادہ نہیں۔", "en", "ur"),
    ] {
        assert!(!compare(line, translation, Some(lang), Some(to)).is_empty(), "{line} | {translation}");
    }
}
