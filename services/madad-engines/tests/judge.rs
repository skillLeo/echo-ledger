//! The two questions to a judge and what is made of its answers. The judge here is made up: its model's name says how
//! it answers. Every sentence is invented.
#![allow(clippy::unwrap_used)]

use std::sync::Arc;
use std::time::Duration;

use madad_engines::error::EngineError;
use madad_engines::http::{Auth, Http};
use madad_engines::info::{Build, Info, Kind, Region, Settings};
use madad_engines::judge::{JudgeDriver, JudgeReply, Question};
use madad_engines::price::{Price, Rate};
use madad_engines::terms::TermRules;
use madad_engines::testing::{KEY, PretendVendor, Reply, clip};
use madad_engines::{Choice, JudgeAsk, Verdict, engine::Pending};
use serde_json::json;

static MADE_UP: Info = Info {
    id: "made-up",
    kind: Kind::Judge,
    vendor: "Made Up",
    family: "made-up",
    models: &["hears-seven", "likes-the-first", "hears-eight", "changes-its-mind", "chats", "fails-once", "fails-and-is-slow", "slow"],
    regions: &[Region { name: "global", base: "https://judge.example" }],
    languages: &["en", "ar"],
    options: &[],
    key_env: "MADE_UP_API_KEY",
    auth: Auth { header: "authorization", prefix: "Bearer " },
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 60_000,
    keeps_copy: false,
    price: Price {
        rate: Rate::Tokens { input_per_million: 1_000_000, output_per_million: 2_000_000, sound_per_second: 32 },
        note: "",
        page: "https://judge.example",
        read_on: "2026-12-25",
    },
    build: Build::Judge(|setup| Arc::new(MadeUp { http: setup.http, model: setup.model })),
};

struct MadeUp {
    http: Http,
    model: &'static str,
}

impl JudgeDriver for MadeUp {
    fn answer(&self, question: Question) -> Pending<'_, Result<JudgeReply, EngineError>> {
        Box::pin(async move {
            let instruction = &question.instruction;
            // The pretend vendor keeps what a judge is told.
            self.http.send(self.http.post("/ask").body(instruction.clone())).await?;
            let seven_is_a = instruction.contains("A: \"seven\"");
            let text = match self.model {
                "hears-seven" => json!({"answer": if seven_is_a { "A" } else { "B" }, "words": "seven"}).to_string(),
                "likes-the-first" => json!({"answer": "A", "words": "seven"}).to_string(),
                "hears-eight" => json!({"answer": "other", "words": if seven_is_a { "eight" } else { "Eight." }}).to_string(),
                "changes-its-mind" => json!({"answer": "other", "words": if seven_is_a { "eight" } else { "eighty" }}).to_string(),
                "chats" => "I think it is A.".to_owned(),
                "fails-once" | "fails-and-is-slow" if seven_is_a => return Err(EngineError::Refused(500)),
                "fails-once" => json!({"answer": "A", "words": "nine"}).to_string(),
                _ => {
                    tokio::time::sleep(Duration::from_secs(60)).await;
                    String::new()
                }
            };
            Ok(JudgeReply { text, input_tokens: Some(100), output_tokens: Some(10) })
        })
    }
}

const ASK: JudgeAsk<'static> = JudgeAsk { language: "en", sentence: "the price is ___ thousand", a: "seven", b: "nine" };

async fn decide(model: &str, ask: &JudgeAsk<'_>) -> (Result<Verdict, EngineError>, PretendVendor) {
    let vendor = PretendVendor::start().await;
    vendor.always("POST /ask", Reply::status(200));
    let timeout_ms = Some(if model == "slow" { 300 } else { 30_000 });
    let settings = Settings { model: Some(model.into()), timeout_ms, ..Settings::on() };
    let judge = vendor.judge_of(&MADE_UP, KEY, &settings);
    (judge.decide(&clip(800), ask).await, vendor)
}

#[tokio::test]
async fn it_is_asked_twice_with_the_readings_changed_and_told_nothing_else() {
    let (verdict, vendor) = decide("hears-seven", &ASK).await;
    let verdict = verdict.unwrap();
    assert_eq!((verdict.judge, verdict.model, verdict.choice), ("made-up", "hears-seven", Choice::A));
    assert_eq!(verdict.cost_micro_usd, 2 * (100 + 20));

    let mut told: Vec<String> = vendor.requests().into_iter().map(|request| String::from_utf8(request.body).unwrap()).collect();
    told.sort();
    let instruction = |a: &str, b: &str| {
        format!(
            "You hear a short piece of a phone call in English. Two programs wrote different words at one place.\n\
             Sentence: \"the price is ___ thousand\"  A: \"{a}\"  B: \"{b}\"\n\
             Decide only by the sound. Do not use what would be normal, likely or polite.\n\
             Answer as JSON: {{\"answer\": \"A\" | \"B\" | \"other\" | \"cannot_tell\", \"words\": \"<what you hear at that place>\"}}"
        )
    };
    assert_eq!(told, [instruction("nine", "seven"), instruction("seven", "nine")]);
}

#[tokio::test]
async fn only_two_answers_that_agree_are_a_vote() {
    for (model, choice) in [
        ("likes-the-first", Choice::CannotTell),
        ("hears-eight", Choice::Other("eight".into())),
        ("changes-its-mind", Choice::CannotTell),
        ("chats", Choice::CannotTell),
    ] {
        assert_eq!(decide(model, &ASK).await.0.unwrap().choice, choice, "{model}");
    }
    let changed = JudgeAsk { a: "nine", b: "seven", ..ASK };
    assert_eq!(decide("hears-seven", &changed).await.0.unwrap().choice, Choice::B);
}

#[tokio::test]
async fn one_failed_or_late_answer_is_no_vote() {
    assert_eq!(decide("fails-once", &ASK).await.0.err(), Some(EngineError::Refused(500)));
    // The other answer would come after the time limit: the failure is told at once, not that.
    assert_eq!(decide("fails-and-is-slow", &ASK).await.0.err(), Some(EngineError::Refused(500)));
    assert_eq!(decide("slow", &ASK).await.0.err(), Some(EngineError::Timeout));
}

#[tokio::test]
async fn a_question_that_cannot_be_asked_is_not_sent() {
    for (ask, error) in [
        (JudgeAsk { language: "ur", ..ASK }, EngineError::Unsupported),
        (JudgeAsk { sentence: "the price is seven thousand", ..ASK }, EngineError::BadAsk),
        (JudgeAsk { sentence: "___ or ___", ..ASK }, EngineError::BadAsk),
        (JudgeAsk { b: " seven ", ..ASK }, EngineError::BadAsk),
        (JudgeAsk { a: "", ..ASK }, EngineError::BadAsk),
    ] {
        let (verdict, vendor) = decide("hears-seven", &ask).await;
        assert_eq!(verdict.err(), Some(error));
        assert!(vendor.requests().is_empty());
    }
    let vendor = PretendVendor::start().await;
    let judge = vendor.judge_of(&MADE_UP, KEY, &Settings::default());
    assert_eq!(judge.decide(&clip(800), &ASK).await.err(), Some(EngineError::Off));
    let judge = vendor.judge_of(&MADE_UP, "", &Settings::on());
    assert_eq!(judge.decide(&clip(800), &ASK).await.err(), Some(EngineError::Auth));
    assert!(vendor.requests().is_empty());
}
