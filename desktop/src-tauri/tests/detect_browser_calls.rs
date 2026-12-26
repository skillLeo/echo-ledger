//! A call in the browser is never missed without a word (LA-07): a page nobody told the app about is asked about without
//! any switch, each call gets its own question, and a question that went by leaves a way back while the call goes on.
//! Everything here is pure: trees are built by hand and looked at once a second, as the loop does.

use desktop_lib::call_rules::Policy;
use desktop_lib::detect::classify::SourceApp;
use desktop_lib::detect::decide::{AskTracker, CallTracker, IgnoreReason, Look, TreeAudio, Verdict, WayBack, Wishes, look};
use desktop_lib::detect::sites::SiteRule;
use desktop_lib::detect::state::MicUseEvent;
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
    recording: bool,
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
            recording: false,
            asked: Vec::new(),
            events: Vec::new(),
            now: 0,
        }
    }

    fn look(&mut self, trees: &[TreeAudio]) -> Look {
        let wishes = Wishes::of(&self.settings, &self.policy, !self.viewer, self.signed_in);
        let seen = look(&mut self.call, &mut self.ask, self.now * 1_000, trees, &wishes, self.recording);
        if let Some(pid) = seen.ask {
            self.asked.push((self.now, pid));
        }
        if let Some(event) = seen.event {
            self.events.push((self.now, event));
            self.recording = matches!(event, MicUseEvent::Start(_));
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

    /// Record, on the prompt or on the way back.
    fn record(&mut self, pid: u32) {
        self.call.adopt(pid);
        self.recording = true;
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
    mac.recording = true;
    assert_eq!(mac.look(&[page(CHROME, true)]).way_back, None);
    mac.recording = false;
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
    mac.recording = false; // Stop, twenty minutes later, the call still on
    let seen = mac.see(1_200, &[page(CHROME, true)]);
    assert_eq!((mac.asked.len(), seen.way_back), (1, way(CHROME, false)));
    // The same after a call recorded by itself, whose browser shows another tab when it is stopped.
    let mut mac = Computer::new();
    mac.see(10, &[TreeAudio { urls: vec!["meet.google.com".into()], ..page(CHROME, true) }]);
    mac.see(10, &[page(CHROME, true)]);
    mac.recording = false;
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
    assert_eq!(mac.events, [(8, MicUseEvent::Start(SourceApp::Other)), (70, MicUseEvent::Stop(SourceApp::Other))]);
    mac.see(4, &[page(CHROME, true)]);
    assert_eq!(mac.asked, [(3, CHROME), (74, CHROME)], "one second after the recording stopped");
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
    assert!(matches!(mac.events[..], [(_, MicUseEvent::Start(SourceApp::Other)), (639, MicUseEvent::Stop(SourceApp::Other))]), "{:?}", mac.events);
    assert_eq!(mac.asked.len(), 2);
    // Record on the prompt and on the way back is one start: a call's, my side and theirs.
    let detect = include_str!("../src/detect/mod.rs");
    let start = &detect[detect.find("async fn record_tree(").expect("the one start")..];
    let start = &start[..start.find("\n}\n").unwrap()];
    assert!(start.contains("crate::actions::start_call_recording(app, SourceApp::Other.as_str(), true).await?;"), "{start}");
    let actions = include_str!("../src/actions.rs");
    let call = &actions[actions.find("pub async fn start_call_recording_with(").unwrap()..];
    assert!(call[..call.find("\n}\n").unwrap()].contains("state.capture.start(&paths::recordings(&state.data_dir), RecordingMode::Call, source_app, client_id)"));
    assert!(include_str!("../src/audio/mod.rs").contains("RecordingMode::Call => Streams { mic: true, system: true },"));
}
