//! No word, name or key of a call stands in a log line, at any level: the check that every driver's test makes must find
//! one that does.
#![allow(clippy::panic, clippy::unwrap_used)]

use std::sync::Arc;

use madad_engines::engine::{Answer, Call, Driver, Pending};
use madad_engines::error::EngineError;
use madad_engines::info::{Build, Info, Setup};
use madad_engines::testing::{Contract, Logged, PretendVendor, Reply, check_engine_of, clip};
use madad_engines::{Ask, registry};

const ROUTE: &str = "POST /v1/transcribe";
const GOOD: &str = r#"{"text": "we meet on Tuesday"}"#;

/// A good driver whose builder left a line in it.
struct Chatty {
    good: Arc<dyn Driver>,
    line: fn(&[String], &str),
}

impl Driver for Chatty {
    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            let names = call.terms.0.clone();
            let answer = self.good.send(call).await?;
            (self.line)(&names, &answer.text);
            Ok(answer)
        })
    }
}

fn chatty(setup: Setup, line: fn(&[String], &str)) -> Arc<dyn Driver> {
    let Build::Engine(good) = registry::info("assemblyai-sync").unwrap().build else { panic!("it is built") };
    Arc::new(Chatty { good: good(setup), line })
}

async fn check(build: fn(Setup) -> Arc<dyn Driver>) {
    let info = Info { build: Build::Engine(build), ..*registry::info("assemblyai-sync").unwrap() };
    let contract = Contract { engine: "assemblyai-sync", language: "en", not_heard: "sw", before: &[], route: ROUTE, good: GOOD };
    check_engine_of(Box::leak(Box::new(info)), &contract).await;
}

#[tokio::test]
#[should_panic(expected = "\"Tuesday\" is in the log")]
async fn a_heard_word_in_a_log_line_is_found() {
    check(|setup| chatty(setup, |_, text| tracing::trace!(last = text.split(' ').next_back(), "heard"))).await;
}

#[tokio::test]
#[should_panic(expected = "\"خالد\" is in the log")]
async fn a_name_in_a_span_is_found() {
    check(|setup| chatty(setup, |names, _| drop(tracing::debug_span!("asked", ?names)))).await;
}

#[tokio::test]
async fn a_line_without_them_is_fine() {
    check(|setup| chatty(setup, |names, text| tracing::info!(names = names.len(), chars = text.len()))).await;
}

#[tokio::test]
async fn the_lines_of_the_http_client_are_read_too() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::json(GOOD));
    let logged = Logged::start();
    vendor.engine("assemblyai-sync").hear(&clip(500), &Ask::new("en", &[])).await.unwrap();
    let lines = logged.lines();
    for part in ["reqwest::connect: starting new connection", "madad_engines::engine: event=engine_heard engine=assemblyai-sync status=ok"] {
        assert!(lines.iter().any(|line| line.starts_with(part)), "{part}: {lines:?}");
    }
}
