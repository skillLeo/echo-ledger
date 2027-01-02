//! What is kept between a start that waits for its yes and the end of the call: the step, what the start wanted, and the yes a
//! recording that runs began with. Pure, as the rule beside it: `gate` puts it in front of the real start.

use std::collections::HashSet;

use super::{Kind, Now, Question, Step, Yes, may_start};

/// What the start that waits wanted besides, so the start after the yes is the same one.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Wants {
    pub captions: bool,
    /// The project it was started for (a project's page, "Record here").
    pub project: Option<crate::audio::IntoProject>,
}

/// A start that has its yes.
#[derive(Debug, PartialEq, Eq)]
pub struct Start {
    pub source: String,
    /// The app found the call, so its recording ends by itself with it.
    pub by_itself: bool,
    pub wants: Wants,
    pub yes: Yes,
}

/// The yes the recording that runs began with.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Given {
    pub recording: String,
    pub kind: Kind,
    /// When the last question was answered (Unix time in ms).
    pub pressed_at: u64,
}

#[derive(Debug, Default)]
pub struct Held {
    now: Now,
    /// A start waits for the answers of `now`.
    waits: bool,
    /// The last start that asked was one by hand, not the app's nor Record on a call's question.
    by_hand: bool,
    /// The start after the yes is under way: a second press starts nothing more.
    starting: bool,
    wants: Wants,
    given: Option<Given>,
    /// Why the start after the last yes did not begin.
    why: Option<String>,
    /// The recording that ended because somebody said no while it ran.
    stopped: Option<String>,
    /// The recording that is over and not decided yet: its files are being finished, and a no still finds it. Not once the next
    /// question stands in the window: from then on a no answers that one.
    over: Option<String>,
    /// The recordings of this run that somebody said no to. They go, whatever else was chosen for them. Each of them: one can
    /// begin while the files of the one before are still being finished.
    goes: HashSet<String>,
    /// That recording again, until somebody was told that it went.
    untold: HashSet<String>,
    /// The app finds calls by itself now, so it tells the end of every call that has a name.
    finds_calls: bool,
}

impl Held {
    pub fn finds_calls(&mut self, finds: bool) {
        self.finds_calls = finds;
    }

    /// Whether a start may take the sound of a call. `yes`: the one it comes with.
    pub fn may_start(&self, window_on: bool, kind: Kind, yes: Option<&Yes>) -> bool {
        may_start(window_on, kind, yes) && (!window_on || yes.is_some_and(|yes| self.now.still(yes)))
    }

    /// Whether nothing took `yes` back since it was given ([`Now::still`]).
    pub fn still(&self, yes: &Yes) -> bool {
        self.now.still(yes)
    }

    /// A start that has no yes. True: the window opens with its question. `by_person`: pressed by somebody, not begun by the
    /// app. `follows`: the app follows this call, so its recording ends by itself.
    pub fn ask(&mut self, app: &str, kind: Kind, by_person: bool, follows: bool, wants: Wants) -> bool {
        let before = self.round();
        let opens = self.now.ask(app, kind, by_person);
        if follows {
            self.now.follow();
        }
        if before == self.round() {
            // The same call, asked for once more: what either start wanted.
            self.wants = Wants { captions: self.wants.captions || wants.captions, project: wants.project.or(self.wants.project.take()) };
        } else {
            (self.wants, self.stopped) = (wants, None);
        }
        if opens {
            (self.why, self.over) = (None, None);
        }
        (self.waits, self.by_hand) = (true, !follows);
        opens
    }

    /// The question of the call that is there now.
    pub fn round(&mut self) -> Option<super::Round> {
        self.now.step().map(|step| step.round)
    }

    /// "Everybody said yes" to `question`. A start once every question has its yes.
    pub fn yes(&mut self, question: Question, at_ms: u64) -> Option<Start> {
        if !self.waits || self.starting || self.given.is_some() {
            return None;
        }
        let (source, by_itself) = self.now.call().map(|(app, found)| (app.to_owned(), found))?;
        let step = self.now.step()?;
        if !step.everybody_said_yes(question, at_ms) {
            return None;
        }
        let mut yes = step.take_yes()?;
        yes.by_hand = self.by_hand;
        (self.starting, self.why) = (true, None);
        Some(Start { source, by_itself, wants: self.wants.clone(), yes })
    }

    /// "Someone said no", before the call, in it, or right after it while its files are being finished. The recording to stop
    /// and delete, when there is one. A press that came later than that changes nothing: that recording is decided and stands in
    /// the window, so nothing may say that it is deleted.
    pub fn no(&mut self) -> Option<String> {
        let recording = self.given.as_ref().map(|given| given.recording.clone()).or_else(|| self.over.take());
        if recording.is_none() && !self.waits {
            return None;
        }
        if let Some(step) = self.now.step() {
            step.someone_said_no();
        }
        self.why = None;
        self.waits = true;
        if let Some(recording) = &recording {
            self.stopped = Some(recording.clone());
            self.goes.insert(recording.clone());
            self.untold.insert(recording.clone());
        }
        recording
    }

    /// It is decided now what becomes of `recording`. True: somebody said no to it until this moment, so it goes. In one step
    /// with [`Self::no`]: either this finds the no, or the no finds nothing any more.
    pub fn decided(&mut self, recording: &str) -> bool {
        self.over.take_if(|over| over == recording);
        self.goes(recording)
    }

    /// Whether somebody said no to `recording`.
    pub fn goes(&self, recording: &str) -> bool {
        self.goes.contains(recording)
    }

    /// Whether the person still has to be told that `recording` went after a no: its call is over, so no step says it. Once.
    pub fn must_tell(&mut self, recording: &str) -> bool {
        self.untold.remove(recording) && !self.now.step().is_some_and(|step| step.refused())
    }

    /// Somebody signed out: nothing of their call stays, only a no to a recording that is still being finished.
    pub fn forget(&mut self) {
        *self = Self { goes: std::mem::take(&mut self.goes), ..Self::default() };
    }

    pub fn ask_again(&mut self) {
        // The question comes once that recording is gone: a yes before it would find the capture still busy.
        if self.ending() {
            return;
        }
        if let Some(step) = self.now.step() {
            step.ask_again();
        }
        (self.why, self.stopped) = (None, None);
    }

    /// The capture of `recording` has begun with `yes`. False when the yes no longer counts (somebody said no meanwhile, or the
    /// call is over): the recording must go. In one step with [`Self::no`]: either a no finds the recording, or this finds the no.
    pub fn began(&mut self, recording: &str, yes: &Yes) -> bool {
        if !self.now.still(yes) {
            self.stopped = Some(recording.to_owned());
            return false;
        }
        let pressed_at = yes.pressed.iter().map(|(_, at)| *at).max().unwrap_or_default();
        self.given = Some(Given { recording: recording.to_owned(), kind: yes.kind, pressed_at });
        (self.waits, self.stopped) = (false, None);
        true
    }

    /// The start after the yes is through. `why`: it did not begin, so what was pressed counts again and one press tries once
    /// more, while nothing changed in between.
    pub fn start_ended(&mut self, yes: Option<Yes>, why: Option<String>) {
        self.starting = false;
        if why.is_some()
            && let Some(yes) = yes
            && self.now.still(&yes)
        {
            self.why = why;
            if let Some(step) = self.now.step() {
                step.did_not_start(yes);
            }
        }
    }

    /// Whether the recording ended because somebody said no: the call window says so itself.
    pub fn stopped(&self, recording: &str) -> bool {
        self.stopped.as_deref() == Some(recording)
    }

    /// The recording that ran is over. The next start asks again.
    pub fn recording_over(&mut self) {
        // None: a voice note ended, or a recording from before the window was switched on.
        let Some(given) = self.given.take() else { return };
        if self.stopped.as_deref() == Some(&given.recording) {
            return;
        }
        (self.waits, self.over) = (false, Some(given.recording));
        if !self.now.end_is_told(self.finds_calls) {
            self.now.over();
        }
    }

    /// The app tells that the call in `app` is over.
    pub fn call_over(&mut self, app: &str) {
        if self.now.ended(app) {
            (self.waits, self.why, self.stopped) = (false, None, None);
        }
    }

    pub fn window_closed(&mut self) {
        // The yes is given and its start is under way: only a no takes it back.
        if self.starting {
            return;
        }
        self.now.window_closed(self.finds_calls);
        if self.now.step().is_none() {
            (self.waits, self.why, self.stopped) = (false, None, None);
        }
    }

    /// Somebody said no to the recording that runs, and it is being finished to be deleted.
    pub fn ending(&self) -> bool {
        self.given.as_ref().is_some_and(|given| self.goes(&given.recording))
    }

    /// The step to draw: while a start waits and nothing is recorded, and from a no on, not only once its recording is gone.
    pub fn step(&mut self) -> Option<&Step> {
        if !self.waits || (self.given.is_some() && !self.ending()) {
            return None;
        }
        self.now.step().map(|step| &*step)
    }

    /// The start after the yes is under way: only a no counts now.
    pub fn starting(&self) -> bool {
        self.starting
    }

    /// The step in the window comes after a recording that was deleted: then "nothing was heard" would not be true.
    pub fn after_a_stop(&self) -> bool {
        self.stopped.is_some()
    }

    /// The yes that still counts. Not after a no, or the sign would stand there until the whole call is written.
    pub fn given(&self) -> Option<&Given> {
        self.given.as_ref().filter(|_| !self.ending())
    }

    pub fn why(&self) -> Option<&str> {
        self.why.as_deref()
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const Q: Question = Question::RecordAndTranslate;

    fn wants(captions: bool) -> Wants {
        Wants { captions, project: None }
    }

    /// A press of Record in `app`, then "Everybody said yes".
    fn pressed_and_agreed(held: &mut Held, app: &str) -> Start {
        assert!(held.ask(app, Kind::Recording, true, false, wants(true)));
        held.yes(Q, 5).expect("every question has its yes")
    }

    #[test]
    fn a_start_goes_on_only_with_the_yes_of_the_call_that_is_there() {
        let mut held = Held::default();
        assert!(held.may_start(false, Kind::Recording, None), "the window is off: as always");
        assert!(!held.may_start(true, Kind::Recording, None));
        let start = pressed_and_agreed(&mut held, "zoom");
        assert!(held.may_start(true, Kind::Recording, Some(&start.yes)));
        assert!(!held.may_start(true, Kind::ReadOnly, Some(&start.yes)), "asked for the other kind");
        held.no();
        assert!(!held.may_start(true, Kind::Recording, Some(&start.yes)), "somebody said no while it was on its way");
    }

    #[test]
    fn the_start_after_the_yes_is_the_one_that_waited() {
        let mut held = Held::default();
        // The app found it, then the person pressed for it in a project, then the assistant wanted captions.
        assert!(held.ask("zoom", Kind::Recording, false, true, wants(false)));
        assert!(held.ask("other", Kind::Recording, true, false, Wants { captions: false, project: Some(crate::audio::IntoProject::picked("p-1".into())) }));
        assert!(!held.ask("zoom", Kind::Recording, false, true, wants(true)), "the backup opens nothing a second time");
        let start = held.yes(Q, 5).unwrap();
        assert_eq!((start.source.as_str(), start.by_itself), ("zoom", true), "it ends by itself, also after a press");
        assert_eq!(start.wants, Wants { captions: true, project: Some(crate::audio::IntoProject::picked("p-1".into())) });
        // Another call brings its own.
        assert!(held.ask("teams", Kind::Recording, true, false, wants(false)));
        held.start_ended(Some(start.yes), Some("no microphone".into()));
        assert_eq!(held.why(), None, "the reason belongs to the call before");
        let start = held.yes(Q, 6).unwrap();
        assert_eq!((start.source.as_str(), start.by_itself, start.wants), ("teams", false, wants(false)));
    }

    #[test]
    fn record_on_the_chip_ends_by_itself_too() {
        let mut held = Held::default();
        assert!(held.ask("other", Kind::Recording, true, true, wants(true)), "a press");
        assert!(!held.ask("other", Kind::Recording, false, true, wants(true)), "then the app follows the same call");
        assert!(held.yes(Q, 1).unwrap().by_itself);
    }

    #[test]
    fn two_presses_start_one_recording() {
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        assert_eq!(held.yes(Q, 6), None, "it is on its way");
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        assert_eq!(held.yes(Q, 7), None, "it runs");
        assert!(held.step().is_none(), "nothing is asked while it runs");
        assert_eq!(held.given(), Some(&Given { recording: "rec-1".into(), kind: Kind::Recording, pressed_at: 5 }));
    }

    #[test]
    fn a_start_that_failed_says_why_and_one_press_tries_again() {
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        held.start_ended(Some(start.yes), Some("no microphone".into()));
        assert_eq!(held.why(), Some("no microphone"));
        assert_eq!(held.step().unwrap().answers(), [(Q, Some(5))], "the answer stays");
        let start = held.yes(Q, 9).expect("one press");
        assert_eq!(held.why(), None);
        assert_eq!(start.yes.to_keep(), [(Q, 5)], "what was pressed first");
    }

    #[test]
    fn a_no_stops_the_recording_or_the_recording_finds_the_no() {
        // After the start.
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        assert_eq!(held.no().as_deref(), Some("rec-1"));
        assert!(held.stopped("rec-1") && !held.stopped("rec-2"));
        held.recording_over();
        assert!(held.step().is_some_and(Step::refused), "the window says it, and the next press does not ask as if nothing was said");
        assert!(held.after_a_stop());
        assert!(!held.ask("zoom", Kind::Recording, false, true, wants(true)), "the app asks nothing by itself after a no");
        held.ask_again();
        assert!(!held.after_a_stop() && held.step().is_some_and(|step| !step.refused()));

        // Between the two: the capture runs, its captions still begin.
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        assert!(held.began("rec-1", &start.yes));
        assert_eq!(held.no().as_deref(), Some("rec-1"));
        held.start_ended(Some(start.yes), None);
        held.recording_over();
        assert!(held.step().is_some_and(Step::refused));

        // Before its capture has begun: nothing to stop yet, and the start finds the no.
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        assert_eq!(held.no(), None);
        assert!(!held.began("rec-1", &start.yes));
        assert!(held.stopped("rec-1") && held.given().is_none());
        held.start_ended(Some(start.yes), Some("waits".into()));
        assert_eq!(held.why(), None);
        assert_eq!(held.step().unwrap().answers(), [(Q, None)], "no yes comes back over a no");
        assert!(held.step().unwrap().refused());
    }

    /// `app`'s recording "rec-1" ran after its yes and is over now; its files are being finished.
    fn just_over(app: &str, finds_calls: bool) -> Held {
        let mut held = Held::default();
        held.finds_calls(finds_calls);
        let start = pressed_and_agreed(&mut held, app);
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        held.recording_over();
        held
    }

    #[test]
    fn a_no_at_the_very_end_of_a_call_still_deletes_it() {
        // While its files are being finished, before the recorder is through.
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        assert_eq!(held.no().as_deref(), Some("rec-1"));
        held.recording_over();
        assert!(!held.decided("rec-2"), "never another one");
        assert!(held.decided("rec-1"), "found where it is decided");
        assert!(held.step().is_some_and(Step::refused) && held.after_a_stop());
        assert!(!held.must_tell("rec-1"), "the window says it");

        // Between that and the decision. The app follows the call, or nothing tells its end.
        for (app, finds) in [("zoom", true), ("zoom", false), ("other", true)] {
            let mut held = just_over(app, finds);
            assert_eq!(held.no().as_deref(), Some("rec-1"), "{app}");
            assert!(held.decided("rec-1"), "{app}");
            let window = held.step().is_some_and(Step::refused);
            assert_eq!(window, finds && app == "zoom", "{app}: a call that is over has no step");
            assert_eq!(held.must_tell("rec-1"), !window, "{app}: somebody says it");
            assert!(!held.must_tell("rec-1"), "{app}: once");
        }

        // What comes next changes nothing for it: asked again, the next call, a sign-out.
        let after: [fn(&mut Held); 3] = [Held::ask_again, |held| assert!(held.ask("teams", Kind::Recording, true, false, wants(true))), Held::forget];
        for next in after {
            let mut held = just_over("zoom", true);
            held.no();
            next(&mut held);
            assert!(held.decided("rec-1"));
        }
    }

    #[test]
    fn a_no_shows_at_once_and_the_question_comes_when_that_recording_is_gone() {
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        assert!(held.step().is_none() && held.given().is_some());
        assert_eq!(held.no().as_deref(), Some("rec-1"));
        assert!(held.ending() && held.given().is_none(), "nobody's yes stands there any more");
        assert!(held.step().is_some_and(|step| step.refused()) && held.after_a_stop());
        held.ask_again();
        assert!(held.step().is_some_and(|step| step.refused()), "not before the recording is gone");
        assert!(held.yes(Q, 6).is_none());
        held.recording_over();
        assert!(!held.ending());
        held.ask_again();
        assert!(held.step().is_some_and(|step| !step.refused()));
        assert!(held.yes(Q, 7).is_some(), "and then everybody can say yes again");
    }

    #[test]
    fn a_no_that_came_too_late_says_nothing_of_a_recording_that_is_kept() {
        let mut held = just_over("zoom", true);
        assert!(!held.decided("rec-1"), "nobody said no");
        assert_eq!(held.no(), None);
        assert!(held.step().is_none(), "neither \"deleted\" nor \"nothing was heard\"");
        assert!(!held.stopped("rec-1") && !held.goes("rec-1") && !held.must_tell("rec-1"));
        // The next recording of the same call asks as always, and a no before it is not for the one before.
        let mut held = just_over("zoom", true);
        assert!(held.ask("teams", Kind::Recording, true, false, wants(true)));
        assert_eq!(held.no(), None);
        assert!(!held.decided("rec-1") && !held.after_a_stop());
        // Also in the same call, and also when nothing decided about the one before (it was discarded, or the app quit).
        let mut held = just_over("zoom", true);
        assert!(held.ask("zoom", Kind::Recording, true, false, wants(true)));
        assert_eq!(held.no(), None);
        assert!(!held.after_a_stop());
    }

    #[test]
    fn a_no_to_one_recording_says_nothing_of_the_next() {
        let mut held = just_over("zoom", true);
        assert_eq!(held.no().as_deref(), Some("rec-1"));
        held.ask_again();
        let start = held.yes(Q, 9).expect("asked again, and everybody said yes");
        assert!(held.began("rec-2", &start.yes));
        held.start_ended(Some(start.yes), None);
        held.recording_over();
        assert!(held.decided("rec-1") && !held.decided("rec-2"));
        assert!(!held.after_a_stop() && !held.must_tell("rec-2"));
    }

    #[test]
    fn a_no_to_the_next_recording_never_takes_back_the_no_to_the_one_before() {
        // The files of the first are still being finished: a quit let go of it, and the next one began beside them.
        let mut held = just_over("zoom", true);
        assert_eq!(held.no().as_deref(), Some("rec-1"));
        held.ask_again();
        let start = held.yes(Q, 9).unwrap();
        assert!(held.began("rec-2", &start.yes));
        held.start_ended(Some(start.yes), None);
        assert_eq!(held.no().as_deref(), Some("rec-2"));
        assert!(held.goes("rec-1") && held.goes("rec-2") && !held.goes("rec-3"));
        assert!(held.decided("rec-1") && held.decided("rec-2"), "both go");
        // Signed out meanwhile: a no stays a no.
        held.forget();
        assert!(held.goes("rec-1") && held.goes("rec-2"));
    }

    #[test]
    fn whoever_said_no_to_two_recordings_is_told_of_both() {
        let mut held = just_over("zoom", true);
        assert_eq!(held.no().as_deref(), Some("rec-1"));
        held.ask_again();
        let start = held.yes(Q, 9).unwrap();
        assert!(held.began("rec-2", &start.yes));
        held.start_ended(Some(start.yes), None);
        assert_eq!(held.no().as_deref(), Some("rec-2"));
        // The call is over, so no window says it any more.
        held.recording_over();
        held.call_over("zoom");
        assert!(held.must_tell("rec-1") && held.must_tell("rec-2"));
        assert!(!held.must_tell("rec-1") && !held.must_tell("rec-2"), "once each");
    }

    #[test]
    fn a_window_closed_right_after_the_yes_takes_nothing_back() {
        for (app, finds) in [("other", true), ("other", false), ("zoom", false), ("zoom", true)] {
            let mut held = Held::default();
            held.finds_calls(finds);
            let start = pressed_and_agreed(&mut held, app);
            assert!(held.starting());
            held.window_closed();
            assert!(held.began("rec-1", &start.yes), "{app}, finds calls: {finds}");
            held.start_ended(Some(start.yes), None);
            assert!(!held.starting());
            // Closed during the recording and after it: as before.
            held.recording_over();
            held.window_closed();
            assert!(held.step().is_none());

            // It did not start: the reason waits, and closing the window then forgets it as always.
            let mut held = Held::default();
            held.finds_calls(finds);
            let start = pressed_and_agreed(&mut held, app);
            held.window_closed();
            held.start_ended(Some(start.yes), Some("no microphone".into()));
            assert_eq!(held.why(), Some("no microphone"), "{app}");
            assert!(held.step().is_some());
            held.window_closed();
            assert_eq!(held.step().is_some(), finds && app == "zoom");
        }
    }

    #[test]
    fn a_no_still_wins_over_a_start_whose_window_was_closed() {
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "other");
        held.no();
        held.window_closed();
        assert!(!held.began("rec-1", &start.yes));
    }

    #[test]
    fn a_no_is_never_for_a_recording_that_had_no_yes() {
        // It ran before the window was switched on: nothing here may delete it.
        let mut held = Held::default();
        assert_eq!(held.no(), None);
        held.recording_over();
        assert!(held.step().is_none());
    }

    #[test]
    fn the_next_call_is_asked_for_even_when_nobody_told_the_end_of_the_one_before() {
        // The shortcut knows no app: its recording's end is the end of the call.
        let mut held = Held::default();
        held.finds_calls(true);
        let start = pressed_and_agreed(&mut held, "other");
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        held.recording_over();
        assert!(held.step().is_none());
        assert!(held.ask("zoom", Kind::Recording, false, true, wants(true)), "a new call opens the window");

        // The app finds no calls (its switch is off), so also a call with a name ends with its recording.
        let mut held = Held::default();
        let start = pressed_and_agreed(&mut held, "zoom");
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        held.recording_over();
        assert!(!held.decided("rec-1"));
        let round = held.round();
        assert_eq!(round, None);

        // A found call goes on after its recording was stopped by hand: it asks nothing by itself, a press does.
        let mut held = Held::default();
        held.finds_calls(true);
        assert!(held.ask("zoom", Kind::Recording, false, true, wants(true)));
        let start = held.yes(Q, 1).unwrap();
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        held.recording_over();
        assert!(held.step().is_none(), "nothing waits");
        assert!(!held.ask("zoom", Kind::Recording, false, true, wants(true)));
        assert!(held.ask("zoom", Kind::Recording, true, false, wants(true)));
        held.call_over("zoom");
        assert!(held.step().is_none());
    }

    #[test]
    fn the_end_of_a_call_is_for_that_call_alone() {
        let mut held = Held::default();
        held.ask("teams", Kind::Recording, true, false, wants(true));
        held.call_over("zoom");
        assert!(held.step().is_some(), "another app's call");
        held.call_over("teams");
        assert!(held.step().is_none());
        // The recording still runs for a moment then, and a no still finds it.
        let start = pressed_and_agreed(&mut held, "zoom");
        assert!(held.began("rec-1", &start.yes));
        held.start_ended(Some(start.yes), None);
        held.call_over("zoom");
        assert_eq!(held.no().as_deref(), Some("rec-1"));
    }

    #[test]
    fn a_closed_window_keeps_the_question_of_a_found_call_and_no_half_answer() {
        let mut held = Held::default();
        held.finds_calls(true);
        held.ask("zoom", Kind::Recording, false, true, wants(true));
        held.window_closed();
        assert!(held.step().is_some(), "the call waits, unheard");
        held.no();
        held.window_closed();
        assert!(held.step().is_some_and(Step::refused), "a no stays for the whole call");

        let mut held = Held::default();
        held.finds_calls(true);
        held.ask("other", Kind::Recording, true, false, wants(true));
        held.no();
        held.window_closed();
        assert!(held.step().is_none(), "nobody tells the end of this one");
    }

    #[test]
    fn a_call_that_ended_while_its_recording_began_leaves_none() {
        let mut held = Held::default();
        held.ask("zoom", Kind::Recording, false, true, wants(true));
        let start = held.yes(Q, 1).unwrap();
        held.call_over("zoom");
        assert!(!held.began("rec-1", &start.yes), "it would record on with no call");
        assert!(held.stopped("rec-1"));
        held.start_ended(Some(start.yes), Some("waits".into()));
        assert!(held.step().is_none() && held.why().is_none());
    }
}
