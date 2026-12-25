//! A restart forgets the deletes that were still to do. The copies are found in the vendor's own list, by our mark, and
//! deleted; never a recording of a customer in the same account. The engine here is made up.
#![allow(clippy::unwrap_used)]

use std::sync::Arc;
use std::time::Duration;

use madad_engines::copies::OURS;
use madad_engines::engine::{Answer, Call, Driver, Pending};
use madad_engines::error::EngineError;
use madad_engines::http::{Auth, Http};
use madad_engines::info::{Build, Info, Kind, Region};
use madad_engines::price::{Price, Rate};
use madad_engines::privacy::Privacy;
use madad_engines::quota::Quota;
use madad_engines::terms::TermRules;
use madad_engines::testing::{Logged, PretendVendor, Reply};
use serde::Deserialize;

static LISTER: Info = Info {
    id: "lister",
    kind: Kind::Engine,
    vendor: "Lister",
    privacy: Privacy::UNKNOWN,
    trains_unless_opted_out: false,
    quota: Quota::UNKNOWN,
    previews: &[],
    family: "lister",
    models: &["lister-1"],
    regions: &[Region { name: "global", base: "https://lister.example" }],
    languages: &["en"],
    options: &[],
    key_env: "LISTER_API_KEY",
    auth: Auth { header: "authorization", prefix: "" },
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 60_000,
    keeps_copy: true,
    price: Price { rate: Rate::per_hour(100_000), note: "", page: "https://lister.example", read_on: "2026-12-25" },
    build: Build::Engine(|setup| Arc::new(Lister(setup.http))),
};

struct Lister(Http);

#[derive(Deserialize)]
struct Kept {
    id: String,
    mark: Option<String>,
}

impl Driver for Lister {
    fn kept_copies(&self) -> Option<Pending<'_, Result<Vec<String>, EngineError>>> {
        Some(Box::pin(async move {
            let all: Vec<Kept> = self.0.json(self.0.get("/files")).await?;
            Ok(all.into_iter().filter(|kept| kept.mark.as_deref() == Some(OURS)).map(|kept| format!("/files/{}", kept.id)).collect())
        }))
    }

    fn send(&self, _call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async { Err(EngineError::BadAnswer) })
    }
}

/// How long a copy must be there, and the time from one round to the next.
const OLD: Duration = Duration::from_millis(200);
const EVERY: Duration = Duration::from_millis(800);

const LIST: &str = "GET /files";

fn list(copies: &[(&str, &str)]) -> Reply {
    let copies: Vec<_> = copies.iter().map(|(id, mark)| format!(r#"{{"id": "{id}", "mark": {mark}}}"#)).collect();
    Reply::json(&format!("[{}]", copies.join(",")))
}

const CLIP: &str = r#""madad-clip""#;

/// Waits until `lists` rounds have asked for the list, and a little for what follows.
async fn after(vendor: &PretendVendor, lists: usize) {
    while vendor.lines().iter().filter(|line| *line == LIST).count() < lists {
        tokio::time::sleep(Duration::from_millis(10)).await;
    }
    tokio::time::sleep(OLD).await;
}

fn deletes(vendor: &PretendVendor) -> Vec<String> {
    vendor.lines().into_iter().filter(|line| line.starts_with("DELETE")).collect()
}

#[tokio::test]
async fn what_an_earlier_run_forgot_is_deleted_at_the_start_and_again_and_again() {
    let vendor = PretendVendor::start().await;
    let recordings = [("r1", "null"), ("r2", r#""recording 7""#)];
    vendor.on(LIST, list(&[&[("job", CLIP), ("old", CLIP)], &recordings[..]].concat()));
    // "new" was sent while the clean-up waited: a call may still work on it.
    vendor.on(LIST, list(&[&[("new", CLIP), ("job", CLIP), ("old", CLIP)], &recordings[..]].concat()));
    vendor.always(LIST, list(&[&[("new", CLIP)], &recordings[..]].concat()));
    for id in ["old", "job", "new"] {
        vendor.always(&format!("DELETE /files/{id}"), Reply::status(204));
    }
    let engine = vendor.engine_that_cleans_up(&LISTER, OLD, EVERY);
    after(&vendor, 2).await;
    assert_eq!(deletes(&vendor), ["DELETE /files/job", "DELETE /files/old"], "in the order of the list, and only ours");
    after(&vendor, 4).await;
    assert_eq!(deletes(&vendor)[2..], ["DELETE /files/new"], "in the next round it is old");
    assert_eq!(engine.copies_left(), 0);

    drop(engine);
    let so_far = vendor.lines().len();
    tokio::time::sleep(EVERY + OLD).await;
    assert_eq!(vendor.lines().len(), so_far, "it ends with its engine");
}

#[tokio::test]
async fn a_forgotten_copy_that_cannot_be_deleted_is_said_once() {
    let logged = Logged::start();
    let vendor = PretendVendor::start().await;
    vendor.on(LIST, Reply::status(500)); // the first round finds nothing out; the next one goes on
    vendor.always(LIST, list(&[("stays", CLIP)]));
    vendor.always("DELETE /files/stays", Reply::status(404));
    let engine = vendor.engine_that_cleans_up(&LISTER, OLD, EVERY);
    after(&vendor, 5).await;
    assert_eq!(deletes(&vendor).len(), 2, "one try in each round");
    assert_eq!(engine.copies_left(), 1);
    let lines = logged.lines();
    let count = |event: &str| lines.iter().filter(|line| line.contains(event)).count();
    assert_eq!((count("vendor_copies_not_listed"), count("vendor_copy_not_found")), (1, 1), "{lines:?}");
    assert!(lines.iter().all(|line| !line.contains("vendor_copy") || (line.contains("engine=lister") && !line.contains("stays"))), "{lines:?}");
}

#[tokio::test]
async fn without_a_copy_of_ours_nothing_is_waited_for() {
    let vendor = PretendVendor::start().await;
    vendor.always(LIST, list(&[("r1", "null")]));
    let _engine = vendor.engine_that_cleans_up(&LISTER, OLD, Duration::from_secs(60));
    after(&vendor, 1).await;
    tokio::time::sleep(OLD).await;
    assert_eq!(vendor.lines(), [LIST], "one list is enough");
}
