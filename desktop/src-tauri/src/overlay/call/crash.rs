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
/// A page that has not drawn this long after it was loaded counts as failed too. A first web view start on a busy Intel
/// Mac took 17 s (`overlay::SMOKE_INTEL_SHOW_FALLBACK`), so a slow start is never taken for a dead page.
pub const LOAD_WITHIN: Duration = Duration::from_secs(20);
/// This many failures within [`COUNTED_FOR`] and the page is given up.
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
    /// It failed too often: only the small bar from now on, until the person opens the window again.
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

/// Whether the small bar goes, to be built anew (pure): its own page is gone. Of a browser process that ended the window
/// is told too, and both go then; only where the bar stands alone does it go by its own word.
pub fn bar_goes(fault: Option<Fault>, alone: bool) -> bool {
    match fault {
        Some(Fault::PageGone) => true,
        Some(Fault::AllGone) => alone,
        Some(Fault::Hangs) | None => false,
    }
}

/// From when on the small bar is built again after its page was gone at `now`, `last` the time before (pure): at once,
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
}

impl Watch {
    /// A page that starts to load now, with no failure behind it.
    pub fn new(now: Instant) -> Self {
        Self { page: Page::Loading(now), looked: now, failures: VecDeque::new() }
    }

    /// Its window is built anew: the page starts to load now, and what failed before still counts.
    pub fn built_again(&mut self, now: Instant) {
        (self.page, self.looked) = (Page::Loading(now), now);
    }

    /// The page has drawn (`window_ready`).
    pub fn drawn(&mut self) {
        if self.page != Page::Unwatched {
            self.page = Page::Drawn(None);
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
        let slept = now.saturating_duration_since(self.looked) >= HELD_UP;
        self.looked = now;
        match self.page {
            Page::Unwatched => Step::Wait,
            Page::Loading(since) if slept => {
                // The computer slept or this task was held up: that time is not the page's.
                self.page = Page::Loading(since.max(now.checked_sub(HELD_UP).unwrap_or(now)));
                Step::Wait
            }
            Page::Loading(since) if now.saturating_duration_since(since) >= LOAD_WITHIN => self.failed(now),
            Page::Loading(_) => Step::Wait,
            Page::Drawn(_) if !seen => {
                self.page = Page::Drawn(None);
                Step::Wait
            }
            Page::Drawn(Some(asked)) if !slept && now.saturating_duration_since(asked) >= HUNG_AFTER => self.failed(now),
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
            (Fault::AllGone, _) => match self.died(now, false) {
                Step::Load => Step::Build,
                step => step,
            },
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
        self.page = Page::Loading(now);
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
    fn a_small_bar_without_a_page_is_built_anew_and_not_over_and_over() {
        // Alone it hears of the browser process itself; beside the window that one tells, and its word counts once.
        assert_eq!([true, false].map(|alone| bar_goes(Some(Fault::AllGone), alone)), [true, false]);
        assert_eq!([true, false].map(|alone| bar_goes(Some(Fault::PageGone), alone)), [true, true], "its own page: nobody else tells of it");
        for fault in [Some(Fault::Hangs), None] {
            assert_eq!([true, false].map(|alone| bar_goes(fault, alone)), [false, false], "{fault:?}");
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
        let (step, after) = look(&mut watch, t + ms(17_250), ms(10_000), true, false).unwrap();
        assert_eq!((step, ms(17_250) + after), (Step::Load, LOAD_WITHIN));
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
