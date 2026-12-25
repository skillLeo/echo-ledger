//! The word hints against the table the server's test reads too (web/tests/Unit/HintTermsTableTest.php). The server cuts the
//! number out of a term; this guard drops the whole term when the server would have sent another text.
#![allow(clippy::unwrap_used)]

use madad_engines::terms::holds_a_number;
use serde_json::Value;

#[test]
fn a_term_passes_exactly_when_the_server_sends_it_as_it_is() {
    let table: Value = serde_json::from_str(include_str!("../../madad-core/data/hint_terms.json")).unwrap();
    let rows = table["rows"].as_array().unwrap();
    assert!(rows.len() >= 120, "only {} terms", rows.len());
    let mut wrong = Vec::new();
    for row in rows {
        let term = row["term"].as_str().unwrap();
        if holds_a_number(term) == (row["send"].as_str() == Some(term)) {
            wrong.push(format!("{}: {term}", row["lang"]));
        }
        // What the server sends must never be stopped here.
        if let Some(send) = row["send"].as_str() {
            if holds_a_number(send) {
                wrong.push(format!("{}: {send}, as the server sends it", row["lang"]));
            }
        }
    }
    assert!(wrong.is_empty(), "{wrong:#?}");
}

#[test]
fn a_small_number_word_is_a_name() {
    for name in ["Khalid Three", "One", "Hotel Saat", "سبعة", "مطعم سبعة", "واحد", "Wahid", "سات", "May", "ثلاثاء"] {
        assert!(!holds_a_number(name), "{name}");
    }
}
