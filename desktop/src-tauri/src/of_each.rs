//! What was chosen for a recording of this run, or found out about it, by its client_ref. One recording can begin while the files
//! of the one before are still being finished, and what becomes of that one is decided only then (`actions::decide_finished`): a
//! single place for "the recording" would hold the next one's by that time.

use std::sync::{Mutex, MutexGuard};

/// More recordings than can ever be finished at the same time.
const KEPT: usize = 16;

pub struct OfEach<T>(Mutex<Vec<(String, T)>>);

impl<T> Default for OfEach<T> {
    fn default() -> Self {
        Self(Mutex::default())
    }
}

impl<T: Clone> OfEach<T> {
    fn list(&self) -> MutexGuard<'_, Vec<(String, T)>> {
        self.0.lock().unwrap_or_else(|p| p.into_inner())
    }

    pub fn of(&self, recording: &str) -> Option<T> {
        self.list().iter().find(|(of, _)| of == recording).map(|(_, what)| what.clone())
    }

    pub fn has(&self, recording: &str) -> bool {
        self.list().iter().any(|(of, _)| of == recording)
    }

    pub fn set(&self, recording: &str, what: T) {
        self.change(recording, |now| *now = Some(what));
    }

    pub fn take(&self, recording: &str) -> Option<T> {
        let mut taken = None;
        self.change(recording, |now| taken = now.take());
        taken
    }

    /// Reads and writes it in one step.
    pub fn change(&self, recording: &str, change: impl FnOnce(&mut Option<T>)) {
        let mut list = self.list();
        let mut now = list.iter().position(|(of, _)| of == recording).map(|at| list.remove(at).1);
        change(&mut now);
        if let Some(now) = now {
            list.push((recording.to_owned(), now));
            let over = list.len().saturating_sub(KEPT);
            list.drain(..over);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn each_recording_has_its_own_and_the_oldest_go() {
        let notes = OfEach::default();
        notes.set("rec-1", 1);
        notes.set("rec-2", 2);
        notes.set("rec-1", 3);
        assert_eq!((notes.of("rec-1"), notes.of("rec-2"), notes.of("rec-3")), (Some(3), Some(2), None));
        notes.change("rec-2", |now| *now = now.map(|now| now + 5));
        assert_eq!((notes.take("rec-2"), notes.take("rec-2"), notes.has("rec-1")), (Some(7), None, true));
        for next in 0..KEPT {
            notes.set(&format!("next-{next}"), 0);
        }
        assert!(!notes.has("rec-1") && notes.has("next-0"));
        assert_eq!(notes.list().len(), KEPT);
    }
}
