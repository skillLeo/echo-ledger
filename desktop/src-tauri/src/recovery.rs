//! Recordings cut short (since v1.3): when the app is closed or stops in the middle of a recording, its folder keeps
//! `mic.wav` and `system.wav` (valid up to the last two seconds: the writer flushes them) but no upload file and no
//! queue entry, so nobody would ever see it and the audio would stay on disk. At start-up such a folder is encoded
//! again and waits for Keep or Discard as "Recovered recording"; one with less than a second of sound is removed. One
//! written in the last minute could still be running and is left, then looked at once more a minute later: an update or
//! a crash with a quick restart cuts a recording off only seconds before the start ([`recover_left`]). A
//! call skipped as short or silent (v1.5) has no queue entry either: its folder waits in `skipped.json` and is left
//! alone. A folder that was on its way out (Discard, Undo, Cancel, a finished upload) but could not be deleted then
//! is deleted now, never recovered (v1.5: "Keep automatically" would upload it).

use std::collections::HashSet;
use std::path::{Path, PathBuf};
use std::sync::Mutex;

use chrono::{DateTime, Duration, Utc};

use crate::audio::recorder::{encode_upload, opus_marker};
use crate::audio::types::TARGET_RATE;
use crate::net::sync::paths;
use crate::net::uploader::UploadQueue;
use crate::overlay::pill_life::RECOVERED_NOTE;
use crate::pending::{DecisionFiles, PendingDecision};

/// The files a finished recording is uploaded from (`Recorder::finish`): a call, a voice note.
const UPLOAD_FILES: [&str; 4] = ["recording.ogg", "voice-note.ogg", "recording.flac", "voice-note.flac"];

/// The marker a recording folder gets beside it (`<folder>.leaving`) just before it is deleted. Beside it rather than
/// in it: a delete that stops half-way may already have taken the files inside.
const LEAVING: &str = ".leaving";

/// How long after the start the folders written just before it are looked at again: past the minute in which a folder
/// counts as still being recorded.
pub const LOOK_AGAIN_AFTER: std::time::Duration = std::time::Duration::from_secs(61);

/// What one start-up pass did.
#[derive(Debug, Default, PartialEq, Eq)]
pub struct Recovery {
    /// Folders now waiting for Keep or Discard.
    pub recovered: Vec<String>,
    /// Of those, the ones stopped in the middle of the recording (no upload file yet): they follow "After a call".
    /// One that already had its upload file was finished and then lost its queue entry, the way a recording that was
    /// discarded, undone or uploaded loses it, so it waits for the person whatever the setting.
    pub cut_short: Vec<String>,
    /// Folders removed because they held (almost) nothing, or were on their way out.
    pub removed: Vec<String>,
}

/// The file a call recording started by hand, or from the "Record?" chip, carries in its folder: after a crash it waits
/// for the person instead of following the account's After each call (decision 28).
pub const BY_HAND: &str = "started-by-hand";

/// Marks the call recording in `dir` as started by the person.
pub fn mark_by_hand(dir: &Path) {
    if dir.is_dir()
        && let Err(e) = std::fs::write(dir.join(BY_HAND), b"")
    {
        eprintln!("[echoledger] marking a recording started by hand: {e}");
    }
}

/// Whether the recording in `dir` was started by the person ([`mark_by_hand`]).
pub fn started_by_hand(dir: &Path) -> bool {
    dir.join(BY_HAND).is_file()
}

/// The file Record now's recording in the room carries in its folder (REC-02): cut short, it comes back as that
/// recording (the microphone alone, created `in_person`), never as a call.
pub const IN_PERSON: &str = "recorded-in-the-room";

/// Marks the recording in `dir` as Record now's recording in the room.
pub fn mark_in_person(dir: &Path) {
    if dir.is_dir()
        && let Err(e) = std::fs::write(dir.join(IN_PERSON), b"")
    {
        eprintln!("[echoledger] marking a recording in the room: {e}");
    }
}

/// Whether the recording in `dir` was Record now's recording in the room ([`mark_in_person`]).
pub fn recorded_in_person(dir: &Path) -> bool {
    dir.join(IN_PERSON).is_file()
}

/// The recordings cut short that are kept by After each call at once (pure): all of them, as before, unless the account's
/// rules decide, when one the person started (by hand or from the chip) waits for them instead (decision 28).
pub fn recovered_to_keep(cut_short: &[String], follows_account: bool, by_hand: impl Fn(&str) -> bool) -> Vec<&String> {
    cut_short.iter().filter(|id| !(follows_account && by_hand(id))).collect()
}

/// Deletes a recording folder that is done with (Discard, Undo, Cancel, a finished upload). It is marked first, so
/// one that cannot be deleted now (a file held open by a virus scanner) is deleted at the next start instead of being
/// recovered.
pub fn delete_recording_folder(dir: &Path) {
    if dir.as_os_str().is_empty() || !dir.exists() {
        return;
    }
    let marker = leaving_marker(dir);
    if let Some(marker) = &marker {
        let _ = std::fs::write(marker, b"");
    }
    if (std::fs::remove_dir_all(dir).is_ok() || !dir.exists())
        && let Some(marker) = &marker
    {
        let _ = std::fs::remove_file(marker);
    }
}

/// Marks a recording folder as on its way out before anything else forgets it (`pending::DecisionFiles::discard`): a
/// crash after its entry left pending.json but before the folder went then deletes it at the next start instead of
/// offering it back as "Recovered recording".
pub fn mark_leaving(dir: &Path) -> std::io::Result<()> {
    if dir.as_os_str().is_empty() || !dir.exists() {
        return Ok(());
    }
    match leaving_marker(dir) {
        Some(marker) => std::fs::write(marker, b""),
        None => Ok(()),
    }
}

/// Takes a mark back when the folder stays after all (its entry could not be saved).
pub fn unmark_leaving(dir: &Path) {
    if let Some(marker) = leaving_marker(dir) {
        let _ = std::fs::remove_file(marker);
    }
}

/// Whether a recording folder is on its way out ([`mark_leaving`]).
pub fn is_leaving(dir: &Path) -> bool {
    leaving_marker(dir).is_some_and(|marker| marker.exists())
}

fn leaving_marker(dir: &Path) -> Option<PathBuf> {
    let mut name = dir.file_name()?.to_os_string();
    name.push(LEAVING);
    Some(dir.with_file_name(name))
}

/// Looks at every recording folder no queue knows. Call it before any recording starts (the one being recorded has
/// no queue entry yet either). `lock`: the queue lock, held while each one is put back with its account ([`owner_of`]).
pub fn recover(data_dir: &Path, now: DateTime<Utc>, lock: &Mutex<()>) -> Recovery {
    look(data_dir, now, lock, None)
}

/// The recording folders written in the last minute, each with its last write: [`recover`] leaves them, as they could
/// still be recorded. Read it before `recover`, for [`recover_left`].
pub fn written_lately(data_dir: &Path, now: DateTime<Utc>) -> Vec<(PathBuf, DateTime<Utc>)> {
    let Ok(entries) = std::fs::read_dir(paths::recordings(data_dir)) else { return Vec::new() };
    entries.flatten().filter_map(|entry| last_write(&entry.path()).map(|at| (entry.path(), at))).filter(|(_, at)| is_live(*at, now)).collect()
}

/// Looks once more at the folders [`written_lately`] named at the start, [`LOOK_AGAIN_AFTER`] later: one that nobody
/// wrote to since was cut off just before the start (an update, a crash with a quick restart) and is recovered now, not
/// only at the next start. One written to since is being recorded, and a folder made after the start is not looked at.
/// `running`: the recording that runs now, asked before each folder: it is left even when no sound came to it since the
/// start. And an almost empty folder is not deleted here but at the next start. So a running recording is never touched,
/// a paused or silent one neither.
pub fn recover_left(data_dir: &Path, left: &[(PathBuf, DateTime<Utc>)], running: impl Fn() -> Option<String>, now: DateTime<Utc>, lock: &Mutex<()>) -> Recovery {
    look(data_dir, now, lock, Some(&|dir: &Path| {
        left.iter().any(|(was, at)| was == dir && last_write(dir) == Some(*at))
            && running().is_none_or(|id| !dir.ends_with(id))
            && frames_in(dir).is_none_or(|frames| frames >= u64::from(TARGET_RATE))
    }))
}

/// When the microphone's sound in `dir` was last written; None for a folder that is no recording.
fn last_write(dir: &Path) -> Option<DateTime<Utc>> {
    std::fs::metadata(dir.join("mic.wav")).and_then(|m| m.modified()).map(DateTime::<Utc>::from).ok()
}

/// A recording in progress writes its WAVs every two seconds: anything touched in the last minute is live.
fn is_live(touched: DateTime<Utc>, now: DateTime<Utc>) -> bool {
    now - touched < Duration::seconds(60)
}

/// One look at the recording folders: all of them, or `only` those it says yes to.
fn look(data_dir: &Path, now: DateTime<Utc>, lock: &Mutex<()>, only: Option<&dyn Fn(&Path) -> bool>) -> Recovery {
    let mut result = Recovery::default();
    // The folders as they are now: one that appears while this runs is a new recording, not a leftover.
    let Ok(entries) = std::fs::read_dir(paths::recordings(data_dir)) else { return result };
    let entries: Vec<_> = entries.flatten().collect();
    let files = DecisionFiles::in_dir(data_dir);
    let mut known: HashSet<PathBuf> = files.load().items.iter().map(|d| d.dir().to_path_buf()).collect();
    known.extend(UploadQueue::load(&paths::uploads(data_dir)).items.iter().map(|u| u.dir.clone()));
    known.extend(crate::skipped::SkippedStore::load(&paths::skipped(data_dir)).items.iter().map(|c| c.decision.dir().to_path_buf()));
    for entry in entries {
        let dir = entry.path();
        let name = entry.file_name().to_string_lossy().to_string();
        if !dir.is_dir() {
            // A marker whose folder went while the marker could not: it goes too.
            if let Some(folder) = name.strip_suffix(LEAVING)
                && !dir.with_file_name(folder).exists()
            {
                let _ = std::fs::remove_file(&dir);
            }
            continue;
        }
        if known.contains(&dir) {
            continue;
        }
        if only.is_some_and(|wanted| !wanted(&dir)) {
            continue;
        }
        if leaving_marker(&dir).is_some_and(|marker| marker.is_file()) {
            delete_recording_folder(&dir);
            if !dir.exists() {
                result.removed.push(name);
            }
            continue;
        }
        match recover_folder(data_dir, &dir, &files, now, true, lock) {
            Folder::Left => {}
            Folder::Removed => result.removed.push(name),
            Folder::Recovered { cut_short } => {
                if cut_short {
                    result.cut_short.push(name.clone());
                }
                result.recovered.push(name);
            }
        }
    }
    result
}

/// A recording whose writer stopped while it ran (the pill's watchdog): its folder is kept now, as the next start would
/// keep it, without waiting the minute a live recording could still write in. True when it waits for Keep or Discard
/// now; false when it was kept already, held (almost) nothing (it is removed, as at start) or could not be read.
pub fn recover_now(data_dir: &Path, dir: &Path, now: DateTime<Utc>, lock: &Mutex<()>) -> bool {
    let files = DecisionFiles::in_dir(data_dir);
    // Kept already, or on its way out (a call rule's Don't record): left as it is.
    if files.load().items.iter().any(|d| d.dir() == dir) || leaving_marker(dir).is_some_and(|marker| marker.is_file()) {
        return false;
    }
    matches!(recover_folder(data_dir, dir, &files, now, false, lock), Folder::Recovered { .. })
}

/// What became of one recording folder.
enum Folder {
    /// Not a recording cut short, still being written, or unreadable: left as it is.
    Left,
    /// It held (almost) nothing and was removed.
    Removed,
    /// It waits for Keep or Discard; `cut_short` when it stopped in the middle (no upload file yet).
    Recovered { cut_short: bool },
}

/// Encodes one folder again and puts it with the recordings waiting for Keep or Discard, with [`RECOVERED_NOTE`] in its
/// notes, for its own account ([`owner_of`]). `live_check`: a folder written in the last minute may still be recording,
/// and is left.
fn recover_folder(data_dir: &Path, dir: &Path, files: &DecisionFiles, now: DateTime<Utc>, live_check: bool, lock: &Mutex<()>) -> Folder {
    let name = dir.file_name().map(|n| n.to_string_lossy().to_string()).unwrap_or_default();
    let (mic, system) = (dir.join("mic.wav"), dir.join("system.wav"));
    if !mic.is_file() || !system.is_file() {
        return Folder::Left; // not a cut-short call recording: left alone
    }
    let touched = last_write(dir).unwrap_or(now);
    if live_check && is_live(touched, now) {
        return Folder::Left;
    }
    let in_person = recorded_in_person(dir);
    // Only sound that can be read and is really too short is a reason to delete.
    let mended = || mend(&mic).is_ok() && (in_person || mend(&system).is_ok());
    let readable = frames_in(dir).filter(|frames| *frames < TARGET_RATE as u64 || mended());
    let Some(frames) = readable else {
        eprintln!("[echoledger] a recording's sound file cannot be read: its folder stays and is tried again at the next start");
        return Folder::Left;
    };
    if frames < TARGET_RATE as u64 {
        return if std::fs::remove_dir_all(dir).is_ok() { Folder::Removed } else { Folder::Left };
    }
    // An Ogg left by an encoding that stopped the app (its marker still there) is not a finished file.
    let finished = UPLOAD_FILES.iter().any(|file| {
        let stem = file.split('.').next().unwrap_or_default();
        dir.join(file).is_file() && !(file.ends_with(".ogg") && opus_marker(dir, stem).exists())
    });
    let encoded = if in_person { encode_upload(dir, &[&mic]) } else { encode_upload(dir, &[&mic, &system]) };
    let primary = match encoded {
        Ok(primary) => primary,
        Err(e) => {
            eprintln!("[echoledger] could not recover the recording in {name}: {e}");
            return Folder::Left;
        }
    };
    let duration_ms = frames * 1000 / TARGET_RATE as u64;
    let ended_at = touched;
    let started_at = ended_at - Duration::milliseconds(duration_ms as i64);
    let decision = PendingDecision::recovered(dir.to_path_buf(), primary, mic, system, duration_ms, started_at, ended_at, now);
    let mut decision = if in_person { decision.in_the_room() } else { decision };
    {
        // Whose it is, told in the same step as it is stored, under the lock a sign-in changes the account and its id under.
        let _guard = lock.lock().unwrap_or_else(|p| p.into_inner());
        decision.owner = owner_of(data_dir, dir, started_at);
        if files.add(decision).is_err() {
            return Folder::Left;
        }
    }
    note_recovered(dir);
    Folder::Recovered { cut_short: !finished }
}

/// Whose a recording put back from `dir` is (`owner::recovered_owner`): from its `owner.json` and the sign-in here now;
/// without one, an account not known of the server here when account.json changed after it started (`started_at`), a
/// sign-in having come since. The caller holds the queue lock.
fn owner_of(data_dir: &Path, dir: &Path, started_at: DateTime<Utc>) -> Option<crate::owner::Owner> {
    let settings = crate::settings::Settings::load(&data_dir.join("settings.json"));
    let changed = std::fs::metadata(paths::account(data_dir)).and_then(|m| m.modified()).map(DateTime::<Utc>::from);
    let signed_in_since = changed.is_ok_and(|at| at > started_at);
    let current = crate::owner::current(data_dir, settings.server_url.as_deref());
    crate::owner::recovered_owner(crate::owner::RecordingOwner::load(dir).as_ref(), settings.sign_in_id.as_deref(), signed_in_since, current.as_ref())
}

/// Adds [`RECOVERED_NOTE`] to the folder's capture notes (`capture-notes.txt`, beside its audio), once.
fn note_recovered(dir: &Path) {
    let path = dir.join("capture-notes.txt");
    let mut notes = std::fs::read_to_string(&path).unwrap_or_default();
    if notes.lines().any(|line| line == RECOVERED_NOTE) {
        return;
    }
    if !notes.is_empty() && !notes.ends_with('\n') {
        notes.push('\n');
    }
    notes.push_str(RECOVERED_NOTE);
    notes.push('\n');
    if let Err(e) = std::fs::write(&path, notes) {
        eprintln!("[echoledger] could not note a recovered recording: {e}");
    }
}

/// How much sound the recording in `dir` holds; None when a side of it cannot be read. Record now's recording in the room
/// is the microphone alone, as when it is stopped; anything else both channels.
fn frames_in(dir: &Path) -> Option<u64> {
    let mic = wav_frames(&dir.join("mic.wav"))?;
    if recorded_in_person(dir) { Some(mic) } else { wav_frames(&dir.join("system.wav")).map(|system| mic.max(system)) }
}

/// The bytes before the sound in a WAV the recorder writes (mono, 16 bit, [`TARGET_RATE`]).
const HEADER: u64 = 44;

/// What a WAV's header says it holds, in frames: None when it cannot be read, `Err` when it names a format the recorder
/// never writes. Such a header is not believed, whatever it says, and not written again either.
fn header_says(path: &Path) -> Option<Result<u64, ()>> {
    let wav = hound::WavReader::open(path).ok()?;
    let ours = (wav.spec().channels, wav.spec().sample_rate, wav.spec().bits_per_sample) == (1, TARGET_RATE, 16);
    Some(if ours { Ok(u64::from(wav.duration())) } else { Err(()) })
}

/// Frames a WAV holds: what its header says, or the length of the file when [`header_is_wrong`]. None when that is not
/// known: the file cannot be read, its header names another format, or it is broken with less than a second behind it.
/// A file of 0 bytes holds none.
fn wav_frames(path: &Path) -> Option<u64> {
    let bytes = std::fs::metadata(path).ok()?.len();
    if bytes == 0 {
        return Some(0);
    }
    if header_is_wrong(path) { Some((bytes - HEADER) / 2) } else { header_says(path)?.ok() }
}

/// Whether a header is broken, or says something else than the file holds (the app was ended while it wrote), with a
/// second of sound or more behind it. The usual one is up to two seconds behind the sound: that is not wrong.
fn header_is_wrong(path: &Path) -> bool {
    let second = u64::from(TARGET_RATE);
    let holds = std::fs::metadata(path).map(|m| m.len().saturating_sub(HEADER) / 2).unwrap_or(0);
    let wrong = match header_says(path) {
        Some(Ok(says)) => says < second || says > holds || holds > says + 5 * second,
        Some(Err(())) => false,
        None => true,
    };
    wrong && holds >= second
}

/// Writes a wrong header again, from the length of the file. The sound behind it is not touched, and neither is the time
/// of the last write: it is the recording's date, and tells whose it is ([`owner_of`]). A side that heard nothing before the
/// app was ended has a file of 0 bytes: it gets the header of a silent one, or the other side could not be encoded with it.
fn mend(path: &Path) -> std::io::Result<()> {
    if std::fs::metadata(path)?.len() > 0 && !header_is_wrong(path) {
        return Ok(());
    }
    // Read as well: a file that may not be read is not one with a broken header.
    let mut file = std::fs::File::options().read(true).write(true).open(path)?;
    let written = file.metadata()?.modified()?;
    let sound = u32::try_from(file.metadata()?.len().saturating_sub(HEADER) / 2 * 2).map_err(std::io::Error::other)?;
    let mut header = Vec::with_capacity(HEADER as usize);
    header.extend(b"RIFF".iter().chain(&(sound + HEADER as u32 - 8).to_le_bytes()).chain(b"WAVEfmt ").chain(&16u32.to_le_bytes()));
    header.extend([1u16, 1].iter().flat_map(|n| n.to_le_bytes()));
    header.extend([TARGET_RATE, TARGET_RATE * 2].iter().flat_map(|n| n.to_le_bytes()));
    header.extend([2u16, 16].iter().flat_map(|n| n.to_le_bytes()));
    header.extend(b"data".iter().chain(&sound.to_le_bytes()));
    let done = std::io::Write::write_all(&mut file, &header);
    file.set_modified(written)?;
    done
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A side that heard nothing before the app was ended: its file is made, and has not even a header yet. The other side is the
    /// recording, also when an earlier start has tried it in vain.
    #[test]
    fn a_side_whose_file_is_empty_is_silent_and_the_other_side_comes_back_whole() {
        for (silent, sounds) in [("mic.wav", "system.wav"), ("system.wav", "mic.wav")] {
            for tried_before in [false, true] {
                let data = tempfile::tempdir().unwrap();
                let dir = recording(data.path(), "rec-1", 8.0);
                cut_to(&dir.join(silent), 0);
                let sound = std::fs::read(dir.join(sounds)).unwrap();
                if tried_before {
                    std::fs::write(opus_marker(&dir, "recording"), b"").unwrap();
                }
                let back = recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));
                assert_eq!(back.recovered.len(), 1, "{silent}, tried before {tried_before}: {back:?}");
                let waiting = DecisionFiles::in_dir(data.path()).load().items;
                assert!(waiting.len() == 1 && (7_900..=8_100).contains(&waiting[0].duration_ms), "{silent}, tried before {tried_before}: {:?}", waiting.first().map(|w| w.duration_ms));
                if let Ok(kept) = std::fs::read(dir.join(sounds)) {
                    assert!(kept == sound, "{sounds} is as it was");
                }
            }
        }
    }

    fn wav(path: &Path, seconds: f32) {
        let spec = hound::WavSpec { channels: 1, sample_rate: TARGET_RATE, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
        let mut w = hound::WavWriter::create(path, spec).unwrap();
        for i in 0..(seconds * TARGET_RATE as f32) as usize {
            w.write_sample(((i % 100) as i16 - 50) * 100).unwrap();
        }
        w.finalize().unwrap();
    }

    fn recording(data_dir: &Path, name: &str, seconds: f32) -> PathBuf {
        let dir = paths::recordings(data_dir).join(name);
        std::fs::create_dir_all(&dir).unwrap();
        wav(&dir.join("mic.wav"), seconds);
        wav(&dir.join("system.wav"), seconds);
        dir
    }

    #[test]
    fn a_call_cut_short_waits_for_keep_or_discard_and_a_near_empty_one_is_removed() {
        let data = tempfile::tempdir().unwrap();
        let cut = recording(data.path(), "cut-short", 3.0);
        let empty = recording(data.path(), "empty", 0.2);
        let other = paths::recordings(data.path()).join("not-a-call");
        std::fs::create_dir_all(&other).unwrap();

        assert_eq!(recover(data.path(), Utc::now(), &Mutex::new(())), Recovery::default(), "a folder written a moment ago may be live");

        let later = Utc::now() + Duration::minutes(2);
        let done = recover(data.path(), later, &Mutex::new(()));

        assert_eq!(done.recovered, vec!["cut-short".to_string()]);
        assert_eq!(done.cut_short, vec!["cut-short".to_string()]);
        assert_eq!(done.removed, vec!["empty".to_string()]);
        assert!(cut.join("recording.ogg").is_file(), "encoded as the recorder does");
        assert!(!empty.exists());
        assert!(other.exists(), "a folder that is not a cut-short call is left alone");
        let waiting = DecisionFiles::in_dir(data.path()).load().items;
        assert_eq!(waiting.len(), 1);
        assert_eq!(waiting[0].title.as_deref(), Some(crate::pending::RECOVERED_TITLE));
        assert_eq!(waiting[0].duration_ms, 3000);

        assert_eq!(recover(data.path(), later, &Mutex::new(())), Recovery::default(), "a second start finds nothing new");
    }

    #[test]
    fn a_recording_an_update_cut_off_comes_back_a_minute_after_the_start_and_not_only_at_the_next_one() {
        let data = tempfile::tempdir().unwrap();
        let cut = recording(data.path(), "cut-by-the-update", 3.0);
        let start = Utc::now();
        let left = written_lately(data.path(), start);
        assert_eq!(left.iter().map(|(dir, _)| dir.clone()).collect::<Vec<_>>(), vec![cut.clone()]);
        assert_eq!(recover(data.path(), start, &Mutex::new(())), Recovery::default(), "it was written a moment ago");

        let again = start + Duration::from_std(LOOK_AGAIN_AFTER).unwrap();
        let done = recover_left(data.path(), &left, || None, again, &Mutex::new(()));

        assert_eq!((done.recovered, done.cut_short), (vec!["cut-by-the-update".to_string()], vec!["cut-by-the-update".to_string()]));
        assert!(cut.join("recording.ogg").is_file());
        assert_eq!(recover_left(data.path(), &left, || None, again, &Mutex::new(())), Recovery::default(), "never twice");
        assert_eq!(recover(data.path(), again, &Mutex::new(())), Recovery::default(), "nor at the next start");
        assert_eq!(DecisionFiles::in_dir(data.path()).load().items.len(), 1);
        // The app does it: at the start it reads what was written lately, before the first look, and looks again later.
        let app = include_str!("lib.rs");
        let at = |line: &str| app.find(line).unwrap_or_else(|| panic!("lib.rs: {line}"));
        assert!(at("recovery::written_lately(") < at("recovery::recover(&state.data_dir"));
        assert!(at("recovery::recover(&state.data_dir") < at("std::thread::sleep(recovery::LOOK_AGAIN_AFTER)"));
        assert!(at("std::thread::sleep(recovery::LOOK_AGAIN_AFTER)") < at("recovery::recover_left("));
    }

    #[test]
    fn the_second_look_never_touches_a_running_or_paused_recording_nor_one_on_its_way_out() {
        let data = tempfile::tempdir().unwrap();
        let written_at = |dir: &Path, at: DateTime<Utc>| {
            std::fs::File::options().write(true).open(dir.join("mic.wav")).unwrap().set_modified(at.into()).unwrap();
        };
        let start = Utc::now();
        let runs = recording(data.path(), "runs", 3.0);
        let paused = recording(data.path(), "paused", 3.0);
        let discarded = recording(data.path(), "discarded", 3.0);
        for dir in [&runs, &paused, &discarded] {
            written_at(dir, start - Duration::seconds(5));
        }
        let old = recording(data.path(), "old", 3.0);
        written_at(&old, start - Duration::minutes(5));
        let left = written_lately(data.path(), start);
        assert_eq!(left.len(), 3, "the old one is the first look's: {left:?}");

        // Since then: one goes on, one went on and was paused at once, one was discarded, one began after the start and is
        // paused for longer than a minute.
        let again = start + Duration::minutes(3);
        written_at(&runs, again - Duration::seconds(1));
        written_at(&paused, start + Duration::seconds(1));
        mark_leaving(&discarded).unwrap();
        let new = recording(data.path(), "new", 3.0);
        written_at(&new, start + Duration::seconds(20));

        let done = recover_left(data.path(), &left, || None, again, &Mutex::new(()));

        assert_eq!(done, Recovery { removed: vec!["discarded".into()], ..Default::default() });
        for dir in [&runs, &paused, &new, &old] {
            assert!(dir.join("mic.wav").is_file() && !dir.join("recording.ogg").exists(), "{dir:?} is as it was");
        }
        assert!(DecisionFiles::in_dir(data.path()).load().items.is_empty());
    }

    #[test]
    fn the_second_look_leaves_a_running_recording_that_no_sound_came_to_since_the_start() {
        // Record now as the app starts: its folder can be there before the first look reads, and with no sound from either
        // side nothing is written to it. The app names the recording that runs, and an almost empty folder is never
        // deleted by the second look: the next start does that.
        let data = tempfile::tempdir().unwrap();
        let start = Utc::now();
        let runs = recording(data.path(), "runs-without-sound", 0.0);
        let went_quiet = recording(data.path(), "went-quiet", 3.0);
        let empty = recording(data.path(), "empty", 0.2);
        let left = written_lately(data.path(), start);
        assert_eq!(left.len(), 3);
        let again = start + Duration::minutes(2);

        for running in ["runs-without-sound", "went-quiet"] {
            let done = recover_left(data.path(), &left, || Some(running.to_string()), again, &Mutex::new(()));
            assert!(!done.recovered.contains(&running.to_string()) && done.removed.is_empty(), "{running}: {done:?}");
            assert!(runs.is_dir() && empty.is_dir(), "nothing is deleted");
            if running == "went-quiet" {
                assert!(!went_quiet.join("recording.ogg").exists());
            } else {
                // The other one was cut off by the update: it came back, and is put out of the way for the next round.
                assert_eq!(done.recovered, vec!["went-quiet".to_string()]);
                std::fs::remove_file(went_quiet.join("recording.ogg")).unwrap();
                std::fs::remove_file(data.path().join("pending.json")).unwrap();
            }
        }
        assert_eq!(recover(data.path(), again, &Mutex::new(())).removed.len(), 2, "the next start removes the empty ones");
        assert!(include_str!("lib.rs").contains("recovery::recover_left(&state.data_dir, &left, || state.capture.info().map(|i| i.client_ref),"));
    }

    /// Overwrites the first bytes of a file, as a crash can leave them.
    fn spoil(path: &Path, at: usize, bytes: &[u8]) {
        let mut file = std::fs::read(path).unwrap();
        file[at..at + bytes.len()].copy_from_slice(bytes);
        std::fs::write(path, file).unwrap();
    }

    fn cut_to(path: &Path, bytes: u64) {
        std::fs::File::options().write(true).open(path).unwrap().set_len(bytes).unwrap();
    }

    #[test]
    fn a_sound_file_that_cannot_be_read_is_never_a_reason_to_delete_its_recording() {
        let data = tempfile::tempdir().unwrap();
        let both = |dir: &Path, change: &dyn Fn(&Path)| ["mic.wav", "system.wav"].iter().for_each(|side| change(&dir.join(side)));
        let zeros = recording(data.path(), "header-of-zeros", 0.5);
        both(&zeros, &|side| spoil(side, 0, &[0; 44]));
        let half = recording(data.path(), "half-a-header", 0.5);
        both(&half, &|side| cut_to(side, 20));
        let bad_side = recording(data.path(), "one-good-and-one-bad-side", 0.5);
        cut_to(&bad_side.join("system.wav"), 20);
        let bad_side_long = recording(data.path(), "a-long-good-and-one-bad-side", 3.0);
        cut_to(&bad_side_long.join("mic.wav"), 20);
        let empty = recording(data.path(), "empty", 3.0);
        both(&empty, &|side| cut_to(side, 0));
        let short = recording(data.path(), "readable-and-short", 0.5);
        let kept = [&zeros, &half, &bad_side, &bad_side_long];
        let before: Vec<Vec<u8>> = kept.iter().flat_map(|dir| [dir.join("mic.wav"), dir.join("system.wav")]).map(|f| std::fs::read(f).unwrap()).collect();

        for start in ["the first start", "the next start"] {
            let done = recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));
            assert!(done.recovered.is_empty(), "{start}: {done:?}");
            for dir in kept {
                assert!(dir.join("mic.wav").is_file() && dir.join("system.wav").is_file(), "{start}: {dir:?} stays");
            }
            assert!(!empty.exists() && !short.exists(), "{start}: what is empty, or readable and too short, goes as before");
        }
        let after: Vec<Vec<u8>> = kept.iter().flat_map(|dir| [dir.join("mic.wav"), dir.join("system.wav")]).map(|f| std::fs::read(f).unwrap()).collect();
        assert!(before == after, "and its files are as they were");
        assert!(DecisionFiles::in_dir(data.path()).load().items.is_empty());
    }

    #[cfg(unix)]
    #[test]
    fn a_recording_nobody_may_read_now_stays_and_comes_back_at_a_start_that_may() {
        use std::os::unix::fs::PermissionsExt;
        let data = tempfile::tempdir().unwrap();
        let rights = |dir: &Path, mode: u32| {
            for side in ["mic.wav", "system.wav"] {
                std::fs::set_permissions(dir.join(side), std::fs::Permissions::from_mode(mode)).unwrap();
            }
        };
        let long = recording(data.path(), "long", 3.0);
        let short = recording(data.path(), "short", 0.5);
        rights(&long, 0o000);
        rights(&short, 0o000);
        // In the room only the microphone counts: the other file is no reason to wait.
        let room = recording(data.path(), "room", 3.0);
        mark_in_person(&room);
        std::fs::set_permissions(room.join("system.wav"), std::fs::Permissions::from_mode(0o000)).unwrap();
        if std::fs::File::open(long.join("mic.wav")).is_ok() {
            return; // run as root, who may read everything: there is no such file here
        }

        let done = recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));
        assert_eq!((done.recovered, done.removed), (vec!["room".to_string()], vec![]));
        assert!(long.is_dir() && short.is_dir());

        rights(&long, 0o600);
        rights(&short, 0o600);
        let done = recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));
        assert_eq!((done.recovered, done.removed), (vec!["long".to_string()], vec!["short".to_string()]));
    }

    #[test]
    fn a_broken_header_with_sound_behind_it_is_mended_from_the_length_of_the_file() {
        let data = tempfile::tempdir().unwrap();
        let length = |seconds: f32| ((seconds * TARGET_RATE as f32) as u32 * 2).to_le_bytes();
        let sides = |dir: &Path| [dir.join("mic.wav"), dir.join("system.wav")];
        let zeros = recording(data.path(), "a-header-of-zeros", 3.0);
        let whole = std::fs::read(zeros.join("mic.wav")).unwrap();
        assert_eq!(whole.len(), 44 + 3 * 2 * TARGET_RATE as usize, "our header is 44 bytes long");
        spoil(&zeros.join("mic.wav"), 0, &[0; 44]);
        let nothing = recording(data.path(), "b-length-zero", 3.0);
        let little = recording(data.path(), "c-length-too-small", 9.0);
        let much = recording(data.path(), "d-length-too-big", 3.0);
        for (dir, says) in [(&nothing, 0.0), (&little, 1.5), (&much, 4.0)] {
            sides(dir).iter().for_each(|side| spoil(side, 40, &length(says)));
        }
        // The writer brings the header up to date every two seconds: a little more sound than it says is the usual case.
        let usual = recording(data.path(), "e-usual", 4.0);
        sides(&usual).iter().for_each(|side| spoil(side, 40, &length(3.0)));
        let usual_was = std::fs::read(usual.join("mic.wav")).unwrap();

        let mut done = recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));

        done.recovered.sort();
        assert_eq!(done.recovered, ["a-header-of-zeros", "b-length-zero", "c-length-too-small", "d-length-too-big", "e-usual"]);
        assert!(done.removed.is_empty());
        let mut waiting = DecisionFiles::in_dir(data.path()).load().items;
        waiting.sort_by_key(|d| d.dir().to_path_buf());
        assert_eq!(waiting.iter().map(|d| d.duration_ms).collect::<Vec<_>>(), [3000, 3000, 9000, 3000, 3000]);
        assert!(std::fs::read(zeros.join("mic.wav")).unwrap() == whole, "the header is the one it had, the sound is untouched");
        assert!(std::fs::read(usual.join("mic.wav")).unwrap() == usual_was, "a usual one is not written to");
    }

    #[test]
    fn a_mended_recording_keeps_its_date_and_waits_for_its_own_account_when_the_first_try_fails() {
        // The last write of a recording's file is its date, and tells whether somebody signed in since. Mending its header
        // is a write too: were the time not put back, a second try would take it for one of now, and of the account here.
        use crate::owner::{Owner, may_upload};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let server = "https://ledger.example.test";
        let made = Utc::now() - Duration::days(3);
        let cut = recording(dir, "three-days-old", 3.0);
        for side in ["mic.wav", "system.wav"] {
            spoil(&cut.join(side), 0, &[0; 44]);
            std::fs::File::options().write(true).open(cut.join(side)).unwrap().set_modified(made.into()).unwrap();
        }
        // Sara signed in after it was made, and nothing says whose it is.
        let sara = Owner::new(server, Some("sara@example.test"));
        sara.save(dir).unwrap();
        crate::settings::Settings { server_url: Some(server.into()), sign_in_id: Some("S-2".into()), ..Default::default() }.save(&dir.join("settings.json")).unwrap();
        // The first try cannot write its upload file: the names are taken.
        for file in ["recording.ogg", "recording.flac"] {
            std::fs::create_dir(cut.join(file)).unwrap();
        }
        assert_eq!(recover(dir, Utc::now(), &Mutex::new(())), Recovery::default());
        for file in ["recording.ogg", "recording.flac"] {
            std::fs::remove_dir(cut.join(file)).unwrap();
        }

        assert_eq!(recover(dir, Utc::now() + Duration::minutes(2), &Mutex::new(())).recovered, vec!["three-days-old".to_string()]);

        let waiting = DecisionFiles::in_dir(dir).load().items.remove(0);
        let ended = DateTime::parse_from_rfc3339(&waiting.ended_at).unwrap().with_timezone(&Utc);
        assert!((ended - made).num_seconds().abs() < 2, "its date is {ended}, it was made {made}");
        let owner = waiting.to_upload().owner.expect("whose it is can't be told");
        assert!(!owner.is_known() && !may_upload(Some(&owner), Some(&sara)));
    }

    #[test]
    fn a_header_that_names_another_format_is_not_believed_when_it_says_there_is_no_sound() {
        let data = tempfile::tempdir().unwrap();
        let rate_zero = recording(data.path(), "rate-zero", 6.0);
        let eight_bit = recording(data.path(), "eight-bit", 6.0);
        for side in ["mic.wav", "system.wav"] {
            spoil(&rate_zero.join(side), 24, &[0; 8]);
            spoil(&eight_bit.join(side), 28, &TARGET_RATE.to_le_bytes());
            spoil(&eight_bit.join(side), 32, &[1, 0, 8, 0]);
            for dir in [&rate_zero, &eight_bit] {
                spoil(&dir.join(side), 40, &[0; 4]);
            }
        }
        for _start in 0..2 {
            assert!(recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(())).removed.is_empty());
            assert!(rate_zero.join("mic.wav").is_file() && eight_bit.join("mic.wav").is_file());
        }
    }

    #[test]
    fn a_recording_a_crash_cut_short_comes_back_for_the_account_it_was_made_under() {
        // Security review: whose a recording is is written beside its audio (owner.json); one put back after a restart is
        // that account's, never the account signed in now. One from before the file waits as an account not known when
        // someone signed in after it started (account.json written since).
        use crate::owner::{Owner, RecordingOwner, may_upload};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let server = "https://ledger.example.test";
        let a = Owner::new(server, Some("ayesha@example.test"));
        let b = Owner::new(server, Some("sara@example.test"));
        // Sara is signed in now (sign-in "S-2"); account.json was written an hour ago.
        b.save(dir).unwrap();
        let an_hour_ago = std::time::SystemTime::now() - std::time::Duration::from_secs(3600);
        std::fs::File::options().write(true).open(paths::account(dir)).unwrap().set_modified(an_hour_ago).unwrap();
        crate::settings::Settings { server_url: Some(server.into()), sign_in_id: Some("S-2".into()), ..Default::default() }.save(&dir.join("settings.json")).unwrap();
        let ayesha_s = recording(dir, "ayesha-s", 3.0);
        RecordingOwner { owner: Some(a.clone()), sign_in: Some("S-1".into()) }.save(&ayesha_s).unwrap();
        let sara_s = recording(dir, "sara-s", 3.0);
        RecordingOwner { owner: Some(b.clone()), sign_in: Some("S-2".into()) }.save(&sara_s).unwrap();
        recording(dir, "older", 3.0);
        let owner_of = |name: &str| DecisionFiles::in_dir(dir).load().items.into_iter().find(|d| d.dir().ends_with(name)).unwrap().to_upload().owner;

        assert_eq!(recover(dir, Utc::now() + Duration::minutes(2), &Mutex::new(())).recovered.len(), 3);
        assert_eq!(owner_of("ayesha-s"), Some(a.clone()), "another sign-in's: it waits for Ayesha");
        assert!(!may_upload(owner_of("ayesha-s").as_ref(), Some(&b)));
        assert_eq!(owner_of("sara-s"), None, "this sign-in's: the account here's");
        assert_eq!(owner_of("older"), None, "no file, and nobody signed in since it started");

        // From before the file, with a sign-in since it started: whose it is can't be told, so it waits.
        recording(dir, "switched", 3.0);
        b.save(dir).unwrap();
        assert_eq!(recover(dir, Utc::now() + Duration::minutes(2), &Mutex::new(())).recovered, vec!["switched".to_string()]);
        let held = owner_of("switched").unwrap();
        assert!(!held.is_known() && !may_upload(Some(&held), Some(&b)));
        // The app keeps the file as each recording starts and in each hand-over, and puts recordings back under the
        // queue lock.
        let actions = include_str!("actions.rs").split("\n#[cfg(test)]\nmod ").next().unwrap();
        assert_eq!(actions.matches("bind_recording(&state, &info.client_ref);").count(), 2, "both starts");
        assert!(include_str!("lib.rs").contains("recovery::recover(&state.data_dir, chrono::Utc::now(), &state.queue_lock)"));
        assert!(actions.contains("crate::recovery::recover_now(&state.data_dir, &dir, Utc::now(), &state.queue_lock)"));
    }

    #[test]
    fn a_recording_whose_opus_encoding_stopped_the_app_is_recovered_as_flac() {
        // A release build aborts on a panic: the half-written Ogg and the marker are what such a crash leaves.
        let data = tempfile::tempdir().unwrap();
        let dir = recording(data.path(), "crashed", 3.0);
        std::fs::write(dir.join("recording.ogg"), b"OggS half written").unwrap();
        std::fs::write(opus_marker(&dir, "recording"), b"").unwrap();

        let done = recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));

        assert_eq!(done.recovered, vec!["crashed".to_string()]);
        assert_eq!(done.cut_short, vec!["crashed".to_string()], "the broken Ogg was not a finished file");
        assert!(!dir.join("recording.ogg").exists(), "the broken Ogg is gone");
        let waiting = DecisionFiles::in_dir(data.path()).load().items;
        assert_eq!(waiting[0].to_upload().primary, dir.join("recording.flac"), "straight to FLAC, never Opus again");
        assert!(claxon::FlacReader::open(dir.join("recording.flac")).is_ok());
    }

    #[test]
    fn a_recording_in_the_room_cut_short_comes_back_as_one_never_as_a_call() {
        use crate::audio::RecordingMode;
        let data = tempfile::tempdir().unwrap();
        let room = recording(data.path(), "in-the-room", 3.0);
        mark_in_person(&room);
        let call = recording(data.path(), "a-call", 3.0);
        recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));
        let waiting = DecisionFiles::in_dir(data.path()).load().items;
        let kept = waiting.iter().find(|d| d.dir() == room).expect("waits for Keep or Discard");
        assert_eq!((kept.mode, kept.source_app.as_str()), (RecordingMode::MicNote, crate::call_guard::IN_PERSON_SOURCE), "Record now's recording in the room");
        assert_eq!(kept.duration_ms, 3000);
        let upload = kept.to_upload();
        assert_eq!(upload.recording_mode.as_deref(), Some("in_person"), "created in person: its speakers told apart");
        assert_eq!((upload.primary, upload.primary_channels), (room.join("voice-note.ogg"), 1), "the microphone alone, as it was recorded");
        assert!(!room.join("recording.ogg").exists() && !room.join("recording.flac").exists(), "no call's two channels");
        // A call stays a call.
        let other = waiting.iter().find(|d| d.dir() == call).unwrap();
        assert_eq!(other.mode, RecordingMode::Call);
        assert_eq!(other.to_upload().recording_mode, None);
        // Its writer stopped while it ran: kept at once, the same way.
        let stopped = recording(data.path(), "stopped-in-the-room", 2.0);
        mark_in_person(&stopped);
        assert!(recover_now(data.path(), &stopped, Utc::now(), &Mutex::new(())));
        let waiting = DecisionFiles::in_dir(data.path()).load().items;
        let kept = waiting.iter().find(|d| d.dir() == stopped).unwrap();
        assert_eq!(kept.to_upload().recording_mode.as_deref(), Some("in_person"));
    }

    #[test]
    fn a_recording_cut_off_by_a_problem_is_kept_with_a_note_saying_so() {
        let data = tempfile::tempdir().unwrap();
        let dir = recording(data.path(), "cut-short", 3.0);
        recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));
        let waiting = DecisionFiles::in_dir(data.path()).load().items;
        // On its waiting row in the page's own words (English or Urdu), never as a line of English text.
        let row = serde_json::to_value(waiting[0].item()).unwrap();
        assert_eq!(row["recovered"], true, "on its waiting row");
        assert_eq!(row["firstLine"], serde_json::Value::Null);
        let notes = std::fs::read_to_string(dir.join("capture-notes.txt")).unwrap();
        assert!(notes.lines().any(|l| l == crate::overlay::pill_life::RECOVERED_NOTE), "in its folder's notes: {notes}");
    }

    #[test]
    fn a_recording_whose_writer_stopped_is_kept_at_once_never_lost() {
        let data = tempfile::tempdir().unwrap();
        let dir = recording(data.path(), "stopped", 3.0);
        std::fs::write(dir.join("capture-notes.txt"), "the system audio tap delivered no audio in 3 s\n").unwrap();
        assert!(recover_now(data.path(), &dir, Utc::now(), &Mutex::new(())), "kept now, without waiting a minute or for the next start");
        let waiting = DecisionFiles::in_dir(data.path()).load().items;
        assert_eq!(waiting.len(), 1);
        assert_eq!(waiting[0].duration_ms, 3000);
        assert!(waiting[0].is_recovered());
        let notes = std::fs::read_to_string(dir.join("capture-notes.txt")).unwrap();
        assert_eq!(notes.lines().collect::<Vec<_>>(), ["the system audio tap delivered no audio in 3 s", crate::overlay::pill_life::RECOVERED_NOTE], "added to what was there");
        assert!(!recover_now(data.path(), &dir, Utc::now(), &Mutex::new(())), "once");
        assert_eq!(recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(())), Recovery::default(), "the next start finds nothing new");
        let empty = recording(data.path(), "empty", 0.2);
        assert!(!recover_now(data.path(), &empty, Utc::now(), &Mutex::new(())) && !empty.exists(), "near nothing is removed, as at start");
    }

    #[test]
    fn a_skipped_call_is_not_taken_for_one_cut_short() {
        let data = tempfile::tempdir().unwrap();
        let dir = recording(data.path(), "skipped", 3.0);
        let now = Utc::now();
        let decision = PendingDecision::recovered(dir.clone(), dir.join("recording.flac"), dir.join("mic.wav"), dir.join("system.wav"), 3_000, now, now, now);
        let call = crate::skipped::SkippedCall { decision, reason: crate::skipped::SkipReason::NoSpeech, skipped_at: now };
        crate::skipped::SkippedFiles::in_dir(data.path()).add(call).unwrap();

        assert_eq!(recover(data.path(), now + Duration::minutes(2), &Mutex::new(())), Recovery::default());
        assert!(dir.join("mic.wav").is_file(), "its files wait for Restore");
        assert!(DecisionFiles::in_dir(data.path()).load().items.is_empty(), "it is not offered for Keep or Discard");
    }

    #[test]
    fn only_a_recording_stopped_in_the_middle_follows_after_a_call() {
        let data = tempfile::tempdir().unwrap();
        recording(data.path(), "cut-short", 3.0);
        let call = recording(data.path(), "finished-call", 3.0);
        std::fs::write(call.join("recording.flac"), b"fLaC").unwrap();
        let note = recording(data.path(), "finished-note", 3.0);
        std::fs::write(note.join("voice-note.flac"), b"fLaC").unwrap();

        let mut done = recover(data.path(), Utc::now() + Duration::minutes(2), &Mutex::new(()));
        done.recovered.sort();
        assert_eq!(done.recovered, ["cut-short", "finished-call", "finished-note"], "all of them wait in the Library");
        assert_eq!(done.cut_short, ["cut-short"], "one that already held its upload file is never kept by itself");
    }

    #[test]
    fn a_folder_marked_on_its_way_out_is_deleted_not_recovered() {
        let data = tempfile::tempdir().unwrap();
        let dir = recording(data.path(), "undone", 3.0);
        std::fs::write(dir.join("recording.flac"), b"fLaC").unwrap();
        // Undo marked it, then could not delete it; the marker of a folder that did go stayed behind.
        std::fs::write(leaving_marker(&dir).unwrap(), b"").unwrap();
        let stray = paths::recordings(data.path()).join(format!("gone{LEAVING}"));
        std::fs::write(&stray, b"").unwrap();

        let done = recover(data.path(), Utc::now(), &Mutex::new(()));
        assert_eq!(done.removed, vec!["undone".to_string()]);
        assert!(done.recovered.is_empty());
        assert!(!dir.exists());
        assert!(std::fs::read_dir(paths::recordings(data.path())).unwrap().next().is_none(), "no marker is left either");
        assert!(DecisionFiles::in_dir(data.path()).load().items.is_empty());
    }

    #[test]
    fn a_folder_deleted_at_once_leaves_no_marker() {
        let data = tempfile::tempdir().unwrap();
        let dir = recording(data.path(), "done", 1.0);
        delete_recording_folder(&dir);
        delete_recording_folder(&dir); // twice: nothing left to delete
        delete_recording_folder(Path::new(""));
        assert!(std::fs::read_dir(paths::recordings(data.path())).unwrap().next().is_none());
    }

    /// The case behind the marker: a virus scanner holds a file of a recording while Discard deletes it.
    #[cfg(windows)]
    #[test]
    fn a_discarded_recording_that_could_not_be_deleted_goes_at_the_next_start() {
        use std::os::windows::fs::OpenOptionsExt;
        let data = tempfile::tempdir().unwrap();
        let dir = recording(data.path(), "discarded", 3.0);
        std::fs::write(dir.join("recording.flac"), b"fLaC").unwrap();
        let now = Utc::now();
        let files = DecisionFiles::in_dir(data.path());
        files.add(PendingDecision::recovered(dir.clone(), dir.join("recording.flac"), dir.join("mic.wav"), dir.join("system.wav"), 3_000, now, now, now)).unwrap();

        let held = std::fs::OpenOptions::new().read(true).share_mode(0).open(dir.join("mic.wav")).unwrap();
        files.discard("discarded").unwrap();
        assert!(dir.join("mic.wav").is_file(), "it could not be deleted now");
        drop(held);

        let done = recover(data.path(), now + Duration::minutes(2), &Mutex::new(()));
        assert_eq!(done.removed, vec!["discarded".to_string()]);
        assert!(done.recovered.is_empty(), "never offered again, nor uploaded under Keep automatically");
        assert!(!dir.exists());
        assert!(std::fs::read_dir(paths::recordings(data.path())).unwrap().next().is_none());
    }
}
