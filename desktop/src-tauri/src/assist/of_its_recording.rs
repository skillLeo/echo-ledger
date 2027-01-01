//! A session belongs to one recording, also while two stand beside each other: the files of the first are still being finished as
//! the next one begins. The captures, their files, the registry and the turns are the real ones; the windows and the server are
//! missing, and what goes to the relay is read where its connection would take it.

use std::time::Instant;

use tokio::sync::{mpsc, watch};

use super::live::{Armed, AtEnd, Attempt, at_end_of, due_turns, gone_meanwhile, is_left, taken_at_sign_out, taken_by_next, taken_with, undo_now, Undo, Why};
use super::protocol::ClientMessage;
use super::{Running, card, client::AssistHandle};
use crate::actions::press;
use crate::actions::press_tests::{Runs, app};
use crate::audio::types::Channel;
use crate::pending::Press;
use crate::stt::captions::Heard;
use crate::stt::shared::PRACTICE_RUN;
use crate::stt::{push_kept, seam, session_hears, session_hears_partial};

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
    session_hears_partial(state, recording, Channel::System, text);
    let words = seam::Words { text: text.into(), start_ms: 1_000, end_ms: 2_000, parts: Vec::new() };
    let heard = push_kept(&mut state.captions.lock().unwrap(), state, recording, Channel::System, &words);
    assert!(!matches!(heard, Heard::Echo { .. }), "{text}");
    session_hears(state, recording, Channel::System, &words, &heard);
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
    let files = app.quit_lets_go();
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
    assert_eq!(app.decided(files), None);
    assert!(app.state.capture.is_recording(), "and the second one records on");
}

#[test]
fn the_next_recording_ends_the_session_of_the_one_before_and_each_ends_once_by_its_name() {
    let app = app();
    let first = app.begins();
    let _relay = helps(&app, "s-1", Some(&first));
    assert!(taken_by_next(&app.state, &first).is_none(), "the start of its own recording");
    says(&app, &first, "the first client asks");
    let files = app.quit_lets_go();
    let second = app.begins();
    let ended = taken_by_next(&app.state, &second).expect("as the second one begins");
    assert_eq!((ended.id.as_str(), rows(&ended)), ("s-1", vec!["the first client asks"]), "with its last turns");
    assert!(taken_by_next(&app.state, &second).is_none(), "once");
    // The second one gets its own, and the first one's end comes after that: it ends nothing more.
    let mut relay = helps(&app, "s-2", Some(&second));
    assert_eq!(app.decided(files), None);
    assert!(taken_with(&app.state, Some(&first)).is_none(), "never the session of another one");
    assert!(taken_with(&app.state, None).is_none(), "nor when nobody knows which one was stopped");
    says(&app, &second, "the second client tells");
    assert_eq!(relay.heard().len(), 2, "it goes on");
    // A third one beside the files of the second.
    let files = app.quit_lets_go();
    let third = app.begins();
    assert_eq!(taken_with(&app.state, Some(&second)).map(|t| t.id).as_deref(), Some("s-2"), "its own end was first");
    assert!(taken_by_next(&app.state, &third).is_none());
    assert_eq!(app.decided(files), None);
}

/// Call Assistant helps beside a voice note, a call takes its place, and the computer asks its question first: the person's minutes
/// never run on for a note that is over, however long the call waits and whether it ever records.
#[test]
fn the_session_of_a_note_ends_as_a_call_takes_its_place_and_not_when_that_call_has_its_answer() {
    let app = app();
    let note = app.begins();
    let mut relay = helps(&app, "s-1", Some(&note));
    says(&app, &note, "what I want to ask them");
    assert_eq!(relay.heard().len(), 2);
    let files = app.a_call_takes_over();
    let recordings = crate::paths::recordings(&app.state.data_dir);
    std::thread::scope(|scope| {
        let call = scope.spawn(|| app.state.capture.call_nobody_answers(&recordings));
        let since = Instant::now();
        while !app.state.capture.is_opening() {
            assert!(since.elapsed().as_secs() < 20, "the call waits");
            std::thread::sleep(std::time::Duration::from_millis(2));
        }
        let ended = taken_with(&app.state, Some(&note)).expect("while the call still waits");
        assert_eq!((ended.id.as_str(), rows(&ended)), ("s-1", vec!["what I want to ask them"]), "with its last turns");
        assert_eq!(at_end_of(&ended, None), AtEnd { stop_recording: false, captions_off: false }, "and stops nothing");
        // The note's last words come late: they are its transcript's, and nobody's session's.
        says(&app, &note, "and the price");
        assert!(relay.heard().is_empty());
        app.state.capture.stop_pressed();
        assert!(call.join().unwrap().is_err());
    });
    assert!(!app.state.capture.is_recording() && app.state.assist.session_id().is_none(), "nothing began that could have ended it");
    assert_eq!(app.state.captions.lock().unwrap().segments_of(&note).len(), 2);
    assert!(taken_with(&app.state, Some(&note)).is_none(), "once");
    assert_eq!(app.decided(files), None);
    // The next call has its own.
    let call = app.begins();
    let _relay = helps(&app, "s-2", Some(&call));
    assert!(taken_with(&app.state, Some(&note)).is_none() && taken_by_next(&app.state, &call).is_none());
    // Taken at once, by its name, as soon as the note's capture stopped; its card and its end wait for nothing, and nothing waits
    // for them: the call opens its devices next.
    in_order(body(include_str!("../actions.rs"), "async fn stop_note_for_call("), &[
        "let stopping = state.capture.detach();",
        "note_save_started(&state, &stopping.info().client_ref);",
        "crate::assist::live::end_with_note(app, &stopping.info().client_ref);",
        "recording_over(app, PillAfter::Stay);",
    ]);
    in_order(body(include_str!("live.rs"), "pub fn end_with_note("), &["taken_with(&app.state::<crate::AppState>(), Some(note)) else { return };", "tauri::async_runtime::spawn(async move { end_at_once(&app, taken) });"]);
}

/// Somebody signs out, or in over the person here, while Call Assistant helps in a call.
#[test]
fn the_session_ends_with_its_sign_in_and_the_recording_goes_on() {
    let app = app();
    let call = app.begins();
    let mut relay = helps(&app, "s-1", Some(&call));
    says(&app, &call, "what we pay");
    assert_eq!(relay.heard().len(), 2);
    let now = chrono::Utc::now();
    app.state.assist.armed().push(Armed { prep_id: "p-1".into(), title: "Rent".into(), at: now, armed_at: now, until: now + chrono::Duration::minutes(10), app: None, person: Some("Zainab".into()) });
    *app.state.assist.pending() = Some(Attempt { started_recording: Some(call.clone()), captions_turned_on: true });
    let ended = taken_at_sign_out(&app.state).expect("theirs");
    assert_eq!((ended.id.as_str(), rows(&ended)), ("s-1", vec!["what we pay"]), "with its last turns");
    assert!(app.state.assist.session_id().is_none() && app.state.assist.armed().is_empty() && app.state.assist.pending().is_none(), "nothing is left for the next person");
    assert!(app.state.capture.is_recording(), "the recording goes on");
    says(&app, &call, "and the price");
    assert!(relay.heard().is_empty());
    assert_eq!(app.state.captions.lock().unwrap().segments_of(&call).len(), 2, "its transcript has both");
    assert!(taken_at_sign_out(&app.state).is_none(), "once");
    // A practice ends as well; and of a call that the person wants gone nothing more is sent.
    let _practice = helps(&app, "s-2", None);
    assert_eq!(taken_at_sign_out(&app.state).map(|taken| taken.practice), Some(true));
    let _relay = helps(&app, "s-3", Some(&call));
    says(&app, &call, "never mind");
    press(&app.state, Press::Discard, None);
    assert_eq!(rows(&taken_at_sign_out(&app.state).unwrap()), Vec::<&str>::new());

    // At every sign-out and every sign-in over another one: once the next sign-in counts, so that a start which was on its way
    // finds it too; with the key that was read before; and before the lock opens or the server hears that the key ended.
    let commands = include_str!("../commands.rs");
    in_order(body(commands, "pub async fn unpair("), &["let theirs = state.api();", "state.token_store.sign_out(", "*state.token.lock().unwrap() = None;", "crate::assist::live::sign_in_ends(&app, theirs);", "state.sign_outs_wake.notify_one();"]);
    in_order(body(commands, "async fn adopt_registration("), &["let theirs = state.api();", "state.token_store.save(&registered.token)", "*state.token.lock().unwrap() = Some(registered.token);", "return Err(e);", "crate::assist::live::sign_in_ends(app, if same_person { state.api() } else { theirs });", "end_app_lock(app);", "drop(one_at_a_time);", "crate::sign_outs::replaced(&state, ends);"]);
    // Nothing stays on the card, also where no session runs any more, and nothing that records is touched.
    let live = include_str!("live.rs");
    let ends = body(live, "fn end_with_sign_in(");
    in_order(ends, &["session_ended(app, &taken.id);", "release_stream(app, &taken.id);", "emit(app, &card::ended_message(\"closed\", None));", "crate::lifecycle::hide(app, WINDOW, \"assist\");", "let (Some(taken), Ok(api)) = (taken, api) else { return };", "tauri::async_runtime::spawn(", "state.upload_round.try_lock();", "send_turns_of(&api, &taken).await;", "api.assist_end(&taken.id)", "tokio::time::timeout(LAST_WORDS, told)"]);
    for (name, text) in [("sign_in_ends", body(live, "pub fn sign_in_ends(")), ("end_with_sign_in", ends)] {
        assert!(["stop_", "cancel", "undo(", ".api()", "hides_at_end"].iter().all(|no| !text.contains(no)), "{name}: {text}");
    }
    // A start that is on its way belongs to the sign-in it began in: it says nothing more, and what it turned on goes on.
    in_order(body(live, "async fn start_as("), &[
        "let sign_in = state.sign_in_number();\n    let signed_out = || state.sign_in_number() != sign_in;",
        "api.assist_prep(checked(id)?).await?",
        "if signed_out() {\n        return Err(offer_gone());",
        "match recording_session(app, &mut fresh).await {",
        "let call_over = |running: Option<&str>| signed_out() || gone_meanwhile(",
        "if by == By::Person && !signed_out() {\n                card_starting.show(app);",
        "if !matches!(first, Ok(Ok(_))) && (starting.cancelled() || signed_out()) {",
        "if stopped || call_over(running_now.as_deref()) {",
        "state.assist.begin(Running {",
        "if call_over(running_now.as_deref()) {\n        let taken = state.assist.take_session(&started.session_id);\n        if signed_out() {\n            end_with_sign_in(app, taken, Ok(theirs));\n            return Err(offer_gone());",
        "undo(app, &attempt.left(",
        "show_window(app);",
        "if signed_out() {\n        let taken = state.assist.take_session(&started.session_id);\n        release_stream(app, &started.session_id);\n        end_with_sign_in(app, taken, Ok(theirs));\n        return Err(offer_gone());",
        "Ok(started)",
    ]);
}

/// The moment itself: Call Assistant has just begun the recording of a call, its person signs out, and then the start fails, is
/// stopped or finds its call gone. The recording and the sign-ins are the real ones.
#[test]
fn signed_out_while_call_assistant_starts_the_recording_of_a_call_that_recording_goes_on() {
    for why in [Why::Declined, Why::Failed, Why::Gone] {
        let app = app();
        let call = app.begins();
        // What this start turned on: the recording with its captions, or captions beside a recording that ran already.
        let starts = [Attempt { started_recording: Some(call.clone()), captions_turned_on: true }, Attempt { started_recording: None, captions_turned_on: true }];
        let undone = || starts.each_ref().map(|attempt| undo_now(&app.state, attempt, why));
        assert_eq!(undone(), [Undo::Discard, Undo::CaptionsOff], "{why:?}: its person is here, as ever");
        let sound = crate::paths::recordings(&app.state.data_dir).join(&call);
        for who in ["signed out", "somebody else signed in"] {
            let _guard = app.state.queue_lock.lock().unwrap();
            app.state.end_sign_in(None);
            *app.state.token.lock().unwrap() = (who != "signed out").then(|| "SARA-TOKEN".into());
            assert_eq!(undone(), [Undo::Nothing, Undo::Nothing], "{why:?}, {who}");
            assert!(app.state.capture.is_recording() && sound.is_dir(), "{why:?}, {who}: it records on");
        }
        // Its files are finished and it waits for its choice, like every other.
        let files = app.quit_lets_go();
        assert_eq!(undone(), [Undo::Nothing, Undo::Nothing], "{why:?}: also while only a quit finishes its files");
        assert_eq!(app.decided(files), None);
        assert!(sound.is_dir(), "{why:?}");
    }
}

/// Call Assistant began the recording of a call, and its start fails or is stopped after somebody signed out.
#[test]
fn a_start_that_is_undone_never_deletes_the_recording_of_somebody_who_signed_out_since() {
    let app = app();
    let call = app.begins();
    assert!(!is_left(&app.state, &call), "the sign-in it began in is here");
    app.state.end_sign_in(None);
    assert!(is_left(&app.state, &call), "signed out");
    let next = app.state.recording_sign_ins.of("nobody knows");
    assert!(next.is_none() && !is_left(&app.state, "nobody knows"), "one that is decided about is gone anyway");
    // Asked first, whoever undoes a start and why: every way goes through it.
    let live = include_str!("live.rs").split("\n#[cfg(test)]\nmod ").next().unwrap();
    in_order(body(live, "async fn undo("), &["match undo_now(&state, attempt, why) {", "Undo::Discard => {", "crate::actions::cancel_recording(app, started).await"]);
    assert_eq!(live.matches("cancel_recording(").count(), 1, "nothing else of Live Assist discards a recording");
}

#[test]
fn a_session_left_over_from_a_recording_that_is_over_ends_with_a_stop_that_finds_nothing() {
    let app = app();
    let first = app.begins();
    let _relay = helps(&app, "s-1", Some(&first));
    assert!(taken_with(&app.state, None).is_none(), "it records");
    let files = app.quit_lets_go();
    assert_eq!(app.decided(files), None);
    assert_eq!(taken_with(&app.state, None).map(|t| t.id).as_deref(), Some("s-1"));
}

#[test]
fn of_a_call_that_the_person_wants_gone_nothing_more_is_sent_whenever_that_was_pressed() {
    for (pressed, gone) in [(Press::Stop, false), (Press::Delete, true), (Press::Discard, true)] {
        // Pressed while it records, or after its stop while its files are being finished; and ended by the next recording, or by
        // its own end, which comes after it was decided what becomes of it.
        for (late, by_next) in [(false, true), (true, true), (false, false), (true, false)] {
            let what = format!("{pressed:?}, late {late}, by the next one {by_next}");
            let app = app();
            let first = app.begins();
            let mut relay = helps(&app, "s-1", Some(&first));
            says(&app, &first, "the first client asks");
            assert_eq!(relay.heard().len(), 2);
            if !late {
                press(&app.state, pressed, None);
            }
            let files = app.quit_lets_go();
            if late {
                press(&app.state, pressed, None);
            }
            // Its last words come, and the look of every second finds that its turns are due, until the session ends.
            says(&app, &first, "and thanks");
            assert_eq!(relay.heard().is_empty(), gone, "{what}");
            let due = due_turns(&app.state, false, Instant::now() + super::card::BATCH_EVERY);
            assert_eq!(due.map_or(0, |(_, rows)| rows.len()), if gone { 0 } else { 2 }, "{what}");
            says(&app, &first, "goodbye");
            let ended = if by_next {
                let second = app.begins();
                let ended = taken_by_next(&app.state, &second);
                app.decided(files);
                ended
            } else {
                app.decided(files);
                taken_with(&app.state, Some(&first))
            };
            assert_eq!(ended.expect(&what).rows.is_empty(), gone, "{what}");
        }
    }
}

#[test]
fn an_open_question_of_a_call_that_the_person_wants_gone_is_not_sent_again_by_the_early_start() {
    for (pressed, again) in [(Press::Stop, 1), (Press::Delete, 0), (Press::Discard, 0)] {
        let app = app();
        let call = app.begins();
        let mut relay = helps(&app, "s-1", Some(&call));
        let start = Instant::now();
        // They speak for a second, and the question stands in progress; then they are quiet.
        for ms in (0..2_000).step_by(50) {
            if ms == 950 {
                session_hears_partial(&app.state, &call, Channel::System, "so what is your notice period");
                assert_eq!(relay.heard().len(), 1);
                press(&app.state, pressed, None);
            }
            let theirs = if ms < 1_000 { 0.2 } else { 0.0 };
            super::look_at_speech(&app.state, start + std::time::Duration::from_millis(ms), ms, Some(0.0), Some(theirs), true);
        }
        assert_eq!(relay.heard().len(), again, "{pressed:?}");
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
    let files = app.quit_lets_go();
    let second = app.begins();
    let ended = taken_by_next(&app.state, &second).unwrap();
    assert!(!ended.captions_were_on, "they were off before it turned them on for the first one");
    let nothing = AtEnd { stop_recording: false, captions_off: false };
    assert_eq!(at_end_of(&ended, Some(&second)), nothing);
    assert_eq!(at_end_of(&ended, Some(&first)), AtEnd { stop_recording: false, captions_off: true }, "as ever while its own runs");
    assert_eq!(app.decided(files), None);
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
    let files = app.quit_lets_go();
    assert!(gone_meanwhile(Some(&beside), running().as_deref()), "it ended");
    app.begins();
    assert!(gone_meanwhile(Some(&beside), running().as_deref()), "and another one records");
    assert!(!attempt.left(Some(&beside), running().as_deref()).captions_turned_on, "whose captions are its own");
    assert_eq!(app.decided(files), None);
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
    // The look of every 50 ms, and every sending of the turns while a session runs, ask first whether the call is still wanted.
    in_order(body(include_str!("mod.rs"), "pub fn spawn_speech("), &["look_at_speech(&state, now, wall, mic, system, headphones.0)"]);
    assert!(!body(include_str!("mod.rs"), "pub fn spawn_speech(").contains(".tick_speech("));
    in_order(body(live, "async fn flush_turns("), &["due_turns(&state, force, Instant::now()) else { return };", "assist_turns(&id, &rows).await"]);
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
