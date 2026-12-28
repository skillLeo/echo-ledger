//! OpenAI hears Urdu and writes it in Hindi letters. The whole way from its answer over the wire to the windows, the question, the record
//! and the log: the answer counts as a vote, and no Hindi letter is anywhere. The company only pretends, on 127.0.0.1, behind the real
//! driver, so the clock is a real one. All words are invented.

mod stage;

use std::io;
use std::sync::{Arc, Mutex};

use assist_relay::config::{RelayConfig, Shared};
use assist_relay::hearing::Calls;
use assist_relay::hearing::ears::SecondEars;
use madad_engines::testing::{PretendVendor, Reply};
use madad_engines::{Settings, Sound, registry};
use serde_json::{Value, json};

use stage::{AGAIN, App, EAR2, Pretends, PretendsJudge, Relay, Says, Stage, signer};

const ROUTE: &str = "POST /v1/audio/transcriptions";
const SEVENTY: &str = "میں ستر ہزار ریال دے سکتا ہوں";
const SEVENTY_SEVEN: &str = "میں ستتر ہزار ریال دے سکتا ہوں";
/// 70,000. Letter by letter it would say 77,000.
const HINDI: &str = "मैं सत्तर हज़ार रियाल दे सकता हूँ।";
/// "Isn't it", or "not": nobody can tell from these letters.
const OPEN: &str = "है ना मैं सत्तर हज़ार रियाल दे सकता हूँ।";

fn has_hindi(text: &str) -> bool {
    text.chars().any(|c| ('\u{0900}'..='\u{097f}').contains(&c))
}

struct Call {
    app: App,
    relay: Relay,
    openai: PretendVendor,
}

impl Call {
    /// A call in which OpenAI is the only second ear and answers every clip with this text.
    async fn new(rights: &[&str], answer: &str) -> Call {
        // The voice here is a tone that this file made, so OpenAI may have it.
        Call::with(rights, answer, Some(Sound::Test)).await
    }

    /// `sound`: whose sound the engine is told it gets. `None`: what the relay itself says, customers'.
    async fn with(rights: &[&str], answer: &str, sound: Option<Sound>) -> Call {
        let openai = PretendVendor::start().await;
        let body = json!({"text": answer, "languages": [{"code": "hi"}], "logprobs": [{"token": "x", "logprob": -0.1}]});
        openai.always(ROUTE, Reply::json(&body.to_string()));
        let mut config = RelayConfig::built_in();
        config.calls.enabled = true;
        config.calls.keys = vec![signer().public()];
        let stage = Arc::new(Stage::default());
        let (vendor, for_engines, for_judges) = (openai.clone(), Arc::clone(&stage), Arc::clone(&stage));
        let ears = Arc::new(SecondEars::made_by(
            config.ears.clone(),
            config.again.clone(),
            Box::new(move |id, _, settings| {
                if id == "gpt-transcribe" {
                    let sound = sound.unwrap_or(settings.sound);
                    return Ok(vendor.engine_with(id, &Settings { sound, ..settings.clone() }));
                }
                Ok(Arc::new(Pretends { info: registry::info(id).unwrap(), stage: Arc::clone(&for_engines) }))
            }),
            Box::new(move |id, _, _| {
                Ok(Arc::new(PretendsJudge { info: registry::info(id).unwrap(), stage: Arc::clone(&for_judges) }))
            }),
        ));
        let calls = Calls::new(Arc::new(Shared::new(config)), "echoledger", ears.clone());
        let relay = Relay { calls, ears, stage };
        relay.keys(&["openai"]);
        let app = App::new(&relay, rights).await;
        Call { app, relay, openai }
    }

    async fn line(&mut self, text: &str, ms: u64) {
        self.app.line(text, "ur", "").await;
        self.app.pass(ms).await;
    }

    fn asked(&self) -> usize {
        self.openai.lines().len()
    }

    /// Everything a window, the record and a judge got.
    fn told(&self) -> String {
        let app = &self.app;
        let seen: Vec<&Value> = app.seen.iter().map(|(_, message)| message).chain(&app.facts).chain(&app.written).collect();
        let judged: Vec<String> = self.relay.stage.judged().iter().map(|judged| format!("{judged:?}")).collect();
        format!("{} {judged:?} {:?}", json!(seen), app.told)
    }
}

#[tokio::test]
async fn a_line_that_openai_wrote_in_hindi_letters_is_clear_and_stays_urdu() {
    let mut call = Call::new(EAR2, HINDI).await;
    call.line(SEVENTY, 1_500).await;
    assert_eq!(call.asked(), 1);
    assert_eq!(call.app.states().last().unwrap().1, "clear", "both ears heard 70,000");
    let line = call.app.now_shown();
    assert_eq!((&line["ear2"]["agrees"], &line["shown"]["text"]), (&json!(true), &json!(SEVENTY)));
    assert!(!has_hindi(&call.told()));
}

/// Nothing of this opens OpenAI: a customer's line does not leave the relay.
#[tokio::test]
async fn openai_still_gets_no_sound_of_a_customer() {
    let mut call = Call::with(AGAIN, HINDI, None).await;
    call.line(SEVENTY, 2_000).await;
    assert_eq!(call.asked(), 0);
    assert!(!call.app.states().iter().any(|(_, state)| state == "clear"), "{:?}", call.app.states());
}

#[tokio::test]
async fn a_question_about_another_number_has_no_hindi_letter() {
    let mut call = Call::new(EAR2, HINDI).await;
    call.line(SEVENTY_SEVEN, 3_000).await;
    assert_eq!(call.app.states().last().unwrap().1, "ask");
    let fact = call.app.now_shown()["facts"][0].to_string();
    assert!(fact.contains("77000") && fact.contains("70000"), "both numbers stand in the question: {fact}");
    assert!(!has_hindi(&call.told()));
}

/// The relay listens to the open number again, and a judge is asked about it.
#[tokio::test]
async fn nobody_who_is_asked_again_gets_a_hindi_letter() {
    let mut call = Call::new(AGAIN, HINDI).await;
    call.relay.keys(&["openai", "gemini"]);
    call.relay.stage.judge_says(100, Says::CannotTell);
    call.line(SEVENTY_SEVEN, 6_000).await;
    assert!(!call.app.states().iter().any(|(_, state)| state == "clear"), "{:?}", call.app.states());
    assert!(!has_hindi(&call.told()));
}

/// The third ask would not come any more if the first two had counted as faults of the company.
#[tokio::test]
async fn an_answer_that_nobody_can_read_for_sure_is_no_vote_and_no_fault() {
    let mut call = Call::new(EAR2, OPEN).await;
    for n in 1..=3 {
        call.line(SEVENTY, 700).await;
        assert_eq!(call.asked(), n, "line {n}");
    }
    call.app.pass(3_000).await;
    let states = call.app.states();
    assert!(!states.iter().any(|(_, state)| state == "clear"), "{states:?}");
    assert_eq!(states.last().unwrap().1, "not_checked", "{states:?}");
    assert!(!has_hindi(&call.told()));
}

/// Everything that is written to the log.
#[derive(Clone, Default)]
struct Log(Arc<Mutex<Vec<u8>>>);

impl io::Write for Log {
    fn write(&mut self, bytes: &[u8]) -> io::Result<usize> {
        self.0.lock().unwrap().extend_from_slice(bytes);
        Ok(bytes.len())
    }

    fn flush(&mut self) -> io::Result<()> {
        Ok(())
    }
}

/// The log of the whole process, at the level that says the most.
#[tokio::test]
async fn no_hindi_letter_is_in_the_log() {
    let log = Log::default();
    let writer = log.clone();
    let subscriber = assist_relay::logging::with_reports("trace", move || writer.clone());
    tracing::subscriber::set_global_default(subscriber).unwrap();
    for (answer, line) in [(HINDI, SEVENTY_SEVEN), (OPEN, SEVENTY)] {
        let mut call = Call::new(AGAIN, answer).await;
        call.line(line, 2_000).await;
        assert!(call.asked() > 0);
    }
    let log = String::from_utf8(log.0.lock().unwrap().clone()).unwrap();
    assert!(!log.is_empty() && !has_hindi(&log));
    // Written as numbers they would be Hindi letters all the same.
    assert!(!log.contains("\\u09") && !log.contains("ستر"));
}
