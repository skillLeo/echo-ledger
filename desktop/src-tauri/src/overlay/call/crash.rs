//! The call window's page is watched while it is on the screen: a page that died or hangs is loaded again, and one that
//! keeps failing is given up, so the small bar stays instead of a window that flickers. Nothing here touches the
//! recording: it runs in the core, whatever the page does.
//!
//! The page is asked and has to answer; it never reports by a timer of its own. A web view slows the timers of a page
//! whose window is covered by another one, so a page that only ticked would look dead behind the meeting's window.
//!
//! Pure: the times come in, what to do comes out (`overlay::call` does it).

use std::collections::VecDeque;
use std::time::{Duration, Instant};

/// How often the page is asked.
pub const ASK_EVERY: Duration = Duration::from_millis(250);
/// A page that has not answered for this long hangs. Long, because a computer busy with the call may hold a healthy page
/// back for a second or two, and loading it again would lose a sentence; a page whose process died is found without this.
pub const HUNG_AFTER: Duration = Duration::from_secs(4);
/// Nobody looked for this long: the computer slept or this task was held up, and that time is not the page's.
pub const HELD_UP: Duration = Duration::from_secs(1);
/// A page that has not drawn this long after it was loaded is loaded once more. A first web view start on a busy Intel Mac
/// took 17 s (`overlay::SMOKE_INTEL_SHOW_FALLBACK`), and a page on a Windows Server with every processor busy more than 30 s:
/// loading it again throws away what is nearly there, so a slow start is never taken for a dead page.
pub const LOAD_WITHIN: Duration = Duration::from_secs(45);
/// The second time has only this long, and then the small bar stays: nobody looks at nothing for more than a minute.
pub const LOAD_AGAIN_WITHIN: Duration = Duration::from_secs(15);
/// The most that one look adds to that minute. A busy computer looks seconds too late, and those the person waited too; one that
/// slept for an hour did not let anybody wait.
const LOOK_ADDS: Duration = Duration::from_secs(10);
/// This many failures within [`COUNTED_FOR`] and the page is given up. Only the time with a page counts.
pub const FAILURES: usize = 3;
pub const COUNTED_FOR: Duration = Duration::from_secs(60);

/// What to do now.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Step {
    /// Nothing.
    Wait,
    /// Ask the page whether it is alive.
    Ask,
    /// Load the page again.
    Load,
    /// Nothing is left that could load it: both windows are built anew.
    Build,
    /// It failed too often, or never drew: only the small bar from now on, until the person opens the window again.
    GiveUp,
}

/// What WebView2 says of its processes that concerns the window (Windows), the graver one later.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord)]
pub enum Fault {
    /// The page answers nothing. Said again every few seconds for as long as it does.
    Hangs,
    /// The process that draws the page is gone.
    PageGone,
    /// The browser process is gone, and with it every page: no page of it can be loaded again.
    AllGone,
}

/// The fault in a `COREWEBVIEW2_PROCESS_FAILED_KIND` (pure). None for the processes that WebView2 starts again by itself
/// (the graphics process, which fails most of all, helpers, a frame's), and for a kind not known yet.
pub fn fault(kind: i32) -> Option<Fault> {
    match kind {
        0 => Some(Fault::AllGone),
        1 => Some(Fault::PageGone),
        2 => Some(Fault::Hangs),
        _ => None,
    }
}

/// What the small bar does (pure): its own page is gone, and it loads it again. Of a browser process that ended the window
/// is told too, and both are built anew then; only where the bar stands alone does it go by its own word.
pub fn bar_step(fault: Option<Fault>, alone: bool) -> Step {
    match fault {
        Some(Fault::PageGone) => Step::Load,
        Some(Fault::AllGone) if alone => Step::Build,
        Some(Fault::AllGone | Fault::Hangs) | None => Step::Wait,
    }
}

/// From when on the small bar has its page again after it was gone at `now`, `last` the time before (pure): at once,
/// but once in [`COUNTED_FOR`] at most, so a page that keeps failing costs the computer nothing during a call.
pub fn bar_again(last: Option<Instant>, now: Instant) -> Instant {
    match last {
        Some(last) if now.saturating_duration_since(last) < COUNTED_FOR => now + COUNTED_FOR,
        _ => now,
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum Page {
    /// Loading since then; not asked yet.
    Loading(Instant),
    /// Drawn. With the time of the oldest question it has not answered.
    Drawn(Option<Instant>),
    /// Given up, or its window is gone: not watched.
    Unwatched,
}

#[derive(Clone, Debug)]
pub struct Watch {
    page: Page,
    /// The last look at it ([`Watch::tick`]).
    looked: Instant,
    failures: VecDeque<Instant>,
    /// It was too slow once already, and this is its second load.
    again: bool,
    /// We noticed that the page is lost, and the system has not said so yet. Its word is late when the computer is busy.
    untold: bool,
    /// For how long there has been no page, however often it was loaded or died since.
    nothing: Duration,
}

impl Watch {
    /// A page that starts to load now, with no failure behind it.
    pub fn new(now: Instant) -> Self {
        Self { page: Page::Loading(now), looked: now, failures: VecDeque::new(), again: false, untold: false, nothing: Duration::ZERO }
    }

    /// Its window is built anew: the page starts to load now, and what failed before still counts.
    pub fn built_again(&mut self, now: Instant) {
        if self.page == Page::Unwatched {
            self.nothing = Duration::ZERO;
        }
        (self.page, self.looked) = (Page::Loading(now), now);
        (self.again, self.untold) = (false, false);
    }

    /// The page has drawn (`window_ready`).
    pub fn drawn(&mut self) {
        if self.page != Page::Unwatched {
            self.page = Page::Drawn(None);
            (self.again, self.untold, self.nothing) = (false, false, Duration::ZERO);
        }
    }

    /// The page answered.
    pub fn answered(&mut self) {
        if let Page::Drawn(asked) = &mut self.page {
            *asked = None;
        }
    }

    /// The window is gone, or the app ends.
    pub fn stop(&mut self) {
        self.page = Page::Unwatched;
    }

    /// The look every [`ASK_EVERY`]. `seen`: the window is on the screen; a hidden page is not asked, because the system
    /// may hold it back for as long as nobody sees it.
    pub fn tick(&mut self, now: Instant, seen: bool) -> Step {
        let since_look = now.saturating_duration_since(self.looked);
        let slept = since_look >= HELD_UP;
        self.looked = now;
        if matches!(self.page, Page::Loading(_)) {
            let without = since_look.min(LOOK_ADDS);
            self.nothing += without;
            // The time without a page is no part of the minute in which it may fail three times.
            self.failures.iter_mut().for_each(|at| *at = (*at + without).min(now));
            if self.nothing >= LOAD_WITHIN + LOAD_AGAIN_WITHIN {
                self.page = Page::Unwatched;
                return Step::GiveUp;
            }
        }
        match self.page {
            Page::Unwatched => Step::Wait,
            Page::Loading(since) if slept => {
                // The computer slept or this task was held up: that time is not the page's.
                self.page = Page::Loading(since.max(now.checked_sub(HELD_UP).unwrap_or(now)));
                Step::Wait
            }
            Page::Loading(since) if self.again && now.saturating_duration_since(since) >= LOAD_AGAIN_WITHIN => {
                self.page = Page::Unwatched;
                Step::GiveUp
            }
            Page::Loading(since) if !self.again && now.saturating_duration_since(since) >= LOAD_WITHIN => {
                (self.page, self.again) = (Page::Loading(now), true);
                Step::Load
            }
            Page::Loading(_) => Step::Wait,
            Page::Drawn(_) if !seen => {
                self.page = Page::Drawn(None);
                Step::Wait
            }
            Page::Drawn(Some(asked)) if !slept && now.saturating_duration_since(asked) >= HUNG_AFTER => {
                let step = self.failed(now);
                self.untold = step == Step::Load;
                step
            }
            Page::Drawn(asked) => {
                self.page = Page::Drawn(Some(asked.filter(|_| !slept).unwrap_or(now)));
                Step::Ask
            }
        }
    }

    /// The page's process died. `loading`: the system is loading the page again by itself (a Mac).
    pub fn died(&mut self, now: Instant, loading: bool) -> Step {
        match (self.page, self.failed_if_watched(now)) {
            (Page::Unwatched, _) => Step::Wait,
            (_, Step::Load) if loading => Step::Wait,
            (_, step) => step,
        }
    }

    /// WebView2 reports a fault. One long hang counts once: the page it is said of again is loading already.
    pub fn told(&mut self, now: Instant, fault: Fault) -> Step {
        match (fault, self.page) {
            (Fault::Hangs, Page::Loading(_)) => Step::Wait,
            // The death that we noticed ourselves. What was loaded since then went with the old process.
            (Fault::PageGone, Page::Loading(_)) if self.untold => {
                (self.page, self.again, self.untold) = (Page::Loading(now), false, false);
                Step::Load
            }
            (Fault::AllGone, _) => match self.died(now, false) {
                Step::Load => Step::Build,
                step => step,
            },
            // A page that hangs may be ended by the system a moment later: its word of that is about the same page.
            (Fault::Hangs, _) => {
                let step = self.died(now, false);
                self.untold = step == Step::Load;
                step
            }
            _ => self.died(now, false),
        }
    }

    fn failed_if_watched(&mut self, now: Instant) -> Step {
        if self.page == Page::Unwatched { Step::Wait } else { self.failed(now) }
    }

    fn failed(&mut self, now: Instant) -> Step {
        self.failures.retain(|at| now.saturating_duration_since(*at) < COUNTED_FOR);
        self.failures.push_back(now);
        if self.failures.len() >= FAILURES {
            self.page = Page::Unwatched;
            return Step::GiveUp;
        }
        (self.page, self.again, self.untold) = (Page::Loading(now), false, false);
        Step::Load
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ms(n: u64) -> Duration {
        Duration::from_millis(n)
    }

    #[test]
    fn a_small_bar_without_a_page_loads_it_again_and_not_over_and_over() {
        // Alone it hears of the browser process itself; beside the window that one tells, and its word counts once.
        assert_eq!([true, false].map(|alone| bar_step(Some(Fault::AllGone), alone)), [Step::Build, Step::Wait]);
        // Its own page: nobody else tells of it. The bar stays and loads it again: to build one holds the whole app until
        // WebView2 answers, and on a computer that was busy it never did (27 December 2026).
        assert_eq!([true, false].map(|alone| bar_step(Some(Fault::PageGone), alone)), [Step::Load, Step::Load]);
        for fault in [Some(Fault::Hangs), None] {
            assert_eq!([true, false].map(|alone| bar_step(fault, alone)), [Step::Wait, Step::Wait], "{fault:?}");
        }
        let t = Instant::now();
        assert_eq!(bar_again(None, t), t, "at once");
        assert_eq!(bar_again(Some(t), t + ms(400)), t + ms(400) + COUNTED_FOR, "again at once: it waits");
        assert_eq!(bar_again(Some(t), t + COUNTED_FOR), t + COUNTED_FOR, "a minute later: at once");
    }

    /// Looks at the page from `from` on for `long`, every [`ASK_EVERY`]; the first step that is not a wait or a question,
    /// and when.
    fn look(watch: &mut Watch, from: Instant, long: Duration, seen: bool, answers: bool) -> Option<(Step, Duration)> {
        let mut after = Duration::ZERO;
        while after <= long {
            match watch.tick(from + after, seen) {
                Step::Wait => {}
                Step::Ask if answers => watch.answered(),
                Step::Ask => {}
                step => return Some((step, after)),
            }
            after += ASK_EVERY;
        }
        None
    }

    #[test]
    fn a_page_that_answers_is_left_alone_for_a_whole_call() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(look(&mut watch, t, Duration::from_secs(3 * 3600), true, true), None);
    }

    #[test]
    fn a_page_that_hangs_is_loaded_again_and_one_that_is_only_slow_is_not() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(look(&mut watch, t, ms(10_000), true, false), Some((Step::Load, HUNG_AFTER)));
        // Loading: not asked, not counted again.
        assert_eq!(watch.tick(t + HUNG_AFTER + ASK_EVERY, true), Step::Wait);
        // A busy computer: every answer comes only after three seconds, for five minutes.
        let mut slow = Watch::new(t);
        slow.drawn();
        for look in 0..1_200u32 {
            assert!(matches!(slow.tick(t + ASK_EVERY * look, true), Step::Ask), "look {look}");
            if look % 12 == 11 {
                slow.answered();
            }
        }
    }

    #[test]
    fn only_what_takes_the_page_away_counts_and_a_long_hang_counts_once() {
        // Microsoft's numbers: the browser, the page, the page hangs, a frame's, a helper's, the sandbox's, the graphics
        // process, two for plug-ins, and one not known; then what a later version may add.
        assert_eq!([0, 1, 2].map(fault), [Some(Fault::AllGone), Some(Fault::PageGone), Some(Fault::Hangs)]);
        assert!((3..=40).chain([-1, i32::MAX]).all(|kind| fault(kind).is_none()), "the graphics process starts again by itself");
        assert!(Fault::Hangs < Fault::PageGone && Fault::PageGone < Fault::AllGone, "the graver one wins");
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(watch.told(t, Fault::Hangs), Step::Load);
        for again in 1..=5 {
            assert_eq!(watch.told(t + Duration::from_secs(again * 3), Fault::Hangs), Step::Wait, "the same hang, said again");
        }
        watch.drawn();
        assert_eq!(watch.told(t + Duration::from_secs(20), Fault::PageGone), Step::Load, "only the second failure");
        // A page that dies while it loads counts.
        assert_eq!(watch.told(t + Duration::from_secs(21), Fault::PageGone), Step::GiveUp);
        assert_eq!(watch.told(t + Duration::from_secs(22), Fault::AllGone), Step::Wait, "given up: not watched");
    }

    #[test]
    fn without_the_browser_process_both_windows_are_built_anew_and_that_counts_too() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        for (at, wanted) in [(0, Step::Build), (10, Step::Build), (20, Step::GiveUp)] {
            assert_eq!(watch.told(t + Duration::from_secs(at), Fault::AllGone), wanted, "at {at} s");
            watch.built_again(t + Duration::from_secs(at + 1));
            watch.drawn();
        }
        // Built anew it has its whole time to load.
        let mut watch = Watch::new(t);
        watch.built_again(t + Duration::from_secs(60));
        assert_eq!(look(&mut watch, t + Duration::from_secs(60), LOAD_WITHIN - ASK_EVERY, true, false), None);
    }

    #[test]
    fn a_page_nobody_sees_is_not_asked_and_never_counts_as_hung() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        // Asked, then hidden before it answered.
        assert_eq!(watch.tick(t, true), Step::Ask);
        assert_eq!(look(&mut watch, t + ms(250), Duration::from_secs(600), false, false), None);
        // Shown again: it gets its whole time from now on.
        let back = t + Duration::from_secs(601);
        assert_eq!(look(&mut watch, back, ms(10_000), true, false), Some((Step::Load, HUNG_AFTER)));
    }

    #[test]
    fn the_computer_asleep_or_held_up_is_not_the_page_s_failure() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(watch.tick(t, true), Step::Ask);
        // Nobody looked for an hour: asked anew, not failed.
        let woke = t + Duration::from_secs(3600);
        assert_eq!(watch.tick(woke, true), Step::Ask);
        watch.answered();
        assert_eq!(look(&mut watch, woke + ms(250), ms(5_000), true, true), None);
        // The same while it loads.
        let mut loading = Watch::new(t);
        assert_eq!(loading.tick(woke, true), Step::Wait);
        assert_eq!(loading.tick(woke + ms(250), true), Step::Wait);
    }

    #[test]
    fn a_slow_first_start_is_waited_for_and_one_that_never_draws_fails() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        assert_eq!(look(&mut watch, t, ms(17_000), true, false), None, "17 s was seen on a busy Intel Mac");
        let (step, after) = look(&mut watch, t + ms(17_250), LOAD_WITHIN, true, false).unwrap();
        assert_eq!((step, ms(17_250) + after), (Step::Load, LOAD_WITHIN));
    }

    #[test]
    fn one_death_counts_once_when_the_system_tells_of_it_only_after_we_noticed() {
        // Windows with every processor busy (27 December 2026): no answer for 4 s, and up to 16 s later the word that the process had
        // ended. The page loaded in between had gone with the old process.
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(look(&mut watch, t, ms(10_000), true, false), Some((Step::Load, HUNG_AFTER)));
        assert_eq!(watch.told(t + ms(20_000), Fault::PageGone), Step::Load, "loaded once more, and not counted");
        // From then on it has its whole time.
        assert_eq!(look(&mut watch, t + ms(20_250), ms(40_000), true, false), None);
        // The next one while it loads is a death of its own, and so is one of a page that had drawn.
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(look(&mut watch, t, ms(10_000), true, false), Some((Step::Load, HUNG_AFTER)));
        assert_eq!(watch.told(t + ms(12_000), Fault::PageGone), Step::Load);
        assert_eq!(watch.told(t + ms(13_000), Fault::PageGone), Step::Load, "the second");
        watch.drawn();
        assert_eq!(watch.told(t + ms(14_000), Fault::PageGone), Step::GiveUp, "the third");
    }

    #[test]
    fn a_page_that_is_only_slow_is_no_dead_one_and_nobody_waits_longer_than_a_minute_for_it() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(watch.told(t, Fault::PageGone), Step::Load);
        // More than 30 s were seen on a Server 2022 with every processor busy: loading it again would begin at nothing.
        assert_eq!(look(&mut watch, t + ASK_EVERY, ms(44_000), true, false), None);
        let (step, after) = look(&mut watch, t + ms(44_500), ms(10_000), true, false).unwrap();
        assert_eq!((step, ms(44_500) + after), (Step::Load, ms(45_000)), "then once more");
        let mut never = watch.clone();
        let (step, after) = look(&mut never, t + ms(45_250), ms(60_000), true, false).unwrap();
        assert_eq!((step, ms(45_250) + after), (Step::GiveUp, ms(60_000)), "the small bar, a minute after it was gone");
        // It drew in the end: only its one death counts.
        watch.drawn();
        assert_eq!(watch.told(t + ms(50_000), Fault::PageGone), Step::Load, "the second");
        watch.drawn();
        assert_eq!(watch.told(t + ms(55_000), Fault::PageGone), Step::GiveUp, "the third");
    }

    /// A page that is lost at `t` and never draws again: looked at every `every`, and its process ends every `dies` once more.
    /// When the small bar comes; None: not in ten minutes.
    fn bar_after(every: Duration, dies: Option<Duration>, first: Fault) -> Option<Duration> {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(watch.told(t, first), Step::Load);
        let (mut after, mut died) = (Duration::ZERO, Duration::ZERO);
        while after < Duration::from_secs(600) {
            after += every;
            if dies.is_some_and(|dies| after >= died + dies) {
                died = after;
                if watch.told(t + after, Fault::PageGone) == Step::GiveUp {
                    return Some(after);
                }
            }
            if watch.tick(t + after, true) == Step::GiveUp {
                return Some(after);
            }
        }
        None
    }

    #[test]
    fn whatever_happens_a_page_that_never_draws_leaves_the_small_bar_after_about_a_minute() {
        let secs = Duration::from_secs;
        assert_eq!(bar_after(ASK_EVERY, None, Fault::PageGone), Some(secs(60)));
        assert_eq!(bar_after(ms(1_500), None, Fault::PageGone), Some(secs(60)), "a computer so busy that every look is held up");
        assert_eq!(bar_after(ASK_EVERY, Some(secs(40)), Fault::PageGone), Some(secs(60)), "it dies again and again, too seldom for three in a minute");
        for every in [250, 900, 1_000, 1_500, 3_000, 7_000] {
            for dies in [None, Some(5), Some(16), Some(29), Some(31), Some(40), Some(44), Some(46), Some(59)] {
                for first in [Fault::PageGone, Fault::Hangs] {
                    let bar = bar_after(ms(every), dies.map(secs), first);
                    assert!(bar.is_some_and(|after| after <= secs(60) + ms(every)), "looked at every {every} ms, dies every {dies:?} s, first {first:?}: {bar:?}");
                }
            }
        }
        // Asleep for an hour while it loaded: that was not the page's time, and it has most of its minute left.
        let t = Instant::now();
        let mut watch = Watch::new(t);
        assert_eq!(watch.tick(t + secs(3_600), true), Step::Wait);
        assert_eq!(look(&mut watch, t + secs(3_600) + ASK_EVERY, secs(43), true, false), None);
        // A page that drew has its whole minute the next time.
        watch.drawn();
        assert_eq!(watch.told(t + secs(3_650), Fault::PageGone), Step::Load);
        assert_eq!(look(&mut watch, t + secs(3_650) + ASK_EVERY, secs(44), true, false), None);
    }

    #[test]
    fn a_page_that_comes_back_late_and_is_lost_at_once_is_given_up_after_the_third_time() {
        // It draws 40 s after each loss and is lost 4 s later: the minute is one with a page, or it would go on like this for the whole call.
        let (t, mut after, mut steps) = (Instant::now(), Duration::ZERO, Vec::new());
        let mut watch = Watch::new(t);
        watch.drawn();
        while steps.len() < 10 && steps.last() != Some(&Step::GiveUp) {
            assert_eq!(look(&mut watch, t + after, ms(4_000), true, true), None);
            after += ms(4_000);
            steps.push(watch.told(t + after, Fault::PageGone));
            assert_eq!(look(&mut watch, t + after + ASK_EVERY, ms(40_000), true, false), None);
            after += ms(40_500);
            watch.drawn();
        }
        assert_eq!(steps, [Step::Load, Step::Load, Step::GiveUp]);
    }

    #[test]
    fn a_death_while_it_loaded_is_forgotten_after_a_healthy_minute_too() {
        let secs = Duration::from_secs;
        for (second, healthy) in [(10, 62), (20, 70), (40, 80), (44, 90)] {
            let t = Instant::now();
            let mut watch = Watch::new(t);
            watch.drawn();
            assert_eq!(watch.told(t, Fault::PageGone), Step::Load);
            assert_eq!(look(&mut watch, t + ASK_EVERY, secs(second) - ASK_EVERY, true, false), None);
            assert_eq!(watch.told(t + secs(second), Fault::PageGone), Step::Load);
            assert_eq!(look(&mut watch, t + secs(second) + ASK_EVERY, secs(2), true, false), None);
            watch.drawn();
            let lost = secs(second + 3 + healthy);
            assert_eq!(look(&mut watch, t + secs(second + 3), secs(healthy), true, true), None);
            assert_eq!(watch.told(t + lost, Fault::PageGone), Step::Load, "after {healthy} s with a page");
            assert_eq!(look(&mut watch, t + lost + ASK_EVERY, secs(2), true, false), None);
            watch.drawn();
            assert_eq!(watch.told(t + lost + secs(7), Fault::PageGone), Step::Load, "the second in this minute, {second} s and {healthy} s before");
        }
    }

    #[test]
    fn a_window_that_was_given_up_and_is_built_anew_has_its_whole_minute() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        assert_eq!(look(&mut watch, t, Duration::from_secs(50), true, false).map(|(step, _)| step), Some(Step::Load));
        assert_eq!(look(&mut watch, t + LOAD_WITHIN + ASK_EVERY, Duration::from_secs(50), true, false).map(|(step, _)| step), Some(Step::GiveUp));
        let anew = t + Duration::from_secs(100);
        watch.built_again(anew);
        assert_eq!(look(&mut watch, anew, LOAD_WITHIN - ASK_EVERY, true, false), None);
    }

    #[test]
    fn a_page_that_windows_calls_hanging_and_then_gone_is_one_failure() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(watch.told(t, Fault::Hangs), Step::Load);
        assert_eq!(watch.told(t + ms(3_000), Fault::PageGone), Step::Load, "loaded once more, and not counted");
        watch.drawn();
        assert_eq!(watch.told(t + ms(10_000), Fault::PageGone), Step::Load, "the second");
        watch.drawn();
        assert_eq!(watch.told(t + ms(20_000), Fault::PageGone), Step::GiveUp, "the third");
    }

    #[test]
    fn the_third_failure_in_a_minute_gives_up_and_a_later_one_does_not() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        for (at, wanted) in [(0, Step::Load), (20, Step::Load), (59, Step::GiveUp)] {
            watch.drawn();
            assert_eq!(watch.died(t + Duration::from_secs(at), false), wanted, "at {at} s");
        }
        // Given up: nothing is asked or loaded any more, whatever comes in late.
        watch.drawn();
        watch.answered();
        assert_eq!(watch.died(t + Duration::from_secs(60), false), Step::Wait);
        assert_eq!(look(&mut watch, t + Duration::from_secs(60), ms(30_000), true, false), None);
        // Three spread over more than a minute: loaded again each time.
        let mut watch = Watch::new(t);
        for at in [0, 30, 60, 90, 120] {
            watch.drawn();
            assert_eq!(watch.died(t + Duration::from_secs(at), false), Step::Load, "at {at} s");
        }
    }

    #[test]
    fn a_page_the_system_loads_again_itself_is_counted_and_not_loaded_twice() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(watch.died(t, true), Step::Wait);
        watch.drawn();
        assert_eq!(watch.died(t + ms(500), true), Step::Wait);
        watch.drawn();
        assert_eq!(watch.died(t + ms(900), true), Step::GiveUp, "counted all the same");
    }

    #[test]
    fn hangs_and_deaths_count_together() {
        let t = Instant::now();
        let mut watch = Watch::new(t);
        watch.drawn();
        assert_eq!(watch.died(t, false), Step::Load);
        watch.drawn();
        let (step, after) = look(&mut watch, t + ms(500), ms(5_000), true, false).unwrap();
        assert_eq!(step, Step::Load);
        watch.drawn();
        assert_eq!(watch.died(t + ms(500) + after + ms(100), false), Step::GiveUp);
    }
}
