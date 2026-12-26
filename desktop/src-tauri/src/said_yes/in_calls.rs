//! The gate and the loop that finds calls, together: trees built by hand and looked at once a second, with the real tracker
//! ([`CallTracker`], [`AskTracker`]) and the real rule ([`Held`]). What `detect` and `gate` do between the two is done here
//! as they do it, and the last test holds them to that.

use super::Kind::Recording as RECORDS;
use super::Question::RecordAndTranslate as Q;
use super::held::{Held, Start, Wants};
use crate::call_rules::Policy;
use crate::detect::decide::{AskTracker, CallTracker, Look, Recording, TreeAudio, Wishes, look};
use crate::detect::state::MicUseEvent;
use crate::settings::Settings;

const CHROME: u32 = 4_200;
const EDGE: u32 = 5_300;

fn tree(root_pid: u32, name: &str, url: Option<&str>) -> TreeAudio {
    TreeAudio {
        root_pid,
        name: name.into(),
        pfn: None,
        capture_active: true,
        render_active: true,
        titles: Vec::new(),
        urls: url.map(str::to_owned).into_iter().collect(),
        test_page: false,
    }
}

/// A page nobody told the app about.
fn page() -> TreeAudio {
    tree(CHROME, "com.google.Chrome", Some("calls.example.test"))
}

fn meet(root_pid: u32) -> TreeAudio {
    tree(root_pid, if root_pid == EDGE { "com.microsoft.edgemac" } else { "com.google.Chrome" }, Some("meet.google.com"))
}

fn whatsapp() -> TreeAudio {
    tree(700, "WhatsApp.exe", None)
}

/// One computer with the call window on.
struct Computer {
    settings: Settings,
    policy: Policy,
    call: CallTracker,
    ask: AskTracker,
    held: Held,
    records: Recording,
    recordings: u32,
    /// Each time the call window came with its question, in seconds.
    opened: Vec<u64>,
    /// Each "Record?" of a page.
    asked: Vec<u64>,
    /// When a recording was stopped because its call was over.
    ended: Vec<u64>,
    now: u64,
}

impl Computer {
    fn new() -> Self {
        let mut held = Held::default();
        held.finds_calls(true);
        Self {
            settings: Settings::default(),
            policy: Policy::default(),
            call: CallTracker::new(),
            ask: AskTracker::default(),
            held,
            records: Recording::Nothing,
            recordings: 0,
            opened: Vec::new(),
            asked: Vec::new(),
            ended: Vec::new(),
            now: 0,
        }
    }

    /// `gate::before_start`, for a start without a yes.
    fn waits(&mut self, app: &str, by_person: bool, follows: bool) {
        if self.held.ask(app, RECORDS, by_person, follows, Wants::default()) {
            self.opened.push(self.now);
        }
    }

    fn see(&mut self, seconds: u64, trees: &[TreeAudio]) -> Look {
        let mut last = None;
        for _ in 0..seconds {
            if self.records == (Recording::Call { by_itself: true }) && self.held.given().is_some() {
                self.call.begun_again();
            }
            let wishes = Wishes::of(&self.settings, &self.policy, true, true);
            let seen = look(&mut self.call, &mut self.ask, self.now * 1_000, trees, &wishes, self.records);
            for source in self.call.over() {
                self.held.call_over(source.as_str());
            }
            self.asked.extend(seen.ask.map(|_| self.now));
            match seen.event {
                Some(MicUseEvent::Start(_)) if self.records != Recording::Nothing => {}
                Some(MicUseEvent::Start(_)) if self.call.adopted().is_some() => self.record_on_the_prompt(CHROME),
                Some(MicUseEvent::Start(source)) => self.waits(source.as_str(), false, true),
                Some(MicUseEvent::Stop(source)) => {
                    self.held.call_over(source.as_str());
                    if self.records == (Recording::Call { by_itself: true }) {
                        self.ended.push(self.now);
                        self.stop();
                    }
                }
                None => {}
            }
            self.now += 1;
            last = Some(seen);
        }
        last.expect("at least one look")
    }

    /// `detect::record_tree`, for Record on the prompt and "Record this call?".
    fn record_on_the_prompt(&mut self, root_pid: u32) {
        self.call.adopt(root_pid);
        for source in self.call.over() {
            self.held.call_over(source.as_str());
        }
        self.waits("other", true, true);
        self.call.waits(root_pid);
        self.ask.declined(root_pid);
    }

    /// "Everybody said yes". False: nothing asked for it.
    fn everybody_said_yes(&mut self) -> bool {
        let Some(Start { by_itself, yes, .. }) = self.held.yes(Q, self.now) else { return false };
        self.recordings += 1;
        let began = self.held.began(&format!("rec-{}", self.recordings), &yes);
        self.held.start_ended(Some(yes), None);
        if began {
            self.records = Recording::Call { by_itself };
        }
        began
    }

    fn someone_said_no(&mut self) {
        if self.held.no().is_some() {
            self.stop();
        }
    }

    /// The recording is over: by hand, by a no, or with its call.
    fn stop(&mut self) {
        self.records = Recording::Nothing;
        self.held.recording_over();
    }

    fn records(&self) -> bool {
        self.records != Recording::Nothing
    }
}

/// Meet is found, everybody says yes, and it is recorded for a while.
fn a_recorded_meet() -> Computer {
    let mut mac = Computer::new();
    mac.see(5, &[meet(EDGE)]);
    assert_eq!(mac.opened, [3]);
    assert!(mac.everybody_said_yes());
    mac.see(20, &[meet(EDGE)]);
    assert!(mac.records());
    mac
}

#[test]
fn a_call_recorded_once_more_after_a_stop_or_a_no_still_ends_with_its_call() {
    for no in [false, true] {
        let mut mac = a_recorded_meet();
        if no { mac.someone_said_no() } else { mac.stop() }
        mac.see(30, &[meet(EDGE)]);
        assert!(!mac.records() && mac.opened == [3], "nothing asks by itself");
        if no { mac.held.ask_again() } else { mac.waits("google_meet", true, false) }
        assert!(mac.everybody_said_yes(), "no: {no}");
        mac.see(600, &[meet(EDGE)]);
        assert!(mac.records() && mac.ended.is_empty());
        let over = mac.now;
        mac.see(30, &[]);
        assert_eq!(mac.ended, [over + 5], "no: {no}: 5 s after the call, as every call's recording");
        assert!(!mac.records());
        // And the next one is asked for as ever.
        mac.see(5, &[meet(EDGE)]);
        assert_eq!(mac.opened.last(), Some(&(over + 33)));
    }
}

#[test]
fn a_call_that_hung_up_as_it_was_recorded_once_more_is_stopped_too() {
    let mut mac = a_recorded_meet();
    mac.stop();
    mac.see(10, &[meet(EDGE)]);
    mac.see(2, &[]);
    mac.waits("google_meet", true, false);
    assert!(mac.everybody_said_yes());
    mac.see(10, &[]);
    assert_eq!((mac.records(), mac.ended.len()), (false, 1));
}

#[test]
fn the_next_call_in_the_same_app_is_asked_for_after_one_was_stopped_or_refused() {
    for no in [false, true] {
        let mut mac = a_recorded_meet();
        if no { mac.someone_said_no() } else { mac.stop() }
        mac.see(30, &[meet(EDGE)]);
        assert_eq!(mac.held.step().is_some(), no, "a no stands in the window for the whole call");
        mac.see(3, &[]);
        assert!(mac.held.step().is_some() == no, "the same call for 3 s");
        mac.see(3, &[]);
        assert!(mac.held.step().is_none(), "it is over");
        let joined = mac.now;
        mac.see(5, &[meet(EDGE)]);
        assert_eq!(mac.opened, [3, joined + 3], "no: {no}");
        assert!(mac.everybody_said_yes());
    }
}

#[test]
fn another_call_of_the_same_app_is_asked_for_while_the_stopped_one_goes_on() {
    let mut mac = a_recorded_meet();
    mac.someone_said_no();
    mac.see(10, &[meet(EDGE)]);
    let both = [meet(EDGE), meet(CHROME)];
    let joined = mac.now;
    mac.see(5, &both);
    assert_eq!(mac.opened, [3, joined + 3]);
    assert!(mac.held.step().is_some_and(|step| !step.refused()), "the no was for the other call");
    assert!(mac.everybody_said_yes());
    // The first one hangs up: that ends neither this recording nor its answers.
    mac.see(60, &[meet(CHROME)]);
    assert!(mac.records() && mac.held.given().is_some());
    mac.see(10, &[]);
    assert!(!mac.records() && mac.ended.len() == 1);
    // One in another app, as before.
    let mut mac = a_recorded_meet();
    mac.stop();
    mac.see(5, &[meet(EDGE), whatsapp()]);
    assert_eq!(mac.opened.len(), 2);
}

#[test]
fn record_on_the_prompt_opens_the_call_window_once_and_a_no_stays_a_no() {
    let mut mac = Computer::new();
    mac.see(5, &[page()]);
    mac.record_on_the_prompt(CHROME);
    assert_eq!((mac.asked.as_slice(), mac.opened.as_slice()), ([3].as_slice(), [5].as_slice()));
    mac.someone_said_no();
    let seen = mac.see(1_200, &[page()]);
    assert_eq!((mac.asked.len(), mac.opened.len()), (1, 1), "neither the prompt nor the window comes back by itself");
    assert!(seen.way_back.is_some_and(|way| !way.missed), "it can still be recorded, quietly");
    // Pressed there, it is asked again, recorded, and over with its call.
    mac.record_on_the_prompt(CHROME);
    mac.held.ask_again();
    assert!(mac.everybody_said_yes());
    assert!(mac.see(60, &[page()]).way_back.is_none() && mac.records());
    mac.see(10, &[]);
    assert!(!mac.records() && mac.ended.len() == 1);
    mac.see(5, &[page()]);
    assert_eq!(mac.asked.len(), 2, "the next call has its question");
}

#[test]
fn a_page_recorded_from_its_prompt_has_its_own_answers_beside_a_call_that_goes_on() {
    // Meet was stopped, or it is found and nobody answered yet; Record is pressed for a page in another browser.
    for stopped in [true, false] {
        let mut mac = if stopped { a_recorded_meet() } else { Computer::new() };
        if stopped {
            mac.stop();
        } else {
            mac.see(5, &[meet(EDGE)]);
        }
        let both = [meet(EDGE), page()];
        mac.see(5, &both);
        mac.record_on_the_prompt(CHROME);
        let start = mac.held.yes(Q, 1).expect("asked");
        assert_eq!((start.source.as_str(), start.by_itself), ("other", true), "stopped: {stopped}: never as Meet's");
        assert!(mac.held.began("rec-9", &start.yes));
        mac.held.start_ended(Some(start.yes), None);
        mac.records = Recording::Call { by_itself: true };
        // Meet hangs up first, then the page.
        mac.see(60, &[page()]);
        assert!(mac.records(), "stopped: {stopped}");
        mac.see(10, &[]);
        assert!(!mac.records() && mac.ended.len() == 1, "stopped: {stopped}");
    }
}

#[test]
fn a_page_that_waits_keeps_its_question_when_another_call_ends() {
    let mut mac = a_recorded_meet();
    mac.stop();
    mac.see(5, &[meet(EDGE), page()]);
    mac.record_on_the_prompt(CHROME);
    mac.see(60, &[page()]);
    assert!(mac.held.step().is_some(), "Meet's end is not this one's");
    assert!(mac.everybody_said_yes());
}

#[test]
fn the_app_does_between_the_two_what_these_tests_do() {
    let detect = include_str!("../detect/mod.rs");
    let body = |head: &str| {
        let from = &detect[detect.find(head).unwrap_or_else(|| panic!("{head}"))..];
        &from[..from.find("\n}\n").unwrap()]
    };
    let tick = body("\nfn tick(");
    let at = |part: &str| tick.find(part).unwrap_or_else(|| panic!("{part}"));
    assert!(at("if records == (Recording::Call { by_itself: true }) && crate::said_yes::gate::runs() {\n        lock(&detect.call).begun_again();\n    }") < at("= look(&mut lock(&detect.call)"));
    assert!(at("= look(&mut lock(&detect.call)") < at("calls_over(app);") && at("calls_over(app);") < at("match event {"));
    assert!(body("\nfn calls_over(").contains("crate::said_yes::gate::call_over(app, source.as_str());"));
    let record = body("\nasync fn record_tree(");
    let at = |part: &str| record.find(part).unwrap_or_else(|| panic!("{part}"));
    assert!(at(".adopt(root_pid);") < at("calls_over(app);") && at("calls_over(app);") < at("crate::actions::start_call_recording("));
    assert!(at("lock(&state.detect.call).waits(root_pid);") < at("lock(&state.detect.ask).declined(root_pid);"));
    // "Record this call?" of the window goes through the gate's answer, as every start a window asks for.
    assert!(include_str!("../commands.rs").contains("crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::detect::record_offered(&app)).await)?;"));
}
