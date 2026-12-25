//! Every list of words is read when it is needed first, and that takes a moment. In a call the first line would wait for it, and
//! with it the first card. A program that has called [`ready`] has them all.

use std::sync::Once;

use madad_core::names::NameList;
use madad_record::facts::{HeardLine, finished};
use madad_record::record::{CallState, Line, State};
use serde_json::{Value, json};

use crate::checks::{Checks, Step};
use crate::look::Look;
use crate::pack::Pack;
use crate::{days, promises, rules, soft_yes, words};

/// A price, a promise, a day and a time of prayer in each way of writing, so that every list has its turn. All of it is invented,
/// and nobody ever sees it.
const LINES: [(&str, &str); 4] = [
    ("en", "I'll pay for the logo on Thursday after Asr, and 4,000 riyals for the website."),
    ("ar", "بدفع الشعار يوم الخميس بعد العصر، والموقع بـ 4,000 ريال."),
    ("ur", "میں لوگو کی ادائیگی جمعرات کو عصر کے بعد کروں گا، اور ویب سائٹ کے 4,000 ریال۔"),
    ("ur-Latn", "Main logo ki payment jumeraat ko asr ke baad karunga, website ke 4,000 riyal."),
];

/// Reads all lists. A second time costs nothing.
pub fn ready() {
    static READ: Once = Once::new();
    READ.call_once(|| {
        words::ready();
        days::ready();
        promises::ready();
        rules::ready();
        soft_yes::ready();
        // The crates below have lists of their own. A call that needs all of them reads them.
        made_up_call();
    });
}

/// How often the first look was asked in it and gave an answer that fits.
fn made_up_call() -> Option<u32> {
    let state: CallState = serde_json::from_value(json!({
        "contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed", "file_id": "p_1",
        "sides": {"me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA"}, "them": {"lang": "ur", "tz": "Asia/Karachi", "country": "PK"}}
    }))
    .ok()?;
    let mut checks = Checks::new();
    checks.state(&state, 0);
    checks.pack(checks.pick(), Pack::read(&file().to_string()).ok()?);
    for (n, (lang, text)) in (1..).zip(LINES) {
        let (step, _) = checks.line(&line(n, lang, text)?);
        if let Step::Look(id) = step {
            let question: Value = serde_json::from_str(&checks.question(&id)?.call()).ok()?;
            checks.look(&id, Look::new(answer(&question)));
        }
    }
    Some(checks.counts().answers)
}

fn file() -> Value {
    let proof = json!([{"kind": "document", "file_id": "f_1", "name": "offer.pdf", "page": 1, "quote": "Website: 5,000 riyals", "quote_lang": "en"}]);
    let logo = json!({"en": "Logo payment", "ar": "دفعة الشعار", "ur": "لوگو کی ادائیگی"});
    json!({
        "pack": "1.0", "version": 1, "file_id": "p_1", "kind": "client", "money": {"bare": "SAR", "riyal": "SAR"},
        "topics": [
            {"id": "t-website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}, "words": {"en": ["website"], "ur-Latn": ["website"]},
             "deal": {"value": {"kind": "amount", "value": 5_000, "unit": "SAR"}, "proof": proof}},
            {"id": "t-logo", "kind": "promise", "names": logo, "words": {}}
        ],
        "promises": [{"id": "k-logo", "topic": "t-logo", "by": "them", "what": logo, "due": "2026-12-20", "times": 1, "proof": proof}],
        "private": {"rules": [{"id": "r-1", "topic": "t-website", "kind": "price", "op": "at_least", "value": {"kind": "amount", "value": 4_500, "unit": "SAR"},
                               "text": "Not below 4,500"}]}
    })
}

fn line(n: u64, lang: &str, text: &str) -> Option<Line> {
    let (start_ms, end_ms) = (n * 5_000, n * 5_000 + 4_000);
    let (shown, mut facts) = finished(&HeardLine { text, lang, start_ms, end_ms, words: &[] }, &NameList::new(&[]));
    for (fact, k) in facts.iter_mut().zip(1..) {
        (fact.id, fact.state) = (format!("them-{n}/f{k}"), State::Clear);
    }
    let line = json!({"id": format!("them-{n}"), "side": "them", "n": n, "rev": 1, "state": "clear", "start_ms": start_ms, "end_ms": end_ms, "lang": lang, "ears": 2,
                      "heard": {"text": text}, "shown": shown, "facts": facts});
    serde_json::from_value(line).ok()
}

/// A promise, in which each number is the price of the website.
fn answer(question: &Value) -> Value {
    let facts = question["line"]["facts"].as_array().into_iter().flatten();
    let facts: Vec<Value> = facts.map(|fact| json!({"f": fact["f"], "topic": "t-website", "is": "total", "use": "now", "covers": []})).collect();
    json!({"act": "promise", "use": "now", "facts": facts, "includes": [], "new_topics": [], "asks_me": false, "answer_from": "none"})
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_made_up_call_goes_the_whole_way() {
        assert_eq!(made_up_call(), Some(LINES.len() as u32), "each of its lines is asked about, and the answer fits");
    }
}
