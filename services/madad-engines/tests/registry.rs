//! Every registered id answers in one of two ways: its driver runs, or it says why it has none. And no engine gets
//! customers' sound before its row says what the company does with it.
#![allow(clippy::unwrap_used)]

use std::sync::Arc;

use madad_engines::engine::{Answer, Call, Driver, Pending};
use madad_engines::http::Http;
use madad_engines::info::{Build, Info, Kind};
use madad_engines::judge::{JudgeDriver, JudgeReply, Question};
use madad_engines::privacy::{Deletes, Keeps, Privacy};
use madad_engines::testing::{KEY, PretendVendor, clip, patient};
use madad_engines::{Ask, EngineError, JudgeAsk, Settings, Sound, registry};

#[test]
fn every_id_is_registered() {
    let ids: Vec<&str> = registry::ALL.iter().map(|info| info.id).collect();
    assert_eq!(
        ids,
        [
            "soniox-async-v6", "mai-2.5", "assemblyai-sync", "scribe-v3", "gpt-transcribe", "groq-whisper", "sada", "munsit",
            "munsit-en-ar", "gemini-3.8-flash", "gpt-6.3-astra",
        ]
    );
}

const ASK: JudgeAsk<'static> = JudgeAsk { language: "en", sentence: "at ___", a: "one", b: "two" };

/// Asks an engine or a judge about a clip.
async fn ask(vendor: &PretendVendor, info: &'static Info, settings: &Settings) -> Option<EngineError> {
    match info.kind {
        Kind::Engine => vendor.engine_of(info, KEY, settings).hear(&clip(500), &Ask::new("ar", &[])).await.err(),
        Kind::Judge => vendor.judge_of(info, KEY, settings).decide(&clip(500), &ASK).await.err(),
    }
}

#[tokio::test]
async fn an_engine_without_a_driver_says_so_and_sends_nothing() {
    let vendor = PretendVendor::start().await;
    for info in registry::ALL.iter().filter(|info| !info.is_built()) {
        assert_eq!(ask(&vendor, info, &patient()).await, Some(EngineError::NotBuilt), "{}", info.id);
    }
    assert!(vendor.requests().is_empty());
}

/// A driver that sends one request, whatever it is asked.
struct Sends(Http);

impl Driver for Sends {
    fn send(&self, _call: Call) -> Pending<'_, Result<Answer, EngineError>> {
        Box::pin(async move { Err(self.0.send(self.0.post("/")).await.unwrap_err()) })
    }
}

impl JudgeDriver for Sends {
    fn answer(&self, _question: Question) -> Pending<'_, Result<JudgeReply, EngineError>> {
        Box::pin(async move { Err(self.0.send(self.0.post("/")).await.unwrap_err()) })
    }
}

/// The row of a registered engine with a driver that sends, whether its own is written or not.
fn sends(info: &Info) -> Info {
    let build = match info.kind {
        Kind::Engine => Build::Engine(|setup| Arc::new(Sends(setup.http))),
        Kind::Judge => Build::Judge(|setup| Arc::new(Sends(setup.http))),
    };
    Info { build, ..*info }
}

fn leaked(info: Info) -> &'static Info {
    Box::leak(Box::new(info))
}

/// What the pretend vendor answers when nothing was scripted: the request came.
const SENT: Option<EngineError> = Some(EngineError::Refused(500));

#[tokio::test]
async fn customers_sound_goes_nowhere_while_one_answer_about_the_company_is_missing() {
    let settled = Privacy { keeps: Some(Keeps::Days(30)), trains: Some(false), deletes: Some(Deletes::Nothing), on_our_page: true };
    let missing = [
        ("how long it keeps a clip", Privacy { keeps: None, ..settled }),
        ("whether it trains on it", Privacy { trains: None, ..settled }),
        ("it does train on it", Privacy { trains: Some(true), ..settled }),
        ("how the copy is deleted", Privacy { deletes: None, ..settled }),
        ("our privacy page", Privacy { on_our_page: false, ..settled }),
    ];
    let customers = Settings { sound: Sound::Customers, ..patient() };
    for info in registry::ALL {
        let vendor = PretendVendor::start().await;
        let row = sends(info);
        for (what, privacy) in missing {
            let info = leaked(Info { privacy, ..row });
            assert_eq!(ask(&vendor, info, &customers).await, Some(EngineError::NotForCustomers), "{}: {what}", info.id);
        }
        assert!(vendor.requests().is_empty(), "{}", info.id);

        assert_eq!(ask(&vendor, leaked(Info { privacy: settled, ..row }), &customers).await, SENT, "{}: all four", info.id);
        assert_eq!(ask(&vendor, leaked(Info { privacy: Privacy::UNKNOWN, ..row }), &patient()).await, SENT, "{}: test sound", info.id);
    }
}

#[tokio::test]
async fn a_model_in_preview_gets_test_sound_only() {
    let settled = registry::info("groq-whisper").unwrap().privacy;
    let mai = registry::info("mai-2.5").unwrap();
    let info = leaked(Info { privacy: settled, ..sends(mai) });
    let vendor = PretendVendor::start().await;
    let with = |sound, model: &str| Settings { sound, model: Some(model.into()), ..patient() };
    assert_eq!(ask(&vendor, info, &with(Sound::Customers, "MAI-Transcribe-2.5")).await, Some(EngineError::NotForCustomers));
    assert!(vendor.requests().is_empty());
    assert_eq!(ask(&vendor, info, &with(Sound::Test, "MAI-Transcribe-2.5")).await, SENT);
    assert_eq!(ask(&vendor, info, &with(Sound::Customers, "MAI-Transcribe-2")).await, SENT);
}

#[tokio::test]
async fn a_company_that_trains_until_we_opt_out_gets_nothing_before_that_is_done() {
    let vendor = PretendVendor::start().await;
    let not_done = Settings { opted_out: false, ..patient() };
    for info in registry::ALL.iter().filter(|info| info.trains_unless_opted_out) {
        let info = leaked(sends(info));
        assert_eq!(ask(&vendor, info, &not_done).await, Some(EngineError::NotOptedOut), "{}: test sound too", info.id);
        assert!(vendor.requests().is_empty(), "{}", info.id);
    }
    for info in registry::ALL.iter().filter(|info| !info.trains_unless_opted_out) {
        assert_eq!(ask(&vendor, leaked(sends(info)), &not_done).await, SENT, "{}", info.id);
    }
}

#[test]
fn whose_row_is_complete_is_said_here_too() {
    let ids = |which: fn(&Info) -> bool| registry::ALL.iter().filter(|info| which(info)).map(|info| info.id).collect::<Vec<_>>();
    // A change here is a change of what our privacy page promises.
    assert_eq!(ids(|info| info.privacy.is_settled()), ["soniox-async-v6", "assemblyai-sync", "scribe-v3", "groq-whisper"]);
    assert_eq!(ids(|info| info.trains_unless_opted_out), ["assemblyai-sync", "scribe-v3", "sada", "gemini-3.8-flash"]);
}
