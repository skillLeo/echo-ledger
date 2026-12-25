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

impl Goal {
    pub fn text(&self) -> &str {
        &self.text
    }

    /// Typed: before a call it waits for the start, in a call and after it, it goes into that recording's folder.
    pub fn set(&mut self, recordings: &Path, text: &str) {
        self.text = text.trim().chars().take(MOST).collect::<String>().trim_end().to_owned();
        self.keep(recordings);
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

    fn folder(recordings: &Path, call: &str) -> std::path::PathBuf {
        let dir = recordings.join(call);
        std::fs::create_dir_all(&dir).unwrap();
        dir.join(FILE)
    }

    #[test]
    fn typed_before_the_start_it_moves_into_the_recording_s_folder_and_goes_with_it() {
        let data = tempfile::tempdir().unwrap();
        let mut goal = Goal::default();
        goal.set(data.path(), "  A price for the website  ");
        assert_eq!(goal.text(), "A price for the website");
        assert_eq!(std::fs::read_dir(data.path()).unwrap().count(), 0, "no call yet: nothing on the disk");
        let file = folder(data.path(), "one");
        goal.starts(data.path(), "one");
        assert_eq!(std::fs::read_to_string(&file).unwrap(), "A price for the website");
        // Changed in the call, then emptied: the file goes too.
        goal.set(data.path(), "A price and a date");
        assert_eq!(std::fs::read_to_string(&file).unwrap(), "A price and a date");
        goal.set(data.path(), " \n ");
        assert!(goal.text().is_empty() && !file.exists());
        goal.set(data.path(), "");
        assert!(!file.exists(), "emptied twice is no fault");
        // The folder is what holds it: deleted, nothing is left, and nothing makes it again.
        goal.set(data.path(), "Once more");
        crate::recovery::delete_recording_folder(&data.path().join("one"));
        goal.set(data.path(), "After it was deleted");
        assert!(!data.path().join("one").exists());
    }

    #[test]
    fn it_is_for_one_call_and_stays_on_the_page_after_it() {
        let data = tempfile::tempdir().unwrap();
        let (one, two) = (folder(data.path(), "one"), folder(data.path(), "two"));
        let mut goal = Goal::default();
        goal.starts(data.path(), "one");
        assert!(!one.exists(), "nothing typed, nothing kept");
        goal.set(data.path(), "For the first call");
        // The same start told again changes nothing.
        goal.starts(data.path(), "one");
        assert_eq!(goal.text(), "For the first call");
        goal.starts(data.path(), "two");
        assert!(goal.text().is_empty() && !two.exists(), "the next call starts with none");
        assert_eq!(std::fs::read_to_string(&one).unwrap(), "For the first call");
        // Closed after the call, memory forgets it; words for a call to come wait for it.
        goal.set(data.path(), "For the second");
        goal.window_closed();
        assert_eq!(goal, Goal::default());
        goal.set(data.path(), "For the third");
        goal.window_closed();
        assert_eq!(goal.text(), "For the third");
    }

    #[test]
    fn a_recording_without_a_folder_keeps_it_in_memory_and_a_long_one_is_cut() {
        let data = tempfile::tempdir().unwrap();
        let mut goal = Goal::default();
        goal.starts(data.path(), "read-only");
        goal.set(data.path(), &"ق".repeat(MOST + 50));
        assert_eq!(goal.text().chars().count(), MOST);
        assert_eq!(std::fs::read_dir(data.path()).unwrap().count(), 0);
        // A name that leads somewhere else is no recording.
        let recordings = data.path().join("recordings");
        std::fs::create_dir_all(&recordings).unwrap();
        for call in ["..", "../recordings", "", "/tmp"] {
            let mut goal = Goal::default();
            goal.starts(&recordings, call);
            goal.set(&recordings, "words");
            assert!(!data.path().join(FILE).exists() && !recordings.join(FILE).exists(), "{call:?}");
        }
    }
}
