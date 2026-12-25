//! What shows during a call: the call window, or the small bar that says the recording goes on without it. Pure: what
//! happened comes in, what shows comes out (`overlay::call` does it).
//!
//! Closing the window never touches the recording. Nothing in this folder can stop, pause or start one; only the Stop
//! button's own command does.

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
}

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
    /// The X, or the Mac's red or yellow button.
    Close,
    /// "Open again" on the bar, or any other way the window is asked for.
    Open,
    /// The page was given up (`crash::Step::GiveUp`).
    Failed,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Call {
    pub recording: Recording,
    pub shows: Shows,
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
        let Self { recording, shows } = self;
        match event {
            // A call starts: its window, whatever was left from the one before.
            Event::Recording(now) if recording == Recording::Off && now != Recording::Off => Self { recording: now, shows: Shows::Window },
            // It ended: there is nothing left for the bar to say. An open window stays, for what comes after the call.
            Event::Recording(Recording::Off) => Self { recording: Recording::Off, shows: if shows == Shows::Window { shows } else { Shows::Nothing } },
            Event::Recording(now) => Self { recording: now, shows },
            Event::Open => Self { recording, shows: Shows::Window },
            Event::Close => self.without_window(Why::Closed),
            Event::Failed => self.without_window(Why::Failed),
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
}

/// The part of `recording:state` read here.
#[derive(Deserialize)]
struct Told {
    active: bool,
    #[serde(default)]
    paused: bool,
    #[serde(default)]
    mode: Option<crate::audio::RecordingMode>,
    /// A voice note is being saved because a call starts: the call's own state follows.
    #[serde(default)]
    switching: bool,
}

/// What a `recording:state` payload says of a call. A voice note, played or spoken, is no call: it never opens this
/// window. None for a payload that cannot be read or says nothing yet: then everything stays as it is.
pub fn heard(payload: &str) -> Option<Recording> {
    let told: Told = serde_json::from_str(payload).ok()?;
    if told.switching {
        return None;
    }
    Some(match (told.active && told.mode == Some(crate::audio::RecordingMode::Call), told.paused) {
        (false, _) => Recording::Off,
        (true, false) => Recording::On,
        (true, true) => Recording::Paused,
    })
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
    fn before_and_after_a_call_the_x_leaves_nothing() {
        assert_eq!(play(&[Event::Open, Event::Close]).shows, Shows::Nothing);
        assert_eq!(play(&[START, END]).shows, Shows::Window, "an open window stays after the call");
        assert_eq!(play(&[START, END, Event::Close]).shows, Shows::Nothing);
        assert_eq!(play(&[START, Event::Close, END]).shows, Shows::Nothing, "no bar without a recording");
        assert_eq!(play(&[START, Event::Close, END, START]).shows, Shows::Window, "the next call has its window again");
        assert_eq!(play(&[Event::Open, START]).shows, Shows::Window);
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
    fn only_a_call_s_recording_counts_and_what_cannot_be_read_changes_nothing() {
        let state = |active: bool, paused: bool, mode: &str| heard(&format!(r#"{{"active":{active},"paused":{paused},"mode":{mode},"elapsed_ms":5,"levels":[0.1,0.2]}}"#));
        let call = serde_json::to_string(&crate::audio::RecordingMode::Call).unwrap();
        assert_eq!(state(true, false, &call), Some(Recording::On));
        assert_eq!(state(true, true, &call), Some(Recording::Paused));
        assert_eq!(state(false, false, "null"), Some(Recording::Off));
        for note in [crate::audio::RecordingMode::VoiceNote, crate::audio::RecordingMode::MicNote] {
            assert_eq!(state(true, false, &serde_json::to_string(&note).unwrap()), Some(Recording::Off), "{note:?}");
        }
        assert_eq!(heard(r#"{"active":false,"switching":true}"#), None, "a note being saved for a call: wait for the call");
        for broken in ["", "null", "[]", r#"{"paused":true}"#, r#"{"active":true,"mode":"later"}"#] {
            assert_eq!(heard(broken), None, "{broken}");
        }
    }
}
