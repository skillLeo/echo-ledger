//! One question takes less than 1 ms: `cargo test --release --test speed -- --ignored --nocapture`

use std::time::{Duration, Instant};

use madad_answers::{By, Call, Known, Look, Pack, Question, answer};
use madad_say::Lang;

#[test]
#[ignore = "only a release build is as fast as the relay"]
fn one_question_takes_less_than_a_millisecond() {
    let f: serde_json::Value = serde_json::from_str(include_str!("questions.json")).unwrap();
    // The largest pack there is: 200 topics.
    let mut pack = f["pack"].clone();
    let topics = pack["topics"].as_array_mut().unwrap();
    let first = topics[0].clone();
    for n in topics.len()..200 {
        let mut t = first.clone();
        (t["id"], t["names"], t["words"]) = (format!("t-{n}").into(), serde_json::json!({"en": format!("Thing{n}")}), serde_json::json!({"en": [format!("thing{n}"), format!("part{n} thing")]}));
        topics.push(t);
    }
    let pack = Pack::read(pack).unwrap();
    let call: Call = serde_json::from_value(f["calls"]["busy"].clone()).unwrap();
    let look: Look = serde_json::from_value(serde_json::json!({"act": "question", "asks_me": true, "answer_from": "file"})).unwrap();
    let today = f["today"].as_str().unwrap();
    let mut times = Vec::new();
    for q in f["questions"].as_array().unwrap() {
        let speak = Lang::of(q["lang"].as_str().unwrap()).unwrap();
        let (q, k) = (Question { by: By::Them, text: q["text"].as_str().unwrap(), lang: speak.code(), look: Some(&look) }, Known { pack: Some(&pack), call: &call, today });
        let one = || {
            let start = Instant::now();
            std::hint::black_box(answer(&q, &k, speak, Lang::En));
            start.elapsed()
        };
        // The best of twenty: the rest is the other work of this machine. The first one reads the tables.
        times.push((0..20).map(|_| one()).min().unwrap());
    }
    println!("the slowest questions, and the time that only reading the words takes:");
    let mut slow: Vec<_> = times.iter().zip(f["questions"].as_array().unwrap()).collect();
    slow.sort_by_key(|(t, _)| std::cmp::Reverse(**t));
    for (t, q) in slow.iter().take(5) {
        let text = q["text"].as_str().unwrap();
        let read = (0..20).map(|_| (Instant::now(), madad_core::key_facts::read(text, None)).0.elapsed()).min().unwrap();
        println!("  {t:?} {read:?} {text}");
    }
    times.sort();
    // The other work of a busy machine can take all twenty tries of one question. More than one in twenty is our own.
    let (half, most) = (times[times.len() / 2], times[times.len() * 95 / 100 - 1]);
    println!("{} questions, 200 topics: half of them below {half:?}, 95 of 100 below {most:?}, the slowest {:?}", times.len(), times[times.len() - 1]);
    assert!(most < Duration::from_millis(1));
}
