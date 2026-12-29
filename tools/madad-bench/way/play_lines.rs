//! Lines of a call through the product's own code: the app's record (`madad-record`) on one side of the connection, the relay that hears a
//! line again on the other. Only the engines pretend: they say what the bench has kept of the real ones. One JSON object in for each line,
//! one out. The clock is not the real one, so ten seconds take a few milliseconds.
//!
//! ```text
//! {"lang": "ar", "ms": 3200, "names": [...], "ear1": {"text", "words", "ms"}, "ear2": {"text", "ms"}, "longer": {"text", "ms"}}
//! {"messages": [...], "start_ms": 500, "end_ms": 3700, "asked": [["mai-2.5", 3800], ["mai-2.5", 6800]]}
//! ```
//!
//! An ear without a text gives no answer. `longer` is what ear 2 hears in a clip with more around the line; `asked` tells whether somebody
//! wanted that. `real_way.py` puts this file beside the relay's tests, whose stage it uses, and builds it.
//!
//! With `ears` in place of `ear2` and `longer` the relay has the companies of its own row, in the order of its settings, and each of them says
//! its answers one after the other, the last one for every clip after it (`fast/measure.py`). `live` is the company that wrote the line:
//!
//! ```text
//! {"lang": "ar", "ms": 3200, "live": "soniox", "ear1": {...}, "ears": {"assemblyai-sync": [{"text", "ms"}, ...], "gpt-transcribe": [...]}}
//! ```
#[path = "../tests/stage/mod.rs"]
mod stage;

use std::io::{BufRead, Write};
use std::panic::{AssertUnwindSafe, catch_unwind};
use std::time::Duration;

use madad_engines::EngineError;
use madad_sound::{Encoder, Format, Side};
use serde_json::{Value, json};
use stage::{AGAIN, App, Does, Relay, fails, relay_of, relay_without_keys, says, voice};
use tokio::time::Instant;

/// The only engine with a key: ear 2 of every language.
const EAR2: &str = "mai-2.5";
/// The second ears that a line with `ears` can name, and whose key each of them needs.
const ROW: [(&str, &str); 2] = [("assemblyai-sync", "assemblyai"), ("gpt-transcribe", "openai")];
/// Nobody speaks in the first half second of a call.
const START: u64 = 500;
const PIECE: u64 = 100;
/// So long after its last word a line may still change.
const AFTER: u64 = 12_000;
/// And so long after it was final, when ear 1 was that late.
const AFTER_FINAL: u64 = 8_000;

fn does(answer: &Value) -> Does {
    let ms = answer["ms"].as_u64().unwrap_or(600);
    match answer["text"].as_str() {
        Some(text) => says(ms, Box::leak(text.to_owned().into_boxed_str())),
        None => fails(ms, EngineError::Network),
    }
}

/// 100 ms in which nobody speaks: a pause is what lets ear 2 begin before the line is finished.
fn silence() -> Vec<Vec<u8>> {
    let mut encoder = Encoder::new(Format::Opus).expect("an encoder");
    (0..5).map(|_| encoder.encode(&[0; 320]).expect("a packet").as_ref().to_vec()).collect()
}

/// The relay with the ears of this line. A name that is not in the row is a mistake of whoever asks, never an ear that says nothing.
fn relay_for(line: &Value) -> Relay {
    let Some(ears) = line["ears"].as_object() else {
        let relay = relay_without_keys();
        relay.keys(&["azure_mai"]);
        relay.stage.does_first(EAR2, &[does(&line["ear2"]), does(&line["longer"])]);
        return relay;
    };
    let relay = relay_of(|config| {
        // As on the day it is opened for customers.
        config.ears.engines.get_mut("assemblyai-sync").expect("its settings").opted_out = true;
    });
    let mut companies = Vec::new();
    for (name, answers) in ears {
        let (engine, company) = ROW.into_iter().find(|(engine, _)| *engine == name.as_str()).expect("an ear of the row");
        let answers: Vec<Does> = answers.as_array().expect("its answers").iter().map(does).collect();
        assert!(!answers.is_empty(), "an ear without an answer");
        relay.stage.does_first(engine, &answers);
        companies.push(company);
    }
    relay.keys(&companies);
    relay
}

async fn play(line: &Value, silence: &[Vec<u8>]) -> Value {
    let relay = relay_for(line);
    let mut app = App::new(&relay, AGAIN).await;
    let names = &line["names"];
    if names.as_array().is_some_and(|names| !names.is_empty()) {
        app.send(&json!({"type": "names", "call": app.record, "at_ms": app.at_ms(), "data": {"names": names}})).await;
        app.put("names", names.clone()).await;
    }
    let lang = line["lang"].as_str().unwrap_or("en");
    app.put("call", json!({"sides": {"me": {"lang": "en"}, "them": {"lang": lang}}})).await;

    let end = START + line["ms"].as_u64().unwrap_or(3_000).max(300).next_multiple_of(PIECE);
    let is_final = end + line["ear1"]["ms"].as_u64().unwrap_or(700).next_multiple_of(PIECE);
    let mut at = 0;
    while at < is_final.max(end + 3_000) {
        let speaks = (START..end).contains(&at);
        app.piece(Side::Them, at, if speaks { voice() } else { silence }).await;
        app.pass(PIECE).await;
        at += PIECE;
        if at == is_final {
            app.line_ended = Instant::now() - Duration::from_millis(is_final - end);
            let ear1 = &line["ear1"];
            let mut said = json!({"side": "them", "ear_line": START, "start_ms": START, "end_ms": end, "text": ear1["text"], "words": ear1["words"], "lang": lang});
            if let Some(live) = line["live"].as_str() {
                said["ear1"] = json!(live);
            }
            app.put("end", said).await;
        }
    }
    app.pass((end + AFTER).max(is_final + AFTER_FINAL) - at).await;
    let asked: Vec<Value> = relay.stage.asked().iter().map(|asked| json!([asked.engine, asked.clip_ms])).collect();
    let messages: Vec<&Value> = app.seen.iter().map(|(_, message)| message).collect();
    json!({"messages": messages, "start_ms": START, "end_ms": end, "asked": asked})
}

fn main() {
    let (mut out, silence) = (std::io::stdout().lock(), silence());
    for line in std::io::stdin().lock().lines() {
        let line: Value = serde_json::from_str(&line.expect("a line")).expect("JSON");
        let clock = || tokio::runtime::Builder::new_current_thread().enable_all().start_paused(true).build().expect("a runtime");
        let played = catch_unwind(AssertUnwindSafe(|| clock().block_on(play(&line, &silence)))).unwrap_or_else(|_| json!({"panic": true}));
        writeln!(out, "{played}").and_then(|()| out.flush()).expect("somebody reads");
    }
}
