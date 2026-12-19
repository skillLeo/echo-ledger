//! One second of the capture thread: the privacy gate, the window or screen to capture, one frame and the detector.
//! It reaches the system only through [`ScreenSystem`], so tests drive it with a stand-in system and synthetic frames.

use std::sync::atomic::{AtomicBool, Ordering};

use super::detect::{Detector, Luma, Trigger};
use super::platform::{Frame, Grab, ScreenSystem, Target, Wanted};
use super::privacy::{Facts, Gate, HoldReason, OffReason, PRESS_SCREEN, gate};

/// Hides EchoLedger's own windows from what is captured where the system cannot leave them out of a screen's picture
/// (Windows): called with true before a whole screen's capture opens and with false once it closed. True when the
/// windows are as asked; a screen's capture opens only once they are hidden.
pub type Shield<'a> = Box<dyn FnMut(bool) -> bool + 'a>;

/// A press of "Capture screen now" whose capture fails this many times in a row is given up (the pill says so).
pub const PRESS_TRIES: u8 = 2;

/// A capture opened for a press is looked at again this often, at most [`FIRST_FRAME_LOOKS`] times, until its first
/// frame came: Windows' capture delivers it a moment after it opens, so the press keeps the screen in the same second.
const FIRST_FRAME_STEP: std::time::Duration = std::time::Duration::from_millis(50);
const FIRST_FRAME_LOOKS: u32 = 10;

/// While another app shares the screen, the meeting window is searched for and looked at this often at most (a
/// press of "Capture screen now" or pointing words look at once): each look asks the window server for every window
/// and a screenshot (measured on a Mac: 10 to 50 ms of its time, 15 ms of the screen recorder's and 25 ms of the
/// privacy service's), while the meeting app captures the screen itself for the share. A settled change is still kept, 5 to 10 s
/// after it came instead of 2 to 3 s, which is about the gap automatic screens keep anyway.
pub const SHARE_LOOK_EVERY_MS: u64 = 5_000;

/// What one second came to.
pub enum Sample {
    /// Nothing is captured for this recording (screens off, not in the plan, the project's switch…).
    Off(OffReason),
    /// The capture holds for now, and why (it is closed meanwhile, so Windows 10 drops its border too).
    Held(HoldReason),
    /// The capture looks at its target and found nothing new to keep.
    Watching,
    /// Keep this frame.
    Keep { frame: Frame, trigger: Trigger },
}

/// The capture of one recording: its detector and the open capture.
pub struct Sampler<'a> {
    system: &'a dyn ScreenSystem,
    detector: Detector,
    capture: Option<Box<dyn Grab>>,
    shield: Option<Shield<'a>>,
    /// The shield was asked to hide the windows (and not yet to show them again), and whether it said it did.
    shield_asked: bool,
    shielded: bool,
    /// Failed captures of the waiting press so far.
    press_tries: u8,
    /// Another app shares the screen now: looks are [`SHARE_LOOK_EVERY_MS`] apart.
    sharing: bool,
    /// When the last look (window search and screenshot) was made, and whether it held and why.
    looked: Option<(u64, Option<HoldReason>)>,
}

impl<'a> Sampler<'a> {
    pub fn new(system: &'a dyn ScreenSystem) -> Self {
        Self { system, detector: Detector::new(), capture: None, shield: None, shield_asked: false, shielded: false, press_tries: 0, sharing: false, looked: None }
    }

    /// Hides EchoLedger's own windows while a whole screen is captured (Windows).
    #[cfg(any(windows, test))]
    pub fn with_shield(mut self, shield: Shield<'a>) -> Self {
        self.shield = Some(shield);
        self
    }

    /// Automatic screens on or off for this meeting's app (only "Capture screen now" keeps one while off).
    pub fn set_automatic(&mut self, on: bool) {
        self.detector.set_automatic(on);
    }

    /// Another app shares the screen (the share safety net saw its bar), or no longer.
    pub fn set_sharing(&mut self, on: bool) {
        self.sharing = on;
    }

    /// The capture is open now.
    pub fn open(&self) -> bool {
        self.capture.is_some()
    }

    /// What the open capture looks at.
    pub fn target(&self) -> Option<Target> {
        self.capture.as_ref().map(|c| c.target())
    }

    /// Hides EchoLedger's own windows (`hide`) or gives them back; true when they are as asked (always without a
    /// shield). Hiding is asked again until it took effect; giving back follows any hiding asked for, even one that
    /// was not confirmed in time.
    fn shield(&mut self, hide: bool) -> bool {
        let Some(shield) = self.shield.as_mut() else { return true };
        if hide && !self.shielded {
            self.shield_asked = true;
            self.shielded = shield(true);
        } else if !hide && self.shield_asked {
            shield(false);
            (self.shield_asked, self.shielded) = (false, false);
        }
        self.shielded == hide
    }

    /// The display a press of "Capture screen now" takes when the meeting has no window to show: that of a window of the meeting
    /// app that shows, else the main one; an excluded app on it still holds it (`platform::choose`).
    fn screen_for_press(&self, wanted: &Wanted<'_>) -> Result<Target, HoldReason> {
        self.system.find_target(&Wanted { mode: PRESS_SCREEN, ..*wanted })
    }

    /// The capture failed while a press waits: after [`PRESS_TRIES`] failures it is given up (and the pill says so).
    fn press_failed(&mut self, manual: &AtomicBool) {
        if !manual.load(Ordering::SeqCst) {
            return;
        }
        self.press_tries += 1;
        if self.press_tries >= PRESS_TRIES {
            self.drop_press(manual);
        }
    }

    /// Drops the waiting press, if any, with its failed tries: the next press gets all of its own.
    fn drop_press(&mut self, manual: &AtomicBool) {
        manual.store(false, Ordering::SeqCst);
        self.press_tries = 0;
    }

    /// Closes the capture, then gives EchoLedger's windows back to other captures.
    fn close(&mut self) {
        self.capture = None;
        self.shield(false);
    }

    /// One sample at `now_ms` (any monotonic clock). `facts` comes from the app; the system's support and permission
    /// are filled in here. `words`: pointing words were heard since the last frame (taken when a
    /// frame is looked at, dropped while the capture holds).
    pub fn tick(&mut self, facts: Facts, wanted: &Wanted<'_>, now_ms: u64, words: &AtomicBool) -> Sample {
        self.tick_asked(facts, wanted, now_ms, words, &AtomicBool::new(false))
    }

    /// [`Self::tick`], and `manual`: "Capture screen now" was pressed since the last frame. It keeps the next frame looked at;
    /// a press while the capture is off or holds is dropped, so it never fires later by surprise.
    pub fn tick_asked(&mut self, facts: Facts, wanted: &Wanted<'_>, now_ms: u64, words: &AtomicBool, manual: &AtomicBool) -> Sample {
        let facts = Facts { supported: self.system.supported(), permission: self.system.permission(), ..facts };
        let gate = gate(&facts);
        let look = gate == Gate::Look;
        // Another app shares the screen: between looks the last one's answer stands (the gate above still acts at once).
        if look && let Some(rested) = self.rest(now_ms, words.load(Ordering::SeqCst) || manual.load(Ordering::SeqCst)) {
            return rested;
        }
        let sample = self.sample(gate, wanted, now_ms, words, manual);
        let held = if let Sample::Held(reason) = &sample { Some(*reason) } else { None };
        self.looked = look.then_some((now_ms, held));
        sample
    }

    /// What a second between looks gives during a share (none: look now). A press or pointing words look at once.
    fn rest(&self, now_ms: u64, asked: bool) -> Option<Sample> {
        let (at, held) = self.looked?;
        // Half a second of slack: the loop's seconds are a little longer than a second.
        let resting = self.sharing && !asked && now_ms.saturating_sub(at) + 500 < SHARE_LOOK_EVERY_MS;
        resting.then(|| held.map_or(Sample::Watching, Sample::Held))
    }

    /// The gate's answer acted on: the capture closed, or the window searched for and looked at.
    fn sample(&mut self, gate: Gate, wanted: &Wanted<'_>, now_ms: u64, words: &AtomicBool, manual: &AtomicBool) -> Sample {
        let target = match gate {
            Gate::Off(reason) => {
                self.close();
                self.drop_press(manual);
                return Sample::Off(reason);
            }
            Gate::Hold(reason) => Err(reason),
            Gate::Look => match self.system.find_target(wanted) {
                // "Capture screen now" with no meeting window to show (not found, or minimised): the person asked for this
                // screen, so the meeting's display is taken, else the main one, our own windows left out of it.
                Err(HoldReason::NoWindow | HoldReason::Minimised) if manual.load(Ordering::SeqCst) => self.screen_for_press(wanted),
                found => found,
            },
        };
        let target = match target {
            Ok(target) => target,
            Err(reason) => {
                self.close();
                words.store(false, Ordering::SeqCst);
                self.drop_press(manual);
                return Sample::Held(reason);
            }
        };
        // Nothing automatic can be kept (automatic capture off for the meeting's app, or the meeting's 200 kept) and no
        // press waits: the capture closes (no frames taken, no border, our windows given back); a press opens it.
        if !self.detector.automatic_possible() && !manual.load(Ordering::SeqCst) {
            self.close();
            words.store(false, Ordering::SeqCst);
            return Sample::Watching;
        }
        // A new target, or back after a hold: the picture may have jumped, so settling starts again.
        let opened = self.capture.as_ref().is_none_or(|c| c.target() != target);
        if opened {
            self.capture = None;
            self.detector.restart();
            // A whole screen is captured only once EchoLedger's own windows are hidden from it.
            if !self.shield(matches!(target, Target::Display(_))) {
                self.press_failed(manual);
                return Sample::Held(HoldReason::Starting);
            }
            match self.system.open(target) {
                Ok(open) => self.capture = Some(open),
                Err(e) => {
                    eprintln!("[echoledger] {e}");
                    self.close();
                    self.press_failed(manual);
                    return Sample::Held(HoldReason::NoWindow);
                }
            }
        }
        let Some(capture) = self.capture.as_mut() else { return Sample::Watching };
        let mut grabbed = capture.grab();
        // Opened just now for a press: its first frame may not have come yet, so it is waited for a moment.
        if opened && manual.load(Ordering::SeqCst) {
            for _ in 1..FIRST_FRAME_LOOKS {
                if !matches!(grabbed, Ok(None)) {
                    break;
                }
                std::thread::sleep(FIRST_FRAME_STEP);
                grabbed = capture.grab();
            }
        }
        let frame = match grabbed {
            Ok(Some(frame)) => frame,
            Ok(None) => {
                self.press_failed(manual);
                return Sample::Watching;
            }
            Err(e) => {
                eprintln!("[echoledger] screen capture: {e}");
                self.close();
                self.press_failed(manual);
                return Sample::Watching;
            }
        };
        self.press_tries = 0;
        let words = words.swap(false, Ordering::SeqCst);
        let manual = manual.swap(false, Ordering::SeqCst);
        let kept = Luma::from_bgra(&frame.bgra, frame.width as usize, frame.height as usize, frame.stride).and_then(|luma| self.detector.observe_asked(now_ms, &luma, words, manual));
        match kept {
            // Looked at small once a second; the screen kept is taken again at the window's full size where the
            // system can (macOS), else the sample is it (Windows samples at full size).
            Some(trigger) => match capture.grab_full() {
                Ok(Some(full)) => Sample::Keep { frame: full, trigger },
                Ok(None) => Sample::Keep { frame, trigger },
                Err(e) => {
                    eprintln!("[echoledger] screen capture at full size: {e}");
                    Sample::Keep { frame, trigger }
                }
            },
            None => Sample::Watching,
        }
    }
}

impl Drop for Sampler<'_> {
    /// The recording ended: the capture closes and EchoLedger's windows are given back to other captures.
    fn drop(&mut self) {
        self.close();
    }
}

#[cfg(test)]
mod tests {
    use std::sync::{Arc, Mutex};

    use super::*;
    use crate::detect::classify::SourceApp;
    use crate::screens::platform::{MeetingTree, Snapshot, SysWindow, Target, choose};
    use crate::screens::privacy::{MEETING_WINDOW, WHOLE_SCREEN, WindowFacts};

    /// A stand-in system: windows the test arranges, `choose` deciding like the real backends, frames the test paints.
    #[derive(Default)]
    struct FakeSystem {
        denied: bool,
        snapshot: Mutex<Snapshot>,
        /// Brightness of the next frames (a different value is a different screen).
        paint: Arc<Mutex<u8>>,
        opened: Mutex<Vec<Target>>,
        /// How many of the next grabs fail.
        failing: Arc<Mutex<u32>>,
        /// How many grabs of each capture opened from now on find no frame yet (Windows' capture delivers its first
        /// frame a moment after it opens).
        late: Mutex<u32>,
        /// Window searches, and screenshots (small, full size) asked of the system.
        finds: std::sync::atomic::AtomicU32,
        shots: Arc<std::sync::atomic::AtomicU32>,
        full_shots: Arc<std::sync::atomic::AtomicU32>,
    }

    struct FakeGrab {
        target: Target,
        paint: Arc<Mutex<u8>>,
        failing: Arc<Mutex<u32>>,
        late: u32,
        shots: Arc<std::sync::atomic::AtomicU32>,
        full_shots: Arc<std::sync::atomic::AtomicU32>,
    }

    impl Grab for FakeGrab {
        fn target(&self) -> Target {
            self.target
        }

        fn grab(&mut self) -> Result<Option<Frame>, String> {
            self.shots.fetch_add(1, Ordering::SeqCst);
            {
                let mut failing = self.failing.lock().unwrap();
                if *failing > 0 {
                    *failing -= 1;
                    return Err("the capture failed".into());
                }
            }
            if self.late > 0 {
                self.late -= 1;
                return Ok(None);
            }
            let v = *self.paint.lock().unwrap();
            let (width, height) = (320u32, 180u32);
            // A "slide": text bars whose place depends on the paint, so each paint is a different screen.
            let mut bgra = vec![240u8; (width * height * 4) as usize];
            for y in 0..height as usize {
                for x in 0..width as usize {
                    if (y / 10 + x / 40 + v as usize).is_multiple_of(3) {
                        bgra[(y * width as usize + x) * 4..][..3].copy_from_slice(&[20, 20, 20]);
                    }
                }
            }
            Ok(Some(Frame { width, height, stride: width as usize * 4, bgra }))
        }

        fn grab_full(&mut self) -> Result<Option<Frame>, String> {
            self.full_shots.fetch_add(1, Ordering::SeqCst);
            let (width, height) = FULL;
            Ok(Some(Frame { width, height, stride: width as usize * 4, bgra: vec![200u8; (width * height * 4) as usize] }))
        }
    }

    /// The window's full size, which a kept screen is taken again at (the samples are smaller).
    const FULL: (u32, u32) = (1280, 720);

    impl ScreenSystem for FakeSystem {
        fn supported(&self) -> bool {
            true
        }
        fn borderless(&self) -> bool {
            true
        }
        fn permission(&self) -> bool {
            !self.denied
        }
        fn request_permission(&self) -> bool {
            !self.denied
        }
        fn find_target(&self, wanted: &Wanted<'_>) -> Result<Target, HoldReason> {
            self.finds.fetch_add(1, Ordering::SeqCst);
            choose(wanted, &self.snapshot.lock().unwrap())
        }
        fn open(&self, target: Target) -> Result<Box<dyn Grab>, String> {
            self.opened.lock().unwrap().push(target);
            let (shots, full_shots) = (self.shots.clone(), self.full_shots.clone());
            Ok(Box::new(FakeGrab { target, paint: self.paint.clone(), failing: self.failing.clone(), late: *self.late.lock().unwrap(), shots, full_shots }))
        }
    }

    fn meeting_window(title: &str) -> SysWindow {
        SysWindow { id: 7, meeting: true, displays: vec![1], bundle: None, size: None, facts: WindowFacts { title: title.into(), process: "Zoom.exe".into(), visible: true, area: 2_000_000, ..Default::default() } }
    }

    fn system() -> FakeSystem {
        let s = FakeSystem::default();
        *s.snapshot.lock().unwrap() = Snapshot { windows: vec![meeting_window("Zoom Meeting")], main: Some(1) };
        s
    }

    fn facts() -> Facts {
        Facts { enabled: true, call: true, plan: true, server: true, project: Some(true), supported: true, keychain: true, permission: true, user_paused: false, recording_paused: false }
    }

    fn zoom() -> MeetingTree {
        MeetingTree { root_pid: 1, app: SourceApp::Zoom, name: "Zoom.exe".into(), browser: false }
    }

    /// Ticks once a second over `seconds`; returns what each tick gave as a short word.
    fn run(sampler: &mut Sampler<'_>, facts: Facts, wanted: &Wanted<'_>, seconds: std::ops::Range<u64>, words: &AtomicBool) -> Vec<&'static str> {
        seconds
            .map(|s| match sampler.tick(facts, wanted, s * 1_000, words) {
                Sample::Off(_) => "off",
                Sample::Held(_) => "held",
                Sample::Watching => "watch",
                Sample::Keep { trigger: Trigger::Change, .. } => "change",
                Sample::Keep { trigger: Trigger::Words, .. } => "words",
                Sample::Keep { trigger: Trigger::Manual, .. } => "manual",
            })
            .collect()
    }

    /// What the system was asked: (window searches, screenshots, full-size screenshots).
    fn asked(system: &FakeSystem) -> (u32, u32, u32) {
        (system.finds.load(Ordering::SeqCst), system.shots.load(Ordering::SeqCst), system.full_shots.load(Ordering::SeqCst))
    }

    /// One minute of a recorded meeting after 5 s, a new slide every 20 s; what the system was asked and what was kept.
    fn a_minute(sharing: bool, whole_screen: bool) -> ((u32, u32, u32), Vec<&'static str>) {
        let system = system();
        let mut sampler = Sampler::new(&system);
        sampler.set_sharing(sharing);
        let meeting = zoom();
        let mode = if whole_screen { WHOLE_SCREEN } else { MEETING_WINDOW };
        let wanted = Wanted { mode, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        run(&mut sampler, facts(), &wanted, 0..5, &words);
        let before = asked(&system);
        let mut kept = Vec::new();
        for second in 5..65 {
            *system.paint.lock().unwrap() = (second / 20) as u8;
            kept.extend(run(&mut sampler, facts(), &wanted, second..second + 1, &words).into_iter().filter(|s| *s != "watch"));
        }
        let after = asked(&system);
        ((after.0 - before.0, after.1 - before.1, after.2 - before.2), kept)
    }

    #[test]
    fn while_another_app_shares_the_screen_the_system_is_asked_five_times_less() {
        for whole_screen in [false, true] {
            let (calm, kept_calm) = a_minute(false, whole_screen);
            let (share, kept_share) = a_minute(true, whole_screen);
            eprintln!("a minute (window searches, screenshots, full-size screenshots), whole screen {whole_screen}: no share {calm:?}, share {share:?}");
            assert_eq!((calm.0, calm.1), (60, 60), "no share: once a second, as before");
            assert!(share.0 <= 12 && share.1 <= 12, "a share: once every 5 s at most, not {share:?}");
            assert_eq!(share.0, share.1, "each screenshot has its own window search (the privacy rules), in the same second");
            assert_eq!(kept_calm, ["change", "change", "change"], "each new slide kept");
            assert_eq!(kept_share, kept_calm, "each new slide still kept during a share");
        }
    }

    #[test]
    fn during_a_share_a_press_or_pointing_words_look_at_once() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        sampler.set_sharing(true);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let none = AtomicBool::new(false);
        run(&mut sampler, facts(), &wanted, 0..10, &none);
        let at = asked(&system).0;
        // A press one second after a look: kept in that second.
        let press = AtomicBool::new(true);
        assert!(matches!(sampler.tick_asked(facts(), &wanted, 11_000, &none, &press), Sample::Keep { trigger: Trigger::Manual, .. }));
        assert_eq!(asked(&system).0, at + 1);
        // Pointing words over a new slide, two seconds after a look: looked at in that second.
        *system.paint.lock().unwrap() = 1;
        let words = AtomicBool::new(true);
        assert_eq!(run(&mut sampler, facts(), &wanted, 12..13, &words), ["words"]);
        assert_eq!(asked(&system).0, at + 2);
    }

    #[test]
    fn during_a_share_the_privacy_rules_act_at_once_and_the_end_of_the_share_looks_at_once() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        sampler.set_sharing(true);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        run(&mut sampler, facts(), &wanted, 0..10, &words);
        assert!(sampler.open());
        // Paused by the person a second after a look: closed in that second, nothing more taken.
        let paused = Facts { user_paused: true, ..facts() };
        let shots = asked(&system).1;
        assert!(matches!(sampler.tick(paused, &wanted, 11_000, &words), Sample::Held(_)));
        assert!(!sampler.open());
        assert_eq!(run(&mut sampler, paused, &wanted, 12..20, &words), ["held"; 8]);
        assert_eq!(asked(&system).1, shots);
        // Back on: looked at at once, then every 5 s again.
        let finds = asked(&system).0;
        run(&mut sampler, facts(), &wanted, 20..21, &words);
        assert_eq!(asked(&system).0, finds + 1);
        // A minimised meeting window found at a look stays held until the next look.
        system.snapshot.lock().unwrap().windows[0].facts.minimised = true;
        assert_eq!(run(&mut sampler, facts(), &wanted, 25..30, &words), ["held"; 5]);
        assert!(!sampler.open());
        // The share ended: the next second looks.
        system.snapshot.lock().unwrap().windows[0].facts.minimised = false;
        sampler.set_sharing(false);
        let finds = asked(&system).0;
        run(&mut sampler, facts(), &wanted, 31..32, &words);
        assert_eq!(asked(&system).0, finds + 1);
        assert!(sampler.open());
    }

    #[test]
    fn a_settled_screen_is_kept_and_kept_once() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        assert_eq!(run(&mut sampler, facts(), &wanted, 0..5, &words), ["watch", "watch", "change", "watch", "watch"]);
        assert_eq!(*system.opened.lock().unwrap(), vec![Target::Window(7)], "opened once, kept open");
        // The next slide.
        *system.paint.lock().unwrap() = 1;
        assert_eq!(run(&mut sampler, facts(), &wanted, 5..9, &words), ["watch", "watch", "change", "watch"]);
    }

    #[test]
    fn pointing_words_take_a_changed_screen_at_once() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        // The first slide is kept at 2 s; words 5 s after it (the gap every automatic screen keeps) over a new slide.
        run(&mut sampler, facts(), &wanted, 0..7, &words);
        *system.paint.lock().unwrap() = 2;
        words.store(true, Ordering::SeqCst);
        assert_eq!(run(&mut sampler, facts(), &wanted, 7..8, &words), ["words"]);
        assert!(!words.load(Ordering::SeqCst), "the words were used");
        // Said again over the same screen: nothing new.
        words.store(true, Ordering::SeqCst);
        assert_eq!(run(&mut sampler, facts(), &wanted, 13..15, &words), ["watch", "watch"]);
    }

    #[test]
    fn a_minimised_meeting_window_closes_the_capture_until_it_is_back() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(true);
        run(&mut sampler, facts(), &wanted, 0..3, &AtomicBool::new(false));
        system.snapshot.lock().unwrap().windows[0].facts.minimised = true;
        assert!(matches!(sampler.tick(facts(), &wanted, 3_000, &words), Sample::Held(HoldReason::Minimised)));
        assert!(!sampler.open(), "nothing is captured while it is minimised");
        assert!(!words.load(Ordering::SeqCst), "words heard while held take no screen later");
        system.snapshot.lock().unwrap().windows[0].facts.minimised = false;
        assert_eq!(run(&mut sampler, facts(), &wanted, 4..8, &AtomicBool::new(false)), ["watch", "watch", "watch", "watch"], "the same screen as before: nothing new");
        assert_eq!(system.opened.lock().unwrap().len(), 2, "opened again once it was back");
    }

    #[test]
    fn an_excluded_app_on_the_screen_holds_the_whole_screen_capture() {
        let system = system();
        let vault = SysWindow { id: 9, meeting: false, displays: vec![1], bundle: None, size: None, facts: WindowFacts { title: "Bitwarden".into(), process: "Bitwarden.exe".into(), visible: true, area: 400_000, ..Default::default() } };
        system.snapshot.lock().unwrap().windows.push(vault);
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let excluded = vec!["Bitwarden".to_string()];
        let words = AtomicBool::new(false);
        let whole = Wanted { mode: WHOLE_SCREEN, meeting: Some(&meeting), excluded: &excluded, site_rules: &[] };
        assert!(matches!(sampler.tick(facts(), &whole, 0, &words), Sample::Held(HoldReason::ExcludedApp)));
        assert!(system.opened.lock().unwrap().is_empty());
        // The meeting window alone never shows the vault.
        let window = Wanted { mode: MEETING_WINDOW, ..whole };
        assert!(matches!(sampler.tick(facts(), &window, 1_000, &words), Sample::Watching));
        // The meeting app itself on the list: nothing at all.
        let zoom_excluded = vec!["Zoom".to_string()];
        let listed = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &zoom_excluded, site_rules: &[] };
        assert!(matches!(sampler.tick(facts(), &listed, 2_000, &words), Sample::Held(HoldReason::ExcludedApp)));
        assert!(!sampler.open());
    }

    #[test]
    fn a_whole_screen_opens_only_once_our_windows_are_hidden_and_gives_them_back_after() {
        use std::cell::{Cell, RefCell};
        let system = system();
        // Each call: hide or give back, and how many captures had opened by then.
        let calls: RefCell<Vec<(bool, usize)>> = RefCell::new(Vec::new());
        let confirms = Cell::new(false);
        let meeting = zoom();
        let words = AtomicBool::new(false);
        {
            let mut sampler = Sampler::new(&system).with_shield(Box::new(|hide| {
                calls.borrow_mut().push((hide, system.opened.lock().unwrap().len()));
                confirms.get() || !hide
            }));
            let whole = Wanted { mode: WHOLE_SCREEN, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
            // Windows did not confirm in time: nothing opens, and hiding is asked again the next second.
            assert!(matches!(sampler.tick(facts(), &whole, 0, &words), Sample::Held(HoldReason::Starting)));
            assert!(system.opened.lock().unwrap().is_empty());
            confirms.set(true);
            assert!(matches!(sampler.tick(facts(), &whole, 1_000, &words), Sample::Watching));
            assert_eq!(*system.opened.lock().unwrap(), vec![Target::Display(1)]);
            assert_eq!(*calls.borrow(), vec![(true, 0), (true, 0)], "hidden before the screen's capture opened");
            sampler.tick(facts(), &whole, 2_000, &words);
            assert_eq!(calls.borrow().len(), 2, "not asked again while the capture stays open");
            // A pause closes the capture and gives the windows back.
            assert!(matches!(sampler.tick(Facts { user_paused: true, ..facts() }, &whole, 3_000, &words), Sample::Held(HoldReason::You)));
            assert_eq!(calls.borrow().last(), Some(&(false, 1)));
            // The meeting window alone never shows our windows: nothing to hide.
            let window = Wanted { mode: MEETING_WINDOW, ..whole };
            sampler.tick(facts(), &window, 4_000, &words);
            assert_eq!((calls.borrow().len(), system.opened.lock().unwrap().last().copied()), (3, Some(Target::Window(7))));
            sampler.tick(facts(), &whole, 5_000, &words);
            assert_eq!(calls.borrow().last(), Some(&(true, 2)));
        }
        assert_eq!(calls.borrow().last().map(|c| c.0), Some(false), "given back when the recording ended");
        // Without a shield (macOS leaves our windows out of the picture itself) a whole screen opens at once.
        let mut plain = Sampler::new(&system);
        let whole = Wanted { mode: WHOLE_SCREEN, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        assert!(matches!(plain.tick(facts(), &whole, 0, &words), Sample::Watching));
    }

    #[test]
    fn a_project_with_screens_off_and_the_other_off_switches_capture_nothing() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        let cases = [
            (Facts { project: Some(false), ..facts() }, OffReason::Project),
            (Facts { plan: false, ..facts() }, OffReason::Plan),
            (Facts { server: false, ..facts() }, OffReason::Server),
            (Facts { enabled: false, ..facts() }, OffReason::Setting),
            (Facts { call: false, ..facts() }, OffReason::NotACall),
            (Facts { keychain: false, ..facts() }, OffReason::Keychain),
        ];
        for (facts, expected) in cases {
            for s in 0..4 {
                assert!(matches!(sampler.tick(facts, &wanted, s * 1_000, &words), Sample::Off(reason) if reason == expected), "{expected:?}");
            }
        }
        assert!(system.opened.lock().unwrap().is_empty(), "no window was ever opened");
        // While the project is still being read nothing is kept either.
        assert!(matches!(sampler.tick(Facts { project: None, ..facts() }, &wanted, 5_000, &words), Sample::Held(HoldReason::Starting)));
        assert!(system.opened.lock().unwrap().is_empty());
    }

    fn ask(sampler: &mut Sampler<'_>, facts: Facts, wanted: &Wanted<'_>, at_s: u64, manual: &AtomicBool) -> &'static str {
        match sampler.tick_asked(facts, wanted, at_s * 1_000, &AtomicBool::new(false), manual) {
            Sample::Keep { trigger: Trigger::Manual, .. } => "manual",
            Sample::Keep { .. } => "other",
            Sample::Held(_) => "held",
            Sample::Off(_) => "off",
            Sample::Watching => "watch",
        }
    }

    #[test]
    fn capture_now_keeps_the_screen_at_the_next_sample_even_unchanged() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        assert!(run(&mut sampler, facts(), &wanted, 0..4, &AtomicBool::new(false)).contains(&"change"), "the screen was kept once");
        let manual = AtomicBool::new(true);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 4, &manual), "manual", "the same screen again, because it was asked for");
        assert!(!manual.load(Ordering::SeqCst), "one press, one screen");
        assert_eq!(ask(&mut sampler, facts(), &wanted, 5, &manual), "watch");
    }

    #[test]
    fn a_press_whose_capture_fails_is_tried_twice_then_given_up_and_said() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        // One failure: the press waits for the next second, which keeps the screen.
        *system.failing.lock().unwrap() = 1;
        let manual = AtomicBool::new(true);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 0, &manual), "watch");
        assert!(manual.load(Ordering::SeqCst), "tried again");
        assert_eq!(ask(&mut sampler, facts(), &wanted, 1, &manual), "manual");
        // Two in a row: given up, so the pill says it could not capture (and nothing fires later by surprise).
        *system.failing.lock().unwrap() = 5;
        manual.store(true, Ordering::SeqCst);
        let first = sampler.tick_asked(facts(), &wanted, 2_000, &AtomicBool::new(false), &manual);
        assert!(!crate::screens::press_missed(true, manual.load(Ordering::SeqCst), &first), "still waiting");
        let second = sampler.tick_asked(facts(), &wanted, 3_000, &AtomicBool::new(false), &manual);
        assert!(!manual.load(Ordering::SeqCst), "given up after {PRESS_TRIES} tries");
        assert!(crate::screens::press_missed(true, false, &second));
        assert_eq!(crate::screens::missed_words(&second), crate::screens::MISSED);
        // A later press counts its own tries.
        *system.failing.lock().unwrap() = 1;
        manual.store(true, Ordering::SeqCst);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 4, &manual), "watch");
        assert!(manual.load(Ordering::SeqCst));
    }

    #[test]
    fn a_dropped_press_takes_its_failed_tries_with_it() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        for (at_s, drop) in [(0, Facts { user_paused: true, ..facts() }), (2, Facts { enabled: false, ..facts() })] {
            // A press fails once, then is dropped by a hold or by screens turned off.
            *system.failing.lock().unwrap() = 1;
            let manual = AtomicBool::new(true);
            assert_eq!(ask(&mut sampler, facts(), &wanted, at_s, &manual), "watch");
            assert!(manual.load(Ordering::SeqCst));
            assert_ne!(ask(&mut sampler, drop, &wanted, at_s, &manual), "manual");
            assert!(!manual.load(Ordering::SeqCst), "dropped");
            // The next press still gets both of its own tries.
            *system.failing.lock().unwrap() = 1;
            manual.store(true, Ordering::SeqCst);
            assert_eq!(ask(&mut sampler, facts(), &wanted, at_s + 1, &manual), "watch");
            assert!(manual.load(Ordering::SeqCst), "a fresh press is tried again, not given up after one failure");
            assert_eq!(ask(&mut sampler, facts(), &wanted, at_s + 1, &manual), "manual");
        }
    }

    #[test]
    fn a_press_while_screens_hold_is_dropped_not_kept_for_later() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let manual = AtomicBool::new(true);
        assert_eq!(ask(&mut sampler, Facts { user_paused: true, ..facts() }, &wanted, 0, &manual), "held");
        assert!(!manual.load(Ordering::SeqCst));
        manual.store(true, Ordering::SeqCst);
        assert_eq!(ask(&mut sampler, Facts { enabled: false, ..facts() }, &wanted, 1, &manual), "off");
        assert!(!manual.load(Ordering::SeqCst), "nor while screens are off");
    }

    #[test]
    fn capture_now_with_no_meeting_window_keeps_the_meeting_s_screen_once() {
        // The meeting window is not found (a Meet tab behind another, a call window the detector can't tell): the
        // automatic capture holds, but the person's press takes the screen, our own windows left out.
        let system = system();
        system.snapshot.lock().unwrap().windows.clear();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let manual = AtomicBool::new(false);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 0, &manual), "held");
        manual.store(true, Ordering::SeqCst);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 1, &manual), "manual");
        assert_eq!(*system.opened.lock().unwrap(), vec![Target::Display(1)]);
        assert!(!manual.load(Ordering::SeqCst), "one press, one screen");
        assert_eq!(ask(&mut sampler, facts(), &wanted, 2, &manual), "held", "the screen is not watched after the press");
        assert!(!sampler.open());
        // A minimised meeting window: the same.
        system.snapshot.lock().unwrap().windows.push(SysWindow { facts: WindowFacts { minimised: true, ..meeting_window("Zoom Meeting").facts }, ..meeting_window("Zoom Meeting") });
        manual.store(true, Ordering::SeqCst);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 3, &manual), "manual");
    }

    #[test]
    fn capture_now_never_takes_a_screen_an_excluded_app_is_on() {
        let system = system();
        let vault = SysWindow { id: 9, meeting: false, displays: vec![1], bundle: None, size: None, facts: WindowFacts { title: "Bitwarden".into(), process: "Bitwarden.exe".into(), visible: true, area: 400_000, ..Default::default() } };
        system.snapshot.lock().unwrap().windows = vec![vault];
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let excluded = vec!["Bitwarden".to_string()];
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &excluded, site_rules: &[] };
        let manual = AtomicBool::new(true);
        let sample = sampler.tick_asked(facts(), &wanted, 0, &AtomicBool::new(false), &manual);
        assert!(matches!(sample, Sample::Held(HoldReason::ExcludedApp)));
        assert!(system.opened.lock().unwrap().is_empty());
        assert!(!manual.load(Ordering::SeqCst), "dropped, never kept for later");
        // The pill says why in its own words, not "Couldn't capture the screen".
        assert_eq!(crate::screens::missed_words(&sample), "An app you keep out of screens is showing, so nothing was captured.");
    }

    #[test]
    fn a_screen_s_capture_for_a_press_waits_for_our_windows_to_be_hidden() {
        use std::cell::Cell;
        let system = system();
        system.snapshot.lock().unwrap().windows.clear();
        let confirms = Cell::new(false);
        let mut sampler = Sampler::new(&system).with_shield(Box::new(|hide| confirms.get() || !hide));
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let manual = AtomicBool::new(true);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 0, &manual), "held", "not hidden yet");
        assert!(system.opened.lock().unwrap().is_empty());
        assert!(manual.load(Ordering::SeqCst), "the press waits for the next second");
        confirms.set(true);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 1, &manual), "manual");
        // Our windows can't be hidden twice in a row: the press is given up and the pill says so, never left waiting.
        let mut sampler = Sampler::new(&system).with_shield(Box::new(|hide| !hide));
        manual.store(true, Ordering::SeqCst);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 2, &manual), "held");
        assert!(manual.load(Ordering::SeqCst), "tried again at the next second");
        let second = sampler.tick_asked(facts(), &wanted, 3_000, &AtomicBool::new(false), &manual);
        assert!(!manual.load(Ordering::SeqCst), "given up after {PRESS_TRIES} tries");
        assert!(crate::screens::press_missed(true, false, &second));
        assert_eq!(system.opened.lock().unwrap().len(), 1, "no screen opened with our windows in it");
    }

    #[test]
    fn pauses_and_a_missing_permission_hold_without_asking_the_system() {
        let system = FakeSystem { denied: true, ..system() };
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        assert!(matches!(sampler.tick(facts(), &wanted, 0, &words), Sample::Held(HoldReason::Permission)), "macOS Screen Recording not allowed");
        let system = self::system();
        let mut sampler = Sampler::new(&system);
        assert!(matches!(sampler.tick(Facts { user_paused: true, ..facts() }, &wanted, 0, &words), Sample::Held(HoldReason::You)));
        assert!(matches!(sampler.tick(Facts { recording_paused: true, ..facts() }, &wanted, 1_000, &words), Sample::Held(HoldReason::RecordingPaused)));
        assert!(system.opened.lock().unwrap().is_empty());
    }

    #[test]
    fn automatic_screens_stop_at_200_a_meeting_then_the_capture_closes_and_a_press_opens_it() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        let mut kept = 0;
        let mut s = 0u64;
        // A new slide every 6 seconds for 25 minutes: 250 slides, 200 kept.
        while s < 1_500 {
            *system.paint.lock().unwrap() = (s / 6 % 3) as u8;
            if let Sample::Keep { .. } = sampler.tick(facts(), &wanted, s * 1_000, &words) {
                kept += 1;
            }
            s += 1;
        }
        assert_eq!(kept, crate::screens::detect::MEETING_CAP);
        // Nothing automatic can be kept any more: the capture closes (no frames taken, no border, our windows back).
        assert!(matches!(sampler.tick(facts(), &wanted, s * 1_000, &words), Sample::Watching));
        assert!(!sampler.open(), "closed while nothing automatic can be kept");
        let opened = system.opened.lock().unwrap().len();
        assert_eq!(ask(&mut sampler, facts(), &wanted, s + 1, &AtomicBool::new(true)), "manual", "the person's press opens it and keeps one");
        assert_eq!(system.opened.lock().unwrap().len(), opened + 1);
        assert!(matches!(sampler.tick(facts(), &wanted, (s + 2) * 1_000, &words), Sample::Watching));
        assert!(!sampler.open(), "and closed again after it");
    }

    #[test]
    fn with_automatic_capture_off_only_a_press_keeps_a_screen() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        sampler.set_automatic(false);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        assert_eq!(run(&mut sampler, facts(), &wanted, 0..6, &AtomicBool::new(false)), ["watch"; 6]);
        assert!(system.opened.lock().unwrap().is_empty(), "no capture is open while only a press can keep a screen");
        assert_eq!(ask(&mut sampler, facts(), &wanted, 6, &AtomicBool::new(true)), "manual");
        assert_eq!(*system.opened.lock().unwrap(), vec![Target::Window(7)], "opened for the press");
        assert_eq!(run(&mut sampler, facts(), &wanted, 7..8, &AtomicBool::new(false)), ["watch"]);
        assert!(!sampler.open(), "closed after it");
        // Turned on again: the capture opens and watches.
        sampler.set_automatic(true);
        run(&mut sampler, facts(), &wanted, 8..9, &AtomicBool::new(false));
        assert!(sampler.open());
    }

    #[test]
    fn a_press_that_opens_the_capture_waits_for_its_first_frame() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        sampler.set_automatic(false);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        // The capture opened for the press has no frame for its first two looks: the press still keeps this screen now.
        *system.late.lock().unwrap() = 2;
        let manual = AtomicBool::new(true);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 0, &manual), "manual");
        assert!(!manual.load(Ordering::SeqCst), "kept, not left waiting");
        // A first frame later than the wait: the press is not given up, it waits for the next second's look.
        run(&mut sampler, facts(), &wanted, 1..2, &AtomicBool::new(false));
        assert!(!sampler.open(), "closed again while only a press keeps a screen");
        *system.late.lock().unwrap() = 1_000;
        manual.store(true, Ordering::SeqCst);
        assert_eq!(ask(&mut sampler, facts(), &wanted, 2, &manual), "watch");
        assert!(manual.load(Ordering::SeqCst), "still waiting");
    }

    #[test]
    fn a_kept_screen_is_taken_again_at_full_size() {
        let system = system();
        let mut sampler = Sampler::new(&system);
        let meeting = zoom();
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meeting), excluded: &[], site_rules: &[] };
        let words = AtomicBool::new(false);
        let mut sizes = Vec::new();
        for s in 0..3 {
            if let Sample::Keep { frame, .. } = sampler.tick(facts(), &wanted, s * 1_000, &words) {
                sizes.push((frame.width, frame.height));
            }
        }
        assert_eq!(sizes, vec![(FULL.0, FULL.1)], "sampled small, kept at the window's full size");
    }
}
