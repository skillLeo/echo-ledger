//! The playable copies (STO-E): where the web view cannot play Ogg Opus (WebKit before macOS 15.4), a recording's audio
//! is decoded once into a mono FLAC in the app's cache and the player reads that file through the asset protocol, so
//! nothing large crosses the IPC bridge and seeking works. One copy per recording, used again the next time it is
//! played; the copies take at most [`CAP_BYTES`] together, none stays longer than [`MAX_AGE`], and all of them go on
//! sign-out and when another account signs in. A recording's copies go when it is deleted on this computer
//! ([`forget_session`]), and a copy still being made then is never put in place.

use std::collections::HashMap;
use std::path::{Path, PathBuf};
use std::sync::Mutex;
use std::time::{Duration, Instant, SystemTime};

/// Room the copies take together: the oldest played go first beyond it (about ten hours of calls).
pub const CAP_BYTES: u64 = 300 * 1024 * 1024;
/// A copy not played for this long goes.
pub const MAX_AGE: Duration = Duration::from_secs(7 * 24 * 3600);
/// A download or a decode that did not finish leaves its file behind; it goes after this long.
const LEFTOVER_AGE: Duration = Duration::from_secs(3600);

/// Where the copies live: the app's cache folder, `playback` (the asset protocol's scope, tauri.conf.json).
pub fn root(cache_dir: &Path) -> PathBuf {
    cache_dir.join("playback")
}

fn is_id(id: &str) -> bool {
    !id.is_empty() && id.len() <= 64 && id.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_')
}

/// The copy's file name for a session's recording: `<session>.<recording>.flac`, so all of a session's copies can be
/// found by its id. None for anything that is not an id (it never names a path).
pub fn file_name(session: &str, recording: &str) -> Option<String> {
    (is_id(session) && is_id(recording)).then(|| format!("{session}.{recording}.flac"))
}

/// When each session was forgotten (deleted on this computer), for a copy that was being made meanwhile.
static FORGOTTEN: Mutex<Option<HashMap<String, Instant>>> = Mutex::new(None);

/// Removes [session]'s copies and what is being made for it (it was deleted or sent to Trash on this computer); a copy
/// of it whose making started before now is never put in place ([`forgotten_since`]).
pub fn forget_session(root: &Path, session: &str) {
    if !is_id(session) {
        return;
    }
    FORGOTTEN.lock().unwrap_or_else(|p| p.into_inner()).get_or_insert_with(HashMap::new).insert(session.to_owned(), Instant::now());
    let prefix = format!("{session}.");
    let Ok(entries) = std::fs::read_dir(root) else { return };
    for entry in entries.flatten() {
        if entry.file_name().to_string_lossy().starts_with(&prefix) {
            let _ = std::fs::remove_file(entry.path());
        }
    }
}

/// Whether [session] was forgotten after [started] (a copy whose making started then must not be put in place).
pub fn forgotten_since(session: &str, started: Instant) -> bool {
    FORGOTTEN.lock().unwrap_or_else(|p| p.into_inner()).as_ref().and_then(|f| f.get(session)).is_some_and(|&at| at >= started)
}

/// The finished copy of `name`, marked as just played (so the cap keeps it longest); None when there is none.
pub fn cached(root: &Path, name: &str) -> Option<PathBuf> {
    let path = root.join(name);
    let meta = std::fs::metadata(&path).ok()?;
    if !meta.is_file() || meta.len() == 0 {
        return None;
    }
    if let Ok(file) = std::fs::File::options().append(true).open(&path) {
        let _ = file.set_modified(SystemTime::now());
    }
    Some(path)
}

/// Decodes the downloaded `ogg` into the copy `name`: written beside it under a name of its own and moved in place
/// when whole, so a player never reads half a file, and only when [still] says it is still wanted (the same account is
/// signed in, the recording was not deleted meanwhile). The download is removed either way.
pub fn finish(root: &Path, name: &str, ogg: &Path, still: impl Fn() -> bool) -> Result<PathBuf, String> {
    let part = ogg.with_extension("flac-part");
    let made = crate::audio::opus::playable_flac(ogg, &part).and_then(|()| {
        if !still() {
            return Err("no longer wanted".to_owned());
        }
        let path = root.join(name);
        std::fs::rename(&part, &path).map_err(|e| e.to_string())?;
        Ok(path)
    });
    let _ = std::fs::remove_file(ogg);
    let _ = std::fs::remove_file(&part);
    made
}

/// Keeps the copies within [`CAP_BYTES`] and [`MAX_AGE`], oldest played first, never `keep`; and removes leftovers of
/// work that did not finish.
pub fn prune(root: &Path, keep: Option<&Path>, now: SystemTime) {
    let Ok(entries) = std::fs::read_dir(root) else { return };
    let mut copies: Vec<(SystemTime, u64, PathBuf)> = Vec::new();
    for entry in entries.flatten() {
        let path = entry.path();
        let Ok(meta) = entry.metadata() else { continue };
        let age = meta.modified().ok().and_then(|m| now.duration_since(m).ok()).unwrap_or_default();
        let finished = path.extension().is_some_and(|e| e == "flac");
        if !finished {
            if age > LEFTOVER_AGE {
                let _ = std::fs::remove_file(&path);
            }
            continue;
        }
        if Some(path.as_path()) == keep {
            continue;
        }
        if age > MAX_AGE {
            let _ = std::fs::remove_file(&path);
            continue;
        }
        copies.push((meta.modified().unwrap_or(now), meta.len(), path));
    }
    let kept = keep.and_then(|k| std::fs::metadata(k).ok()).map_or(0, |m| m.len());
    let mut total = kept + copies.iter().map(|c| c.1).sum::<u64>();
    copies.sort_by_key(|c| c.0);
    for (_, size, path) in copies {
        if total <= CAP_BYTES {
            break;
        }
        if std::fs::remove_file(&path).is_ok() {
            total -= size;
        }
    }
}

/// Removes every copy (sign-out, another account signed in).
pub fn clear_all(root: &Path) {
    let _ = std::fs::remove_dir_all(root);
}

#[cfg(test)]
mod tests {
    use super::*;

    fn file(dir: &Path, name: &str, bytes: usize, age: Duration) -> PathBuf {
        let path = dir.join(name);
        std::fs::write(&path, vec![1u8; bytes]).unwrap();
        let file = std::fs::File::options().append(true).open(&path).unwrap();
        file.set_modified(SystemTime::now() - age).unwrap();
        path
    }

    #[test]
    fn only_ids_name_a_copy() {
        assert_eq!(file_name("S1", "01JABCDEF").as_deref(), Some("S1.01JABCDEF.flac"));
        for bad in ["", "../x", "a/b", "a.b", &"x".repeat(65)] {
            assert_eq!(file_name(bad, "R1"), None, "{bad}");
            assert_eq!(file_name("S1", bad), None, "{bad}");
        }
    }

    fn real_ogg(dir: &Path, name: &str) -> PathBuf {
        let ogg = dir.join(name);
        let samples: Vec<i16> = (0..16_000).map(|i| ((i as f32 * 0.05).sin() * 8000.0) as i16).collect();
        crate::audio::opus::encode_opus(&[&samples], None, &ogg).unwrap();
        ogg
    }

    #[test]
    fn a_deleted_recording_s_copies_go_and_one_still_being_made_is_never_put_in_place() {
        let dir = tempfile::tempdir().unwrap();
        let day = Duration::from_secs(24 * 3600);
        let copy = file(dir.path(), "gone1.r1.flac", 10, day);
        let download = file(dir.path(), "gone1.r2.abc.ogg", 10, Duration::ZERO);
        let other = file(dir.path(), "kept1.r1.flac", 10, day);
        let lookalike = file(dir.path(), "gone10.r1.flac", 10, day);
        let started = Instant::now();

        forget_session(dir.path(), "gone1");

        assert!(!copy.exists() && !download.exists(), "its copies and what was being made for it go");
        assert!(other.exists() && lookalike.exists(), "nobody else's");
        assert!(forgotten_since("gone1", started), "a copy started before is not wanted");
        assert!(!forgotten_since("gone1", Instant::now()), "played again after a restore, it is made again");
        assert!(!forgotten_since("kept1", started));
    }

    #[test]
    fn a_copy_no_longer_wanted_when_it_is_done_is_not_put_in_place() {
        let dir = tempfile::tempdir().unwrap();
        let ogg = real_ogg(dir.path(), "s9.r9.1.ogg");
        assert!(finish(dir.path(), "s9.r9.flac", &ogg, || false).is_err());
        let left: Vec<_> = std::fs::read_dir(dir.path()).unwrap().flatten().map(|e| e.file_name()).collect();
        assert!(left.is_empty(), "nothing written: {left:?}");

        let ogg = real_ogg(dir.path(), "s9.r9.2.ogg");
        let made = finish(dir.path(), "s9.r9.flac", &ogg, || true).unwrap();
        assert_eq!(made, dir.path().join("s9.r9.flac"));
        assert!(made.exists() && !ogg.exists());
    }

    #[test]
    fn the_app_forgets_a_recording_s_copies_wherever_it_deletes_one() {
        let source = include_str!("commands.rs");
        for start in ["pub async fn delete_session(", "pub async fn sessions_bulk(", "pub async fn bin_erase(", "pub async fn storage_free_up("] {
            let at = source.find(start).unwrap_or_else(|| panic!("{start}"));
            let body = &source[at..at + source[at..].find("\n}\n").unwrap()];
            assert!(body.contains("forget_playable"), "{start} forgets the playable copies");
        }
        let at = source.find("pub async fn playable_audio(").unwrap();
        let body = &source[at..at + source[at..].find("\n}\n").unwrap()];
        assert!(body.contains("sign_in_id") && body.contains("forgotten_since"), "a copy made after sign-out or a delete is never put in place");
    }

    #[test]
    fn a_copy_played_again_is_kept_longest() {
        let dir = tempfile::tempdir().unwrap();
        let old = file(dir.path(), "old.flac", 10, Duration::from_secs(3 * 24 * 3600));
        assert_eq!(cached(dir.path(), "old.flac"), Some(old.clone()));
        let age = SystemTime::now().duration_since(std::fs::metadata(&old).unwrap().modified().unwrap()).unwrap();
        assert!(age < Duration::from_secs(60), "marked as just played");
        assert_eq!(cached(dir.path(), "none.flac"), None);
        file(dir.path(), "empty.flac", 0, Duration::ZERO);
        assert_eq!(cached(dir.path(), "empty.flac"), None, "an empty file is no copy");
    }

    #[test]
    fn the_copies_stay_within_their_room_and_age_and_leftovers_go() {
        let dir = tempfile::tempdir().unwrap();
        let mb = 1024 * 1024;
        let day = Duration::from_secs(24 * 3600);
        let oldest = file(dir.path(), "a.flac", 120 * mb, 3 * day);
        let older = file(dir.path(), "b.flac", 120 * mb, 2 * day);
        let newest = file(dir.path(), "c.flac", 120 * mb, day);
        let stale = file(dir.path(), "d.flac", mb, 8 * day);
        let leftover = file(dir.path(), "x.ogg", mb, 2 * LEFTOVER_AGE);
        let working = file(dir.path(), "y.flac-part", mb, Duration::ZERO);
        let just_made = file(dir.path(), "e.flac", 100 * mb, Duration::ZERO);

        prune(dir.path(), Some(&just_made), SystemTime::now());

        assert!(!oldest.exists() && !older.exists(), "the oldest played go until the copies fit");
        assert!(newest.exists() && just_made.exists());
        assert!(!stale.exists(), "not played for a week");
        assert!(!leftover.exists(), "a download that never finished");
        assert!(working.exists(), "work still going on is left alone");
    }

    #[test]
    fn a_finished_copy_replaces_the_download() {
        let dir = tempfile::tempdir().unwrap();
        let ogg = dir.path().join("id.123.ogg");
        std::fs::write(&ogg, b"not ogg").unwrap();
        assert!(finish(dir.path(), "s.id.flac", &ogg, || true).is_err(), "what is not Ogg Opus is refused");
        assert!(!ogg.exists() && !dir.path().join("s.id.flac").exists(), "nothing is left of it");
    }
}
