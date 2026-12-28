//! `data/short_answers.json`: "yeah, no", طبعًا لا, جی بالکل نہیں are a no, "no problem" and کوئی مسئلہ نہیں a yes, and what nobody can know is
//! asked. No row that is no yes ever becomes one, whichever language the line is taken for.

use madad_core::key_facts::{LANGS, answer};
use madad_core::short_answers::{SHORT_ANSWERS, Short, asks_for_yes, of};
use serde_json::Value;

struct Row {
    lang: &'static str,
    want: &'static str,
    text: String,
}

fn table() -> Value {
    serde_json::from_str(SHORT_ANSWERS).expect("data/short_answers.json is valid JSON")
}

fn rows() -> Vec<Row> {
    let table = table();
    let of = |lang: &'static str, want: &'static str| {
        let texts = table["answers"][lang][want].as_array().unwrap_or_else(|| panic!("{lang}: {want}")).clone();
        texts.into_iter().map(move |text| Row { lang, want, text: text.as_str().expect("a text").to_owned() })
    };
    LANGS.into_iter().flat_map(|lang| ["yes", "no", "ask"].into_iter().flat_map(move |want| of(lang, want).collect::<Vec<_>>())).collect()
}

/// As every caller has it: what nobody can know is "not yet".
fn as_answered(want: &str) -> &str {
    if want == "ask" { "not yet" } else { want }
}

#[test]
fn enough_answers_of_each_kind() {
    let rows = rows();
    for lang in ["en", "ar", "ur"] {
        let of = |want: Option<&str>| rows.iter().filter(|row| row.lang == lang && want.is_none_or(|want| row.want == want)).count();
        assert!(of(None) >= 60 && of(Some("yes")) >= 20 && of(Some("no")) >= 20 && of(Some("ask")) >= 15, "{lang}: {}", of(None));
    }
}

#[test]
fn every_answer_says_what_the_table_says() {
    let wrong: Vec<String> = rows()
        .iter()
        .filter_map(|row| {
            let got = answer(&row.text, Some(row.lang));
            (got != Some(as_answered(row.want))).then(|| format!("{}: {} is {got:?}, not {}", row.lang, row.text, row.want))
        })
        .collect();
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// An engine may give a line another language than it has, or none.
#[test]
fn in_no_language_is_a_no_or_a_question_a_yes() {
    let tags = LANGS.into_iter().map(Some).chain([None, Some("ar-AE"), Some("xx")]);
    let wrong: Vec<String> = tags
        .flat_map(|tag| rows().into_iter().filter(move |row| row.want != "yes" && (answer(&row.text, tag) == Some("yes") || of(&row.text, tag) == Some(Short::Yes))).map(move |row| format!("{tag:?}: {}", row.text)))
        .collect();
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "Yeah, absolutely not", "نعم، أكيد مو": whatever the yes and whatever the no.
#[test]
fn no_yes_in_front_of_a_no_is_a_yes() {
    let rows = rows();
    let of_lang = |lang: &'static str, want: &'static str| rows.iter().filter(move |row| row.lang == lang && row.want == want).map(|row| row.text.trim_end_matches(['.', '۔']));
    let mut wrong = Vec::new();
    for lang in LANGS {
        for yes in of_lang(lang, "yes") {
            for text in of_lang(lang, "no").flat_map(|no| [format!("{yes}, {no}."), format!("{yes}. {no}.")]) {
                if answer(&text, Some(lang)) == Some("yes") || matches!(of(&text, Some(lang)), Some(Short::Yes | Short::WhyNot)) {
                    wrong.push(format!("{lang}: {text}"));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}\n{}", wrong.len(), wrong.join("\n"));
}

/// What nobody can know is asked, and never settled as a no either.
#[test]
fn a_question_is_known_as_one() {
    let wrong: Vec<String> = rows().into_iter().filter(|row| (row.want == "ask") != (of(&row.text, Some(row.lang)) == Some(Short::Ask))).map(|row| format!("{}: {}", row.lang, row.text)).collect();
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "Why not" is a yes to a question, and a question of its own behind anything else.
#[test]
fn why_not_is_decided_by_the_line_before() {
    let mut wrong = Vec::new();
    for case in table()["after"]["cases"].as_array().expect("cases") {
        let (lang, text) = (case["lang"].as_str(), case["text"].as_str().expect("a text"));
        let is_why_not = of(text, lang) == Some(Short::WhyNot);
        let is_yes = is_why_not && case["before"].as_str().is_some_and(|before| asks_for_yes(before, lang));
        let got = if is_yes { Some("yes") } else { is_why_not.then_some("ask") };
        if got != case["answer"].as_str() || answer(text, lang) == Some("yes") {
            wrong.push(format!("{case}: {got:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// A sentence with a yes and a "not" of its own is no answer with both.
#[test]
fn a_not_of_another_sentence_is_no_answer() {
    let mut wrong = Vec::new();
    for case in table()["no_answer"]["cases"].as_array().expect("cases") {
        let (lang, text) = (case["lang"].as_str(), case["text"].as_str().expect("a text"));
        let got = of(text, lang).map(|short| match short {
            Short::Yes => "yes",
            Short::No => "no",
            Short::Ask | Short::WhyNot => "ask",
            Short::GoesOn => "goes on",
        });
        if case["line"] == "no yes" && answer(text, lang) == Some("yes") {
            wrong.push(format!("{case}: the whole line is a yes"));
        }
        if got.is_some() && got == case["never"].as_str() {
            wrong.push(format!("{case}: {got:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}
