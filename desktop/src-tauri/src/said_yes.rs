//! "Everybody said yes" (flag `md_window`): with the call window on, no sound of a call is taken before the person has said
//! that everybody on it agreed. Here is the rule alone: what is asked, what was answered for the call that is there now, and
//! whether it may start. No window, no clock and no words: times come from outside, and the window draws what stands here.
//!
//! What is written down is what the person pressed and when, never that anybody agreed.

use std::sync::atomic::{AtomicU64, Ordering};

use serde::{Deserialize, Serialize};

use crate::call_guard::IN_PERSON_SOURCE as NO_APP;

pub mod gate;
mod held;
#[cfg(test)]
mod in_calls;

/// What is about to begin.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Kind {
    /// The call is recorded and translated.
    Recording,
    /// "Read only, keep nothing": the call is translated and nothing of it stays.
    ReadOnly,
}

/// One question about everybody on the call.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Question {
    RecordAndTranslate,
    Record,
    Translate,
}

/// Asked before a recording. One yes for each instead of one for both: `&[Question::Record, Question::Translate]`.
pub const BEFORE_RECORDING: &[Question] = &[Question::RecordAndTranslate];
/// Asked before "Read only".
pub const BEFORE_READ_ONLY: &[Question] = &[Question::Translate];

impl Kind {
    pub fn asks(self) -> &'static [Question] {
        match self {
            Kind::Recording => BEFORE_RECORDING,
            Kind::ReadOnly => BEFORE_READ_ONLY,
        }
    }
}

/// One round of asking: from the question to a no, or to the next time it is asked. No two are the same, in no two calls.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Round(u64);

impl Round {
    fn new() -> Self {
        static LAST: AtomicU64 = AtomicU64::new(0);
        Self(LAST.fetch_add(1, Ordering::Relaxed))
    }
}

/// The step before one call: its questions, and what the person pressed.
#[derive(Debug, PartialEq, Eq)]
pub struct Step {
    kind: Kind,
    /// Each question and when its yes was pressed (Unix time in ms).
    answers: Vec<(Question, Option<u64>)>,
    refused: bool,
    round: Round,
}

impl Step {
    pub fn new(kind: Kind) -> Self {
        Self::asking(kind, kind.asks())
    }

    fn asking(kind: Kind, questions: &[Question]) -> Self {
        Self { kind, answers: questions.iter().map(|q| (*q, None)).collect(), refused: false, round: Round::new() }
    }

    pub fn kind(&self) -> Kind {
        self.kind
    }

    /// Which question it is: no other has the same.
    pub fn round(&self) -> Round {
        self.round
    }

    pub fn answers(&self) -> &[(Question, Option<u64>)] {
        &self.answers
    }

    /// Somebody said no: nothing starts, whatever else was pressed, until the person asks again.
    pub fn refused(&self) -> bool {
        self.refused
    }

    /// "Everybody said yes" to `question`, pressed at `at_ms`. False when it is not asked here or somebody said no.
    pub fn everybody_said_yes(&mut self, question: Question, at_ms: u64) -> bool {
        if self.refused {
            return false;
        }
        match self.answers.iter_mut().find(|(q, _)| *q == question) {
            Some((_, at)) => {
                // Pressed twice: the first press stays.
                at.get_or_insert(at_ms);
                true
            }
            None => false,
        }
    }

    pub fn someone_said_no(&mut self) {
        self.refused = true;
        self.start_over();
    }

    /// Asked again after a no: every question from the start.
    pub fn ask_again(&mut self) {
        self.refused = false;
        self.start_over();
    }

    /// Nothing that was pressed before counts any more, also not a yes that is under way to a start.
    fn start_over(&mut self) {
        self.round = Round::new();
        self.forget();
    }

    fn forget(&mut self) {
        self.answers.iter_mut().for_each(|(_, at)| *at = None);
    }

    /// The yes to start with, once every question has one. It is taken out: the next start asks again.
    pub fn take_yes(&mut self) -> Option<Yes> {
        if self.refused || self.answers.is_empty() {
            return None;
        }
        let pressed = self.answers.iter().map(|(q, at)| at.map(|at| (*q, at))).collect::<Option<Vec<_>>>()?;
        self.forget();
        Some(Yes { kind: self.kind, pressed, round: self.round, by_hand: false })
    }

    /// The start this yes was taken for did not begin: what was pressed counts again, so one press can try once more. Only
    /// in the round it was pressed in: after a no, once it was asked again, and for another call it is worth nothing.
    pub fn did_not_start(&mut self, yes: Yes) {
        if self.round != yes.round {
            return;
        }
        for (question, pressed_at) in yes.pressed {
            if let Some((_, at)) = self.answers.iter_mut().find(|(q, _)| *q == question) {
                // Pressed again meanwhile: the newer press stays.
                at.get_or_insert(pressed_at);
            }
        }
    }
}

/// Every question of a step was answered with yes. Only [`Step::take_yes`] makes one, and it cannot be copied, so one yes
/// never starts two calls.
#[derive(Debug, PartialEq, Eq)]
pub struct Yes {
    kind: Kind,
    pressed: Vec<(Question, u64)>,
    round: Round,
    /// Its start was asked for by hand last, not by the app nor with Record on a call's question ([`held::Held::yes`]).
    by_hand: bool,
}

impl Yes {
    pub fn kind(&self) -> Kind {
        self.kind
    }

    /// The question it answers.
    pub fn round(&self) -> Round {
        self.round
    }

    /// What the person pressed, and when: what a recording keeps of it. "Read only" keeps nothing.
    pub fn to_keep(&self) -> &[(Question, u64)] {
        match self.kind {
            Kind::Recording => &self.pressed,
            Kind::ReadOnly => &[],
        }
    }
}

/// Whether a call may start now, whoever starts it: a press, a shortcut, a menu, or the app by itself. With the call window
/// off (`window_on`) nothing is asked, as before.
pub fn may_start(window_on: bool, kind: Kind, yes: Option<&Yes>) -> bool {
    !window_on || yes.is_some_and(|yes| yes.kind == kind)
}

/// The call that is there now.
#[derive(Debug, PartialEq, Eq)]
struct Call {
    /// The app it is in. None: started with the shortcut or the menu, which know no app.
    app: Option<String>,
    /// The app found this call by itself, so its recording also ends by itself.
    found: bool,
    step: Step,
    /// What somebody said no to in this call, besides `step`.
    refused: Vec<Kind>,
}

/// The step of the call that is there now.
#[derive(Debug, Default)]
pub struct Now(Option<Call>);

impl Now {
    /// A start of a call in `app` that had no yes. True: the window opens with its question. A call the app found by itself
    /// opens it once, however often it tries again; a press opens it every time.
    ///
    /// A start that knows no app (the shortcut, the menu) means the call that is there, and that call takes the name once it
    /// is found: one call never asks twice because it came under two names. Another app is another call, with its own
    /// answers. Only a press changes the kind: a call in "Read only" never becomes a recording by itself.
    pub fn ask(&mut self, app: &str, kind: Kind, pressed: bool) -> bool {
        let app = Some(app).filter(|app| !app.is_empty() && *app != NO_APP);
        let same = |there: &Call| app.is_none() || there.app.is_none() || there.app.as_deref() == app;
        let Some(call) = self.0.as_mut().filter(|there| same(there)) else {
            self.0 = Some(Call { app: app.map(str::to_owned), found: !pressed, step: Step::new(kind), refused: Vec::new() });
            return true;
        };
        if call.app.is_none() {
            call.app = app.map(str::to_owned);
        }
        call.found |= !pressed;
        if pressed && call.step.kind != kind {
            call.change_to(kind);
        }
        pressed
    }

    pub fn step(&mut self) -> Option<&mut Step> {
        self.0.as_mut().map(|call| &mut call.step)
    }

    /// Asked once more right before the recording begins, as a start takes a moment: whether `yes` still counts. Not when
    /// somebody said no meanwhile, the person asked again or changed the kind, or the call is over or another one: each of
    /// them begins a new round.
    pub fn still(&self, yes: &Yes) -> bool {
        self.0.as_ref().is_some_and(|call| call.step.round == yes.round)
    }

    /// What the start after the yes needs: the app of the call, and whether the app found it by itself.
    pub fn call(&self) -> Option<(&str, bool)> {
        self.0.as_ref().map(|call| (call.app.as_deref().unwrap_or(NO_APP), call.found))
    }

    /// The app follows the call that is there, whoever started it: it tells its end, and its recording ends with it.
    pub fn follow(&mut self) {
        if let Some(call) = self.0.as_mut() {
            call.found = true;
        }
    }

    /// The call is over: its answers go with it.
    pub fn over(&mut self) {
        self.0 = None;
    }

    /// The app tells that a call in `app` is over. True when it was this one.
    pub fn ended(&mut self, app: &str) -> bool {
        let this = self.0.as_ref().is_some_and(|call| call.app.as_deref().is_none_or(|there| there == app));
        if this {
            self.over();
        }
        this
    }

    /// Whether anything will tell the end of this call: the app follows it, or will find it, as it has a name and the app
    /// finds calls by itself now (`finds_calls`).
    pub fn end_is_told(&self, finds_calls: bool) -> bool {
        self.0.as_ref().is_some_and(|call| call.found || (finds_calls && call.app.is_some()))
    }

    /// The window was closed. A half-given answer never waits, and where nothing tells the end of the call all of it goes now:
    /// it must not wait for the next call.
    pub fn window_closed(&mut self, finds_calls: bool) {
        if !self.end_is_told(finds_calls) {
            self.over();
        } else if let Some(step) = self.step() {
            step.forget();
        }
    }
}

impl Call {
    /// Its other kind, with its own questions. A no stays with what it was said to.
    fn change_to(&mut self, kind: Kind) {
        let mut step = Step::new(kind);
        step.refused = self.refused.contains(&kind);
        let before = std::mem::replace(&mut self.step, step);
        self.refused.retain(|refused| *refused != before.kind && *refused != kind);
        if before.refused {
            self.refused.push(before.kind);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const BOTH: &[Question] = &[Question::Record, Question::Translate];

    #[test]
    fn a_no_while_the_recording_is_being_started_still_counts() {
        /// A call whose yes was just taken for its start.
        fn under_way() -> (Now, Yes) {
            let mut now = Now::default();
            now.ask("zoom", Kind::Recording, true);
            let step = now.step().unwrap();
            step.kind().asks().iter().for_each(|q| assert!(step.everybody_said_yes(*q, 1)));
            let yes = step.take_yes().unwrap();
            (now, yes)
        }
        let after = |what: fn(&mut Now)| {
            let (mut now, yes) = under_way();
            what(&mut now);
            now.still(&yes)
        };
        assert!(after(|_| ()), "nothing happened meanwhile");
        assert!(after(|now| assert!(!now.ask("zoom", Kind::Recording, false))), "the app only tried again");
        assert!(!after(|now| now.step().unwrap().someone_said_no()), "somebody said no");
        assert!(!after(|now| now.step().unwrap().ask_again()), "it is being asked again");
        assert!(!after(|now| assert!(now.ask("zoom", Kind::ReadOnly, true))), "another kind");
        assert!(!after(|now| assert!(now.ask("teams", Kind::Recording, false))), "another call");
        assert!(!after(Now::over), "the call is over");
    }

    #[test]
    fn nothing_starts_before_the_yes_and_the_yes_says_what_was_pressed_and_when() {
        let mut step = Step::new(Kind::Recording);
        assert_eq!(step.take_yes(), None, "nothing answered");
        assert!(!may_start(true, Kind::Recording, None));

        assert!(step.everybody_said_yes(Question::RecordAndTranslate, 1_000));
        assert!(step.everybody_said_yes(Question::RecordAndTranslate, 2_000), "pressed twice");
        let yes = step.take_yes().expect("every question has its yes");
        assert!(may_start(true, Kind::Recording, Some(&yes)));
        assert_eq!(yes.to_keep(), [(Question::RecordAndTranslate, 1_000)], "the first press");
        assert_eq!(step.take_yes(), None, "one yes, one start");
    }

    #[test]
    fn with_the_call_window_off_nothing_is_asked() {
        assert!(may_start(false, Kind::Recording, None));
        assert!(may_start(false, Kind::ReadOnly, None));
    }

    #[test]
    fn a_no_stops_everything_until_the_person_asks_again() {
        let mut step = Step::asking(Kind::Recording, BOTH);
        step.everybody_said_yes(Question::Record, 1);
        step.everybody_said_yes(Question::Translate, 2);
        step.someone_said_no();
        assert!(step.refused());
        assert_eq!(step.take_yes(), None, "also when every yes was pressed before it");
        assert!(!step.everybody_said_yes(Question::Record, 3), "no yes over a no");

        step.ask_again();
        assert!(!step.refused());
        assert_eq!(step.take_yes(), None, "and nothing of before counts");
        step.everybody_said_yes(Question::Record, 4);
        step.everybody_said_yes(Question::Translate, 5);
        assert!(step.take_yes().is_some());
    }

    #[test]
    fn two_questions_need_two_yeses() {
        let mut step = Step::asking(Kind::Recording, BOTH);
        step.everybody_said_yes(Question::Record, 7);
        assert_eq!(step.take_yes(), None, "one of two");
        assert_eq!(step.answers(), [(Question::Record, Some(7)), (Question::Translate, None)], "and the first is not lost by trying");
        step.everybody_said_yes(Question::Translate, 9);
        assert_eq!(step.take_yes().unwrap().to_keep(), [(Question::Record, 7), (Question::Translate, 9)]);
    }

    #[test]
    fn a_step_without_a_question_starts_nothing() {
        assert_eq!(Step::asking(Kind::Recording, &[]).take_yes(), None);
    }

    /// Whatever the lists become: both things are asked before a recording, and "Read only" never speaks of recording.
    #[test]
    fn each_kind_asks_for_all_it_does_and_for_nothing_else() {
        let covers = |kind: Kind, what: Question| kind.asks().iter().any(|q| *q == what || *q == Question::RecordAndTranslate);
        assert!(covers(Kind::Recording, Question::Record) && covers(Kind::Recording, Question::Translate));
        assert_eq!(Kind::ReadOnly.asks(), [Question::Translate]);
        let mut step = Step::new(Kind::ReadOnly);
        assert!(!step.everybody_said_yes(Question::Record, 1), "not asked here");
    }

    #[test]
    fn a_yes_to_reading_is_no_yes_to_a_recording_and_leaves_nothing() {
        let mut step = Step::new(Kind::ReadOnly);
        step.everybody_said_yes(Question::Translate, 1);
        let yes = step.take_yes().unwrap();
        assert!(may_start(true, Kind::ReadOnly, Some(&yes)));
        assert!(!may_start(true, Kind::Recording, Some(&yes)));
        assert!(yes.to_keep().is_empty());
    }

    #[test]
    fn a_call_the_app_found_opens_the_window_once_and_a_press_always() {
        let mut now = Now::default();
        assert!(now.ask("whatsapp", Kind::Recording, false), "a call is found");
        assert!(!now.ask("whatsapp", Kind::Recording, false), "found again a moment later");
        assert!(now.ask("whatsapp", Kind::Recording, true), "Record was pressed");

        now.step().unwrap().someone_said_no();
        assert!(!now.ask("whatsapp", Kind::Recording, false), "somebody said no: it does not come back by itself");
        assert!(now.ask("whatsapp", Kind::Recording, true));
        assert!(now.step().unwrap().refused(), "and a press shows that no");
    }

    #[test]
    fn a_yes_belongs_to_one_call() {
        for next in [("zoom", Kind::Recording, false), ("whatsapp", Kind::ReadOnly, true)] {
            let mut now = Now::default();
            now.ask("whatsapp", Kind::Recording, false);
            now.step().unwrap().everybody_said_yes(Question::RecordAndTranslate, 1);
            assert!(now.ask(next.0, next.1, next.2), "another call: {next:?}");
            assert_eq!(now.step().unwrap().take_yes(), None, "with its own answers: {next:?}");
        }
        let mut now = Now::default();
        now.ask("whatsapp", Kind::Recording, false);
        now.step().unwrap().everybody_said_yes(Question::RecordAndTranslate, 1);
        now.over();
        assert!(now.step().is_none());
        assert!(now.ask("whatsapp", Kind::Recording, false), "the next call in the same app asks again");
        assert_eq!(now.step().unwrap().take_yes(), None);
    }

    #[test]
    fn a_no_after_the_shortcut_holds_when_the_app_then_finds_the_same_call() {
        let mut now = Now::default();
        now.ask("other", Kind::Recording, true); // toggle_recording
        assert_eq!(now.call(), Some(("other", false)));
        now.step().unwrap().someone_said_no();
        assert!(!now.ask("zoom", Kind::Recording, false), "opens again by itself after a no");
        assert_eq!(now.call(), Some(("zoom", true)), "a start after a later yes ends with the call");
        assert!(now.ask("whatsapp", Kind::Recording, false), "a call in another app is another call");
    }

    #[test]
    fn the_shortcut_does_not_throw_away_what_was_answered_for_the_found_call() {
        let mut now = Now::default();
        now.ask("zoom", Kind::Recording, false);
        now.step().unwrap().someone_said_no();
        assert!(now.ask("other", Kind::Recording, true));
        assert!(now.step().unwrap().refused(), "a press shows that no");
        assert_eq!(now.call(), Some(("zoom", true)));
    }

    #[test]
    fn a_backup_start_does_not_replace_read_only() {
        let mut now = Now::default();
        now.ask("zoom", Kind::ReadOnly, true);
        assert!(!now.ask("zoom", Kind::Recording, false), "the window opens over a call in Read only");
        assert_eq!(now.step().unwrap().kind(), Kind::ReadOnly);
    }

    #[test]
    fn a_no_stays_with_what_it_was_said_to() {
        let mut now = Now::default();
        now.ask("zoom", Kind::Recording, true);
        now.step().unwrap().someone_said_no();
        now.ask("zoom", Kind::ReadOnly, true);
        assert!(!now.step().unwrap().refused(), "to be recorded, not to be translated");
        now.ask("zoom", Kind::Recording, true);
        assert!(now.step().unwrap().refused(), "and it is still there");
        now.step().unwrap().ask_again();
        now.ask("zoom", Kind::ReadOnly, true);
        now.ask("zoom", Kind::Recording, true);
        assert!(!now.step().unwrap().refused(), "asked again");
    }

    #[test]
    fn a_start_that_did_not_begin_gives_the_yes_back_but_never_over_a_no() {
        let mut step = Step::new(Kind::Recording);
        step.everybody_said_yes(Question::RecordAndTranslate, 5);
        let yes = step.take_yes().unwrap();
        step.did_not_start(yes);
        let yes = step.take_yes().expect("one press tries again");
        assert_eq!(yes.to_keep(), [(Question::RecordAndTranslate, 5)], "with the time of the first press");

        step.someone_said_no();
        step.did_not_start(yes);
        assert_eq!(step.take_yes(), None);
        step.ask_again();
        assert_eq!(step.take_yes(), None);
    }

    /// The start takes its time. What happens meanwhile counts, and an old yes never comes back over it.
    #[test]
    fn an_old_yes_never_comes_back_into_a_new_round_or_another_call() {
        let yes_of = |step: &mut Step, at: u64| {
            step.everybody_said_yes(Question::RecordAndTranslate, at);
            step.take_yes().unwrap()
        };
        let mut step = Step::new(Kind::Recording);
        let yes = yes_of(&mut step, 1);
        step.someone_said_no();
        step.ask_again();
        step.did_not_start(yes);
        assert_eq!(step.take_yes(), None, "no, asked again, and only then the start failed");

        let mut now = Now::default();
        now.ask("zoom", Kind::Recording, true);
        let yes = yes_of(now.step().unwrap(), 1);
        now.over();
        now.ask("zoom", Kind::Recording, true);
        now.step().unwrap().did_not_start(yes);
        assert_eq!(now.step().unwrap().take_yes(), None, "the next call in the same app");

        let yes = yes_of(&mut step, 2);
        step.everybody_said_yes(Question::RecordAndTranslate, 3);
        step.did_not_start(yes);
        assert_eq!(step.take_yes().unwrap().to_keep(), [(Question::RecordAndTranslate, 3)], "a newer press stays");
    }

    #[test]
    fn answers_of_a_call_without_an_app_go_with_the_window() {
        let mut now = Now::default();
        now.ask("other", Kind::Recording, true);
        now.window_closed(true);
        assert!(now.step().is_none());
        now.ask("zoom", Kind::Recording, false);
        now.window_closed(true);
        assert!(now.step().is_some(), "the end of a found call is told");
        // Two questions: one yes alone never waits behind a closed window.
        let mut step = Step::asking(Kind::Recording, BOTH);
        step.everybody_said_yes(Question::Record, 1);
        now.0.as_mut().unwrap().step = step;
        now.window_closed(true);
        assert_eq!(now.step().unwrap().answers(), [(Question::Record, None), (Question::Translate, None)]);
        // With the app's own search for calls off, nothing tells the end of a call that was only pressed for.
        let mut now = Now::default();
        now.ask("zoom", Kind::Recording, true);
        now.window_closed(false);
        assert!(now.step().is_none());
    }
}
