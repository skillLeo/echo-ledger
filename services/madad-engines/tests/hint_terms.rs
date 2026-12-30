//! The word hints against the table the server's test reads too (web/tests/Unit/HintTermsTableTest.php). A day, a month, a price
//! or a small number is cut out of a term here as it is there, and the same name is left. A larger number the server cuts out
//! too; this guard drops the whole term then.
#![allow(clippy::unwrap_used)]

use madad_engines::terms::{TermRules, check, holds_a_number};
use serde_json::Value;

/// What an engine is sent of `term`, asked at the one door that every engine's names go through.
fn sent(term: &str) -> Option<String> {
    check(&[term.to_owned()], &TermRules::up_to(1)).terms.pop()
}

#[test]
fn an_engine_gets_of_a_term_what_the_server_sends_of_it() {
    let table: Value = serde_json::from_str(include_str!("../../madad-core/data/hint_terms.json")).unwrap();
    let rows = table["rows"].as_array().unwrap();
    assert!(rows.len() >= 250, "only {} terms", rows.len());
    let (mut wrong, mut cut) = (Vec::new(), 0);
    for row in rows {
        let (term, send) = (row["term"].as_str().unwrap(), row["send"].as_str());
        // A term that the server sends whole has no number for this guard either.
        let is_dropped = send != Some(term) && holds_a_number(term);
        let wanted = send.filter(|_| !is_dropped);
        cut += usize::from(wanted.is_some_and(|wanted| wanted != term));
        let got = sent(term);
        if got.as_deref() != wanted {
            wrong.push(format!("{}: {term} went as {got:?}, not {wanted:?}", row["lang"]));
        }
        // What the server sends must never be stopped here, nor cut once more.
        if let Some(send) = send.filter(|send| sent(send).as_deref() != Some(*send)) {
            wrong.push(format!("{}: {send}, as the server sends it", row["lang"]));
        }
    }
    assert!(wrong.is_empty(), "{} of {}: {wrong:#?}", wrong.len(), rows.len());
    assert!(cut >= 60, "only {cut} terms are cut");
}

#[test]
fn a_small_number_word_never_goes_out_though_it_can_be_a_name() {
    for (name, left) in [
        ("Khalid Three", Some("Khalid")), ("One", None), ("Hotel Saat", Some("Hotel")), ("سبعة", None), ("مطعم سبعة", Some("مطعم")),
        ("واحد", None), ("سات", None), ("May", None), ("May Khan", Some("Khan")), ("ثلاثاء", None), ("Wahid", Some("Wahid")),
    ] {
        assert!(!holds_a_number(name), "{name}");
        assert_eq!(sent(name).as_deref(), left, "{name}");
    }
}
