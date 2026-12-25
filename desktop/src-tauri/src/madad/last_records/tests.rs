//! What every answer means. How the file lives and travels is in tests/madad_last_records.rs. All words are invented.

use super::*;

fn answer(status: u16, code: Option<&str>) -> AccountReply {
    let body = code.map_or(Value::Null, |code| json!({"code": code, "message": "no"}));
    AccountReply::from_answer(status, body, None)
}

#[test]
fn every_answer_of_the_server_deletes_the_file_or_lets_it_wait() {
    // docs/MADAD_API.md, the answers of `PUT /api/madad/calls/{session}/lines`.
    let deletes = [
        (201, None),
        (200, None),
        (403, Some("not_allowed")),
        (404, Some("session_not_found")),
        (409, Some("keep_nothing")),
        (409, Some("audio_only")),
        (413, Some("too_large")),
        (413, None),
        (422, Some("validation_failed")),
    ];
    for (status, code) in deletes {
        assert_eq!(
            after(&answer(status, code), true),
            Then::Delete,
            "{status} {code:?}"
        );
    }
    let waits = [
        (404, Some("not_found")),
        (404, None),
        (409, Some("no_captions_yet")),
        (409, None),
        (403, None),
        (429, Some("too_many_requests")),
        (500, None),
        (502, None),
        (503, Some("maintenance")),
    ];
    for (status, code) in waits {
        for same in [true, false] {
            assert_eq!(
                after(&answer(status, code), same),
                Then::Wait,
                "{status} {code:?}"
            );
        }
    }
}

#[test]
fn in_another_workspace_a_recording_that_is_not_found_is_not_gone() {
    for (status, code) in [(404, "session_not_found"), (403, "not_allowed")] {
        assert_eq!(after(&answer(status, Some(code)), false), Then::Wait);
    }
    // These say something about the recording itself, so it was found.
    for (status, code) in [
        (409, "audio_only"),
        (409, "keep_nothing"),
        (422, "validation_failed"),
    ] {
        assert_eq!(after(&answer(status, Some(code)), false), Then::Delete);
    }
}

#[test]
fn a_recording_deleted_in_the_library_takes_its_lines_with_it() {
    let source = include_str!("../../commands.rs");
    let body = |start: &str| {
        let at = source.find(start).unwrap_or_else(|| panic!("{start}"));
        &source[at..at + source[at..].find("\n}\n").unwrap()]
    };
    for (command, asks) in [
        (
            "pub async fn delete_session(",
            ".delete_session(&id).await?",
        ),
        ("pub async fn sessions_bulk(", "if action == \"delete\""),
        ("pub async fn bin_erase(", ".erase_from_bin(&id).await?"),
    ] {
        let body = body(command);
        let deleted = body
            .find(asks)
            .unwrap_or_else(|| panic!("{command} {asks}"));
        let lines = body.find("forget_call_lines(&app, ");
        assert!(lines.is_some_and(|lines| lines > deleted), "{command}");
    }
    // Free up space moves the sound only: the lines are still wanted.
    assert!(!body("pub async fn storage_free_up(").contains("forget_call_lines"));
    assert!(body("fn forget_call_lines(").contains("lines.forget(id)"));
}
