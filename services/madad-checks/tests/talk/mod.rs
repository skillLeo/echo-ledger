//! A call in a few words, for every test of this crate: who says what, and what the first look answers.
#![allow(dead_code)]

use madad_checks::{Checks, Look, LookId, Out, Pack, Step};
use madad_core::key_facts::guess_lang;
use madad_core::names::NameList;
use madad_record::facts::{HeardLine, finished};
use madad_record::record::{CallState, Heard, Line, Side, State};
use serde_json::{Value, json};

/// The file of an invented client: 5,000 riyals were agreed for the website, the app has a price of its own.
pub fn pack() -> Value {
    json!({
        "pack": "1.0", "version": 1, "file_id": "p_test", "kind": "client", "money": {"bare": "SAR", "riyal": "SAR", "dollar": "USD"},
        "topics": [
            {"id": "t-website", "kind": "price", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"},
             "words": {"en": ["website", "site"], "ar": ["الموقع", "الويب سايت"], "ur": ["ویب سائٹ", "سائٹ"], "ur-Latn": ["website"]},
             "deal": {"value": {"kind": "amount", "value": 5000, "unit": "SAR"},
                      "proof": [{"kind": "call", "recording_id": "r_old", "start_ms": 872000, "end_ms": 875400, "said_by": "them", "quote": "Five thousand for the website is fine.",
                                 "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]}},
            {"id": "t-app", "kind": "price", "names": {"en": "Mobile app", "ar": "التطبيق", "ur": "موبائل ایپ"},
             "words": {"en": ["app", "mobile app"], "ar": ["التطبيق", "تطبيق الجوال"], "ur": ["ایپ", "موبائل ایپ"], "ur-Latn": ["app"]},
             "apart": {"how": "own_price", "proof": [{"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2, "quote": "Mobile app: separate price.", "quote_lang": "en"}]}},
            {"id": "t-first-payment", "kind": "payment", "names": {"en": "First payment", "ar": "الدفعة الأولى", "ur": "پہلی ادائیگی"},
             "words": {"en": ["first payment", "advance"], "ar": ["الدفعة الأولى", "مقدم"], "ur": ["پہلی ادائیگی", "ایڈوانس"], "ur-Latn": ["advance"]}}
        ]
    })
}

pub fn call(file_id: Option<&str>) -> Value {
    json!({
        "contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-22T11:00:00+03:00", "level": "needed", "file_id": file_id,
        "sides": {"me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA"}, "them": {"lang": "en", "tz": "Europe/London", "country": "GB"}}
    })
}

/// A finished line in which everything is clear.
pub fn line(id: &str, start_ms: u64, text: &str) -> Line {
    let (side, n) = id.split_once('-').expect("an id like them-5");
    let lang = guess_lang(text);
    let end_ms = start_ms + 1_000;
    let (shown, mut facts) = finished(&HeardLine { text, lang, start_ms, end_ms, words: &[] }, &NameList::new(&[]));
    for (i, fact) in facts.iter_mut().enumerate() {
        (fact.id, fact.state) = (format!("{id}/f{}", i + 1), State::Clear);
    }
    let ids: Vec<String> = facts.iter().map(|fact| fact.id.clone()).collect();
    for fact in &mut facts {
        if let Some(range) = &mut fact.range {
            range.with = ids[range.with[1..].parse::<usize>().expect("#1")].clone();
        }
    }
    Line {
        id: id.into(),
        side: if side == "me" { Side::Me } else { Side::Them },
        n: n.parse().expect("a number behind the side"),
        rev: 1,
        state: State::Clear,
        start_ms,
        end_ms: Some(end_ms),
        lang: Some(lang.into()),
        dialect: None,
        speaker: None,
        echo: false,
        cut: false,
        sound: None,
        ears: 2,
        ear2: None,
        heard: Some(Heard { text: text.into(), conf: None }),
        shown,
        translation: None,
        facts,
    }
}

/// A later message about the same line: all its facts are in this state now.
pub fn later(line: &Line, rev: u32, state: State) -> Line {
    let mut line = Line { rev, state, ..line.clone() };
    line.facts.iter_mut().for_each(|fact| fact.state = state);
    line
}

/// What the first look answers: the act, and for each fact its topic. Everything else is as in most lines.
pub fn answer(act: &str, facts: &[(&str, &str)]) -> Value {
    let facts: Vec<Value> = facts.iter().map(|(f, topic)| json!({"f": f, "topic": topic, "is": "total", "use": "now", "stance": "fixed", "better": "unknown", "covers": []})).collect();
    json!({"act": act, "use": "now", "facts": facts, "includes": [], "open": [], "yes_to": [], "new_topics": [], "asks_me": false, "answer_from": "none"})
}

pub fn state(checks: &mut Checks, call: &Value, at_ms: u64) -> Vec<Out> {
    let call: CallState = serde_json::from_value(call.clone()).expect("a state of the call");
    checks.state(&call, at_ms)
}

/// The pack of a file that was opened a moment ago: nobody has said anything yet, so nothing has to be looked at again.
pub fn give_pack(checks: &mut Checks, pack: &Value) -> Vec<Out> {
    let (looks, out) = late_pack(checks, pack);
    assert!(looks.is_empty(), "{looks:?}");
    out
}

/// The same after some lines: those that the first look has to see again, and what comes at once.
pub fn late_pack(checks: &mut Checks, pack: &Value) -> (Vec<LookId>, Vec<Out>) {
    let pack = Pack::read(&pack.to_string()).expect("a pack");
    checks.pack(checks.pick(), pack)
}

/// A call with the file of the invented client open.
pub fn open_call() -> Checks {
    let mut checks = Checks::new().with_extra_work();
    state(&mut checks, &call(Some("p_test")), 0);
    give_pack(&mut checks, &pack());
    checks
}

pub fn asked(step: Step) -> LookId {
    match step {
        Step::Look(id) => id,
        Step::Quiet => panic!("this line needs the first look"),
    }
}

/// A line that needs the first look, with its answer.
pub fn say(checks: &mut Checks, line: &Line, look: Value) -> Vec<Value> {
    let (step, out) = checks.line(line);
    assert!(out.is_empty(), "nothing comes before the answer");
    json(checks.look(&asked(step), Look::new(look)))
}

pub fn json(out: Vec<Out>) -> Vec<Value> {
    out.iter().map(|out| serde_json::to_value(out).expect("it can be sent")).collect()
}
