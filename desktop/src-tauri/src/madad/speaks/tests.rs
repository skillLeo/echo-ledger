//! Which lines change a call and which don't, with an app that only writes down what is kept. The rules themselves are
//! `madad-ear`'s (tests/speaks.rs there), the sound and the lines of a whole call are in `tests/madad_languages.rs`.

use std::time::Duration;

use futures_util::future::BoxFuture;
use serde_json::json;

use super::*;
use crate::madad::languages::{Around, By, Pair, Since};

/// An app that records one call in English that our user reads in English too.
struct App {
    recording: &'static str,
    now: Mutex<Asked>,
    /// Every new ear that was asked for, and since when they were heard.
    asked: Mutex<Vec<String>>,
    /// So many of the next ears are refused.
    refuses: Mutex<u8>,
    /// What our user was heard to speak, each time it was told.
    ours: Mutex<Vec<String>>,
}

impl App {
    fn records(recording: &'static str, speaks: Option<&str>, is_picked: bool) -> Arc<Self> {
        let now = Asked { pair: Pair { reads: "en".into(), speaks: speaks.map(str::to_string) }, is_picked, heard_of_us: None };
        Arc::new(Self { recording, now: Mutex::new(now), asked: Mutex::default(), refuses: Mutex::default(), ours: Mutex::default() })
    }

    /// Once nothing has been asked for a while.
    async fn asked(&self) -> Vec<String> {
        tokio::time::sleep(Duration::from_millis(60)).await;
        self.asked.lock().unwrap().clone()
    }
}

struct Of(Arc<App>);

impl Around for Of {
    fn pair(&self, recording: &str) -> Option<Pair> {
        (recording == self.0.recording).then(|| self.0.now.lock().unwrap().pair.clone())
    }

    fn is_picked(&self, _: &str) -> bool {
        self.0.now.lock().unwrap().is_picked
    }

    fn hears(&self, _: String, pair: Pair, by: By) -> BoxFuture<'_, Result<Since, String>> {
        self.0.asked.lock().unwrap().push(format!("{} read, {} spoken, {by:?}", pair.reads, pair.speaks.unwrap_or_default()));
        let mut refuses = self.0.refuses.lock().unwrap();
        let is_refused = *refuses > 0;
        *refuses = refuses.saturating_sub(1);
        Box::pin(async move { if is_refused { Err("made up".to_string()) } else { Ok(Since::default()) } })
    }

    fn keeps(&self, _: &str, pair: &Pair, by: By, _: Option<u64>) {
        let mut now = self.0.now.lock().unwrap();
        let heard_of_us = now.heard_of_us.take().filter(|_| pair.ours().is_none());
        *now = Asked { pair: pair.clone(), is_picked: by == By::Person, heard_of_us };
    }

    fn heard_of_us(&self, _: &str) -> Option<String> {
        self.0.now.lock().unwrap().heard_of_us.clone()
    }

    fn picks_again(&self, _: &str, pair: &Pair) {
        assert!(pair.ours().is_some(), "only that says what he speaks");
        self.0.now.lock().unwrap().heard_of_us = None;
    }

    fn hears_us(&self, recording: &str, language: &str) {
        assert_eq!(recording, self.0.recording);
        self.0.ours.lock().unwrap().push(language.to_string());
        self.0.now.lock().unwrap().heard_of_us = Some(language.to_string());
    }
}

fn watch(app: &Arc<App>) -> Arc<Watch> {
    Watch::new(Changes::new(Arc::new(Of(app.clone()))))
}

/// `side` said a sentence in `lang`, `conf` sure of it, that began `at` seconds into the recording.
fn told(recording: &str, side: Side, lang: &str, conf: f64, at: u64) -> Told {
    let line = json!({"side": side, "ear_line": at, "start_ms": at * 1000, "end_ms": at * 1000 + 900, "text": "one two three", "conf": conf, "lang": lang});
    Told { recording: recording.into(), input: Input::End(serde_json::from_value(line).expect("a line")) }
}

async fn says(watch: &Arc<Watch>, side: Side, lang: &str, at: impl IntoIterator<Item = u64>) {
    for at in at {
        watch.hears(&told("c_1", side, lang, 0.9, at));
        // The change they are heard in goes its own way: it is through before the next sentence.
        tokio::time::sleep(Duration::from_millis(20)).await;
    }
}

#[tokio::test]
async fn a_call_goes_on_in_the_language_they_speak_since_their_first_line_in_it() {
    let app = App::records("c_1", Some("en"), false);
    let watch = watch(&app);
    says(&watch, Side::Them, "en", 1..3).await;
    says(&watch, Side::Them, "ar", 10..12).await;
    assert!(app.asked().await.is_empty(), "two lines may be an accident");
    says(&watch, Side::Them, "ar", 12..20).await;
    assert_eq!(app.asked().await, ["en read, ar spoken, Heard { from_ms: 10000 }"], "once");
    // And back.
    says(&watch, Side::Them, "ur", 20..23).await;
    assert_eq!(app.asked().await[1..], ["en read, ur spoken, Heard { from_ms: 20000 }"]);
}

#[tokio::test]
async fn our_own_language_changes_nothing_and_a_new_call_begins_from_nothing() {
    let app = App::records("c_1", None, false);
    let first = watch(&app);
    says(&first, Side::Me, "ar", 1..9).await;
    assert!(app.asked().await.is_empty(), "the engine hears our user in any language");
    // Two lines of one call and one of the next are no three in a row.
    says(&first, Side::Them, "ar", 10..12).await;
    let next = App::records("c_2", None, false);
    let next_watch = Arc::new(Watch { changes: watch(&next).changes.clone(), known: Mutex::new(std::mem::take(&mut *first.known())) });
    next_watch.hears(&told("c_2", Side::Them, "ar", 0.9, 1));
    // Nor is a line of the call before, which nobody records any more.
    says(&next_watch, Side::Them, "ar", 12..20).await;
    assert!(next.asked().await.is_empty());
    for at in 2..4 {
        next_watch.hears(&told("c_2", Side::Them, "ar", 0.9, at));
    }
    assert_eq!(next.asked().await, ["en read, ar spoken, Heard { from_ms: 1000 }"]);
}

/// Nobody says what our user speaks when the call is in another language than he reads. It is heard, by the same count of lines,
/// and told once: for the server alone, and no ear is asked for because of it.
#[tokio::test]
async fn our_own_language_is_told_once_it_is_heard_and_opens_no_ear() {
    let app = App::records("c_1", Some("en"), false);
    app.now.lock().unwrap().pair.reads = "ur".into();
    let ours = || app.ours.lock().unwrap().clone();
    let watch = watch(&app);
    says(&watch, Side::Me, "en", 1..5).await;
    assert!(ours().is_empty(), "many begin in English");
    says(&watch, Side::Me, "en", 5..9).await;
    assert_eq!(ours(), ["en"], "once");
    says(&watch, Side::Me, "ur", 10..12).await;
    assert_eq!(ours(), ["en"], "two lines may be an accident");
    says(&watch, Side::Me, "ur", 12..14).await;
    assert_eq!(ours(), ["en", "ur"], "he goes on in his own language");
    says(&watch, Side::Me, "en", 14..24).await;
    assert_eq!(ours(), ["en", "ur"], "English among Urdu is no change");
    assert!(app.asked().await.is_empty(), "his ear hears any language already");

    // A line of a call that nobody records any more says nothing about this one.
    for at in 30..34 {
        watch.hears(&told("c_0", Side::Me, "ar", 0.9, at));
    }
    assert_eq!(ours(), ["en", "ur"]);
}

/// He reads what the call is in, so he is thought to speak it too. He does not.
#[tokio::test]
async fn our_own_language_is_told_too_when_he_was_thought_to_speak_that_of_the_call() {
    let app = App::records("c_1", Some("en"), false);
    let watch = watch(&app);
    says(&watch, Side::Me, "en", 1..9).await;
    assert!(app.ours.lock().unwrap().is_empty(), "as it was thought");
    says(&watch, Side::Me, "ur", 9..12).await;
    assert_eq!(*app.ours.lock().unwrap(), ["ur"]);
    assert!(app.asked().await.is_empty());
}

/// He says three lines in Urdu to somebody beside him, and then that he speaks English: with a press on the language the call is in
/// already. What he says from then on is counted against that one again, so Urdu is told once more.
#[tokio::test]
async fn a_language_he_picks_again_counts_more_than_what_was_heard_of_him() {
    let app = App::records("c_1", Some("en"), false);
    let watch = watch(&app);
    let ours = || app.ours.lock().unwrap().clone();
    let heard = || app.now.lock().unwrap().heard_of_us.clone();
    says(&watch, Side::Me, "ur", 1..4).await;
    assert_eq!((ours(), heard().as_deref()), (vec!["ur".to_string()], Some("ur")));
    let now = app.now.lock().unwrap().pair.clone();
    watch.changes.change("c_1", now, By::Person).await.expect("the call runs");
    assert_eq!(heard(), None);
    says(&watch, Side::Me, "en", 4..14).await;
    assert_eq!((ours().len(), heard()), (1, None), "as he said");
    says(&watch, Side::Me, "ur", 14..17).await;
    assert_eq!((ours(), heard().as_deref()), (vec!["ur".to_string(), "ur".to_string()], Some("ur")), "he does speak it");
    assert!(app.asked().await.is_empty(), "no ear is asked for because of all this");
}

/// He reads Urdu and begins in English. Then they are heard to speak Urdu, so the call is in the language he reads: he is thought to
/// speak it too, and only another language than that one is told.
#[tokio::test]
async fn a_call_that_turns_to_the_language_he_reads_forgets_what_was_heard_of_him() {
    let app = App::records("c_1", None, false);
    app.now.lock().unwrap().pair.reads = "ur".into();
    let watch = watch(&app);
    let heard = || app.now.lock().unwrap().heard_of_us.clone();
    says(&watch, Side::Me, "en", 1..6).await;
    assert_eq!(heard().as_deref(), Some("en"));
    says(&watch, Side::Them, "ur", 6..9).await;
    assert_eq!(app.asked().await, ["ur read, ur spoken, Heard { from_ms: 6000 }"]);
    assert_eq!(heard(), None);
    says(&watch, Side::Me, "ur", 9..14).await;
    assert_eq!(heard(), None, "as it is thought");
    says(&watch, Side::Me, "ar", 14..17).await;
    assert_eq!(heard().as_deref(), Some("ar"));
}

/// What is heard of him takes nothing from a change of theirs that is on its way.
#[tokio::test]
async fn what_is_heard_of_us_leaves_the_count_of_their_lines_alone() {
    let app = App::records("c_1", Some("en"), false);
    let watch = watch(&app);
    says(&watch, Side::Them, "ar", 1..3).await;
    says(&watch, Side::Me, "ur", 3..6).await;
    assert_eq!(app.now.lock().unwrap().heard_of_us.as_deref(), Some("ur"));
    says(&watch, Side::Them, "ar", 6..7).await;
    assert_eq!(app.asked().await, ["en read, ar spoken, Heard { from_ms: 1000 }"]);
}

#[tokio::test]
async fn an_ear_that_is_not_opened_is_asked_for_again_after_the_next_lines() {
    let app = App::records("c_1", Some("en"), false);
    *app.refuses.lock().unwrap() = 1;
    let watch = watch(&app);
    says(&watch, Side::Them, "ar", 1..4).await;
    assert_eq!(app.asked().await.len(), 1);
    assert_eq!(app.now.lock().unwrap().pair.speaks.as_deref(), Some("en"), "the ear before goes on in its language");
    says(&watch, Side::Them, "ar", 4..6).await;
    assert_eq!(app.asked().await.len(), 1, "not with every line");
    says(&watch, Side::Them, "ar", 6..7).await;
    assert_eq!(app.asked().await[1..], ["en read, ar spoken, Heard { from_ms: 4000 }"]);
    assert_eq!(app.now.lock().unwrap().pair.speaks.as_deref(), Some("ar"));
}

/// Six changes a call are for those that were done. An ear that is refused was none of them.
#[tokio::test]
async fn refused_ears_do_not_use_up_the_changes_of_a_call() {
    let app = App::records("c_1", Some("en"), false);
    *app.refuses.lock().unwrap() = 7;
    let watch = watch(&app);
    says(&watch, Side::Them, "ar", 1..100).await;
    assert_eq!(app.asked().await.len(), 8, "seven that were refused, and the one that was opened");
    assert_eq!(app.now.lock().unwrap().pair.speaks.as_deref(), Some("ar"));
}

#[tokio::test]
async fn a_refusal_of_the_call_before_counts_for_nothing_in_the_next_one() {
    let app = App::records("c_1", Some("en"), false);
    let watch = watch(&app);
    says(&watch, Side::Them, "ar", 1..3).await;
    watch.known().failed(&"c_0".into(), Side::Them);
    says(&watch, Side::Them, "ar", 3..4).await;
    assert_eq!(app.asked().await, ["en read, ar spoken, Heard { from_ms: 1000 }"], "the count went on");
}

/// The engine is as sure of itself in the wrong language as in the right one (measured on 26 December).
#[tokio::test]
async fn a_call_set_to_the_wrong_language_gets_the_right_one_though_the_engine_is_sure() {
    let app = App::records("c_1", Some("ar"), true);
    let watch = watch(&app);
    says(&watch, Side::Them, "ur", 1..4).await;
    says(&watch, Side::Them, "ur", 4..7).await;
    assert_eq!(app.asked().await, ["en read, ar spoken, Heard { from_ms: 3000 }", "en read, ur spoken, Heard { from_ms: 4000 }"]);
}

#[tokio::test]
async fn a_picked_language_stays_and_is_only_kept_to_less_strictly_when_it_is_heard_badly() {
    let app = App::records("c_1", Some("en"), true);
    let watch = watch(&app);
    // An ear that keeps to one language names no other one.
    says(&watch, Side::Them, "en", 1..9).await;
    assert!(app.asked().await.is_empty());
    for at in 10..13 {
        watch.hears(&told("c_1", Side::Them, "en", 0.2, at));
    }
    assert_eq!(app.asked().await, ["en read, en spoken, Heard { from_ms: 12000 }"]);
    assert_eq!(*app.now.lock().unwrap(), Asked { pair: Pair { reads: "en".into(), speaks: Some("en".into()) }, is_picked: false, heard_of_us: None });
    // Now it names the language it hears.
    says(&watch, Side::Them, "ar", 13..16).await;
    assert_eq!(app.asked().await[1..], ["en read, ar spoken, Heard { from_ms: 13000 }"]);
}
