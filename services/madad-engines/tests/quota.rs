//! The clips never use up what the company takes from one account: the transcripts of our customers may run in the same
//! one. The engine here is made up; its company takes six requests at the same time.
#![allow(clippy::unwrap_used)]

use std::sync::Arc;
use std::time::Duration;

use madad_engines::engine::{Answer, Call, Driver, Held, Pending};
use madad_engines::http::{Auth, Http};
use madad_engines::info::{Build, Info, Kind, Region};
use madad_engines::price::{Price, Rate};
use madad_engines::privacy::Privacy;
use madad_engines::quota::Quota;
use madad_engines::terms::TermRules;
use madad_engines::testing::{KEY, PretendVendor, Reply, clip, patient};
use madad_engines::{Ask, ClipEngine, EngineError, Settings};
use tokio::task::JoinSet;

const ROW: Info = Info {
    id: "narrow",
    kind: Kind::Engine,
    vendor: "Narrow",
    privacy: Privacy::UNKNOWN,
    trains_unless_opted_out: false,
    quota: Quota { at_once: Some(6), ..Quota::UNKNOWN },
    previews: &[],
    family: "narrow",
    models: &["narrow-1"],
    regions: &[Region { name: "global", base: "https://narrow.example" }],
    languages: &["en"],
    options: &[],
    key_env: "NARROW_API_KEY",
    auth: Auth { header: "authorization", prefix: "" },
    terms: TermRules::NONE,
    min_ms: 0,
    max_ms: 60_000,
    keeps_copy: false,
    price: Price { rate: Rate::per_hour(100_000), note: "", page: "https://narrow.example", read_on: "2026-12-25" },
    build: Build::Engine(|setup| Arc::new(Narrow(setup.http))),
};
/// Madad's clips.
static NARROW: Info = ROW;
/// The same company, and it keeps a copy: a call goes on after its time limit.
static KEEPING: Info = Info { keeps_copy: true, ..ROW };
/// The transcripts of our customers in the same account: the server's own calls, without the clips' limit.
static CUSTOMERS: Info = Info { quota: Quota { at_once: Some(1_000), ..Quota::UNKNOWN }, ..ROW };

struct Narrow(Http);

impl Driver for Narrow {
    fn send(&self, call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move {
            self.0.send(self.0.post("/hear").body(call.clip.wav())).await?;
            Ok(Answer { text: "hello".into(), words: vec![], confidence: None })
        })
    }
}

const ROUTE: &str = "POST /hear";
const BUSY: EngineError = EngineError::RateLimited { retry_after: None };

/// Asks about `clips` clips at the same time: how many were heard, and how many found the engine busy.
async fn ask(engine: &Arc<dyn ClipEngine>, clips: usize) -> (usize, usize) {
    let mut asked = JoinSet::new();
    for _ in 0..clips {
        let engine = Arc::clone(engine);
        asked.spawn(async move { engine.hear(&clip(500), &Ask::new("en", &[])).await });
    }
    let answers = asked.join_all().await;
    let heard = answers.iter().filter(|answer| answer.is_ok()).count();
    (heard, answers.iter().filter(|answer| matches!(answer, Err(EngineError::RateLimited { .. }))).count())
}

/// A company that needs a moment for each clip.
async fn slow_vendor() -> PretendVendor {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::status(200).after(Duration::from_millis(500)));
    vendor
}

#[tokio::test]
async fn at_its_limit_the_company_still_takes_the_customers_transcripts_and_the_clips_wait() {
    let vendor = slow_vendor().await;
    vendor.at_most(6);
    let (clips, customers) = (vendor.engine_of(&NARROW, KEY, &patient()), vendor.engine_of(&CUSTOMERS, KEY, &patient()));
    let (clips, customers) = tokio::join!(ask(&clips, 20), ask(&customers, 4));
    assert_eq!(customers, (4, 0), "every transcript goes through");
    assert_eq!(clips, (2, 18), "two of six is under half, whatever the clips would like");
    assert_eq!(vendor.requests().len(), 6, "a clip that is not let in is not sent");
}

#[tokio::test]
async fn a_place_is_free_again_after_an_answer_and_relays_share_the_places() {
    let vendor = slow_vendor().await;
    let engine = vendor.engine_of(&NARROW, KEY, &patient());
    assert_eq!(ask(&engine, 3).await, (2, 1));
    assert_eq!(ask(&engine, 3).await, (2, 1));
    let one_of_two = vendor.engine_of(&NARROW, KEY, &Settings { relays: Some(2), ..patient() });
    assert_eq!(ask(&one_of_two, 3).await, (1, 2));
}

/// Our account has a bigger plan than the one that is built in, and the caller counts.
#[tokio::test]
async fn the_built_in_limits_do_not_count_when_the_caller_counts_itself() {
    static SMALL_PLAN: Info = Info { quota: Quota { at_once: None, a_minute: Some(10), a_day: Some(100) }, ..ROW };
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::status(200));
    let engine = vendor.engine_of(&SMALL_PLAN, KEY, &patient());
    assert_eq!(ask(&engine, 5).await, (4, 1), "less than half of ten a minute");
    let counted = vendor.engine_of(&SMALL_PLAN, KEY, &Settings { counted: true, ..patient() });
    for _ in 0..5 {
        assert_eq!(ask(&counted, 4).await, (4, 0));
    }
    // The vendor's own word still counts.
    vendor.always(ROUTE, Reply::status(429).with("retry-after", "30"));
    let sent = vendor.requests().len();
    assert_eq!((ask(&counted, 1).await, ask(&counted, 1).await), ((0, 1), (0, 1)));
    assert_eq!(vendor.requests().len(), sent + 1, "the second one is not sent");
}

#[tokio::test]
async fn a_call_nobody_waits_for_any_more_still_has_its_place() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::status(200).after(Duration::from_secs(3)));
    let engine = vendor.engine_of(&KEEPING, KEY, &Settings { timeout_ms: Some(200), ..patient() });
    let hear = async || engine.hear(&clip(500), &Ask::new("en", &[])).await.err();
    assert_eq!((hear().await, hear().await), (Some(EngineError::Timeout), Some(EngineError::Timeout)));
    assert_eq!(hear().await, Some(BUSY), "both calls hold their sound still");
    assert_eq!(vendor.requests().len(), 2);
    engine.copies_gone(Duration::from_secs(40)).await;
    assert_eq!(hear().await, Some(EngineError::Timeout), "a place is free again");
}

/// The caller counts itself: what it gave along comes back when the call is over, and not when nobody waits any more.
#[tokio::test]
async fn what_the_caller_gives_along_is_held_until_the_call_is_over() {
    let vendor = PretendVendor::start().await;
    vendor.always(ROUTE, Reply::status(200).after(Duration::from_secs(3)));
    let settings = Settings { counted: true, timeout_ms: Some(200), ..patient() };
    for (row, still_held) in [(&KEEPING, 1), (&NARROW, 0)] {
        let engine = vendor.engine_of(row, KEY, &settings);
        let place: Held = Arc::new("a place");
        let answer = engine.hear(&clip(500), &Ask::new("en", &[]).held_by(&place)).await;
        assert_eq!(answer.err(), Some(EngineError::Timeout));
        assert_eq!(Arc::strong_count(&place) - 1, still_held, "keeps a copy: {}", row.keeps_copy);
        engine.copies_gone(Duration::from_secs(40)).await;
        assert_eq!(Arc::strong_count(&place), 1);
    }
}

/// A driver that never gets its answer, and one that breaks while nobody waits for it any more.
struct Ends(fn() -> Pending<'static, Result<Answer, EngineError>>);

impl Driver for Ends {
    fn send(&self, _: Call) -> Pending<'_, Result<Answer, EngineError>> {
        (self.0)()
    }

    fn linger(&self) -> Duration {
        Duration::from_secs(1)
    }
}

#[tokio::test]
#[allow(clippy::panic)]
async fn a_call_that_hangs_or_breaks_does_not_hold_it_for_ever() {
    static HANGS: Info =
        Info { build: Build::Engine(|_| Arc::new(Ends(|| Box::pin(std::future::pending())))), keeps_copy: true, ..ROW };
    static BREAKS: Info = Info {
        build: Build::Engine(|_| {
            Arc::new(Ends(|| {
                Box::pin(async {
                    tokio::time::sleep(Duration::from_millis(600)).await;
                    panic!("the driver breaks")
                })
            }))
        }),
        keeps_copy: true,
        ..ROW
    };
    let vendor = PretendVendor::start().await;
    let settings = Settings { counted: true, timeout_ms: Some(200), ..patient() };
    for row in [&HANGS, &BREAKS] {
        let engine = vendor.engine_of(row, KEY, &settings);
        let place: Held = Arc::new("a place");
        let answer = engine.hear(&clip(500), &Ask::new("en", &[]).held_by(&place)).await;
        assert_eq!(answer.err(), Some(EngineError::Timeout));
        assert_eq!(Arc::strong_count(&place), 2);
        engine.copies_gone(Duration::from_secs(40)).await;
        assert_eq!(Arc::strong_count(&place), 1);
    }
}

#[tokio::test]
async fn when_the_company_is_busy_the_clips_give_way() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::status(429).with("retry-after", "2"));
    vendor.always(ROUTE, Reply::status(200));
    let engine = vendor.engine_of(&NARROW, KEY, &patient());
    let hear = async || engine.hear(&clip(500), &Ask::new("en", &[])).await.err();
    assert_eq!(hear().await, Some(EngineError::RateLimited { retry_after: Some(Duration::from_secs(2)) }));
    assert!(matches!(hear().await, Some(EngineError::RateLimited { retry_after: Some(wait) }) if wait <= Duration::from_secs(2)));
    assert_eq!(vendor.requests().len(), 1, "the second one is not sent");
    tokio::time::sleep(Duration::from_millis(2_100)).await;
    assert_eq!(hear().await, None);

    // The server's own transcript met the limit, and the server says so.
    engine.give_way(Duration::from_secs(60));
    assert!(matches!(hear().await, Some(EngineError::RateLimited { retry_after: Some(_) })));
    assert_eq!(vendor.requests().len(), 2);
}

#[tokio::test]
async fn the_caller_learns_whether_the_clip_went_out() {
    let vendor = PretendVendor::start().await;
    vendor.on(ROUTE, Reply::status(429).with("retry-after", "60"));
    let engine = vendor.engine_of(&NARROW, KEY, &patient());
    let clip = clip(500);
    let ask = Ask::new("en", &[]);
    let busy = |answer: &Result<_, _>| matches!(answer, Err(EngineError::RateLimited { .. }));

    let company = engine.hear_and_tell(&clip, &ask).await;
    assert!(company.sent && busy(&company.answer), "{company:?}");
    let ours = engine.hear_and_tell(&clip, &ask).await;
    assert!(!ours.sent && busy(&ours.answer), "the same error, and nothing was sent: {ours:?}");

    let no_key = vendor.engine_of(&NARROW, "", &patient()).hear_and_tell(&clip, &ask).await;
    assert_eq!((no_key.sent, no_key.answer.err()), (false, Some(EngineError::Auth)));
    assert_eq!(vendor.requests().len(), 1, "only the first one");

    vendor.on(ROUTE, Reply::status(401));
    let wrong_key = vendor.engine_of(&NARROW, KEY, &patient()).hear_and_tell(&clip, &ask).await;
    assert_eq!((wrong_key.sent, wrong_key.answer.err()), (true, Some(EngineError::Auth)));
    vendor.on(ROUTE, Reply::status(200));
    let heard = vendor.engine_of(&NARROW, KEY, &patient()).hear_and_tell(&clip, &ask).await;
    assert!(heard.sent && heard.answer.is_ok());
}
