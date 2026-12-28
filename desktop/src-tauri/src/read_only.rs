//! "Read only, keep nothing": the captions of a call run and nothing of it is saved. This file is its rules only (pure:
//! no window, no clock, no network, no device): what is on, what each event does, and what is refused meanwhile. The app
//! carries the [`Step`]s out, in their order. The one thing on the disk is the note of the open call ([`left`]).
//!
//! The order at the start never changes, and each step waits for the one before: everybody said yes, the server opened
//! a call that keeps nothing, the captions are there, and only then the microphone and the computer's sound. So
//! whatever fails or is taken back on the way, nobody was heard. At the end it is the other way round: the sound first.
//!
//! Answers come late. Each start has a number ([`ReadOnly::run`]) and each answer says which start it is for; one that
//! nobody waits for any more is undone, never used.

use serde::Serialize;

use crate::start_log::StartedBy;
use crate::stt::one_stream::Reads;

pub mod app;
pub mod left;
pub mod run;
pub mod server;
pub mod shown;
pub mod words;

/// Where it stands.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Hash)]
pub enum State {
    #[default]
    Off,
    /// Chosen; the person has not yet said that everybody agreed.
    WaitingForYes,
    Opening(Opening),
    /// The captions run.
    Reading,
    /// The microphone and the computer's sound are closed until the person goes on.
    Paused,
}

/// What the start waits for.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Opening {
    /// The server, to open a call that keeps nothing.
    Call,
    /// The captions' streams.
    Captions,
    /// The devices.
    Sound,
}

/// What the app has to do, in this order.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Step {
    /// The step before a call: "Everybody said yes".
    AskForYes { run: u64 },
    /// `POST /api/sessions` with `keep: "nothing"`; answered by [`ReadOnly::call_opened`] or [`ReadOnly::call_refused`].
    OpenCall { run: u64 },
    /// Writes down that this call is open on the server (its id and the sign-in, nothing else), so it is ended there at
    /// the next start of the app even after a crash.
    NoteCall { call: String },
    /// The captions of the call (at once when they are still open after a pause); answered by
    /// [`ReadOnly::captions_open`] or [`ReadOnly::captions_refused`].
    OpenCaptions { run: u64, call: String },
    /// The microphone and the computer's sound, if [`ReadOnly::wants_sound`] still says so; answered by
    /// [`ReadOnly::sound_open`] or [`ReadOnly::sound_failed`].
    OpenSound { run: u64 },
    CloseSound { run: u64 },
    /// The captions stay ready through a pause; they hear nothing.
    HoldCaptions { run: u64 },
    CloseCaptions { run: u64 },
    /// Every word of the call leaves the window and the memory.
    ForgetWords,
    /// `DELETE /api/sessions/{call}`; the note of [`Step::NoteCall`] goes once the server says that it is gone (204,
    /// or 404), and stays for the next try otherwise.
    EndCall { call: String },
    Say(Why),
}

/// Why it did not start, or ended by itself. The words are the window's.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Why {
    /// A call that is recorded cannot become one that keeps nothing.
    Recording,
    /// The Call Assistant is on, and keeps what it hears.
    AssistantOn,
    /// Turned off for this person or by the admin.
    TurnedOff,
    /// This server does not know it.
    ServerTooOld,
    NoConnection,
    /// The server refused it for another reason.
    Refused,
    /// No captions: refused at the start, or gone for good.
    NoCaptions,
    /// The microphone or the computer's sound did not open.
    NoSound,
}

/// What runs when the person chooses it.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Running {
    pub recording: bool,
    pub assistant: bool,
}

/// The answer to a recording that wants to start.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Record {
    Go,
    /// A person asked: "Stop reading and record?" first, once.
    AskFirst,
    /// It starts by itself: it does not, and nothing is said.
    StayQuiet,
}

/// How long no app may use the microphone before a call is over: an app lets it go for a moment too (muted, another
/// headset). Until then nothing records a call by itself that was read only.
pub const OVER_AFTER_MS: u64 = 15_000;

/// Whether it has been so for [`OVER_AFTER_MS`]; `since`: from when on.
fn long_enough(since: &mut Option<u64>, now_ms: u64) -> bool {
    now_ms.saturating_sub(*since.get_or_insert(now_ms)) >= OVER_AFTER_MS
}

/// The apps that used the microphone when the call that is read was seen first.
#[derive(Clone, Debug, Default, PartialEq, Eq, Hash)]
struct Apps {
    theirs: Vec<u32>,
    /// Since when none of them uses it.
    free_since_ms: Option<u64>,
}

/// The call that was read only and may still go on.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
struct Before {
    /// Since when no app uses the microphone.
    free_since_ms: Option<u64>,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Hash)]
pub struct ReadOnly {
    state: State,
    run: u64,
    /// The server's id of the call that is open now.
    call: Option<String>,
    apps: Apps,
    before: Option<Before>,
    pausing: bool,
}

impl ReadOnly {
    pub fn state(&self) -> State {
        self.state
    }

    /// The number of the newest start.
    pub fn run(&self) -> u64 {
        self.run
    }

    /// A pause was pressed while the captions or the devices were still opening: it pauses as soon as they are there.
    pub fn pausing(&self) -> bool {
        self.pausing
    }

    /// From the choice to the end: notes, Ask, screens, agreements, checks, the second ear and the Call Assistant are
    /// off, and say so.
    pub fn is_on(&self) -> bool {
        self.state != State::Off
    }

    /// Whether nothing may record by itself now: from the choice until that call is over. The app keeps this one yes or no
    /// on the disk ([`left::keep_quiet`]) before it carries out an event's steps, and begins with it ([`Self::started`]):
    /// the call goes on when the app ends in the middle of it, and the next start would find a call nobody records.
    pub fn quiet(&self) -> bool {
        self.is_on() || self.before.is_some()
    }

    /// At a start of the app; `quiet`: what the last run left ([`Self::quiet`]). Nothing is read any more, and the rest of
    /// that call is still not recorded by itself.
    pub fn started(quiet: bool) -> Self {
        Self { before: quiet.then_some(Before { free_since_ms: None }), ..Self::default() }
    }

    fn waits_for(&self, run: u64, what: Opening) -> bool {
        self.run == run && self.state == State::Opening(what)
    }

    /// Asked right before the devices open: it may have ended while the app was on its way there.
    pub fn wants_sound(&self, run: u64) -> bool {
        self.waits_for(run, Opening::Sound)
    }

    /// The person chose "Read only".
    pub fn choose(&mut self, running: Running) -> Vec<Step> {
        if self.is_on() {
            return Vec::new();
        }
        if running.recording {
            return vec![Step::Say(Why::Recording)];
        }
        if running.assistant {
            return vec![Step::Say(Why::AssistantOn)];
        }
        self.run += 1;
        self.state = State::WaitingForYes;
        vec![Step::AskForYes { run: self.run }]
    }

    /// Everybody said yes, in the step of start `run`.
    pub fn yes(&mut self, run: u64) -> Vec<Step> {
        if self.run != run || self.state != State::WaitingForYes {
            return Vec::new();
        }
        self.state = State::Opening(Opening::Call);
        self.apps = Apps::default();
        vec![Step::OpenCall { run }]
    }

    /// Somebody said no. Before the yes nothing runs, and the question stays; after it nobody is heard any more.
    pub fn no(&mut self) -> Vec<Step> {
        if self.state == State::WaitingForYes { Vec::new() } else { self.end() }
    }

    /// The server opened `call`; `keeps_nothing`: its answer says so (`keep: "nothing"`). A server that does not know
    /// it opens a normal recording instead, which goes again at once.
    pub fn call_opened(&mut self, run: u64, call: String, keeps_nothing: bool) -> Vec<Step> {
        let mut steps = vec![Step::NoteCall { call: call.clone() }];
        if !self.waits_for(run, Opening::Call) {
            steps.push(Step::EndCall { call });
        } else if keeps_nothing {
            self.call = Some(call.clone());
            self.state = State::Opening(Opening::Captions);
            steps.push(Step::OpenCaptions { run, call });
        } else {
            self.call = Some(call);
            steps.extend(self.end_for(Why::ServerTooOld));
        }
        steps
    }

    pub fn call_refused(&mut self, run: u64, why: Why) -> Vec<Step> {
        if self.waits_for(run, Opening::Call) { self.end_for(why) } else { Vec::new() }
    }

    /// The captions listen.
    pub fn captions_open(&mut self, run: u64) -> Vec<Step> {
        if !self.waits_for(run, Opening::Captions) {
            return Vec::new();
        }
        if std::mem::take(&mut self.pausing) {
            self.state = State::Paused;
            return vec![Step::HoldCaptions { run }];
        }
        self.state = State::Opening(Opening::Sound);
        vec![Step::OpenSound { run }]
    }

    /// The captions were refused, or are gone for good (one that connects again by itself is no end): without them
    /// nobody has to be heard.
    pub fn captions_refused(&mut self, run: u64) -> Vec<Step> {
        if self.run == run && self.call.is_some() { self.end_for(Why::NoCaptions) } else { Vec::new() }
    }

    /// How the captions stand now, looked at after each change of theirs: what of it is news for this call. Looked at once too
    /// often it does nothing.
    pub fn captions_stand(&mut self, reads: Reads) -> Vec<Step> {
        let run = self.run;
        match (self.state, reads) {
            (State::Opening(Opening::Captions), Reads::Live) => self.captions_open(run),
            // A start does not wait for captions that connect again and again in vain; a call that is read does.
            (State::Opening(Opening::Captions), Reads::Failing | Reads::Gone) | (State::Opening(Opening::Sound) | State::Reading, Reads::Gone) => self.captions_refused(run),
            _ => Vec::new(),
        }
    }

    /// The devices are open. Were it over meanwhile, or a pause pressed, they close again.
    pub fn sound_open(&mut self, run: u64) -> Vec<Step> {
        if !self.wants_sound(run) {
            return vec![Step::CloseSound { run }];
        }
        if std::mem::take(&mut self.pausing) {
            self.state = State::Paused;
            return vec![Step::CloseSound { run }];
        }
        self.state = State::Reading;
        Vec::new()
    }

    /// The devices did not open, or stopped for good.
    pub fn sound_failed(&mut self, run: u64) -> Vec<Step> {
        if self.wants_sound(run) || (self.run == run && self.state == State::Reading) { self.end_for(Why::NoSound) } else { Vec::new() }
    }

    /// From here on nobody is heard, also when it is pressed while the captions or the devices come back after a pause.
    pub fn pause(&mut self) -> Vec<Step> {
        let run = self.run;
        match self.state {
            State::Reading => {
                self.state = State::Paused;
                vec![Step::CloseSound { run }, Step::HoldCaptions { run }]
            }
            State::Opening(Opening::Captions) => {
                self.pausing = true;
                Vec::new()
            }
            State::Opening(Opening::Sound) if !self.pausing => {
                self.pausing = true;
                vec![Step::HoldCaptions { run }]
            }
            _ => Vec::new(),
        }
    }

    /// Goes on after a pause, in the order of the start: the captions, then the sound.
    pub fn go_on(&mut self) -> Vec<Step> {
        if self.state == State::Opening(Opening::Captions) {
            self.pausing = false;
        }
        let (State::Paused, Some(call)) = (self.state, self.call.clone()) else { return Vec::new() };
        self.state = State::Opening(Opening::Captions);
        vec![Step::OpenCaptions { run: self.run, call }]
    }

    /// It ends, from wherever it is: the person ends it, somebody said no, the call is over, its window closed, sign-out,
    /// the app quits.
    pub fn end(&mut self) -> Vec<Step> {
        if !self.is_on() {
            return Vec::new();
        }
        let mut steps = Vec::new();
        if matches!(self.state, State::Opening(Opening::Sound) | State::Reading) {
            steps.push(Step::CloseSound { run: self.run });
        }
        if let Some(call) = self.call.take() {
            steps.extend([Step::CloseCaptions { run: self.run }, Step::ForgetWords, Step::EndCall { call }]);
        }
        self.state = State::Off;
        self.pausing = false;
        self.before = Some(Before { free_since_ms: None });
        steps
    }

    fn end_for(&mut self, why: Why) -> Vec<Step> {
        let mut steps = self.end();
        steps.push(Step::Say(why));
        steps
    }

    /// Something wants to record. While a call is read only nothing does; and once that has ended nothing records the
    /// rest of the same call by itself. A person can, always: this forgets that the call was read only.
    pub fn record(&mut self, by: StartedBy) -> Record {
        let by_itself = match by {
            StartedBy::Auto | StartedBy::Backup | StartedBy::CalledOff => true,
            StartedBy::Press | StartedBy::Menu | StartedBy::Shortcut | StartedBy::JumpList | StartedBy::Chip | StartedBy::LiveAssist | StartedBy::Unnamed => false,
        };
        match (self.state, by_itself) {
            (State::Off, true) if self.before.is_none() => Record::Go,
            (_, true) => Record::StayQuiet,
            // Nothing runs yet: recording is the other choice in the same step.
            (State::Off | State::WaitingForYes, false) => {
                self.state = State::Off;
                self.before = None;
                Record::Go
            }
            (_, false) => Record::AskFirst,
        }
    }

    /// The apps that use the microphone for a call, each time the app looks (`now_ms`: any clock that only goes on). A yes
    /// is for one call: when the apps of the call that is read have let the microphone go, it ends, whatever another app
    /// does by then. Where no app was ever seen, only the person ends it.
    pub fn calls_seen(&mut self, apps: &[u32], now_ms: u64) -> Vec<Step> {
        if let Some(before) = self.before.as_mut() {
            if !apps.is_empty() {
                before.free_since_ms = None;
            } else if long_enough(&mut before.free_since_ms, now_ms) {
                self.before = None;
            }
        }
        if matches!(self.state, State::Off | State::WaitingForYes) {
            return Vec::new();
        }
        if self.apps.theirs.is_empty() {
            self.apps.theirs = apps.to_vec();
        } else if apps.iter().any(|app| self.apps.theirs.contains(app)) {
            self.apps.free_since_ms = None;
        } else if long_enough(&mut self.apps.free_since_ms, now_ms) {
            let steps = self.end();
            if apps.is_empty() {
                // There is no rest of it that could be recorded by itself.
                self.before = None;
            }
            return steps;
        }
        Vec::new()
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::{BTreeSet, HashSet};

    const EVERYBODY: [StartedBy; 10] = [
        StartedBy::Press,
        StartedBy::Menu,
        StartedBy::Shortcut,
        StartedBy::JumpList,
        StartedBy::Chip,
        StartedBy::Auto,
        StartedBy::Backup,
        StartedBy::LiveAssist,
        StartedBy::CalledOff,
        StartedBy::Unnamed,
    ];

    fn by_itself(by: StartedBy) -> bool {
        matches!(by, StartedBy::Auto | StartedBy::Backup | StartedBy::CalledOff)
    }

    /// Reading, with the call "c1".
    fn reading() -> ReadOnly {
        let mut it = ReadOnly::default();
        assert_eq!(it.choose(Running::default()), [Step::AskForYes { run: 1 }]);
        assert_eq!(it.yes(1), [Step::OpenCall { run: 1 }]);
        assert_eq!(it.call_opened(1, "c1".into(), true), [Step::NoteCall { call: "c1".into() }, Step::OpenCaptions { run: 1, call: "c1".into() }]);
        assert_eq!(it.captions_open(1), [Step::OpenSound { run: 1 }]);
        assert!(it.sound_open(1).is_empty());
        assert_eq!(it.state(), State::Reading);
        it
    }

    #[test]
    fn the_end_closes_the_sound_first_and_the_server_s_call_last() {
        assert_eq!(reading().end(), [Step::CloseSound { run: 1 }, Step::CloseCaptions { run: 1 }, Step::ForgetWords, Step::EndCall { call: "c1".into() }]);
    }

    #[test]
    fn a_start_waits_for_captions_that_come_and_a_call_that_is_read_only_ends_when_they_are_gone() {
        let mut opening = ReadOnly::default();
        opening.choose(Running::default());
        opening.yes(1);
        assert!([Reads::Live, Reads::Coming, Reads::Failing, Reads::Gone].into_iter().all(|reads| opening.clone().captions_stand(reads).is_empty()), "there is no call yet");
        opening.call_opened(1, "c1".into(), true);
        assert!(opening.captions_stand(Reads::Coming).is_empty());
        assert_eq!(opening.clone().captions_stand(Reads::Live), [Step::OpenSound { run: 1 }]);
        for reads in [Reads::Failing, Reads::Gone] {
            let mut vain = opening.clone();
            assert_eq!(vain.captions_stand(reads).last(), Some(&Step::Say(Why::NoCaptions)), "{reads:?}");
            assert_eq!(vain.state(), State::Off);
        }
        // While it is read they may take as long as they need to come back.
        let mut it = reading();
        for reads in [Reads::Live, Reads::Coming, Reads::Failing] {
            assert!(it.captions_stand(reads).is_empty(), "{reads:?}");
        }
        let mut paused = it.clone();
        assert_eq!(it.captions_stand(Reads::Gone).first(), Some(&Step::CloseSound { run: 1 }));
        assert_eq!(it.state(), State::Off);
        assert!(it.captions_stand(Reads::Gone).is_empty(), "once");
        // In a pause nothing waits for them.
        paused.pause();
        assert!(paused.captions_stand(Reads::Gone).is_empty());
        assert_eq!(paused.state(), State::Paused);
    }

    #[test]
    fn a_pause_closes_the_devices_and_going_on_opens_them_last() {
        let mut it = reading();
        assert_eq!(it.pause(), [Step::CloseSound { run: 1 }, Step::HoldCaptions { run: 1 }]);
        assert!(it.pause().is_empty());
        assert_eq!(it.go_on(), [Step::OpenCaptions { run: 1, call: "c1".into() }]);
        assert_eq!(it.captions_open(1), [Step::OpenSound { run: 1 }]);
        assert!(it.sound_open(1).is_empty());
        assert_eq!(it.state(), State::Reading);
        it.pause();
        assert_eq!(it.end(), [Step::CloseCaptions { run: 1 }, Step::ForgetWords, Step::EndCall { call: "c1".into() }], "the devices are closed already");
    }

    #[test]
    fn a_pause_pressed_while_it_comes_back_is_kept() {
        let mut back = reading();
        back.pause();
        back.go_on();
        // While the captions open: the devices do not open at all.
        let mut early = back.clone();
        assert!(early.pause().is_empty() && early.pausing());
        assert_eq!(early.captions_open(1), [Step::HoldCaptions { run: 1 }]);
        assert_eq!((early.state(), early.pausing()), (State::Paused, false));
        // Pressed again: it goes on.
        let mut again = back.clone();
        again.pause();
        assert!(again.go_on().is_empty());
        assert_eq!(again.captions_open(1), [Step::OpenSound { run: 1 }]);
        // While the devices open: the captions hear nothing from now on, and they close as soon as they are there.
        back.captions_open(1);
        assert_eq!(back.pause(), [Step::HoldCaptions { run: 1 }]);
        assert!(back.pause().is_empty());
        let mut over = back.clone();
        assert_eq!(back.sound_open(1), [Step::CloseSound { run: 1 }]);
        assert_eq!((back.state(), back.pausing()), (State::Paused, false));
        over.end();
        assert!(!over.pausing(), "the end forgets it");
    }

    #[test]
    fn it_does_not_begin_beside_what_keeps_a_call() {
        let mut it = ReadOnly::default();
        assert_eq!(it.choose(Running { recording: true, assistant: false }), [Step::Say(Why::Recording)]);
        assert_eq!(it.choose(Running { recording: false, assistant: true }), [Step::Say(Why::AssistantOn)]);
        assert_eq!(it, ReadOnly::default(), "nothing changed");
    }

    #[test]
    fn an_older_server_s_recording_goes_again_and_nobody_was_heard() {
        let mut it = ReadOnly::default();
        it.choose(Running::default());
        it.yes(1);
        let steps = it.call_opened(1, "c1".into(), false);
        assert_eq!(steps.last(), Some(&Step::Say(Why::ServerTooOld)));
        assert!(steps.contains(&Step::EndCall { call: "c1".into() }));
        assert!(!steps.iter().any(|s| matches!(s, Step::OpenCaptions { .. } | Step::OpenSound { .. })));
        assert!(!it.is_on());
    }

    #[test]
    fn nothing_records_while_a_call_is_read_only_whoever_asks() {
        // Every state, by every way a recording can start.
        let mut waiting = ReadOnly::default();
        waiting.choose(Running::default());
        let mut call = waiting.clone();
        call.yes(1);
        let mut captions = call.clone();
        captions.call_opened(1, "c1".into(), true);
        let mut sound = captions.clone();
        sound.captions_open(1);
        let mut paused = reading();
        paused.pause();
        for (it, name) in [(&call, "call"), (&captions, "captions"), (&sound, "sound"), (&reading(), "reading"), (&paused, "paused")] {
            for by in EVERYBODY {
                let mut now = it.clone();
                let answer = now.record(by);
                assert_eq!(answer, if by_itself(by) { Record::StayQuiet } else { Record::AskFirst }, "{name}, {by:?}");
                assert_eq!(&now, it, "asking changes nothing: {name}, {by:?}");
            }
        }
        for by in EVERYBODY {
            assert_eq!(ReadOnly::default().record(by), Record::Go, "off: as today, {by:?}");
            let mut before_the_yes = waiting.clone();
            assert_eq!(before_the_yes.record(by), if by_itself(by) { Record::StayQuiet } else { Record::Go }, "{by:?}");
            assert_eq!(before_the_yes.is_on(), by_itself(by), "a person who records instead has chosen: {by:?}");
        }
    }

    #[test]
    fn the_rest_of_the_call_is_not_recorded_by_itself_but_the_next_call_is() {
        let mut it = reading();
        it.end();
        assert_eq!((it.record(StartedBy::Auto), it.record(StartedBy::Backup)), (Record::StayQuiet, Record::StayQuiet));
        // The call app lets the microphone go for a moment, and takes it again.
        it.calls_seen(&[], 1_000);
        it.calls_seen(&[], 1_000 + OVER_AFTER_MS - 1);
        it.calls_seen(&[7], 1_000 + OVER_AFTER_MS);
        it.calls_seen(&[], 90_000);
        assert_eq!(it.record(StartedBy::Backup), Record::StayQuiet);
        it.calls_seen(&[], 90_000 + OVER_AFTER_MS);
        assert_eq!(it.record(StartedBy::Auto), Record::Go, "that call is over");
        // A person who records the rest wants it: also what starts by itself later.
        let mut it = reading();
        it.end();
        assert_eq!(it.record(StartedBy::Menu), Record::Go);
        assert!(!it.is_on(), "a start that may go on finds it off until somebody chooses it");
        assert_eq!(it.record(StartedBy::Backup), Record::Go);
        // "Stop and ask them": everybody is asked first, so what starts by itself waits for the person too.
        let mut it = reading();
        assert_eq!(it.end().last(), Some(&Step::EndCall { call: "c1".into() }));
        assert_eq!((it.record(StartedBy::Auto), it.record(StartedBy::Backup)), (Record::StayQuiet, Record::StayQuiet));
        assert_eq!((it.record(StartedBy::Press), it.quiet()), (Record::Go, false));
    }

    #[test]
    fn a_no_ends_it_wherever_it_is_and_before_the_yes_the_question_stays() {
        let mut waiting = ReadOnly::default();
        waiting.choose(Running::default());
        let asked = waiting.clone();
        assert!(waiting.no().is_empty() && waiting == asked);
        assert_eq!(waiting.yes(1), [Step::OpenCall { run: 1 }], "asked again, they said yes");
        // The server opens the call after the no: it goes again, and nothing opens.
        let mut call = waiting.clone();
        assert!(call.no().is_empty() && !call.is_on());
        assert_eq!(call.call_opened(1, "c1".into(), true), [Step::NoteCall { call: "c1".into() }, Step::EndCall { call: "c1".into() }]);
        let mut captions = waiting.clone();
        captions.call_opened(1, "c1".into(), true);
        let mut sound = captions.clone();
        sound.captions_open(1);
        let mut paused = reading();
        paused.pause();
        for mut it in [captions, sound, reading(), paused] {
            let mut ended = it.clone();
            assert_eq!(it.no(), ended.end());
            assert_eq!((it.state(), it.clone().record(StartedBy::Auto)), (State::Off, Record::StayQuiet));
            assert!(it.captions_open(1).is_empty() && it.sound_open(1) == [Step::CloseSound { run: 1 }], "what still comes is closed");
        }
        assert!(ReadOnly::default().no().is_empty());
    }

    #[test]
    fn a_yes_is_for_one_call_and_ends_with_it() {
        let ends = reading().end();
        // The call's app lets the microphone go for a moment, and then for good.
        let mut it = reading();
        let looks: [(&[u32], u64); 6] = [(&[7, 8], 0), (&[8], 1_000), (&[], 2_000), (&[], 1_999 + OVER_AFTER_MS), (&[7], 40_000), (&[], 41_000)];
        for (apps, now_ms) in looks {
            assert!(it.calls_seen(apps, now_ms).is_empty(), "{apps:?} at {now_ms}");
        }
        assert_eq!(it.calls_seen(&[], 41_000 + OVER_AFTER_MS), ends);
        assert_eq!((it.is_on(), it.record(StartedBy::Auto)), (false, Record::Go), "the next call: as always");
        // Another app has the microphone by then: that is another call, and nobody on it was asked.
        let mut other = reading();
        other.calls_seen(&[7], 0);
        assert!(other.calls_seen(&[9], 1_000).is_empty());
        assert_eq!(other.calls_seen(&[9], 1_000 + OVER_AFTER_MS), ends);
        assert_eq!(other.record(StartedBy::Auto), Record::StayQuiet);
        // Paused, or still opening: the same.
        let mut paused = reading();
        paused.calls_seen(&[7], 0);
        paused.pause();
        paused.calls_seen(&[], 1_000);
        assert!(!paused.calls_seen(&[], 1_000 + OVER_AFTER_MS).is_empty() && !paused.is_on());
        // No app was ever seen: a meeting this computer knows nothing of goes on.
        let mut unseen = reading();
        assert!(unseen.calls_seen(&[], 0).is_empty() && unseen.calls_seen(&[], 600_000).is_empty());
        assert_eq!(unseen.state(), State::Reading);
        // What the last call's apps did says nothing about the next one.
        it.choose(Running::default());
        assert!(it.calls_seen(&[], 200_000).is_empty());
        it.yes(2);
        assert!(it.calls_seen(&[], 300_000).is_empty() && it.is_on());
    }

    #[test]
    fn an_app_that_ended_in_the_middle_still_does_not_record_the_rest_of_the_call_by_itself() {
        let mut waiting = ReadOnly::default();
        waiting.choose(Running::default());
        let mut over = reading();
        over.end();
        for it in [waiting, reading(), over] {
            assert!(it.quiet());
            let mut next = ReadOnly::started(it.quiet());
            assert!(!next.is_on(), "nothing is read after a start");
            assert_eq!((next.record(StartedBy::Auto), next.record(StartedBy::Backup)), (Record::StayQuiet, Record::StayQuiet));
            assert_eq!(next.clone().record(StartedBy::Press), Record::Go, "a person can");
            next.calls_seen(&[7], 0);
            next.calls_seen(&[], 5_000);
            next.calls_seen(&[], 5_000 + OVER_AFTER_MS - 1);
            assert_eq!(next.record(StartedBy::Auto), Record::StayQuiet, "the call goes on");
            next.calls_seen(&[], 5_000 + OVER_AFTER_MS);
            assert_eq!((next.record(StartedBy::Auto), next.quiet()), (Record::Go, false), "the next call: as always");
        }
        assert!(!ReadOnly::default().quiet());
        assert_eq!(ReadOnly::started(false), ReadOnly::default());
        let mut recorded = reading();
        recorded.end();
        recorded.record(StartedBy::Press);
        assert!(!recorded.quiet(), "the person records it");
    }

    // Every order of events. A small world carries the steps out as the app does; each answer can come at any time, or
    // for a start that is long over, and can be good or bad. The walk visits every world that can come of it.

    #[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, PartialOrd, Ord)]
    enum Waits {
        Call(u64),
        Captions(u64),
        Sound(u64),
        End(u64),
    }

    #[derive(Clone, Debug, Default, PartialEq, Eq, Hash)]
    struct World {
        it: ReadOnly,
        /// The starts whose step got a yes.
        yes: BTreeSet<u64>,
        sound: BTreeSet<u64>,
        captions: BTreeSet<u64>,
        /// Whether the captions' stream is held (a pause).
        held: bool,
        /// The person's last press was a pause.
        paused: bool,
        words: bool,
        /// The calls open on the server (each named by its start), those that keep nothing, and those written down.
        server: BTreeSet<u64>,
        keeps_nothing: BTreeSet<u64>,
        noted: BTreeSet<u64>,
        waits: BTreeSet<Waits>,
    }

    fn named(call: &str) -> u64 {
        call.strip_prefix('c').expect("a call").parse().expect("its number")
    }

    impl World {
        fn carry_out(&mut self, steps: Vec<Step>) {
            for step in steps {
                match step {
                    Step::AskForYes { .. } | Step::Say(_) => {}
                    Step::OpenCall { run } => {
                        self.waits.insert(Waits::Call(run));
                    }
                    Step::NoteCall { call } => {
                        self.noted.insert(named(&call));
                    }
                    Step::OpenCaptions { run, .. } => {
                        self.waits.insert(Waits::Captions(run));
                    }
                    Step::OpenSound { run } => {
                        self.waits.insert(Waits::Sound(run));
                    }
                    Step::CloseSound { run } => {
                        self.sound.remove(&run);
                    }
                    Step::HoldCaptions { .. } => self.held = true,
                    Step::CloseCaptions { run } => {
                        self.captions.remove(&run);
                        self.held = false;
                    }
                    Step::ForgetWords => {
                        assert!(self.sound.is_empty(), "the sound closes before the words go, or new ones come");
                        self.words = false;
                    }
                    Step::EndCall { call } => {
                        self.waits.insert(Waits::End(named(&call)));
                    }
                }
            }
            // The captions hear only while they are not held, and only what the devices give them.
            let hears = !self.held && self.captions.iter().any(|run| self.sound.contains(run));
            assert!(!(hears && self.paused), "heard after a pause was pressed");
            self.words |= hears;
        }

        /// Every world that can come next, and what happened.
        fn next(&self) -> Vec<(String, World)> {
            let mut all = Vec::new();
            let mut then = |what: String, change: &dyn Fn(&mut World)| {
                let mut world = self.clone();
                change(&mut world);
                all.push((what, world));
            };
            if self.it.run() < 2 {
                then("choose".into(), &|w| {
                    w.paused &= w.it.is_on();
                    let steps = w.it.choose(Running::default());
                    w.carry_out(steps);
                });
            }
            then("yes".into(), &|w| {
                let run = w.it.run();
                if w.it.state() == State::WaitingForYes {
                    w.yes.insert(run);
                }
                let steps = w.it.yes(run);
                w.carry_out(steps);
            });
            then("pause".into(), &|w| {
                w.paused = matches!(w.it.state(), State::Opening(Opening::Captions | Opening::Sound) | State::Reading | State::Paused);
                let steps = w.it.pause();
                w.carry_out(steps);
            });
            then("go on".into(), &|w| {
                w.paused &= !matches!(w.it.state(), State::Opening(Opening::Captions) | State::Paused);
                let steps = w.it.go_on();
                w.carry_out(steps);
            });
            then("end".into(), &|w| {
                let steps = w.it.end();
                w.carry_out(steps);
            });
            then("somebody says no".into(), &|w| {
                let steps = w.it.no();
                w.carry_out(steps);
            });
            // Its app has the microphone, or nobody has it for longer than a moment. Counted from 0 each time, so that the
            // time itself makes no new worlds.
            then("the call is seen".into(), &|w| {
                let steps = w.it.calls_seen(&[7], 0);
                w.carry_out(steps);
            });
            then("the call is over".into(), &|w| {
                let mut steps = w.it.calls_seen(&[], 0);
                steps.extend(w.it.calls_seen(&[], OVER_AFTER_MS));
                w.carry_out(steps);
            });
            for run in 1..=self.it.run() {
                then(format!("the captions of {run} are gone"), &|w| {
                    w.captions.remove(&run);
                    let steps = w.it.captions_refused(run);
                    w.carry_out(steps);
                });
            }
            for wait in self.waits.clone() {
                let answered = |w: &mut World| w.waits.remove(&wait);
                match wait {
                    Waits::Call(run) => {
                        for keeps in [true, false] {
                            then(format!("call {run} opened, keeps nothing: {keeps}"), &|w| {
                                answered(w);
                                w.server.insert(run);
                                if keeps {
                                    w.keeps_nothing.insert(run);
                                }
                                let steps = w.it.call_opened(run, format!("c{run}"), keeps);
                                w.carry_out(steps);
                            });
                        }
                        then(format!("call {run} refused"), &|w| {
                            answered(w);
                            let steps = w.it.call_refused(run, Why::NoConnection);
                            w.carry_out(steps);
                        });
                    }
                    Waits::Captions(run) => {
                        then(format!("captions {run} open"), &|w| {
                            answered(w);
                            // The one stream opens nothing for a start that is over.
                            if w.it.run() == run && w.it.is_on() {
                                w.captions.insert(run);
                                w.held = false;
                            }
                            let steps = w.it.captions_open(run);
                            w.carry_out(steps);
                        });
                    }
                    Waits::Sound(run) => {
                        then(format!("sound {run} open"), &|w| {
                            answered(w);
                            // It ended between the app's last look and the devices' opening: the worst case.
                            w.sound.insert(run);
                            let steps = w.it.sound_open(run);
                            w.carry_out(steps);
                        });
                        then(format!("sound {run} failed"), &|w| {
                            answered(w);
                            let steps = w.it.sound_failed(run);
                            w.carry_out(steps);
                        });
                    }
                    Waits::End(run) => {
                        then(format!("the server ended {run}"), &|w| {
                            answered(w);
                            w.server.remove(&run);
                            w.keeps_nothing.remove(&run);
                            w.noted.remove(&run);
                        });
                        then(format!("no connection to end {run}"), &|w| {
                            answered(w);
                        });
                    }
                }
            }
            all
        }

        /// What must be true in every world.
        fn check(&self, way: &str) {
            for run in &self.sound {
                assert!(self.yes.contains(run), "heard without a yes: {way}");
                assert!(self.keeps_nothing.contains(run), "heard with no call that keeps nothing: {way}");
                assert!(self.captions.contains(run), "heard with no captions to read: {way}");
                assert_eq!(self.it.state(), State::Reading, "the devices are open: {way}");
            }
            assert!(self.server.is_subset(&self.noted), "a call on the server that a crash would leave there: {way}");
            if self.it.is_on() {
                assert_eq!(ReadOnly::started(self.it.quiet()).record(StartedBy::Auto), Record::StayQuiet, "killed here: {way}");
            }
            if !self.it.is_on() {
                assert!(self.captions.is_empty() && !self.words, "something stayed: {way}");
                for left in &self.server {
                    assert!(self.waits.contains(&Waits::End(*left)) || self.noted.contains(left), "nobody ends {left}: {way}");
                }
            }
            if !matches!(self.it.state(), State::Off | State::WaitingForYes) {
                for by in EVERYBODY {
                    assert_ne!(self.it.clone().record(by), Record::Go, "{by:?}: {way}");
                }
            }
        }
    }

    #[test]
    fn in_every_order_of_events_nobody_is_heard_too_early_and_nothing_stays() {
        let mut seen = HashSet::new();
        let mut open = vec![(World::default(), String::new())];
        let mut read = 0;
        while let Some((world, way)) = open.pop() {
            for (what, next) in world.next() {
                let way = format!("{way} › {what}");
                next.check(&way);
                if seen.insert(next.clone()) {
                    read += usize::from(next.words);
                    open.push((next, way));
                }
            }
        }
        // The walk went somewhere: two starts, and worlds in which something was read.
        assert!(seen.len() > 500 && read > 50, "{} worlds, {read} with words", seen.len());
        assert!(seen.iter().any(|w| w.it.run() == 2 && w.it.state() == State::Reading));
    }
}
