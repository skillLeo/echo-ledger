//! Google Gemini 3.8 Flash as a judge: the exact request, and which of its answers are a vote. Every sentence is
//! invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{JudgeContract, KEY, PretendVendor, Reply, check_judge, clip, option};
use madad_engines::{Choice, EngineError, JudgeAsk, Verdict, registry};
use serde_json::{Value, json};

const JUDGE: &str = "gemini-3.8-flash";
const ROUTE: &str = "POST /v1beta/models/gemini-3.8-flash:generateContent";
const ASK: JudgeAsk<'static> = JudgeAsk { language: "en", sentence: "the discount is ___ this month", a: "15%", b: "50%" };

/// Neither A nor B: the same in both questions, so two of them are a vote. Whatever spoils it must take the vote away.
const HEARD: &str = r#"{"answer": "other", "words": "sixteen percent"}"#;

/// An answer as the page describes it: the model wrote `text` and came to its end.
fn wrote(text: &str) -> Value {
    json!({
        "candidates": [{
            "content": {"parts": [{"text": text, "thoughtSignature": "Q2lwaGVy"}], "role": "model"},
            "finishReason": "STOP",
            "index": 0
        }],
        "usageMetadata": {
            "promptTokenCount": 230,
            "candidatesTokenCount": 18,
            "totalTokenCount": 344,
            "promptTokensDetails": [{"modality": "TEXT", "tokenCount": 191}, {"modality": "AUDIO", "tokenCount": 39}],
            "thoughtsTokenCount": 96
        },
        "modelVersion": "gemini-3.8-flash",
        "responseId": "p7QxaZ2bN9"
    })
}

/// `wrote(HEARD)` with one place changed.
fn changed(place: &str, value: Value) -> Value {
    let mut answer = wrote(HEARD);
    *answer.pointer_mut(place).unwrap() = value;
    answer
}

/// The vendor gives `first` to the question that comes first, and `second` to the other one.
async fn decide(first: &Value, second: &Value) -> (Result<Verdict, EngineError>, PretendVendor) {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(&first.to_string()));
    vendor.on(ROUTE, Reply::json(&second.to_string()));
    let verdict = vendor.judge(JUDGE).decide(&clip(1_200), &ASK).await;
    (verdict, vendor)
}

async fn choice(answer: &Value) -> Choice {
    decide(answer, answer).await.0.unwrap().choice
}

#[tokio::test]
async fn it_keeps_to_the_contract() {
    check_judge(&JudgeContract { judge: JUDGE, route: ROUTE, good: &wrote(HEARD).to_string() }).await;
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes_and_holds_nothing_else() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(&wrote(HEARD).to_string()));
    let clip = clip(1_200);
    let (seven, nine) = ("سبعة آلاف", "تسعة آلاف");
    let ask = JudgeAsk { language: "ar", sentence: "السعر ___ ريال", a: seven, b: nine };
    vendor.judge(JUDGE).decide(&clip, &ask).await.unwrap();

    let body = |a: &str, b: &str| {
        let instruction = format!(
            "You hear a short piece of a phone call in Arabic. Two programs wrote different words at one place.\n\
             Sentence: \"السعر ___ ريال\"  A: \"{a}\"  B: \"{b}\"\n\
             Decide only by the sound. Do not use what would be normal, likely or polite.\n\
             Answer as JSON: {{\"answer\": \"A\" | \"B\" | \"other\" | \"cannot_tell\", \"words\": \"<what you hear at that place>\"}}"
        );
        json!({
            "contents": [{"parts": [
                {"text": instruction},
                {"inlineData": {"mimeType": "audio/wav", "data": clip.wav_base64()}},
            ]}],
            "generationConfig": {
                "responseFormat": {"text": {
                    "mimeType": "APPLICATION_JSON",
                    "schema": {
                        "type": "object",
                        "properties": {
                            "answer": {"type": "string", "enum": ["A", "B", "other", "cannot_tell"]},
                            "words": {"type": "string"},
                        },
                        "required": ["answer", "words"],
                        "additionalProperties": false,
                    },
                }},
                "thinkingConfig": {"thinkingLevel": "low"},
                "maxOutputTokens": 2048,
            },
            "store": false,
        })
    };
    let requests = vendor.requests();
    assert_eq!(vendor.lines(), [ROUTE, ROUTE], "no query: a key in an address ends up in logs");
    let bodies: Vec<Value> = requests.iter().map(|request| request.json()).collect();
    assert!(bodies.contains(&body(seven, nine)) && bodies.contains(&body(nine, seven)), "both orders, and not a word more");
    for request in &requests {
        assert_eq!(request.header("x-goog-api-key"), KEY, "the key alone, without Bearer");
        assert_eq!(request.header("content-type"), "application/json");
        // What the judge's row says of the request.
        let sent = request.json();
        let config = &sent["generationConfig"];
        assert_eq!(sent["store"].to_string(), option(JUDGE, "store"));
        assert_eq!(config["thinkingConfig"]["thinkingLevel"], option(JUDGE, "thinkingLevel"));
        assert_eq!(config["maxOutputTokens"].to_string(), option(JUDGE, "maxOutputTokens"));
        assert_eq!(config["responseFormat"]["text"]["mimeType"], option(JUDGE, "responseFormat"));
        assert_eq!(sent["contents"][0]["parts"][1]["inlineData"]["mimeType"], option(JUDGE, "inlineData"));
    }
}

#[tokio::test]
async fn the_reading_it_hears_both_times_wins() {
    let (a, b) = (wrote(r#"{"answer": "A", "words": "percent off"}"#), wrote(r#"{"answer": "B", "words": "percent off"}"#));
    let (verdict, vendor) = decide(&a, &b).await;
    // "A" to the question as it was asked and "B" to the changed one is the reading A; the other way round it is B.
    let first = vendor.requests()[0].json()["contents"][0]["parts"][0]["text"].to_string();
    let won = if first.contains(r#"A: \"15%\""#) { Choice::A } else { Choice::B };
    let verdict = verdict.unwrap();
    assert_eq!((verdict.judge, verdict.model, verdict.choice), (JUDGE, JUDGE, won));
    assert_eq!(choice(&a).await, Choice::CannotTell, "it likes the first reading, whatever that is");
    assert_eq!(choice(&wrote(HEARD)).await, Choice::Other("sixteen percent".into()));
}

#[tokio::test]
async fn only_the_exact_json_is_a_vote() {
    for text in [
        "",
        " ",
        "sixteen percent",
        r#"{"answer": "other", "words": "sixteen perc"#,
        "```json\n{\"answer\": \"other\", \"words\": \"sixteen percent\"}\n```",
        r#"I hear this: {"answer": "other", "words": "sixteen percent"}"#,
        r#"{"answer": "other", "words": "sixteen percent"} It is a little unclear."#,
        r#"{"answer": "C", "words": "sixteen percent"}"#,
        r#"{"answer": "Other", "words": "sixteen percent"}"#,
        r#"{"answer": "cannot_tell", "words": "sixteen percent"}"#,
        r#"[{"answer": "other", "words": "sixteen percent"}]"#,
    ] {
        assert_eq!(choice(&wrote(text)).await, Choice::CannotTell, "{text}");
    }
    // Small letters would be a vote if they were read as the large ones.
    let small = |letter: &str| wrote(&json!({"answer": letter, "words": "percent off"}).to_string());
    assert_eq!(decide(&small("a"), &small("b")).await.0.unwrap().choice, Choice::CannotTell);
}

#[tokio::test]
async fn an_answer_that_did_not_end_by_itself_is_no_vote() {
    // The text is whole each time: only the reason says that it must not count.
    for reason in ["MAX_TOKENS", "SAFETY", "RECITATION", "LANGUAGE", "OTHER", "PROHIBITED_CONTENT", "SPII", "CONTINUATION", "stop", ""] {
        assert_eq!(choice(&changed("/candidates/0/finishReason", json!(reason))).await, Choice::CannotTell, "{reason}");
    }
    assert_eq!(choice(&changed("/candidates/0/finishReason", Value::Null)).await, Choice::CannotTell, "no reason: it has not stopped");
}

#[tokio::test]
async fn a_refusal_or_an_empty_answer_is_no_vote() {
    let candidate = wrote(HEARD)["candidates"][0].clone();
    let mut blocked = wrote(HEARD);
    blocked["promptFeedback"] = json!({"blockReason": "SAFETY"});
    for (answer, why) in [
        (json!({"promptFeedback": {"blockReason": "PROHIBITED_CONTENT"}, "usageMetadata": {"promptTokenCount": 230}}), "the question is blocked"),
        (blocked, "blocked, whatever else is there"),
        (json!({"candidates": [{"finishReason": "SAFETY", "index": 0}]}), "stopped before a word"),
        (changed("/candidates", json!([])), "no candidate"),
        (changed("/candidates", json!([candidate, candidate])), "two candidates: nobody asked for a second"),
        (changed("/candidates/0/content", json!({"role": "model"})), "no parts"),
        (changed("/candidates/0/content/parts", json!([])), "an empty list of parts"),
        (changed("/candidates/0/content/parts/0", json!({"functionCall": {"name": "heard", "args": {}}})), "no text"),
    ] {
        assert_eq!(choice(&answer).await, Choice::CannotTell, "{why}");
        // One good answer beside it does not help.
        assert_eq!(decide(&answer, &wrote(HEARD)).await.0.unwrap().choice, Choice::CannotTell, "{why}, once");
    }
}

#[tokio::test]
async fn its_thinking_is_not_its_answer() {
    let thought = |text: &str| json!({"text": text, "thought": true});
    let nine = r#"{"answer": "other", "words": "ninety percent"}"#;
    let thinking_first = changed("/candidates/0/content/parts", json!([thought(nine), {"text": HEARD}]));
    assert_eq!(choice(&thinking_first).await, Choice::Other("sixteen percent".into()));
    let only_thinking = changed("/candidates/0/content/parts", json!([thought(HEARD)]));
    assert_eq!(choice(&only_thinking).await, Choice::CannotTell);
    let in_two_parts = changed("/candidates/0/content/parts", json!([{"text": &HEARD[..20]}, {"text": &HEARD[20..], "thought": false}]));
    assert_eq!(choice(&in_two_parts).await, Choice::Other("sixteen percent".into()), "one answer in two parts");
    let two_answers = changed("/candidates/0/content/parts", json!([{"text": HEARD}, {"text": HEARD}]));
    assert_eq!(choice(&two_answers).await, Choice::CannotTell);
}

#[tokio::test]
async fn the_cost_counts_the_thinking() {
    let cost = async |answer: Value| decide(&answer, &answer).await.0.unwrap().cost_micro_usd;
    // 230 in at 1.50 USD a million and 18 + 96 out at 7.50 USD: 1,200, and twice.
    assert_eq!(cost(wrote(HEARD)).await, 2 * 1_200);
    // Nothing thought: 230 in, 18 out.
    let not_thought = changed("/usageMetadata", json!({"promptTokenCount": 230, "candidatesTokenCount": 18}));
    assert_eq!(cost(not_thought).await, 2 * 480);
    // Not counted by the vendor: the usual 200 of the instruction, 39 of 1.2 s of sound and 200 out.
    assert_eq!(cost(changed("/usageMetadata", Value::Null)).await, 2 * 1_859);
}

#[tokio::test]
async fn the_longest_clip_fits_into_one_request() {
    let longest = registry::info(JUDGE).unwrap().max_ms;
    assert!(clip(longest).wav_base64().len() < 19_900_000, "20 MB with the instruction");
    let vendor = PretendVendor::start().await;
    assert_eq!(vendor.judge(JUDGE).decide(&clip(longest + 1), &ASK).await.err(), Some(EngineError::TooLarge));
    assert!(vendor.requests().is_empty());
}
