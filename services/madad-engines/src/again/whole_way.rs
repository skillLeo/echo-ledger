//! The whole way once, by hand: the loop, the real drivers, HTTP, and a program on this machine that plays the vendors
//! (`tools/madad-pretend-engines`). Its port comes in `MADAD_CLIP_TEST_PORT`; tests/again.rs has the same way against
//! the vendor inside this crate, for every run of the tests.
//!
//! The program knows a clip by its loudest sample. Its answers for this test: `ANSWERS`.
#![allow(clippy::unwrap_used)]

use std::sync::Arc;

use madad_core::compare::two_ears;

use super::*;
use crate::cli::TEST_PORT;
use crate::http::Host;
use crate::info::Settings;
use crate::key::Key;
use crate::registry;

/// The rows for `--answers`, as the program reads them.
const ANSWERS: &str = r#"[
  {"clip": 1, "engine": "gemini-3.8-flash", "hears": "fifteen percent", "after_ms": 300},
  {"clip": 1, "longer_than_ms": 3000, "text": "Hello again. The discount is fifteen percent for you. Good."},
  {"clip": 1, "text": "The discount is fifteen percent for you."},
  {"clip": 2, "engine": "gemini-3.8-flash", "writes": "{\"answer\":\"A\",\"words\":\"x\"}"},
  {"clip": 2, "engine": "azure-mai", "text": "The discount is fifty percent for you."},
  {"clip": 2, "text": "The discount is fifteen percent for you."}
]"#;

struct Tape(i16);

impl Clips for Tape {
    fn clip(&self, _: Side, from_ms: i64, to_ms: i64) -> Pending<'_, Option<Clip>> {
        let samples = usize::try_from((to_ms - from_ms) * 16).unwrap();
        now_ready(Some(Clip::new((0..samples).map(|i| if i % 40 < 20 { self.0 } else { -self.0 }).collect::<Vec<i16>>())))
    }

    fn begins_ms(&self, _: Side, from_ms: i64) -> i64 {
        from_ms
    }

    fn next_line(&self, _: Side) -> Pending<'_, String> {
        now_ready(String::new())
    }
}

fn now_ready<'a, T: Send + 'a>(value: T) -> Pending<'a, T> {
    Box::pin(std::future::ready(value))
}

fn place() -> Place {
    let (one, two) = ("The discount is fifty percent for you.", "The discount is fifteen percent for you.");
    let doubt = two_ears(one, two, "en").doubts.remove(0);
    let ear = |family: &str, text: &str| Ear { family: family.to_owned(), text: text.to_owned(), fact: None };
    Place {
        line_id: "them-1".into(),
        side: Side::Them,
        start_ms: 10_000,
        end_ms: 12_000,
        said_ms: None,
        language: "en".into(),
        english_inside: false,
        ear1: ear("soniox", one),
        ear2: Some(ear("assemblyai", two)),
        sounds_alike: Some(true),
        quiet: false,
        round: 1,
    }
    .at(&doubt)
}

#[tokio::test]
#[ignore = "needs the program tools/madad-pretend-engines and its port in MADAD_CLIP_TEST_PORT"]
async fn against_the_program_that_plays_the_vendors() {
    println!("{ANSWERS}");
    let port: u16 = std::env::var(TEST_PORT).unwrap().parse().unwrap();
    let settings = Settings { opted_out: true, ..Settings::on() };
    let (key, host) = (Key::new("test-key-aaaaaaaaaaaa"), Host::ThisMachine(port));
    let built: Vec<Arc<dyn ClipEngine>> = registry::ALL
        .iter()
        .filter(|info| info.is_built())
        .filter_map(|info| registry::front_door(info, &key, &settings, Some(host)).ok())
        .map(|engine| Arc::new(engine) as Arc<dyn ClipEngine>)
        .collect();
    let judge = Arc::new(registry::bench(registry::info("gemini-3.8-flash").unwrap(), &key, &settings, Some(host)).unwrap());
    let again = Again::new(built, vec![judge]);
    let limit = Limit::new(Highest { loops: 4, micro_usd: 1_000_000 });
    let names = ["Falcon Trading".to_owned()];
    let mut ends = Vec::new();
    for tape in [1, 2] {
        let done = again.listen(&place(), &InCall { clips: &Tape(tape), names: &names, limit: &limit }, &mut |_| {}).await;
        println!("{} {}", tape, serde_json::to_string(&done.counts).unwrap());
        ends.push(done.news.state);
    }
    // With an engine broken by `--fail`, read the rows above: then the first tape may end as a question too.
    assert_eq!(ends, [State::Clear, State::Ask]);
}
