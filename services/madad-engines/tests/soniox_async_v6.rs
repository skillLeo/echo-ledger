//! Soniox with clips as files: the four requests, the words made of the tokens, and both deletes. Every sentence is
//! invented.
#![allow(clippy::unwrap_used)]

use std::io::{BufRead as _, BufReader, Read as _, Write as _};
use std::net::TcpListener;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use madad_engines::testing::{Contract, PretendVendor, Reply, check_engine, clip, engine_at, option, patient, terms};
use madad_engines::{Ask, EngineError, Heard, Settings, Word, registry};
use serde_json::json;

const ENGINE: &str = "soniox-async-v6";
const FILES: &str = "POST /v1/files";
const JOBS: &str = "POST /v1/transcriptions";
const JOB: &str = "GET /v1/transcriptions/73d4357d-cad2-4338-a60d-ec6f2044f721";
const WORDS: &str = "GET /v1/transcriptions/73d4357d-cad2-4338-a60d-ec6f2044f721/transcript";
const DELETE_JOB: &str = "DELETE /v1/transcriptions/73d4357d-cad2-4338-a60d-ec6f2044f721";
const DELETE_FILE: &str = "DELETE /v1/files/84c32fc6-4fb5-4e7a-b656-b5ec70493753";
/// The transcription first, then the file it was made from.
const BOTH: [&str; 2] = [DELETE_JOB, DELETE_FILE];

const FILE: &str = r#"{"id": "84c32fc6-4fb5-4e7a-b656-b5ec70493753", "filename": "clip.wav", "size": 38444, "created_at": "2026-12-25T06:00:00Z"}"#;
const QUEUED: &str = r#"{"id": "73d4357d-cad2-4338-a60d-ec6f2044f721", "status": "queued", "model": "stt-async-v6", "audio_duration_ms": 0}"#;
const RUNNING: &str = r#"{"id": "73d4357d-cad2-4338-a60d-ec6f2044f721", "status": "processing", "audio_duration_ms": 1200, "error_type": null}"#;
const DONE: &str = r#"{"id": "73d4357d-cad2-4338-a60d-ec6f2044f721", "status": "completed", "audio_duration_ms": 1200, "error_type": null, "error_message": null}"#;
const GOOD: &str = r#"{
    "id": "73d4357d-cad2-4338-a60d-ec6f2044f721",
    "text": "السعر سبعة آلاف ريال.",
    "tokens": [
        {"text": "الس", "start_ms": 120, "end_ms": 300, "confidence": 0.97},
        {"text": "عر", "start_ms": 300, "end_ms": 480, "confidence": 0.91},
        {"text": " سبعة", "start_ms": 500, "end_ms": 790, "confidence": 0.61},
        {"text": " آل", "start_ms": 800, "end_ms": 900, "confidence": 0.94},
        {"text": "اف", "start_ms": 900, "end_ms": 1010, "confidence": 0.96},
        {"text": " ريال", "start_ms": 1020, "end_ms": 1150, "confidence": 0.99},
        {"text": ".", "start_ms": 1150, "end_ms": 1190, "confidence": 0.98}
    ]
}"#;

const SOON: Duration = Duration::from_secs(40);

/// A vendor on which everything goes well.
async fn vendor() -> PretendVendor {
    let vendor = PretendVendor::start().await;
    vendor.always(FILES, Reply::json(FILE));
    vendor.always(JOBS, Reply::json(QUEUED));
    vendor.always(JOB, Reply::json(DONE));
    vendor.always(WORDS, Reply::json(GOOD));
    vendor.always(DELETE_JOB, Reply::status(204));
    vendor.always(DELETE_FILE, Reply::status(204));
    vendor
}

fn deletes(vendor: &PretendVendor) -> Vec<String> {
    vendor.lines().into_iter().filter(|line| line.starts_with("DELETE")).collect()
}

async fn check(before: &[(&str, &str)], route: &str, good: &str) {
    check_engine(&Contract { engine: ENGINE, language: "ar", not_heard: "yo", before, route, good }).await;
}

#[tokio::test]
async fn sending_the_file_keeps_to_the_contract() {
    check(&[], FILES, FILE).await;
}

#[tokio::test]
async fn starting_the_transcription_keeps_to_the_contract() {
    check(&[(FILES, FILE)], JOBS, QUEUED).await;
}

/// The mistake behind a red run of the test above on GitHub: a test beside it had asked for a port that nobody listens on,
/// this vendor got the same one, and its only answer for a file went to a question that was not for it.
#[tokio::test]
async fn where_nobody_listens_no_vendor_of_another_test_comes_to_stand() {
    let nobody = PretendVendor::nobody();
    assert!(nobody.port() < 1_024, "port {}: a vendor that asks for any free one could get it", nobody.port());
    let heard = nobody.engine(ENGINE).hear(&clip(500), &Ask::new("en", &[])).await;
    assert_eq!(heard.err(), Some(EngineError::Network), "and still nobody answers there");
}

#[tokio::test]
async fn asking_for_the_status_keeps_to_the_contract() {
    check(&[(FILES, FILE), (JOBS, QUEUED)], JOB, DONE).await;
}

#[tokio::test]
async fn fetching_the_words_keeps_to_the_contract() {
    check(&[(FILES, FILE), (JOBS, QUEUED), (JOB, DONE)], WORDS, GOOD).await;
}

#[tokio::test]
async fn the_requests_are_the_ones_the_pages_describe() {
    let vendor = vendor().await;
    let (clip, names) = (clip(1_200), terms(&["خالد", "nine thousand", "Al Noor Trading"]));
    let engine = vendor.engine(ENGINE);
    let heard = engine.hear(&clip, &Ask::new("ar", &names)).await.unwrap();
    assert_eq!(heard.terms_dropped, 1);
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(vendor.lines(), [FILES, JOBS, JOB, WORDS, DELETE_JOB, DELETE_FILE]);

    let file = vendor.one(FILES);
    assert_eq!(file.header("authorization"), format!("Bearer {}", madad_engines::testing::KEY));
    let parts = file.parts();
    assert_eq!(parts.iter().map(|part| part.name.as_str()).collect::<Vec<_>>(), ["client_reference_id", "file"], "nothing else");
    assert_eq!(parts[0].text(), option(ENGINE, "client_reference_id"), "the same word for every clip");
    assert_eq!((parts[1].mime.as_str(), parts[1].file_name.as_deref()), ("audio/wav", Some("clip.wav")));
    assert_eq!(parts[1].body, clip.wav());

    let order = vendor.one(JOBS);
    assert_eq!(order.header("content-type"), "application/json");
    assert_eq!(
        order.json(),
        json!({
            "model": "stt-async-v6",
            "file_id": "84c32fc6-4fb5-4e7a-b656-b5ec70493753",
            "language_hints": ["ar"],
            "language_hints_strict": true,
            "enable_speaker_diarization": false,
            "enable_language_identification": false,
            "client_reference_id": "madad-clip",
            "context": {"terms": ["خالد", "Al Noor Trading"]},
        })
    );
    // What the engine's row says of the requests.
    for name in ["language_hints_strict", "enable_speaker_diarization", "enable_language_identification"] {
        assert_eq!(order.json()[name].to_string(), option(ENGINE, name), "{name}");
    }
    assert_eq!(parts[1].mime, option(ENGINE, "file"));
}

#[tokio::test]
async fn english_inside_names_both_languages_and_no_names_send_no_context() {
    let vendor = vendor().await;
    let engine = vendor.engine(ENGINE);
    for (ask, codes) in [
        (Ask::new("ur", &[]).with_english(true), json!(["ur", "en"])),
        (Ask::new("ar-mixed", &[]), json!(["ar", "en"])),
        (Ask::new("ur-Latn", &[]), json!(["ur"])),
        (Ask::new("en", &[]), json!(["en"])),
    ] {
        engine.hear(&clip(500), &ask).await.unwrap();
        let order = vendor.requests().into_iter().rfind(|request| request.line == JOBS).unwrap().json();
        assert_eq!(order["language_hints"], codes);
        assert_eq!(order.get("context"), None);
    }
}

#[tokio::test]
async fn it_asks_until_the_words_are_ready() {
    let vendor = vendor().await;
    vendor.on(JOB, Reply::json(QUEUED));
    vendor.on(JOB, Reply::json(RUNNING));
    // In no list of the vendor's pages: then it is not done.
    vendor.on(JOB, Reply::json(r#"{"status": "transcribing"}"#));
    let started = Instant::now();
    vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ar", &[])).await.unwrap();
    assert!(started.elapsed() >= Duration::from_millis(4 * 150), "with a pause before each question");
    let asked = vendor.lines().iter().filter(|line| *line == JOB).count();
    assert_eq!(asked, 4);
}

#[tokio::test]
async fn words_times_confidence_and_cost_come_back() {
    let vendor = vendor().await;
    let names = terms(&["خالد", "Al Noor Trading"]);
    let heard = vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ar", &names)).await.unwrap();
    let ms = heard.ms;
    assert_eq!(
        heard,
        Heard {
            engine: "soniox-async-v6",
            model: "stt-async-v6",
            text: "السعر سبعة آلاف ريال.".into(),
            words: vec![word("السعر", 120, 480, 0.91), word("سبعة", 500, 790, 0.61), word("آلاف", 800, 1010, 0.94), word("ريال.", 1020, 1190, 0.98)],
            confidence: Some(0.61), // the weakest word; the vendor gives none for the whole clip
            ms,
            billed_ms: 1_200,
            cost_micro_usd: 34 + 2 * 14, // 1.2 s at 0.10 USD an hour, and two names
            terms_dropped: 0,
        }
    );
}

fn word(text: &str, start_ms: u64, end_ms: u64, confidence: f64) -> Word {
    Word { text: text.into(), start_ms, end_ms, confidence: Some(confidence) }
}

async fn heard(answer: &str) -> Heard {
    let vendor = vendor().await;
    vendor.on(WORDS, Reply::json(answer));
    vendor.engine(ENGINE).hear(&clip(1_200), &Ask::new("ur", &[])).await.unwrap()
}

#[tokio::test]
async fn a_space_starts_a_word_wherever_it_stands() {
    let spaces = heard(
        r#"{"text": " Beautiful day, sir", "tokens": [
            {"text": " Beau", "start_ms": 0, "end_ms": 120, "confidence": 0.82}, {"text": "ti", "start_ms": 120, "end_ms": 240, "confidence": 0.87},
            {"text": "ful", "start_ms": 240, "end_ms": 480, "confidence": 0.98}, {"text": " ", "start_ms": 480, "end_ms": 500, "confidence": 0.1},
            {"text": "day", "start_ms": 500, "end_ms": 640, "confidence": 0.95}, {"text": "", "start_ms": 640, "end_ms": 640, "confidence": 0.2},
            {"text": ", ", "start_ms": 640, "end_ms": 660, "confidence": 0.93}, {"text": "sir", "start_ms": 700, "end_ms": 900, "confidence": 0.99}
        ]}"#,
    )
    .await;
    assert_eq!(spaces.text, "Beautiful day, sir");
    assert_eq!(spaces.words, [word("Beautiful", 0, 480, 0.82), word("day,", 500, 660, 0.93), word("sir", 700, 900, 0.99)]);
}

#[tokio::test]
async fn silence_is_an_answer_too() {
    for answer in [r#"{"text": "", "tokens": []}"#, r#"{"text": " ", "tokens": null}"#, r#"{"text": ""}"#] {
        let silent = heard(answer).await;
        assert_eq!((silent.text.as_str(), silent.words.len(), silent.confidence), ("", 0, None));
    }
}

#[tokio::test]
async fn nothing_is_made_up_when_the_vendor_leaves_it_out() {
    let no_confidence = heard(
        r#"{"text": "جی ہاں", "tokens": [{"text": "ج", "start_ms": 0, "end_ms": 40, "confidence": 0.9}, {"text": "ی", "start_ms": 40, "end_ms": 90},
            {"text": " ہاں", "start_ms": 95, "end_ms": 200, "confidence": 7}]}"#,
    )
    .await;
    assert_eq!(no_confidence.words.iter().map(|word| word.confidence).collect::<Vec<_>>(), [None, None], "half of it is not known, and 7 is none");

    let no_times = heard(r#"{"text": "جی ہاں", "tokens": [{"text": "جی", "start_ms": 0, "end_ms": 90, "confidence": 0.9}, {"text": " ہاں", "confidence": 0.9}]}"#).await;
    assert_eq!((no_times.text.as_str(), no_times.words.len()), ("جی ہاں", 0), "no made-up places: the text alone counts");
}

#[tokio::test]
async fn a_failed_transcription_is_an_error_and_both_copies_go() {
    for (kind, status) in [
        (r#""organization_balance_exhausted""#, 402),
        (r#""organization_monthly_budget_exhausted""#, 402),
        (r#""project_monthly_budget_exhausted""#, 402),
        (r#""invalid_audio_file""#, 400),
        (r#""model_not_available""#, 400),
        (r#""file_not_found""#, 404),
        (r#""internal_error""#, 500),
        ("null", 500),
    ] {
        for state in ["error", "failed"] {
            let vendor = vendor().await;
            vendor.on(JOB, Reply::json(&format!(r#"{{"status": "{state}", "error_type": {kind}, "error_message": "secretword"}}"#)));
            let engine = vendor.engine(ENGINE);
            let error = engine.hear(&clip(500), &Ask::new("en", &[])).await.err();
            assert_eq!(error, Some(EngineError::Refused(status)), "{state} {kind}");
            assert!(engine.copies_gone(SOON).await);
            assert_eq!(deletes(&vendor), BOTH, "{state} {kind}");
        }
    }
}

#[tokio::test]
async fn whatever_was_made_is_deleted_after_a_failure_at_each_step() {
    // A 503 to something we sent: nobody knows whether it was kept, so "all gone" would not be true.
    for (route, left, gone) in [(FILES, &BOTH[2..], false), (JOBS, &BOTH[1..], false), (JOB, &BOTH[..], true), (WORDS, &BOTH[..], true)] {
        let vendor = vendor().await;
        vendor.on(route, Reply::status(503));
        let engine = vendor.engine(ENGINE);
        assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Refused(503)), "{route}");
        assert_eq!(engine.copies_gone(SOON).await, gone, "{route}");
        assert_eq!(deletes(&vendor), left, "{route}");
    }
}

#[tokio::test]
async fn a_copy_is_deleted_although_the_answer_that_named_it_broke_off() {
    for (route, answer, left) in [(FILES, FILE, &BOTH[1..]), (JOBS, QUEUED, &BOTH[..])] {
        let vendor = vendor().await;
        vendor.on(route, Reply::json(answer).cut());
        let engine = vendor.engine(ENGINE);
        assert!(engine.hear(&clip(500), &Ask::new("en", &[])).await.is_err(), "{route}");
        assert!(engine.copies_gone(SOON).await, "{route}");
        assert_eq!(deletes(&vendor), left, "{route}");
    }
}

#[tokio::test]
async fn an_id_that_is_none_goes_into_no_path() {
    let vendor = vendor().await;
    vendor.on(JOBS, Reply::json(r#"{"id": "../files", "status": "queued"}"#));
    let engine = vendor.engine(ENGINE);
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::BadAnswer));
    assert!(!engine.copies_gone(SOON).await, "the transcription may still be there");
    assert_eq!(vendor.lines(), [FILES, JOBS, DELETE_FILE]);
}

/// The pretend vendor answers by the address without its query; what was asked stands in its lines.
const JOB_LIST: &str = "GET /v1/transcriptions";
const FILE_LIST: &str = "GET /v1/files";

/// One page of a list: ids with their marks, and the cursor of the next page.
fn page(of: &str, kept: &[(&str, serde_json::Value)], next: serde_json::Value) -> Reply {
    let kept: Vec<_> = kept.iter().map(|(id, mark)| json!({"id": id, "client_reference_id": mark, "created_at": "2026-12-25T06:00:00Z"})).collect();
    Reply::json(&json!({of: kept, "next_page_cursor": next}).to_string())
}

#[tokio::test]
async fn copies_that_a_restart_forgot_are_found_on_every_page_and_only_ours_go() {
    let vendor = PretendVendor::start().await;
    let ours = || json!("madad-clip");
    // Both lists are read twice: what is there both times is old.
    for _ in 0..2 {
        vendor.on(JOB_LIST, page("transcriptions", &[("job-1", ours()), ("a-recording", json!("recording 7"))], json!("a b&limit=1")));
        vendor.on(JOB_LIST, page("transcriptions", &[("job-2", ours())], json!(null)));
    }
    vendor.always(FILE_LIST, page("files", &[("file-1", ours()), ("somebody-elses", json!(null)), ("file-2", ours())], json!("")));
    vendor.always("DELETE /v1/transcriptions/job-1", Reply::status(204));
    vendor.always("DELETE /v1/transcriptions/job-2", Reply::status(204));
    vendor.always("DELETE /v1/files/file-1", Reply::status(204));
    vendor.always("DELETE /v1/files/file-2", Reply::status(204));
    let engine = vendor.engine_that_cleans_up(registry::info(ENGINE).unwrap(), Duration::from_millis(50), Duration::from_secs(600));
    let started = Instant::now();
    while deletes(&vendor).len() < 4 && started.elapsed() < Duration::from_secs(10) {
        tokio::time::sleep(Duration::from_millis(20)).await;
    }
    assert_eq!(
        deletes(&vendor),
        ["DELETE /v1/transcriptions/job-1", "DELETE /v1/transcriptions/job-2", "DELETE /v1/files/file-1", "DELETE /v1/files/file-2"],
        "a transcription before its file"
    );
    let lists = ["GET /v1/transcriptions?limit=100", "GET /v1/transcriptions?limit=100&cursor=a%20b%26limit%3D1", "GET /v1/files?limit=100"];
    assert_eq!(vendor.lines()[..6], [lists, lists].concat());
    assert_eq!(engine.copies_left(), 0);
}

#[tokio::test]
async fn a_list_without_an_end_is_not_read_for_ever() {
    let vendor = PretendVendor::start().await;
    vendor.always(JOB_LIST, page("transcriptions", &[], json!("again")));
    vendor.always(FILE_LIST, page("files", &[], json!(null)));
    let _engine = vendor.engine_that_cleans_up(registry::info(ENGINE).unwrap(), Duration::from_millis(50), Duration::from_secs(600));
    let started = Instant::now();
    while !vendor.lines().iter().any(|line| line.starts_with(FILE_LIST)) && started.elapsed() < Duration::from_secs(20) {
        tokio::time::sleep(Duration::from_millis(20)).await;
    }
    let lines = vendor.lines();
    assert_eq!((lines.len(), lines.last().map(String::as_str)), (201, Some("GET /v1/files?limit=100")));
    assert_eq!(lines[199], "GET /v1/transcriptions?limit=100&cursor=again");
}

/// A pretend vendor of its own, for what [`PretendVendor`] cannot do: it reads a new transcription to its end and hangs up
/// without a word. Gives its port and the lines of every request it got.
fn hangs_up_on_a_new_transcription() -> (u16, Arc<Mutex<Vec<String>>>) {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    let (port, got) = (listener.local_addr().unwrap().port(), Arc::new(Mutex::new(Vec::new())));
    let lines = Arc::clone(&got);
    std::thread::spawn(move || {
        for connection in listener.incoming().map_while(Result::ok) {
            let lines = Arc::clone(&lines);
            std::thread::spawn(move || {
                let mut requests = BufReader::new(connection);
                loop {
                    let mut head = String::new();
                    while !head.ends_with("\r\n\r\n") {
                        if requests.read_line(&mut head).unwrap_or(0) == 0 {
                            return;
                        }
                    }
                    let length = head.lines().find_map(|line| line.to_lowercase().strip_prefix("content-length: ")?.parse().ok());
                    requests.read_exact(&mut vec![0; length.unwrap_or(0)]).unwrap();
                    let line = head.split(" HTTP/").next().unwrap().to_owned();
                    lines.lock().unwrap().push(line.clone());
                    let answer = match line.as_str() {
                        FILES => format!("200 OK\r\ncontent-length: {}\r\n\r\n{FILE}", FILE.len()),
                        JOBS => return,
                        _ => "204 No Content\r\n\r\n".to_owned(),
                    };
                    requests.get_mut().write_all(format!("HTTP/1.1 {answer}").as_bytes()).unwrap();
                }
            });
        }
    });
    (port, got)
}

#[tokio::test]
async fn a_question_that_costs_money_goes_out_once_also_when_its_connection_breaks() {
    let (port, got) = hangs_up_on_a_new_transcription();
    let engine = engine_at(port, ENGINE, &patient());
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Network));
    assert!(!engine.copies_gone(SOON).await, "the vendor had the question: its transcription may be there");
    assert_eq!(*got.lock().unwrap(), [FILES, JOBS, DELETE_FILE], "the connection had carried the file before, and nothing is sent again on a new one");
}

/// The time limit passes while `route` takes its time.
async fn late(route: &str, reply: Reply) {
    let vendor = vendor().await;
    vendor.on(route, reply.after(Duration::from_millis(700)));
    let engine = vendor.engine_with(ENGINE, &Settings { timeout_ms: Some(250), ..patient() });
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Timeout), "{route}");
    assert!(deletes(&vendor).is_empty(), "{route}: it is still at work");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), BOTH, "{route}");
}

#[tokio::test]
async fn after_the_time_limit_both_copies_still_go() {
    late(FILES, Reply::json(FILE)).await;
    late(JOBS, Reply::json(QUEUED)).await;
    late(JOB, Reply::json(RUNNING)).await;
}

#[tokio::test]
async fn a_transcription_that_still_runs_is_deleted_before_its_file() {
    let vendor = vendor().await;
    vendor.on(JOB, Reply::status(500)); // the driver gives up while the vendor goes on
    vendor.on(DELETE_JOB, Reply::status(409));
    let engine = vendor.engine(ENGINE);
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Refused(500)));
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), [DELETE_JOB, DELETE_JOB, DELETE_FILE]);
}
