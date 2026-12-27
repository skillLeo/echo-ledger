//! Carries out what the rules of "Read only" say ([`super::ReadOnly`]), one event after the other. The app gives the hands
//! ([`Hands`]): the server, the captions, the devices, the window. Nothing of Tauri here, so the tests go through whole calls
//! with pretend ones.
//!
//! For each event: the rules change, then whether something may record by itself is kept on the disk ([`super::left`]), and
//! only then come the steps. So also after a crash between two of them, nothing records the rest of a call that is read only.

use std::sync::{Mutex, MutexGuard};

use super::{ReadOnly, State, Step, Why};

/// What the app does for the rules. Each of these returns at once: what takes time goes on by itself, and its answer comes
/// as an event of its own ([`Runner::act`]), never from within the call.
pub trait Hands {
    /// [`super::left::keep_quiet`]; false when it could not be kept.
    fn keep_quiet(&self, on: bool) -> bool;
    fn step(&self, step: Step);
    /// Where it stands now, and in which start, for the window.
    fn shows(&self, state: State, run: u64);
}

struct Now {
    rules: ReadOnly,
    /// What stands on the disk of [`ReadOnly::quiet`].
    kept: bool,
}

pub struct Runner<H> {
    hands: H,
    now: Mutex<Now>,
}

impl<H: Hands> Runner<H> {
    /// At the start of the app; `quiet`: what the last run left ([`super::left::was_quiet`]).
    pub fn new(hands: H, quiet: bool) -> Self {
        Self { hands, now: Mutex::new(Now { rules: ReadOnly::started(quiet), kept: quiet }) }
    }

    pub fn hands(&self) -> &H {
        &self.hands
    }

    /// Its name is its own: the check of the main thread's locks goes by names.
    fn held_now(&self) -> MutexGuard<'_, Now> {
        self.now.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// Something to look up that changes nothing: `runner.look(|r| r.wants_sound(run))`.
    pub fn look<T>(&self, at: impl FnOnce(&ReadOnly) -> T) -> T {
        at(&self.held_now().rules)
    }

    /// An event that only gives steps: `runner.does(|r| r.yes(run))`.
    pub fn does(&self, event: impl FnOnce(&mut ReadOnly) -> Vec<Step>) {
        self.act(|rules| ((), event(rules)));
    }

    /// An event, with an answer for the one who asked. The steps are carried out before the next event is looked at, so two
    /// that come together never mix theirs.
    pub fn act<T>(&self, event: impl FnOnce(&mut ReadOnly) -> (T, Vec<Step>)) -> T {
        let mut now = self.held_now();
        let before = now.rules.state();
        let (answer, mut steps) = event(&mut now.rules);
        let quiet = now.rules.quiet();
        if quiet != now.kept {
            if self.hands.keep_quiet(quiet) {
                now.kept = quiet;
            } else if quiet {
                // After a crash the rest of this call would be recorded by itself: so it does not begin. Nobody was asked yet,
                // and the call may be recorded as any other. (Not taken away: it stays quiet, and the next event tries again.)
                now.rules = ReadOnly { run: now.rules.run, ..ReadOnly::default() };
                steps = vec![Step::Say(Why::Refused)];
            }
        }
        for step in steps {
            self.hands.step(step);
        }
        let state = now.rules.state();
        if state != before {
            self.hands.shows(state, now.rules.run());
        }
        answer
    }
}

#[cfg(test)]
mod tests {
    use super::super::{Opening, Record, Running, left};
    use super::*;
    use crate::start_log::StartedBy;
    use std::path::PathBuf;
    use std::sync::atomic::{AtomicBool, Ordering};

    /// Writes down what it is told, and keeps the one yes or no on a real disk.
    struct Pretend {
        dir: PathBuf,
        disk_full: AtomicBool,
        did: Mutex<Vec<String>>,
    }

    impl Hands for Pretend {
        fn keep_quiet(&self, on: bool) -> bool {
            let kept = !self.disk_full.load(Ordering::SeqCst) && left::keep_quiet(&self.dir, on).is_ok();
            self.did.lock().unwrap().push(format!("quiet {on}{}", if kept { "" } else { ": failed" }));
            kept
        }
        fn step(&self, step: Step) {
            self.did.lock().unwrap().push(format!("{step:?}"));
        }
        fn shows(&self, state: State, _: u64) {
            self.did.lock().unwrap().push(format!("shows {state:?}"));
        }
    }

    type It = Runner<Pretend>;

    fn app(dir: &tempfile::TempDir) -> It {
        Runner::new(Pretend { dir: dir.path().into(), disk_full: AtomicBool::new(false), did: Mutex::default() }, left::was_quiet(dir.path()))
    }

    /// What was done since the last look, in its order.
    fn did(it: &It) -> Vec<String> {
        std::mem::take(&mut it.hands.did.lock().unwrap())
    }

    fn devices_opened(it: &It) -> usize {
        it.hands.did.lock().unwrap().iter().filter(|s| s.starts_with("OpenSound")).count()
    }

    fn reading(it: &It) {
        it.does(|r| r.choose(Running::default()));
        it.does(|r| r.yes(r.run()));
        it.does(|r| r.call_opened(r.run(), "c1".into(), true));
        it.does(|r| r.captions_open(r.run()));
        it.does(|r| r.sound_open(r.run()));
        assert_eq!(it.look(ReadOnly::state), State::Reading);
    }

    #[test]
    fn it_is_on_the_disk_that_nothing_records_by_itself_before_anybody_is_asked() {
        let dir = tempfile::tempdir().unwrap();
        let it = app(&dir);
        it.does(|r| r.choose(Running::default()));
        assert_eq!(did(&it), ["quiet true", "AskForYes { run: 1 }", "shows WaitingForYes"]);
        it.does(|r| r.yes(1));
        assert_eq!(did(&it), ["OpenCall { run: 1 }", "shows Opening(Call)"], "kept once");
    }

    #[test]
    fn after_a_crash_in_the_middle_nothing_records_the_rest_of_the_call_by_itself() {
        let dir = tempfile::tempdir().unwrap();
        reading(&app(&dir));
        // The app is gone without a word, and starts again.
        let it = app(&dir);
        assert_eq!(it.act(|r| (r.record(StartedBy::Backup), Vec::new())), Record::StayQuiet);
        assert!(did(&it).is_empty(), "and nobody hears of it");
        // The call is over: the next one is recorded as always, and a start after that knows nothing of it.
        it.does(|r| r.calls_seen(&[], 0));
        it.does(|r| r.calls_seen(&[], super::super::OVER_AFTER_MS));
        assert_eq!(did(&it), ["quiet false"]);
        assert_eq!(app(&dir).act(|r| (r.record(StartedBy::Auto), Vec::new())), Record::Go);
    }

    #[test]
    fn it_does_not_begin_when_that_cannot_be_kept_and_the_call_can_be_recorded() {
        let dir = tempfile::tempdir().unwrap();
        let it = app(&dir);
        it.hands.disk_full.store(true, Ordering::SeqCst);
        it.does(|r| r.choose(Running::default()));
        assert_eq!(did(&it), ["quiet true: failed", "Say(Refused)"], "nobody was asked for a yes");
        assert_eq!(it.act(|r| (r.record(StartedBy::Auto), Vec::new())), Record::Go);
        // The next try is a start of its own.
        it.hands.disk_full.store(false, Ordering::SeqCst);
        it.does(|r| r.choose(Running::default()));
        assert_eq!(did(&it), ["quiet true", "AskForYes { run: 2 }", "shows WaitingForYes"]);
    }

    #[test]
    fn when_it_cannot_be_taken_away_it_stays_quiet_and_is_tried_again() {
        let dir = tempfile::tempdir().unwrap();
        let it = app(&dir);
        reading(&it);
        it.does(ReadOnly::end);
        it.hands.disk_full.store(true, Ordering::SeqCst);
        did(&it);
        it.act(|r| (r.record(StartedBy::Press), Vec::new()));
        assert_eq!(did(&it), ["quiet false: failed"]);
        it.hands.disk_full.store(false, Ordering::SeqCst);
        it.does(|_| Vec::new());
        assert_eq!(did(&it), ["quiet false"]);
        assert!(!left::was_quiet(dir.path()));
    }

    #[test]
    fn no_way_to_the_sound_but_through_all_the_others() {
        // No yes, a refused call, a server that would keep it, refused captions: the devices were never opened.
        type Way = (&'static str, fn(&It));
        let ways: [Way; 5] = [
            ("somebody said no", |it| it.does(ReadOnly::end)),
            ("the server refused", |it| {
                it.does(|r| r.yes(1));
                it.does(|r| r.call_refused(1, Why::NoConnection));
            }),
            ("an older server", |it| {
                it.does(|r| r.yes(1));
                it.does(|r| r.call_opened(1, "c1".into(), false));
            }),
            ("no captions", |it| {
                it.does(|r| r.yes(1));
                it.does(|r| r.call_opened(1, "c1".into(), true));
                it.does(|r| r.captions_refused(1));
            }),
            ("answers nobody waits for", |it| {
                it.does(|r| r.captions_open(1));
                it.does(|r| r.call_opened(1, "c9".into(), true));
                it.does(ReadOnly::end);
                it.does(|r| r.yes(1));
            }),
        ];
        for (name, way) in ways {
            let dir = tempfile::tempdir().unwrap();
            let it = app(&dir);
            it.does(|r| r.choose(Running::default()));
            way(&it);
            assert_eq!(devices_opened(&it), 0, "{name}");
            assert_eq!(it.look(ReadOnly::state), State::Off, "{name}");
        }
    }

    #[test]
    fn a_device_that_opens_after_the_end_closes_again() {
        let dir = tempfile::tempdir().unwrap();
        let it = app(&dir);
        it.does(|r| r.choose(Running::default()));
        it.does(|r| r.yes(1));
        it.does(|r| r.call_opened(1, "c1".into(), true));
        it.does(|r| r.captions_open(1));
        assert!(it.look(|r| r.wants_sound(1)));
        assert_eq!(it.look(ReadOnly::state), State::Opening(Opening::Sound));
        it.does(ReadOnly::end);
        did(&it);
        assert!(!it.look(|r| r.wants_sound(1)), "looked at right before the devices open");
        it.does(|r| r.sound_open(1));
        assert_eq!(did(&it), ["CloseSound { run: 1 }"]);
    }

    #[test]
    fn two_events_at_once_never_mix_their_steps() {
        for _ in 0..200 {
            let dir = tempfile::tempdir().unwrap();
            let it = app(&dir);
            reading(&it);
            did(&it);
            std::thread::scope(|s| {
                s.spawn(|| it.does(ReadOnly::pause));
                s.spawn(|| it.does(ReadOnly::end));
            });
            let end = ["CloseCaptions { run: 1 }", "ForgetWords", "EndCall { call: \"c1\" }", "shows Off"];
            let done = did(&it);
            let first = done.len() - end.len();
            assert_eq!(done[first..], end, "{done:?}");
            assert!(done[..first] == ["CloseSound { run: 1 }"] || done[..first] == ["CloseSound { run: 1 }", "HoldCaptions { run: 1 }", "shows Paused"], "{done:?}");
        }
    }
}
