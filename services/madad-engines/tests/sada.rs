//! EchoNova's speech to text: the exact request, what is made of its answer, and that the job is deleted after use.
//! Every sentence is invented.
#![allow(clippy::unwrap_used)]

use std::collections::HashSet;
use std::sync::Arc;
use std::time::Duration;

use madad_engines::testing::{Contract, KEY, PretendVendor, Reply, check_engine, clip, option, terms};
use madad_engines::{Ask, ClipEngine, EngineError, Heard, Settings};

const ROUTE: &str = "POST /v1/speech-to-text/sync";
const DELETE: &str = "DELETE /v1/speech-to-text/jobs/66e3f2a1c9d4b8a1f0e12345";
const GOOD: &str = r#"{
    "data": {
        "jobId": "66e3f2a1c9d4b8a1f0e12345",
        "status": "completed",
        "transcription": "أبغى تسعة آلاف درهم قبل الخميس، تمام؟",
        "durationSeconds": 1.2,
        "creditsConsumed": 2,
        "language": "ar",
        "numbersAsDigits": false,
        "identifySpeakers": false,
        "segments": [],
        "speakers": []
    },
    "success": true,
    "statusCode": 200,
    "errorMessage": null
}"#;
const DELETED: &str = r#"{"data": {"deleted": true}, "success": true, "statusCode": 200, "errorMessage": null}"#;
/// Longer than all tries of a delete.
const SOON: Duration = Duration::from_secs(60);

async fn vendor() -> PretendVendor {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(GOOD));
    vendor.always(DELETE, Reply::json(DELETED));
    vendor
}

fn deletes(vendor: &PretendVendor) -> Vec<String> {
    vendor.lines().into_iter().filter(|line| line.starts_with("DELETE")).collect()
}

/// `data` in the vendor's envelope.
fn answer(success: bool, data: &str) -> String {
    format!(r#"{{"data": {data}, "success": {success}, "statusCode": 200, "errorMessage": null}}"#)
}

#[tokio::test]
async fn it_keeps_to_the_contract() {
    check_engine(&Contract { engine: "sada", language: "ar", not_heard: "ur", before: &[], route: ROUTE, good: GOOD }).await;
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes() {
    let vendor = vendor().await;
    let clip = clip(1_200);
    vendor.engine("sada").hear(&clip, &Ask::new("ar", &[])).await.unwrap();

    let request = vendor.one(ROUTE);
    assert_eq!(request.header("authorization"), format!("Bearer {KEY}"));
    let parts = request.parts();
    let names: Vec<_> = parts.iter().map(|part| part.name.as_str()).collect();
    assert_eq!(names, ["file", "language", "numbers_as_digits"], "these fields and no other");
    assert_eq!((parts[0].mime.as_str(), parts[0].file_name.as_deref()), ("audio/wav", Some("clip.wav")));
    assert_eq!(parts[0].body, clip.wav(), "a WAV with its header: without one the length is guessed and billed wrongly");
    assert_eq!(parts[1].text(), "ar");
    assert_eq!(parts[2].text(), "false", "left out, it is true, and spoken numbers come back as digits");
    assert_eq!((parts[1].mime.as_str(), parts[2].mime.as_str()), ("", ""), "plain fields");
    // What the engine's row says of the request.
    assert_eq!(parts[2].text(), option("sada", "numbers_as_digits"));
    assert_eq!(parts[0].mime, option("sada", "file"));
}

#[tokio::test]
async fn arabic_with_english_inside_is_sent_as_arabic() {
    let vendor = vendor().await;
    let engine = vendor.engine("sada");
    for (ask, language) in [
        (Ask::new("ar", &[]), "ar"),
        (Ask::new("ar-AE", &[]), "ar"),
        (Ask::new("ar-mixed", &[]), "ar"),
        (Ask::new("ar", &[]).with_english(true), "ar"),
        (Ask::new("en", &[]), "en"),
        (Ask::new("en-GB", &[]).with_english(true), "en"),
    ] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let requests = vendor.requests();
        let request = requests.iter().rfind(|request| request.line == ROUTE).unwrap();
        assert_eq!(request.texts("language"), [language], "{ask:?}");
    }
}

#[tokio::test]
async fn no_name_is_ever_sent_and_all_are_counted_as_left_out() {
    let vendor = vendor().await;
    let names = terms(&["خالد", "Al Noor Trading", "الرياض"]);
    let heard = vendor.engine("sada").hear(&clip(1_200), &Ask::new("ar", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 3);
    let request = vendor.one(ROUTE);
    let body = String::from_utf8_lossy(&request.body);
    for word in ["terminology", "keywords", "خالد", "Al Noor", "الرياض"] {
        assert!(!body.contains(word), "{word} was sent");
    }
}

#[tokio::test]
async fn the_same_clip_again_is_a_new_request() {
    let vendor = vendor().await;
    let clip = clip(500);
    for _ in 0..3 {
        let engine = vendor.engine("sada");
        engine.hear(&clip, &Ask::new("ar", &[])).await.unwrap();
        engine.hear(&clip, &Ask::new("ar", &[])).await.unwrap();
    }
    let requests = vendor.requests();
    let keys: Vec<_> = requests.iter().filter(|request| request.line == ROUTE).map(|request| request.header("idempotency-key")).collect();
    assert_eq!(keys.len(), 6);
    assert_eq!(keys.iter().collect::<HashSet<_>>().len(), 6, "a key twice gives the old job, which is deleted: {keys:?}");
    for key in keys {
        assert!(key.len() == 32 && key.bytes().all(|b| b.is_ascii_hexdigit()), "1 to 200 printable characters without spaces: {key}");
    }
}

#[tokio::test]
async fn the_text_and_the_cost_come_back() {
    let vendor = vendor().await;
    let heard = vendor.engine("sada").hear(&clip(1_200), &Ask::new("ar", &[])).await.unwrap();
    let ms = heard.ms;
    assert_eq!(
        heard,
        Heard {
            engine: "sada",
            model: "sada-asr",
            text: "أبغى تسعة آلاف درهم قبل الخميس، تمام؟".into(),
            words: vec![],
            confidence: None,
            ms,
            billed_ms: 1_200,
            cost_micro_usd: 70, // 2 credits at 35 millionths of a dollar
            terms_dropped: 0,
        }
    );
    let short = vendor.engine("sada").hear(&clip(200), &Ask::new("ar", &[])).await.unwrap();
    assert_eq!((short.billed_ms, short.cost_micro_usd), (600, 35), "at least one credit");
}

async fn heard(reply: Reply) -> (Result<Heard, EngineError>, Vec<String>) {
    let vendor = vendor().await;
    vendor.on(ROUTE, reply);
    let engine = vendor.engine("sada");
    let heard = engine.hear(&clip(1_200), &Ask::new("ar", &[])).await;
    assert!(engine.copies_gone(SOON).await);
    (heard, deletes(&vendor))
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    let silence = answer(true, r#"{"jobId": "66e3f2a1c9d4b8a1f0e12345", "status": "completed", "transcription": "", "durationSeconds": null}"#);
    let (silent, deleted) = heard(Reply::json(&silence)).await;
    let silent = silent.unwrap();
    assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
    assert_eq!(deleted, [DELETE]);
}

#[tokio::test]
async fn an_answer_that_is_no_transcript_is_an_error_and_its_job_is_deleted() {
    let job = |rest: &str| format!(r#"{{"jobId": "66e3f2a1c9d4b8a1f0e12345", {rest}}}"#);
    let ready = job(r#""status": "completed", "transcription": "تمام""#);
    for (body, error) in [
        (answer(false, &ready), EngineError::BadAnswer),
        (answer(true, &job(r#""status": "failed", "error": "secretword""#)), EngineError::BadAnswer),
        (answer(true, &job(r#""status": "failed", "transcription": "تمام""#)), EngineError::BadAnswer),
        (answer(true, &job(r#""status": "completed""#)), EngineError::BadAnswer),
        (answer(true, &job(r#""status": "completed", "transcription": null"#)), EngineError::BadAnswer),
        (answer(true, &job(r#""status": "completed", "transcription": 9000"#)), EngineError::BadAnswer),
        (answer(true, &job(r#""transcription": "تمام""#)), EngineError::BadAnswer),
        (answer(true, &job(r#""status": "pending""#)), EngineError::Timeout),
    ] {
        assert_eq!(heard(Reply::json(&body)).await, (Err(error), vec![DELETE.to_owned()]), "{body}");
    }
    // The vendor's form of a failure, with a status that says success.
    let failed = r#"{"data": null, "success": false, "statusCode": 503, "errorMessage": "secretword"}"#;
    assert_eq!(heard(Reply::json(failed)).await, (Err(EngineError::BadAnswer), vec![]));
}

#[tokio::test]
async fn a_job_that_still_runs_is_no_answer() {
    let running = r#"{
        "data": {"jobId": "66e3f2a1c9d4b8a1f0e12345", "status": "processing", "resultUrl": "/v1/speech-to-text/jobs/66e3f2a1c9d4b8a1f0e12345"},
        "success": true, "statusCode": 202, "errorMessage": null
    }"#;
    let reply = Reply::status(202).with("content-type", "application/json").body(running);
    assert_eq!(heard(reply).await, (Err(EngineError::Timeout), vec![DELETE.to_owned()]));
}

#[tokio::test]
async fn an_id_that_would_change_the_path_is_not_used() {
    for id in ["../jobs", "66e3/f2a1", ""] {
        let body = answer(true, &format!(r#"{{"jobId": "{id}", "status": "completed", "transcription": "تمام"}}"#));
        assert_eq!(heard(Reply::json(&body)).await, (Err(EngineError::BadAnswer), vec![]), "{id}");
    }
}

#[tokio::test]
async fn after_an_answer_the_job_is_deleted_and_nobody_waits() {
    let vendor = vendor().await;
    vendor.always(DELETE, Reply::json(DELETED).after(Duration::from_secs(2)));
    let engine = vendor.engine("sada");
    engine.hear(&clip(500), &Ask::new("ar", &[])).await.unwrap();
    assert!(!engine.copies_gone(Duration::from_millis(50)).await, "the answer is there before the delete is done");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(vendor.lines(), [ROUTE, DELETE]);
    let delete = vendor.one(DELETE);
    assert_eq!((delete.header("authorization"), delete.body.len()), (format!("Bearer {KEY}").as_str(), 0));
}

#[tokio::test]
async fn a_delete_that_comes_too_early_is_tried_again() {
    let vendor = vendor().await;
    vendor.on(DELETE, Reply::status(400)); // "Job is still processing"
    vendor.on(DELETE, Reply::status(503)); // "The stored file could not be deleted. Try again."
    let engine = vendor.engine("sada");
    engine.hear(&clip(500), &Ask::new("ar", &[])).await.unwrap();
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE, DELETE, DELETE]);
}

#[tokio::test]
async fn after_a_refusal_there_is_nothing_to_delete() {
    for status in [400, 409, 503] {
        let refused = Reply::status(status).body(r#"{"data": null, "success": false, "errorMessage": "secretword"}"#);
        assert_eq!(heard(refused).await, (Err(EngineError::Refused(status)), vec![]));
    }
}

/// An engine that waits only this long.
fn hurried(vendor: &PretendVendor, timeout_ms: u64) -> Arc<dyn ClipEngine> {
    vendor.engine_with("sada", &Settings { timeout_ms: Some(timeout_ms), ..Settings::on() })
}

#[tokio::test]
async fn after_the_time_limit_the_late_job_is_still_deleted() {
    let vendor = vendor().await;
    vendor.always(ROUTE, Reply::json(GOOD).after(Duration::from_millis(600)));
    let engine = hurried(&vendor, 100);
    assert_eq!(engine.hear(&clip(500), &Ask::new("ar", &[])).await.err(), Some(EngineError::Timeout));
    assert!(deletes(&vendor).is_empty(), "its id is not known yet");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
}

#[tokio::test]
async fn a_caller_that_goes_away_leaves_no_job() {
    let vendor = vendor().await;
    vendor.always(ROUTE, Reply::json(GOOD).after(Duration::from_millis(300)));
    let engine = vendor.engine("sada");
    let (clip, ask) = (clip(500), Ask::new("ar", &[]));
    assert!(tokio::time::timeout(Duration::from_millis(100), engine.hear(&clip, &ask)).await.is_err());
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
}

#[tokio::test]
async fn a_clip_over_ten_minutes_is_not_sent() {
    let vendor = vendor().await;
    let long = clip(10 * 60 * 1000 + 1);
    assert_eq!(vendor.engine("sada").hear(&long, &Ask::new("ar", &[])).await.err(), Some(EngineError::TooLarge));
    assert!(vendor.requests().is_empty());
}
