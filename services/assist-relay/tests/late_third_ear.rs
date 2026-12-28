//! OpenAI is the only second ear and takes its time: until its answer is there a number is grey or red and never looks sure, and a card that
//! comes late says what it says on any other day. The engine only pretends, all words are invented, and the clock is the test's own.

mod checks;
mod common;
mod hearing;
mod paper;
mod stage;

use std::time::Duration;

use checks::{World, cards, james, price};
use serde_json::{Value, json};

use stage::{AGAIN, App, EAR2, relay_without_keys, says};

/// (language, what ear 1 heard, another number in the same sentence)
const LINES: [(&str, &str, &str); 3] = [
    (
        "ar",
        "أقدر أدفع سبعة آلاف ريال",
        "أقدر أدفع تسعة آلاف ريال",
    ),
    (
        "ur",
        "میں ستر ہزار ریال دے سکتا ہوں",
        "میں ستتر ہزار ریال دے سکتا ہوں",
    ),
    (
        "en",
        "I can pay seven thousand riyals.",
        "I can pay eleven thousand riyals.",
    ),
];
/// Longer than anybody waits for an answer.
const NEVER: u64 = 600_000;

/// Every state of the line's number that a window showed, with its time after the end of the line.
async fn shown(rights: &[&str], lang: &str, line: &str, after_ms: u64, heard: &'static str) -> Vec<(u64, String)> {
    let relay = relay_without_keys();
    relay.keys(&["openai"]);
    relay.stage.does("gpt-transcribe", says(after_ms, heard));
    let mut app = App::new(&relay, rights).await;
    app.line(line, lang, "").await;
    app.pass(15_000).await;
    assert_eq!(relay.stage.who()[0], "gpt-transcribe", "{lang}");
    let number = |(after, message): &(u64, Value)| {
        let state = message.pointer("/data/line/facts/0/state")?.as_str()?;
        Some((*after, state.to_owned()))
    };
    app.seen.iter().filter_map(number).collect()
}

#[tokio::test(start_paused = true)]
async fn a_number_never_looks_sure_before_the_answer_is_there() {
    for (lang, line, other) in LINES {
        for after_ms in [500, 1_500, 3_000, NEVER] {
            for (heard, ends_as) in [(line, "clear"), (other, "ask")] {
                let what = format!("{lang}, after {after_ms} ms, {ends_as}");
                let shown = shown(EAR2, lang, line, after_ms, heard).await;
                assert!(!shown.is_empty(), "{what}: the number was never there");
                for (at, state) in &shown {
                    let is_open = ["held", "checking", "ask", "not_checked"].contains(&state.as_str());
                    assert!(is_open || (*at >= after_ms && state == "clear"), "{what}: {shown:?}");
                }
                let last = &shown.last().unwrap().1;
                let ends_as = if after_ms == NEVER { "not_checked" } else { ends_as };
                assert_eq!(last, ends_as, "{what}: {shown:?}");
            }
        }
    }
}

/// The same when the relay may also listen to an open number again.
#[tokio::test(start_paused = true)]
async fn another_number_never_looked_sure_at_any_time() {
    for (lang, line, other) in LINES {
        for after_ms in [500, 1_500, 3_000, NEVER] {
            let shown = shown(AGAIN, lang, line, after_ms, other).await;
            let is_sure = shown.iter().any(|(_, state)| state == "clear");
            assert!(!is_sure, "{lang}, after {after_ms} ms: {shown:?}");
        }
    }
}

/// What our user reads on a card. Its number, its time and its place in the call are other ones each time.
fn words_of(card: &Value) -> Value {
    let mut card = card.clone();
    if let Some(fields) = card.as_object_mut() {
        fields.retain(|field, _| !matches!(field.as_str(), "id" | "since_ms" | "file_id"));
    }
    card
}

#[tokio::test]
async fn a_card_that_comes_late_says_what_it_says_at_once() {
    let after = |ms: u64, ends_as: Option<&'static str>| async move {
        let world = World::simple().await;
        let mut app = world.call(&james()).await;
        app.say("line.final", json!({"line": price(1, 7_100, "held", 1)})).await;
        let early = cards(&app.stay(Duration::from_millis(ms)).await);
        assert_eq!(early, Vec::<Value>::new(), "{ms} ms: no card for a number that is still open");
        if let Some(state) = ends_as {
            app.say("line.settled", json!({"line": price(1, 7_100, state, 2)})).await;
        }
        cards(&app.stay(Duration::from_millis(1_000)).await)
    };
    let (at_once, half, one_and_a_half, three, never, red) = tokio::join!(
        after(0, Some("clear")),
        after(500, Some("clear")),
        after(1_500, Some("clear")),
        after(3_000, Some("clear")),
        after(3_000, None),
        after(3_000, Some("ask")),
    );
    assert_eq!(at_once.len(), 1, "{at_once:?}");
    for late in [half, one_and_a_half, three] {
        assert_eq!(late.iter().map(words_of).collect::<Vec<_>>(), [words_of(&at_once[0])]);
    }
    assert_eq!((never.len(), red.len()), (0, 0), "without the answer, and with another number, there is no card: {never:?} {red:?}");
}
