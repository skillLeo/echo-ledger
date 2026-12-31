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

/// An app that nobody told the app about.
fn softphone() -> TreeAudio {
    tree(900, "Softphone.exe", None)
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
    /// Of each recording, whether it counts as started by hand (`gate::pressed_by_hand`): only then a browser is followed for it.
    by_hand: Vec<bool>,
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
            by_hand: Vec::new(),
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

    /// `detect::record_tree` and `detect::waits`, for Record on the prompt and "Record this call?".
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
        let by_itself = by_itself && self.call.knows_which();
        let by_hand = !by_itself && yes.by_hand;
        self.recordings += 1;
        let began = self.held.began(&format!("rec-{}", self.recordings), &yes);
        self.held.start_ended(Some(yes), None);
        if began {
            self.records = Recording::Call { by_itself };
            self.by_hand.push(by_hand);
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
fn the_next_call_is_asked_for_also_when_another_app_s_call_came_between() {
    for no in [false, true] {
        let mut mac = a_recorded_meet();
        mac.stop();
        mac.see(10, &[meet(EDGE)]);
        // A call in another app takes its place, is recorded and ends.
        mac.see(5, &[meet(EDGE), whatsapp()]);
        assert!(mac.everybody_said_yes());
        mac.see(20, &[meet(EDGE), whatsapp()]);
        mac.see(10, &[meet(EDGE)]);
        assert_eq!((mac.records(), mac.ended.len()), (false, 1), "over with its own call");
        // The first one once more, and stopped or refused again.
        mac.waits("google_meet", true, false);
        assert!(mac.everybody_said_yes());
        mac.see(20, &[meet(EDGE)]);
        if no { mac.someone_said_no() } else { mac.stop() }
        mac.see(10, &[meet(EDGE)]);
        mac.see(30, &[]);
        assert!(mac.held.step().is_none(), "no: {no}: an old no is not said of the next call");
        let (joined, before) = (mac.now, mac.opened.len());
        mac.see(5, &[meet(EDGE)]);
        assert_eq!(mac.opened[before..], [joined + 3], "no: {no}");
    }
}

#[test]
fn of_two_calls_of_one_app_the_end_of_the_first_takes_nothing_from_the_second() {
    // Both were stopped or refused, and the older one hangs up first: the no stands on for the newer one, until that is over.
    let mut mac = a_recorded_meet();
    mac.stop();
    let both = [meet(EDGE), meet(CHROME)];
    mac.see(10, &both);
    assert!(mac.everybody_said_yes());
    mac.see(10, &both);
    mac.someone_said_no();
    mac.see(10, &both);
    mac.see(20, &[meet(CHROME)]);
    assert!(mac.held.step().is_some_and(|step| step.refused()));
    mac.see(10, &[]);
    assert!(mac.held.step().is_none());
    let (joined, before) = (mac.now, mac.opened.len());
    mac.see(5, &[meet(EDGE)]);
    assert_eq!(mac.opened[before..], [joined + 3]);
}

#[test]
fn a_recording_that_may_be_of_a_second_call_is_never_stopped_with_the_first() {
    // Meet was stopped and goes on, and a call in an app nobody knows starts. Record by the shortcut names no app, the button
    // in the window names the only one it knows: either may mean the second call.
    for app in ["other", "google_meet"] {
        let mut mac = a_recorded_meet();
        mac.stop();
        mac.see(10, &[meet(EDGE)]);
        mac.see(10, &[meet(EDGE), softphone()]);
        mac.waits(app, true, false);
        assert!(mac.everybody_said_yes());
        mac.see(60, &[meet(EDGE), softphone()]);
        mac.see(120, &[softphone()]);
        assert!(mac.records() && mac.ended.is_empty(), "{app}: only the person stops it");
        // Nor by the end of a third one that the app does know.
        mac.see(20, &[softphone(), whatsapp()]);
        mac.see(20, &[softphone()]);
        assert!(mac.records() && mac.ended.is_empty(), "{app}");
        mac.stop();
        let (joined, before) = (mac.now, mac.opened.len());
        mac.see(5, &[meet(EDGE)]);
        assert_eq!(mac.opened[before..], [joined + 3], "{app}: the next call has its question");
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
fn record_on_a_prompt_without_a_name_stands_as_a_call_page_comes_in_front() {
    let windows = |urls: [&str; 2]| [TreeAudio { urls: urls.map(str::to_owned).to_vec(), ..page() }];
    for no in [false, true] {
        let mut mac = Computer::new();
        mac.see(5, &windows(["claude.ai", "calls.example.test"]));
        mac.record_on_the_prompt(CHROME);
        if no {
            mac.someone_said_no();
        }
        // Record was pressed for this call, so nothing asks about it by name (`decide::AskTracker`).
        let seen = mac.see(1_200, &windows(["claude.ai", "meet.google.com"]));
        assert_eq!((mac.asked.as_slice(), mac.opened.as_slice()), ([3].as_slice(), [5].as_slice()), "no: {no}");
        assert!(seen.way_back.is_some_and(|way| !way.missed), "it can still be recorded, quietly");
    }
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
fn a_call_that_ended_beside_a_recorded_page_leaves_no_answers_to_the_next_one() {
    // Record on a page's prompt, then in the window, which names the Meet that was stopped: one question, under Meet's name.
    let mut mac = a_recorded_meet();
    mac.stop();
    let both = [meet(EDGE), page()];
    mac.see(5, &both);
    mac.record_on_the_prompt(CHROME);
    mac.waits("google_meet", true, false);
    assert!(mac.everybody_said_yes());
    mac.see(20, &both);
    mac.see(20, &[page()]);
    assert!(mac.records() && mac.held.given().is_some(), "Meet's end is not this one's");
    mac.see(10, &[]);
    assert_eq!((mac.records(), mac.ended.len()), (false, 1));
    let (joined, before) = (mac.now, mac.opened.len());
    mac.see(5, &[meet(EDGE)]);
    assert_eq!(mac.opened[before..], [joined + 3]);
}

#[test]
fn a_start_by_hand_that_waited_is_one_by_hand_after_the_yes_too() {
    let mut mac = Computer::new();
    mac.see(5, &[page()]);
    mac.waits("other", true, false);
    assert!(mac.everybody_said_yes());
    assert_eq!(mac.by_hand, [true]);
    // Meet was found, stopped, and is recorded once more by hand: the app follows it as before, but not while a softphone may be
    // the call as well.
    for (trees, by_hand) in [(vec![meet(EDGE)], false), (vec![meet(EDGE), softphone()], true)] {
        let mut mac = a_recorded_meet();
        mac.stop();
        mac.see(10, &trees);
        mac.waits("google_meet", true, false);
        assert!(mac.everybody_said_yes());
        assert_eq!(mac.by_hand, [false, by_hand]);
    }
}

#[test]
fn record_on_a_page_s_question_is_never_one_by_hand() {
    // Beside a Meet that nobody answered yet, also when the page lets go of the microphone before the yes.
    for seconds in [0, 3] {
        let mut mac = Computer::new();
        mac.see(5, &[meet(EDGE)]);
        mac.see(5, &[meet(EDGE), page()]);
        mac.record_on_the_prompt(CHROME);
        if seconds > 0 {
            mac.see(seconds, &[meet(EDGE)]);
        }
        assert!(mac.everybody_said_yes());
        assert_eq!(mac.by_hand, [false], "{seconds} s");
    }
    // A softphone was recorded, stopped and goes on. Meet joins and is started by hand, then Record is pressed on the page's
    // question, and the page is gone before the yes: the app follows none of them, and this is still no start by hand.
    let mut mac = Computer::new();
    mac.see(5, &[softphone()]);
    mac.record_on_the_prompt(900);
    assert!(mac.everybody_said_yes());
    mac.see(20, &[softphone()]);
    mac.stop();
    mac.see(5, &[softphone()]);
    mac.see(5, &[softphone(), page()]);
    mac.see(1, &[softphone(), page(), meet(EDGE)]);
    mac.waits("google_meet", true, false);
    mac.record_on_the_prompt(CHROME);
    mac.see(7, &[softphone(), meet(EDGE)]);
    assert!(mac.everybody_said_yes());
    assert_eq!(mac.records, Recording::Call { by_itself: false });
    assert_eq!(mac.by_hand, [false, false]);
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
    let asks = body("\nfn waits(");
    assert!(asks.contains("matches!(why, AppError::WaitsForYes)") && asks.contains("crate::read_only::app::is_on(app)"));
    assert!(asks.contains("lock(&state.detect.call).waits(root_pid);\n        lock(&state.detect.ask).declined(root_pid);"));
    // Each of the three that start a tree: the prompt, "Record this call?", and one that had to wait for another recording.
    for (start, then) in [("\nasync fn record_now(", "waits(app, target.map(|t| t.root_pid), &started);"), ("\npub async fn record_offered(", "waits(app, Some(offer.root_pid), &started);")] {
        let start = body(start);
        assert!(start.find("record_tree(app, ").unwrap() < start.find(then).unwrap_or_else(|| panic!("{then}")), "{start}");
    }
    assert!(tick.find("record_tree(&app, Some((*pid, name)))").unwrap() < tick.find("waits(&app, pressed.as_ref().map(|(pid, _)| *pid), &started);").unwrap());
    assert_eq!(detect.split("#[cfg(test)]").next().unwrap().matches("record_tree(").count(), 4, "its own line and the three");
    assert!(include_str!("gate.rs").contains("let by_itself = by_itself && crate::detect::knows_which(app);\n    let state = "));
    assert!(body("\npub fn knows_which(").contains("lock(&app.state::<crate::AppState>().detect.call).knows_which()"));
    assert!(include_str!("gate.rs").contains("!auto && agreed().is_none_or(|yes| yes.by_hand)"));
    // "Record this call?" of the window goes through the gate's answer, as every start a window asks for.
    assert!(include_str!("../commands.rs").contains("crate::said_yes::gate::asked(crate::start_log::by(crate::start_log::StartedBy::Press, crate::detect::record_offered(&app)).await)?;"));
}
