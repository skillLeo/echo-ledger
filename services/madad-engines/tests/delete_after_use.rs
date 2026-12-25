//! A vendor that keeps the clip until it is told to delete it: the copy goes after every end of a call, and nobody
//! waits for it. What may be left there is counted. The engine here is made up; it sends the clip, asks for the text,
//! and deletes both.
#![allow(clippy::unwrap_used)]

use std::sync::Arc;
use std::time::{Duration, Instant};

use madad_engines::copies::Copies;
use madad_engines::engine::{Answer, Call, Driver, Pending};
use madad_engines::http::{Auth, Http, path_id};
use madad_engines::info::{Build, Info, Kind, Region, Settings};
use madad_engines::price::{Price, Rate};
use madad_engines::privacy::Privacy;
use madad_engines::quota::Quota;
use madad_engines::terms::TermRules;
use madad_engines::testing::{KEY, PretendVendor, Reply, clip, patient};
use madad_engines::{Ask, ClipEngine, EngineError};
use serde::Deserialize;

static KEEPER: Info = KEEPER_ROW;

const KEEPER_ROW: Info = Info {
    id: "keeper",
    kind: Kind::Engine,
    vendor: "Keeper",
    privacy: Privacy::UNKNOWN,
    trains_unless_opted_out: false,
    quota: Quota::UNKNOWN,
    previews: &[],
    family: "keeper",
    models: &["keeper-1"],
    regions: &[Region { name: "global", base: "https://keeper.example" }],
    languages: &["en"],
    options: &[],
    key_env: "KEEPER_API_KEY",
    auth: Auth { header: "x-keeper-key", prefix: "" },
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 60_000,
    keeps_copy: true,
    price: Price { rate: Rate::per_hour(100_000), note: "", page: "https://keeper.example", read_on: "2026-12-25" },
    build: Build::Engine(|setup| Arc::new(Keeper { http: setup.http, linger: Duration::from_secs(60), missing_is_gone: true })),
};

/// The same, but only a success counts as deleted, and it does not wait long for an id.
static STRICT: Info = Info {
    id: "strict",
    build: Build::Engine(|setup| Arc::new(Keeper { http: setup.http, linger: Duration::from_secs(2), missing_is_gone: false })),
    ..KEEPER_ROW
};

struct Keeper {
    http: Http,
    linger: Duration,
    missing_is_gone: bool,
}

#[derive(Deserialize)]
struct Text {
    text: String,
}

impl Keeper {
    /// Makes a file or a job, and remembers its delete whatever else is in the answer.
    async fn make(&self, path: &str, sound: Vec<u8>, copies: &mut Copies) -> Result<String, EngineError> {
        let reply = self.http.send(self.http.post(path).body(sound)).await?;
        let id = reply.id("id");
        if let Some(id) = &id {
            copies.delete_later(self.http.delete(&format!("{path}/{}", path_id(id)?)));
        }
        reply.json::<serde_json::Value>()?;
        id.ok_or(EngineError::BadAnswer)
    }
}

impl Driver for Keeper {
    fn linger(&self) -> Duration {
        self.linger
    }

    fn missing_is_gone(&self) -> bool {
        self.missing_is_gone
    }

    fn send(&self, mut call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            self.make("/files", call.clip.wav(), &mut call.copies).await?;
            let job = self.make("/jobs", Vec::new(), &mut call.copies).await?;
            let text: Text = self.http.json(self.http.get(&format!("/jobs/{job}"))).await?;
            Ok(Answer { text: text.text, words: vec![], confidence: None })
        })
    }
}

const SOON: Duration = Duration::from_secs(40);
/// A long time limit in milliseconds: a busy test machine is no slow vendor.
const PATIENT: u64 = 30_000;

async fn vendor() -> PretendVendor {
    let vendor = PretendVendor::start().await;
    vendor.always("POST /files", Reply::json(r#"{"id": "f1"}"#));
    vendor.always("POST /jobs", Reply::json(r#"{"id": "j1"}"#));
    vendor.always("GET /jobs/j1", Reply::json(r#"{"text": "hello"}"#));
    vendor.always("DELETE /files/f1", Reply::status(204));
    vendor.always("DELETE /jobs/j1", Reply::status(204));
    vendor
}

fn engine(vendor: &PretendVendor, timeout_ms: u64) -> Arc<dyn ClipEngine> {
    vendor.engine_of(&KEEPER, KEY, &Settings { timeout_ms: Some(timeout_ms), ..Settings::on() })
}

fn deletes(vendor: &PretendVendor) -> Vec<String> {
    vendor.lines().into_iter().filter(|line| line.starts_with("DELETE")).collect()
}

const BOTH: [&str; 2] = ["DELETE /jobs/j1", "DELETE /files/f1"];

#[tokio::test]
async fn after_an_answer_the_job_goes_first_then_its_file_and_nobody_waits() {
    let vendor = vendor().await;
    vendor.always("DELETE /jobs/j1", Reply::status(204).after(Duration::from_secs(2)));
    let engine = engine(&vendor, PATIENT);
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.unwrap().text, "hello");
    assert!(!engine.copies_gone(Duration::from_millis(50)).await, "the answer is there before the deletes are done");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!((deletes(&vendor), engine.copies_left()), (BOTH.map(str::to_owned).to_vec(), 0));
    let delete = vendor.one("DELETE /files/f1");
    assert_eq!(delete.header("x-keeper-key"), KEY);
}

#[tokio::test]
async fn after_a_failure_what_was_made_is_deleted() {
    let vendor = vendor().await;
    vendor.on("GET /jobs/j1", Reply::status(500));
    let failing = engine(&vendor, PATIENT);
    assert_eq!(failing.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Refused(500)));
    assert!(failing.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), BOTH);
    assert_eq!(failing.copies_left(), 0);
}

/// One clip; `route` answers with `reply`. The error, the deletes, and how many copies may be left.
async fn after(route: &str, reply: Reply) -> (Option<EngineError>, Vec<String>, u64) {
    let vendor = vendor().await;
    vendor.on(route, reply);
    let engine = engine(&vendor, PATIENT);
    let error = engine.hear(&clip(500), &Ask::new("en", &[])).await.err();
    assert_eq!(engine.copies_gone(SOON).await, engine.copies_left() == 0, "all gone, or one may be left");
    (error, deletes(&vendor), engine.copies_left())
}

#[tokio::test]
async fn a_clip_that_was_sent_without_an_id_coming_back_is_a_copy_that_may_be_left() {
    let file = vec!["DELETE /files/f1".to_owned()];
    let bad = Some(EngineError::BadAnswer);
    for no_id in ["{}", r#"{"id": null}"#, r#"{"id": ""}"#, r#"{"id": 7}"#, "<html>"] {
        assert_eq!(after("POST /files", Reply::json(no_id)).await, (bad, vec![], 1), "{no_id}");
        assert_eq!(after("POST /jobs", Reply::json(no_id)).await, (bad, file.clone(), 1), "{no_id}: the file is known, the job is not");
    }
    assert_eq!(after("POST /jobs", Reply::json(r#"{"id": "../files"}"#)).await, (bad, file.clone(), 1), "no id goes into a path unread");
    for status in [302, 400, 404, 422, 500, 503] {
        assert_eq!(after("POST /files", Reply::status(status)).await, (Some(EngineError::Refused(status)), vec![], 1), "{status}: it may keep what failed");
    }
}

#[tokio::test]
async fn a_clip_the_vendor_never_took_leaves_nothing() {
    for (status, error) in [
        (401, EngineError::Auth),
        (402, EngineError::Refused(402)),
        (403, EngineError::Auth),
        (413, EngineError::TooLarge),
        (429, EngineError::RateLimited { retry_after: None }),
    ] {
        assert_eq!(after("POST /files", Reply::status(status)).await, (Some(error), vec![], 0), "{status}");
    }
    let nobody = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap().local_addr().unwrap().port();
    let engine = PretendVendor::at(nobody).engine_of(&KEEPER, KEY, &patient());
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Network));
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(engine.copies_left(), 0, "nobody was there to keep it");
}

#[tokio::test]
async fn an_answer_that_breaks_off_still_gives_its_copy_up() {
    let whole = Reply::json(r#"{"id": "f1"}"#).cut();
    assert_eq!(after("POST /files", whole).await, (Some(EngineError::Network), vec!["DELETE /files/f1".into()], 0), "it looks whole, but nobody knows");
    let half = Reply::json(r#"{"id": "j1", "state": "wai"#).cut();
    assert_eq!(after("POST /jobs", half).await, (Some(EngineError::Network), BOTH.map(str::to_owned).to_vec(), 0));
    // Too large to keep, but its beginning and its end are looked at.
    let megabytes = |count: usize| "x".repeat(count * 1024 * 1024);
    for body in [
        format!(r#"{{"id": "f1", "more": "{}"}}"#, megabytes(3)),
        format!(r#"{{"more": "{}", "id": "f1"}}"#, megabytes(3)),
        // Across the limit of what is kept.
        format!(r#"{{"more": "{}", "id": "f1"}}"#, "x".repeat(2 * 1024 * 1024 - 15)),
    ] {
        // Breaking off after the limit changes nothing: "too large" is not asked again, a broken connection may be.
        for reply in [Reply::json(&body), Reply::json(&body).cut()] {
            assert_eq!(after("POST /files", reply).await, (Some(EngineError::TooLarge), vec!["DELETE /files/f1".into()], 0));
        }
    }
    let lost = format!(r#"{{"more": "{}", "id": "f1", "again": "{}"}}"#, megabytes(3), megabytes(1));
    assert_eq!(after("POST /files", Reply::json(&lost)).await, (Some(EngineError::TooLarge), vec![], 1), "then it is said");
}

#[tokio::test]
async fn after_the_time_limit_the_late_answer_is_still_deleted() {
    let vendor = vendor().await;
    vendor.always("POST /files", Reply::json(r#"{"id": "f1"}"#).after(Duration::from_millis(600)));
    let engine = engine(&vendor, 100);
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Timeout));
    assert!(deletes(&vendor).is_empty(), "its id is not known yet");
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), BOTH);
}

#[tokio::test]
async fn a_caller_that_goes_away_leaves_no_copy() {
    let vendor = vendor().await;
    vendor.always("GET /jobs/j1", Reply::json(r#"{"text": "hello"}"#).after(Duration::from_millis(300)));
    let engine = engine(&vendor, PATIENT);
    let (clip, ask) = (clip(500), Ask::new("en", &[]));
    let gone = tokio::time::timeout(Duration::from_millis(100), engine.hear(&clip, &ask)).await;
    assert!(gone.is_err());
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), BOTH);
}

/// The deletes of one clip whose file answers a delete like this, with the seconds between them; and what may be left.
async fn deleting(info: &'static Info, replies: &[u16]) -> (Vec<u64>, u64) {
    let vendor = vendor().await;
    for status in replies {
        let reply = if *status == 0 { Reply::status(204).after(Duration::from_secs(8)) } else { Reply::status(*status) };
        vendor.on("DELETE /files/f1", reply);
    }
    let engine = vendor.engine_of(info, KEY, &patient());
    engine.hear(&clip(500), &Ask::new("en", &[])).await.unwrap();
    assert_eq!(engine.copies_gone(SOON).await, engine.copies_left() == 0);
    let tries: Vec<_> = vendor.requests().into_iter().filter(|request| request.line == "DELETE /files/f1").map(|request| request.at).collect();
    (tries.windows(2).map(|pair| pair[1].duration_since(pair[0]).as_secs()).collect(), engine.copies_left())
}

#[tokio::test]
async fn a_refused_delete_is_tried_again() {
    assert_eq!(deleting(&KEEPER, &[409, 503, 204]).await, (vec![0, 1], 0), "still running, then a fault");
}

#[tokio::test]
async fn a_copy_that_is_not_found_is_not_deleted() {
    // A wrong address answers the same for every clip.
    assert_eq!(deleting(&KEEPER, &[404]).await, (vec![], 1), "and is not asked again");
    assert_eq!(deleting(&KEEPER, &[503, 404]).await, (vec![0], 1), "a refused try did not delete it either");
}

#[tokio::test]
async fn a_copy_is_gone_without_a_success_when_our_own_try_may_have_worked_or_the_vendor_says_gone() {
    // 0: the answer to this try comes after nobody waits for it any more.
    assert_eq!(deleting(&KEEPER, &[0, 404]).await, (vec![5], 0));
    assert_eq!(deleting(&KEEPER, &[410]).await, (vec![], 0));
    // Not where only a success counts.
    assert_eq!(deleting(&STRICT, &[0, 404]).await, (vec![5], 1));
    assert_eq!(deleting(&STRICT, &[410]).await, (vec![], 1));
}

#[tokio::test]
async fn once_a_delete_was_refused_to_the_end_it_is_never_all_gone_again() {
    let vendor = vendor().await;
    for _ in 0..6 {
        vendor.on("DELETE /files/f1", Reply::status(403));
    }
    let engine = engine(&vendor, PATIENT);
    engine.hear(&clip(500), &Ask::new("en", &[])).await.unwrap();
    assert!(!engine.copies_gone(Duration::from_secs(60)).await, "every try was refused");
    engine.hear(&clip(500), &Ask::new("en", &[])).await.unwrap();
    assert!(!engine.copies_gone(SOON).await, "the next clip's copy is gone, the first one's is not");
    assert_eq!((engine.copies_left(), deletes(&vendor).len()), (1, 6 + 1 + 2), "six tries, one success, two jobs");
}

#[tokio::test]
async fn a_call_nobody_waits_for_any_more_ends_and_its_copy_may_be_left() {
    let vendor = vendor().await;
    vendor.always("POST /files", Reply::json(r#"{"id": "f1"}"#).after(Duration::from_secs(20)));
    let engine = vendor.engine_of(&STRICT, KEY, &Settings { timeout_ms: Some(100), ..patient() });
    let started = Instant::now();
    assert_eq!(engine.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::Timeout));
    assert_eq!(engine.copies_left(), 0, "the call still waits for its id");
    assert!(!engine.copies_gone(SOON).await, "never all gone when no id came");
    assert!(started.elapsed() < Duration::from_secs(10), "as long as its driver says, no longer");
    assert_eq!((deletes(&vendor), engine.copies_left()), (vec![], 1));
}
