//! Get ready's voice notes (V23-22): the microphone goes to a temporary WAV file on this computer while the person speaks
//! (click to start, Send to stop, at most the server's `voice_seconds`), which is uploaded to the prep and deleted at
//! once: when it is sent, when the upload fails and on Cancel. A quick question's spoken answer is sent for its words
//! alone (`voice-words`, 1.10.2): nothing is added to the prep. Nothing of a note stays on this computer; the server
//! reads it and deletes its own copy when its request ends (docs/API_ASSIST.md "Get ready").

use std::fs::File;
use std::future::Future;
use std::io::BufWriter;
use std::path::{Path, PathBuf};
use std::sync::atomic::{AtomicBool, AtomicU32, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use tauri::{AppHandle, Emitter, Manager};

use crate::audio::types::TARGET_RATE;
use crate::error::{AppError, AppResult};

/// A note's temporary file: deleted when dropped, however the note ends (sent, failed, cancelled, the main window
/// closed). A file left by a crash or a forced quit, when nothing is dropped, is deleted at the next start
/// ([`sweep_leftovers`]).
pub struct TempAudio(PathBuf);

/// How a note's temporary file is named: `echoledger-voice-<uuid>.wav`. EchoLedger Test's (package.rs) begin with its own,
/// since each app deletes what begins with its own at its start and both write into the same folder.
const FILE_PREFIX: &str = if crate::package::TEST_APP { "echoledger-test-voice-" } else { "echoledger-voice-" };

impl TempAudio {
    /// A new file name in `dir` (nothing is written yet).
    pub fn new_in(dir: &Path) -> Self {
        TempAudio(dir.join(format!("{FILE_PREFIX}{}.wav", uuid::Uuid::new_v4().simple())))
    }

    pub fn path(&self) -> &Path {
        &self.0
    }
}

impl Drop for TempAudio {
    fn drop(&mut self) {
        let _ = std::fs::remove_file(&self.0);
    }
}

/// A note being written: 16 kHz mono 16-bit, as the capture gives the microphone.
pub struct NoteWriter {
    wav: Option<hound::WavWriter<BufWriter<File>>>,
    file: TempAudio,
    samples: u64,
    max_samples: u64,
}

impl NoteWriter {
    /// Starts the note's file; it takes at most `longest` of sound.
    pub fn create(file: TempAudio, longest: Duration) -> AppResult<Self> {
        let spec = hound::WavSpec { channels: 1, sample_rate: TARGET_RATE, bits_per_sample: 16, sample_format: hound::SampleFormat::Int };
        let wav = hound::WavWriter::create(file.path(), spec).map_err(|e| AppError::Audio(e.to_string()))?;
        Ok(NoteWriter { wav: Some(wav), file, samples: 0, max_samples: (longest.as_secs_f64() * f64::from(TARGET_RATE)) as u64 })
    }

    /// Appends little-endian 16-bit samples; false once the note is at its longest (what comes after is left out).
    pub fn push(&mut self, pcm: &[u8]) -> bool {
        let Some(wav) = self.wav.as_mut() else { return false };
        for pair in pcm.as_chunks::<2>().0 {
            if self.samples >= self.max_samples {
                return false;
            }
            if wav.write_sample(i16::from_le_bytes(*pair)).is_err() {
                return false;
            }
            self.samples += 1;
        }
        self.samples < self.max_samples
    }

    /// How long the note is so far.
    pub fn length(&self) -> Duration {
        Duration::from_secs_f64(self.samples as f64 / f64::from(TARGET_RATE))
    }

    /// The note is done: its file, ready to send (still deleted when dropped).
    pub fn finish(mut self) -> AppResult<TempAudio> {
        if let Some(wav) = self.wav.take() {
            wav.finalize().map_err(|e| AppError::Audio(e.to_string()))?;
        }
        Ok(std::mem::replace(&mut self.file, TempAudio(PathBuf::new())))
    }
}

/// Sends a finished note with `upload`; its file is deleted before the answer is known, so it is gone whatever the
/// answer (an upload that fails is said, and the note is not kept).
pub async fn send<T, F, Fut>(file: TempAudio, upload: F) -> AppResult<T>
where
    F: FnOnce(Vec<u8>) -> Fut,
    Fut: Future<Output = AppResult<T>>,
{
    let bytes = tokio::fs::read(file.path()).await;
    drop(file);
    upload(bytes?).await
}

/// Deletes the notes' temporary files a crash or a forced quit left in `dir` (at start, before any note records): only
/// this app's own names, nothing else in the folder. Returns how many went.
pub fn sweep_leftovers(dir: &Path) -> usize {
    let Ok(entries) = std::fs::read_dir(dir) else { return 0 };
    entries
        .flatten()
        .filter(|e| e.file_name().to_str().is_some_and(|n| n.starts_with(FILE_PREFIX) && n.ends_with(".wav")))
        .filter(|e| e.file_type().is_ok_and(|t| t.is_file()))
        .filter(|e| std::fs::remove_file(e.path()).is_ok())
        .count()
}

/// The longest a note runs when the server named no length: only a guard for this computer's disk, never said; the
/// server refuses a note longer than its own (`voice_too_long`).
pub const GUARD: Duration = Duration::from_secs(600);

/// How long a note may run (pure): the server's `voice_seconds`, never past [`GUARD`]; [`GUARD`] when it named none.
pub fn longest(longest_secs: Option<u64>) -> Duration {
    longest_secs.filter(|s| *s > 0).map_or(GUARD, |s| Duration::from_secs(s).min(GUARD))
}

/// A note the microphone is writing now: one at a time, held until it is sent or cancelled, and cancelled when the main
/// window that started it is destroyed (`lib.rs` `on_window_event`), so the microphone never stays on without its page.
struct Recording {
    mic: crate::audio::MicStream,
    writer: tauri::async_runtime::JoinHandle<AppResult<TempAudio>>,
    stopped: Arc<AtomicBool>,
}

static CURRENT: Mutex<Option<Recording>> = Mutex::new(None);

/// The level of the microphone (0-1) ten times a second while a note records, for its meter (to the main window only).
pub const LEVEL_EVENT: &str = "voice_note:level";
/// The note reached its longest: the main window sends it by itself.
pub const FULL_EVENT: &str = "voice_note:full";

/// Whether a note records now.
pub fn recording() -> bool {
    CURRENT.lock().unwrap_or_else(|p| p.into_inner()).is_some()
}

/// Starts a note: the microphone to a temporary file, for at most `longest_secs` (the server's `voice_seconds`). A note
/// already recording is cancelled first.
pub fn start(app: &AppHandle, longest_secs: Option<u64>) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if state.permissions_now().microphone == crate::permissions::Access::Denied {
        return Err(AppError::coded("microphone_off", serde_json::json!({"text": crate::words::tr(crate::permissions::NO_DICTATION)})));
    }
    cancel();
    let longest = longest(longest_secs);
    let mut writer = NoteWriter::create(TempAudio::new_in(&std::env::temp_dir()), longest)?;
    let (sink, mut pcm) = tokio::sync::mpsc::unbounded_channel::<Vec<u8>>();
    let level = Arc::new(AtomicU32::new(0));
    let mic = crate::audio::MicStream::start_with_level(sink, level.clone())?;
    let stopped = Arc::new(AtomicBool::new(false));
    let (full_app, full_stop) = (app.clone(), stopped.clone());
    let writer = tauri::async_runtime::spawn(async move {
        let mut told = false;
        while let Some(bytes) = pcm.recv().await {
            if !writer.push(&bytes) && !told {
                // At its longest: the window sends it (what the microphone says after is left out).
                told = true;
                let _ = full_app.emit_to(crate::lifecycle::MAIN, FULL_EVENT, writer.length().as_secs());
            }
            if full_stop.load(Ordering::SeqCst) {
                break;
            }
        }
        writer.finish()
    });
    let (meter_app, meter_stop) = (app.clone(), stopped.clone());
    tauri::async_runtime::spawn(async move {
        let since = Instant::now();
        while !meter_stop.load(Ordering::SeqCst) {
            let _ = meter_app.emit_to(crate::lifecycle::MAIN, LEVEL_EVENT, serde_json::json!({"level": f32::from_bits(level.load(Ordering::Relaxed)), "seconds": since.elapsed().as_secs()}));
            tokio::time::sleep(Duration::from_millis(100)).await;
        }
    });
    *CURRENT.lock().unwrap_or_else(|p| p.into_inner()) = Some(Recording { mic, writer, stopped });
    Ok(())
}

/// Stops the microphone and finishes the note's file.
async fn stop(recording: Recording) -> AppResult<TempAudio> {
    let Recording { mic, writer, stopped } = recording;
    mic.stop();
    stopped.store(true, Ordering::SeqCst);
    writer.await.map_err(|_| AppError::Audio("the voice note could not be finished".into()))?
}

/// Send: the note stops, goes to the prep's box (`section`) and its file is deleted. Its words come back in the bubble.
pub async fn send_to(app: &AppHandle, prep_id: &str, section: &str) -> AppResult<crate::net::models::PrepItem> {
    if !super::live::valid_id(prep_id) || !super::prep::section_ok(section) {
        cancel();
        return Err(AppError::msg("That box can't be found."));
    }
    let recording = CURRENT.lock().unwrap_or_else(|p| p.into_inner()).take().ok_or_else(|| AppError::msg("No voice note is recording."))?;
    let file = stop(recording).await?;
    let api = app.state::<crate::AppState>().api()?;
    send(file, |audio| async move { api.assist_prep_item_voice(prep_id, section, audio).await }).await
}

/// Send for its words: the note stops, its words come back for a field (a quick question's answer, `voice-words`) and
/// its file is deleted. Nothing is added to the prep.
pub async fn words_for(app: &AppHandle, prep_id: &str) -> AppResult<String> {
    if !super::live::valid_id(prep_id) {
        cancel();
        return Err(AppError::msg("That prep can't be found."));
    }
    let recording = CURRENT.lock().unwrap_or_else(|p| p.into_inner()).take().ok_or_else(|| AppError::msg("No voice note is recording."))?;
    let file = stop(recording).await?;
    let api = app.state::<crate::AppState>().api()?;
    send(file, |audio| async move { api.assist_prep_voice_words(prep_id, audio).await }).await
}

/// Cancel: the note stops and its file is deleted; nothing is sent.
pub fn cancel() {
    let Some(recording) = CURRENT.lock().unwrap_or_else(|p| p.into_inner()).take() else { return };
    tauri::async_runtime::spawn(async move {
        drop(stop(recording).await);
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    fn note(dir: &Path, seconds: f64) -> TempAudio {
        let mut writer = NoteWriter::create(TempAudio::new_in(dir), Duration::from_secs(180)).unwrap();
        let samples = (seconds * f64::from(TARGET_RATE)) as usize;
        let pcm: Vec<u8> = (0..samples).flat_map(|i| ((i % 200) as i16 * 50).to_le_bytes()).collect();
        assert!(writer.push(&pcm));
        writer.finish().unwrap()
    }

    #[tokio::test]
    async fn a_sent_note_s_file_is_gone_and_the_server_gets_a_wav() {
        let dir = tempfile::tempdir().unwrap();
        let file = note(dir.path(), 0.5);
        let path = file.path().to_path_buf();
        assert!(path.exists());
        let sent = send(file, |audio| async move {
            assert_eq!(&audio[..4], b"RIFF");
            assert_eq!(&audio[8..12], b"WAVE");
            Ok(audio.len())
        })
        .await
        .unwrap();
        assert!(sent > 16_000, "half a second of 16 kHz 16-bit sound");
        assert!(!path.exists(), "deleted after the upload");
    }

    #[tokio::test]
    async fn a_note_whose_upload_fails_is_deleted_too() {
        let dir = tempfile::tempdir().unwrap();
        let file = note(dir.path(), 0.2);
        let path = file.path().to_path_buf();
        let failed: AppResult<()> = send(file, |_| async { Err(AppError::Network("offline".into())) }).await;
        assert!(failed.is_err());
        assert!(!path.exists(), "deleted after a failed upload");
        assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 0, "nothing of it left");
    }

    #[test]
    fn a_cancelled_note_is_deleted_whether_or_not_it_was_finished() {
        let dir = tempfile::tempdir().unwrap();
        // Cancelled while it records.
        let mut writer = NoteWriter::create(TempAudio::new_in(dir.path()), Duration::from_secs(180)).unwrap();
        writer.push(&[0, 0, 1, 0]);
        let path = writer.file.path().to_path_buf();
        assert!(path.exists());
        drop(writer);
        assert!(!path.exists(), "deleted on Cancel while recording");
        // Cancelled once finished (Cancel after the microphone stopped).
        let file = note(dir.path(), 0.1);
        let path = file.path().to_path_buf();
        drop(file);
        assert!(!path.exists());
        assert_eq!(std::fs::read_dir(dir.path()).unwrap().count(), 0);
    }

    #[test]
    fn a_note_stops_at_the_server_s_longest() {
        let dir = tempfile::tempdir().unwrap();
        let mut writer = NoteWriter::create(TempAudio::new_in(dir.path()), Duration::from_secs(1)).unwrap();
        let second: Vec<u8> = vec![0; TARGET_RATE as usize * 2];
        assert!(!writer.push(&second), "a full second is its longest");
        assert!(!writer.push(&[1, 0]), "nothing after it");
        assert_eq!(writer.length(), Duration::from_secs(1));
        let file = writer.finish().unwrap();
        let reader = hound::WavReader::open(file.path()).unwrap();
        assert_eq!(reader.duration(), TARGET_RATE);
        assert_eq!(reader.spec().sample_rate, TARGET_RATE);
    }

    #[test]
    fn with_no_length_from_the_server_a_note_keeps_to_the_disk_guard_only() {
        assert_eq!(GUARD, Duration::from_secs(600));
        assert_eq!(longest(None), GUARD);
        assert_eq!(longest(Some(0)), GUARD, "a zero is no length");
        assert_eq!(longest(Some(180)), Duration::from_secs(180), "the server's own");
        assert_eq!(longest(Some(3_600)), GUARD, "never past the guard");
    }

    #[test]
    fn a_start_deletes_the_notes_a_crash_left_and_nothing_else() {
        let dir = tempfile::tempdir().unwrap();
        // A note's file as a crash leaves it (nothing dropped it).
        let left = dir.path().join(format!("{FILE_PREFIX}0123456789abcdef.wav"));
        std::fs::write(&left, b"RIFF").unwrap();
        for other in ["echoledger-voice-notes.txt", "my-voice-1.wav", "recording.wav"] {
            std::fs::write(dir.path().join(other), b"x").unwrap();
        }
        std::fs::create_dir(dir.path().join("echoledger-voice-folder.wav")).unwrap();
        assert_eq!(sweep_leftovers(dir.path()), 1);
        assert!(!left.exists(), "the note's file is gone");
        let mut kept: Vec<String> = std::fs::read_dir(dir.path()).unwrap().flatten().map(|e| e.file_name().into_string().unwrap()).collect();
        kept.sort();
        assert_eq!(kept, ["echoledger-voice-folder.wav", "echoledger-voice-notes.txt", "my-voice-1.wav", "recording.wav"]);
        assert_eq!(sweep_leftovers(&dir.path().join("missing")), 0, "a folder that isn't there");
    }
}
