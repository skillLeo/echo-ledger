//! The call that is read only now, written down for as long as it is open on the server: its id and whose it is, nothing
//! else (no name, no app, no time). When it ends, its deletion goes into the queue that every deleted session goes
//! through (`owner::queue_deletes`): it survives a lost connection there, and is only ever sent with the token of the
//! account it belongs to. After a crash the next start does the same with what is still written down, so the server
//! doesn't keep the call open.
//!
//! The caller holds the queue lock, as for every change of that queue.

use std::path::{Path, PathBuf};

use serde::{Deserialize, Serialize};

use crate::error::AppResult;
use crate::owner::{DeleteFor, Owner, may_upload, queue_deletes};

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
struct Open {
    call: String,
    /// The account signed in as it began; none was known at all when this is empty.
    #[serde(default)]
    owner: Option<Owner>,
}

pub fn path(data_dir: &Path) -> PathBuf {
    data_dir.join("read-only.json")
}

fn load(data_dir: &Path) -> Vec<Open> {
    std::fs::read(path(data_dir)).ok().and_then(|bytes| serde_json::from_slice(&bytes).ok()).unwrap_or_default()
}

/// Written whole or not at all; nothing open leaves no file.
fn save(data_dir: &Path, open: &[Open]) -> AppResult<()> {
    let path = path(data_dir);
    if open.is_empty() {
        return match std::fs::remove_file(path) {
            Err(e) if e.kind() != std::io::ErrorKind::NotFound => Err(e.into()),
            _ => Ok(()),
        };
    }
    let tmp = path.with_extension("json.tmp");
    std::fs::write(&tmp, serde_json::to_vec_pretty(open)?)?;
    std::fs::rename(tmp, path)?;
    Ok(())
}

/// There while nothing may record by itself. Empty: that it is there says it all, so it cannot be read wrongly.
fn quiet_path(data_dir: &Path) -> PathBuf {
    data_dir.join("read-only.quiet")
}

/// Keeps [`super::ReadOnly::quiet`] for the next start of the app; not the note of the open call, which goes as soon as
/// its deletion is queued, while the people may talk on. An error when it could not be kept: then the mode must not begin.
pub fn keep_quiet(data_dir: &Path, on: bool) -> AppResult<()> {
    let path = quiet_path(data_dir);
    if on {
        std::fs::write(path, b"")?;
        return Ok(());
    }
    match std::fs::remove_file(path) {
        Err(e) if e.kind() != std::io::ErrorKind::NotFound => Err(e.into()),
        _ => Ok(()),
    }
}

/// What [`super::ReadOnly::started`] begins with.
pub fn was_quiet(data_dir: &Path) -> bool {
    quiet_path(data_dir).exists()
}

/// `call` is open on the server for `owner`, the account signed in here (`Step::NoteCall`).
pub fn note(data_dir: &Path, call: &str, owner: Option<&Owner>) -> AppResult<()> {
    let mut open = load(data_dir);
    if call.is_empty() || open.iter().any(|o| o.call == call) {
        return Ok(());
    }
    open.push(Open { call: call.to_string(), owner: owner.cloned() });
    save(data_dir, &open)
}

/// `call` is over (`Step::EndCall`): it is deleted on the server for `to`, and not only moved to its Trash, where a
/// server that doesn't know "keep nothing" puts it.
pub fn over(data_dir: &Path, call: &str, to: &DeleteFor) -> AppResult<()> {
    // Queued first: a step that fails leaves it in both, never in neither.
    queue_deletes(data_dir, to, &[call.to_string()], true)?;
    let mut open = load(data_dir);
    open.retain(|o| o.call != call);
    save(data_dir, &open)
}

/// Every call the last run left open (it crashed, or was stopped) is over; how many there were. Run at the start of the
/// app, before a new one can begin; `current` is the account here now.
pub fn after_a_crash(data_dir: &Path, current: Option<&Owner>) -> AppResult<usize> {
    let open = load(data_dir);
    for Open { call, owner } in &open {
        let to = match owner {
            Some(owner) if may_upload(Some(owner), current) => DeleteFor::Here,
            Some(owner) => DeleteFor::Held(owner.clone()),
            None => DeleteFor::Nobody,
        };
        over(data_dir, call, &to)?;
    }
    Ok(open.len())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::net::sync::paths;
    use crate::net::uploader::{DiscardQueue, PurgeSet};
    use crate::owner::held_sessions;

    fn owner(email: &str) -> Owner {
        Owner::new("https://server.example", Some(email))
    }

    fn queued(data_dir: &Path) -> Vec<String> {
        DiscardQueue::load(&paths::discards(data_dir)).items
    }

    #[test]
    fn it_holds_the_call_and_whose_it_is_and_nothing_else() {
        let dir = tempfile::tempdir().unwrap();
        note(dir.path(), "c1", Some(&owner("me@example.com"))).unwrap();
        note(dir.path(), "c1", Some(&owner("me@example.com"))).unwrap();
        note(dir.path(), "", None).unwrap();
        let written: serde_json::Value = serde_json::from_slice(&std::fs::read(path(dir.path())).unwrap()).unwrap();
        assert_eq!(written, serde_json::json!([{ "call": "c1", "owner": { "server": "https://server.example", "email": "me@example.com" } }]));
        assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 1, "no second file");
    }

    #[test]
    fn that_nothing_records_by_itself_is_kept_on_its_own_and_stays_when_the_call_is_over() {
        let dir = tempfile::tempdir().unwrap();
        assert!(!was_quiet(dir.path()));
        keep_quiet(dir.path(), true).unwrap();
        keep_quiet(dir.path(), true).unwrap();
        note(dir.path(), "c1", None).unwrap();
        over(dir.path(), "c1", &DeleteFor::Here).unwrap();
        assert!(was_quiet(dir.path()), "the people may talk on");
        assert_eq!(std::fs::metadata(quiet_path(dir.path())).unwrap().len(), 0, "it says nothing about the call");
        keep_quiet(dir.path(), false).unwrap();
        keep_quiet(dir.path(), false).unwrap();
        assert!(!was_quiet(dir.path()));
        assert!(keep_quiet(&dir.path().join("no such folder"), true).is_err(), "not kept, and said so");
    }

    #[test]
    fn the_end_deletes_it_on_the_server_also_from_the_trash_and_takes_the_note_away() {
        let dir = tempfile::tempdir().unwrap();
        note(dir.path(), "c1", Some(&owner("me@example.com"))).unwrap();
        over(dir.path(), "c1", &DeleteFor::Here).unwrap();
        assert_eq!(queued(dir.path()), ["c1"]);
        assert!(PurgeSet::load(&paths::purges(dir.path())).contains("c1"));
        assert!(!path(dir.path()).exists());
        // One that was never written down (the disk was full) is deleted all the same.
        over(dir.path(), "c2", &DeleteFor::Here).unwrap();
        assert_eq!(queued(dir.path()), ["c1", "c2"]);
    }

    #[test]
    fn after_a_crash_each_goes_with_its_own_account_only() {
        let dir = tempfile::tempdir().unwrap();
        let (me, other) = (owner("me@example.com"), owner("other@example.com"));
        note(dir.path(), "mine", Some(&me)).unwrap();
        note(dir.path(), "theirs", Some(&other)).unwrap();
        note(dir.path(), "unknown", Some(&Owner::new("https://server.example", None))).unwrap();
        note(dir.path(), "nobodys", None).unwrap();
        assert_eq!(after_a_crash(dir.path(), Some(&me)).unwrap(), 4);
        assert_eq!(queued(dir.path()), ["mine"], "never another account's with the token here");
        assert_eq!(held_sessions(dir.path()), ["theirs", "unknown"].map(String::from).into());
        assert!(!path(dir.path()).exists());
        assert_eq!(after_a_crash(dir.path(), Some(&me)).unwrap(), 0);
        assert_eq!(queued(dir.path()), ["mine"]);
    }

    #[test]
    fn what_could_not_be_queued_stays_written_down() {
        let dir = tempfile::tempdir().unwrap();
        note(dir.path(), "c1", Some(&owner("me@example.com"))).unwrap();
        let blocked = paths::discards(dir.path()).with_extension("json.tmp");
        std::fs::create_dir(&blocked).unwrap();
        assert!(over(dir.path(), "c1", &DeleteFor::Here).is_err());
        assert!(path(dir.path()).exists());
        std::fs::remove_dir(&blocked).unwrap();
        assert_eq!(after_a_crash(dir.path(), Some(&owner("me@example.com"))).unwrap(), 1);
        assert_eq!(queued(dir.path()), ["c1"]);
    }

    #[test]
    fn half_a_note_is_no_note() {
        let dir = tempfile::tempdir().unwrap();
        std::fs::write(path(dir.path()), b"[{\"call\":\"c1\"").unwrap();
        assert_eq!(after_a_crash(dir.path(), None).unwrap(), 0);
        note(dir.path(), "c2", None).unwrap();
        assert_eq!(after_a_crash(dir.path(), None).unwrap(), 1);
    }
}
