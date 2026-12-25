//! A vendor that keeps the clip until it is told to delete it: the copy goes after every end of a call, and nobody
//! waits for it. The engine here is made up; it sends the clip, asks for the text, and deletes both.
#![allow(clippy::unwrap_used)]

use std::sync::Arc;
use std::time::Duration;

use madad_engines::engine::{Answer, Call, Driver, Pending};
use madad_engines::http::{Auth, Http, path_id};
use madad_engines::info::{Build, Info, Kind, Region, Settings};
use madad_engines::price::{Price, Rate};
use madad_engines::terms::TermRules;
use madad_engines::testing::{KEY, PretendVendor, Reply, clip};
use madad_engines::{Ask, ClipEngine, EngineError};
use serde::Deserialize;

static KEEPER: Info = Info {
    id: "keeper",
    kind: Kind::Engine,
    vendor: "Keeper",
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
    build: Build::Engine(|setup| Arc::new(Keeper(setup.http))),
};

struct Keeper(Http);

#[derive(Deserialize)]
struct Made {
    id: String,
}

#[derive(Deserialize)]
struct Text {
    text: String,
}

impl Driver for Keeper {
    fn send(&self, mut call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let file: Made = self.0.json(self.0.post("/files").body(call.clip.wav())).await?;
            call.copies.delete_later(self.0.delete(&format!("/files/{}", path_id(&file.id)?)));
            let job: Made = self.0.json(self.0.post("/jobs")).await?;
            call.copies.delete_later(self.0.delete(&format!("/jobs/{}", path_id(&job.id)?)));
            let text: Text = self.0.json(self.0.get(&format!("/jobs/{}", job.id))).await?;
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
    assert_eq!(deletes(&vendor), BOTH);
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

    let vendor = self::vendor().await;
    vendor.on("POST /jobs", Reply::json(r#"{"id": "../files"}"#));
    let failing = engine(&vendor, PATIENT);
    assert_eq!(failing.hear(&clip(500), &Ask::new("en", &[])).await.err(), Some(EngineError::BadAnswer), "no id goes into a path unread");
    assert!(failing.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), ["DELETE /files/f1"]);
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

#[tokio::test]
async fn a_refused_delete_is_tried_again_and_a_missing_copy_is_fine() {
    let vendor = vendor().await;
    vendor.on("DELETE /jobs/j1", Reply::status(409)); // still running
    vendor.always("DELETE /files/f1", Reply::status(404));
    let engine = engine(&vendor, PATIENT);
    engine.hear(&clip(500), &Ask::new("en", &[])).await.unwrap();
    assert!(engine.copies_gone(SOON).await);
    assert_eq!(deletes(&vendor), ["DELETE /jobs/j1", "DELETE /jobs/j1", "DELETE /files/f1"]);
}
