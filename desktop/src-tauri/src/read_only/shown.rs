//! What the call window is told about "Read only": where the call stands, what is said under the choice, and how long both
//! sides were heard. Pure: the times come from outside.

use std::time::{Duration, Instant};

use serde::Serialize;

use super::{State, Why};

/// How long both sides were heard; a pause does not count. The captions' times run on it.
#[derive(Clone, Copy, Debug, Default)]
pub struct Clock {
    before: Duration,
    since: Option<Instant>,
}

impl Clock {
    /// The sound has been open since `at`.
    pub fn go(&mut self, at: Instant) {
        self.since.get_or_insert(at);
    }

    /// The sound closed.
    pub fn stop(&mut self, at: Instant) {
        if let Some(since) = self.since.take() {
            self.before += at.saturating_duration_since(since);
        }
    }

    pub fn ms(&self, now: Instant) -> u64 {
        let heard = self.before + self.since.map_or(Duration::ZERO, |since| now.saturating_duration_since(since));
        u64::try_from(heard.as_millis()).unwrap_or(u64::MAX)
    }
}

/// Where the window stands with it.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Moment {
    /// Not chosen, or over.
    #[default]
    Off,
    /// Chosen, and nobody was heard yet.
    Before,
    Live,
    Paused,
}

/// The line under the choice.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case", untagged)]
pub enum Says {
    Note(Note),
    Why(Why),
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Note {
    /// It starts, and nobody is heard yet.
    Opening,
    /// The call is over, and nothing of it was saved.
    Over,
}

/// The window's message. No word of the call and nothing about who it is with.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Facts {
    pub moment: Moment,
    /// The number of this start: "Everybody said yes" is said for one start alone.
    pub run: u64,
    pub says: Option<Says>,
    /// Somebody pressed Record: "Record this call instead?" stands there until it is answered.
    pub asks: bool,
    /// The captions connect again.
    pub back: bool,
    /// The captions that listen now have no translation: the engine cannot write one of the two languages, or was not given.
    pub untranslated: bool,
    /// Somebody said no; it can be asked again.
    pub refused: bool,
    /// When the person pressed that everybody said yes (Unix time in ms).
    pub yes_at: Option<u64>,
    pub elapsed_ms: u64,
    /// It can be chosen: the switch is on for this person.
    pub offered: bool,
}

/// What stands in the window now.
#[derive(Clone, Copy, Debug, Default)]
pub struct Shown {
    state: State,
    run: u64,
    why: Option<Why>,
    /// Both sides were heard in this start.
    heard: bool,
    asks: bool,
    /// The captions of a call that is read are not there right now.
    away: bool,
    /// Those that listen now have no translation.
    plain: bool,
    clock: Clock,
}

impl Shown {
    pub fn state(&self) -> State {
        self.state
    }

    /// Both sides were heard in this start.
    pub fn was_heard(&self) -> bool {
        self.heard
    }

    /// The captions of a call that is read are there.
    pub fn has_captions(&self) -> bool {
        !self.away
    }

    pub fn clock(&mut self) -> &mut Clock {
        &mut self.clock
    }

    /// It stands at `state` now, in start `run`.
    pub fn stands(&mut self, state: State, run: u64) {
        if state == State::WaitingForYes {
            *self = Self::default();
        }
        (self.state, self.run) = (state, run);
        match state {
            State::Reading => self.heard = true,
            State::Off | State::WaitingForYes => (self.asks, self.away) = (false, false),
            State::Opening(_) | State::Paused => {}
        }
    }

    /// Why it did not start, or ended by itself.
    pub fn say(&mut self, why: Why) {
        self.why = Some(why);
    }

    /// Another call begins, or the window went: what was said of the one before goes too. True when something was.
    pub fn forget(&mut self) -> bool {
        self.state == State::Off && (self.why.take().is_some() | std::mem::take(&mut self.heard))
    }

    /// "Record this call instead?" is asked, or answered.
    pub fn ask(&mut self, asks: bool) {
        self.asks = asks && self.state != State::Off;
    }

    /// Whether the captions are there. True when that is news.
    pub fn captions(&mut self, there: bool) -> bool {
        std::mem::replace(&mut self.away, !there) == there
    }

    /// Whether the captions that listen now translate what they hear. True when that is news.
    pub fn translated(&mut self, translates: bool) -> bool {
        std::mem::replace(&mut self.plain, !translates) == translates
    }

    pub fn moment(&self) -> Moment {
        match self.state {
            State::Off => Moment::Off,
            State::Reading => Moment::Live,
            State::Paused => Moment::Paused,
            // After a pause everything opens again, and the window stays with the call.
            State::Opening(_) if self.heard => Moment::Live,
            State::WaitingForYes | State::Opening(_) => Moment::Before,
        }
    }

    fn says(&self) -> Option<Says> {
        match self.state {
            State::Off => self.why.map(Says::Why).or_else(|| self.heard.then_some(Says::Note(Note::Over))),
            State::Opening(_) if !self.heard => Some(Says::Note(Note::Opening)),
            _ => None,
        }
    }

    pub fn facts(&self, now: Instant, refused: bool, yes_at: Option<u64>, offered: bool) -> Facts {
        Facts {
            moment: self.moment(),
            run: self.run,
            says: self.says(),
            asks: self.asks,
            back: self.moment() == Moment::Live && (self.away || self.state != State::Reading),
            untranslated: self.plain && self.heard && self.state != State::Off,
            refused,
            yes_at: yes_at.filter(|_| self.state != State::Off),
            elapsed_ms: self.clock.ms(now),
            offered,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::super::Opening;
    use super::*;

    fn at(shown: &Shown) -> (Moment, Option<Says>, bool) {
        let facts = shown.facts(Instant::now(), false, None, true);
        (facts.moment, facts.says, facts.back)
    }

    #[test]
    fn the_window_follows_a_call_from_the_choice_to_the_end() {
        let mut shown = Shown::default();
        assert_eq!(at(&shown), (Moment::Off, None, false));
        shown.stands(State::WaitingForYes, 1);
        assert_eq!(at(&shown), (Moment::Before, None, false));
        for opening in [Opening::Call, Opening::Captions, Opening::Sound] {
            shown.stands(State::Opening(opening), 1);
            assert_eq!(at(&shown), (Moment::Before, Some(Says::Note(Note::Opening)), false));
        }
        shown.stands(State::Reading, 1);
        assert_eq!(at(&shown), (Moment::Live, None, false));
        shown.stands(State::Paused, 1);
        assert_eq!(at(&shown), (Moment::Paused, None, false));
        shown.stands(State::Opening(Opening::Captions), 1);
        assert_eq!(at(&shown), (Moment::Live, None, true), "after a pause it is still this call, and its captions come back");
        shown.stands(State::Reading, 1);
        shown.stands(State::Off, 1);
        assert_eq!(at(&shown), (Moment::Off, Some(Says::Note(Note::Over)), false));
    }

    #[test]
    fn why_it_stopped_goes_before_that_it_is_over_and_goes_with_the_next_choice() {
        let mut shown = Shown::default();
        shown.stands(State::WaitingForYes, 1);
        shown.stands(State::Reading, 1);
        shown.say(Why::NoCaptions);
        shown.stands(State::Off, 1);
        assert_eq!(at(&shown).1, Some(Says::Why(Why::NoCaptions)));
        shown.stands(State::WaitingForYes, 2);
        assert_eq!(at(&shown), (Moment::Before, None, false));
        shown.stands(State::Off, 2);
        assert_eq!(at(&shown).1, None, "nobody was heard, so no call is over");
    }

    #[test]
    fn what_is_said_of_a_call_is_never_said_of_the_next_one() {
        let mut shown = Shown::default();
        assert!(!shown.forget(), "nothing was said");
        shown.stands(State::WaitingForYes, 1);
        shown.stands(State::Reading, 1);
        assert!(!shown.forget() && at(&shown).0 == Moment::Live, "it goes on");
        shown.stands(State::Off, 1);
        assert!(shown.forget());
        assert_eq!(at(&shown), (Moment::Off, None, false), "a recording that is over was saved");
        shown.say(Why::Recording);
        assert!(shown.forget() && at(&shown).1.is_none());
    }

    #[test]
    fn a_question_about_recording_goes_with_the_call() {
        let mut shown = Shown::default();
        shown.ask(true);
        assert!(!shown.facts(Instant::now(), false, None, true).asks, "there is no call to ask about");
        shown.stands(State::WaitingForYes, 1);
        shown.stands(State::Reading, 1);
        shown.ask(true);
        assert!(shown.facts(Instant::now(), false, None, true).asks);
        shown.stands(State::Paused, 1);
        assert!(shown.facts(Instant::now(), false, None, true).asks);
        shown.stands(State::Off, 1);
        assert!(!shown.facts(Instant::now(), false, None, true).asks);
    }

    #[test]
    fn captions_that_connect_again_are_told_once() {
        let mut shown = Shown::default();
        shown.stands(State::WaitingForYes, 1);
        shown.stands(State::Reading, 1);
        assert!(!shown.captions(true));
        assert!(shown.captions(false));
        assert!(!shown.captions(false));
        assert!(at(&shown).2);
        assert!(shown.captions(true));
        assert!(!at(&shown).2);
    }

    #[test]
    fn captions_without_a_translation_are_told_once_and_only_of_this_call() {
        let plain = |shown: &Shown| shown.facts(Instant::now(), false, None, true).untranslated;
        let mut shown = Shown::default();
        shown.stands(State::WaitingForYes, 1);
        assert!(!shown.translated(true) && !plain(&shown));
        assert!(shown.translated(false));
        assert!(!plain(&shown), "nobody is heard yet");
        shown.stands(State::Reading, 1);
        assert!(!shown.translated(false) && plain(&shown));
        shown.stands(State::Paused, 1);
        assert!(plain(&shown));
        assert!(shown.translated(true) && !plain(&shown), "the next streams translate again");
        shown.translated(false);
        shown.stands(State::Off, 1);
        assert!(!plain(&shown));
        shown.stands(State::WaitingForYes, 2);
        shown.stands(State::Reading, 2);
        assert!(!plain(&shown), "the next call has not said so");
    }

    #[test]
    fn a_pause_does_not_count() {
        let (start, s) = (Instant::now(), Duration::from_secs);
        let mut clock = Clock::default();
        assert_eq!(clock.ms(start + s(9)), 0, "nobody is heard yet");
        clock.go(start);
        clock.go(start + s(1));
        assert_eq!(clock.ms(start + s(10)), 10_000);
        clock.stop(start + s(10));
        clock.stop(start + s(12));
        assert_eq!(clock.ms(start + s(60)), 10_000);
        clock.go(start + s(60));
        assert_eq!(clock.ms(start + s(65)), 15_000);
    }

    #[test]
    fn the_window_gets_the_names_its_page_knows() {
        let mut shown = Shown::default();
        shown.stands(State::WaitingForYes, 3);
        shown.stands(State::Opening(Opening::Call), 3);
        let json = serde_json::to_value(shown.facts(Instant::now(), false, Some(5), true)).unwrap();
        assert_eq!(json, serde_json::json!({ "moment": "before", "run": 3, "says": "opening", "asks": false, "back": false, "untranslated": false, "refused": false, "yesAt": 5, "elapsedMs": 0, "offered": true }));
        for (why, name) in [
            (Why::Recording, "recording"), (Why::AssistantOn, "assistant_on"), (Why::TurnedOff, "turned_off"), (Why::ServerTooOld, "server_too_old"),
            (Why::NoConnection, "no_connection"), (Why::Refused, "refused"), (Why::NoCaptions, "no_captions"), (Why::NoSound, "no_sound"),
        ] {
            shown.say(why);
            shown.stands(State::Off, 3);
            let facts = shown.facts(Instant::now(), false, Some(5), true);
            assert_eq!(serde_json::to_value(facts.says).unwrap(), name);
            assert_eq!(facts.yes_at, None, "when they said yes goes with the call");
        }
    }
}
