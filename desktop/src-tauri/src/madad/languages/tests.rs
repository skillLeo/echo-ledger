//! What a change does and does not do, with an app that only writes down what it is asked for. The sound and the lines are
//! in `tests/madad_languages.rs`.

use std::time::Duration;

use tokio::sync::Notify;

use super::*;

fn pair(reads: &str, speaks: Option<&str>) -> Pair {
    Pair { reads: reads.into(), speaks: speaks.map(str::to_string) }
}

/// An app that records the call `c_1`.
struct App {
    pair: Mutex<Option<Pair>>,
    is_picked: Mutex<bool>,
    asked: Mutex<Vec<String>>,
    /// The next ear is not opened, and why.
    refuses: Mutex<Option<&'static str>>,
    /// The next ear is only open once this was said.
    opens: Option<Notify>,
}

impl App {
    fn new(of: Pair) -> Self {
        Self { pair: Mutex::new(Some(of)), is_picked: Mutex::new(false), asked: Mutex::default(), refuses: Mutex::default(), opens: None }
    }

    fn says(&self, what: String) {
        self.asked.lock().unwrap().push(what);
    }

    fn asked(&self) -> Vec<String> {
        self.asked.lock().unwrap().clone()
    }
}

/// Written down when it is let go.
struct Waits(Arc<App>);

impl Drop for Waits {
    fn drop(&mut self) {
        self.0.says("the new words go on".into());
    }
}

struct Of(Arc<App>);

impl Around for Of {
    fn pair(&self, recording: &str) -> Option<Pair> {
        self.0.pair.lock().unwrap().clone().filter(|_| recording == "c_1")
    }

    fn is_picked(&self, _: &str) -> bool {
        *self.0.is_picked.lock().unwrap()
    }

    fn hears(&self, recording: String, pair: Pair, by: By) -> BoxFuture<'_, Result<Since, String>> {
        Box::pin(async move {
            self.0.says(format!("a new ear for {recording}: {}, {}{}", pair.reads, pair.speaks.as_deref().unwrap_or("-"), if by == By::Person { "" } else { " (a hint)" }));
            if let Some(opens) = &self.0.opens {
                opens.notified().await;
            }
            match self.0.refuses.lock().unwrap().take() {
                Some(why) => Err(why.to_string()),
                None => Ok(Since { at_ms: Some(61_500), waits: Some(Box::new(Waits(self.0.clone()))) }),
            }
        })
    }

    fn keeps(&self, recording: &str, pair: &Pair, by: By, at_ms: Option<u64>) {
        *self.0.pair.lock().unwrap() = Some(pair.clone());
        *self.0.is_picked.lock().unwrap() = by == By::Person;
        let who = if let By::Heard { from_ms } = by { format!(" (heard since {from_ms})") } else { String::new() };
        self.0.says(format!("{recording} is in {}, {} from {at_ms:?}{who}", pair.reads, pair.speaks.as_deref().unwrap_or("-")));
    }
}

fn changes(app: App) -> (Arc<App>, Arc<Changes>) {
    let app = Arc::new(app);
    (app.clone(), Changes::new(Arc::new(Of(app))))
}

#[tokio::test]
async fn the_change_is_written_down_once_the_new_ear_hears_and_only_then_do_its_words_go_on() {
    let (app, changes) = changes(App::new(pair("en", Some("en"))));
    assert_eq!(changes.change("c_1", pair("en", Some("ar")), By::Person).await, Ok(()));
    assert_eq!(app.asked(), ["a new ear for c_1: en, ar", "c_1 is in en, ar from Some(61500)", "the new words go on"]);
    assert_eq!(changes.pair("c_1"), Some(pair("en", Some("ar"))));
    // The same again: nothing is opened for it.
    assert_eq!(changes.change("c_1", pair("en", Some("ar")), By::Person).await, Ok(()));
    assert_eq!(app.asked().len(), 3);
}

/// What a language counts for and since when is for the app to know, so it has to hear who said it.
#[tokio::test]
async fn who_says_it_and_from_when_reaches_the_app_unchanged() {
    let (app, changes) = changes(App::new(pair("en", Some("en"))));
    assert_eq!(changes.change("c_1", pair("en", Some("ar")), By::Heard { from_ms: 48_200 }).await, Ok(()));
    assert_eq!(app.asked(), ["a new ear for c_1: en, ar (a hint)", "c_1 is in en, ar from Some(61500) (heard since 48200)", "the new words go on"]);
}

#[tokio::test]
async fn a_new_ear_that_is_not_opened_leaves_the_call_in_its_languages_and_the_next_try_is_a_new_one() {
    let (app, changes) = changes(App::new(pair("en", Some("en"))));
    *app.refuses.lock().unwrap() = Some("budget_exceeded");
    assert_eq!(changes.change("c_1", pair("en", Some("ar")), By::Person).await, Err(No::NotOpened));
    assert_eq!(app.asked(), ["a new ear for c_1: en, ar"], "nothing is written down");
    assert_eq!(changes.pair("c_1"), Some(pair("en", Some("en"))));
    assert_eq!(changes.change("c_1", pair("en", Some("ar")), By::Person).await, Ok(()));
}

#[tokio::test]
async fn a_second_change_waits_for_the_first_one() {
    let (app, changes) = changes(App { opens: Some(Notify::new()), ..App::new(pair("en", Some("en"))) });
    let press = |to: &'static str| {
        let changes = changes.clone();
        tokio::spawn(async move { changes.change("c_1", pair("en", Some(to)), By::Person).await })
    };
    let first = press("ar");
    tokio::time::sleep(Duration::from_millis(20)).await;
    let second = press("ur");
    tokio::time::sleep(Duration::from_millis(20)).await;
    assert_eq!(app.asked(), ["a new ear for c_1: en, ar"], "one new ear at a time");
    app.opens.as_ref().unwrap().notify_one();
    assert_eq!(first.await.unwrap(), Ok(()));
    app.opens.as_ref().unwrap().notify_one();
    assert_eq!(second.await.unwrap(), Ok(()));
    let asked = app.asked();
    assert_eq!(asked[1..4], ["c_1 is in en, ar from Some(61500)", "the new words go on", "a new ear for c_1: en, ur"], "the first is through before the second begins");
    assert_eq!(changes.pair("c_1"), Some(pair("en", Some("ur"))), "the last press counts");
}

#[tokio::test]
async fn nothing_is_opened_for_another_call_or_a_language_the_captions_do_not_have() {
    let (app, changes) = changes(App::new(pair("en", Some("fr"))));
    assert_eq!(changes.change("c_2", pair("en", Some("ar")), By::Person).await, Err(No::NoCall));
    for wrong in [pair("en", Some("de")), pair("en", Some("")), pair("fr", Some("fr"))] {
        assert_eq!(changes.change("c_1", wrong.clone(), By::Person).await, Err(No::Unknown), "{wrong:?}");
    }
    assert!(app.asked().is_empty());
    // The settings had put the call into French. Our user reads Urdu from here on; the French side is not touched.
    assert_eq!(changes.change("c_1", pair("ur", Some("fr")), By::Person).await, Ok(()));
}

#[tokio::test]
async fn a_call_that_ends_meanwhile_gets_nothing_and_a_later_press_on_the_language_chip_counts() {
    let (app, changes) = changes(App { opens: Some(Notify::new()), ..App::new(pair("en", Some("en"))) });
    let change = |to: &'static str| {
        let changes = changes.clone();
        tokio::spawn(async move { changes.change("c_1", pair("en", Some(to)), By::Person).await })
    };
    let pressed = change("ar");
    tokio::time::sleep(Duration::from_millis(20)).await;
    *app.pair.lock().unwrap() = Some(pair("en", Some("ur")));
    app.opens.as_ref().unwrap().notify_one();
    assert_eq!(pressed.await.unwrap(), Ok(()));
    assert_eq!(app.asked(), ["a new ear for c_1: en, ar", "the new words go on"], "the chip's Urdu stays");

    let pressed = change("ar");
    tokio::time::sleep(Duration::from_millis(20)).await;
    *app.pair.lock().unwrap() = None;
    app.opens.as_ref().unwrap().notify_one();
    assert_eq!(pressed.await.unwrap(), Err(No::NoCall));
    assert_eq!(app.asked().last().unwrap(), "the new words go on", "nothing waits for ever");
}

/// What was heard changes a call that is still as it was then, and nothing our user picked since.
#[tokio::test]
async fn what_our_user_picks_counts_more_than_what_was_heard() {
    let (app, changes) = changes(App::new(pair("en", Some("en"))));
    let was = changes.asked("c_1").unwrap();
    assert_eq!(was, Asked { pair: pair("en", Some("en")), is_picked: false, heard_of_us: None });
    assert_eq!(changes.heard("c_1", &was, "ar", 48_200).await, Ok(()));
    assert_eq!(app.asked()[..2], ["a new ear for c_1: en, ar (a hint)", "c_1 is in en, ar from Some(61500) (heard since 48200)"]);
    // Their next lines still tell of the call as it was before that.
    assert_eq!(changes.heard("c_1", &was, "ur", 50_000).await, Ok(()));
    assert_eq!(app.asked().len(), 3, "nothing is opened for them");
    // The language our user picked is heard badly. The ear is asked anew for it, as a hint.
    assert_eq!(changes.change("c_1", pair("en", Some("ur")), By::Person).await, Ok(()));
    let was = changes.asked("c_1").unwrap();
    assert!(was.is_picked);
    assert_eq!(changes.heard("c_1", &was, "ur", 70_000).await, Ok(()));
    assert_eq!(app.asked()[6..8], ["a new ear for c_1: en, ur (a hint)", "c_1 is in en, ur from Some(61500) (heard since 70000)"]);
    assert_eq!(changes.heard("c_2", &was, "ur", 70_000).await, Err(No::NoCall));
}

#[tokio::test]
async fn the_language_chip_pressed_while_the_heard_one_is_opened_stays() {
    // To another language, and to the one that was heard: then it is our user's word, not a hint.
    for picked in ["ur", "ar"] {
        let (app, changes) = changes(App { opens: Some(Notify::new()), ..App::new(pair("en", Some("en"))) });
        let heard = {
            let changes = changes.clone();
            tokio::spawn(async move { changes.heard("c_1", &changes.asked("c_1").unwrap(), "ar", 48_200).await })
        };
        tokio::time::sleep(Duration::from_millis(20)).await;
        (*app.pair.lock().unwrap(), *app.is_picked.lock().unwrap()) = (Some(pair("en", Some(picked))), true);
        app.opens.as_ref().unwrap().notify_one();
        assert_eq!(heard.await.unwrap(), Ok(()));
        assert_eq!(app.asked(), ["a new ear for c_1: en, ar (a hint)", "the new words go on"], "{picked}");
        assert_eq!(changes.asked("c_1"), Some(Asked { pair: pair("en", Some(picked)), is_picked: true, heard_of_us: None }));
    }
}

#[test]
fn what_our_user_reads_is_changed_for_this_call_alone() {
    // The app's own language, whatever it is on this computer.
    let own = reads("c_reads_1");
    let other = if own == "ur" { "ar" } else { "ur" };
    reads_now("c_reads_1", &own);
    assert_eq!(*picked_to_read(), None, "it stays the app's, also when that is changed later");
    reads_now("c_reads_1", other);
    assert_eq!((reads("c_reads_1").as_str(), reads("c_reads_2")), (other, own));
}

#[test]
fn a_side_nobody_named_is_shown_in_the_language_our_user_reads() {
    assert_eq!(pair("en", None).shown(), pair("en", Some("en")).shown());
    assert_ne!(pair("en", None).shown(), pair("en", Some("ar")).shown());
}

/// What our user was heard to speak belongs to one call. A language he picks takes it back.
#[test]
fn what_was_heard_of_us_is_of_one_call_alone() {
    assert_eq!(heard_of_us("c_of_us"), None);
    heard_of_us_now("c_of_us", Some("ur"));
    assert_eq!((heard_of_us("c_of_us").as_deref(), heard_of_us("c_next")), (Some("ur"), None));
    heard_of_us_now("c_next", None);
    assert_eq!(heard_of_us("c_of_us").as_deref(), Some("ur"), "another call takes nothing back");
    heard_of_us_now("c_of_us", None);
    assert_eq!(heard_of_us("c_of_us"), None);

    // In the same test: there is one place for it, and tests run side by side. Only a call in the language he reads says what he speaks.
    heard_of_us_now("c_picked", Some("en"));
    for elsewhere in [pair("ur", None), pair("ur", Some("en")), pair("ur", Some("ar"))] {
        assert!(!picked_now("c_picked", &elsewhere), "{elsewhere:?}");
        assert_eq!(heard_of_us("c_picked").as_deref(), Some("en"), "{elsewhere:?}");
    }
    assert!(!picked_now("c_other", &pair("ur", Some("ur"))), "of another call");
    assert!(picked_now("c_picked", &pair("ur", Some("ur"))));
    assert_eq!(heard_of_us("c_picked"), None);
    assert!(!picked_now("c_picked", &pair("ur", Some("ur"))), "nothing new is told");
}

/// Whoever asks for the languages of a call has to get those of the call. One that still asked for the app's would turn the
/// translation back with the next word.
#[test]
fn everything_that_asks_for_the_languages_of_a_call_gets_the_changed_ones() {
    let record = include_str!("../mod.rs");
    let engine = include_str!("../../hearing/app.rs");
    assert!(record.contains("reads: languages::reads(&info.client_ref),") && !record.contains("words::language()"));
    assert!(engine.contains("translated(&languages::reads(recording), speaks.as_deref()") && !engine.contains("words::language()"));
    // The engine hears of it from the state of the call alone (`call::Calls`), but for a state that says nothing new.
    let keeps = &engine[engine.find("fn keeps(").unwrap()..];
    let keeps = &keeps[..keeps.find("\n    }\n").unwrap()];
    let told = keeps.find("emit_recording_state(").expect("the state is told");
    let itself = keeps.find("self.translate(").expect("the engine is told");
    assert!(told < itself && keeps[told..itself].contains("before.shown() == pair.shown()"));
    assert_eq!(keeps.matches("translate(").count(), 1, "never twice");
    // The server decides by the languages whether the call has checks, so it hears of them there too.
    assert!(keeps[itself..].contains("crate::madad::languages_known();"));
    assert!(engine.matches("spoken(&pair, languages::heard_of_us(recording))").count() == 1 && engine.contains("self.recording().and_then(|recording| self.spoken(&recording))"), "compared with what the ticket says");
    // What our user was heard to speak goes to the server at once, and what he picks counts more.
    let hears_us = &engine[engine.find("fn hears_us(").unwrap()..];
    let hears_us = &hears_us[..hears_us.find("\n    }\n").unwrap()];
    assert!(hears_us.contains("self.translate(Some(recording));") && hears_us.contains("crate::madad::languages_known();"));
    assert_eq!(keeps.matches("languages::picked_now(recording, pair);").count(), 1);
    assert!(keeps.find("languages::picked_now(") < keeps.find("emit_recording_state("), "before anybody asks for it");
    let again = &engine[engine.find("fn picks_again(").unwrap()..];
    assert!(again.starts_with("fn picks_again(&self, recording: &str, pair: &Pair) {\n        if languages::picked_now(recording, pair) {\n            self.translate(Some(recording));\n            crate::madad::languages_known();"));
    // What is picked in the window is a wall for the engine, and it is marked where the new ear hears.
    assert!(include_str!("../languages.rs").contains("change(&call, Pair { reads: me, speaks: them }, By::Person)"));
    assert!(engine.contains("by == By::Person && pair.speaks.is_some()") && keeps.contains("speaks_from(&state, recording, speaks.clone(), at_ms.unwrap_or_else("));
    // What was heard is only a hint, also for every ear after the first one, and marked where it was heard first.
    assert!(engine.contains("state.heard_language(recording).is_none()\n        && state.recording_language.of(recording)") && keeps.contains("(By::Heard { from_ms }, Some(speaks)) => crate::actions::heard_from(&state, recording, speaks, from_ms)"));
    // The language button of the captions says it before the stream opens anew, and before the state is told.
    let button = include_str!("../../actions.rs");
    let button = &button[button.find("pub async fn set_recording_language(").unwrap()..];
    let button = &button[..button.find("\n}\n").unwrap()];
    let places = ["speaks_from(", "crate::madad::languages::picked_now(", "crate::madad::language_picked();", "language_changed(", "emit_recording_state("].map(|step| button.find(step).expect(step));
    assert!(places.is_sorted(), "{places:?}");
    // A call whose language is open again: the wait is over, and a stream that translates nothing is changed for one that does.
    let again = &engine[engine.find("fn opens_again(").unwrap()..];
    let again = &again[..again.find("\n    }\n").unwrap()];
    assert!(again.contains("self.translate(Some(recording));") && again.contains("live.translates_again(&recording).await"));
    let streams = include_str!("../../stt/mod.rs");
    assert!(streams.contains("heard.languages().is_some()") && streams.contains("self.goes_on(recording, language, Some(languages), is_plain).await"));
    // The transcript of the file goes by what our user said alone: a heard language is in its marks, and only as "not known".
    let actions = include_str!("../../actions.rs");
    assert_eq!(actions.matches("language: state.recording_language(").count(), 2);
    assert!(!actions.contains("call_language("));
}
