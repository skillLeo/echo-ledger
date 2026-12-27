//! Munsit, Arabic: the exact request, what is made of its answer, and that the vendor's copy is deleted after use.
//! Every sentence is invented.
#![allow(clippy::unwrap_used)]

use std::time::Duration;

use madad_engines::testing::{Contract, KEY, PretendVendor, Reply, check_engine, clip, option, terms};
use madad_engines::{Ask, EngineError, Heard, Settings, Word, registry};

const ROUTE: &str = "POST /api/v1/audio/transcribe";
const DELETE: &str = "DELETE /api/v1/history/speech-to-text/805059bf-7c3f-4a1e-9d2b-1f0c6ae83b47";
const GOOD: &str = r#"{
    "statusCode": 200,
    "data": {
        "transcriptionId": "805059bf-7c3f-4a1e-9d2b-1f0c6ae83b47",
        "transcription": "أبغى تسعة آلاف درهم",
        "duration": 1.2,
        "timestamps": [
            {"word": "أبغى", "start": 0.08, "end": 0.31, "confidence": 0.994},
            {"word": "تسعة", "start": 0.35, "end": 0.6249, "confidence": 0.58},
            {"word": "آلاف", "start": 0.64, "end": 0.9, "confidence": 1},
            {"word": "درهم", "start": 0.92, "end": 1.17, "confidence": 0.97}
        ],
        "summary": "",
        "stats": {
            "fileName": "clip.wav", "fileSize": "38.44 KB", "mimeType": "audio/wav", "creditsConsumed": 2,
            "billing": {
                "lines": [{"item": "stt.base", "minutes": 0.02, "credits_per_minute": 100, "credits": 2}],
                "total_credits": 2, "price_version": "2026-11"
            }
        }
    },
    "message": "Success"
}"#;
/// Longer than all tries of a delete.
const SOON: Duration = Duration::from_secs(60);

async fn vendor() -> PretendVendor {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::json(GOOD));
    vendor.always(DELETE, Reply::status(200));
    vendor
}

fn deletes(vendor: &PretendVendor) -> Vec<String> {
    vendor.lines().into_iter().filter(|line| line.starts_with("DELETE")).collect()
}

/// `data` in the vendor's envelope.
fn answer(data: &str) -> Reply {
    Reply::json(&format!(r#"{{"statusCode": 200, "data": {data}, "message": "Success"}}"#))
}

/// What is made of this answer, the deletes after it, and how many copies may be left at the vendor.
async fn heard(reply: Reply) -> (Result<Heard, EngineError>, Vec<String>, u64) {
    let vendor = vendor().await;
    vendor.on(ROUTE, reply);
    let engine = vendor.engine("munsit");
    let heard = engine.hear(&clip(1_200), &Ask::new("ar", &[])).await;
    assert_eq!(engine.copies_gone(SOON).await, engine.copies_left() == 0, "all gone, or one may be left");
    (heard, deletes(&vendor), engine.copies_left())
}

#[tokio::test]
async fn it_keeps_to_the_contract() {
    for not_heard in ["ur", "en"] {
        check_engine(&Contract { engine: "munsit", language: "ar", not_heard, before: &[], route: ROUTE, good: GOOD }).await;
    }
}

#[tokio::test]
async fn the_request_is_the_one_the_page_describes() {
    let vendor = vendor().await;
    let (clip, names) = (clip(1_200), terms(&["خالد", "nine thousand", "Al Noor Trading"]));
    let heard = vendor.engine("munsit").hear(&clip, &Ask::new("ar", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 1);

    let request = vendor.one(ROUTE);
    assert_eq!(request.header("x-api-key"), KEY, "the key alone");
    assert_eq!(request.header("authorization"), "");
    let parts = request.parts();
    let names: Vec<_> = parts.iter().map(|part| part.name.as_str()).collect();
    // No `language`, which the model ignores, and none of the options that cost more or name a speaker.
    assert_eq!(names, ["file", "model", "return_timestamps", "return_confidence", "hotwords"]);
    assert_eq!((parts[0].mime.as_str(), parts[0].file_name.as_deref()), ("audio/wav", Some("clip.wav")));
    assert_eq!(parts[0].body, clip.wav(), "a WAV with its header");
    assert_eq!(parts[1].text(), "munsit");
    assert_eq!((parts[2].text().as_str(), parts[3].text().as_str()), ("true", "true"), "left out, there is no confidence");
    assert_eq!(parts[4].text(), "خالد,Al Noor Trading", "one text, parted by commas");
    assert!(parts[1..].iter().all(|part| part.mime.is_empty()), "plain fields");
    // What the engine's row says of the request.
    assert_eq!(parts[2].text(), option("munsit", "return_timestamps"));
    assert_eq!(parts[3].text(), option("munsit", "return_confidence"));
    assert_eq!(parts[0].mime, option("munsit", "file"));
}

#[tokio::test]
async fn english_inside_changes_nothing_and_no_names_send_no_list() {
    let vendor = vendor().await;
    let engine = vendor.engine("munsit");
    for ask in [Ask::new("ar-AE", &[]), Ask::new("ar-mixed", &[]), Ask::new("ar", &[]).with_english(true)] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let requests = vendor.requests();
        let request = requests.iter().rfind(|request| request.line == ROUTE).unwrap();
        let names: Vec<_> = request.parts().into_iter().map(|part| part.name).collect();
        assert_eq!(names, ["file", "model", "return_timestamps", "return_confidence"], "{ask:?}");
    }
}

#[tokio::test]
async fn a_name_with_a_comma_would_become_two_and_the_list_stays_short() {
    let vendor = vendor().await;
    let letters = ('a'..='z').chain('A'..='J').map(|letter| format!("Noor{letter}"));
    let names: Vec<String> = terms(&["Noor, Trading", "النور، للتجارة"]).into_iter().chain(letters).collect();
    let heard = vendor.engine("munsit").hear(&clip(500), &Ask::new("ar", &names)).await.unwrap();
    let sent = vendor.one(ROUTE).part("hotwords").text();
    assert_eq!(sent.split(',').collect::<Vec<_>>(), names[2..32], "the first 30 of 36, each as it was given");
    assert_eq!(heard.terms_dropped, 8);
}

#[tokio::test]
async fn words_times_confidence_and_cost_come_back() {
    let vendor = vendor().await;
    let heard = vendor.engine("munsit").hear(&clip(1_200), &Ask::new("ar", &[])).await.unwrap();
    let word = |text: &str, start_ms, end_ms, confidence| Word { text: text.into(), start_ms, end_ms, confidence: Some(confidence) };
    let ms = heard.ms;
    assert_eq!(
        heard,
        Heard {
            engine: "munsit",
            model: "munsit",
            text: "أبغى تسعة آلاف درهم".into(),
            // The vendor's times are seconds.
            words: vec![word("أبغى", 80, 310, 0.994), word("تسعة", 350, 625, 0.58), word("آلاف", 640, 900, 1.0), word("درهم", 920, 1170, 0.97)],
            confidence: Some(0.58), // the weakest word; the vendor gives none for the whole clip
            ms,
            billed_ms: 1_200,
            cost_micro_usd: 100, // 2 credits at 50 millionths of a dollar
            terms_dropped: 0,
        }
    );
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    for words in [r#", "timestamps": []"#, r#", "timestamps": null"#, ""] {
        let silence = answer(&format!(r#"{{"transcriptionId": "805059bf-7c3f-4a1e-9d2b-1f0c6ae83b47", "transcription": ""{words}}}"#));
        let (silent, deleted, left) = heard(silence).await;
        let silent = silent.unwrap();
        assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
        assert_eq!((deleted, left), (vec![DELETE.to_owned()], 0));
    }
}

#[tokio::test]
async fn nothing_is_made_up_when_the_vendor_leaves_it_out() {
    let words = |words: &str| answer(&format!(r#"{{"transcription": "إيه تمام", "timestamps": [{words}]}}"#));
    let no_confidence = words(r#"{"word": "إيه", "start": 0, "end": 0.2}, {"word": "تمام", "start": 0.25, "end": 0.5, "confidence": 97}"#);
    let no_confidence = heard(no_confidence).await.0.unwrap();
    assert_eq!(no_confidence.words.iter().map(|word| word.confidence).collect::<Vec<_>>(), [None, None], "97 is no confidence");
    assert_eq!(no_confidence.confidence, None);

    let no_times = words(
        r#"{"word": "إيه", "start": 0, "end": 0.2, "confidence": 0.9}, {"word": "تمام", "start": 0.25, "end": null, "confidence": 0.9}"#,
    );
    let no_times = heard(no_times).await.0.unwrap();
    assert_eq!((no_times.text.as_str(), no_times.words.len()), ("إيه تمام", 0), "no made-up places: the text alone counts");
}

#[tokio::test]
async fn a_key_is_good_for_one_region_and_no_other_is_tried() {
    let info = registry::info("munsit").unwrap();
    let regions: Vec<_> = info.regions.iter().map(|region| (region.name, region.base)).collect();
    assert_eq!(regions, [("ae", "https://ae.api.munsit.com"), ("sa", "https://sa.api.munsit.com"), ("global", "https://api.munsit.com")]);

    for region in ["ae", "sa", "global"] {
        let vendor = PretendVendor::start().await;
        vendor.always(ROUTE, Reply::status(401).body(r#"{"errorCode": 40101, "errorMessage": "Invalid API key"}"#));
        let settings = Settings { region: Some(region.into()), timeout_ms: Some(30_000), ..Settings::on() };
        let refused = vendor.engine_with("munsit", &settings).hear(&clip(500), &Ask::new("ar", &[])).await;
        assert_eq!(refused.err(), Some(EngineError::Auth), "{region}");
        assert_eq!(vendor.lines(), [ROUTE], "{region}: asked once");
    }
}

#[tokio::test]
async fn after_an_answer_the_copy_is_deleted_and_nobody_waits() {
    let vendor = vendor().await;
    vendor.always(DELETE, Reply::status(204).after(Duration::from_secs(2)));
    let engine = vendor.engine("munsit");
    engine.hear(&clip(500), &Ask::new("ar", &[])).await.unwrap();
    assert!(!engine.copies_gone(Duration::from_millis(50)).await, "the answer is there before the delete is done");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(vendor.lines(), [ROUTE, DELETE]);
    let delete = vendor.one(DELETE);
    assert_eq!((delete.header("x-api-key"), delete.body.len()), (KEY, 0));
}

#[tokio::test]
async fn an_answer_that_cannot_be_read_is_deleted_too() {
    let kept = |rest: &str| answer(&format!(r#"{{"transcriptionId": "805059bf-7c3f-4a1e-9d2b-1f0c6ae83b47"{rest}}}"#));
    for reply in [
        kept(""),
        kept(r#", "transcription": null"#),
        kept(r#", "transcription": "تمام", "timestamps": [{"word": "تمام", "start": "0.1", "end": "0.4"}]"#),
    ] {
        assert_eq!(heard(reply).await, (Err(EngineError::BadAnswer), vec![DELETE.to_owned()], 0));
    }
    let half = r#"{"statusCode": 200, "data": {"transcriptionId": "805059bf-7c3f-4a1e-9d2b-1f0c6ae83b47", "transcription": "أبغى تس"#;
    for body in [half, GOOD] {
        assert_eq!(heard(Reply::json(body).cut()).await, (Err(EngineError::Network), vec![DELETE.to_owned()], 0), "{body}: it broke off");
    }
}

#[tokio::test]
async fn without_a_safe_id_nothing_is_deleted_and_a_copy_may_be_left() {
    let text = r#""transcription": "تمام", "timestamps": []"#;
    for id in ["", r#""transcriptionId": null, "#, r#""transcriptionId": "", "#] {
        let (heard, deleted, left) = heard(answer(&format!("{{{id}{text}}}"))).await;
        assert_eq!((heard.unwrap().text.as_str(), deleted.len(), left), ("تمام", 0, 1), "{id}: the text still counts");
    }
    for id in ["../speech-to-text", "805059bf/7c3f", "805059bf?all=true"] {
        let reply = answer(&format!(r#"{{"transcriptionId": "{id}", {text}}}"#));
        assert_eq!(heard(reply).await, (Err(EngineError::BadAnswer), vec![], 1), "{id}: no id goes into a path unread");
    }
    for (status, left) in [(400, 1), (500, 1), (402, 0)] {
        let refused = Reply::status(status).body(r#"{"errorCode": 1, "errorMessage": "secretword"}"#);
        assert_eq!(heard(refused).await, (Err(EngineError::Refused(status)), vec![], left), "without credits the sound is not looked at");
    }
}

#[tokio::test]
async fn only_a_success_counts_as_deleted() {
    // 0: the answer to this try comes after nobody waits for it any more.
    for replies in [vec![404], vec![410], vec![0, 404]] {
        let vendor = vendor().await;
        for status in &replies {
            let reply = if *status == 0 { Reply::status(200).after(Duration::from_secs(8)) } else { Reply::status(*status) };
            vendor.on(DELETE, reply);
        }
        let engine = vendor.engine("munsit");
        engine.hear(&clip(500), &Ask::new("ar", &[])).await.unwrap();
        assert!(!engine.copies_gone(SOON).await, "{replies:?}: the address is a guess, and a wrong one answers like this for every clip");
        assert_eq!((deletes(&vendor).len(), engine.copies_left()), (replies.len(), 1), "{replies:?}");
    }
}

#[tokio::test]
async fn a_delete_that_fails_is_tried_again() {
    let vendor = vendor().await;
    vendor.on(DELETE, Reply::status(500));
    let engine = vendor.engine("munsit");
    engine.hear(&clip(500), &Ask::new("ar", &[])).await.unwrap();
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE, DELETE]);
}

#[tokio::test]
async fn after_the_time_limit_the_late_copy_is_still_deleted() {
    let vendor = vendor().await;
    vendor.always(ROUTE, Reply::json(GOOD).after(Duration::from_millis(600)));
    let engine = vendor.engine_with("munsit", &Settings { timeout_ms: Some(100), ..Settings::on() });
    assert_eq!(engine.hear(&clip(500), &Ask::new("ar", &[])).await.err(), Some(EngineError::Timeout));
    assert!(deletes(&vendor).is_empty(), "its id is not known yet");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
}

#[tokio::test]
async fn a_caller_that_goes_away_leaves_no_copy() {
    let vendor = vendor().await;
    vendor.always(ROUTE, Reply::json(GOOD).after(Duration::from_millis(300)));
    let engine = vendor.engine("munsit");
    let (clip, ask) = (clip(500), Ask::new("ar", &[]));
    assert!(tokio::time::timeout(Duration::from_millis(100), engine.hear(&clip, &ask)).await.is_err());
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE]);
}
