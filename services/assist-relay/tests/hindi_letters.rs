//! OpenAI hears Urdu and writes it in Hindi letters. The whole way from its answer over the wire to the windows, the question, the record
//! and the log: the answer is no vote and no fault, and no Hindi letter is anywhere. The company only pretends, on 127.0.0.1, behind the
//! real driver, so the clock is a real one. All words are invented.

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
const NINETY: &str = "قیمت نوے ہزار ریال ہے";
const SIXTY: &str = "قیمت ساٹھ ہزار ریال ہے";
/// 90,000. Letter by letter in Urdu it would say 1,000.
const HINDI: &str = "कीमत नब्बे हज़ार रियाल है।";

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

/// Nothing of this opens OpenAI: a customer's line does not leave the relay.
#[tokio::test]
async fn openai_still_gets_no_sound_of_a_customer() {
    let mut call = Call::with(AGAIN, HINDI, None).await;
    call.line(NINETY, 2_000).await;
    assert_eq!(call.asked(), 0);
    assert!(!call.app.states().iter().any(|(_, state)| state == "clear"), "{:?}", call.app.states());
}

/// Hindi letters are no vote, so they make nothing sure and open no question, whether they say the same number or another one.
#[tokio::test]
async fn an_answer_in_hindi_letters_says_nothing_about_a_number() {
    for line in [NINETY, SIXTY] {
        let mut call = Call::new(EAR2, HINDI).await;
        call.line(line, 3_000).await;
        // One ask, however slow the computer is: nobody is asked early about the first line of a call, as the relay knows only from a line before
        // how this side speaks.
        assert_eq!(call.asked(), 1);
        let states = call.app.states();
        assert!(!states.iter().any(|(_, state)| state == "clear" || state == "ask"), "{line}: {states:?}");
        assert_eq!(states.last().unwrap().1, "not_checked", "{line}: {states:?}");
        assert!(!has_hindi(&call.told()));
    }
}

/// The relay listens to the open number again, and a judge is asked about it.
#[tokio::test]
async fn nobody_who_is_asked_again_gets_a_hindi_letter() {
    let mut call = Call::new(AGAIN, HINDI).await;
    call.relay.keys(&["openai", "gemini"]);
    call.relay.stage.judge_says(100, Says::CannotTell);
    call.line(SIXTY, 6_000).await;
    assert!(!call.app.states().iter().any(|(_, state)| state == "clear"), "{:?}", call.app.states());
    assert!(!has_hindi(&call.told()));
}

/// Such an answer says nothing about the company, so it is asked about the next line all the same.
#[tokio::test]
async fn answers_in_hindi_letters_are_no_faults() {
    let mut call = Call::new(EAR2, HINDI).await;
    for n in 1..=3 {
        // From the second line on the quiet before it may bring one more ask.
        let before = call.asked();
        call.line(NINETY, 700).await;
        assert!(call.asked() > before, "line {n}");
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
    for line in [SIXTY, NINETY] {
        let mut call = Call::new(AGAIN, HINDI).await;
        call.line(line, 2_000).await;
        assert!(call.asked() > 0);
    }
    let log = String::from_utf8(log.0.lock().unwrap().clone()).unwrap();
    assert!(!log.is_empty() && !has_hindi(&log));
    // Written as numbers they would be Hindi letters all the same.
    assert!(!log.contains("\\u09") && !log.contains("نوے"));
}
