//! OpenAI GPT-6.3 Astra as a judge: the exact request, and which of its answers are a vote. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use madad_engines::testing::{JudgeContract, KEY, PretendVendor, Reply, check_judge, clip, option};
use madad_engines::{Choice, EngineError, JudgeAsk, Verdict, registry};
use serde_json::{Value, json};

const JUDGE: &str = "gpt-6.3-astra";
const ROUTE: &str = "POST /v1/responses";
const ASK: JudgeAsk<'static> = JudgeAsk { language: "en", sentence: "the discount is ___ this month", a: "15%", b: "50%" };

/// Neither A nor B: the same in both questions, so two of them are a vote. Whatever spoils it must take the vote away.
const HEARD: &str = r#"{"answer": "other", "words": "sixteen percent"}"#;

/// An answer as the pages describe it: some reasoning, then one message with `text`.
fn wrote(text: &str) -> Value {
    json!({
        "id": "resp_0f3a5c",
        "object": "response",
        "created_at": 1_798_160_400,
        "status": "completed",
        "error": null,
        "incomplete_details": null,
        "model": "gpt-6.3-astra",
        "output": [
            {"type": "reasoning", "id": "rs_0f3a5c", "summary": []},
            {
                "type": "message",
                "id": "msg_0f3a5c",
                "status": "completed",
                "role": "assistant",
                "content": [{"type": "output_text", "text": text, "annotations": [], "logprobs": []}]
            }
        ],
        "store": false,
        "usage": {
            "input_tokens": 220,
            "input_tokens_details": {"cached_tokens": 0, "cache_write_tokens": 0},
            "output_tokens": 110,
            "output_tokens_details": {"reasoning_tokens": 90},
            "total_tokens": 330
        }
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
async fn the_request_is_the_one_the_pages_describe_and_holds_nothing_else() {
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
            "model": "gpt-6.3-astra",
            "store": false,
            "input": [{"role": "user", "content": [
                {"type": "input_audio", "audio_url": format!("data:audio/wav;base64,{}", clip.wav_base64())},
                {"type": "input_text", "text": instruction},
            ]}],
            "reasoning": {"effort": "low"},
            "max_output_tokens": 2048,
            "text": {"format": {
                "type": "json_schema",
                "name": "heard",
                "strict": true,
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
        })
    };
    let requests = vendor.requests();
    assert_eq!(vendor.lines(), [ROUTE, ROUTE]);
    let bodies: Vec<Value> = requests.iter().map(|request| request.json()).collect();
    assert!(bodies.contains(&body(seven, nine)) && bodies.contains(&body(nine, seven)), "both orders, and not a word more");
    for request in &requests {
        assert_eq!(request.header("authorization"), format!("Bearer {KEY}"));
        assert_eq!(request.header("content-type"), "application/json");
        // What the judge's row says of the request.
        let sent = request.json();
        assert_eq!(sent["store"].to_string(), option(JUDGE, "store"));
        assert_eq!(sent["reasoning"]["effort"], option(JUDGE, "reasoning.effort"));
        assert_eq!(sent["max_output_tokens"].to_string(), option(JUDGE, "max_output_tokens"));
        assert_eq!(sent["text"]["format"]["type"], option(JUDGE, "text.format"));
        let sound = sent["input"][0]["content"][0]["audio_url"].as_str().unwrap();
        assert_eq!(sound.split_once(',').unwrap().0, option(JUDGE, "input_audio"));
    }
}

/// Left out, `store` means true, and the vendor keeps the answer for at least 30 days.
#[tokio::test]
async fn every_question_says_that_nothing_is_to_be_stored() {
    let (_, vendor) = decide(&wrote(HEARD), &wrote(HEARD)).await;
    let stored: Vec<Value> = vendor.requests().iter().map(|request| request.json()["store"].clone()).collect();
    assert_eq!(stored, [json!(false), json!(false)]);
}

#[tokio::test]
async fn the_reading_it_hears_both_times_wins() {
    let (a, b) = (wrote(r#"{"answer": "A", "words": "percent off"}"#), wrote(r#"{"answer": "B", "words": "percent off"}"#));
    let (verdict, vendor) = decide(&a, &b).await;
    // "A" to the question as it was asked and "B" to the changed one is the reading A; the other way round it is B.
    let first = vendor.requests()[0].json()["input"][0]["content"][1]["text"].to_string();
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
async fn a_refusal_or_an_empty_answer_is_no_vote() {
    let text = json!({"type": "output_text", "text": HEARD, "annotations": []});
    let refusal = json!({"type": "refusal", "refusal": "I'm sorry, I cannot help with that."});
    for (answer, why) in [
        (changed("/output/1/content", json!([refusal])), "a refusal"),
        (changed("/output/1/content", json!([text, refusal])), "a refusal after an answer"),
        (changed("/output/1/content", json!([refusal, text])), "a refusal before an answer"),
        (changed("/output/1/content", json!([])), "a message without a text"),
        (changed("/output/1/content", json!([{"type": "output_text"}])), "a text that is not there"),
        (changed("/output/1/content", json!([{"type": "something_new", "text": HEARD}])), "a kind nobody knows"),
        (changed("/output", json!([])), "nothing at all"),
        (changed("/output/1", json!({"type": "reasoning", "content": [{"type": "reasoning_text", "text": HEARD}]})), "only reasoning"),
    ] {
        assert_eq!(choice(&answer).await, Choice::CannotTell, "{why}");
        // One good answer beside it does not help.
        assert_eq!(decide(&answer, &wrote(HEARD)).await.0.unwrap().choice, Choice::CannotTell, "{why}, once");
    }
}

#[tokio::test]
async fn an_answer_that_was_cut_off_is_no_vote() {
    // The text is whole each time: only the status says that it must not count.
    for reason in ["max_output_tokens", "content_filter"] {
        let mut cut = changed("/status", json!("incomplete"));
        cut["incomplete_details"] = json!({"reason": reason});
        assert_eq!(choice(&cut).await, Choice::CannotTell, "{reason}");
    }
    assert_eq!(choice(&changed("/output/1/status", json!("incomplete"))).await, Choice::CannotTell, "the message alone");
}

#[tokio::test]
async fn a_failure_inside_a_good_status_is_a_failure() {
    let mut failed = changed("/status", json!("failed"));
    failed["error"] = json!({"code": "server_error", "message": "The model failed."});
    assert_eq!(decide(&failed, &wrote(HEARD)).await.0.err(), Some(EngineError::BadAnswer));
    for status in ["in_progress", "queued", "cancelled", "Completed", ""] {
        let answer = changed("/status", json!(status));
        assert_eq!(decide(&answer, &answer).await.0.err(), Some(EngineError::BadAnswer), "{status}");
    }
}

#[tokio::test]
async fn what_it_says_on_the_way_is_not_its_answer() {
    let message = |phase: &str, text: &str| {
        json!({"type": "message", "status": "completed", "phase": phase, "content": [{"type": "output_text", "text": text}]})
    };
    let ninety = r#"{"answer": "other", "words": "ninety percent"}"#;
    let both = changed("/output", json!([message("commentary", ninety), message("final_answer", HEARD)]));
    assert_eq!(choice(&both).await, Choice::Other("sixteen percent".into()));
    assert_eq!(choice(&changed("/output", json!([message("commentary", HEARD)]))).await, Choice::CannotTell);
    let two_answers = changed("/output", json!([message("final_answer", HEARD), message("final_answer", HEARD)]));
    assert_eq!(choice(&two_answers).await, Choice::CannotTell);
}

#[tokio::test]
async fn the_cost_counts_the_reasoning_once() {
    let cost = async |answer: Value| decide(&answer, &answer).await.0.unwrap().cost_micro_usd;
    // 220 in at 8 USD a million and 110 out at 40 USD, the 90 of the reasoning among them; and twice.
    assert_eq!(cost(wrote(HEARD)).await, 2 * (1_760 + 4_400));
    // Not counted by the vendor: the usual 200 of the instruction, 24 of 1.2 s of sound and 200 out.
    assert_eq!(cost(changed("/usage", Value::Null)).await, 2 * (1_792 + 8_000));
}

#[tokio::test]
async fn the_longest_clip_fits_into_one_request() {
    let longest = registry::info(JUDGE).unwrap().max_ms;
    assert!("data:audio/wav;base64,".len() + clip(longest).wav_base64().len() <= 50 * 1024 * 1024, "50 MiB for one data URL");
    let vendor = PretendVendor::start().await;
    assert_eq!(vendor.judge(JUDGE).decide(&clip(longest + 1), &ASK).await.err(), Some(EngineError::TooLarge));
    assert!(vendor.requests().is_empty());
}
