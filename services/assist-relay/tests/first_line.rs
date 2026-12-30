//! The first line of the first call waits for no table: they are built when the relay starts. Alone in its file, because a table
//! is built once in a program.

use std::time::Instant;

use assist_relay::hearing::compare;
use madad_core::names::NameList;
use madad_engines::terms::{TermRules, check};
use madad_record::facts::{Ear2Words, with_ear2};
use madad_record::output::SecondEar;
use serde_json::json;

const LINES: [(&str, &str); 3] = [
    (
        "en",
        "The mobile app is seven thousand riyals, and we start on Monday.",
    ),
    ("ar", "التطبيق بسبعة آلاف ريال، ونبدأ يوم الاثنين."),
    ("ur", "ایپ سات ہزار ریال کی ہے، اور ہم پیر کو شروع کریں گے۔"),
];

/// What the relay does with a line before it asks an engine, and with the answer.
fn a_line(lang: &str, text: &str) {
    let names = ["Omar", "Harbour Works", "خالد"].map(str::to_owned);
    assert_eq!(check(&names, &TermRules::up_to(3)).terms, names);
    let job: SecondEar = serde_json::from_value(json!({
        "line_id": "them-1", "side": "them", "start_ms": 1_500, "end_ms": 3_900, "lang": lang, "heard": text, "words": [], "facts": [],
    }))
    .unwrap();
    let ear2 = Ear2Words {
        text: text.to_owned(),
        lang: None,
        words: Vec::new(),
        ms: 0,
    };
    assert_eq!(with_ear2(&job, &ear2, &NameList::new(&[])).ears, 2);
}

#[test]
fn the_first_line_of_the_first_call_builds_no_table() {
    let began = Instant::now();
    compare::get_ready();
    let ready = began.elapsed();
    let began = Instant::now();
    for (lang, text) in LINES {
        a_line(lang, text);
    }
    let lines = began.elapsed();
    assert!(
        lines * 3 < ready,
        "three lines took {lines:?}, getting ready {ready:?}"
    );
}
