//! Every answer of `madad-core/data/short_answers.json` as a line of a call: what nobody can know is red and asked, and no line with a no in it ever
//! holds a yes, with one ear and with two.

mod facts_help;

use facts_help::{ear2, heard, job, names, state, words};
use madad_core::short_answers::SHORT_ANSWERS;
use madad_record::facts::{finished, question, with_ear2};
use madad_record::output::SecondEar;
use madad_record::record::{Fact, State};
use serde_json::{Value, json};

const LANGS: [&str; 4] = ["en", "ar", "ur", "ur-Latn"];

/// Language, yes, no or ask, and the words.
fn rows() -> Vec<(&'static str, &'static str, String)> {
    let table: Value = serde_json::from_str(SHORT_ANSWERS).unwrap();
    let mut out = Vec::new();
    for lang in LANGS {
        for want in ["yes", "no", "ask"] {
            out.extend(table["answers"][lang][want].as_array().unwrap().iter().map(|text| (lang, want, text.as_str().unwrap().to_owned())));
        }
    }
    out
}

fn answer(facts: &[Fact]) -> Option<&Fact> {
    facts.iter().find(|fact| fact.kind == "yesno")
}

fn says(fact: Option<&Fact>) -> Option<&str> {
    fact?.value.as_ref()?.as_str()
}

fn both(one: &str, other: &str, lang: &str) -> Vec<Fact> {
    let names = names();
    with_ear2(&job(one, lang, words(one, &[]), &names), &ear2(other), &names).facts
}

#[test]
fn one_ear_never_hears_a_yes_in_a_no() {
    let mut wrong = Vec::new();
    for (lang, want, text) in rows() {
        let (_, facts) = finished(&heard(&text, lang), &names());
        let got = says(answer(&facts));
        let is_right = if want == "yes" { got.is_none_or(|got| got == "yes") } else { got != Some("yes") && !facts.is_empty() };
        if !is_right || facts.iter().any(|fact| fact.state != State::Held) {
            wrong.push(format!("{lang} {want}: {text}: {got:?}"));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "Yeah, absolutely not": whatever the yes and whatever the no, no yes stands there that nobody asks about.
#[test]
fn no_yes_in_front_of_a_no_is_a_sure_yes() {
    let rows = rows();
    let of_lang = |lang: &'static str, want: &'static str| rows.iter().filter(move |row| row.0 == lang && row.1 == want).map(|row| row.2.trim_end_matches(['.', '۔']));
    let mut wrong = Vec::new();
    for lang in LANGS {
        for yes in of_lang(lang, "yes") {
            for text in of_lang(lang, "no").flat_map(|no| [format!("{yes}, {no}."), format!("{yes}. {no}.")]) {
                let is_sure = |fact: &Fact| fact.kind == "yesno" && says(Some(fact)) == Some("yes") && fact.state != State::Checking;
                if both(&text, &text, lang).iter().any(is_sure) {
                    wrong.push(format!("{lang}: {text}"));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "{}\n{}", wrong.len(), wrong.join("\n"));
}

#[test]
fn two_ears_ask_what_nobody_can_know_and_nothing_else() {
    let mut wrong = Vec::new();
    for (lang, want, text) in rows() {
        let facts = both(&text, &text, lang);
        let one = answer(&facts);
        let is_open = facts.iter().any(|fact| fact.state == State::Checking);
        let is_right = match want {
            "ask" => one.is_some_and(|fact| {
                let mut values: Vec<&str> = fact.readings.iter().filter_map(|reading| reading.value.as_ref()?.as_str()).collect();
                values.sort_unstable();
                fact.state == State::Checking && values == ["no", "yes"] && question("yesno", &fact.readings, lang, "en").is_some()
            }),
            "no" => !is_open && says(one) != Some("yes") && !facts.is_empty(),
            _ => !is_open && says(one).is_none_or(|got| got == "yes"),
        };
        if !is_right {
            wrong.push(format!("{lang} {want}: {text}: {:?}", facts.iter().map(|fact| format!("{} {} {:?}", state(fact), fact.kind, fact.value)).collect::<Vec<_>>()));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// Two ears that differ in the "no" are always asked, whichever of them heard it.
#[test]
fn two_ears_that_differ_in_the_no_always_ask() {
    let pairs = [
        ("ur", "جی بالکل", "جی بالکل نہیں"),
        ("ur", "ہاں", "ہاں نہیں"),
        ("ur", "ok", "ok نہیں"),
        ("ur", "کوئی مسئلہ نہیں", "کوئی مسئلہ"),
        ("ur", "کیوں نہیں", "نہیں"),
        ("ur", "کیوں نہیں", "ہاں"),
        ("ur-Latn", "ji bilkul", "ji bilkul nahi"),
        ("ar", "طبعًا", "طبعًا لا"),
        ("ar", "أوكي", "أوكي لا"),
        ("ar", "ما في مشكلة", "في مشكلة"),
        ("en", "Absolutely.", "Absolutely not."),
        ("en", "Yeah.", "Yeah, no."),
        ("en", "Why not.", "No."),
        // One ear heard a plain no, the other one that nobody can know.
        ("en", "No.", "No, okay."),
        ("ar", "لا", "لا، موافق"),
        ("ur", "نہیں", "ok نہیں"),
        // "No problem" is a yes only when its words stand together.
        ("en", "No problem.", "No, sir, problem."),
        ("en", "No problem.", "No. Problem."),
        ("ar", "لا مشكلة", "لا والله مشكلة"),
        ("ur", "کیوں نہیں", "کیوں بھائی، نہیں۔"),
    ];
    let mut wrong = Vec::new();
    for (lang, one, other) in pairs {
        for (one, other) in [(one, other), (other, one)] {
            let facts = both(one, other, lang);
            let has_yes = facts.iter().any(|fact| fact.state == State::Clear && says(Some(fact)) == Some("yes"));
            if has_yes || !facts.iter().any(|fact| fact.state == State::Checking) {
                wrong.push(format!("{lang}: {one} / {other}: {:?}", facts.iter().map(|fact| format!("{} {} {:?}", state(fact), fact.kind, fact.value)).collect::<Vec<_>>()));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// The line before asked for a yes, so ear 1's "why not" is one, and ear 2 has to hear the same.
#[test]
fn why_not_behind_a_question_is_a_yes_that_both_ears_need() {
    let names = names();
    let settled = |line: &str, other: &str| {
        let mut job: SecondEar = job(line, "ur", words(line, &[]), &names);
        for fact in job.facts.iter_mut().filter(|fact| fact.kind == "yesno") {
            fact.value = Some(json!("yes"));
            fact.readings[0].value = Some(json!("yes"));
        }
        let facts = with_ear2(&job, &ear2(other), &names).facts;
        answer(&facts).map(|fact| (state(fact), says(Some(fact)).unwrap_or_default().to_owned()))
    };
    assert_eq!(settled("کیوں نہیں", "کیوں نہیں"), Some(("clear", "yes".into())));
    assert_eq!(settled("جی، کیوں نہیں۔", "جی کیوں نہیں"), Some(("clear", "yes".into())));
    assert_eq!(settled("کیوں نہیں", "نہیں").map(|(state, _)| state), Some("checking"));
}

/// "جی بالکل! نہیں بھولوں گا": the yes and the "not" are two things, and neither of them goes away.
#[test]
fn a_yes_keeps_its_place_before_a_sentence_with_a_not() {
    for text in ["جی بالکل! نہیں بھولوں گا۔", "جی بلکل! نہیں بھولوں گا۔"] {
        let facts = both(text, text, "ur");
        let kinds: Vec<(&str, &str)> = facts.iter().map(|fact| (fact.kind.as_str(), state(fact))).collect();
        assert_eq!((says(answer(&facts)), kinds), (Some("yes"), vec![("yesno", "clear"), ("not", "clear")]), "{text}");
    }
}

/// A yes to one thing and a plain no to another, in two parts of one line: the no counts, and nobody is asked. A "but" behind it makes no "not yet"
/// of it, because that would be half a yes to a price they refused.
#[test]
fn a_plain_no_in_another_part_of_the_line_stays_a_no() {
    let mut wrong = Vec::new();
    for (lang, text) in [
        ("en", "Okay, thank you. No, that is all."),
        ("en", "Yeah, the meeting is on Monday. No, nothing else."),
        ("en", "Okay, bring it. No, no."),
        ("en", "Okay, I see. No, but thank you."),
        ("ar", "تمام، وصلني العرض. لا، بس شكرًا."),
        ("ur", "ٹھیک ہے، میں نے دیکھ لیا۔ نہیں، لیکن شکریہ۔"),
        ("ur", "جی ہاں، لا دیں، نہیں نہیں۔"),
    ] {
        let facts = both(text, text, lang);
        let one = answer(&facts);
        if says(one) != Some("no") || facts.iter().any(|fact| fact.state == State::Checking) {
            wrong.push(format!("{lang}: {text}: {:?}", facts.iter().map(|fact| format!("{} {} {:?}", state(fact), fact.kind, fact.value)).collect::<Vec<_>>()));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "No no. It is fine, send it": the yes behind the no may take it back, so neither of the two is sure.
#[test]
fn a_yes_behind_a_plain_no_is_asked() {
    let mut wrong = Vec::new();
    for (lang, text) in [
        ("en", "No way! Yes, let us do it."),
        ("en", "Not really. Okay, send it today."),
        ("ar", "لا لا. تمام، أرسل العقد."),
        ("ur", "نہیں نہیں۔ ٹھیک ہے، بھیج دیں۔"),
    ] {
        let facts = both(text, text, lang);
        if !answer(&facts).is_some_and(|one| one.state == State::Checking && question("yesno", &one.readings, lang, "en").is_some()) {
            wrong.push(format!("{lang}: {text}: {:?}", facts.iter().map(|fact| format!("{} {} {:?}", state(fact), fact.kind, fact.value)).collect::<Vec<_>>()));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "Okay, no, but thank you": what nobody can know stays a question, also with a "but" behind it.
#[test]
fn a_but_behind_an_unclear_answer_is_no_not_yet() {
    let mut wrong = Vec::new();
    for (lang, text) in [("en", "Okay, no, but thank you."), ("en", "Okay, I see. Absolutely not coming, but thank you."), ("ar", "تمام، لا، بس شكرًا."), ("ur", "ٹھیک ہے، نہیں، لیکن شکریہ۔")] {
        let facts = both(text, text, lang);
        if !answer(&facts).is_some_and(|one| one.state == State::Checking && says(Some(one)) != Some("not yet")) {
            wrong.push(format!("{lang}: {text}: {:?}", facts.iter().map(|fact| format!("{} {} {:?}", state(fact), fact.kind, fact.value)).collect::<Vec<_>>()));
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}

/// "No. Problem is the price." and "absolutely not an issue": no line of the table that holds no yes ever shows one, and none of them is asked
/// "Yes or no?" only because a sentence goes on behind its "not".
#[test]
fn a_no_whose_sentence_goes_on_shows_no_yes() {
    let table: Value = serde_json::from_str(SHORT_ANSWERS).unwrap();
    let cases: Vec<&Value> = table["no_answer"]["cases"].as_array().unwrap().iter().filter(|case| case["line"] == "no yes").collect();
    assert!(cases.len() >= 12);
    let mut wrong = Vec::new();
    for case in cases {
        let (lang, text) = (case["lang"].as_str().unwrap(), case["text"].as_str().unwrap());
        for facts in [finished(&heard(text, lang), &names()).1, both(text, text, lang)] {
            // "Surely not expensive, agreed" has a yes of its own behind the comma, and its "not" stays beside it.
            let has_yes = says(answer(&facts)) == Some("yes") && !facts.iter().any(|fact| fact.kind == "not");
            if facts.is_empty() || has_yes || facts.iter().any(|fact| fact.state == State::Checking && fact.kind == "yesno" && fact.readings.len() > 1) {
                wrong.push(format!("{lang}: {text}: {:?}", facts.iter().map(|fact| format!("{} {} {:?}", state(fact), fact.kind, fact.value)).collect::<Vec<_>>()));
            }
        }
    }
    assert!(wrong.is_empty(), "{}", wrong.join("\n"));
}
