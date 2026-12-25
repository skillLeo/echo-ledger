//! Streaming message parsers for AssemblyAI v3 and ElevenLabs realtime: lifecycle messages, interim and final
//! turns, timing, errors, and frames that are malformed or from the future.

use std::time::{Duration, Instant};

use base64::Engine;
use serde_json::{Value, json};

use desktop_lib::stt::one_stream::{Ended, classify};
use desktop_lib::stt::protocol::{
    ASSEMBLYAI_TERMINATE, HeardLine, HeardTranslation, HeardWord, SONIOX_END_OF_AUDIO, SONIOX_KEEPALIVE, SonioxLines, SttEvent,
    elevenlabs_audio_message, ends_a_sentence, parse_assemblyai, parse_elevenlabs, soniox_code, soniox_error,
};

fn turn(extra: Value) -> String {
    let mut base = json!({"type": "Turn", "turn_order": 0, "turn_is_formatted": false, "end_of_turn": false, "transcript": "", "end_of_turn_confidence": 0.1, "words": []});
    for (k, v) in extra.as_object().unwrap() {
        base[k] = v.clone();
    }
    base.to_string()
}

fn final_turn(text: &str, words: Value) -> String {
    turn(
        json!({"transcript": text, "end_of_turn": true, "turn_is_formatted": true, "words": words}),
    )
}

// ---- AssemblyAI ------------------------------------------------------------------------------------------------

#[test]
fn assemblyai_begin_and_termination_drive_the_session() {
    let begin = json!({"type": "Begin", "id": "abc-123", "expires_at": 1_790_000_000, "configuration": {"speech_model": "universal-3-6-pro"}});
    assert_eq!(
        parse_assemblyai(&begin.to_string()),
        Some(SttEvent::Started)
    );
    let end = json!({"type": "Termination", "audio_duration_seconds": 61, "session_duration_seconds": 64});
    assert_eq!(
        parse_assemblyai(&end.to_string()),
        Some(SttEvent::Terminated)
    );
}

#[test]
fn assemblyai_interim_turns_are_partials_with_trimmed_text() {
    let raw = turn(
        json!({"transcript": "  thanks for join ", "words": [{"text": "thanks", "start": 100, "end": 300, "confidence": 0.9, "word_is_final": true}]}),
    );
    assert_eq!(
        parse_assemblyai(&raw),
        Some(SttEvent::Partial {
            text: "thanks for join".into()
        })
    );
}

#[test]
fn assemblyai_an_unformatted_end_of_turn_is_held_back_until_the_formatted_one() {
    assert_eq!(
        parse_assemblyai(&turn(
            json!({"transcript": "thanks for joining", "end_of_turn": true, "turn_is_formatted": false})
        )),
        None
    );
    let formatted = final_turn(
        "Thanks for joining.",
        json!([{"text": "Thanks", "start": 120, "end": 480}, {"text": "joining.", "start": 900, "end": 1_450}]),
    );
    assert_eq!(
        parse_assemblyai(&formatted),
        Some(SttEvent::Final {
            text: "Thanks for joining.".into(),
            start_ms: Some(120),
            end_ms: Some(1_450)
        })
    );
}

#[test]
fn assemblyai_finals_without_usable_words_have_no_timing() {
    assert_eq!(
        parse_assemblyai(&final_turn("Hello.", json!([]))),
        Some(SttEvent::Final {
            text: "Hello.".into(),
            start_ms: None,
            end_ms: None
        })
    );
    let no_words = json!({"type": "Turn", "end_of_turn": true, "turn_is_formatted": true, "transcript": "Hello."}).to_string();
    assert_eq!(
        parse_assemblyai(&no_words),
        Some(SttEvent::Final {
            text: "Hello.".into(),
            start_ms: None,
            end_ms: None
        })
    );
    let odd_words = final_turn(
        "Hello.",
        json!([{"text": "Hello."}, {"start": "soon", "end": null}]),
    );
    assert_eq!(
        parse_assemblyai(&odd_words),
        Some(SttEvent::Final {
            text: "Hello.".into(),
            start_ms: None,
            end_ms: None
        })
    );
    let null_words = json!({"type": "Turn", "end_of_turn": true, "turn_is_formatted": true, "transcript": "Hello.", "words": null}).to_string();
    assert_eq!(
        parse_assemblyai(&null_words),
        Some(SttEvent::Final {
            text: "Hello.".into(),
            start_ms: None,
            end_ms: None
        })
    );
}

#[test]
fn assemblyai_empty_finals_are_dropped() {
    assert_eq!(parse_assemblyai(&final_turn("", json!([]))), None);
    assert_eq!(parse_assemblyai(&final_turn("   \n ", json!([]))), None);
}

#[test]
fn assemblyai_errors_carry_the_provider_text() {
    let err = json!({"type": "Error", "error_code": 3007, "error": "Input duration violation: chunk must be 50-1000 ms"});
    assert_eq!(
        parse_assemblyai(&err.to_string()),
        Some(SttEvent::Error(
            "Input duration violation: chunk must be 50-1000 ms".into()
        ))
    );
    assert_eq!(
        parse_assemblyai(r#"{"type":"Error"}"#),
        Some(SttEvent::Error("streaming error".into()))
    );
    assert_eq!(
        parse_assemblyai(r#"{"type":"Error","error":42}"#),
        Some(SttEvent::Error("streaming error".into()))
    );
}

#[test]
fn assemblyai_unknown_message_types_are_ignored() {
    for kind in ["SpeakerRevision", "Warning", "Ping", "turn", "BEGIN", ""] {
        assert_eq!(
            parse_assemblyai(&json!({"type": kind, "transcript": "x"}).to_string()),
            None,
            "{kind:?}"
        );
    }
}

#[test]
fn assemblyai_malformed_frames_never_panic() {
    let long = "x".repeat(1_000_000);
    let nested = format!("{}1{}", "[".repeat(5_000), "]".repeat(5_000));
    let frames: Vec<&str> = vec![
        "",
        " ",
        "null",
        "true",
        "42",
        "\"Turn\"",
        "[]",
        "[{\"type\":\"Turn\"}]",
        "{}",
        "{\"type\":null}",
        "{\"type\":42}",
        "{\"type\":[\"Turn\"]}",
        "{\"type\":\"Turn\"",
        "{\"type\":\"Turn\",}",
        "not json at all",
        "\u{feff}{\"type\":\"Begin\"}",
        "{\"type\":\"Turn\",\"transcript\":42,\"end_of_turn\":true,\"turn_is_formatted\":true}",
        "{\"type\":\"Turn\",\"transcript\":null}",
        "{\"type\":\"Turn\",\"end_of_turn\":\"true\",\"turn_is_formatted\":\"true\",\"transcript\":\"x\"}",
        &long,
        &nested,
    ];
    for frame in frames {
        let _ = parse_assemblyai(frame);
    }
}

#[test]
fn assemblyai_a_turn_with_non_boolean_flags_is_treated_as_interim() {
    let raw = json!({"type": "Turn", "end_of_turn": "true", "turn_is_formatted": "true", "transcript": "x"}).to_string();
    assert_eq!(
        parse_assemblyai(&raw),
        Some(SttEvent::Partial { text: "x".into() })
    );
}

#[test]
fn assemblyai_text_in_other_scripts_passes_through_unchanged() {
    for text in [
        "السلام علیکم، آپ کیسے ہیں؟",
        "你好，世界。",
        "Привет, мир.",
        "Café ☕ — naïve résumé.",
        "😀 done.",
    ] {
        assert_eq!(
            parse_assemblyai(&final_turn(text, json!([]))),
            Some(SttEvent::Final {
                text: text.into(),
                start_ms: None,
                end_ms: None
            })
        );
    }
}

#[test]
fn assemblyai_a_huge_turn_is_handled() {
    let text = "word ".repeat(200_000);
    match parse_assemblyai(&final_turn(&text, json!([]))) {
        Some(SttEvent::Final { text: got, .. }) => assert_eq!(got.len(), text.trim().len()),
        other => panic!("{other:?}"),
    }
}

#[test]
fn assemblyai_large_millisecond_offsets_survive() {
    let three_hours_ms = 10_800_000u64;
    let raw = final_turn(
        "Late.",
        json!([{"start": three_hours_ms - 500, "end": three_hours_ms}]),
    );
    assert_eq!(
        parse_assemblyai(&raw),
        Some(SttEvent::Final {
            text: "Late.".into(),
            start_ms: Some(three_hours_ms - 500),
            end_ms: Some(three_hours_ms)
        })
    );
}

#[test]
fn assemblyai_terminate_message_is_the_documented_json() {
    assert_eq!(
        serde_json::from_str::<Value>(ASSEMBLYAI_TERMINATE).unwrap(),
        json!({"type": "Terminate"})
    );
}

// ---- ElevenLabs ------------------------------------------------------------------------------------------------

#[test]
fn elevenlabs_session_start_and_interim_text() {
    let started = json!({"message_type": "session_started", "session_id": "s1", "config": {"sample_rate": 16000, "include_timestamps": false}});
    assert_eq!(
        parse_elevenlabs(&started.to_string()),
        Some(SttEvent::Started)
    );
    assert_eq!(
        parse_elevenlabs(r#"{"message_type":"partial_transcript","text":" hello wor "}"#),
        Some(SttEvent::Partial {
            text: "hello wor".into()
        })
    );
}

#[test]
fn elevenlabs_empty_keepalive_partials_are_dropped() {
    assert_eq!(
        parse_elevenlabs(r#"{"message_type":"partial_transcript","text":""}"#),
        None
    );
    assert_eq!(
        parse_elevenlabs(r#"{"message_type":"partial_transcript","text":"  "}"#),
        None
    );
    assert_eq!(
        parse_elevenlabs(r#"{"message_type":"partial_transcript"}"#),
        None
    );
}

#[test]
fn elevenlabs_committed_text_without_timestamps_has_no_timing() {
    assert_eq!(
        parse_elevenlabs(
            r#"{"message_type":"committed_transcript","text":"We should ship on Friday."}"#
        ),
        Some(SttEvent::Final {
            text: "We should ship on Friday.".into(),
            start_ms: None,
            end_ms: None
        })
    );
}

#[test]
fn elevenlabs_timestamps_are_seconds_converted_to_rounded_milliseconds() {
    let raw = json!({
        "message_type": "committed_transcript_with_timestamps", "text": "Done.", "language_code": "en",
        "words": [{"text": "Done", "start": 1.0006, "end": 1.4, "type": "word"}, {"text": ".", "start": 1.4, "end": 1.4, "type": "spacing"}, {"text": "Okay", "start": 2.25, "end": 2.9996, "type": "word"}]
    });
    assert_eq!(
        parse_elevenlabs(&raw.to_string()),
        Some(SttEvent::Final {
            text: "Done.".into(),
            start_ms: Some(1_001),
            end_ms: Some(3_000)
        })
    );
}

#[test]
fn elevenlabs_negative_or_missing_times_do_not_wrap() {
    let negative = json!({"message_type": "committed_transcript_with_timestamps", "text": "x", "words": [{"start": -3.0, "end": -1.0}]});
    assert_eq!(
        parse_elevenlabs(&negative.to_string()),
        Some(SttEvent::Final {
            text: "x".into(),
            start_ms: Some(0),
            end_ms: Some(0)
        })
    );
    let missing = json!({"message_type": "committed_transcript_with_timestamps", "text": "x", "words": [{"text": "x"}]});
    assert_eq!(
        parse_elevenlabs(&missing.to_string()),
        Some(SttEvent::Final {
            text: "x".into(),
            start_ms: None,
            end_ms: None
        })
    );
}

#[test]
fn elevenlabs_empty_commits_are_dropped() {
    assert_eq!(
        parse_elevenlabs(r#"{"message_type":"committed_transcript","text":""}"#),
        None
    );
    assert_eq!(
        parse_elevenlabs(
            r#"{"message_type":"committed_transcript_with_timestamps","text":" ","words":[]}"#
        ),
        None
    );
}

#[test]
fn elevenlabs_every_documented_error_event_becomes_an_error() {
    let kinds = [
        "error",
        "auth_error",
        "quota_exceeded",
        "commit_throttled",
        "unaccepted_terms",
        "rate_limited",
        "queue_overflow",
        "resource_exhausted",
        "session_time_limit_exceeded",
        "input_error",
        "invalid_request",
        "chunk_size_exceeded",
        "insufficient_audio_activity",
        "transcriber_error",
    ];
    for kind in kinds {
        let raw = json!({"message_type": kind, "error": format!("{kind} happened")}).to_string();
        assert_eq!(
            parse_elevenlabs(&raw),
            Some(SttEvent::Error(format!("{kind} happened"))),
            "{kind}"
        );
    }
}

#[test]
fn elevenlabs_error_events_without_text_fall_back_to_their_type() {
    assert_eq!(
        parse_elevenlabs(r#"{"message_type":"auth_error"}"#),
        Some(SttEvent::Error("auth_error".into()))
    );
}

#[test]
fn elevenlabs_other_events_are_ignored() {
    for kind in [
        "warning",
        "committed_transcript_entities",
        "edited_transcript",
        "future_event",
        "",
    ] {
        assert_eq!(
            parse_elevenlabs(
                &json!({"message_type": kind, "text": "x", "warning": "w"}).to_string()
            ),
            None,
            "{kind:?}"
        );
    }
}

#[test]
fn elevenlabs_malformed_frames_never_panic() {
    let long = "y".repeat(1_000_000);
    let frames = [
        "",
        "null",
        "[]",
        "{}",
        "{\"message_type\":null}",
        "{\"message_type\":7}",
        "{\"message_type\":\"committed_transcript\"",
        "{\"message_type\":\"committed_transcript\",\"text\":42}",
        "{\"message_type\":\"committed_transcript_with_timestamps\",\"text\":\"x\",\"words\":\"nope\"}",
        "{\"message_type\":\"committed_transcript_with_timestamps\",\"text\":\"x\",\"words\":[null,1,\"a\"]}",
        "{\"message_type\":\"committed_transcript_with_timestamps\",\"text\":\"x\",\"words\":[{\"start\":1e999,\"end\":-1e999}]}",
        "garbage",
        long.as_str(),
    ];
    for frame in frames {
        let _ = parse_elevenlabs(frame);
    }
}

#[test]
fn elevenlabs_text_in_other_scripts_passes_through() {
    let raw = json!({"message_type": "committed_transcript", "text": "میں کل آؤں گا۔"}).to_string();
    assert_eq!(
        parse_elevenlabs(&raw),
        Some(SttEvent::Final {
            text: "میں کل آؤں گا۔".into(),
            start_ms: None,
            end_ms: None
        })
    );
}

// ---- ElevenLabs audio frames -----------------------------------------------------------------------------------

#[test]
fn audio_frames_are_json_with_base64_pcm_and_the_sample_rate() {
    let pcm: Vec<u8> = (0..3_200u32).map(|n| (n % 251) as u8).collect();
    let message: Value = serde_json::from_str(&elevenlabs_audio_message(&pcm, false)).unwrap();
    assert_eq!(message["message_type"], "input_audio_chunk");
    assert_eq!(message["commit"], false);
    assert_eq!(message["sample_rate"], 16_000);
    let decoded = base64::engine::general_purpose::STANDARD
        .decode(message["audio_base_64"].as_str().unwrap())
        .unwrap();
    assert_eq!(decoded, pcm, "the base64 payload is the exact PCM");
}

#[test]
fn the_commit_frame_is_an_empty_chunk_with_commit_set() {
    let message: Value = serde_json::from_str(&elevenlabs_audio_message(&[], true)).unwrap();
    assert_eq!(
        message,
        json!({"message_type": "input_audio_chunk", "audio_base_64": "", "commit": true, "sample_rate": 16000})
    );
}

#[test]
fn audio_frames_carry_exactly_the_four_required_fields() {
    let message: Value =
        serde_json::from_str(&elevenlabs_audio_message(&[1, 2, 3], false)).unwrap();
    let mut keys: Vec<&str> = message
        .as_object()
        .unwrap()
        .keys()
        .map(String::as_str)
        .collect();
    keys.sort_unstable();
    assert_eq!(
        keys,
        ["audio_base_64", "commit", "message_type", "sample_rate"]
    );
}

// ---- Soniox's real-time stream (CA-A9) -------------------------------------------------------------------------

fn partial(text: &str) -> SttEvent {
    SttEvent::Partial { text: text.into() }
}

fn final_line(text: &str, start_ms: u64, end_ms: u64) -> SttEvent {
    SttEvent::Final { text: text.into(), start_ms: Some(start_ms), end_ms: Some(end_ms) }
}

#[test]
fn soniox_keeps_settled_words_until_end_and_shows_the_line_so_far() {
    let mut lines = SonioxLines::default();
    assert_eq!(lines.take(r#"{"tokens": [{"text": "Good", "start_ms": 100, "end_ms": 300, "is_final": false}]}"#), [partial("Good")]);
    assert_eq!(lines.take(r#"{"tokens": [{"text": "Good", "is_final": false}]}"#), Vec::<SttEvent>::new(), "the same line again shows nothing new");
    assert_eq!(
        lines.take(r#"{"tokens": [{"text": "Good", "start_ms": 100, "end_ms": 300, "is_final": true}, {"text": " mor", "is_final": false}]}"#),
        [partial("Good mor")]
    );
    assert_eq!(
        lines.take(r#"{"tokens": [{"text": " morning", "start_ms": 320, "end_ms": 700, "is_final": true}, {"text": "<end>", "is_final": true}]}"#),
        [final_line("Good morning", 100, 700)],
        "<end> closes the line with the times of its first and last words"
    );
    assert_eq!(
        lines.take(r#"{"tokens": [{"text": "Yes", "start_ms": 900, "end_ms": 1000, "is_final": true}, {"text": "<fin>", "is_final": true}]}"#),
        [final_line("Yes", 900, 1000)],
        "a new line starts empty, with its own times"
    );
    assert_eq!(lines.take(r#"{"tokens": []}"#), Vec::<SttEvent>::new());
    assert_eq!(lines.take(r#"{"tokens": [{"text": "<end>", "is_final": true}]}"#), Vec::<SttEvent>::new(), "an empty line is never a caption");
}

#[test]
fn soniox_s_finished_reply_closes_the_last_line_then_ends_the_stream() {
    let mut lines = SonioxLines::default();
    assert_eq!(lines.take(r#"{"tokens": [{"text": "Last", "start_ms": 0, "end_ms": 200, "is_final": true}]}"#), [partial("Last")]);
    assert_eq!(
        lines.take(r#"{"tokens": [{"text": " words", "start_ms": 200, "end_ms": 500, "is_final": true}], "finished": true}"#),
        [final_line("Last words", 0, 500), SttEvent::Terminated]
    );
    assert_eq!(SttEvent::Terminated, SonioxLines::default().take(r#"{"tokens": [], "finished": true}"#)[0]);
}

#[test]
fn soniox_errors_end_the_stream_with_their_code_first() {
    let mut lines = SonioxLines::default();
    let events = lines.take(r#"{"error_code": 503, "error_message": " Service unavailable. "}"#);
    let [SttEvent::Error(error)] = events.as_slice() else { panic!("{events:?}") };
    assert_eq!(error, "soniox refused the stream (503): Service unavailable.");
    assert_eq!(soniox_code(error), Some(503));
    assert_eq!(soniox_code(&soniox_error(429, "Too many requests")), Some(429));
    let events = lines.take("not json");
    let [SttEvent::Error(odd)] = events.as_slice() else { panic!("{events:?}") };
    assert_eq!(soniox_code(odd), Some(-1));
    assert_eq!(classify(odd), Ended::Dropped, "something not JSON: a new stream fixes it");
    for other in ["websocket: connection reset", "closed 1008: Too many concurrent sessions", "soniox refused the stream (busy): x", ""] {
        assert_eq!(soniox_code(other), None, "{other}");
    }
}

#[test]
fn soniox_busy_is_retried_as_a_busy_assemblyai_and_its_key_or_plan_never() {
    for (code, ended) in [
        (429, Ended::TooManySessions),
        (503, Ended::TooManySessions),
        (400, Ended::Refused),
        (401, Ended::Refused),
        (402, Ended::Refused),
        (403, Ended::Refused),
        (408, Ended::Dropped),
        (500, Ended::Dropped),
    ] {
        assert_eq!(classify(&soniox_error(code, "words")), ended, "{code}");
    }
}

#[test]
fn soniox_is_kept_alive_and_ended_with_its_own_frames() {
    assert_eq!(serde_json::from_str::<Value>(SONIOX_KEEPALIVE).unwrap(), json!({"type": "keepalive"}));
    assert_eq!(SONIOX_END_OF_AUDIO, "", "an empty frame ends the audio");
}

#[test]
fn soniox_closes_the_line_exactly_at_end_and_the_words_after_it_start_the_next() {
    let mut lines = SonioxLines::default();
    assert_eq!(
        lines.take(
            r#"{"tokens": [{"text": "Hello", "start_ms": 100, "end_ms": 400, "is_final": true}, {"text": "<end>", "is_final": true},
                           {"text": "Next", "start_ms": 900, "end_ms": 1100, "is_final": true}, {"text": " one", "is_final": false}]}"#
        ),
        [final_line("Hello", 100, 400), partial("Next one")],
        "the line ends at <end>, never with the words after it"
    );
    assert_eq!(
        lines.take(r#"{"tokens": [{"text": " one", "start_ms": 1150, "end_ms": 1300, "is_final": true}, {"text": "<end>", "is_final": true}]}"#),
        [final_line("Next one", 900, 1300)],
        "the next line with its own times"
    );
    // Two lines closed in one reply, each on its own.
    assert_eq!(
        lines.take(
            r#"{"tokens": [{"text": "Yes", "start_ms": 2000, "end_ms": 2200, "is_final": true}, {"text": "<end>", "is_final": true},
                           {"text": "No", "start_ms": 2600, "end_ms": 2800, "is_final": true}, {"text": "<end>", "is_final": true}]}"#
        ),
        [final_line("Yes", 2000, 2200), final_line("No", 2600, 2800)]
    );
}

#[test]
fn soniox_translation_tokens_are_never_the_speech_stream_s() {
    let mut lines = SonioxLines::default();
    assert_eq!(
        lines.take(
            r#"{"tokens": [{"text": "Hola", "start_ms": 0, "end_ms": 300, "is_final": true, "translation_status": "original"},
                           {"text": "Hello", "is_final": true, "translation_status": "translation"}, {"text": "<end>", "is_final": true}]}"#
        ),
        [final_line("Hola", 0, 300)]
    );
}

// ---- the words behind Soniox's captions --------------------------------------------------------------------------

/// A token that is settled: text, start and end (ms), confidence, language, speaker, and what it is to a translation.
fn token(text: &str, start_ms: u64, end_ms: u64, status: &str) -> Value {
    json!({"text": text, "start_ms": start_ms, "end_ms": end_ms, "confidence": 0.98, "language": "ar", "speaker": "1", "is_final": true, "translation_status": status})
}

fn english(text: &str) -> Value {
    json!({"text": text, "confidence": 0.9, "language": "en", "is_final": true, "translation_status": "translation"})
}

fn end() -> Value {
    json!({"text": "<end>", "is_final": true})
}

fn reply(tokens: &[Value]) -> String {
    json!({"tokens": tokens}).to_string()
}

fn heard(events: &[SttEvent]) -> Vec<&HeardLine> {
    events.iter().filter_map(|event| if let SttEvent::Line(line) = event { Some(&**line) } else { None }).collect()
}

fn texts(words: &[HeardWord]) -> Vec<&str> {
    words.iter().map(|word| word.text.as_str()).collect()
}

/// What was told of the translation of each line, by the line's number: the newest text of it.
fn translations(events: &[SttEvent]) -> Vec<(u64, String, bool)> {
    let mut all: Vec<(u64, String, bool)> = Vec::new();
    for event in events {
        let (n, translation) = match event {
            SttEvent::Line(line) if line.closed => (line.n, line.translation.clone().unwrap_or_default()),
            SttEvent::Translated { line, translation } => (*line, translation.clone()),
            _ => continue,
        };
        all.retain(|(known, ..)| *known != n);
        all.push((n, translation.text, translation.whole));
    }
    all.sort();
    all
}

#[test]
fn soniox_s_words_come_right_before_their_caption_with_all_that_was_sent_about_them() {
    let mut lines = SonioxLines::new(true);
    let pieces = [
        json!({"text": "Fif", "start_ms": 100, "end_ms": 240, "confidence": 0.97, "language": "en", "speaker": "2", "is_final": true}),
        json!({"text": "teen", "start_ms": 240, "end_ms": 420, "confidence": 0.61, "language": "en", "speaker": "2", "is_final": true}),
        json!({"text": ",", "start_ms": 420, "end_ms": 430, "confidence": 0.2, "is_final": true}),
        json!({"text": " may", "start_ms": 500, "end_ms": 640, "confidence": 0.9, "is_final": false}),
    ];
    let events = lines.take(&reply(&pieces));
    let [SttEvent::Line(line), caption] = events.as_slice() else { panic!("{events:?}") };
    assert_eq!(caption, &partial("Fifteen, may"));
    assert!((line.n, line.fixed, line.closed, line.captioned) == (1, 1, false, true) && line.translation.is_none(), "{line:?}");
    let fifteen = HeardWord { text: "Fifteen,".into(), start_ms: Some(100), end_ms: Some(430), conf: Some(0.61), lang: Some("en".into()), speaker: Some("2".into()) };
    assert_eq!(line.words[0], fifteen, "as sure as its least sure letters; the comma says nothing about it");
    assert_eq!(line.words[1], HeardWord { text: "may".into(), start_ms: Some(500), end_ms: Some(640), conf: Some(0.9), ..HeardWord::default() });
    // A word that settles without a new caption is told all the same; the same reply again tells nothing.
    let mut settled = pieces[3].clone();
    settled["is_final"] = json!(true);
    let events = lines.take(&reply(&[settled]));
    assert_eq!(events, Vec::<SttEvent>::new(), "a last word may still go on, so it is not fixed yet");
    let next = json!({"text": " be", "start_ms": 700, "end_ms": 800, "is_final": true});
    let events = lines.take(&reply(&[next, end()]));
    let [SttEvent::Line(line), caption] = events.as_slice() else { panic!("{events:?}") };
    assert_eq!((caption, line.closed, line.fixed), (&final_line("Fifteen, may be", 100, 800), true, 3));
    assert_eq!(line.words[2].conf, None, "not sent: not known");
}

#[test]
fn soniox_s_words_are_never_told_by_a_stream_that_does_not_keep_them() {
    let row = reply(&[token("تمام.", 0, 400, "original"), english("Fine."), end(), token("طيب", 900, 1_000, "original")]);
    let events = SonioxLines::new(false).take(&row);
    assert_eq!(events, [final_line("تمام.", 0, 400), partial("طيب")]);
    let kept: Vec<SttEvent> = SonioxLines::new(true).take(&row).into_iter().filter(|event| !matches!(event, SttEvent::Line(_) | SttEvent::Translated { .. })).collect();
    assert_eq!(kept, events, "and the captions are the same with them");
}

#[test]
fn soniox_s_odd_fields_are_not_known_and_never_stop_a_line() {
    let odd = json!({"text": " odd", "start_ms": -5, "end_ms": "late", "confidence": 7.5, "language": "", "speaker": 3, "is_final": true});
    let empty = json!({"text": "", "start_ms": 1, "end_ms": 2, "is_final": true});
    let events = SonioxLines::new(true).take(&reply(&[empty, odd, end()]));
    let lines = heard(&events);
    assert_eq!(lines[0].words, [HeardWord { text: "odd".into(), speaker: Some("3".into()), ..HeardWord::default() }]);
    // A piece with a space inside is two words, and one that ends with a space ends its word.
    let pieces = [json!({"text": "of course ", "start_ms": 0, "end_ms": 500, "is_final": true}), json!({"text": "not", "is_final": true}), end()];
    assert_eq!(texts(&heard(&SonioxLines::new(true).take(&reply(&pieces)))[0].words), ["of", "course", "not"]);
}

#[test]
fn a_translation_that_comes_after_its_line_ended_is_that_line_s_also_while_the_next_one_speaks() {
    let start = Instant::now();
    let at = |ms: u64| start + Duration::from_millis(ms);
    let mut lines = SonioxLines::new(true);
    let mut events = lines.take_at(&reply(&[token("نقدر", 0, 300, "original"), token(" ندفع.", 300, 700, "original"), english("We can"), end()]), at(700));
    assert_eq!(translations(&events), [(1, "We can".into(), false)], "the rest of it is awaited");
    events.extend(lines.take_at(&reply(&[token("متى", 900, 1_100, "original")]), at(1_100)));
    events.extend(lines.take_at(&reply(&[english(" pay."), token(" يكون", 1_100, 1_300, "original")]), at(1_300)));
    assert_eq!(translations(&events), [(1, "We can pay.".into(), true)]);
    // It is whole: what comes now is the next line's.
    events.extend(lines.take_at(&reply(&[english("When"), token(" جاهز؟", 1_300, 1_600, "original"), english(" is it ready?"), end()]), at(1_600)));
    assert_eq!(translations(&events), [(1, "We can pay.".into(), true), (2, "When is it ready?".into(), true)]);
    assert!(heard(&events).iter().filter(|line| line.n == 2 && !line.closed && line.words.len() < 3).all(|line| line.translation.as_ref().unwrap().words.is_empty()));
}

#[test]
fn two_lines_whose_translations_are_both_late_get_their_own() {
    let start = Instant::now();
    let at = |ms: u64| start + Duration::from_millis(ms);
    let mut lines = SonioxLines::new(true);
    let mut events = lines.take_at(&reply(&[token("تمام.", 0, 400, "original"), end(), token("متى؟", 600, 900, "original"), end()]), at(900));
    events.extend(lines.take_at(&reply(&[english("Fine."), english(" When?")]), at(1_500)));
    assert_eq!(translations(&events), [(1, "Fine.".into(), true), (2, "When?".into(), true)]);
}

#[test]
fn a_line_of_two_sentences_waits_for_the_translation_of_both() {
    let start = Instant::now();
    let at = |ms: u64| start + Duration::from_millis(ms);
    let mut lines = SonioxLines::new(true);
    let said = [token("نقدر", 0, 300, "original"), token(" ندفع", 300, 600, "original"), token(" أولاً.", 600, 900, "original"), token(" تمام؟", 1_000, 1_300, "original"), end()];
    let mut events = lines.take_at(&reply(&said), at(1_300));
    events.extend(lines.take_at(&reply(&[token("متى", 1_500, 1_800, "original")]), at(1_800)));
    events.extend(lines.take_at(&reply(&[english("We can pay first."), english(" Okay?")]), at(2_000)));
    assert_eq!(translations(&events), [(1, "We can pay first. Okay?".into(), true)], "the first sentence alone is not all of it");
    // One sentence made of two: whole by its length.
    events.extend(lines.take_at(&reply(&[token(" نبدأ.", 1_800, 2_100, "original"), token(" بكرة؟", 2_200, 2_500, "original"), end(), english("When do we begin, tomorrow?")]), at(2_500)));
    assert_eq!(translations(&events)[1], (2, "When do we begin, tomorrow?".into(), true));
}

#[test]
fn a_line_that_never_gets_its_translation_does_not_take_the_next_line_s() {
    let start = Instant::now();
    let at = |ms: u64| start + Duration::from_millis(ms);
    let mut lines = SonioxLines::new(true);
    let mut events = lines.take_at(&reply(&[token("آه.", 0, 400, "original"), end()]), at(400));
    events.extend(lines.take_at(&reply(&[token("متى", 3_600, 3_900, "original"), token(" يكون", 3_900, 4_100, "original"), english("When")]), at(4_100)));
    assert_eq!(translations(&events), [(1, String::new(), true)], "nothing came for it in three seconds");
    let now = heard(&events);
    assert_eq!(now.last().unwrap().translation.as_ref().unwrap().text, "When");
    // A line that is in the reader's language already waits for nothing.
    let events = lines.take_at(&reply(&[token(" جاهز؟", 4_100, 4_400, "original"), english(" is it ready?"), end(), token("Okay.", 5_000, 5_200, "none"), end()]), at(5_200));
    assert_eq!(translations(&events), [(2, "When is it ready?".into(), true), (3, String::new(), true)]);
}

#[test]
fn a_sentence_ends_at_its_mark_not_in_a_number_or_a_title() {
    for word in ["done.", "ready?", "جاهز؟", "گے۔", "wait…", "\"done.\"", "15%."] {
        assert!(ends_a_sentence(word), "{word}");
    }
    for word in ["Mr.", "3.5", "No.", "first,", ""] {
        assert!(!ends_a_sentence(word), "{word}");
    }
}

// ---- people mix: words that were said in the reader's language already --------------------------------------------

/// What Soniox itself sent for ten mixed sentences (made up, said by a computer voice, translated into English), and the
/// line their reader should get.
const MIXED: &str = include_str!("../../../services/madad-ear/tests/streams/soniox_mixed.jsonl");

/// What stands in the translation of each line at each moment: its words, and how many of them are settled.
fn grows(events: &[SttEvent]) -> Vec<(u64, Vec<String>, usize)> {
    let told = |n: u64, translation: &HeardTranslation| (n, translation.words.iter().map(|word| word.text.clone()).collect(), translation.fixed);
    let of = |event: &SttEvent| match event {
        SttEvent::Line(line) => line.translation.as_ref().map(|translation| told(line.n, translation)),
        SttEvent::Translated { line, translation } => Some(told(*line, translation)),
        _ => None,
    };
    events.iter().filter_map(of).collect()
}

#[test]
fn a_mixed_line_keeps_the_words_that_were_in_the_readers_language_already() {
    let start = Instant::now();
    let at_ms = |ms: u64| start + Duration::from_millis(ms);
    let rows: Vec<Value> = MIXED.lines().map(|row| serde_json::from_str(row).unwrap()).collect();
    assert_eq!(rows.len(), 10);
    for row in &rows {
        let mut lines = SonioxLines::new(true);
        let mut events = Vec::new();
        for told in row["replies"].as_array().unwrap() {
            events.extend(lines.take_at(&reply(told[1].as_array().unwrap()), at_ms(told[0].as_u64().unwrap())));
        }
        let wanted = row["line"].as_str().unwrap();
        assert_eq!(translations(&events)[0], (1, wanted.to_string(), true), "{}", row["id"]);
        // What is settled stays, letter for letter: the window paints it black.
        let mut settled: Vec<String> = Vec::new();
        for (_, words, fixed) in grows(&events).into_iter().filter(|(n, ..)| *n == 1) {
            assert!(fixed >= settled.len() && words[..settled.len()] == settled, "{}: {settled:?} became {words:?}", row["id"]);
            settled = words[..fixed].to_vec();
        }
        assert_eq!(settled.join(" "), wanted, "{}", row["id"]);
    }
}

#[test]
fn words_that_need_no_translation_stand_where_they_were_said() {
    let start = Instant::now();
    let at_ms = |ms: u64| start + Duration::from_millis(ms);
    let none = |text: &str| token(text, 0, 100, "none");
    let said = |text: &str| token(text, 100, 200, "original");
    let rows = [
        // (what came, one reply after the other, and the line of the reader)
        (vec![vec![none("Shipment"), none(" today"), said(" آئے"), said(" گی۔")], vec![english("will arrive.")]], "Shipment today will arrive."),
        (vec![vec![said("نرسل"), said(" الصور،")], vec![english("We send the photos,")], vec![none(" okay"), none("?")]], "We send the photos, okay?"),
        // The engine says them once more in its next sentence.
        (vec![vec![none("The"), none(" rest"), said(" ندفعه.")], vec![english("We'll pay"), english(" the rest.")]], "We'll pay the rest."),
        // Not in the next one but in a later one: then they were said twice.
        (vec![vec![none("Today"), said(" الصور"), said(" جاهزة.")], vec![english("The photos are ready.")], vec![said(" مو"), said(" اليوم.")], vec![english(" Not today.")]], "Today The photos are ready. Not today."),
        // Only some of them: nothing may be lost.
        (vec![vec![none("Rest"), none(" tomorrow"), said(" ندفعه.")], vec![english("We'll pay the rest.")]], "Rest tomorrow We'll pay the rest."),
        // A mark alone belongs to the word before it.
        (vec![vec![said("الساعة"), said(" خمس"), none(".")], vec![english("At five.")]], "At five."),
        // All of it in the reader's language: no translation, as before.
        (vec![vec![none("Okay"), none(","), none(" perfect.")]], ""),
    ];
    for (replies, wanted) in rows {
        let mut lines = SonioxLines::new(true);
        let mut events = Vec::new();
        for (at, tokens) in (0..).zip(&replies) {
            events.extend(lines.take_at(&reply(tokens), at_ms(at * 100)));
        }
        events.extend(lines.take_at(&reply(&[end()]), at_ms(1_000)));
        assert_eq!(translations(&events), [(1, wanted.to_string(), true)]);
    }
}

#[test]
fn the_next_line_s_own_words_are_never_in_the_late_translation_of_the_line_before() {
    let start = Instant::now();
    let at_ms = |ms: u64| start + Duration::from_millis(ms);
    let mut lines = SonioxLines::new(true);
    let mut events = lines.take_at(&reply(&[token("نرسل", 0, 300, "original"), token(" الصور.", 300, 600, "original"), end()]), at_ms(600));
    events.extend(lines.take_at(&reply(&[token("Okay", 700, 900, "none"), token(" thanks.", 900, 1_100, "none")]), at_ms(1_100)));
    // Nothing of the words in the reader's language is told as a translation before one has come.
    assert!(grows(&events).iter().all(|(_, words, _)| words.is_empty()));
    events.extend(lines.take_at(&reply(&[english("We send the photos.")]), at_ms(1_200)));
    events.extend(lines.take_at(&reply(&[end()]), at_ms(1_300)));
    assert_eq!(translations(&events), [(1, "We send the photos.".into(), true), (2, String::new(), true)]);
}

#[test]
fn a_mixed_line_is_whole_when_the_words_that_need_it_are_translated() {
    let start = Instant::now();
    let at_ms = |ms: u64| start + Duration::from_millis(ms);
    // Two sentences were said, one of them in the reader's language: the line does not wait for a second translation.
    let mut lines = SonioxLines::new(true);
    let mut events = lines.take_at(&reply(&[token("Perfect.", 0, 300, "none"), token(" نرسل", 300, 500, "original"), token(" الصور.", 500, 700, "original"), end()]), at_ms(700));
    assert_eq!(translations(&events), [(1, String::new(), false)], "it waits for its translation");
    events.extend(lines.take_at(&reply(&[english("We send the photos.")]), at_ms(800)));
    assert_eq!(translations(&events), [(1, "Perfect. We send the photos.".into(), true)]);
    // The own words alone, long as they are, are not the translation of the rest.
    let mut lines = SonioxLines::new(true);
    let long = "And we talked for a long time about the new website and the photos.";
    let events = lines.take_at(&reply(&[token(long, 0, 3_000, "none"), token(" نرسلها.", 3_000, 3_500, "original"), english("We"), end()]), at_ms(3_500));
    assert_eq!(translations(&events), [(1, format!("{long} We"), false)]);
}
