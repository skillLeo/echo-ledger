//! `data/answers.json`: what people really answer after a read back, in four writings. No friendly "maybe" is ever a yes.
//! A real yes that is missed costs one more tap: `MISSED` holds how many are, so that nobody loses one by accident.

mod common;

use common::{Call, WELL, line};
use madad_record::record::{AgreedState, Side};
use serde::Deserialize;
use serde_json::json;

/// For each writing: the real yeses that are not taken, and how many of them this crate refuses. The others are missed
/// because the shared number reader finds no answer in their words, so the ears never compare one.
const MISSED: [(&str, usize, usize); 4] =
    [("en", 1, 0), ("ar", 4, 3), ("ur", 4, 1), ("ur-Latn", 3, 1)];

#[derive(Deserialize)]
struct Row {
    lang: String,
    answer: String,
    yes: bool,
    offer: String,
}

fn rows() -> Vec<Row> {
    serde_json::from_str(include_str!("../data/answers.json")).expect("answers.json")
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
    if heard && answer.facts.iter().all(|fact| fact.kind != "yesno") {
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
            rows.len() >= 30 && rows.len() - yes >= yes,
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
