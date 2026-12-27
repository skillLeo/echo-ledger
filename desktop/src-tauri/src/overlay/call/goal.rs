//! "What do you want from this call?": the person's own words, for the page before the call and the one after it. They
//! stay on this computer and are sent nowhere: in the recording's own folder, gone with it, and in memory for as long as
//! the call window shows that call. A recording that keeps no folder keeps no words either.
//!
//! What is typed is never logged.

use std::path::{Component, Path};
use std::sync::{Mutex, MutexGuard};

/// The most letters kept; the page's own limit is the same.
pub const MOST: usize = 300;
/// The file in a recording's folder.
pub const FILE: &str = "call-goal.txt";

/// The words, and the recording they are for: none before a call starts.
#[derive(Debug, Default, PartialEq, Eq)]
pub struct Goal {
    text: String,
    call: Option<String>,
}

static GOAL: Mutex<Goal> = Mutex::new(Goal { text: String::new(), call: None });

pub fn goal_now() -> MutexGuard<'static, Goal> {
    GOAL.lock().unwrap_or_else(|p| p.into_inner())
}

/// Which call a page speaks of, by its recording.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Of<'a> {
    /// None: the page before a call.
    pub call: Option<&'a str>,
    /// The call that is recorded now. It can start while the page before it still writes.
    pub runs: Option<&'a str>,
}

impl<'a> Of<'a> {
    /// None: a call that is still to come.
    fn recording(self) -> Option<&'a str> {
        self.call.or(self.runs)
    }
}

impl Goal {
    /// The words for that call: none when the ones here are for another.
    pub fn text(&self, of: Of) -> &str {
        let waits_for_it = self.call.is_none() && of.recording() == of.runs;
        if waits_for_it || self.call.as_deref() == of.recording() { &self.text } else { "" }
    }

    /// Typed: before a call it waits for the start, in a call and after it, it goes into that recording's folder. `false`:
    /// that call is over and another one is here, so its words are not kept, and never in the other one's folder.
    pub fn set(&mut self, recordings: &Path, of: Of, text: &str) -> bool {
        if self.call.as_deref() != of.recording() {
            match of.recording() {
                // The page before a call is there again: the call before is over, and its words stay in its folder.
                None => *self = Self::default(),
                Some(call) if of.runs == Some(call) => self.starts(recordings, call),
                Some(_) => return false,
            }
        }
        self.text = text.trim().chars().take(MOST).collect::<String>().trim_end().to_owned();
        self.keep(recordings);
        true
    }

    /// The recording `call` starts: what was typed before it is for it, what was said for the call before is over.
    pub fn starts(&mut self, recordings: &Path, call: &str) {
        if self.call.as_deref().is_some_and(|before| before != call) {
            self.text.clear();
        }
        self.call = Some(call.to_owned());
        if !self.text.is_empty() {
            self.keep(recordings);
        }
    }

    /// The sign-in ends: the next account here never sees what was typed for a call to come, nor does a call of its own get
    /// it. The words of a call that has started stay in its recording's folder.
    pub fn forget(&mut self) {
        *self = Self::default();
    }

    /// The window was closed with no call running: the words of the call it showed go from memory. Words typed for a call
    /// that has not started stay for it.
    pub fn window_closed(&mut self) {
        if self.call.is_some() {
            *self = Self::default();
        }
    }

    fn keep(&self, recordings: &Path) {
        let Some(call) = &self.call else { return };
        // Only a name: never a path that leads out of the recordings.
        let mut parts = Path::new(call).components();
        let folder = recordings.join(call);
        if !matches!((parts.next(), parts.next()), (Some(Component::Normal(_)), None)) || !folder.is_dir() {
            return;
        }
        let file = folder.join(FILE);
        let done = if self.text.is_empty() { std::fs::remove_file(&file).or_else(|e| if e.kind() == std::io::ErrorKind::NotFound { Ok(()) } else { Err(e) }) } else { std::fs::write(&file, &self.text) };
        if let Err(e) = done {
            eprintln!("[echoledger] what the person wants from the call stays in memory only: {}", e.kind());
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The page before a call, while nothing is recorded.
    const NEXT: Of = Of { call: None, runs: None };

    /// The page of a call that is recorded now.
    fn runs(call: &str) -> Of<'_> {
        Of { call: Some(call), runs: Some(call) }
    }

    /// The page of a call whose recording has ended.
    fn after(call: &str) -> Of<'_> {
        Of { call: Some(call), runs: None }
    }

    fn folder(recordings: &Path, call: &str) -> std::path::PathBuf {
        let dir = recordings.join(call);
        std::fs::create_dir_all(&dir).unwrap();
        dir.join(FILE)
    }

    #[test]
    fn typed_before_the_start_it_moves_into_the_recording_s_folder_and_goes_with_it() {
        let data = tempfile::tempdir().unwrap();
        let mut goal = Goal::default();
        goal.set(data.path(), NEXT, "  A price for the website  ");
        assert_eq!(goal.text(NEXT), "A price for the website");
        assert_eq!(std::fs::read_dir(data.path()).unwrap().count(), 0, "no call yet: nothing on the disk");
        let file = folder(data.path(), "one");
        goal.starts(data.path(), "one");
        assert_eq!(std::fs::read_to_string(&file).unwrap(), "A price for the website");
        // Changed in the call, then emptied: the file goes too.
        goal.set(data.path(), runs("one"), "A price and a date");
        assert_eq!(std::fs::read_to_string(&file).unwrap(), "A price and a date");
        goal.set(data.path(), runs("one"), " \n ");
        assert!(goal.text(runs("one")).is_empty() && !file.exists());
        goal.set(data.path(), after("one"), "");
        assert!(!file.exists(), "emptied twice is no fault");
        // The folder is what holds it: deleted, nothing is left, and nothing makes it again.
        goal.set(data.path(), after("one"), "Once more");
        crate::recovery::delete_recording_folder(&data.path().join("one"));
        goal.set(data.path(), after("one"), "After it was deleted");
        assert!(!data.path().join("one").exists());
    }

    #[test]
    fn it_is_for_one_call_and_stays_on_the_page_after_it() {
        let data = tempfile::tempdir().unwrap();
        let (one, two) = (folder(data.path(), "one"), folder(data.path(), "two"));
        let mut goal = Goal::default();
        goal.starts(data.path(), "one");
        assert!(!one.exists(), "nothing typed, nothing kept");
        goal.set(data.path(), runs("one"), "For the first call");
        // The same start told again changes nothing.
        goal.starts(data.path(), "one");
        assert_eq!(goal.text(runs("one")), "For the first call");
        goal.starts(data.path(), "two");
        assert!(goal.text(runs("two")).is_empty() && !two.exists(), "the next call starts with none");
        assert_eq!(std::fs::read_to_string(&one).unwrap(), "For the first call");
        // Closed after the call, memory forgets it; words for a call to come wait for it.
        goal.set(data.path(), after("two"), "For the second");
        goal.window_closed();
        assert_eq!(goal, Goal::default());
        goal.set(data.path(), NEXT, "For the third");
        goal.window_closed();
        assert_eq!(goal.text(NEXT), "For the third");
    }

    #[test]
    fn with_the_sign_in_the_words_go_from_memory_and_a_call_keeps_its_own_in_its_folder() {
        let data = tempfile::tempdir().unwrap();
        let one = folder(data.path(), "one");
        let mut goal = Goal::default();
        goal.set(data.path(), NEXT, "For a call to come");
        goal.forget();
        assert_eq!(goal.text(NEXT), "", "the next account never sees it");
        goal.starts(data.path(), "one");
        assert!(goal.text(runs("one")).is_empty() && !one.exists(), "nor does its first call get it");
        goal.set(data.path(), runs("one"), "For the first call");
        goal.forget();
        assert_eq!(goal, Goal::default());
        assert_eq!(std::fs::read_to_string(&one).unwrap(), "For the first call", "it belongs to the recording");
    }

    #[test]
    fn a_recording_without_a_folder_keeps_it_in_memory_and_a_long_one_is_cut() {
        let data = tempfile::tempdir().unwrap();
        let mut goal = Goal::default();
        goal.starts(data.path(), "read-only");
        goal.set(data.path(), runs("read-only"), &"ق".repeat(MOST + 50));
        assert_eq!(goal.text(runs("read-only")).chars().count(), MOST);
        assert_eq!(std::fs::read_dir(data.path()).unwrap().count(), 0);
        // A name that leads somewhere else is no recording.
        let recordings = data.path().join("recordings");
        std::fs::create_dir_all(&recordings).unwrap();
        for call in ["..", "../recordings", "", "/tmp"] {
            let mut goal = Goal::default();
            goal.starts(&recordings, call);
            goal.set(&recordings, runs(call), "words");
            assert!(!data.path().join(FILE).exists() && !recordings.join(FILE).exists(), "{call:?}");
        }
    }

    #[test]
    fn typed_for_the_next_call_while_the_window_still_shows_the_last_one_it_waits_for_the_next() {
        let data = tempfile::tempdir().unwrap();
        let (one, two) = (folder(data.path(), "one"), folder(data.path(), "two"));
        let mut goal = Goal::default();
        goal.starts(data.path(), "one");
        assert!(goal.set(data.path(), runs("one"), "For the first call"));
        // The recording has ended, the window is still open, and its page is the one before a call again.
        assert_eq!(goal.text(NEXT), "", "the page before a call never shows the last call's");
        assert_eq!(goal.text(after("one")), "For the first call");
        assert!(goal.set(data.path(), NEXT, "For the second"));
        assert_eq!(std::fs::read_to_string(&one).unwrap(), "For the first call", "the last call keeps its own");
        assert_eq!((goal.text(NEXT), goal.text(after("one"))), ("For the second", ""));
        goal.starts(data.path(), "two");
        assert_eq!(goal.text(runs("two")), "For the second");
        assert_eq!(std::fs::read_to_string(&two).unwrap(), "For the second");
        // The page of the first call was slow: its words are for no other call.
        assert!(!goal.set(data.path(), Of { call: Some("one"), runs: Some("two") }, "Late, for the first"));
        assert_eq!((goal.text(runs("two")), std::fs::read_to_string(&two).unwrap().as_str()), ("For the second", "For the second"));
    }

    #[test]
    fn a_call_that_starts_while_its_page_still_writes_gets_the_words() {
        let data = tempfile::tempdir().unwrap();
        let (one, two) = (folder(data.path(), "one"), folder(data.path(), "two"));
        let mut goal = Goal::default();
        goal.starts(data.path(), "one");
        goal.set(data.path(), runs("one"), "For the first call");
        // The second one is recorded already, and nobody has said so here yet.
        let starting = Of { call: None, runs: Some("two") };
        assert_eq!(goal.text(starting), "");
        assert!(goal.set(data.path(), starting, "For the second"));
        goal.starts(data.path(), "two");
        assert_eq!(goal.text(runs("two")), "For the second");
        assert_eq!([one, two].map(|file| std::fs::read_to_string(file).unwrap()), ["For the first call", "For the second"]);
        // What was typed before the start is there for the page of the call at once.
        let mut goal = Goal::default();
        goal.set(data.path(), NEXT, "Typed before");
        assert_eq!(goal.text(runs("two")), "Typed before");
        assert_eq!(goal.text(after("one")), "");
    }
}
