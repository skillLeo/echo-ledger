//! What shows during a call: the call window, or the small bar that says the recording goes on without it. Pure: what
//! happened comes in, what shows comes out (`overlay::call` does it).
//!
//! Closing the window never touches the recording. Nothing in this folder can stop, pause or start one; only the Stop
//! button's own command does.

use std::time::Duration;

use serde::{Deserialize, Serialize};

/// The recording, as `recording:state` tells it every second.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Recording {
    #[default]
    Off,
    On,
    Paused,
}

/// Why the small bar stands there instead of the window.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Why {
    /// The person closed the window.
    Closed,
    /// Its page failed too often (`crash::FAILURES`).
    Failed,
    /// The person does not want it for this call (`CallWindowOpens`) and has not opened it: the bar reads as for a closed one,
    /// and the captions have their own window, as without this one.
    #[serde(rename = "closed")]
    NotWanted,
    /// The window is asked for and has no page: it is on its way ([`Call::bar_now`]). Never in [`Shows`].
    Away,
}

/// A window that has had no page for this long has the small bar in its place. A page that is lost on a computer with time to
/// spare is back before, and a bar that comes and goes is worse than none.
pub const AWAY_AFTER: Duration = Duration::from_secs(3);

/// What is on the screen.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub enum Shows {
    #[default]
    Nothing,
    Window,
    Bar(Why),
}

/// What happened.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Event {
    Recording(Recording),
    /// The same, for somebody who does not want the window for this call (`CallWindowOpens`): one that starts has the small
    /// bar at once. The window came all the same if it had to ask "Everybody said yes".
    Quietly(Recording),
    /// The X, or the Mac's red or yellow button.
    Close,
    /// "Open again" on the bar, or any other way the window is asked for.
    Open,
    /// The page was given up (`crash::Step::GiveUp`).
    Failed,
    /// The account that was signed in here goes, and another one may come: a window no call is recorded for goes with it. It
    /// shows that account's page before a call, or its last call. The window of a call that is recorded goes as that ends.
    SignInEnds,
    /// The window's switch went off (`super::FLAG`): both windows go, whatever is recorded.
    TurnedOff,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Call {
    pub recording: Recording,
    pub shows: Shows,
    /// The sign-in it began in has ended ([`Event::SignInEnds`]).
    pub signed_out: bool,
}

/// What the small bar's page draws ("Window closed. Recording continues." with a red dot, "Window closed. Recording is
/// paused." with an amber one).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct BarNews {
    pub paused: bool,
    pub why: Why,
}

impl Call {
    /// The call after `event`.
    pub fn after(self, event: Event) -> Self {
        let Self { recording, shows, signed_out } = self;
        match event {
            // A call starts: its window, whatever was left from the one before.
            Event::Recording(now) if recording == Recording::Off && now != Recording::Off => Self { recording: now, shows: Shows::Window, signed_out: false },
            Event::Quietly(now) if recording == Recording::Off && now != Recording::Off => Self { recording: now, shows: Shows::Bar(Why::NotWanted), signed_out: false },
            Event::Quietly(now) => self.after(Event::Recording(now)),
            // It ended: there is nothing left for the bar to say. An open window stays, for what comes after the call.
            Event::Recording(Recording::Off) if signed_out || shows != Shows::Window => Self::default(),
            Event::Recording(now) => Self { recording: now, ..self },
            Event::Open => Self { shows: Shows::Window, ..self },
            Event::Close => self.without_window(Why::Closed),
            Event::Failed => self.without_window(Why::Failed),
            Event::SignInEnds if recording != Recording::Off => Self { signed_out: true, ..self },
            Event::SignInEnds | Event::TurnedOff => Self::default(),
        }
    }

    /// The window goes: during a call the bar comes, before and after one nothing does.
    fn without_window(self, why: Why) -> Self {
        let shows = match self.shows {
            Shows::Window if self.recording != Recording::Off => Shows::Bar(why),
            Shows::Window => Shows::Nothing,
            other => other,
        };
        Self { shows, ..self }
    }

    pub fn bar(self) -> Option<BarNews> {
        match self.shows {
            Shows::Bar(why) => Some(BarNews { paused: self.recording == Recording::Paused, why }),
            Shows::Nothing | Shows::Window => None,
        }
    }

    /// The small bar as it is to be now (pure): [`Self::bar`], and during a call also in the place of a window that is to show
    /// and has no page. `drawn`: it has one. `stood`: the bar stood there until now, and stays until the window is there; else it
    /// comes once the window has been `away` for [`AWAY_AFTER`].
    pub fn bar_now(self, drawn: bool, stood: bool, away: Duration) -> Option<BarNews> {
        let in_its_place = self.recording != Recording::Off && self.shows == Shows::Window && !drawn && (stood || away >= AWAY_AFTER);
        self.bar().or_else(|| in_its_place.then_some(BarNews { paused: self.recording == Recording::Paused, why: Why::Away }))
    }
}

/// Whether the window comes in front of the others with this (pure): a call starts, or it is asked for or comes back. Not
/// kept on top it may stand behind the meeting, where only this brings it out again. It never takes the keyboard.
pub fn comes_in_front(before: Call, event: Event, after: Call) -> bool {
    let starts = before.recording == Recording::Off && after.recording != Recording::Off;
    after.shows == Shows::Window && (event == Event::Open || starts || before.shows != Shows::Window)
}

/// The part of `recording:state` read here.
#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
struct Told {
    active: bool,
    #[serde(default)]
    paused: bool,
    #[serde(default)]
    mode: Option<crate::audio::RecordingMode>,
    /// A voice note is being saved because a call starts: the call's own state follows.
    #[serde(default)]
    switching: bool,
    #[serde(default)]
    elapsed_ms: u64,
}

/// What a `recording:state` payload says of a call, and how long that has been recorded. A voice note, played or spoken,
/// is no call: it never opens this window. None for a payload that cannot be read or says nothing yet: then everything
/// stays as it is.
pub fn heard(payload: &str) -> Option<(Recording, u64)> {
    let told: Told = serde_json::from_str(payload).ok()?;
    if told.switching {
        return None;
    }
    let recording = match (told.active && told.mode == Some(crate::audio::RecordingMode::Call), told.paused) {
        (false, _) => Recording::Off,
        (true, false) => Recording::On,
        (true, true) => Recording::Paused,
    };
    Some((recording, told.elapsed_ms))
}

/// The recording a `recording:state` payload is about (its client ref, the name of its folder).
pub fn recording_id(payload: &str) -> Option<String> {
    #[derive(Deserialize)]
    #[serde(rename_all = "camelCase")]
    struct Told {
        recording_id: Option<String>,
    }
    serde_json::from_str::<Told>(payload).ok()?.recording_id
}

/// A call first heard of when it has run for this long began before anybody listened here.
const BEGAN_BEFORE_MS: u64 = 5_000;

/// Whether the first thing heard after the switch went on counts (pure). A call that runs already does not: the window
/// comes with the next one, never in the middle of a call.
pub fn counts_as_first((recording, elapsed_ms): (Recording, u64)) -> bool {
    recording == Recording::Off || elapsed_ms < BEGAN_BEFORE_MS
}

#[cfg(test)]
mod tests {
    use super::*;

    fn play(events: &[Event]) -> Call {
        events.iter().fold(Call::default(), |call, event| call.after(*event))
    }

    const START: Event = Event::Recording(Recording::On);
    const PAUSE: Event = Event::Recording(Recording::Paused);
    const END: Event = Event::Recording(Recording::Off);

    #[test]
    fn a_call_opens_the_window_and_the_x_leaves_the_bar() {
        assert_eq!(play(&[]).shows, Shows::Nothing);
        assert_eq!(play(&[START]).shows, Shows::Window);
        let closed = play(&[START, Event::Close]);
        assert_eq!(closed.shows, Shows::Bar(Why::Closed));
        assert_eq!(closed.recording, Recording::On, "the recording goes on");
        assert_eq!(closed.bar(), Some(BarNews { paused: false, why: Why::Closed }));
        assert_eq!(play(&[START, Event::Close, Event::Open]).shows, Shows::Window);
        assert_eq!(play(&[START, Event::Close, Event::Open]).bar(), None);
    }

    #[test]
    fn a_window_without_its_page_has_the_bar_in_its_place_until_it_is_there() {
        let long = Duration::from_secs(3 * 3600);
        let away = |paused| Some(BarNews { paused, why: Why::Away });
        let open = play(&[START]);
        // It comes only once the window has been away for a while: a page that is back at once shows no bar.
        assert_eq!([0, 2_999, 3_000, 60_000].map(|ms| open.bar_now(false, false, Duration::from_millis(ms))), [None, None, away(false), away(false)]);
        assert_eq!(open.after(PAUSE).bar_now(false, false, long), away(true), "paused goes first");
        // The window is there: no bar, whatever was before.
        assert_eq!(open.bar_now(true, true, long), None);
        // "Open again" on a window that has to load its page: the bar stays, or there would be nothing at all.
        let opened = play(&[START, Event::Failed, Event::Open]);
        assert_eq!(opened.bar_now(false, true, Duration::ZERO), away(false));
        assert_eq!(opened.bar_now(true, true, Duration::ZERO), None);
        // The bar for a window that is closed or given up says what it always said.
        for ended in [Event::Close, Event::Failed] {
            let call = play(&[START, ended]);
            for (drawn, stood) in [(true, true), (false, true), (true, false), (false, false)] {
                assert_eq!(call.bar_now(drawn, stood, long), call.bar(), "{ended:?}");
            }
        }
        // Nothing is recorded: no bar says that a recording goes on.
        assert_eq!(play(&[Event::Open]).bar_now(false, true, long), None);
        assert_eq!(play(&[START, END]).bar_now(false, true, long), None);
        assert_eq!(Call::default().bar_now(false, true, long), None);
        assert_eq!(serde_json::to_value(away(false)).unwrap(), serde_json::json!({ "paused": false, "why": "away" }));
    }

    #[test]
    fn a_closed_window_stays_closed_while_the_recording_is_told_every_second() {
        let mut call = play(&[START, Event::Close]);
        for _ in 0..3 * 3600 {
            call = call.after(START);
        }
        assert_eq!(call.shows, Shows::Bar(Why::Closed));
        // Paused and back: the bar changes its words, the window does not come by itself.
        assert_eq!(call.after(PAUSE).bar(), Some(BarNews { paused: true, why: Why::Closed }));
        assert_eq!(call.after(PAUSE).after(START).shows, Shows::Bar(Why::Closed));
    }

    #[test]
    fn a_call_the_window_is_not_wanted_for_has_the_bar_at_once_and_one_click_opens_it() {
        let quiet = Event::Quietly(Recording::On);
        // With and without the question before it, which had the window open.
        for before in [&[][..], &[Event::Open], &[START, END]] {
            let call = play(before).after(quiet);
            assert_eq!((call.recording, call.bar()), (Recording::On, Some(BarNews { paused: false, why: Why::NotWanted })), "{before:?}");
            assert!(!comes_in_front(play(before), quiet, call), "{before:?}");
        }
        // It is told every second: the window the person opened stays open, and the bar of one they closed stays.
        let opened = play(&[quiet, Event::Open]);
        assert_eq!(opened.shows, Shows::Window);
        assert_eq!(opened.after(quiet).after(Event::Quietly(Recording::Paused)).shows, Shows::Window);
        assert_eq!(opened.after(Event::Close).after(quiet).shows, Shows::Bar(Why::Closed));
        assert_eq!(play(&[quiet, Event::Quietly(Recording::Paused)]).bar(), Some(BarNews { paused: true, why: Why::NotWanted }));
        // The page of the bar knows two reasons, and this one is no third.
        let told = |why| serde_json::to_string(&BarNews { paused: false, why }).unwrap();
        assert_eq!(told(Why::NotWanted), told(Why::Closed));
        // The call ends as every other one does.
        assert_eq!(play(&[quiet, Event::Quietly(Recording::Off)]), Call::default());
        assert_eq!(opened.after(Event::Quietly(Recording::Off)).shows, Shows::Window);
    }

    #[test]
    fn before_and_after_a_call_the_x_leaves_nothing() {
        assert_eq!(play(&[Event::Open, Event::Close]).shows, Shows::Nothing);
        assert_eq!(play(&[START, END]).shows, Shows::Window, "an open window stays after the call");
        assert_eq!(play(&[START, END, Event::Close]).shows, Shows::Nothing);
        assert_eq!(play(&[START, Event::Close, END]).shows, Shows::Nothing, "no bar without a recording");
        assert_eq!(play(&[START, Event::Close, END, START]).shows, Shows::Window, "the next call has its window again");
        assert_eq!(play(&[Event::Open, START]).shows, Shows::Window);
    }

    #[test]
    fn a_window_no_call_is_recorded_for_goes_with_the_sign_in() {
        for before in [&[][..], &[Event::Open], &[START, END], &[START, Event::Close, END]] {
            assert_eq!(play(before).after(Event::SignInEnds), Call::default(), "{before:?}");
        }
        // A call that is recorded goes on, and so does what shows of it. As it ends, nothing of it is left for the next account.
        for before in [&[START][..], &[START, PAUSE], &[START, Event::Close], &[START, Event::Failed]] {
            let after = play(before).after(Event::SignInEnds);
            assert_eq!((after.recording, after.shows), (play(before).recording, play(before).shows), "{before:?}");
            assert_eq!(after.after(PAUSE).after(START).after(Event::Open).shows, Shows::Window, "{before:?}");
            for ends in [&[END][..], &[Event::Open, END], &[PAUSE, START, END], &[Event::Close, END]] {
                assert_eq!(ends.iter().fold(after, |call, event| call.after(*event)), Call::default(), "{before:?} {ends:?}");
            }
        }
        // The next call is the next account's own: its window stays after it.
        assert_eq!(play(&[START, Event::SignInEnds, END, START, END]).shows, Shows::Window);
    }

    #[test]
    fn a_page_given_up_leaves_the_bar_and_the_person_may_try_again() {
        let failed = play(&[START, Event::Failed]);
        assert_eq!(failed.bar(), Some(BarNews { paused: false, why: Why::Failed }));
        assert_eq!(failed.after(Event::Open).shows, Shows::Window);
        // A late X or failure of a window that is already gone changes nothing.
        assert_eq!(failed.after(Event::Close), failed);
        let closed = play(&[START, Event::Close]);
        assert_eq!(closed.after(Event::Failed), closed);
        assert_eq!(play(&[START, END, Event::Failed]).shows, Shows::Nothing);
    }

    #[test]
    fn closed_and_opened_twenty_times_the_recording_is_never_touched() {
        let mut call = play(&[START]);
        for _ in 0..20 {
            call = call.after(Event::Close);
            assert_eq!((call.recording, call.shows), (Recording::On, Shows::Bar(Why::Closed)));
            call = call.after(Event::Open);
            assert_eq!((call.recording, call.shows), (Recording::On, Shows::Window));
        }
    }

    #[test]
    fn it_comes_in_front_when_it_is_asked_for_or_a_call_starts_and_never_by_itself() {
        let front = |before: &[Event], event: Event| comes_in_front(play(before), event, play(before).after(event));
        assert!(front(&[], START), "a call starts");
        assert!(front(&[START], Event::Open), "it shows already, behind the meeting: brought out");
        assert!(front(&[START, Event::Close], Event::Open));
        assert!(front(&[START, Event::Recording(Recording::Off)], START), "open since the call before");
        for (before, event) in [(&[START][..], START), (&[START], PAUSE), (&[START], Event::Close), (&[START], Event::Failed), (&[START, Event::Close], START), (&[START], Event::TurnedOff), (&[START], Event::Recording(Recording::Off))] {
            assert!(!front(before, event), "{before:?} {event:?}");
        }
    }

    #[test]
    fn switched_off_nothing_is_left_and_switched_on_in_a_call_the_window_waits_for_the_next_one() {
        for before in [&[][..], &[START], &[START, Event::Close], &[START, PAUSE, Event::Failed], &[Event::Open]] {
            assert_eq!(play(before).after(Event::TurnedOff), Call::default(), "{before:?}");
        }
        assert!(counts_as_first((Recording::On, 0)) && counts_as_first((Recording::Paused, 4_999)), "a call that starts now");
        assert!(!counts_as_first((Recording::On, 5_000)) && !counts_as_first((Recording::Paused, 3_600_000)), "one that runs already");
        assert!(counts_as_first((Recording::Off, 3_600_000)), "it ended: the next one counts");
    }

    #[test]
    fn only_a_call_s_recording_counts_and_what_cannot_be_read_changes_nothing() {
        // As the app says it, in its own type: a field spelled another way here would never be heard.
        use crate::audio::RecordingMode::{Call as Meeting, MicNote, VoiceNote};
        let state = |active: bool, paused: bool, mode| {
            let now = crate::commands::RecordingState { active, paused, mode, elapsed_ms: 61_005, levels: [0.1, 0.2], ..Default::default() };
            heard(&serde_json::to_string(&now).unwrap()).map(|(recording, elapsed_ms)| {
                assert_eq!(elapsed_ms, 61_005);
                recording
            })
        };
        assert_eq!(state(true, false, Some(Meeting)), Some(Recording::On));
        assert_eq!(state(true, true, Some(Meeting)), Some(Recording::Paused));
        assert_eq!(state(false, false, None), Some(Recording::Off));
        for note in [VoiceNote, MicNote] {
            assert_eq!(state(true, false, Some(note)), Some(Recording::Off), "{note:?}");
        }
        assert_eq!(heard(r#"{"active":false,"switching":true}"#), None, "a note being saved for a call: wait for the call");
        for broken in ["", "null", "[]", r#"{"paused":true}"#, r#"{"active":true,"mode":"later"}"#] {
            assert_eq!(heard(broken), None, "{broken}");
        }
    }

    #[test]
    fn the_recording_s_own_name_is_read_from_the_app_s_own_words() {
        let now = crate::commands::RecordingState { active: true, recording_id: Some("01J8Z".into()), ..Default::default() };
        assert_eq!(recording_id(&serde_json::to_string(&now).unwrap()).as_deref(), Some("01J8Z"));
        for without in ["", "{}", r#"{"recordingId":null}"#] {
            assert_eq!(recording_id(without), None, "{without}");
        }
    }
}
