//! "Everybody said yes" (flag `md_window`): with the call window on, no sound of a call is taken before the person has said
//! that everybody on it agreed. Here is the rule alone: what is asked, what was answered for the call that is there now, and
//! whether it may start. No window, no clock and no words: times come from outside, and the window draws what stands here.
//!
//! What is written down is what the person pressed and when, never that anybody agreed.

/// What is about to begin.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Kind {
    /// The call is recorded and translated.
    Recording,
    /// "Read only, keep nothing": the call is translated and nothing of it stays.
    ReadOnly,
}

/// One question about everybody on the call.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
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

/// The step before one call: its questions, and what the person pressed.
#[derive(Debug, PartialEq, Eq)]
pub struct Step {
    kind: Kind,
    /// Each question and when its yes was pressed (Unix time in ms).
    answers: Vec<(Question, Option<u64>)>,
    refused: bool,
}

impl Step {
    pub fn new(kind: Kind) -> Self {
        Self::asking(kind, kind.asks())
    }

    fn asking(kind: Kind, questions: &[Question]) -> Self {
        Self { kind, answers: questions.iter().map(|q| (*q, None)).collect(), refused: false }
    }

    pub fn kind(&self) -> Kind {
        self.kind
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
        self.forget();
    }

    /// Asked again after a no: every question from the start.
    pub fn ask_again(&mut self) {
        self.refused = false;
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
        Some(Yes { kind: self.kind, pressed })
    }
}

/// Every question of a step was answered with yes. Only [`Step::take_yes`] makes one, and it cannot be copied, so one yes
/// never starts two calls.
#[derive(Debug, PartialEq, Eq)]
pub struct Yes {
    kind: Kind,
    pressed: Vec<(Question, u64)>,
}

impl Yes {
    pub fn kind(&self) -> Kind {
        self.kind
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

/// The step of the call that is there now.
#[derive(Debug, Default)]
pub struct Now(Option<(String, Step)>);

impl Now {
    /// A start of a call in `app` that had no yes. True: the window opens with its question. A call the app found by itself
    /// opens it once, however often it tries again; a press opens it every time. Another app or the other kind is another
    /// call, with its own answers.
    pub fn ask(&mut self, app: &str, kind: Kind, pressed: bool) -> bool {
        let same = self.0.as_ref().is_some_and(|(there, step)| there == app && step.kind == kind);
        if !same {
            self.0 = Some((app.to_owned(), Step::new(kind)));
        }
        pressed || !same
    }

    pub fn step(&mut self) -> Option<&mut Step> {
        self.0.as_mut().map(|(_, step)| step)
    }

    /// The call is over: its answers go with it.
    pub fn over(&mut self) {
        self.0 = None;
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const BOTH: &[Question] = &[Question::Record, Question::Translate];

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
}
