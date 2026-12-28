//! `data/answers*.json`: what people really answer after a read back, in four writings. No friendly "maybe" is ever a yes.
//! A real yes that is missed costs one more tap: `MISSED` holds how many are, so that nobody loses one by accident.
//! `data/next-lines.json`: what they say right behind their yes, and whether it opens everything again.

mod common;

use common::{Call, WELL, line};
use madad_record::record::{AgreedState, Side};
use serde::Deserialize;
use serde_json::json;

/// For each writing: the real yeses that are not taken, and how many of them this crate refuses. The others are missed
/// because the shared number reader finds no answer in their words, so the ears never compare one: "Correct.", صح, درست and
/// "Sahi hai." also stand at the end of a question ("five thousand, correct").
const MISSED: [(&str, usize, usize); 4] =
    [("en", 1, 0), ("ar", 1, 0), ("ur", 1, 0), ("ur-Latn", 1, 0)];

#[derive(Deserialize)]
struct Row {
    lang: String,
    answer: String,
    yes: bool,
    offer: String,
}

fn rows() -> Vec<Row> {
    let files = [
        include_str!("../data/answers.json"),
        include_str!("../data/answers-2.json"),
        include_str!("../data/answers-3.json"),
    ];
    let read = |text| -> Vec<Row> { serde_json::from_str(text).expect("answers") };
    files.into_iter().flat_map(read).collect()
}

/// Whether the deal stands after this answer. `heard`: the ears found a yes in it, whatever the shared reader says.
fn is_agreed(row: &Row, read_aloud: bool, heard: bool) -> bool {
    let mut call = Call::new(&row.lang);
    call.them(&row.offer);
    call.act(|deals, now| deals.read_back(now));
    if read_aloud {
        call.me(&row.offer);
    } else {
        call.ms += 3_000;
        call.act(|deals, now| deals.i_said_it(now));
    }
    assert!(
        call.state_now() == AgreedState::WaitingThem,
        "not waiting: {}",
        row.offer
    );
    let from = call.ms + 600;
    let mut answer = line(
        "them-9",
        Side::Them,
        [from, from + 2_000],
        &row.answer,
        &row.lang,
        WELL,
    );
    if heard {
        answer.facts.retain(|fact| fact.kind != "yesno");
        answer.facts.push(common::from(json!({
            "id": "them-9/yes", "kind": "yesno", "value": "yes", "state": "clear", "ears": 2,
            "in_shown": [0, 1], "sound": [from, from + 2_000], "soft": false,
        })));
    }
    call.give(answer);
    call.state_now() == AgreedState::Agreed
}

#[test]
fn enough_answers_of_both_kinds() {
    for (lang, ..) in MISSED {
        let rows: Vec<Row> = rows().into_iter().filter(|row| row.lang == lang).collect();
        let yes = rows.iter().filter(|row| row.yes).count();
        assert!(
            rows.len() >= 80 && rows.len() - yes >= yes,
            "{lang}: {yes} of {}",
            rows.len()
        );
    }
}

#[test]
fn no_wrong_yes() {
    let wrong: Vec<String> = rows()
        .iter()
        .filter(|row| {
            let ways = [(true, false), (false, false), (true, true), (false, true)];
            !row.yes
                && ways
                    .iter()
                    .any(|(aloud, heard)| is_agreed(row, *aloud, *heard))
        })
        .map(|row| format!("{}: {}", row.lang, row.answer))
        .collect();
    assert!(wrong.is_empty(), "taken for a yes: {wrong:#?}");
}

#[test]
fn real_yeses_are_taken() {
    let mut report = Vec::new();
    for (lang, allowed, by_us) in MISSED {
        let rows: Vec<Row> = rows()
            .into_iter()
            .filter(|row| row.lang == lang && row.yes)
            .collect();
        let missed = |heard: bool| -> Vec<&str> {
            let missed = rows.iter().filter(|row| !is_agreed(row, true, heard));
            missed.map(|row| row.answer.as_str()).collect()
        };
        let (all, ours) = (missed(false), missed(true));
        if (all.len(), ours.len()) != (allowed, by_us) {
            report.push(format!(
                "{lang}: {} of {} missed: {all:#?}\nand by us: {ours:#?}",
                all.len(),
                rows.len()
            ));
        }
    }
    assert!(report.is_empty(), "{}", report.join("\n"));
}

/// Every short answer of the shared table behind a read back. A line that is no yes there never agrees to anything, whatever the ears say: also when
/// a fact of it says yes. And no yes of the table is taken for a refusal.
#[test]
fn a_short_answer_with_a_no_in_it_agrees_to_nothing() {
    let table: serde_json::Value = serde_json::from_str(madad_core::short_answers::SHORT_ANSWERS).expect("the table");
    let offers = [("en", "The website is 5,000 riyals."), ("ar", "الموقع بخمسة آلاف ريال."), ("ur", "ویب سائٹ پانچ ہزار ریال کی ہے۔"), ("ur-Latn", "Website paanch hazaar riyal ki hai.")];
    let mut wrong = Vec::new();
    for (lang, offer) in offers {
        for want in ["no", "ask"] {
            for answer in table["answers"][lang][want].as_array().expect("answers") {
                let row = Row { lang: lang.into(), answer: answer.as_str().expect("a text").into(), yes: false, offer: offer.into() };
                let ways = [(true, false), (false, false), (true, true), (false, true)];
                if ways.iter().any(|(aloud, heard)| is_agreed(&row, *aloud, *heard)) {
                    wrong.push(format!("{lang} {want}: {}", row.answer));
                }
            }
        }
    }
    assert!(wrong.is_empty(), "taken for a yes: {wrong:#?}");
}

/// "Why not" agrees when the ears' fact says yes: the record gives it one only behind a question.
#[test]
fn why_not_agrees_only_when_its_fact_says_yes() {
    for (lang, answer, offer) in [("en", "Why not.", "The website is 5,000 riyals."), ("ar", "ليش لا.", "الموقع بخمسة آلاف ريال."), ("ur", "جی، کیوں نہیں۔", "ویب سائٹ پانچ ہزار ریال کی ہے۔"), ("ur-Latn", "Kyun nahi.", "Website paanch hazaar riyal ki hai.")] {
        let row = Row { lang: lang.into(), answer: answer.into(), yes: true, offer: offer.into() };
        assert_eq!([is_agreed(&row, true, true), is_agreed(&row, true, false)], [true, false], "{answer}");
    }
}

#[derive(Deserialize)]
struct Next {
    lang: String,
    next: String,
    opens: bool,
}

/// "Yes, that works." and right behind it "And the app is free.": only what adds nothing leaves the yes as it is.
#[test]
fn the_line_behind_a_yes_is_read_like_the_yes() {
    let rows: Vec<Next> =
        serde_json::from_str(include_str!("../data/next-lines.json")).expect("next-lines.json");
    let offers = [
        ("en", "The website is 5,000 riyals.", "Yes, that works for me."),
        ("ar", "الموقع بخمسة آلاف ريال.", "نعم، تمام."),
        ("ur", "ویب سائٹ پانچ ہزار ریال کی ہے۔", "جی ہاں، ٹھیک ہے۔"),
        ("ur-Latn", "Website paanch hazaar riyal ki hai.", "Haan, theek hai."),
    ];
    let mut wrong = Vec::new();
    for (lang, offer, yes) in offers {
        let rows: Vec<&Next> = rows.iter().filter(|row| row.lang == lang).collect();
        assert!(rows.iter().filter(|row| row.opens).count() >= 14 && rows.iter().filter(|row| !row.opens).count() >= 10);
        for row in rows {
            let mut call = Call::new(lang);
            call.read_out(offer);
            call.them(yes);
            assert!(call.state_now() == AgreedState::Agreed, "{yes}");
            call.says(Side::Them, 700, &row.next);
            if (call.state_now() == AgreedState::Agreed) == row.opens {
                wrong.push(format!("{lang}: {} opens {}", row.next, row.opens));
            }
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}
