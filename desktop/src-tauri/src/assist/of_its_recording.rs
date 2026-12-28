//! A session belongs to one recording, also while two stand beside each other: the files of the first are still being finished as
//! the next one begins. The captures, their files, the registry and the turns are the real ones; the windows and the server are
//! missing, and what goes to the relay is read where its connection would take it.

use std::time::Instant;

use tokio::sync::{mpsc, watch};

use super::live::{AtEnd, Attempt, at_end_of, gone_meanwhile, taken_by_next, taken_with};
use super::protocol::ClientMessage;
use super::{Running, card, client::AssistHandle};
use crate::after_call::CallChoice;
use crate::audio::types::Channel;
use crate::stt::captions::Heard;
use crate::stt::shared::PRACTICE_RUN;
use crate::stt::{push_kept, seam, session_hears};

/// The app's state on a folder of its own, with the real captures.
struct Runs {
    _dir: tempfile::TempDir,
    state: crate::AppState,
}

fn app() -> Runs {
    let dir = tempfile::tempdir().unwrap();
    let state = crate::AppState::load(dir.path().to_path_buf(), None);
    Runs { _dir: dir, state }
}

impl Runs {
    /// A recording as its start leaves it.
    fn begins(&self) -> String {
        let recording = self.state.capture.start_tone(&crate::paths::recordings(&self.state.data_dir)).unwrap().client_ref;
        self.state.session_link.lock().unwrap().start(&recording);
        recording
    }

    /// Stop lets go of the microphone; its files are still to be finished (`end_capture_with`, `stop_note_for_call`).
    fn lets_go(&self) -> crate::audio::Stopping {
        self.state.session_link.lock().unwrap().begin_stop();
        self.state.capture.detach().unwrap()
    }

    /// The files are finished and kept, as `decide_finished` ends.
    fn decided(&self, files: crate::audio::Stopping) {
        let finished = files.finish().unwrap();
        assert!(finished.output.dir.exists(), "the recording is whole");
        self.state.session_link.lock().unwrap().end_stop(&finished.info.client_ref);
    }
}

/// What the relay's connection of one session would take.
struct Relay {
    sent: mpsc::UnboundedReceiver<ClientMessage>,
    _stop: watch::Receiver<bool>,
}

impl Relay {
    fn heard(&mut self) -> Vec<String> {
        let mut words = Vec::new();
        while let Ok(message) = self.sent.try_recv() {
            let frame: serde_json::Value = serde_json::from_str(&message.frame(1)).unwrap();
            words.push(frame["text"].as_str().unwrap_or_default().to_string());
        }
        words
    }
}

/// Call Assistant runs as `id` for `recording`; none: a practice.
fn helps(app: &Runs, id: &str, recording: Option<&str>) -> Relay {
    let (outgoing, sent) = mpsc::unbounded_channel();
    let (stop, stopped) = watch::channel(false);
    app.state.assist.begin(Running {
        id: id.into(),
        handle: AssistHandle::from_parts(outgoing, stop),
        turns: Default::default(),
        card: card::Card::new(None, None),
        batch: card::TurnBatch::new(Instant::now()),
        budget: card::Budget { left_at_start: None, total: None, started: Instant::now() },
        controls: false,
        ready: true,
        help_queued: false,
        rewrites: None,
        plan_without_deeper: false,
        card_v2: false,
        marked: false,
        recording: recording.map(str::to_owned),
        started_recording: None,
        captions_were_on: false,
        practice: recording.is_none(),
        practice_begun: false,
        practice_asked: None,
        practice_kinds: false,
        practice_limit: None,
        practice_count: 0,
        started: Instant::now(),
        settings: Default::default(),
        prepared: None,
        watch: Default::default(),
        phone: super::Phone::default(),
    });
    Relay { sent, _stop: stopped }
}

/// The other side says `text` in `recording`: in progress, then finished, as its captions bring it (`stt::on_caption`).
fn says(app: &Runs, recording: &str, text: &str) {
    let state = &app.state;
    state.assist.heard_partial(recording, Channel::System, text);
    let words = seam::Words { text: text.into(), start_ms: 1_000, end_ms: 2_000 };
    let heard = push_kept(&mut state.captions.lock().unwrap(), state, recording, Channel::System, &words);
    assert!(!matches!(heard, Heard::Echo { .. }), "{text}");
    session_hears(&state.assist, recording, Channel::System, &words, &heard);
}

fn on_the_card(app: &Runs) -> String {
    let card = app.state.assist.with_current(|r| r.card.snapshot(chrono::Utc::now()));
    serde_json::to_string(&card).unwrap()
}

fn rows(taken: &super::Taken) -> Vec<&str> {
    taken.rows.iter().map(|row| row.text.as_str()).collect()
}

#[test]
fn the_words_of_a_call_that_begins_beside_never_reach_the_session_of_the_one_before() {
    let app = app();
    let first = app.begins();
    let mut relay = helps(&app, "s-1", Some(&first));
    says(&app, &first, "the first client asks");
    let files = app.lets_go();
    // Its files are still being finished, and the next one records.
    let second = app.begins();
    says(&app, &second, "the second client tells");
    assert_eq!(relay.heard(), ["the first client asks"; 2], "in progress and finished, and nothing of the second one");
    // Its own last words come late: they are its own.
    says(&app, &first, "and thanks");
    assert_eq!(relay.heard(), ["and thanks"; 2]);
    assert!(!on_the_card(&app).contains("second client") && on_the_card(&app).contains("and thanks"));
    assert_eq!(rows(&taken_with(&app.state, Some(&first)).unwrap()), ["the first client asks", "and thanks"], "what the server keeps");
    // The transcripts have it all, each its own.
    let kept = |recording: &str| app.state.captions.lock().unwrap().segments_of(recording).len();
    assert_eq!((kept(&first), kept(&second)), (2, 1));
    app.decided(files);
    assert!(app.state.capture.is_recording(), "and the second one records on");
}

#[test]
fn the_next_recording_ends_the_session_of_the_one_before_and_each_ends_once_by_its_name() {
    let app = app();
    let first = app.begins();
    let _relay = helps(&app, "s-1", Some(&first));
    assert!(taken_by_next(&app.state, &first).is_none(), "the start of its own recording");
    says(&app, &first, "the first client asks");
    let files = app.lets_go();
    let second = app.begins();
    let ended = taken_by_next(&app.state, &second).expect("as the second one begins");
    assert_eq!((ended.id.as_str(), rows(&ended)), ("s-1", vec!["the first client asks"]), "with its last turns");
    assert!(taken_by_next(&app.state, &second).is_none(), "once");
    // The second one gets its own, and the first one's end comes after that: it ends nothing more.
    let mut relay = helps(&app, "s-2", Some(&second));
    app.decided(files);
    assert!(taken_with(&app.state, Some(&first)).is_none(), "never the session of another one");
    assert!(taken_with(&app.state, None).is_none(), "nor when nobody knows which one was stopped");
    says(&app, &second, "the second client tells");
    assert_eq!(relay.heard().len(), 2, "it goes on");
    // A third one beside the files of the second.
    let files = app.lets_go();
    let third = app.begins();
    assert_eq!(taken_with(&app.state, Some(&second)).map(|t| t.id).as_deref(), Some("s-2"), "its own end was first");
    assert!(taken_by_next(&app.state, &third).is_none());
    app.decided(files);
}

#[test]
fn a_call_that_takes_over_from_a_voice_note_is_not_heard_by_the_session_of_the_note() {
    let app = app();
    let note = app.begins();
    let mut relay = helps(&app, "s-1", Some(&note));
    says(&app, &note, "a note to myself");
    // `stop_note_for_call`: the note is stopped and kept, and nothing of that ends the session.
    let files = app.lets_go();
    app.decided(files);
    let call = app.begins();
    says(&app, &call, "the client tells");
    assert_eq!(relay.heard(), ["a note to myself"; 2], "not even before the start of the call has ended it");
    let ended = taken_by_next(&app.state, &call).expect("the start of the call ends it");
    assert_eq!(rows(&ended), ["a note to myself"]);
    says(&app, &call, "and goes on");
    assert!(app.state.assist.session_id().is_none() && relay.heard().is_empty());
}

#[test]
fn a_session_left_over_from_a_recording_that_is_over_ends_with_a_stop_that_finds_nothing() {
    let app = app();
    let first = app.begins();
    let _relay = helps(&app, "s-1", Some(&first));
    assert!(taken_with(&app.state, None).is_none(), "it records");
    let files = app.lets_go();
    app.decided(files);
    assert_eq!(taken_with(&app.state, None).map(|t| t.id).as_deref(), Some("s-1"));
}

#[test]
fn of_a_call_that_is_being_deleted_as_the_next_one_begins_nothing_more_is_sent() {
    for deleted in [false, true] {
        let app = app();
        let first = app.begins();
        let _relay = helps(&app, "s-1", Some(&first));
        says(&app, &first, "the first client asks");
        // Stop and delete keeps its choice until its files are finished.
        let choice = if deleted { CallChoice::Delete } else { CallChoice::Audio };
        *app.state.call_choice.lock().unwrap() = Some((first.clone(), choice));
        let files = app.lets_go();
        let second = app.begins();
        let ended = taken_by_next(&app.state, &second).unwrap();
        assert_eq!(ended.rows.is_empty(), deleted);
        app.decided(files);
    }
}

#[test]
fn a_practice_hears_its_own_microphone_alone_and_no_call_hears_a_practice() {
    let app = app();
    let mut relay = helps(&app, "s-practice", None);
    let mic = |text: &str| app.state.assist.heard_final(PRACTICE_RUN, Channel::Mic, text, 0, 900);
    assert!(mic("I build payment systems").card.is_some());
    assert_eq!(relay.heard().len(), 1);
    let call = app.begins();
    says(&app, &call, "the client asks");
    assert!(relay.heard().is_empty(), "a call is not its practice");
    // Its end is another one's work (`end_practice`), at the same start.
    assert!(taken_by_next(&app.state, &call).is_none() && taken_with(&app.state, Some(&call)).is_none());
    assert_eq!(app.state.assist.take_practice().map(|t| t.id).as_deref(), Some("s-practice"));
    let mut relay = helps(&app, "s-call", Some(&call));
    assert!(mic("the last words of the practice").card.is_none());
    assert!(relay.heard().is_empty());
}

#[test]
fn the_end_of_a_session_leaves_the_captions_of_the_recording_that_began_since_alone() {
    let app = app();
    let first = app.begins();
    let _relay = helps(&app, "s-1", Some(&first));
    let files = app.lets_go();
    let second = app.begins();
    let ended = taken_by_next(&app.state, &second).unwrap();
    assert!(!ended.captions_were_on, "they were off before Call Assistant turned them on for the first one");
    let nothing = AtEnd { stop_recording: false, captions_off: false };
    assert_eq!(at_end_of(&ended, Some(&second)), nothing);
    assert_eq!(at_end_of(&ended, Some(&first)), AtEnd { stop_recording: false, captions_off: true }, "as ever while its own runs");
    app.decided(files);
}

#[test]
fn a_start_whose_recording_ended_meanwhile_starts_nothing_and_touches_no_other_one() {
    let app = app();
    let beside = app.begins();
    let running = || app.state.capture.info().map(|info| info.client_ref);
    // It turned the captions on for that one, and the server takes its time.
    let attempt = Attempt { started_recording: None, captions_turned_on: true };
    assert!(!gone_meanwhile(Some(&beside), running().as_deref()));
    assert_eq!(attempt.left(Some(&beside), running().as_deref()), attempt);
    let files = app.lets_go();
    assert!(gone_meanwhile(Some(&beside), running().as_deref()), "it ended");
    app.begins();
    assert!(gone_meanwhile(Some(&beside), running().as_deref()), "and another one records");
    assert!(!attempt.left(Some(&beside), running().as_deref()).captions_turned_on, "whose captions are its own");
    app.decided(files);
    // A recording that this start began is still discarded or stopped by its name.
    let own = Attempt { started_recording: Some(beside.clone()), captions_turned_on: true };
    assert_eq!(own.left(Some(&beside), running().as_deref()).started_recording, Some(beside));
    // Asked at every wait, once the server answered, and once more as the session stands: its recording's end found none.
    let start = body(include_str!("live.rs"), "async fn start_as(");
    in_order(start, &[
        "Ok((recording, id)) => (Some(recording), Some(id)),",
        "gone_meanwhile(client_ref.as_deref(), running) || gone_meanwhile(beside.as_deref(), running);",
        "if call_over_ref(running_now.as_deref()) { Waited::CallGone }",
        "let attempt = attempt.left(beside.as_deref(), running_now.as_deref());",
        "if stopped || call_over(running_now.as_deref()) {",
        "return Err(if stopped { start_stopped() } else { offer_gone() });",
        "state.assist.begin(Running {",
        "recording: beside.clone(),",
        "if call_over(running_now.as_deref()) {",
        "end_at_once(app, taken);",
        "return Err(offer_gone());",
        "state.stream.want(app, ",
    ]);
    in_order(body(include_str!("live.rs"), "async fn recording_session("), &["let info = state.capture.info()", "ensure_server_session(app, &info).await?;", "Ok((info.client_ref, session))"]);
}

#[test]
fn every_start_of_a_recording_ends_the_session_before_and_its_late_end_leaves_the_card_of_the_next_one() {
    let live = include_str!("live.rs");
    // Both starts go through it, a call that takes over from a voice note too, and before anybody can start the next session.
    in_order(body(live, "pub fn on_recording_started("), &["taken_by_next(&app.state::<crate::AppState>(), &info.client_ref)", "end_at_once(app, taken);", ".armed().is_empty()"]);
    let actions = include_str!("../actions.rs");
    for start in ["pub async fn start_call_recording_with(", "fn start_microphone_or_sound("] {
        in_order(body(actions, start), &["bind_recording(&state, &info.client_ref);", "on_recording_started(app, &info);"]);
    }
    in_order(body(actions, "pub async fn start_call_recording_with("), &["on_recording_started(app, &info);", "help_on_every_call(app, auto,"]);
    assert!(body(actions, "fn on_recording_started(").contains("crate::assist::live::on_recording_started(app, info);"));
    // The card, the stream and the names go at once; what needs the server comes after, and touches nothing on the screen.
    let at_once = body(live, "fn end_at_once(");
    in_order(at_once, &["session_ended(app, &taken.id);", "release_stream(app, &taken.id);", "close_card(app, screen_answers);", "tauri::async_runtime::spawn(", "send_last_turns(&app, &taken).await;", "end_on_server(end, END_AGAIN_AFTER).await;"]);
    let later = &at_once[at_once.find("tauri::async_runtime::spawn(").unwrap()..];
    assert!(!later.contains("emit(") && !later.contains("hide(") && !later.contains("stop_"), "{later}");
    // An end that waited for the server finds the card of another session.
    in_order(body(live, "async fn finish_end("), &["assist_end(&taken.id).await", "if state.assist.session_id().is_none() {\n        close_card(app, screen_answers);", "at_end_of(&taken, running.as_deref())"]);
}

fn body<'a>(code: &'a str, start: &str) -> &'a str {
    let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
    &from[..from.find("\n}\n").unwrap()]
}

fn in_order(text: &str, steps: &[&str]) {
    let mut from = 0;
    for step in steps {
        from += text[from..].find(step).unwrap_or_else(|| panic!("{step}: {text}")) + step.len();
    }
}
