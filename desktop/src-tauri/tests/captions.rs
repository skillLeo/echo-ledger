//! Caption buffer (rolling window, live-transcript segments) and the event fan-out to webviews, including the JSON
//! the React views receive.

use std::sync::{Arc, Mutex};

use serde_json::{Value, json};
use tauri::ipc::{Channel as IpcChannel, InvokeResponseBody};

use desktop_lib::audio::types::Channel;
use desktop_lib::stt::captions::{CaptionBuffer, CaptionEvent, CaptionHub, FinalTurn};

fn turn(wall_ms: u64, channel: Channel, text: &str, start_ms: u64, end_ms: u64) -> FinalTurn {
    FinalTurn {
        wall_ms,
        channel,
        text: text.into(),
        start_ms,
        end_ms,
    }
}

fn json_of(event: &CaptionEvent) -> Value {
    serde_json::to_value(event).unwrap()
}

/// A subscriber whose received events are recorded as JSON, like the webview would see them.
fn recording_channel() -> (IpcChannel<CaptionEvent>, Arc<Mutex<Vec<Value>>>) {
    let log = Arc::new(Mutex::new(Vec::new()));
    let sink = log.clone();
    let channel = IpcChannel::new(move |body| {
        match body {
            InvokeResponseBody::Json(text) => sink
                .lock()
                .unwrap()
                .push(serde_json::from_str(&text).unwrap()),
            InvokeResponseBody::Raw(_) => panic!("captions are JSON"),
        }
        Ok(())
    });
    (channel, log)
}

// ---- Wire format -----------------------------------------------------------------------------------------------

#[test]
fn events_serialise_with_a_kind_tag_and_camel_case_fields() {
    assert_eq!(
        json_of(&CaptionEvent::Partial {
            speaker: "Me".into(),
            channel: 1,
            text: "hel".into()
        }),
        json!({"kind": "partial", "speaker": "Me", "channel": 1, "text": "hel"})
    );
    assert_eq!(
        json_of(&CaptionEvent::Final {
            speaker: "Client".into(),
            channel: 2,
            text: "Hello.".into(),
            start_ms: 120,
            end_ms: 900
        }),
        json!({"kind": "final", "speaker": "Client", "channel": 2, "text": "Hello.", "startMs": 120, "endMs": 900})
    );
    assert_eq!(
        json_of(&CaptionEvent::Status {
            live: true,
            recording: false,
            provider: Some("assemblyai".into()),
            message: None,
            retry: false,
            plan: None
        }),
        json!({"kind": "status", "live": true, "recording": false, "provider": "assemblyai", "message": null, "retry": false, "plan": null})
    );
    // Refused for the plan (API 2.0.0-ch): the plan that has live captions, its key and its name.
    assert_eq!(
        json_of(&CaptionEvent::Status {
            live: false,
            recording: true,
            provider: None,
            message: Some("Captions aren't available right now. Your recording is safe.".into()),
            retry: true,
            plan: Some(desktop_lib::stt::captions::PlanOffer { plan: "pro".into(), name: "Pro".into() })
        })["plan"],
        json!({"plan": "pro", "name": "Pro"})
    );
    assert_eq!(json_of(&CaptionEvent::Clear), json!({"kind": "clear"}));
}

#[test]
fn the_event_shape_matches_the_typescript_declaration() {
    // desktop/src/lib/ipc.ts declares the union the views switch on; every Rust field name must appear in it.
    let ts = std::fs::read_to_string(
        std::path::Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("..")
            .join("src")
            .join("lib")
            .join("ipc.ts"),
    )
    .expect("ipc.ts");
    let start = ts
        .find("CaptionEvent")
        .expect("CaptionEvent type in ipc.ts");
    let declaration: String = ts[start..].lines().take(6).collect::<Vec<_>>().join("\n");
    for name in [
        "partial",
        "final",
        "status",
        "clear",
        "speaker",
        "channel",
        "text",
        "startMs",
        "endMs",
        "live",
        "recording",
        "provider",
        "message",
    ] {
        assert!(
            declaration.contains(name),
            "`{name}` missing from the TypeScript CaptionEvent: {declaration}"
        );
    }
}

// ---- Hub -------------------------------------------------------------------------------------------------------

#[test]
fn events_reach_only_the_targeted_windows() {
    let hub = CaptionHub::default();
    let (overlay, overlay_log) = recording_channel();
    let (main, main_log) = recording_channel();
    let (dictation, dictation_log) = recording_channel();
    hub.subscribe("overlay", overlay);
    hub.subscribe("main", main);
    hub.subscribe("dictation", dictation);

    hub.send(&["overlay", "main"], CaptionEvent::Clear);
    hub.send(
        &["dictation"],
        CaptionEvent::Partial {
            speaker: "Me".into(),
            channel: 1,
            text: "dictating".into(),
        },
    );

    assert_eq!(*overlay_log.lock().unwrap(), vec![json!({"kind": "clear"})]);
    assert_eq!(*main_log.lock().unwrap(), vec![json!({"kind": "clear"})]);
    assert_eq!(dictation_log.lock().unwrap().len(), 1);
    assert_eq!(dictation_log.lock().unwrap()[0]["text"], "dictating");
}

/// A line of `channel` as it comes (`partial`) or finished.
fn said(channel: u8, text: &str, partial: bool) -> CaptionEvent {
    let (speaker, text) = ("Client".to_string(), text.to_string());
    if partial { CaptionEvent::Partial { speaker, channel, text } } else { CaptionEvent::Final { speaker, channel, text, start_ms: 0, end_ms: 900 } }
}

fn texts(log: &Mutex<Vec<Value>>) -> Vec<String> {
    log.lock().unwrap().iter().map(|event| event["text"].as_str().unwrap_or_default().to_string()).collect()
}

const PARTS: &str = "السعر 5 و70,000 ريال";
const ONE_PIECE: &str = "السعر 75,000 ريال";

/// An engine that writes an Arabic number in parts says so in its grant (`join_numbers`): the windows of its stream show
/// it in one piece, and nothing else changes.
#[test]
fn an_arabic_number_in_parts_shows_in_one_piece_only_where_its_engine_writes_it_so() {
    let hub = CaptionHub::default();
    let (overlay, overlay_log) = recording_channel();
    let (dictation, dictation_log) = recording_channel();
    hub.subscribe("overlay", overlay);
    hub.subscribe("dictation", dictation);
    let windows: &[&str] = &["overlay", "main"];

    hub.send(windows, said(2, PARTS, false));
    hub.numbers_in_parts(windows, 2, true);
    // More may come behind it: 5 and 70 may still become 5 and 70,000.
    hub.send(windows, said(2, "السعر 5 و70", true));
    hub.send(windows, said(2, PARTS, true));
    hub.send(windows, said(2, PARTS, false));
    // The other side and the dictation box have their own streams.
    hub.send(windows, said(1, PARTS, false));
    hub.send(&["dictation"], said(2, PARTS, false));
    // Another engine takes over.
    hub.numbers_in_parts(windows, 2, false);
    hub.send(windows, said(2, PARTS, false));

    assert_eq!(texts(&overlay_log), [PARTS, "السعر 5 و70", ONE_PIECE, ONE_PIECE, PARTS, PARTS]);
    assert_eq!(texts(&dictation_log), [PARTS]);
    // A window that opens now gets the lines as the others show them.
    let (main, main_log) = recording_channel();
    hub.subscribe("main", main);
    assert_eq!(texts(&main_log), [PARTS, ONE_PIECE, PARTS, PARTS]);
}

#[test]
fn a_line_is_taken_back_as_it_was_shown() {
    let hub = CaptionHub::default();
    let (overlay, overlay_log) = recording_channel();
    hub.subscribe("overlay", overlay);
    let back = |text: &str| CaptionEvent::Retract { channel: 2, text: text.into() };
    hub.numbers_in_parts(&["overlay"], 2, true);
    hub.send(&["overlay"], said(2, PARTS, false));
    // It was an echo, and that is found after another engine took over.
    hub.numbers_in_parts(&["overlay"], 2, false);
    hub.send(&["overlay"], back(PARTS));
    // Shown in parts, it goes in parts.
    hub.send(&["overlay"], said(2, PARTS, false));
    hub.send(&["overlay"], back(PARTS));
    // Never shown here: as it was said.
    hub.send(&["overlay"], back(PARTS));
    assert_eq!(texts(&overlay_log), [ONE_PIECE, ONE_PIECE, PARTS, PARTS, PARTS]);
    let (again, replayed) = recording_channel();
    hub.subscribe("overlay", again);
    assert_eq!(texts(&replayed), Vec::<String>::new(), "nothing is left of either");
}

#[test]
fn subscribing_again_replaces_the_previous_channel_of_that_window() {
    let hub = CaptionHub::default();
    let (first, first_log) = recording_channel();
    let (second, second_log) = recording_channel();
    hub.subscribe("overlay", first);
    hub.send(&["overlay"], CaptionEvent::Clear);
    hub.subscribe("overlay", second); // the React view remounted
    hub.send(&["overlay"], CaptionEvent::Clear);
    assert_eq!(
        first_log.lock().unwrap().len(),
        1,
        "the stale channel gets nothing further"
    );
    assert_eq!(second_log.lock().unwrap().len(), 1);
}

#[test]
fn a_closed_webview_is_dropped_without_affecting_the_others() {
    let hub = CaptionHub::default();
    let calls = Arc::new(Mutex::new(0usize));
    let counter = calls.clone();
    let dead: IpcChannel<CaptionEvent> = IpcChannel::new(move |_| {
        *counter.lock().unwrap() += 1;
        Err(tauri::Error::WebviewNotFound)
    });
    let (alive, alive_log) = recording_channel();
    hub.subscribe("main", dead);
    hub.subscribe("overlay", alive);

    for _ in 0..3 {
        hub.send(&["main", "overlay"], CaptionEvent::Clear);
    }
    assert_eq!(
        *calls.lock().unwrap(),
        1,
        "a failing channel is unsubscribed after its first failure"
    );
    assert_eq!(alive_log.lock().unwrap().len(), 3);
}

#[test]
fn sending_with_no_subscribers_or_no_matching_target_is_harmless() {
    let hub = CaptionHub::default();
    hub.send(&["overlay"], CaptionEvent::Clear);
    let (c, log) = recording_channel();
    hub.subscribe("main", c);
    hub.send(&["nobody"], CaptionEvent::Clear);
    hub.send(&[], CaptionEvent::Clear);
    assert!(log.lock().unwrap().is_empty());
}

// ---- Hub: windows built on demand (C9) ---------------------------------------------------------------------------

fn partial(channel: u8, text: &str) -> CaptionEvent {
    CaptionEvent::Partial {
        speaker: if channel == 1 { "Me" } else { "Client" }.into(),
        channel,
        text: text.into(),
    }
}

fn final_line(channel: u8, text: &str) -> CaptionEvent {
    CaptionEvent::Final {
        speaker: if channel == 1 { "Me" } else { "Client" }.into(),
        channel,
        text: text.into(),
        start_ms: 0,
        end_ms: 1,
    }
}

fn live() -> CaptionEvent {
    CaptionEvent::Status {
        live: true,
        recording: true,
        provider: None,
        message: None,
        retry: false,
        plan: None,
    }
}

#[test]
fn a_window_built_after_captions_started_gets_what_it_would_show() {
    let hub = CaptionHub::default();
    hub.send(&["overlay"], CaptionEvent::Clear);
    hub.send(&["overlay"], live());
    hub.send(&["overlay"], partial(1, "hel"));
    hub.send(&["overlay"], final_line(1, "hello"));
    hub.send(&["overlay"], partial(2, "how a"));
    hub.send(&["overlay"], partial(2, "how are"));

    let (late, log) = recording_channel();
    hub.subscribe("overlay", late);
    let texts: Vec<Value> = log.lock().unwrap().iter().map(|e| e["text"].clone()).collect();
    assert_eq!(log.lock().unwrap()[0]["kind"], "status", "the status comes first");
    assert_eq!(texts[1..], [json!("hello"), json!("how are")], "the final replaced its partial; one partial per channel");

    hub.send(&["overlay"], final_line(2, "how are you"));
    assert_eq!(log.lock().unwrap().len(), 4, "then it gets new events as usual");
}

#[test]
fn a_clear_forgets_the_kept_captions_and_other_windows_keep_theirs() {
    let hub = CaptionHub::default();
    hub.send(&["overlay", "main"], final_line(1, "old call"));
    hub.send(&["overlay"], CaptionEvent::Clear);
    let (overlay, overlay_log) = recording_channel();
    let (main, main_log) = recording_channel();
    hub.subscribe("overlay", overlay);
    hub.subscribe("main", main);
    assert!(overlay_log.lock().unwrap().is_empty(), "a new recording never shows the last one's lines");
    assert_eq!(main_log.lock().unwrap().len(), 1);
}

#[test]
fn a_rebuilt_window_gets_the_newest_lines_up_to_what_the_overlay_keeps() {
    use desktop_lib::stt::captions::REPLAY_LINES;
    let hub = CaptionHub::default();
    for i in 0..REPLAY_LINES + 25 {
        hub.send(&["overlay"], final_line(1, &format!("line {i}")));
    }
    let (first, _) = recording_channel();
    hub.subscribe("overlay", first);
    hub.unsubscribe("overlay"); // the window was destroyed
    hub.send(&["overlay"], final_line(1, "while closed"));

    let (rebuilt, log) = recording_channel();
    hub.subscribe("overlay", rebuilt);
    let log = log.lock().unwrap();
    assert_eq!(log.len(), REPLAY_LINES);
    assert_eq!(log[0]["text"], format!("line {}", 26));
    assert_eq!(log[REPLAY_LINES - 1]["text"], "while closed", "nothing sent while it was gone is lost");
}

// ---- Buffer: one recording's turns ---------------------------------------------------------------------------

#[test]
fn a_voice_note_s_last_turns_and_the_call_s_first_ones_are_kept_apart() {
    // A call takes over from a voice note: the note's last turns arrive while the call's captions already run. Each
    // recording keeps its own, and the note's going leaves the call's.
    let mut buf = CaptionBuffer::default();
    buf.push_for("note", turn(10, Channel::Mic, "note says", 1_000, 2_000));
    buf.push_for("call", turn(20, Channel::System, "call says", 0, 500));
    buf.push_for("note", turn(30, Channel::Mic, "note's last", 2_000, 3_000));
    let note: Vec<String> = buf.segments_of("note").into_iter().map(|s| s.text).collect();
    assert_eq!(note, ["note says", "note's last"], "only the note's, in order");
    let call: Vec<String> = buf.segments_of("call").into_iter().map(|s| s.text).collect();
    assert_eq!(call, ["call says"]);
    buf.forget("note");
    assert_eq!(buf.len(), 1, "the call's lines stay");
    assert!(buf.segments_of("note").is_empty());
    assert_eq!(buf.segments_of("call").len(), 1);
    assert_eq!(buf.segments().len(), 1, "every recording's together, as before");
}

#[test]
fn a_new_recording_starts_with_only_the_turns_of_a_note_still_being_kept() {
    // A call took over from a voice note, then stopped, and a new recording starts while the note is still being kept:
    // its turns stay (they are read when it is kept); every other recording's go.
    let mut buf = CaptionBuffer::default();
    buf.push_for("note", turn(10, Channel::Mic, "note says", 1_000, 2_000));
    buf.push_for("call", turn(20, Channel::System, "call says", 0, 500));
    buf.push_for("older", turn(5, Channel::Mic, "long gone", 0, 400));
    buf.push_for("second note", turn(30, Channel::Mic, "second says", 0, 300));
    buf.keep_only(&["note".to_string(), "second note".to_string()]);
    let note: Vec<String> = buf.segments_of("note").into_iter().map(|s| s.text).collect();
    assert_eq!(note, ["note says"]);
    assert_eq!(buf.segments_of("second note").len(), 1, "every note still being kept");
    assert_eq!(buf.len(), 2, "the call's and the older recording's went");
    // No note being kept: the new recording starts empty.
    buf.keep_only(&[]);
    assert!(buf.is_empty());
}

// ---- Buffer: windows -------------------------------------------------------------------------------------------

#[test]
fn an_empty_buffer_has_no_text_and_no_segments() {
    let buf = CaptionBuffer::default();
    assert!(buf.is_empty());
    assert_eq!(buf.len(), 0);
    assert_eq!(buf.text_since("", 1_000_000, 120_000), "");
    assert!(buf.segments().is_empty());
}

#[test]
fn the_window_includes_the_cutoff_instant_and_excludes_anything_older() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(1_000, Channel::Mic, "edge", 0, 1));
    assert_eq!(
        buf.text_since("", 121_000, 120_000),
        "Me: edge",
        "exactly on the cutoff"
    );
    assert_eq!(
        buf.text_since("", 121_001, 120_000),
        "",
        "one millisecond older than the window"
    );
}

#[test]
fn a_window_longer_than_the_clock_value_includes_everything() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(0, Channel::Mic, "a", 0, 1));
    assert_eq!(buf.text_since("", 5_000, 120_000), "Me: a");
    assert_eq!(buf.text_since("", 0, u64::MAX), "Me: a");
}

#[test]
fn a_zero_length_window_keeps_only_turns_from_this_instant_on() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(9_999, Channel::Mic, "before", 0, 1));
    buf.push(turn(10_000, Channel::System, "now", 0, 1));
    assert_eq!(buf.text_since("", 10_000, 0), "Client: now");
}

#[test]
fn text_lists_turns_oldest_first_labelled_by_speaker() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(10, Channel::Mic, "How are you?", 0, 1));
    buf.push(turn(20, Channel::System, "Fine, thanks.", 2, 3));
    buf.push(turn(30, Channel::Mic, "Great.\nSee you.", 4, 5));
    assert_eq!(
        buf.text_since("", 40, 1_000),
        "Me: How are you?\nClient: Fine, thanks.\nMe: Great.\nSee you."
    );
}

#[test]
fn the_two_minute_copy_scenario() {
    // 90 turns, one every two seconds for three minutes of wall clock; "copy last 2 minutes" at the end.
    let mut buf = CaptionBuffer::default();
    for n in 0..90u64 {
        buf.push(turn(
            n * 2_000,
            if n % 2 == 0 {
                Channel::Mic
            } else {
                Channel::System
            },
            &format!("line {n}"),
            n * 2_000,
            n * 2_000 + 1_500,
        ));
    }
    let now = 180_000;
    let text = buf.text_since("", now, 120_000);
    let lines: Vec<&str> = text.lines().collect();
    assert_eq!(lines.len(), 60, "turns finalised from 60 s up to 178 s");
    assert_eq!(lines[0], "Me: line 30");
    assert_eq!(*lines.last().unwrap(), "Client: line 89");
}

// ---- Buffer: capacity ------------------------------------------------------------------------------------------

#[test]
fn the_buffer_keeps_the_newest_five_thousand_turns() {
    let mut buf = CaptionBuffer::default();
    for n in 0..5_001u64 {
        buf.push(turn(n, Channel::Mic, &format!("t{n}"), n, n + 1));
    }
    assert_eq!(buf.len(), 5_000);
    let text = buf.text_since("", 10_000, 100_000);
    assert!(
        !text.contains("Me: t0\n") && !text.starts_with("Me: t0"),
        "the oldest turn is evicted"
    );
    assert!(text.starts_with("Me: t1\n"));
    assert!(text.ends_with("Me: t5000"));
    buf.clear();
    assert!(buf.is_empty());
    assert_eq!(buf.text_since("", 10_000, 100_000), "");
}

// ---- Buffer: live transcript segments --------------------------------------------------------------------------

#[test]
fn segments_use_server_channel_numbers_and_speaker_names() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(1, Channel::Mic, "Hello.", 250, 2_600));
    buf.push(turn(2, Channel::System, "Hi.", 2_700, 3_100));
    let segments = buf.segments();
    assert_eq!(segments.len(), 2);
    assert_eq!(
        (
            segments[0].channel,
            segments[0].speaker.as_str(),
            segments[0].start_ms,
            segments[0].end_ms
        ),
        (1, "Me", 250, 2_600)
    );
    assert_eq!(
        (segments[1].channel, segments[1].speaker.as_str()),
        (2, "Client")
    );
    assert!(segments.iter().all(|s| s.words.is_empty()));
    assert_eq!(
        serde_json::to_value(&segments[0]).unwrap(),
        json!({"channel": 1, "speaker": "Me", "start_ms": 250, "end_ms": 2600, "text": "Hello.", "words": []})
    );
}

#[test]
fn segments_are_sorted_by_start_time_even_when_turns_finish_out_of_order() {
    let mut buf = CaptionBuffer::default();
    // The Client turn began first but its final arrived after the Me turn that began later.
    buf.push(turn(5_000, Channel::Mic, "second", 4_000, 4_800));
    buf.push(turn(5_200, Channel::System, "first", 1_000, 3_900));
    let order: Vec<&str> = buf
        .segments()
        .iter()
        .map(|s| if s.channel == 2 { "first" } else { "second" })
        .collect();
    assert_eq!(order, ["first", "second"]);
}

#[test]
fn simultaneous_speech_lists_me_before_client() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(1, Channel::System, "c", 1_000, 2_000));
    buf.push(turn(2, Channel::Mic, "m", 1_000, 2_000));
    assert_eq!(
        buf.segments().iter().map(|s| s.channel).collect::<Vec<_>>(),
        [1, 2]
    );
}

#[test]
fn a_turn_that_ends_before_it_starts_is_clamped_so_the_server_accepts_it() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(1, Channel::Mic, "x", 5_000, 4_000));
    let s = &buf.segments()[0];
    assert_eq!((s.start_ms, s.end_ms), (5_000, 5_000));
}

#[test]
fn segments_do_not_consume_the_buffer() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(1, Channel::Mic, "x", 0, 1));
    assert_eq!(buf.segments().len(), 1);
    assert_eq!(buf.segments().len(), 1);
    assert_eq!(buf.len(), 1);
}

#[test]
fn turns_without_provider_timing_keep_the_order_of_the_conversation() {
    // ElevenLabs commits carry no timestamps, so every turn is recorded with the same start and end (the offset of
    // the stream). The live transcript must still read as a conversation, not as all of Me followed by all of Client.
    let mut buf = CaptionBuffer::default();
    let offset = 0;
    for (n, (channel, text)) in [
        (Channel::Mic, "Hi, can you hear me?"),
        (Channel::System, "Yes, loud and clear."),
        (Channel::Mic, "Great, let's start."),
        (Channel::System, "Go ahead."),
    ]
    .into_iter()
    .enumerate()
    {
        buf.push(turn(
            1_000 + n as u64 * 3_000,
            channel,
            text,
            offset,
            offset,
        ));
    }
    let texts: Vec<String> = buf.segments().into_iter().map(|s| s.text).collect();
    assert_eq!(
        texts,
        [
            "Hi, can you hear me?",
            "Yes, loud and clear.",
            "Great, let's start.",
            "Go ahead."
        ]
    );
}

#[test]
fn untimed_turns_get_increasing_start_times_and_timed_turns_are_left_alone() {
    let mut buf = CaptionBuffer::default();
    buf.push(turn(1, Channel::Mic, "a", 7_000, 7_000));
    buf.push(turn(2, Channel::System, "b", 7_000, 7_000));
    buf.push(turn(3, Channel::Mic, "timed", 2_000, 2_500));
    buf.push(turn(4, Channel::System, "c", 6_000, 6_000));
    let starts: Vec<(String, u64)> = buf
        .segments()
        .into_iter()
        .map(|s| (s.text, s.start_ms))
        .collect();
    assert_eq!(
        starts,
        [
            ("timed".to_string(), 2_000),
            ("a".to_string(), 7_000),
            ("b".to_string(), 7_001),
            ("c".to_string(), 7_002)
        ]
    );
    buf.clear();
    buf.push(turn(5, Channel::Mic, "fresh", 100, 100));
    assert_eq!(
        buf.segments()[0].start_ms,
        100,
        "a new recording starts over"
    );
}

#[test]
fn turn_times_use_provider_timing_or_the_arrival_time() {
    use desktop_lib::stt::captions::turn_times;
    assert_eq!(
        turn_times(5_000, Some(200), Some(900), 1_500),
        (5_200, 5_900)
    );
    assert_eq!(turn_times(5_000, Some(200), None, 1_500), (5_200, 5_200));
    assert_eq!(
        turn_times(5_000, None, None, 1_500),
        (6_500, 6_500),
        "no provider timing: placed where it arrived"
    );
}

// ---- One sentence heard on both channels (the microphone re-hearing the speakers) --------------------------------

mod echoes {
    use super::*;
    use desktop_lib::stt::captions::{Heard, ShownCaptions};
    use desktop_lib::stt::echo::PartialShow;
    use desktop_lib::stt::shown_events;

    /// System audio clearly louder: the sentence was said by the other person.
    const CLIENT_LOUDER: [Option<f32>; 2] = [Some(0.02), Some(0.09)];
    /// The microphone far louder: you said it, and the other person's speaker played it back.
    const MIC_LOUDER: [Option<f32>; 2] = [Some(0.15), Some(0.01)];

    fn texts(buf: &CaptionBuffer, recording: &str) -> Vec<(String, String)> {
        buf.segments_of(recording).into_iter().map(|s| (s.speaker, s.text)).collect()
    }

    #[test]
    fn the_client_s_sentence_echoed_by_the_microphone_is_kept_once_as_client() {
        // The owner's WhatsApp call on a Mac: the same sentence as "Me" and as "Client".
        let mut buf = CaptionBuffer::default();
        let said = turn(50_000, Channel::System, "Can you send me the report before Friday?", 10_000, 12_500);
        assert_eq!(buf.push_heard("call", said.clone(), |_| CLIENT_LOUDER), Heard::Kept);
        let echo = turn(50_400, Channel::Mic, "can you send me the report before Friday", 10_080, 12_600);
        assert_eq!(buf.push_heard("call", echo, |_| CLIENT_LOUDER), Heard::Echo { of: said });
        assert_eq!(texts(&buf, "call"), [("Client".to_string(), "Can you send me the report before Friday?".to_string())]);
        assert_eq!(buf.text_since("call", 60_000, 120_000), "Client: Can you send me the report before Friday?");
    }

    #[test]
    fn an_echo_that_arrives_first_is_replaced_by_the_sentence_where_it_was_said() {
        let mut buf = CaptionBuffer::default();
        let echo = turn(50_200, Channel::Mic, "can you send me the report before Friday", 10_080, 12_600);
        assert_eq!(buf.push_heard("call", echo.clone(), |_| CLIENT_LOUDER), Heard::Kept, "nothing to match yet");
        let said = turn(50_500, Channel::System, "Can you send me the report before Friday?", 10_000, 12_500);
        assert_eq!(buf.push_heard("call", said, |_| CLIENT_LOUDER), Heard::Replaced { echo });
        assert_eq!(texts(&buf, "call"), [("Client".to_string(), "Can you send me the report before Friday?".to_string())]);
    }

    #[test]
    fn your_sentence_played_back_by_the_other_side_is_kept_once_as_me() {
        let mut buf = CaptionBuffer::default();
        buf.push_heard("call", turn(30_000, Channel::Mic, "I'll send the invoice tomorrow morning.", 5_000, 7_000), |_| MIC_LOUDER);
        let back = buf.push_heard("call", turn(30_600, Channel::System, "I will send the invoice tomorrow morning", 5_400, 7_500), |_| MIC_LOUDER);
        assert!(matches!(back, Heard::Echo { .. }));
        assert_eq!(texts(&buf, "call"), [("Me".to_string(), "I'll send the invoice tomorrow morning.".to_string())]);
    }

    #[test]
    fn real_overlapping_speech_with_different_words_is_always_kept() {
        let mut buf = CaptionBuffer::default();
        assert_eq!(buf.push_heard("call", turn(20_000, Channel::System, "Can you send me the report before Friday?", 3_000, 5_000), |_| CLIENT_LOUDER), Heard::Kept);
        assert_eq!(buf.push_heard("call", turn(20_100, Channel::Mic, "Sure, I'll have it ready by Thursday.", 3_500, 5_200), |_| CLIENT_LOUDER), Heard::Kept);
        // Short answers both people give are never judged.
        assert_eq!(buf.push_heard("call", turn(21_000, Channel::System, "Okay.", 5_300, 5_600), |_| CLIENT_LOUDER), Heard::Kept);
        assert_eq!(buf.push_heard("call", turn(21_100, Channel::Mic, "Okay.", 5_400, 5_700), |_| CLIENT_LOUDER), Heard::Kept);
        // The same words much later are someone saying them again.
        assert_eq!(buf.push_heard("call", turn(60_000, Channel::Mic, "Can you send me the report before Friday?", 40_000, 42_000), |_| CLIENT_LOUDER), Heard::Kept);
        assert_eq!(buf.len(), 5);
    }

    #[test]
    fn the_echo_with_your_own_reply_after_it_is_kept_whole() {
        // The microphone caught the other person's sentence from the speakers and then your answer, in one line.
        let mut buf = CaptionBuffer::default();
        buf.push_heard("call", turn(50_000, Channel::System, "Can you send me the report before Friday?", 10_000, 12_500), |_| CLIENT_LOUDER);
        let line = turn(50_300, Channel::Mic, "can you send me the report before Friday yes sure I'll do it", 10_050, 14_000);
        assert_eq!(buf.push_heard("call", line, |_| CLIENT_LOUDER), Heard::Kept, "your reply is in it");
        assert_eq!(buf.len(), 2);
    }

    #[test]
    fn a_short_reply_is_never_matched_on_scattered_words_of_a_long_line() {
        let mut buf = CaptionBuffer::default();
        buf.push_heard("call", turn(50_000, Channel::System, "well I think we will need to do a lot more work on that", 10_000, 14_000), |_| CLIENT_LOUDER);
        let reply = turn(50_200, Channel::Mic, "yes I will do that", 12_000, 13_500);
        assert_eq!(buf.push_heard("call", reply, |_| CLIENT_LOUDER), Heard::Kept);
        assert_eq!(buf.len(), 2);
    }

    #[test]
    fn one_person_repeating_the_other_s_sentence_is_kept() {
        // "Before Friday?" "Can you send me the report before Friday." said back 3 s later: two people, two lines.
        let mut buf = CaptionBuffer::default();
        buf.push_heard("call", turn(50_000, Channel::System, "Can you send me the report before Friday?", 10_000, 12_500), |_| CLIENT_LOUDER);
        let repeat = turn(53_000, Channel::Mic, "Can you send me the report before Friday.", 13_000, 15_500);
        assert_eq!(buf.push_heard("call", repeat, |_| CLIENT_LOUDER), Heard::Kept);
        // Lines without engine times are judged by when they arrived: 3 s apart is two people too.
        let mut untimed = CaptionBuffer::default();
        untimed.push_heard("call", turn(50_000, Channel::System, "Can you send me the report before Friday?", 30_000, 30_000), |_| CLIENT_LOUDER);
        assert_eq!(untimed.push_heard("call", turn(53_000, Channel::Mic, "Can you send me the report before Friday.", 33_000, 33_000), |_| CLIENT_LOUDER), Heard::Kept);
    }

    #[test]
    fn two_people_saying_the_same_words_together_each_louder_on_their_own_side_are_both_kept() {
        // "Agreed, let's do Friday." said by both at once: over each line its own side was the louder one.
        let mut buf = CaptionBuffer::default();
        let own = |t: &FinalTurn| if t.channel == Channel::Mic { MIC_LOUDER } else { CLIENT_LOUDER };
        buf.push_heard("call", turn(40_000, Channel::System, "Agreed, let's do Friday then.", 8_000, 9_500), own);
        assert_eq!(buf.push_heard("call", turn(40_100, Channel::Mic, "agreed let's do Friday then", 8_100, 9_600), own), Heard::Kept);
        assert_eq!(buf.len(), 2);
    }

    #[test]
    fn what_is_copied_of_a_call_never_has_a_word_of_another_one() {
        // The lines of the call before stay until it is kept, also when the next one has begun beside its files.
        let mut buf = CaptionBuffer::default();
        buf.push_heard("before", turn(100_000, Channel::System, "That stays between the two of us.", 1_000, 3_000), |_| CLIENT_LOUDER);
        buf.keep_only(&["before".to_string()]);
        assert_eq!(buf.text_since("call", 110_000, 120_000), "", "nothing was said in the call that runs");
        buf.push_heard("call", turn(120_000, Channel::System, "Good morning.", 1_000, 2_000), |_| CLIENT_LOUDER);
        assert_eq!(buf.text_since("call", 130_000, 120_000), "Client: Good morning.");
    }

    #[test]
    fn another_recording_s_turns_are_never_taken_for_an_echo() {
        let mut buf = CaptionBuffer::default();
        buf.push_heard("note", turn(10_000, Channel::System, "Can you send me the report before Friday?", 1_000, 3_000), |_| CLIENT_LOUDER);
        assert_eq!(buf.push_heard("call", turn(10_200, Channel::Mic, "Can you send me the report before Friday?", 1_000, 3_000), |_| CLIENT_LOUDER), Heard::Kept);
        assert_eq!(buf.len(), 2);
    }

    #[test]
    fn the_caption_windows_never_show_an_echo() {
        let caption = final_line(1, "can you send me the report before Friday");
        let of = turn(50_000, Channel::System, "Can you send me the report before Friday?", 10_000, 12_500);
        // Held back: its channel's in-progress line is cleared when it showed the echo's start, else left as it is.
        let sent: Vec<Value> = shown_events(caption.clone(), &Heard::Echo { of: of.clone() }, Some(&PartialShow::Clear)).iter().map(json_of).collect();
        assert_eq!(sent, [json!({"kind": "partial", "speaker": "Me", "channel": 1, "text": ""})]);
        assert!(shown_events(caption.clone(), &Heard::Echo { of }, Some(&PartialShow::Nothing)).is_empty(), "your own words in progress stay");
        // An in-progress echo: the same.
        let partial = CaptionEvent::Partial { speaker: "Me".into(), channel: 1, text: "can you send me".into() };
        assert_eq!(shown_events(partial.clone(), &Heard::Kept, Some(&PartialShow::Clear)).iter().map(json_of).collect::<Vec<_>>(), [json!({"kind": "partial", "speaker": "Me", "channel": 1, "text": ""})]);
        assert!(shown_events(partial.clone(), &Heard::Kept, Some(&PartialShow::Nothing)).is_empty());
        assert_eq!(shown_events(partial.clone(), &Heard::Kept, Some(&PartialShow::Show("can you send me".into()))).len(), 1);
        assert_eq!(shown_events(partial, &Heard::Kept, None).len(), 1, "dictation's");
        // The sentence where it was said takes back the echo shown before it.
        let echo = turn(50_200, Channel::Mic, "can you send me the report before Friday", 10_080, 12_600);
        let said = final_line(2, "Can you send me the report before Friday?");
        let sent: Vec<Value> = shown_events(said.clone(), &Heard::Replaced { echo }, Some(&PartialShow::Nothing)).iter().map(json_of).collect();
        assert_eq!(sent[0], json!({"kind": "retract", "channel": 1, "text": "can you send me the report before Friday"}));
        assert_eq!(sent[1], json_of(&said));
        assert_eq!(shown_events(said.clone(), &Heard::Kept, Some(&PartialShow::Nothing)).len(), 1);

        // A window rebuilt later gets the lines without the echo.
        let mut shown = ShownCaptions::default();
        shown.push(&final_line(2, "Hello there, how are you today?"));
        shown.push(&final_line(1, "can you send me the report before Friday"));
        for event in shown_events(said, &Heard::Replaced { echo: turn(0, Channel::Mic, "can you send me the report before Friday", 0, 0) }, None) {
            shown.push(&event);
        }
        shown.push(&CaptionEvent::Partial { speaker: "Me".into(), channel: 1, text: "sure".into() });
        shown.push(&CaptionEvent::Partial { speaker: "Me".into(), channel: 1, text: String::new() });
        let replay: Vec<Value> = shown.replay().iter().map(json_of).collect();
        let lines: Vec<&str> = replay.iter().map(|e| e["text"].as_str().unwrap()).collect();
        assert_eq!(lines, ["Hello there, how are you today?", "Can you send me the report before Friday?"], "no echo, no empty partial");
    }
}
