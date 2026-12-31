//! A call in the browser is never missed without a word (LA-07): a page nobody told the app about is asked about without
//! any switch, each call gets its own question, and a question that went by leaves a way back while the call goes on.
//! Everything here is pure: trees are built by hand and looked at once a second, as the loop does.

use std::collections::HashMap;

use desktop_lib::call_rules::Policy;
use desktop_lib::detect::classify::SourceApp;
use desktop_lib::detect::decide::{AskTracker, CallTracker, IgnoreReason, Look, Recording, TreeAudio, Verdict, WayBack, Wishes, look};
use desktop_lib::detect::prompt::{TabReads, tab_read_from};
use desktop_lib::detect::sites::SiteRule;
use desktop_lib::detect::state::MicUseEvent;
use desktop_lib::detect::web_calls::CallSites;
use desktop_lib::detect::{AddressRead, NeverPages, asked_page, fill_address_hosts, front_pages, keep_never_pages, read_again};
use desktop_lib::net::models::CallRules;
use desktop_lib::settings::Settings;

const CHROME: u32 = 4_200;
const EDGE: u32 = 5_300;

/// A browser on a page the app doesn't know, holding the microphone; `sound`: it plays sound too.
fn page(pid: u32, sound: bool) -> TreeAudio {
    TreeAudio {
        root_pid: pid,
        name: if pid == EDGE { "com.microsoft.edgemac".into() } else { "com.google.Chrome".into() },
        pfn: None,
        capture_active: true,
        render_active: sound,
        titles: Vec::new(),
        urls: vec!["calls.example.test".into()],
        test_page: false,
    }
}

fn app(name: &str) -> TreeAudio {
    TreeAudio { root_pid: 900, name: name.into(), urls: Vec::new(), ..page(CHROME, true) }
}

/// One computer: its settings, the loop's trackers, and whether something records.
struct Computer {
    settings: Settings,
    policy: Policy,
    viewer: bool,
    signed_in: bool,
    call: CallTracker,
    ask: AskTracker,
    records: Recording,
    /// Each question: when (in seconds), and for which tree.
    asked: Vec<(u64, u32)>,
    /// What auto mode started and stopped.
    events: Vec<(u64, MicUseEvent)>,
    now: u64,
}

impl Computer {
    /// Just installed and signed in: every setting as it comes.
    fn new() -> Self {
        Self {
            settings: Settings::default(),
            policy: Policy::default(),
            viewer: false,
            signed_in: true,
            call: CallTracker::new(),
            ask: AskTracker::default(),
            records: Recording::Nothing,
            asked: Vec::new(),
            events: Vec::new(),
            now: 0,
        }
    }

    fn look(&mut self, trees: &[TreeAudio]) -> Look {
        let wishes = Wishes::of(&self.settings, &self.policy, !self.viewer, self.signed_in);
        let seen = look(&mut self.call, &mut self.ask, self.now * 1_000, trees, &wishes, self.records);
        if let Some(pid) = seen.ask {
            self.asked.push((self.now, pid));
        }
        if let Some(event) = seen.event {
            self.events.push((self.now, event));
            // As the loop does it: a call takes a voice note over, and only a recording that started by itself is stopped.
            match (event, self.records) {
                (MicUseEvent::Start(_), Recording::Nothing | Recording::Note) => self.records = Recording::Call { by_itself: true },
                (MicUseEvent::Stop(_), Recording::Call { by_itself: true }) => self.records = Recording::Nothing,
                _ => {}
            }
        }
        self.now += 1;
        seen
    }

    /// `seconds` looks at the same trees; the last one's answer.
    fn see(&mut self, seconds: u64, trees: &[TreeAudio]) -> Look {
        let mut last = None;
        for _ in 0..seconds {
            last = Some(self.look(trees));
        }
        last.expect("at least one look")
    }

    /// The question went by itself after its 12 s, as the prompt's own clock does it.
    fn goes_unanswered(&mut self, pid: u32) {
        if self.ask.missed(pid) {
            self.ask.suppress(pid);
        }
    }

    /// Record, on the prompt or on the way back, as `record_tree` does it: followed, then started.
    fn record(&mut self, pid: u32) {
        self.call.adopt(pid);
        self.call.started(pid);
        self.ask.recorded(self.now * 1_000, pid);
        self.records = Recording::Call { by_itself: true };
    }

    /// Stop, by hand.
    fn stop(&mut self) {
        self.records = Recording::Nothing;
    }

    fn recording(&self) -> bool {
        self.records != Recording::Nothing
    }
}

fn way(pid: u32, missed: bool) -> Option<WayBack> {
    Some(WayBack { root_pid: pid, missed })
}

// ---- 1: asked without a switch ------------------------------------------------------------------------------------

#[test]
fn a_page_in_a_browser_with_microphone_and_sound_is_asked_about_on_a_new_installation() {
    let mut mac = Computer::new();
    assert!(!mac.settings.ask_unknown_apps, "the switch is off from the start");
    mac.see(6, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME)], "after the 3 s every call waits");
    // On Windows by its image name and its page's title.
    let mut windows = Computer::new();
    windows.see(6, &[TreeAudio { name: "chrome.exe".into(), urls: Vec::new(), titles: vec!["Counter 4 - Google Chrome".into()], ..page(CHROME, true) }]);
    assert_eq!(windows.asked, [(3, CHROME)]);
}

#[test]
fn only_a_browser_only_with_sound_and_never_where_calls_are_not_to_be_recorded() {
    let quiet = |set: &dyn Fn(&mut Computer), trees: &[TreeAudio], why: &str| {
        let mut mac = Computer::new();
        set(&mut mac);
        let seen = mac.see(30, trees);
        assert_eq!((mac.asked.len(), seen.way_back, mac.events.len()), (0, None, 0), "{why}");
        seen.verdicts[0].clone()
    };
    let as_it_comes = |_: &mut Computer| {};
    let chrome = [page(CHROME, true)];
    assert_eq!(quiet(&as_it_comes, &[page(CHROME, false)], "the microphone alone is dictation"), Verdict::Ignore(IgnoreReason::UnknownSite));
    assert_eq!(quiet(&as_it_comes, &[app("Softphone.exe")], "any other unknown app follows the switch"), Verdict::Ignore(IgnoreReason::UnknownApp));
    assert_eq!(quiet(&|c| c.settings.auto_mode = false, &chrome, "Don't record calls"), Verdict::Ignore(IgnoreReason::AutoOff));
    assert_eq!(quiet(&|c| c.viewer = true, &chrome, "a viewer"), Verdict::Ignore(IgnoreReason::AutoOff));
    assert_eq!(quiet(&|c| c.signed_in = false, &chrome, "nobody is signed in: nothing could be recorded"), Verdict::Ignore(IgnoreReason::UnknownSite));
    let account = |c: &mut Computer| c.policy = Policy::account(CallRules { after_call: Some("dont_record".into()), ..CallRules::default() });
    assert_eq!(quiet(&account, &chrome, "the account's Don't record"), Verdict::Ignore(IgnoreReason::CallRule));
    let never = |c: &mut Computer| {
        c.settings.site_rules = vec![SiteRule { id: "n".into(), app: "never".into(), host: Some("calls.example.test".into()), title_prefix: None, title_contains: None, title_equals: None, priority: 100, enabled: true, label: None }];
    };
    assert_eq!(quiet(&never, &chrome, "Never for this site"), Verdict::Ignore(IgnoreReason::NeverRecord));
}

#[test]
fn with_the_switch_on_any_unknown_app_is_asked_about_as_before() {
    let mut mac = Computer::new();
    mac.settings.ask_unknown_apps = true;
    mac.see(6, &[app("Softphone.exe")]);
    assert_eq!(mac.asked, [(3, 900)]);
    let mut out = Computer::new();
    out.settings.ask_unknown_apps = true;
    out.signed_in = false;
    out.see(6, &[page(CHROME, true)]);
    assert_eq!(out.asked, [(3, CHROME)], "the switch decides signed out too, as before");
}

#[test]
fn a_known_site_and_a_known_app_start_at_the_same_second_as_before_and_are_never_asked_about() {
    for (tree, source) in [
        (TreeAudio { urls: vec!["meet.google.com".into()], ..page(CHROME, true) }, SourceApp::GoogleMeet),
        (app("net.whatsapp.WhatsApp"), SourceApp::Whatsapp),
    ] {
        let mut mac = Computer::new();
        mac.see(60, std::slice::from_ref(&tree));
        assert_eq!((mac.events, mac.asked), (vec![(3, MicUseEvent::Start(source))], vec![]));
    }
    // An unknown page beside it, in another browser: the known one still starts at 3 s.
    let mut mac = Computer::new();
    mac.see(60, &[page(EDGE, true), TreeAudio { urls: vec!["meet.google.com".into()], ..page(CHROME, true) }]);
    assert_eq!(mac.events, [(3, MicUseEvent::Start(SourceApp::GoogleMeet))]);
}

#[test]
fn a_page_that_turns_out_to_be_a_call_site_while_asked_about_is_recorded_by_itself() {
    let mut mac = Computer::new();
    mac.see(5, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME)]);
    let seen = mac.see(6, &[TreeAudio { urls: vec!["meet.google.com".into()], ..page(CHROME, true) }]);
    assert_eq!(mac.events, [(8, MicUseEvent::Start(SourceApp::GoogleMeet))], "3 s after it is known, as ever");
    assert_eq!((mac.asked.len(), seen.way_back), (1, None));
}

// ---- 2: a new call is a new question ------------------------------------------------------------------------------

#[test]
fn the_microphone_free_for_three_seconds_is_a_new_call_with_a_new_question() {
    let mut mac = Computer::new();
    mac.see(20, &[page(CHROME, true)]);
    mac.goes_unanswered(CHROME);
    mac.see(3, &[]);
    mac.see(10, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME), (26, CHROME)], "taken again at 23 s: asked 3 s later, far within the 10 minutes");
}

#[test]
fn a_shorter_gap_or_sound_that_stops_is_the_same_call_and_asks_nothing_twice() {
    for answered in [false, true] {
        let mut mac = Computer::new();
        mac.see(20, &[page(CHROME, true)]);
        if answered {
            mac.ask.declined(CHROME);
        } else {
            mac.goes_unanswered(CHROME);
        }
        // The microphone free for 1 s, then for 2 s; the sound gone for 5 s, then for a minute.
        for gap in [1, 2] {
            mac.see(gap, &[]);
            mac.see(20, &[page(CHROME, true)]);
        }
        for gap in [5, 60] {
            mac.see(gap, &[page(CHROME, false)]);
            mac.see(20, &[page(CHROME, true)]);
        }
        // It lasts three hours.
        let seen = mac.see(3 * 3_600, &[page(CHROME, true)]);
        assert_eq!(mac.asked, [(3, CHROME)], "answered {answered}");
        assert_eq!(seen.way_back, way(CHROME, !answered));
    }
}

#[test]
fn not_now_stays_quiet_until_the_microphone_is_let_go_and_no_longer() {
    let mut mac = Computer::new();
    mac.see(5, &[page(CHROME, true)]);
    mac.ask.declined(CHROME);
    let seen = mac.see(1_200, &[page(CHROME, true)]);
    assert_eq!(seen.verdicts, [Verdict::Ignore(IgnoreReason::UnknownSite)]);
    assert_eq!(mac.asked.len(), 1);
    mac.see(4, &[]);
    mac.see(4, &[page(CHROME, true)]);
    assert_eq!(mac.asked.len(), 2);
}

#[test]
fn the_old_call_s_question_is_over_with_its_call_and_never_silences_the_next() {
    let mut mac = Computer::new();
    mac.see(10, &[page(CHROME, true)]);
    // Still on the screen as the microphone is let go: said once, so that the prompt goes.
    let over: Vec<Vec<u32>> = (0..6).map(|_| mac.look(&[]).over).collect();
    assert_eq!(over, [vec![], vec![], vec![], vec![CHROME], vec![], vec![]]);
    mac.see(4, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME), (19, CHROME)]);
    // A prompt opened again late (a start that was refused) that goes by after its call: the next one is asked about.
    mac.see(4, &[]);
    mac.see(1, &[page(CHROME, true)]);
    mac.goes_unanswered(CHROME);
    mac.see(4, &[page(CHROME, true)]);
    assert_eq!(mac.asked.len(), 3);
    // Taken again exactly 3 s later: over in that very look.
    let mut mac = Computer::new();
    mac.see(10, &[page(CHROME, true)]);
    mac.see(3, &[]);
    assert_eq!(mac.look(&[page(CHROME, true)]).over, [CHROME]);
}

#[test]
fn two_browsers_in_the_same_second_are_both_asked_about_and_the_one_nobody_answered_is_offered() {
    let both = [page(EDGE, true), page(CHROME, true)];
    let mut mac = Computer::new();
    mac.see(10, &both);
    assert_eq!(mac.asked, [(3, CHROME), (4, EDGE)]);
    mac.goes_unanswered(CHROME);
    mac.goes_unanswered(EDGE);
    assert_eq!(mac.look(&both).way_back, way(EDGE, true), "the newest");
    mac.ask.declined(EDGE);
    assert_eq!(mac.look(&both).way_back, way(CHROME, true), "then the one nobody answered for");
    assert_eq!(mac.look(&both[..1]).way_back, way(EDGE, false), "one that let go is not offered");
}

// ---- 3: the way back ----------------------------------------------------------------------------------------------

#[test]
fn a_question_that_went_by_is_offered_while_the_call_goes_on_and_nothing_records() {
    let mut mac = Computer::new();
    assert_eq!(mac.see(10, &[page(CHROME, true)]).way_back, None, "the question is still on the screen");
    mac.goes_unanswered(CHROME);
    assert_eq!(mac.look(&[page(CHROME, true)]).way_back, way(CHROME, true));
    assert_eq!(mac.look(&[page(CHROME, false)]).way_back, way(CHROME, true), "nobody speaks: the call goes on");
    assert_eq!(mac.look(&[]).way_back, None, "the microphone is free");
    assert_eq!(mac.look(&[page(CHROME, true)]).way_back, way(CHROME, true), "for a moment only");
    // Something records.
    mac.records = Recording::Note;
    assert_eq!(mac.look(&[page(CHROME, true)]).way_back, None);
    mac.stop();
    // Never for this site, or Don't record calls, chosen meanwhile.
    let mut never = page(CHROME, true);
    never.urls = vec!["chatgpt.com".into()];
    assert_eq!(mac.look(&[never]).way_back, None);
    mac.settings.auto_mode = false;
    assert_eq!(mac.look(&[page(CHROME, true)]).way_back, None);
    mac.settings.auto_mode = true;
    assert_eq!(mac.look(&[page(CHROME, true)]).way_back, way(CHROME, true));
    mac.see(4, &[]);
    assert_eq!(mac.look(&[page(CHROME, true)]).way_back, None, "a new call: its own question first");
}

#[test]
fn never_for_a_site_leaves_no_way_back() {
    let mut mac = Computer::new();
    mac.see(5, &[page(CHROME, true)]);
    mac.ask.suppress(CHROME);
    assert_eq!(mac.see(5, &[page(CHROME, true)]).way_back, None);
}

#[test]
fn a_recording_stopped_by_hand_asks_nothing_and_can_be_started_again() {
    let mut mac = Computer::new();
    mac.see(5, &[page(CHROME, true)]);
    mac.record(CHROME);
    mac.see(1_200, &[page(CHROME, true)]);
    mac.stop(); // Stop, twenty minutes later, the call still on
    let seen = mac.see(1_200, &[page(CHROME, true)]);
    assert_eq!((mac.asked.len(), seen.way_back), (1, way(CHROME, false)));
    // The same after a call recorded by itself, whose browser shows another tab when it is stopped.
    let mut mac = Computer::new();
    mac.see(10, &[TreeAudio { urls: vec!["meet.google.com".into()], ..page(CHROME, true) }]);
    mac.see(10, &[page(CHROME, true)]);
    mac.stop();
    let seen = mac.see(1_200, &[page(CHROME, true)]);
    assert_eq!((mac.asked.len(), seen.way_back), (0, way(CHROME, false)));
    assert_eq!(mac.events, [(3, MicUseEvent::Start(SourceApp::GoogleMeet))]);
}

#[test]
fn a_call_right_after_a_recorded_one_is_asked_about() {
    let mut mac = Computer::new();
    mac.see(5, &[page(CHROME, true)]);
    mac.record(CHROME);
    mac.see(60, &[page(CHROME, true)]);
    mac.see(6, &[]);
    assert_eq!(mac.events, [(70, MicUseEvent::Stop(SourceApp::Other))], "started once, by the press");
    mac.see(4, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME), (74, CHROME)], "one second after the recording stopped");
}

/// Meet in Edge, a call EchoLedger records by itself.
fn meet() -> TreeAudio {
    TreeAudio { urls: vec!["meet.google.com".into()], ..page(EDGE, true) }
}

#[test]
fn the_end_of_another_call_never_stops_the_one_record_was_pressed_for() {
    // Meet is recorded by itself and stopped by hand, its page still open; then a page in Chrome, recorded from the way back.
    for other in [meet(), page(EDGE, true)] {
        let known = other.urls == meet().urls;
        let mut mac = Computer::new();
        mac.see(5, std::slice::from_ref(&other));
        if !known {
            mac.record(EDGE);
        }
        mac.see(20, std::slice::from_ref(&other));
        assert!(mac.recording());
        mac.stop();
        let both = [other.clone(), page(CHROME, true)];
        mac.see(5, &both);
        assert_eq!(mac.asked.last(), Some(&(28, CHROME)));
        mac.goes_unanswered(CHROME);
        assert_eq!(mac.see(1, &both).way_back, way(CHROME, true));
        mac.record(CHROME);
        assert_eq!(mac.see(10, &both).recorded, Some((CHROME, SourceApp::Other)));
        // The other call hangs up: Chrome's recording goes on until Chrome's call is over.
        let before = mac.events.len();
        mac.see(600, &[page(CHROME, true)]);
        assert!(mac.recording() && mac.events.len() == before, "{:?}", mac.events);
        mac.see(6, &[]);
        assert_eq!(mac.events[before..], [(646, MicUseEvent::Stop(SourceApp::Other))]);
    }
}

#[test]
fn a_call_stopped_by_hand_stays_stopped_after_another_one_was_recorded() {
    let mut mac = Computer::new();
    mac.see(20, &[meet()]);
    mac.stop();
    let both = [meet(), page(CHROME, true)];
    mac.see(5, &both);
    mac.record(CHROME);
    mac.see(60, &both);
    // Chrome's call is over, Meet's page still open: it was stopped by the person, so it is not started again.
    let seen = mac.see(60, &[meet()]);
    assert_eq!(mac.events[1..], [(90, MicUseEvent::Stop(SourceApp::Other))]);
    assert_eq!((mac.recording(), seen.candidate), (false, None), "nor by the watchdog");
    // Let go of and taken again, it is a new call, recorded by itself 3 s in, as ever.
    mac.see(10, &[]);
    mac.see(5, &[meet()]);
    assert_eq!(mac.events[2..], [(158, MicUseEvent::Start(SourceApp::GoogleMeet))]);
}

#[test]
fn record_pressed_when_the_call_is_just_over_is_stopped_again() {
    // The way back is up to a second old: the page let go of the microphone in between, before the start or during it.
    for during in [false, true] {
        let mut mac = Computer::new();
        mac.see(5, &[page(CHROME, true)]);
        mac.goes_unanswered(CHROME);
        assert_eq!(mac.see(1, &[page(CHROME, true)]).way_back, way(CHROME, true));
        mac.call.adopt(CHROME);
        if during {
            mac.see(1, &[]);
        }
        mac.call.started(CHROME);
        mac.records = Recording::Call { by_itself: true };
        mac.see(10, &[]);
        assert!(!mac.recording() && matches!(mac.events[..], [(_, MicUseEvent::Stop(SourceApp::Other))]), "during {during}: {:?}", mac.events);
    }
}

#[test]
fn stop_right_after_record_stays_stopped() {
    for seconds in [0, 1, 2, 4] {
        let mut mac = Computer::new();
        mac.see(5, &[page(CHROME, true)]);
        mac.goes_unanswered(CHROME);
        mac.record(CHROME);
        if seconds > 0 {
            mac.see(seconds, &[page(CHROME, true)]);
        }
        mac.stop();
        let seen = mac.see(1_200, &[page(CHROME, true)]);
        assert_eq!((mac.recording(), mac.events.len(), mac.asked.len()), (false, 0, 1), "after {seconds} s");
        assert!(seen.way_back.is_some());
        // Pressed again, it follows the same call to its end.
        mac.record(CHROME);
        mac.see(10, &[page(CHROME, true)]);
        mac.see(6, &[]);
        assert!(!mac.recording() && mac.events.len() == 1, "{:?}", mac.events);
    }
}

#[test]
fn a_recording_started_with_record_now_and_stopped_asks_nothing_about_the_call_it_was_for() {
    let mut mac = Computer::new();
    mac.see(2, &[page(CHROME, true)]);
    mac.records = Recording::Note; // Record now, before the question; it follows no app
    mac.see(1_200, &[page(CHROME, true)]);
    // Silent at the moment of Stop, too.
    mac.see(2, &[page(CHROME, false)]);
    mac.stop();
    mac.see(2, &[page(CHROME, false)]);
    let seen = mac.see(1_200, &[page(CHROME, true)]);
    assert_eq!((mac.asked.len(), seen.way_back), (0, way(CHROME, false)));
    // The next call has its question; so has one that began while a call that EchoLedger follows was recorded.
    mac.see(5, &[]);
    mac.see(5, &[page(CHROME, true)]);
    assert_eq!(mac.asked.len(), 1);
    let mut mac = Computer::new();
    mac.see(20, &[meet()]);
    mac.see(20, &[meet(), page(CHROME, true)]);
    mac.see(10, &[page(CHROME, true)]);
    assert_eq!((mac.recording(), mac.asked.as_slice()), (false, [(46, CHROME)].as_slice()));
}

/// WhatsApp's own app in a call, recorded by itself.
fn whatsapp() -> TreeAudio {
    TreeAudio { root_pid: 700, urls: Vec::new(), ..app("WhatsApp.exe") }
}

#[test]
fn the_next_call_is_recorded_by_itself_while_a_stopped_one_still_holds_the_microphone() {
    // Stopped by hand, its page still open: a page recorded from its question, or Meet, recorded by itself.
    for stopped in [page(CHROME, true), meet()] {
        let mut mac = Computer::new();
        mac.see(5, std::slice::from_ref(&stopped));
        if stopped.root_pid == CHROME {
            mac.record(CHROME);
        }
        mac.see(20, std::slice::from_ref(&stopped));
        mac.stop();
        mac.see(20, std::slice::from_ref(&stopped));
        assert!(!mac.recording());
        let before = mac.events.len();
        // Then WhatsApp rings: 3 s, as ever.
        let both = [stopped.clone(), whatsapp()];
        let seen = mac.see(4, &both);
        assert_eq!(mac.events[before..], [(48, MicUseEvent::Start(SourceApp::Whatsapp))]);
        assert_eq!(seen.recorded, Some((700, SourceApp::Whatsapp)));
        mac.see(60, &both);
        // WhatsApp hangs up: its recording stops, and the call stopped before stays stopped.
        mac.see(60, std::slice::from_ref(&stopped));
        assert_eq!(mac.events[before + 1..], [(114, MicUseEvent::Stop(SourceApp::Whatsapp))]);
        assert!(!mac.recording());
    }
}

#[test]
fn record_pressed_while_another_call_is_recorded_already_is_kept_for_when_that_one_ends() {
    for stopped_by_hand in [false, true] {
        let mut mac = Computer::new();
        mac.see(5, &[page(CHROME, true)]);
        let both = [page(CHROME, true), meet()];
        mac.see(5, &both);
        assert_eq!(mac.events, [(8, MicUseEvent::Start(SourceApp::GoogleMeet))]);
        // Record on Chrome's question, still on the screen: one recording runs already, so none starts.
        mac.call.adopt(CHROME);
        mac.see(60, &both);
        if stopped_by_hand {
            mac.stop();
            let seen = mac.see(1_200, &[page(CHROME, true)]);
            assert_eq!((mac.recording(), mac.events.len(), mac.asked.len(), seen.way_back), (false, 1, 1, way(CHROME, false)));
        } else {
            mac.see(60, &[page(CHROME, true)]);
            assert_eq!(mac.events[1..], [(75, MicUseEvent::Stop(SourceApp::GoogleMeet)), (79, MicUseEvent::Start(SourceApp::Other))]);
            mac.see(6, &[]);
            assert_eq!((mac.recording(), mac.events.len(), mac.asked.len()), (false, 4, 1));
        }
    }
}

#[test]
fn a_record_kept_for_later_survives_a_moment_without_the_microphone_and_no_longer() {
    // Record pressed on Chrome's question while Meet is recorded; Chrome lets go of the microphone for 1, 2 and 5 s.
    for (gap, kept) in [(1, true), (2, true), (5, false)] {
        let mut mac = Computer::new();
        mac.see(5, &[page(CHROME, true)]);
        let both = [page(CHROME, true), meet()];
        mac.see(5, &both);
        mac.call.adopt(CHROME);
        mac.see(20, &both);
        mac.see(gap, &[meet()]);
        mac.see(20, &both);
        mac.see(12, &[page(CHROME, true)]);
        assert_eq!(mac.events[1..].iter().any(|(_, e)| *e == MicUseEvent::Start(SourceApp::Other)), kept, "{gap} s: {:?}", mac.events);
        assert_eq!(mac.recording(), kept);
    }
}

#[test]
fn a_start_that_takes_its_time_or_takes_a_voice_note_over_is_never_taken_for_a_stop() {
    for note in [false, true] {
        let mut mac = Computer::new();
        mac.records = if note { Recording::Note } else { Recording::Nothing };
        mac.see(4, &[meet()]);
        assert_eq!(mac.events, [(3, MicUseEvent::Start(SourceApp::GoogleMeet))]);
        // The start is under way: the note still records, then nothing does, then the call.
        mac.records = if note { Recording::Note } else { Recording::Nothing };
        mac.see(2, &[meet()]);
        mac.records = Recording::Nothing;
        mac.see(3, &[meet()]);
        mac.records = Recording::Call { by_itself: true };
        assert_eq!(mac.see(60, &[meet()]).recorded, Some((EDGE, SourceApp::GoogleMeet)));
        mac.see(6, &[]);
        assert_eq!(mac.events[1..], [(74, MicUseEvent::Stop(SourceApp::GoogleMeet))], "note {note}");
        assert!(!mac.recording());
    }
}

#[test]
fn a_new_call_is_recorded_by_itself_after_one_stopped_while_it_hung_up() {
    // Hang up, press Stop two seconds later, and join the next call in the same browser.
    let mut mac = Computer::new();
    mac.see(20, &[meet()]);
    mac.see(2, &[]);
    mac.stop();
    mac.see(2, &[]);
    mac.see(4, &[meet()]);
    assert_eq!(mac.events[1..], [(27, MicUseEvent::Start(SourceApp::GoogleMeet))]);
}

#[test]
fn a_call_recorded_by_hand_is_only_stopped_by_hand_and_the_next_one_is_free() {
    // Record now one second into Meet; Stop; WhatsApp rings while Meet's page is still open.
    let mut mac = Computer::new();
    mac.see(1, &[meet()]);
    mac.records = Recording::Call { by_itself: false };
    mac.see(20, &[meet()]);
    mac.stop();
    mac.see(5, &[meet()]);
    let starts = mac.events.len();
    mac.see(4, &[meet(), whatsapp()]);
    assert_eq!(mac.events[starts..], [(29, MicUseEvent::Start(SourceApp::Whatsapp))]);
    // Meet recorded again by hand after a stop: still known as that call (its name, its sound), and never stopped for it.
    let mut mac = Computer::new();
    mac.see(20, &[meet()]);
    mac.stop();
    mac.see(5, &[meet()]);
    mac.records = Recording::Call { by_itself: false };
    let seen = mac.see(20, &[meet()]);
    assert_eq!((seen.recorded, seen.candidate), (Some((EDGE, SourceApp::GoogleMeet)), None));
    assert_eq!(mac.call.resumed(), Some((EDGE, SourceApp::GoogleMeet)), "an exam page stopped and recorded again keeps the Assistant off");
    assert!(include_str!("../src/detect/mod.rs").contains(".or(call.adopted()).or(call.resumed().map(|(pid, _)| pid))"));
    mac.see(20, &[]);
    assert!(mac.recording() && mac.events.len() == 1, "{:?}", mac.events);
}

#[test]
fn record_now_asks_nothing_afterwards_also_while_a_stopped_call_goes_on() {
    let mut mac = Computer::new();
    mac.see(20, &[meet()]);
    mac.stop();
    let both = [meet(), page(CHROME, true)];
    mac.see(2, &both);
    mac.records = Recording::Note; // Record now
    mac.see(1_200, &both);
    mac.stop();
    let seen = mac.see(1_200, &both);
    assert_eq!((mac.asked.len(), seen.way_back, mac.events.len()), (0, way(CHROME, false), 1));
}

#[test]
fn a_page_that_turns_out_to_be_one_never_recorded_takes_its_question_off_the_screen() {
    // A Mac reads no tab address before the person allows it, so the page looks unknown until then.
    let hidden = TreeAudio { urls: Vec::new(), ..page(CHROME, true) };
    let mut mac = Computer::new();
    mac.see(5, std::slice::from_ref(&hidden));
    assert_eq!(mac.asked, [(3, CHROME)]);
    let chatgpt = TreeAudio { urls: vec!["chatgpt.com".into()], ..page(CHROME, true) };
    let seen = mac.see(1, std::slice::from_ref(&chatgpt));
    assert_eq!((seen.over.as_slice(), seen.way_back), ([CHROME].as_slice(), None));
    // The address known from the start: never asked about, also in the next call.
    mac.see(5, &[]);
    assert_eq!(mac.see(1_200, &[chatgpt]).way_back, None);
    assert_eq!(mac.asked.len(), 1);
}

// ---- A never-record site in another window ---------------------------------------------------------------------------

/// Chrome with these addresses in front of its windows, as the loop keeps them.
fn windows(urls: &[&str]) -> [TreeAudio; 1] {
    [TreeAudio { urls: front_pages(&urls.iter().map(|u| u.to_string()).collect::<Vec<_>>()), ..page(CHROME, true) }]
}

fn never_here(host: &str) -> SiteRule {
    SiteRule { id: "n".into(), app: "never".into(), host: Some(host.into()), title_prefix: None, title_contains: None, title_equals: None, priority: 100, enabled: true, label: None }
}

/// What the loop keeps of a browser from one look to the next.
#[derive(Default)]
struct Kept {
    bars: HashMap<u32, AddressRead>,
    again: HashMap<u32, (u64, Vec<String>)>,
    tabs: TabReads,
    never: HashMap<u32, NeverPages>,
}

impl Kept {
    /// `seconds` looks at Chrome as the loop does them, with these pages (title, address) in front of its windows: Windows
    /// finds the titles and reads the address bars, a Mac reads the tabs. No page: the microphone is free.
    fn see(&mut self, computer: &mut Computer, windows: bool, seconds: u64, pages: &[(&str, &str)]) {
        for _ in 0..seconds {
            let now_ms = computer.now * 1_000;
            let rules = computer.settings.site_rules.clone();
            let mut trees: Vec<TreeAudio> = Vec::new();
            if !pages.is_empty() {
                trees.push(TreeAudio { urls: Vec::new(), ..page(CHROME, true) });
            }
            if windows {
                for t in &mut trees {
                    t.name = "chrome.exe".into();
                    t.titles = pages.iter().map(|(title, _)| format!("{title} - Google Chrome")).collect();
                }
                let read = |_: u32| Some(pages.iter().map(|(_, url)| url.trim_start_matches("https://").to_string()).collect::<Vec<String>>());
                fill_address_hosts(&mut trees, &mut self.bars, read);
                read_again(&mut trees, &mut self.bars, &mut self.again, now_ms, &rules, read);
            } else if let Some(t) = trees.first_mut() {
                let tabs = pages.iter().map(|(_, url)| *url).collect::<Vec<_>>().join(", ");
                self.tabs.get("com.google.Chrome", now_ms, || tab_read_from(&format!("0, 0, {tabs}"), true)).apply(t);
            } else {
                self.tabs.clear();
            }
            keep_never_pages(&mut trees, &mut self.never, now_ms, &rules);
            computer.look(&trees);
        }
    }
}

#[test]
fn beside_claude_chatgpt_or_gemini_every_call_page_is_asked_about_by_name_and_nothing_starts_by_itself() {
    for ai in ["https://claude.ai/new", "https://chatgpt.com/", "https://gemini.google.com/app"] {
        for (open, name) in [
            // A running meeting; Meet's "You left the meeting" page keeps this address.
            ("https://meet.google.com/abc-defg-hij", "Google Meet"),
            ("https://app.zoom.us/wc/join/84512345678", "Zoom"),
            ("https://meet.google.com/", "Google Meet"),
            ("https://zoom.us/", "Zoom"),
            ("https://teams.microsoft.com/v2/", "Microsoft Teams"),
            ("https://web.whatsapp.com/", "WhatsApp Web"),
        ] {
            let both = windows(&[ai, open]);
            let mut mac = Computer::new();
            mac.see(60, &both);
            assert_eq!((mac.asked.as_slice(), mac.events.len()), ([(3, CHROME)].as_slice(), 0), "{ai} {open}");
            let (_, question) = asked_page(&both[0], &[], &|_| false, None, &CallSites::fallback());
            assert_eq!(question.site.and_then(|s| s.product).as_deref(), Some(name), "{ai} {open}");
        }
    }
    // WhatsApp Web switched off: nothing is asked about it, only about another page beside the two.
    let mut mac = Computer::new();
    mac.settings.auto_record_apps.insert("whatsapp_web".into(), false);
    let seen = mac.see(60, &windows(&["https://claude.ai/new", "https://web.whatsapp.com/"]));
    assert_eq!((mac.asked.len(), mac.events.len(), seen.verdicts), (0, 0, vec![Verdict::Ignore(IgnoreReason::AppOff)]));
    mac.see(60, &windows(&["https://claude.ai/new", "https://web.whatsapp.com/", "https://calls.example.test/room/1"]));
    assert_eq!((mac.asked.len(), mac.events.len()), (1, 0));
}

#[test]
fn an_ai_site_behind_another_tab_counts_until_the_browser_lets_go_of_the_microphone() {
    let claude = ("Claude", "https://claude.ai/new");
    let whatsapp = ("WhatsApp", "https://web.whatsapp.com/");
    let behind = [("News", "https://news.example.test/a"), whatsapp];
    for windows in [true, false] {
        // Its voice chat goes on behind the news, WhatsApp Web stands in a second window, and the pages are read again.
        let (mut computer, mut kept) = (Computer::new(), Kept::default());
        kept.see(&mut computer, windows, 20, &[claude, whatsapp]);
        kept.see(&mut computer, windows, 60, &behind);
        assert_eq!((computer.asked.as_slice(), computer.events.len()), ([(3, CHROME)].as_slice(), 0), "windows: {windows}");
        // Claude alone at first: asked about once the pages are read again, 15 s after the first time.
        let (mut computer, mut kept) = (Computer::new(), Kept::default());
        kept.see(&mut computer, windows, 5, &[claude]);
        kept.see(&mut computer, windows, 60, &behind);
        assert_eq!((computer.asked.as_slice(), computer.events.len()), ([(18, CHROME)].as_slice(), 0), "windows: {windows}");
        // A moment without the microphone is still the same call.
        kept.see(&mut computer, windows, 2, &[]);
        kept.see(&mut computer, windows, 20, &behind);
        assert_eq!((computer.asked.len(), computer.events.len()), (1, 0), "windows: {windows}");
        // Let go and taken again: a new call, and it starts by itself as always.
        kept.see(&mut computer, windows, 4, &[]);
        kept.see(&mut computer, windows, 5, &behind);
        assert_eq!((computer.asked.len(), computer.events), (1, vec![(94, MicUseEvent::Start(SourceApp::WhatsappWeb))]), "windows: {windows}");
    }
}

#[test]
fn an_ai_site_opened_right_after_meet_s_address_was_read_keeps_it_from_starting_by_itself() {
    // Windows reads the address bars once: here before the AI site opens, and before the 3 s are over.
    let meet = ("Meet - abc-defg-hij", "https://meet.google.com/abc-defg-hij");
    for ai in [("ChatGPT", "https://chatgpt.com/"), ("New chat - Claude", "https://claude.ai/new"), ("Google Gemini", "https://gemini.google.com/app")] {
        let (mut computer, mut kept) = (Computer::new(), Kept::default());
        kept.see(&mut computer, true, 2, &[meet]);
        kept.see(&mut computer, true, 60, &[meet, ai]);
        assert_eq!((computer.asked.as_slice(), computer.events.len()), ([(5, CHROME)].as_slice(), 0), "{ai:?}");
        // Then the news in front of it: it counts by the title seen, as its address was never read.
        kept.see(&mut computer, true, 60, &[meet, ("News", "https://news.example.test/a")]);
        assert_eq!((computer.asked.len(), computer.events.len()), (1, 0), "{ai:?}");
    }
}

#[test]
fn a_call_app_of_the_computer_and_a_call_in_another_browser_start_beside_claude_as_always() {
    let claude = || TreeAudio { urls: vec!["claude.ai".into()], ..page(CHROME, true) };
    for (call, source) in [
        (app("us.zoom.xos"), SourceApp::Zoom),
        (app("com.microsoft.teams2"), SourceApp::MicrosoftTeams),
        (app("net.whatsapp.WhatsApp"), SourceApp::Whatsapp),
        (app("Zoom.exe"), SourceApp::Zoom),
        (app("ms-teams.exe"), SourceApp::MicrosoftTeams),
        (app("WhatsApp.exe"), SourceApp::Whatsapp),
        (meet(), SourceApp::GoogleMeet),
    ] {
        let name = call.name.clone();
        let mut computer = Computer::new();
        computer.see(60, &[claude(), call]);
        assert_eq!((computer.events, computer.asked), (vec![(3, MicUseEvent::Start(source))], vec![]), "{name}");
    }
}

#[test]
fn a_file_of_this_computer_beside_claude_is_asked_about_and_its_question_stays() {
    // As a Mac reads its tabs: no private window, no test page, then the address in front of each window.
    let mut tree = TreeAudio { urls: Vec::new(), ..page(CHROME, true) };
    tab_read_from("0, 0, https://claude.ai/new, file:///Users/x/Desktop/James.html", true).expect("the answer reads").apply(&mut tree);
    let both = [tree];
    let mut mac = Computer::new();
    mac.see(4, &both);
    assert_eq!(mac.asked, [(3, CHROME)]);
    for _ in 0..30 {
        let seen = mac.look(&both);
        assert_eq!((seen.over.len(), seen.verdicts), (0, vec![Verdict::Ask]));
    }
    assert_eq!((mac.asked.len(), mac.events.len()), (1, 0));
}

#[test]
fn a_page_nobody_knows_is_asked_about_beside_claude_and_its_question_stays() {
    let mut mac = Computer::new();
    let seen = mac.see(10, &windows(&["claude.ai", "calls.example.test"]));
    assert_eq!((mac.asked.as_slice(), seen.over.len(), mac.events.len()), ([(3, CHROME)].as_slice(), 0, 0));
    mac.goes_unanswered(CHROME);
    assert_eq!(mac.see(5, &windows(&["claude.ai", "calls.example.test"])).way_back, way(CHROME, true));
    // Asked already when Claude comes to the front of another window.
    let mut mac = Computer::new();
    mac.see(5, &windows(&["calls.example.test"]));
    for _ in 0..20 {
        let seen = mac.look(&windows(&["claude.ai", "calls.example.test"]));
        assert_eq!((seen.over.len(), seen.verdicts), (0, vec![Verdict::Ask]));
    }
    assert_eq!((mac.asked.len(), mac.events.len()), (1, 0));
    // Claude alone: nothing at all.
    let mut mac = Computer::new();
    let seen = mac.see(60, &windows(&["claude.ai", "chatgpt.com"]));
    assert_eq!((mac.asked.len(), mac.events.len(), seen.way_back), (0, 0, None));
}

/// The address of a running Meet.
const MEETING: &str = "https://meet.google.com/abc-defg-hij";

/// The call page a question about Chrome names, if any.
fn names(windows: &[TreeAudio; 1]) -> Option<String> {
    asked_page(&windows[0], &[], &|_| false, None, &CallSites::fallback()).1.site.and_then(|s| s.product)
}

/// Its question is over: Not now, or nobody answered.
fn turned_down(computer: &mut Computer, missed: bool) {
    if missed { computer.goes_unanswered(CHROME) } else { computer.ask.declined(CHROME) }
}

#[test]
fn a_question_without_a_name_is_asked_once_more_by_name_for_the_first_call_page_after_it() {
    let (unknown, meet) = (windows(&["claude.ai", "calls.example.test"]), windows(&["claude.ai", MEETING]));
    let (alone, zoom) = (windows(&["calls.example.test"]), windows(&["claude.ai", "https://app.zoom.us/wc/join/84512345678"]));
    assert_eq!((names(&unknown), names(&alone), names(&meet).as_deref()), (None, None, Some("Google Meet")));
    for (missed, first) in [(false, &unknown), (true, &unknown), (false, &alone)] {
        let mut mac = Computer::new();
        mac.see(5, first);
        turned_down(&mut mac, missed);
        assert_eq!(mac.see(10, first).way_back, way(CHROME, missed));
        assert_eq!(mac.asked, [(3, CHROME)]);
        // Meet comes to the front in the same call: asked about by name, after the 3 s every call waits.
        let seen = mac.see(10, &meet);
        assert_eq!((mac.asked.as_slice(), mac.events.len()), ([(3, CHROME), (18, CHROME)].as_slice(), 0), "missed {missed}");
        assert_eq!((seen.verdicts, seen.over.len(), seen.way_back), (vec![Verdict::Ask], 0, None), "it stays on the screen");
        // Turned down too: nothing more in this call, whatever comes to the front, and it can still be recorded.
        turned_down(&mut mac, missed);
        for pages in [&meet, first, &meet, &zoom, &meet] {
            assert_eq!(mac.see(300, pages).way_back, way(CHROME, missed));
        }
        assert_eq!((mac.asked.len(), mac.events.len()), (2, 0), "missed {missed}");
        // The next call has its own question.
        mac.see(4, &[]);
        mac.see(5, &meet);
        assert_eq!(mac.asked.len(), 3);
    }
    // As the loop reads the pages, on Windows and on a Mac: again 15 s after the first time.
    let claude = ("New chat - Claude", "https://claude.ai/new");
    for windows in [true, false] {
        let (mut computer, mut kept) = (Computer::new(), Kept::default());
        kept.see(&mut computer, windows, 5, &[claude, ("Counter 4", "https://calls.example.test/room/1")]);
        turned_down(&mut computer, false);
        kept.see(&mut computer, windows, 60, &[claude, ("Meet - abc-defg-hij", MEETING)]);
        assert_eq!((computer.asked.as_slice(), computer.events.len()), ([(3, CHROME), (18, CHROME)].as_slice(), 0), "windows: {windows}");
    }
}

#[test]
fn a_question_that_named_its_call_page_is_never_asked_twice() {
    let (meet, other_tab) = (windows(&["claude.ai", MEETING]), windows(&["claude.ai", "news.example.test"]));
    // Webex has no rule of its own: it is asked about by name with nothing beside it too.
    let webex = "https://acme.webex.com/meet/sara";
    let (alone, beside) = (windows(&[webex]), windows(&["claude.ai", webex]));
    assert_eq!((names(&alone).as_deref(), names(&beside).as_deref()), (Some("Webex"), Some("Webex")));
    for missed in [false, true] {
        for (asked, then) in [(&meet, [&other_tab, &meet, &beside, &meet]), (&alone, [&beside, &alone, &beside, &meet])] {
            let mut mac = Computer::new();
            mac.see(5, asked);
            turned_down(&mut mac, missed);
            for pages in then {
                mac.see(300, pages);
            }
            assert_eq!((mac.asked.as_slice(), mac.events.len()), ([(3, CHROME)].as_slice(), 0), "missed {missed}: {asked:?}");
        }
    }
}

#[test]
fn nothing_is_asked_by_name_after_never_for_over_another_question_or_once_the_call_was_recorded() {
    let (unknown, meet) = (windows(&["claude.ai", "calls.example.test"]), windows(&["claude.ai", MEETING]));
    // Never for …: nothing more in this call, and no way back.
    let mut mac = Computer::new();
    mac.see(5, &unknown);
    mac.ask.suppress(CHROME);
    assert_eq!(mac.see(1_200, &meet).way_back, None);
    assert_eq!(mac.asked.len(), 1);
    // Its question is still on the screen as Meet comes: none over it, only after it.
    let mut mac = Computer::new();
    mac.see(5, &unknown);
    mac.see(8, &meet);
    assert_eq!(mac.asked, [(3, CHROME)]);
    turned_down(&mut mac, false);
    mac.see(5, &meet);
    assert_eq!(mac.asked, [(3, CHROME), (13, CHROME)]);
    // In front for less than 3 s at a time.
    let mut mac = Computer::new();
    mac.see(5, &unknown);
    turned_down(&mut mac, false);
    for _ in 0..5 {
        mac.see(3, &meet);
        mac.see(3, &unknown);
    }
    assert_eq!(mac.asked.len(), 1);
    // Recorded from its question, and stopped by hand.
    let mut mac = Computer::new();
    mac.see(5, &unknown);
    mac.record(CHROME);
    mac.see(60, &unknown);
    mac.stop();
    assert_eq!(mac.see(1_200, &meet).way_back, way(CHROME, false));
    assert_eq!(mac.asked.len(), 1);
    // Recorded with Record now while Meet was in front, and stopped. While only the other page was, Meet is still asked about.
    for records in [Recording::Note, Recording::Call { by_itself: false }] {
        for (during, asked) in [(&meet, 1), (&unknown, 2)] {
            let mut mac = Computer::new();
            mac.see(5, &unknown);
            turned_down(&mut mac, false);
            mac.records = records;
            mac.see(60, during);
            mac.stop();
            mac.see(300, &meet);
            assert_eq!(mac.asked.len(), asked, "{records:?}");
        }
    }
}

#[test]
fn a_call_beside_the_person_s_own_never_record_site_is_asked_about_unless_its_app_is_off() {
    let mut mac = Computer::new();
    mac.settings.site_rules = vec![never_here("private.example.test")];
    let both = windows(&["private.example.test", "https://meet.google.com/abc-defg-hij"]);
    mac.see(60, &both);
    assert_eq!((mac.asked.as_slice(), mac.events.len()), ([(3, CHROME)].as_slice(), 0));
    // Also when the site they chose Never for is one of the built-in ones.
    let mut claude = Computer::new();
    claude.settings.site_rules = vec![never_here("claude.ai")];
    claude.see(60, &windows(&["https://claude.ai/new", "https://meet.google.com/abc-defg-hij"]));
    assert_eq!((claude.asked.as_slice(), claude.events.len()), ([(3, CHROME)].as_slice(), 0));
    // Its own page alone is never asked about.
    let mut alone = Computer::new();
    alone.settings.site_rules = vec![never_here("private.example.test")];
    alone.see(60, &windows(&["private.example.test"]));
    assert_eq!((alone.asked.len(), alone.events.len()), (0, 0));
    // Google Meet switched off: no question about it either.
    let mut off = Computer::new();
    off.settings.site_rules = vec![never_here("private.example.test")];
    off.settings.auto_record_apps.insert("google_meet".into(), false);
    let seen = off.see(60, &both);
    assert_eq!((off.asked.len(), off.events.len(), seen.verdicts), (0, 0, vec![Verdict::Ignore(IgnoreReason::AppOff)]));
}

#[test]
fn a_call_that_records_is_never_ended_by_a_never_record_site() {
    // Started by itself; then Claude comes in front of another window, of the call's own, and the person's own site too.
    let mut mac = Computer::new();
    mac.settings.site_rules = vec![never_here("private.example.test")];
    let meeting = "https://meet.google.com/abc-defg-hij";
    mac.see(10, &windows(&[meeting]));
    for urls in [&["claude.ai", meeting][..], &["claude.ai"], &["private.example.test"], &["private.example.test", meeting], &["claude.ai", "web.whatsapp.com"], &["claude.ai", "calls.example.test"]] {
        let seen = mac.see(30, &windows(urls));
        assert_eq!(seen.recorded, Some((CHROME, SourceApp::GoogleMeet)), "{urls:?}");
        assert!(mac.recording(), "{urls:?}");
    }
    assert_eq!((mac.events.as_slice(), mac.asked.len()), ([(3, MicUseEvent::Start(SourceApp::GoogleMeet))].as_slice(), 0));
    // Recorded from the question.
    let mut mac = Computer::new();
    mac.see(5, &windows(&["claude.ai", "calls.example.test"]));
    mac.record(CHROME);
    mac.see(60, &windows(&["claude.ai"]));
    assert!(mac.recording() && mac.events.is_empty());
}

// ---- The evening of 26 December -------------------------------------------------------------------------------------

#[test]
fn the_evening_of_26_december_is_recorded() {
    // A new installation: a page nobody told the app about takes the microphone and plays sound for five minutes.
    let mut mac = Computer::new();
    mac.see(15, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME)], "asked, with every setting as it comes");
    // He misses it. While he talks on, the menu and the window still offer to record.
    mac.goes_unanswered(CHROME);
    let seen = mac.see(285, &[page(CHROME, true)]);
    assert_eq!((mac.asked.len(), seen.way_back), (1, way(CHROME, true)));
    // He stops, and starts again half a minute later: a new call, asked about again, well within ten minutes.
    let seen = mac.see(30, &[]);
    assert_eq!(seen.way_back, None);
    mac.see(4, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME), (333, CHROME)]);
    // Record: both sides, until he lets go of the microphone.
    mac.record(CHROME);
    let seen = mac.see(300, &[page(CHROME, true)]);
    assert_eq!((seen.recorded, seen.way_back), (Some((CHROME, SourceApp::Other)), None));
    mac.see(10, &[]);
    assert_eq!(mac.events, [(639, MicUseEvent::Stop(SourceApp::Other))]);
    assert_eq!(mac.asked.len(), 2);
    // Record on the prompt and on the way back is one start: a call's, my side and theirs.
    let detect = include_str!("../src/detect/mod.rs");
    let start = &detect[detect.find("async fn record_tree(").expect("the one start")..];
    let start = &start[..start.find("\n}\n").unwrap()];
    let (before, after) = start.split_once("crate::actions::start_call_recording(app, SourceApp::Other.as_str(), true).await?;").expect("a call's start");
    assert!(before.contains("lock(&state.detect.call).adopt(root_pid);"), "{start}");
    // Followed only once this press has started a recording (never one that ran already), before anything can stop it.
    let started = &after[after.find("if let Some(started) = chip_started(").expect("only a recording this press started")..];
    assert!(started.contains("lock(&state.detect.call).started(root_pid);\n            lock(&state.detect.ask).recorded(steady_ms(), root_pid);"), "{start}");
    let actions = include_str!("../src/actions.rs");
    let call = &actions[actions.find("pub async fn start_call_recording_with(").unwrap()..];
    assert!(call[..call.find("\n}\n").unwrap()].contains("state.capture.start(&paths::recordings(&state.data_dir), RecordingMode::Call, source_app, client_id.clone(), waits, &goes_on)"));
    assert!(include_str!("../src/audio/mod.rs").contains("RecordingMode::Call => Streams { mic: true, system: true },"));
}
