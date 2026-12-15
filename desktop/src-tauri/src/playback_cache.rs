//! The playable copies (STO-E): where the web view cannot play Ogg Opus (WebKit before macOS 15.4), a recording's audio
//! is decoded once into a mono FLAC in the app's cache and the player reads that file through the asset protocol, so
//! nothing large crosses the IPC bridge and seeking works. One copy per recording, used again the next time it is
//! played; the copies take at most [`CAP_BYTES`] together, none stays longer than [`MAX_AGE`], and all of them go on
//! sign-out and when another account signs in.

use std::path::{Path, PathBuf};
use std::time::{Duration, SystemTime};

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

/// The copy's file name for a recording id; None for anything that is not an id (it never names a path).
pub fn file_name(id: &str) -> Option<String> {
    let ok = !id.is_empty() && id.len() <= 64 && id.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_');
    ok.then(|| format!("{id}.flac"))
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
/// when whole, so a player never reads half a file. The download is removed either way.
pub fn finish(root: &Path, name: &str, ogg: &Path) -> Result<PathBuf, String> {
    let part = ogg.with_extension("flac-part");
    let made = crate::audio::opus::playable_flac(ogg, &part).and_then(|()| {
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
    fn only_a_recording_id_names_a_copy() {
        assert_eq!(file_name("01JABCDEF").as_deref(), Some("01JABCDEF.flac"));
        for bad in ["", "../x", "a/b", "a.b", &"x".repeat(65)] {
            assert_eq!(file_name(bad), None, "{bad}");
        }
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
        assert!(finish(dir.path(), "id.flac", &ogg).is_err(), "what is not Ogg Opus is refused");
        assert!(!ogg.exists() && !dir.path().join("id.flac").exists(), "nothing is left of it");
    }
}
