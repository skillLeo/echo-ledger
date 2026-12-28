//! Never miss a recording (Phase 1C, A4 and A5): Record now chooses between a call and the people in the room; the watchdog starts
//! a detected meeting's recording itself when it has not started after 5 seconds ("Recording started (backup)"); after
//! each call both sides are checked, and a call where the other side was never heard says "Only your voice was
//! recorded", why, and how to fix it. Pure and tested; actions.rs and detect/mod.rs act on the answers.

use crate::audio::RecordingMode;
use crate::detect::classify::SourceApp;
use crate::permissions::{Access, Kind as PermissionKind, Missing, Permissions};

/// A meeting detected this long without a recording is started by the watchdog.
pub const BACKUP_AFTER_MS: u64 = 5_000;
/// Calls shorter than this are not checked for a silent side (a call that rang out, a quick hello).
pub const CHECK_SIDES_FROM_MS: u64 = 20_000;

pub const BACKUP_TITLE: &str = "Recording started (backup)";
pub const BACKUP_BODY: &str = "A meeting was on but its recording had not started after 5 seconds, so EchoLedger started it.";

/// What Record now records.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum RecordNow {
    Stop,
    /// A meeting or call is on: call capture, both sides.
    Call(SourceApp),
    /// Nothing is on: the people in the room, several speakers, through the microphone (REC-02). A voice note is New
    /// voice note's.
    InPerson,
}

/// Record now's Source with no meeting on (REC-02): a recording in the room. The server has no Source of its own for it,
/// so it is `other`: the Library's `other` kind (its Recordings tab), which keeps the tabs adding up to All, and it is
/// transcribed with its speakers told apart (net/uploader.rs `use_case`), not as a voice note.
pub const IN_PERSON_SOURCE: &str = "other";

/// Record now (pure): stops a running recording, records the meeting on screen with both sides, else the room.
pub fn record_now(recording: bool, meeting: Option<SourceApp>) -> RecordNow {
    match (recording, meeting) {
        (true, _) => RecordNow::Stop,
        (false, Some(app)) => RecordNow::Call(app),
        (false, None) => RecordNow::InPerson,
    }
}

/// Whether a recording is a voice note spoken into the microphone (New voice note): Record now's recording in the room
/// takes the microphone alone too, but it is no voice note (REC-02), so the tray and the Dock offer no "Stop Voice Note".
pub fn is_mic_note(mode: RecordingMode, source_app: &str) -> bool {
    mode == RecordingMode::MicNote && source_app != IN_PERSON_SOURCE
}

/// What a voice note's own command does to a running recording (pure): `command` is the note it starts, the microphone's
/// (⇧⌘N, File › New Voice Note, the tray's, the Library's) or the capture of this computer's sound. It stops a note of
/// its own kind, and nothing else: a call, Record now's recording in the room or the other kind of note is refused, as N
/// refuses it, with [`STOP_FIRST`].
pub fn note_stops(command: RecordingMode, mode: RecordingMode, source_app: &str) -> bool {
    match command {
        RecordingMode::MicNote => is_mic_note(mode, source_app),
        RecordingMode::VoiceNote => mode == RecordingMode::VoiceNote,
        RecordingMode::Call => false,
    }
}

/// Whether a recording starting now counts as started by the person (pure): a call started by hand or from the Record?
/// chip, and Record now's recording in the room. After a crash such a recording waits for the person instead of following
/// the account's After each call (decision 28, `recovery::mark_by_hand`). A voice note is no call.
pub fn by_hand(mode: RecordingMode, source_app: &str, auto: bool) -> bool {
    !auto && (mode == RecordingMode::Call || (mode == RecordingMode::MicNote && source_app == IN_PERSON_SOURCE))
}

/// `recording_mode` of Record now's recording in the room (contract 2.0.0-ag): the server separates the speakers of its one
/// channel ("Speaker 1", "Speaker 2", …).
pub const IN_PERSON_MODE: &str = "in_person";

/// The `recording_mode` a recording is created with on the server (pure): "in_person" for Record now's recording in the
/// room, none (the key left out, null to the server) for anything else. An older server ignores the key.
pub fn recording_mode(mode: RecordingMode, source_app: &str) -> Option<&'static str> {
    (mode == RecordingMode::MicNote && source_app == IN_PERSON_SOURCE).then_some(IN_PERSON_MODE)
}

/// Why a voice note can't start while another recording runs (N's words, MainApp).
pub const STOP_FIRST: &str = "A recording is running. Stop it before starting a voice note.";

/// The watchdog for one meeting: fires once when the meeting has been detected for [`BACKUP_AFTER_MS`] and nothing
/// recorded it at any moment since (a recording the person stopped is never started again).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Watchdog {
    since_ms: Option<u64>,
    seen_recording: bool,
    fired: bool,
}

impl Watchdog {
    /// `detected` is the meeting auto mode would record now (none when auto mode is off or nothing qualifies).
    pub fn tick(&mut self, now_ms: u64, detected: Option<SourceApp>, recording: bool) -> Option<SourceApp> {
        let Some(app) = detected else {
            *self = Self::default();
            return None;
        };
        let since = *self.since_ms.get_or_insert(now_ms);
        self.seen_recording |= recording;
        if self.seen_recording || self.fired || now_ms.saturating_sub(since) < BACKUP_AFTER_MS {
            return None;
        }
        self.fired = true;
        Some(app)
    }
}

/// A recording that started by itself and has had no sound at all this long (its devices deliver nothing) is stopped.
/// Far longer than a headset that reconnects or a device that takes a moment to start.
pub const AUTO_NO_SOUND_STOP_MS: u64 = 2 * 60 * 1_000;

/// Whether the running recording ends now for want of any sound (pure): one that started by itself (`by_itself`: auto
/// mode or the watchdog, not the "Record?" chip) whose recorder has had no audio at all, silence included, for
/// [`AUTO_NO_SOUND_STOP_MS`], where its devices send packets in silence ([`sends_in_silence`]). `no_sound_ms` is none
/// when nothing records, it is paused, or its sound is not watched. A recording the person started keeps going: its pill
/// says no sound comes in, and Stop is theirs.
pub fn ends_for_no_sound(by_itself: bool, no_sound_ms: Option<u64>, sends_in_silence: bool) -> bool {
    by_itself && sends_in_silence && no_sound_ms.is_some_and(|ms| ms >= AUTO_NO_SOUND_STOP_MS)
}

/// Whether the recording's devices send packets while all is quiet, so that none at all means nothing comes in (pure).
/// On a Mac the microphone and the system tap both do. On Windows only the microphone does (loopback sends none while
/// nothing plays), so only while the recording takes it (`mic`) and it is neither lost (`mic_lost`) nor not allowed
/// (`mic_missing`): a call recording the other side only goes quiet on hold.
pub fn sends_in_silence(mac: bool, mic: bool, mic_lost: bool, mic_missing: bool) -> bool {
    mac || (mic && !mic_lost && !mic_missing)
}

/// A gap between two looks this long means the computer slept (Windows' clock goes on in sleep): the silence is counted
/// again from the wake.
pub const ASLEEP_AFTER_MS: u64 = 5_000;

/// The silence the no-sound stop counts (the recording ticker's, once a second): never time asleep, and never from
/// before the devices sent packets in silence again ([`sends_in_silence`]).
#[derive(Clone, Copy, Debug, Default)]
pub struct QuietCount {
    last: Option<std::time::Instant>,
    /// Counted from here: a wake, or the moment the devices send packets in silence again.
    from: Option<std::time::Instant>,
    /// Whether they did at the last look.
    sent: Option<bool>,
}

impl QuietCount {
    /// `silent_ms` as the recorder counts it, no longer than the time since the last wake or since `sends` (whether the
    /// devices send packets in silence now) turned true. A Windows microphone that comes back is said before its first
    /// packet (a Bluetooth reconnect takes seconds): the minutes it was lost are not counted against it.
    pub fn tick(&mut self, now: std::time::Instant, silent_ms: Option<u64>, sends: bool) -> Option<u64> {
        let woke = self.last.is_some_and(|last| now.saturating_duration_since(last).as_millis() as u64 > ASLEEP_AFTER_MS);
        if woke || (sends && self.sent == Some(false)) {
            self.restart(now);
        }
        self.last = Some(now);
        self.sent = Some(sends);
        let counted = self.from.map(|from| now.saturating_duration_since(from).as_millis() as u64);
        silent_ms.map(|ms| counted.map_or(ms, |counted| ms.min(counted)))
    }

    /// The silence is counted again from `now`.
    pub fn restart(&mut self, now: std::time::Instant) {
        self.from = Some(now);
    }
}

/// What the recording's notes and the start log say when the no-sound stop ends it.
pub const NO_SOUND_STOP_NOTE: &str = "Stopped by itself: no sound came in for 2 minutes";

/// What the after-call check says: a title, why, and how to fix it.
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct OneSided {
    pub title: &'static str,
    pub reason: &'static str,
    pub fix: &'static str,
}

/// The after-call check's words as the person reads them: in the window's language (core words, words::tr).
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct OneSidedWords {
    pub title: String,
    pub reason: String,
    pub fix: String,
    /// The recording it is about: dismissed, it never shows again for it; a later call with both sides heard ends it.
    pub client_ref: Option<String>,
}

impl OneSidedWords {
    pub fn for_recording(self, client_ref: &str) -> Self {
        Self { client_ref: Some(client_ref.to_string()), ..self }
    }
}

/// A call long enough to be checked where both sides were heard.
pub fn both_sides_heard(duration_ms: u64, heard: (bool, bool)) -> bool {
    duration_ms >= CHECK_SIDES_FROM_MS && heard.0 && heard.1
}

impl OneSided {
    /// Its title, reason and fix in the window's language.
    pub fn in_words(&self) -> OneSidedWords {
        OneSidedWords { title: crate::words::tr(self.title), reason: crate::words::tr(self.reason), fix: crate::words::tr(self.fix), client_ref: None }
    }
}

/// A call whose computer opened its sound late: its title with the moment, the reason, and what helps the next time.
pub const JOINED_LATE: (&str, &str, &str) = (
    "The other side was recorded from :time on",
    "Before that this computer had not opened its sound, so only your voice was recorded.",
    "If a question of this computer stands on the screen, answer it before the next call.",
);
/// Why only one side was recorded, when the computer never opened its sound.
pub const NEVER_JOINED: &str = "This computer did not open its sound during the call.";

/// What a finished call says when its other side was not there from the beginning, in the window's language; none when it was, or came
/// within the first second. Without a sound from the microphone (`mic_heard`) nobody's voice was recorded meanwhile: that is said
/// elsewhere ([`one_sided`]).
pub fn joined_late(joined: crate::audio::Joined, mic_heard: bool) -> Option<OneSidedWords> {
    use crate::audio::Joined;
    if !mic_heard {
        return None;
    }
    let (title, reason) = match joined {
        Joined::From(ms) if ms >= 1_000 => {
            let time = format!("{}:{:02}", ms / 60_000, ms / 1_000 % 60);
            (crate::words::tr_with(JOINED_LATE.0, &[("time", &time)]), JOINED_LATE.1)
        }
        Joined::NotYet => (crate::words::tr(ONLY_YOU), NEVER_JOINED),
        _ => return None,
    };
    Some(OneSidedWords { title, reason: crate::words::tr(reason), fix: crate::words::tr(JOINED_LATE.2), client_ref: None })
}

const ONLY_YOU: &str = "Only your voice was recorded";
const ONLY_THEM: &str = "Only the other side was recorded";

/// Whether the after-call check has something to say ([`one_sided`]): only then it matters what the computer allows.
pub fn is_one_sided(duration_ms: u64, heard: (bool, bool)) -> bool {
    duration_ms >= CHECK_SIDES_FROM_MS && heard.0 != heard.1
}

/// The after-call check (pure): a call of at least [`CHECK_SIDES_FROM_MS`] where one side was never heard.
/// `heard` is (this side, the other side).
pub fn one_sided(duration_ms: u64, heard: (bool, bool), permissions: &Permissions, whole_system: bool) -> Option<OneSided> {
    if duration_ms < CHECK_SIDES_FROM_MS {
        return None;
    }
    match heard {
        (true, false) if permissions.system_audio == Access::Denied => Some(OneSided {
            title: ONLY_YOU,
            reason: "EchoLedger may not record this computer's sound.",
            fix: "Allow it in System Settings → Privacy & Security → Screen & System Audio Recording, then run the Ready check on Home.",
        }),
        (true, false) if whole_system => Some(OneSided {
            title: ONLY_YOU,
            reason: "Nothing was heard from this computer's sound: the call may have played through a headset or device that is not the default output.",
            fix: "Make the device you hear calls on the default output in Sound settings, then play the test sound in Settings → Recording.",
        }),
        (true, false) => Some(OneSided {
            title: ONLY_YOU,
            reason: "Nothing was heard from the call app: the other side was muted, or the call played through another app or device.",
            fix: "Play the test sound in Settings → Recording to check the other side, and run the Ready check on Home.",
        }),
        (false, true) if permissions.microphone == Access::Denied => Some(OneSided {
            title: ONLY_THEM,
            reason: "EchoLedger may not use the microphone.",
            fix: "Allow the microphone for EchoLedger in your computer's privacy settings, then run the Ready check on Home.",
        }),
        (false, true) => Some(OneSided {
            title: ONLY_THEM,
            reason: "Your microphone was silent: it may be muted, or another microphone was used for the call.",
            fix: "Choose the microphone you speak into in Settings → Recording and try the test recording.",
        }),
        _ => None,
    }
}

/// What Record now's start says in a toast: a call's start, what it records (both sides).
pub const CALL_STARTED: &str = "Recording the call, both sides";

/// The toast once Record now has started (REC-03): only a call's says anything; with no meeting on nothing pops up, as
/// the pill and the window's live status line already say it records, and a stop says nothing. While a side of the call is
/// `missing` it says that, in the words of the pill, and never "both sides".
pub fn start_notice(plan: &RecordNow, missing: &[Missing]) -> Option<String> {
    match plan {
        RecordNow::Call(_) => {
            let said = missing.iter().find(|m| m.kind == PermissionKind::SystemAudio).or(missing.first());
            Some(said.map_or_else(|| CALL_STARTED.to_owned(), |m| m.sentence.clone()))
        }
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::time::{Duration, Instant};

    const ALLOWED: Permissions = Permissions { microphone: Access::Allowed, system_audio: Access::Allowed, screen: Access::Allowed };

    #[test]
    fn a_recording_started_by_itself_that_hears_nothing_at_all_ends_by_itself() {
        // The Mac whose capture handed over nothing: a recording that started by itself ran 46 minutes saying
        // "No sound coming in", until someone stopped it.
        let mac = sends_in_silence(true, true, false, false);
        assert!(ends_for_no_sound(true, Some(46 * 60_000), mac), "never kept going for 46 minutes");
        assert!(ends_for_no_sound(true, Some(AUTO_NO_SOUND_STOP_MS), mac));
        assert!(!ends_for_no_sound(true, Some(AUTO_NO_SOUND_STOP_MS - 1), mac), "a moment without sound is no reason");
        assert!(!ends_for_no_sound(true, None, mac), "nothing records, it is paused, or its sound is not watched");
        assert!(!ends_for_no_sound(false, Some(46 * 60_000), mac), "one the person started is theirs to stop: the pill says no sound comes in");
        // A headset that reconnects, or a device that takes a while to start, is a few seconds of nothing.
        assert!(AUTO_NO_SOUND_STOP_MS >= 10 * crate::audio::devices::NO_SOUND_AFTER.as_millis() as u64);
        // Windows with its microphone open: the microphone sends packets in silence, so none at all means nothing comes in.
        assert!(ends_for_no_sound(true, Some(AUTO_NO_SOUND_STOP_MS), sends_in_silence(false, true, false, false)));
    }

    #[test]
    fn a_windows_call_whose_microphone_is_lost_keeps_going_while_the_far_side_is_quiet() {
        // "No microphone: recording the other side only", then a waiting room or a hold: Windows' loopback sends no
        // packets while nothing plays, so minutes of none are no sign that nothing comes in.
        let lost = sends_in_silence(false, true, true, false);
        assert!(!lost);
        assert!(!ends_for_no_sound(true, Some(46 * 60_000), lost), "the rest of the meeting is still recorded");
        assert!(!sends_in_silence(false, true, false, true), "the microphone not allowed");
        assert!(!sends_in_silence(false, false, false, false), "no microphone in the recording");
        // On a Mac the tap sends packets in silence too.
        assert!(sends_in_silence(true, true, true, true));
    }

    #[test]
    fn a_windows_microphone_that_comes_back_gets_a_full_2_minutes_before_its_first_packet_counts() {
        let start = Instant::now();
        let at = |s: u64| start + Duration::from_secs(s);
        let mut count = QuietCount::default();
        // A call whose microphone was lost for 10 minutes, the far side quiet: nothing counted, nothing stopped.
        for s in 0..=600 {
            let silent = count.tick(at(s), Some(s * 1_000), false);
            assert!(!ends_for_no_sound(true, silent, false));
        }
        // The microphone is back (its notice comes before its first packet; a Bluetooth reconnect can take 10 s): the
        // recorder still counts 10 minutes without a packet, the stop counts from the return.
        for s in 601..=720 {
            let silent = count.tick(at(s), Some(s * 1_000), true);
            assert_eq!(silent, Some((s - 601) * 1_000));
            assert!(!ends_for_no_sound(true, silent, true), "{s} s");
        }
        // Still nothing a full 2 minutes after it came back: then it is nothing coming in.
        let silent = count.tick(at(721), Some(721_000), true);
        assert!(ends_for_no_sound(true, silent, true));
        // A recording that starts with its microphone open counts from its start, as before.
        let mut fresh = QuietCount::default();
        let silent = (0..=120).map(|s| fresh.tick(at(s), Some(s * 1_000), true)).last().flatten();
        assert!(ends_for_no_sound(true, silent, true));
    }

    #[test]
    fn time_asleep_is_not_counted_as_silence() {
        let start = Instant::now();
        let at = |s: u64| start + Duration::from_secs(s);
        let mut count = QuietCount::default();
        assert_eq!(count.tick(at(0), Some(0), true), Some(0));
        assert_eq!(count.tick(at(1), Some(1_000), true), Some(1_000));
        assert_eq!(count.tick(at(2), None, true), None, "nothing watched");
        // The computer slept 3 hours between two ticks (Windows' clock goes on in sleep): counted again from the wake.
        assert_eq!(count.tick(at(2 + 3 * 3_600), Some(3 * 3_600_000), true), Some(0));
        assert_eq!(count.tick(at(3 + 3 * 3_600), Some(3 * 3_600_000 + 1_000), true), Some(1_000));
        // Ticks a second or two apart are no sleep.
        let mut steady = QuietCount::default();
        for s in 0..=150 {
            assert_eq!(steady.tick(at(s), Some(s * 1_000), true), Some(s * 1_000));
        }
        // Sound coming in after the wake counts from there, as before.
        assert_eq!(count.tick(at(4 + 3 * 3_600), Some(200), true), Some(200));
    }

    #[test]
    fn record_now_records_the_meeting_on_screen_else_the_people_in_the_room() {
        assert_eq!(record_now(false, Some(SourceApp::Zoom)), RecordNow::Call(SourceApp::Zoom));
        // REC-02: not a voice note (that is New voice note's): a recording of several speakers, in person.
        assert_eq!(record_now(false, None), RecordNow::InPerson);
        assert_eq!(record_now(true, Some(SourceApp::Zoom)), RecordNow::Stop, "pressed again, it stops");
    }

    #[test]
    fn a_recording_in_the_room_is_no_voice_note_though_both_use_the_microphone_alone() {
        assert!(is_mic_note(RecordingMode::MicNote, "voice_note"), "New voice note");
        assert!(!is_mic_note(RecordingMode::MicNote, IN_PERSON_SOURCE), "Record now with no meeting on");
        assert!(!is_mic_note(RecordingMode::Call, "zoom"));
        assert!(!is_mic_note(RecordingMode::VoiceNote, "voice_note"), "a voice note playing on this computer is captured, not spoken");
        // The server has no Source of its own for it: `other`, the Library's `other` kind, so the tabs still add up.
        assert_eq!(IN_PERSON_SOURCE, "other");
    }

    #[test]
    fn only_record_now_s_recording_in_the_room_is_created_in_person() {
        assert_eq!(recording_mode(RecordingMode::MicNote, IN_PERSON_SOURCE), Some("in_person"));
        assert_eq!(recording_mode(RecordingMode::MicNote, "voice_note"), None, "a voice note: one voice");
        assert_eq!(recording_mode(RecordingMode::Call, "other"), None, "a call with no app named: two channels, Me and Client");
        assert_eq!(recording_mode(RecordingMode::Call, "zoom"), None);
        assert_eq!(recording_mode(RecordingMode::VoiceNote, "voice_note"), None);
    }

    #[test]
    fn a_voice_note_s_command_stops_a_voice_note_and_never_a_recording_in_the_room_or_a_call() {
        use RecordingMode::{Call, MicNote, VoiceNote};
        assert!(note_stops(MicNote, MicNote, "voice_note"), "New voice note, pressed again");
        assert!(note_stops(VoiceNote, VoiceNote, "voice_note"), "the voice note of the sound playing here");
        for command in [MicNote, VoiceNote] {
            assert!(!note_stops(command, MicNote, IN_PERSON_SOURCE), "Record now's recording in the room");
            assert!(!note_stops(command, Call, "zoom"), "a call");
        }
        // Each command stops only its own kind of note: ⇧⌘N (the microphone) never stops a capture of this computer's
        // sound, as N refuses it, and the capture's command never stops a note spoken into the microphone.
        assert!(!note_stops(MicNote, VoiceNote, "voice_note"));
        assert!(!note_stops(VoiceNote, MicNote, "voice_note"));
        assert_eq!(STOP_FIRST, "A recording is running. Stop it before starting a voice note.");
    }

    #[test]
    fn a_call_and_the_recording_in_the_room_started_by_the_person_wait_for_them_after_a_crash() {
        use RecordingMode::{Call, MicNote, VoiceNote};
        assert!(by_hand(Call, "zoom", false), "Record now on a meeting, or the Record? chip");
        assert!(!by_hand(Call, "zoom", true), "auto mode's start follows the account's After each call");
        assert!(by_hand(MicNote, IN_PERSON_SOURCE, false), "Record now with no meeting: decision 28 too");
        assert!(!by_hand(MicNote, "voice_note", false), "a voice note is no call");
        assert!(!by_hand(VoiceNote, "voice_note", false));
    }

    #[test]
    fn the_watchdog_starts_a_meeting_that_did_not_start_after_5_seconds_once() {
        let mut dog = Watchdog::default();
        assert_eq!(dog.tick(0, Some(SourceApp::GoogleMeet), false), None);
        assert_eq!(dog.tick(4_000, Some(SourceApp::GoogleMeet), false), None);
        assert_eq!(dog.tick(5_000, Some(SourceApp::GoogleMeet), false), Some(SourceApp::GoogleMeet));
        assert_eq!(dog.tick(6_000, Some(SourceApp::GoogleMeet), false), None, "once per meeting");
        assert_eq!(dog.tick(7_000, None, false), None);
        assert_eq!(dog.tick(8_000, Some(SourceApp::Zoom), false), None, "a new meeting starts its own 5 seconds");
        assert_eq!(dog.tick(13_000, Some(SourceApp::Zoom), false), Some(SourceApp::Zoom));
    }

    #[test]
    fn the_watchdog_leaves_a_recording_alone_and_never_restarts_one_the_person_stopped() {
        let mut dog = Watchdog::default();
        dog.tick(0, Some(SourceApp::MicrosoftTeams), false);
        assert_eq!(dog.tick(3_000, Some(SourceApp::MicrosoftTeams), true), None, "started normally");
        assert_eq!(dog.tick(9_000, Some(SourceApp::MicrosoftTeams), false), None, "stopped by the person: stays stopped");
    }

    #[test]
    fn only_your_voice_says_why_and_how_to_fix_it() {
        let said = one_sided(60_000, (true, false), &ALLOWED, false).unwrap();
        assert_eq!(said.title, "Only your voice was recorded");
        assert!(said.reason.contains("call app"));
        let denied = Permissions { system_audio: Access::Denied, ..ALLOWED };
        assert!(one_sided(60_000, (true, false), &denied, false).unwrap().fix.contains("Screen & System Audio Recording"));
        assert!(one_sided(60_000, (true, false), &ALLOWED, true).unwrap().fix.contains("default output"));
        assert_eq!(one_sided(60_000, (false, true), &ALLOWED, false).unwrap().title, "Only the other side was recorded");
    }

    #[test]
    fn a_one_sided_call_is_said_in_the_window_s_language() {
        // Every title, reason and fix is a core word (coreWords.json, with its Urdu), and the call's check says them
        // through tr (REC-01 follow-up).
        let denied = |system_audio, microphone| Permissions { system_audio, microphone, ..ALLOWED };
        let said = [
            one_sided(60_000, (true, false), &denied(Access::Denied, Access::Allowed), false),
            one_sided(60_000, (true, false), &ALLOWED, true),
            one_sided(60_000, (true, false), &ALLOWED, false),
            one_sided(60_000, (false, true), &denied(Access::Allowed, Access::Denied), false),
            one_sided(60_000, (false, true), &ALLOWED, false),
        ]
        .map(Option::unwrap);
        let known = crate::words::known();
        for line in said.iter().flat_map(|s| [s.title, s.reason, s.fix]) {
            assert!(known.iter().any(|k| k == line), "{line:?} is not in src/i18n/coreWords.json");
        }
        let words = said[0].in_words();
        assert_eq!((words.title.as_str(), words.fix.as_str()), (said[0].title, said[0].fix), "English as written with no window's words");
        let actions = include_str!("actions.rs").split("#[cfg(test)]").next().unwrap();
        let check = &actions[actions.find("fn check_sides(").unwrap()..];
        let check = &check[..check.find("\n}\n").unwrap()];
        assert!(check.contains(".in_words()") && check.contains("&words.title"), "{check}");
    }

    #[test]
    fn the_fixes_send_the_person_to_home_by_its_one_name() {
        // REC-04: the Record page is Home. Every one-sided fix that sends the person to the Ready check says Home.
        let denied = |system_audio, microphone| Permissions { system_audio, microphone, ..ALLOWED };
        let fixes = [
            one_sided(60_000, (true, false), &denied(Access::Denied, Access::Allowed), false),
            one_sided(60_000, (true, false), &ALLOWED, true),
            one_sided(60_000, (true, false), &ALLOWED, false),
            one_sided(60_000, (false, true), &denied(Access::Allowed, Access::Denied), false),
            one_sided(60_000, (false, true), &ALLOWED, false),
        ]
        .map(|said| said.unwrap().fix);
        assert!(fixes.iter().all(|fix| !fix.contains("Record page")), "{fixes:?}");
        assert_eq!(fixes.iter().filter(|fix| fix.contains("run the Ready check on Home")).count(), 3, "{fixes:?}");
    }

    #[test]
    fn only_your_voice_names_its_recording_and_a_later_call_heard_on_both_sides_ends_it() {
        let said = one_sided(60_000, (true, false), &ALLOWED, false).expect("one-sided").in_words().for_recording("rec-1");
        assert_eq!(said.client_ref.as_deref(), Some("rec-1"));
        let json = serde_json::to_value(&said).unwrap();
        assert_eq!(json["clientRef"], "rec-1", "the window keeps a dismissal per recording");
        assert!(both_sides_heard(60_000, (true, true)));
        assert!(!both_sides_heard(60_000, (true, false)), "one side only: the notice stays");
        assert!(!both_sides_heard(5_000, (true, true)), "too short to tell: nothing ends");
        let actions = include_str!("actions.rs");
        let check = &actions[actions.find("fn check_sides(").unwrap()..];
        let check = &check[..check.find("\n}\n").unwrap()];
        assert!(check.contains("both_sides_heard(duration_ms, heard)") && check.contains("\"capture:both_sides\""));
        assert!(check.contains(".for_recording(client_ref)"));
    }

    #[test]
    fn what_the_computer_allows_is_asked_only_for_the_words_and_never_between_a_stop_and_the_filing() {
        for heard in [(true, true), (true, false), (false, true), (false, false)] {
            for ms in [10_000, 60_000] {
                assert_eq!(is_one_sided(ms, heard), one_sided(ms, heard, &ALLOWED, false).is_some(), "{heard:?} {ms}");
            }
        }
        // Without its answer the words name no permission.
        assert_eq!(one_sided(60_000, (true, false), &Permissions::UNSAID, false).unwrap().reason, one_sided(60_000, (true, false), &ALLOWED, false).unwrap().reason);
        let actions = include_str!("actions.rs").split("#[cfg(test)]").next().unwrap();
        let of = |start: &str| {
            let from = &actions[actions.find(start).unwrap()..];
            &from[..from.find("\n}\n").unwrap()]
        };
        // A Mac whose service hangs kept a stop waiting for ever here: the files were written, and nobody filed them.
        let check = of("fn check_sides(");
        let beside = check.find("tauri::async_runtime::spawn_blocking(move || {").unwrap();
        assert!(check.find("is_one_sided(duration_ms, heard)").unwrap() < beside && beside < check.find("permissions").unwrap(), "{check}");
        assert!(!of("async fn end_capture_with(").contains("permissions") && !of("fn decide_finished(").contains("permissions"));
        // Nobody in there asks without a limit, and every look is up to date without an answer too.
        assert!(!actions.contains("permissions_now("));
        assert!(of("fn read_recording_permissions(").contains("look_at_missing(") && of("fn system_side_changed(").contains("look_at_missing(&state);"));
        for looks in ["fn missing_now(", "fn look_at_missing("] {
            assert!(of(looks).contains("state.permissions_in_time();") && of(looks).contains("crate::permissions::missing_in(") && of(looks).contains(".warning()"), "{looks}");
        }
    }

    #[test]
    fn a_call_whose_other_side_joined_late_says_from_when() {
        use crate::audio::Joined;
        assert_eq!(joined_late(Joined::InTime, true), None);
        assert_eq!(joined_late(Joined::From(999), true), None, "nobody misses that");
        let late = joined_late(Joined::From(83_400), true).unwrap();
        assert_eq!((late.title.as_str(), late.reason.as_str()), ("The other side was recorded from 1:23 on", JOINED_LATE.1));
        let never = joined_late(Joined::NotYet, true).unwrap();
        assert_eq!((never.title.as_str(), never.reason.as_str()), (ONLY_YOU, NEVER_JOINED));
        assert_eq!(never.for_recording("rec-1").client_ref.as_deref(), Some("rec-1"));
        // The microphone was off as well: "only your voice was recorded" would not be true.
        assert_eq!((joined_late(Joined::NotYet, false), joined_late(Joined::From(83_400), false)), (None, None));
    }

    #[test]
    fn a_call_with_both_sides_or_a_short_one_says_nothing() {
        assert_eq!(one_sided(60_000, (true, true), &ALLOWED, false), None);
        assert_eq!(one_sided(10_000, (true, false), &ALLOWED, false), None);
        assert_eq!(one_sided(60_000, (false, false), &ALLOWED, false), None, "nothing at all is the silent-recording message's");
    }

    /// REC-03: Record now with no meeting on pops nothing up (the pill, and the window's live status line for a screen
    /// reader, say it records); only a call's start says what it records, both sides. Stopping says nothing either.
    #[test]
    fn record_now_says_only_a_call_s_start() {
        assert_eq!(start_notice(&record_now(false, Some(SourceApp::Zoom)), &[]).as_deref(), Some(CALL_STARTED));
        assert_eq!(CALL_STARTED, "Recording the call, both sides");
        assert_eq!(start_notice(&record_now(false, None), &[]), None, "no meeting on: nothing pops up");
        // A side that is not there is never called recorded: the words of the pill come instead.
        let missing = |found, sentence| crate::permissions::missing_with(RecordingMode::Call, &ALLOWED, Some((found, sentence)));
        for (found, sentence) in [(crate::permissions::OtherSide::NotYet, crate::permissions::SYSTEM_NOT_YET), (crate::permissions::OtherSide::Permission, crate::permissions::SYSTEM_NOT_RECORDED)] {
            let said = start_notice(&record_now(false, Some(SourceApp::Zoom)), &missing(found, sentence));
            assert_eq!(said.as_deref(), Some(sentence));
        }
        let no_microphone = crate::permissions::missing_with(RecordingMode::Call, &Permissions { microphone: Access::Denied, ..ALLOWED }, None);
        assert_eq!(start_notice(&record_now(false, Some(SourceApp::Zoom)), &no_microphone), Some(no_microphone[0].sentence.clone()));
        // It is what the running recording misses, looked at in the moment it is said.
        let now = include_str!("actions.rs");
        assert!(now.contains("start_notice(&plan, &missing_now(&state))"));
        // Nor when this computer does not say what it allows: what the recording itself has just found is enough.
        let unsaid = crate::permissions::missing_in(RecordingMode::Call, None, &[], Some((crate::permissions::OtherSide::NotYet, crate::permissions::SYSTEM_NOT_YET)));
        assert_eq!(start_notice(&record_now(false, Some(SourceApp::Zoom)), &unsaid).as_deref(), Some(crate::permissions::SYSTEM_NOT_YET));
        assert_eq!(start_notice(&record_now(true, Some(SourceApp::Zoom)), &[]), None, "pressed again, it stops in silence");
    }
}
