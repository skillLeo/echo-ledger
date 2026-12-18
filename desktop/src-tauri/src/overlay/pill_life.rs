//! One pill, one recording: the recording controls belong to the recording that runs now and to nothing else. They
//! close when it ends (Stop, Stop and delete, Quit), when its writer stops by itself (the watchdog), and at start when
//! nothing records; a call that starts during a voice note, or during Record now's recording in the room, saves it and
//! carries on in the same pill. The decisions are pure and tested here; actions.rs and overlay/mod.rs act on them.

use crate::audio::RecordingMode;

/// What the pill says for a moment after the voice note it showed was saved for a call that started.
pub const NOTE_SAVED: &str = "Voice note saved";

/// The same for Record now's recording in the room (REC-02): a Recording, never a voice note.
pub const RECORDING_SAVED: &str = "Recording saved";

/// What the pill says once the recording a call took over was saved (pure), in English (`words::tr` says it in the
/// window's language): a recording in the room is a Recording, anything else a voice note.
pub fn saved_notice(mode: RecordingMode, source_app: &str) -> &'static str {
    if crate::call_guard::recording_mode(mode, source_app).is_some() { RECORDING_SAVED } else { NOTE_SAVED }
}

/// What the pill says as it closes when Stop ended a recording that heard nothing (pure), in English (`words::tr` says it
/// in the window's language): no sound came in, or (`withheld`) the system gave only exact silence (D-168).
pub fn nothing_recorded(withheld: bool) -> &'static str {
    if withheld {
        "Nothing was recorded: your computer gave only silence. Allow EchoLedger in System Settings."
    } else {
        "Nothing was recorded: no sound came in. Check the microphone."
    }
}

/// How long "Recording stopped · saved 0:12" stays before the pill closes.
pub const STOPPED_NOTICE_MS: u64 = 5_000;

/// The line a recording cut off by a problem is kept with (in its folder's notes and on its waiting row).
pub const RECOVERED_NOTE: &str = "Recovered after a problem";

/// What a call or meeting that starts does to what is recording now: one recording at a time.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum CallStart {
    /// Nothing records: the call starts.
    Start,
    /// A voice note, or Record now's recording in the room, records: it is saved first (kept as Stop keeps it), then the
    /// call starts in the same pill.
    SaveNoteFirst,
    /// A call already records: nothing changes.
    AlreadyRecording,
}

/// What a call that starts does now (pure), from the mode of the recording running (none when nothing records).
pub fn call_start(recording: Option<RecordingMode>) -> CallStart {
    match recording {
        None => CallStart::Start,
        Some(RecordingMode::Call) => CallStart::AlreadyRecording,
        Some(RecordingMode::VoiceNote | RecordingMode::MicNote) => CallStart::SaveNoteFirst,
    }
}

/// What happens to the pill when a recording's capture ends.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum PillAfter {
    /// It closes with the recording (Stop, Stop and delete, Quit, a problem).
    Close,
    /// Another recording starts in it at once (a voice note saved for a call): it stays up.
    Stay,
}

/// Whether the pill must close now (pure): it is up, or asked for, while nothing records. At start, and whenever the
/// pill's own watchdog asks the core.
pub fn orphaned(recording: bool, pill_up: bool) -> bool {
    pill_up && !recording
}

/// "0:12", "1:40", "1:02:33" (pure): the time format of the pill's timer.
pub fn clock(ms: u64) -> String {
    let seconds = ms / 1000;
    let (h, m, s) = (seconds / 3600, seconds / 60 % 60, seconds % 60);
    if h > 0 { format!("{h}:{m:02}:{s:02}") } else { format!("{m}:{s:02}") }
}

/// "Recording stopped · saved 0:12" (pure): what the pill says for [`STOPPED_NOTICE_MS`] when the recording stopped by
/// itself.
pub fn stopped_line(elapsed_ms: u64) -> String {
    format!("Recording stopped · saved {}", clock(elapsed_ms))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_call_starting_during_a_voice_note_saves_the_note_first() {
        assert_eq!(call_start(Some(RecordingMode::MicNote)), CallStart::SaveNoteFirst, "a note into the microphone");
        assert_eq!(call_start(Some(RecordingMode::VoiceNote)), CallStart::SaveNoteFirst, "a note of this computer's sound");
    }

    #[test]
    fn a_call_starting_during_a_recording_in_the_room_saves_it_first_and_names_it_a_recording() {
        // Record now's recording in the room (REC-02) is handed over as a voice note is (one recording at a time): it
        // is kept as Stop keeps it, the call starts in the same pill, which says it was a Recording, never a voice note.
        assert_eq!(call_start(Some(RecordingMode::MicNote)), CallStart::SaveNoteFirst, "the microphone alone, handed over");
        assert_eq!(saved_notice(RecordingMode::MicNote, crate::call_guard::IN_PERSON_SOURCE), "Recording saved");
        assert_eq!(saved_notice(RecordingMode::MicNote, "voice_note"), "Voice note saved", "New voice note's");
        assert_eq!(saved_notice(RecordingMode::VoiceNote, "voice_note"), "Voice note saved", "this computer's sound");
    }

    #[test]
    fn a_call_starting_during_a_call_changes_nothing_and_one_with_nothing_recording_starts() {
        assert_eq!(call_start(Some(RecordingMode::Call)), CallStart::AlreadyRecording, "one recording at a time");
        assert_eq!(call_start(None), CallStart::Start);
    }

    #[test]
    fn a_pill_with_no_recording_closes_and_one_with_a_recording_stays() {
        assert!(orphaned(false, true), "a pill left with nothing recording closes");
        assert!(!orphaned(true, true), "the live recording's pill stays");
        assert!(!orphaned(false, false) && !orphaned(true, false), "no pill: nothing to close");
    }

    #[test]
    fn the_stopped_line_uses_the_pill_s_time_format() {
        assert_eq!(stopped_line(12_400), "Recording stopped · saved 0:12");
        assert_eq!(stopped_line(100_000), "Recording stopped · saved 1:40");
        assert_eq!(stopped_line(3_753_000), "Recording stopped · saved 1:02:33");
        assert_eq!(clock(0), "0:00");
        assert_eq!(STOPPED_NOTICE_MS, 5_000);
    }

    #[test]
    fn a_stopped_recording_with_no_sound_is_said_on_the_pill_in_plain_words_english_and_urdu() {
        // Stop on a voice note that heard nothing: it is not kept (the server would refuse it), and the pill, where Stop
        // was pressed, says so instead of going without a word.
        assert_eq!(nothing_recorded(false), "Nothing was recorded: no sound came in. Check the microphone.");
        assert_eq!(nothing_recorded(true), "Nothing was recorded: your computer gave only silence. Allow EchoLedger in System Settings.");
        let core_words = include_str!("../../../src/i18n/coreWords.json");
        let urdu = include_str!("../../../src/i18n/ur.json");
        for line in [nothing_recorded(false), nothing_recorded(true)] {
            assert!(core_words.contains(&format!("\"{line}\"")), "a core word: {line}");
            assert!(urdu.contains(&format!("\"{line}\": \"")), "with its Urdu: {line}");
        }
    }

}
