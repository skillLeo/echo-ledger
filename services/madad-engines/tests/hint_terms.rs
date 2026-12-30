//! The word hints against the table the server's test reads too (web/tests/Unit/HintTermsTableTest.php). The server cuts a
//! number, a day, a month or a price out of a term; this guard drops the whole term when the server would have sent another text.
#![allow(clippy::unwrap_used)]

use madad_engines::terms::{TermRules, check, holds_a_number};
use serde_json::Value;

/// Whether an engine is sent `term`, asked at the one door that every engine's names go through.
fn goes_out(term: &str) -> bool {
    check(&[term.to_owned()], &TermRules::up_to(1)).terms == [term]
}

#[test]
fn a_term_passes_exactly_when_the_server_sends_it_as_it_is() {
    let table: Value = serde_json::from_str(include_str!("../../madad-core/data/hint_terms.json")).unwrap();
    let rows = table["rows"].as_array().unwrap();
    assert!(rows.len() >= 250, "only {} terms", rows.len());
    let mut wrong = Vec::new();
    for row in rows {
        let term = row["term"].as_str().unwrap();
        if goes_out(term) != (row["send"].as_str() == Some(term)) {
            wrong.push(format!("{}: {term}", row["lang"]));
        }
        // What the server sends must never be stopped here.
        if let Some(send) = row["send"].as_str().filter(|send| !goes_out(send)) {
            wrong.push(format!("{}: {send}, as the server sends it", row["lang"]));
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

#[test]
fn a_small_number_word_never_goes_out_though_it_can_be_a_name() {
    for name in ["Khalid Three", "One", "Hotel Saat", "سبعة", "مطعم سبعة", "واحد", "سات", "May", "ثلاثاء"] {
        assert!(!holds_a_number(name) && !goes_out(name), "{name}");
    }
    assert!(goes_out("Wahid"));
}
