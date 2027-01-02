//! Resumable chunked uploads (docs/API.md "Sessions, recordings, uploads"). Finished recordings are queued on disk
//! (`uploads.json`) so they survive restarts and network loss; a worker drains the queue. Local audio is deleted
//! only once the server reports every artifact `ready` (A6.DR8). Streaming usage reports (`usage.json`) and
//! server sessions to delete (`discards.json`) are queued next to it.

use std::collections::BTreeMap;
use std::io::{Read, Seek, SeekFrom};
use std::path::{Path, PathBuf};
use std::sync::{Arc, OnceLock};
use std::time::{Duration, Instant};

use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};

use super::api::ApiClient;
use super::models::{
    ArtifactDto, CallerDto, CreateSessionRequest, CreateSessionResponse, DeviceTranscript, FinishSessionRequest, LanguageMarkDto, LibraryItem, MarkerDto,
    PauseDto, RecordingUpload, SegmentDto, ServerConfig, UsageDto, UsageReport,
};
use crate::error::{AppError, AppResult};

/// `PendingUpload::state` values (the `UploadState` union of the UI).
pub mod states {
    pub const QUEUED: &str = "queued";
    pub const UPLOADING: &str = "uploading";
    pub const VERIFYING: &str = "verifying";
    pub const FAILED: &str = "failed";
    /// Kept on this computer because the person's storage is full (contract 2.0.0-al): never a failure, never sent in a
    /// loop; it goes again by itself once the storage has room (`crate::storage::to_resume`).
    pub const STORAGE_FULL: &str = "storage_full";
}

/// Shown when the server rejected the assembled file twice (one automatic full restart, A5/DR8).
pub const UNVERIFIABLE: &str = "The server could not verify this upload.";
/// Why an upload stopped whose recording was deleted at the server before all of its sound was there: the sound is only
/// here then, so it stays, and Try again sends it as a new recording (`PendingUpload::start_anew`). Kept in English; its
/// row says it in the window's language.
pub const DELETED_THERE: &str = "This recording was deleted. Press Try again to upload it.";
/// Why an upload stopped whose files the server doesn't name, all or some of them, and which doesn't go up again by
/// itself: the server may have had it whole once, doesn't know it any more, or answers so for the new recording too. The
/// sound here stays, and Try again sends it. Kept in English, as the one above.
pub const NOT_THERE: &str = "The server doesn't have all of its audio. Press Try again to upload it.";

/// Sample rate of every file the recorder writes.
const RECORDED_RATE: u32 = 16_000;
/// `Retry-After` when a 429 arrives without one, and the longest wait honoured (docs/API.md "Conventions").
const DEFAULT_RETRY_AFTER_SECS: u64 = 5;
const MAX_RETRY_AFTER_SECS: u64 = 300;
/// Rate-limit waits do not consume a retry, but are bounded so a misbehaving server cannot hold the worker for ever.
const MAX_RATE_LIMIT_WAITS: u32 = 20;
/// Transient failures of one chunk are retried this often, after 2, 4 and 8 s.
const MAX_CHUNK_RETRIES: u32 = 3;
/// `422 upload_incomplete` answers handled per recording before giving up for this cycle.
const MAX_INCOMPLETE_ROUNDS: u32 = 2;
/// The longest recording the server accepts (docs/API.md: `duration_ms` 0-86 400 000).
const MAX_DURATION_MS: u64 = 86_400_000;

fn queued_state() -> String {
    states::QUEUED.to_string()
}

/// Last known server state of one upload slot, kept so a `verifying` item is checked without creating the
/// session again or hashing its files.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct UploadSlot {
    pub id: String,
    pub role: String,
    pub status: String,
    #[serde(default)]
    pub chunk_size_bytes: u64,
}

impl From<&RecordingUpload> for UploadSlot {
    fn from(r: &RecordingUpload) -> Self {
        Self { id: r.id.clone(), role: r.role.clone(), status: r.upload.status.clone(), chunk_size_bytes: r.upload.chunk_size_bytes }
    }
}

#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct PendingUpload {
    pub client_ref: String,
    pub source_app: String,
    pub client_id: Option<String>,
    /// The project a person picked for this recording (Record here, an import's window, the card after a call); none when the
    /// computer filed it by itself. Kept beside `client_id`, so one that is filed elsewhere since isn't taken for picked.
    #[serde(default)]
    pub picked_client: Option<String>,
    /// A person picked "No project" for it on its card: no caller and no rule may file it then. One that an older app left here
    /// doesn't know, and counts as not picked.
    #[serde(default)]
    pub picked_none: bool,
    pub started_at: String,
    pub ended_at: String,
    pub duration_ms: u64,
    pub dir: PathBuf,
    pub primary: PathBuf,
    pub primary_channels: u16,
    pub mic_wav: Option<PathBuf>,
    pub system_wav: Option<PathBuf>,
    /// Live caption segments captured during the session (uploaded as the `live` transcript).
    #[serde(default)]
    pub live_segments: Vec<SegmentDto>,
    #[serde(default)]
    pub live_provider: Option<String>,
    #[serde(default)]
    pub attempts: u32,
    #[serde(default)]
    pub last_error: Option<String>,
    /// Open session created for live captions (v1.1): the upload finishes it instead of creating a new one.
    #[serde(default)]
    pub server_session_id: Option<String>,
    #[serde(default)]
    pub title: Option<String>,
    /// `queued` | `uploading` | `verifying` | `failed` | `storage_full` (see [`states`]).
    #[serde(default = "queued_state")]
    pub state: String,
    /// Full re-uploads after the server failed to verify the file (at most one automatically).
    #[serde(default)]
    pub full_restarts: u8,
    /// The session this item created or finished on the server, once known.
    #[serde(default)]
    pub created_session_id: Option<String>,
    #[serde(default)]
    pub slots: Vec<UploadSlot>,
    /// Bookmarks and pause gaps of the recording (since v1.1), sent with the create or finish call.
    #[serde(default)]
    pub markers: Vec<MarkerDto>,
    #[serde(default)]
    pub pauses: Vec<PauseDto>,
    /// Language chip changes during the recording (since v1.2).
    #[serde(default)]
    pub language_marks: Vec<LanguageMarkDto>,
    /// Who the recording was with (since v1.2), sent with the create or finish call.
    #[serde(default)]
    pub caller: Option<CallerDto>,
    /// Transcription language of the recording (none = automatic), sent when the session is created.
    #[serde(default)]
    pub language: Option<String>,
    /// A file brought in with Import or a drop (since v1.4): created with `skip_duplicate`, shown with its progress.
    #[serde(default)]
    pub imported: bool,
    /// SHA-256 of an imported file, so the same file is not queued twice.
    #[serde(default)]
    pub sha256: Option<String>,
    /// How long an imported file's sound is, as its header says (0: it doesn't): for its row in the window only, which
    /// tells from it when it will be ready. `duration_ms` stays 0 for an import, and the server is told what it always was.
    #[serde(default)]
    pub sound_ms: u64,
    /// Percent of the current file's chunks the server holds, while it uploads.
    #[serde(default)]
    pub progress: Option<u8>,
    /// The account it was made under, once another account signed in here (since v1.5, `owner`); none = the account
    /// this computer signs in as.
    #[serde(default)]
    pub owner: Option<crate::owner::Owner>,
    /// Recovered after a restart (since v1.3): its session is remembered as recovered once the server has it
    /// (`crate::recovered`), so the mark outlives "Recovered recording" as its title.
    #[serde(default)]
    pub recovered: bool,
    /// Transcribed once uploaded (contract 1.8.0-e); false: "Save audio", uploaded as audio only. Items queued before
    /// it existed are transcribed, as they always were.
    #[serde(default = "transcribe_default")]
    pub transcribe: bool,
    /// "in_person" for Record now's recording in the room (contract 2.0.0-ag, `call_guard::recording_mode`), sent when
    /// the session is created; none for anything else.
    #[serde(default)]
    pub recording_mode: Option<String>,
    /// When the storage was first full for it (RFC 3339): kept when it goes again and is held once more, so the days it
    /// waited count from the first time.
    #[serde(default)]
    pub storage_full_at: Option<String>,
    /// How many days the plan keeps it here while the storage is full, as the refusal said (else the storage's answer
    /// then): its row and its notifications count against these.
    #[serde(default)]
    pub storage_full_days: Option<u32>,
    /// The last safety-net notification about it (`crate::storage::stage_due`): each goes once, across restarts.
    #[serde(default)]
    pub storage_stage: u8,
    /// Its row says [`DELETED_THERE`] or [`NOT_THERE`], or said so until the person tried again: when nothing changed at
    /// the server, it goes as a new recording.
    #[serde(default)]
    pub deleted_there: bool,
}

fn transcribe_default() -> bool {
    true
}

impl Default for PendingUpload {
    fn default() -> Self {
        Self {
            client_ref: String::new(),
            source_app: String::new(),
            client_id: None,
            picked_client: None,
            picked_none: false,
            started_at: String::new(),
            ended_at: String::new(),
            duration_ms: 0,
            dir: PathBuf::new(),
            primary: PathBuf::new(),
            primary_channels: 1,
            mic_wav: None,
            system_wav: None,
            live_segments: vec![],
            live_provider: None,
            attempts: 0,
            last_error: None,
            server_session_id: None,
            title: None,
            state: queued_state(),
            full_restarts: 0,
            created_session_id: None,
            slots: vec![],
            markers: vec![],
            pauses: vec![],
            language_marks: vec![],
            caller: None,
            language: None,
            imported: false,
            sha256: None,
            sound_ms: 0,
            progress: None,
            owner: None,
            recovered: false,
            transcribe: true,
            recording_mode: None,
            storage_full_at: None,
            storage_full_days: None,
            storage_stage: 0,
            deleted_there: false,
        }
    }
}

impl PendingUpload {
    /// Stable id of the queue entry: the name of its recording folder (the `client_ref` may change when a lost
    /// open session forces a new one).
    pub fn id(&self) -> String {
        self.dir
            .file_name()
            .and_then(|n| n.to_str())
            .filter(|n| !n.is_empty())
            .map(str::to_string)
            .unwrap_or_else(|| self.client_ref.clone())
    }

    /// What the server is told of its project (`client_picked`).
    fn is_picked(&self) -> bool {
        (self.client_id.is_none() && self.picked_none) || crate::audio::is_picked(self.client_id.as_deref(), self.picked_client.as_deref())
    }

    pub fn is_failed(&self) -> bool {
        self.state == states::FAILED
    }

    /// Kept here because the storage is full.
    pub fn is_storage_full(&self) -> bool {
        self.state == states::STORAGE_FULL
    }

    /// The server session to delete when the item is discarded.
    pub fn server_session(&self) -> Option<String> {
        self.server_session_id.clone().or_else(|| self.created_session_id.clone())
    }

    /// The session its files went to.
    fn sent_to(&self) -> String {
        self.created_session_id.clone().or_else(|| self.server_session_id.clone()).unwrap_or_default()
    }

    /// The server had all of its sound when it last told its files.
    fn is_whole_there(&self) -> bool {
        !self.slots.is_empty() && self.slots.iter().all(|s| s.status == "ready")
    }

    /// Its files as this answer tells them: each one it names that is here, then the ones it doesn't name of those its
    /// session was made with (`declared`, as long as this item has no record of them). These have no id and no status, so
    /// they never count as there.
    fn files_told(&self, declared: &[ArtifactDto], answer: &CreateSessionResponse) -> Vec<UploadSlot> {
        let known = self.created_session_id.as_ref() == Some(&answer.session.id) && !self.slots.is_empty();
        let made_with: Vec<&str> = if known { self.slots.iter().map(|s| s.role.as_str()).collect() } else { declared.iter().map(|a| a.role.as_str()).collect() };
        let named = answer.recordings.iter().filter(|r| self.file_for(&r.role).is_some()).map(UploadSlot::from);
        let missing = made_with.into_iter().filter(|role| !answer.recordings.iter().any(|r| r.role == *role));
        named.chain(missing.map(|role| UploadSlot { role: role.into(), ..UploadSlot::default() })).collect()
    }

    /// Whether the server may have had all of its sound once, by an answer that doesn't name every file. An upload that
    /// stood still until the server dropped its files is "failed" there, without a transcript; whatever else it says is
    /// the sign of a recording it had whole, whose sound was cleaned up since.
    fn may_have_been_whole(&self, session: &LibraryItem) -> bool {
        let told = |key: &str| session.rest.get(key).filter(|v| !v.is_null());
        let all_taken = !self.slots.is_empty() && self.slots.iter().all(|s| matches!(s.status.as_str(), "ready" | "assembling"));
        all_taken
            || told("audio_deleted_at").is_some()
            || told("transcript").and_then(|t| t.get("final_status")).is_some_and(|s| !s.is_null())
            || !matches!(told("status").and_then(|s| s.as_str()), Some("recording" | "uploading" | "failed"))
    }

    /// A recording the server has not seen: nothing ties it to the one it had there.
    fn start_anew(&mut self) {
        self.client_ref = uuid::Uuid::new_v4().to_string();
        self.server_session_id = None;
        self.created_session_id = None;
        self.slots.clear();
        self.deleted_there = false;
    }

    fn file_for(&self, role: &str) -> Option<PathBuf> {
        match role {
            "primary" => Some(self.primary.clone()),
            "channel_1" => self.mic_wav.clone(),
            "channel_2" => self.system_wav.clone(),
            _ => None,
        }
    }
}

/// One row of the upload queue for the UI (`upload_list`, `uploads:changed`).
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct UploadItem {
    pub id: String,
    pub source_app: String,
    pub title: Option<String>,
    pub started_at: String,
    pub duration_ms: u64,
    pub state: String,
    pub last_error: Option<String>,
    pub attempts: u32,
    /// An imported file: the Library lists it while it uploads, and cancelling it loses nothing.
    pub imported: bool,
    /// Percent sent while `uploading`.
    pub progress: Option<u8>,
    /// The account it waits for, when it was made while another account was signed in here (v1.5).
    pub held_for: Option<String>,
    /// Made on this computer in a sign-in of this server whose account was never read: the Library offers to add it to
    /// the account signed in here (the claim step, `owner::claimable`).
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    pub claimable: bool,
    /// Its recording on the server, once one was made (UX-08: Activity's group of uploads that didn't finish lists it).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub session_id: Option<String>,
    /// "in_person" for Record now's recording in the room (REC-02), so its row says Recording, not a call.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub recording_mode: Option<String>,
    /// The project it goes into, so the project's open page lists it while it uploads, as the Library does.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub client_id: Option<String>,
    /// Kept here since then because the storage is full (`storage_full`): the row says so, and asks to free up space
    /// once it waited longer than the plan's days.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub storage_full_at: Option<String>,
    /// The plan's days for it while the storage is full (`storage_full_days`).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub storage_full_days: Option<u32>,
}

impl From<&PendingUpload> for UploadItem {
    fn from(p: &PendingUpload) -> Self {
        Self {
            id: p.id(),
            source_app: p.source_app.clone(),
            title: p.title.clone(),
            started_at: p.started_at.clone(),
            duration_ms: if p.duration_ms > 0 { p.duration_ms } else { p.sound_ms },
            state: p.state.clone(),
            last_error: p.last_error.as_deref().map(crate::words::tr),
            attempts: p.attempts,
            imported: p.imported,
            progress: p.progress,
            held_for: None,
            claimable: false,
            session_id: p.server_session(),
            recording_mode: p.recording_mode.clone(),
            client_id: p.client_id.clone(),
            storage_full_at: p.storage_full_at.clone(),
            storage_full_days: p.storage_full_days,
        }
    }
}

/// How an upload attempt ended.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum UploadOutcome {
    /// Every artifact is `ready` on the server: the local audio may go.
    Ready { session_id: String },
    /// Sent, but the server is still assembling: keep the audio and check again next cycle.
    Verifying { session_id: String },
    /// The session was deleted on the server, which says so itself (a tombstone): nothing more is sent to it.
    Deleted { session_id: String },
    /// An imported file the Library already holds (`409 duplicate_recording`): nothing was stored, nothing to retry.
    Duplicate,
}

impl UploadOutcome {
    /// The server session; empty for a duplicate, which created none.
    pub fn session_id(&self) -> &str {
        match self {
            Self::Ready { session_id } | Self::Verifying { session_id } | Self::Deleted { session_id } => session_id,
            Self::Duplicate => "",
        }
    }
}

/// Polling after `complete` (docs/API.md: every 5 s for up to 2 minutes, then on the next upload cycle).
#[derive(Clone, Copy, Debug)]
pub struct UploadTiming {
    pub poll_every: Duration,
    pub poll_for: Duration,
}

impl Default for UploadTiming {
    fn default() -> Self {
        Self { poll_every: Duration::from_secs(5), poll_for: Duration::from_secs(120) }
    }
}

/// What the queue does with an item after an upload attempt.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum AfterAttempt {
    /// Remove the item and delete its local audio: every artifact is `ready`, or was before the session was deleted.
    Remove,
    /// Keep the item (and its audio) in the state set on it.
    Keep,
}

/// Applies an attempt's result to the queue entry (pure; the worker stores the item or removes it). The local audio
/// only goes once the server holds a verified copy (A6.DR8). One deleted there before that stays: the server erases an
/// upload that isn't finished at once, so the sound here is all there is of it.
pub fn after_attempt(item: &mut PendingUpload, was_verifying: bool, result: &AppResult<UploadOutcome>) -> AfterAttempt {
    let resume = if was_verifying { states::VERIFYING } else { states::QUEUED };
    match result {
        Ok(UploadOutcome::Deleted { .. }) if item.is_whole_there() => return AfterAttempt::Remove,
        // The person tried again after its row said so, and it is still deleted there.
        Ok(UploadOutcome::Deleted { .. }) if item.deleted_there => {
            item.start_anew();
            item.state = queued_state();
            item.last_error = None;
        }
        Ok(UploadOutcome::Deleted { .. }) => {
            item.state = states::FAILED.into();
            item.last_error = Some(DELETED_THERE.into());
            item.deleted_there = true;
        }
        Ok(UploadOutcome::Ready { .. } | UploadOutcome::Duplicate) => return AfterAttempt::Remove,
        Ok(UploadOutcome::Verifying { .. }) => {
            item.state = states::VERIFYING.into();
            item.last_error = None;
        }
        Err(AppError::NotPaired) => item.state = resume.into(),
        // The person's storage is full (contract 2.0.0-al): the recording stays here and waits for room, not a try and
        // not a failure; it goes again by itself once the storage has room.
        Err(e) if e.is_storage_full() => {
            item.state = states::STORAGE_FULL.into();
            item.storage_full_at.get_or_insert_with(|| chrono::Utc::now().to_rfc3339());
            item.last_error = None;
        }
        // Maintenance or a refused version (v1.6, P2.7): the item waits as it is; nothing failed, no attempt counts.
        Err(e) if e.hold().is_some() => {
            item.state = resume.into();
            item.last_error = None;
        }
        Err(e) => {
            item.attempts += 1;
            item.last_error = Some(e.to_string());
            item.state = if is_final_failure(e) { states::FAILED } else { resume }.into();
            item.deleted_there |= matches!(e, AppError::Message(m) if m == NOT_THERE);
        }
    }
    AfterAttempt::Keep
}

/// Deletes an item's recording folder (what cannot be deleted now goes at the next start, `recovery`).
pub fn delete_local_audio(item: &PendingUpload) {
    crate::recovery::delete_recording_folder(&item.dir);
}

/// Errors after which the worker stops retrying the item on its own and shows it as failed with Retry.
pub fn is_final_failure(e: &AppError) -> bool {
    match e {
        AppError::NotPaired => false, // the whole queue waits for pairing, the item itself is fine
        e if e.is_storage_full() => false, // kept here until the storage has room
        AppError::Message(m) => m == UNVERIFIABLE || m == NOT_THERE,
        AppError::Io(io) => io.kind() == std::io::ErrorKind::NotFound, // the audio file is gone
        other => other.is_permanent(),
    }
}

/// (offset, length) of every chunk for a file of `size` bytes (pure).
pub fn plan_chunks(size: u64, chunk: u64) -> Vec<(u64, u64)> {
    if size == 0 || chunk == 0 {
        return vec![];
    }
    (0..size.div_ceil(chunk)).map(|i| (i * chunk, chunk.min(size - i * chunk))).collect()
}

/// Indexes still to send (pure).
pub fn missing_chunks(total: u64, received: &[u64]) -> Vec<u64> {
    (0..total).filter(|i| !received.contains(i)).collect()
}

pub fn sha256_hex(bytes: &[u8]) -> String {
    ring::digest::digest(&ring::digest::SHA256, bytes).as_ref().iter().map(|b| format!("{b:02x}")).collect()
}

pub fn file_sha256(path: &Path) -> AppResult<(String, u64)> {
    let mut file = std::fs::File::open(path)?;
    let mut ctx = ring::digest::Context::new(&ring::digest::SHA256);
    let mut buf = vec![0u8; 1 << 20];
    let mut size = 0u64;
    loop {
        let n = file.read(&mut buf)?;
        if n == 0 {
            break;
        }
        size += n as u64;
        ctx.update(&buf[..n]);
    }
    Ok((ctx.finish().as_ref().iter().map(|b| format!("{b:02x}")).collect(), size))
}

/// MIME type and codec declared for a file, by extension. Every type Import takes (`files::IMPORT_EXTENSIONS`) maps
/// to a type in the server's `accepted_mimes` (A6.DR5); videos go up as their container type.
pub fn mime_for(path: &Path) -> (&'static str, &'static str) {
    match path.extension().and_then(|e| e.to_str()).map(|e| e.to_ascii_lowercase()).as_deref() {
        Some("flac") => ("audio/flac", "flac"),
        Some("wav") => ("audio/wav", "pcm_s16le"),
        Some("ogg" | "oga" | "opus") => ("audio/ogg", "opus"),
        Some("mp3") => ("audio/mpeg", "mp3"),
        Some("m4a" | "mp4") => ("audio/mp4", "aac"),
        Some("aac") => ("audio/aac", "aac"),
        Some("amr") => ("audio/amr", "amr"),
        Some("webm") => ("audio/webm", "opus"),
        _ => ("application/octet-stream", "unknown"),
    }
}

/// `(sample_rate, channels, total_samples_per_channel)` from a FLAC file's STREAMINFO block, which must directly
/// follow the `fLaC` marker (RFC 9639 §8.2: 16+16 bit block sizes, 24+24 bit frame sizes, 20 bit sample rate,
/// 3 bit channels-1, 5 bit bits-per-sample-1, 36 bit sample count).
pub fn flac_stream_info(header: &[u8]) -> Option<(u32, u16, u64)> {
    if header.len() < 42 || &header[..4] != b"fLaC" || header[4] & 0x7f != 0 {
        return None;
    }
    let s = &header[8..42];
    let sample_rate = (u32::from(s[10]) << 12) | (u32::from(s[11]) << 4) | (u32::from(s[12]) >> 4);
    let channels = u16::from((s[12] >> 1) & 0x07) + 1;
    let total = (u64::from(s[13] & 0x0f) << 32) | u64::from(u32::from_be_bytes([s[14], s[15], s[16], s[17]]));
    (sample_rate > 0).then_some((sample_rate, channels, total))
}

/// What can be read from an imported file's header without decoding it: WAV via `hound`, FLAC via STREAMINFO.
/// Compressed formats stay unknown (`None`) rather than claiming 16 kHz and 0 ms (A6.DR5).
fn measure(path: &Path) -> (Option<u32>, Option<u16>, Option<u64>) {
    let ms = |frames: u64, rate: u32| (rate > 0).then(|| frames * 1000 / u64::from(rate));
    match path.extension().and_then(|e| e.to_str()).map(|e| e.to_ascii_lowercase()).as_deref() {
        Some("wav") => match hound::WavReader::open(path) {
            Ok(reader) => {
                let spec = reader.spec();
                (Some(spec.sample_rate), Some(spec.channels), ms(u64::from(reader.duration()), spec.sample_rate))
            }
            Err(_) => (None, None, None),
        },
        Some("flac") => {
            let mut header = [0u8; 42];
            let read = std::fs::File::open(path).and_then(|mut f| f.read_exact(&mut header));
            match read.ok().and_then(|_| flac_stream_info(&header)) {
                Some((rate, channels, total)) => (Some(rate), Some(channels), (total > 0).then(|| ms(total, rate)).flatten()),
                None => (None, None, None),
            }
        }
        _ => (None, None, None),
    }
}

/// How long the sound of a file is, for its row in the window: what [`measure`] reads, else what its container says.
pub fn sound_ms(path: &Path) -> Option<u64> {
    measure(path).2.or_else(|| crate::sound_length::of(path))
}

fn artifact(role: &str, path: &Path, channels: u16, sample_rate: Option<u32>, duration_ms: Option<u64>) -> AppResult<ArtifactDto> {
    let (sha256, size) = file_sha256(path)?;
    let (mime, codec) = mime_for(path);
    Ok(ArtifactDto {
        role: role.into(),
        mime: mime.into(),
        codec: Some(codec.into()),
        channels: channels.clamp(1, 2),
        sample_rate: sample_rate.filter(|r| (8_000..=192_000).contains(r)),
        size_bytes: size,
        sha256,
        duration_ms,
    })
}

/// The primary artifact. Recordings made here are 16 kHz with a measured duration; imports (duration 0) declare
/// only what their header says.
fn primary_artifact(item: &PendingUpload) -> AppResult<ArtifactDto> {
    if item.duration_ms > 0 {
        return artifact("primary", &item.primary, item.primary_channels, Some(RECORDED_RATE), Some(item.duration_ms));
    }
    let (rate, channels, duration) = measure(&item.primary);
    artifact("primary", &item.primary, channels.unwrap_or(item.primary_channels), rate, duration)
}

/// `ended_at` to declare. When the wall clock was set back during the recording, the end would lie before the
/// start and the server would refuse the session for good; the measured duration then decides (A6.DR15).
pub fn effective_ended_at(started_at: &str, ended_at: &str, duration_ms: u64) -> String {
    match (chrono::DateTime::parse_from_rfc3339(started_at), chrono::DateTime::parse_from_rfc3339(ended_at)) {
        (Ok(start), Ok(end)) if end < start => {
            let duration = chrono::Duration::milliseconds(duration_ms.min(MAX_DURATION_MS) as i64);
            start.checked_add_signed(duration).map(|t| t.to_rfc3339()).unwrap_or_else(|| ended_at.to_string())
        }
        _ => ended_at.to_string(),
    }
}

/// Uploads one pending recording end to end with the default timing and no queue bookkeeping. Returns the server
/// session id (also when the server is still assembling or the session was deleted there).
pub async fn upload(api: &ApiClient, pending: &PendingUpload) -> AppResult<String> {
    let config = api.config().await?;
    let mut item = pending.clone();
    upload_with(api, &config, &mut item, UploadTiming::default(), &|_: &PendingUpload| {}).await.map(|o| o.session_id().to_string())
}

/// How the server transcribes a recording: a voice note as one voice; anything else with its speakers told apart, Record
/// now's recording in the room included (REC-02: one channel, so it is created with `recording_mode` "in_person").
pub fn use_case(source_app: &str) -> &'static str {
    if source_app == "voice_note" { "voice_note" } else { "final_transcript" }
}

/// One upload attempt for `item`, updating it in place (new `client_ref`, cleared client, slots, restarts) and
/// calling `persist` before each request that depends on such a change, so a crash cannot lose it.
pub async fn upload_with(
    api: &ApiClient,
    config: &ServerConfig,
    item: &mut PendingUpload,
    timing: UploadTiming,
    persist: &(dyn Fn(&PendingUpload) + Sync),
) -> AppResult<UploadOutcome> {
    let first = if item.state == states::VERIFYING && !item.slots.is_empty() {
        check_slots(api, item, timing, persist).await?
    } else {
        send(api, config, item, timing, None, persist).await?
    };
    if let Some(outcome) = first {
        return Ok(outcome);
    }
    // A 404 alone doesn't say whether the recording was deleted, nor how much of it the server had. Its create, asked once
    // with the same `client_ref`, does; without an answer nothing is decided.
    let gone = item.sent_to();
    send(api, config, item, timing, Some(gone), persist).await?.ok_or_else(|| AppError::msg(NOT_THERE))
}

/// Opens the item's session, sends what the server doesn't have of its files yet and waits for them. None = a 404 for one
/// of them; `gone` is the session such a 404 was about ([`open_slots`]).
async fn send(
    api: &ApiClient,
    config: &ServerConfig,
    item: &mut PendingUpload,
    timing: UploadTiming,
    gone: Option<String>,
    persist: &(dyn Fn(&PendingUpload) + Sync),
) -> AppResult<Option<UploadOutcome>> {
    let use_case = use_case(&item.source_app);
    let required = config.required_artifacts(use_case);
    let mut artifacts = vec![primary_artifact(item)?];
    if required.iter().any(|r| r == "channel_1")
        && let (Some(mic), Some(sys)) = (&item.mic_wav, &item.system_wav)
    {
        artifacts.push(artifact("channel_1", mic, 1, Some(RECORDED_RATE), Some(item.duration_ms))?);
        artifacts.push(artifact("channel_2", sys, 1, Some(RECORDED_RATE), Some(item.duration_ms))?);
    }

    let created = match open_slots(api, config, item, artifacts, gone, persist).await? {
        Slots::Deleted(session_id) => return Ok(Some(UploadOutcome::Deleted { session_id })),
        Slots::Duplicate => return Ok(Some(UploadOutcome::Duplicate)),
        Slots::Created(created) => created,
    };
    let session_id = created.session.id.clone();
    item.deleted_there = false; // new, or restored there
    persist(item);

    for recording in &created.recordings {
        let Some(path) = item.file_for(&recording.role) else { continue };
        let status = match recording.upload.status.as_str() {
            "ready" | "assembling" => continue, // already sent (idempotent retry); assembling is checked below
            "failed" => {
                take_restart(item, persist)?;
                send_and_complete(api, &recording.id, &path, recording.upload.chunk_size_bytes, &[], item, persist).await?
            }
            _ => send_and_complete(api, &recording.id, &path, recording.upload.chunk_size_bytes, &recording.upload.received_chunks, item, persist).await?,
        };
        set_slot(item, &recording.id, &status);
        persist(item);
    }

    // Saved as audio only, the call stays "Not transcribed": its live captions are not posted as a transcript either.
    if !item.transcribe {
        item.live_segments.clear();
    }
    if !item.live_segments.is_empty() {
        let transcript = DeviceTranscript {
            kind: "live".into(),
            provider: item.live_provider.clone().unwrap_or_else(|| "assemblyai".into()),
            language: None,
            segments: std::mem::take(&mut item.live_segments), // posted once, never again on a later cycle
        };
        if let Err(e) = api.post_transcript(&session_id, &transcript).await {
            eprintln!("[echoledger] live transcript upload failed (final transcript unaffected): {e}");
        }
        persist(item);
    }

    settle_slots(api, item, session_id, timing, timing.poll_for, persist).await
}

enum Slots {
    Created(CreateSessionResponse),
    Deleted(String),
    Duplicate,
}

/// Finish the open session (v1.1) or create the session in one go, with the documented fallbacks:
/// `404 session_not_found` on finish → one-shot create with a new `client_ref`; `404 client_not_found` → forget
/// the client and try once more without it (A6.DR7); a tombstone answer → the session was deleted. Imports ask the
/// server to skip a file it already holds, and `409 duplicate_recording` ends them (since v1.4). An answer that doesn't
/// name every file is never all of it: a recording the server never had whole goes up once more as a new one, any other
/// waits for the person ([`NOT_THERE`]). `gone` is a session a 404 was about: its create is asked then, not its finish.
async fn open_slots(
    api: &ApiClient,
    config: &ServerConfig,
    item: &mut PendingUpload,
    artifacts: Vec<ArtifactDto>,
    mut gone: Option<String>,
    persist: &(dyn Fn(&PendingUpload) + Sync),
) -> AppResult<Slots> {
    let ended_at = effective_ended_at(&item.started_at, &item.ended_at, item.duration_ms);
    let mut client_cleared = false;
    let mut anew = false;
    loop {
        let result = match item.server_session_id.clone().filter(|_| config.is_v1_1() && gone.is_none()) {
            Some(open) => {
                let request = FinishSessionRequest {
                    ended_at: ended_at.clone(),
                    duration_ms: item.duration_ms,
                    title: item.title.clone(),
                    client_id: Some(item.client_id.clone()),
                    client_picked: item.is_picked(),
                    language: item.language.clone(),
                    artifacts: artifacts.clone(),
                    markers: item.markers.clone(),
                    pauses: item.pauses.clone(),
                    language_marks: item.language_marks.clone(),
                    caller: item.caller.clone(),
                    transcribe: item.transcribe,
                };
                api.finish_session(&open, &request).await
            }
            None => {
                let request = CreateSessionRequest {
                    client_ref: item.client_ref.clone(),
                    source_app: item.source_app.clone(),
                    recording_mode: item.recording_mode.clone(),
                    client_id: item.client_id.clone(),
                    client_picked: item.is_picked(),
                    title: item.title.clone(),
                    started_at: item.started_at.clone(),
                    ended_at: Some(ended_at.clone()),
                    duration_ms: Some(item.duration_ms),
                    language: item.language.clone(),
                    artifacts: artifacts.clone(),
                    markers: item.markers.clone(),
                    pauses: item.pauses.clone(),
                    language_marks: item.language_marks.clone(),
                    caller: item.caller.clone(),
                    transcribe: item.transcribe,
                };
                if item.imported { api.create_session_skipping_duplicate(&request).await } else { api.create_session(&request).await }
            }
        };
        match result {
            Ok(created) if created.session.deleted => {
                // One that can still be restored lists its files; one that was erased lists none.
                if !created.recordings.is_empty() {
                    item.slots = item.files_told(&artifacts, &created);
                }
                return Ok(Slots::Deleted(created.session.id));
            }
            Ok(created) => {
                let files = item.files_told(&artifacts, &created);
                let all_named = files.iter().all(|f| !f.id.is_empty());
                // Only the question made this one: the server doesn't know the one before any more, or knows it under
                // another sign-in. Nobody can tell which.
                let made_now = gone.take().is_some_and(|known| known != created.session.id);
                if made_now {
                    item.server_session_id = None;
                }
                let unsure = made_now || (!all_named && item.may_have_been_whole(&created.session));
                let goes = !unsure || item.deleted_there; // the person tried again
                if goes && !all_named && !anew {
                    // Stored first, so a retry reuses it.
                    anew = true;
                    item.start_anew();
                    persist(item);
                    continue;
                }
                item.created_session_id = Some(created.session.id.clone());
                item.slots = files;
                return if goes && all_named { Ok(Slots::Created(created)) } else { Err(AppError::msg(NOT_THERE)) };
            }
            Err(e) if item.imported && e.code() == Some("duplicate_recording") => return Ok(Slots::Duplicate),
            Err(e) if e.code() == Some("client_not_found") && item.client_id.is_some() && !client_cleared => {
                client_cleared = true;
                item.client_id = None;
                persist(item);
            }
            Err(e) if e.code() == Some("session_not_found") && item.server_session_id.is_some() && gone.is_none() => {
                if item.created_session_id == item.server_session_id {
                    // This item already finished that session; its create says what became of it since.
                    gone = item.server_session_id.clone();
                    continue;
                }
                // Swept or discarded before it was finished: a new session with a new client_ref, stored first so
                // a retry reuses it.
                item.server_session_id = None;
                item.client_ref = uuid::Uuid::new_v4().to_string();
                persist(item);
            }
            Err(e) => return Err(e),
        }
    }
}

fn set_slot(item: &mut PendingUpload, recording_id: &str, status: &str) {
    if let Some(slot) = item.slots.iter_mut().find(|s| s.id == recording_id) {
        slot.status = status.to_string();
    }
}

fn take_restart(item: &mut PendingUpload, persist: &(dyn Fn(&PendingUpload) + Sync)) -> AppResult<()> {
    if item.full_restarts >= 1 {
        return Err(AppError::msg(UNVERIFIABLE));
    }
    item.full_restarts += 1;
    persist(item);
    Ok(())
}

fn rate_limit_wait(e: &AppError) -> Duration {
    Duration::from_secs(e.retry_after_secs().unwrap_or(DEFAULT_RETRY_AFTER_SECS).min(MAX_RETRY_AFTER_SECS))
}

fn is_upload_incomplete(e: &AppError) -> bool {
    match e {
        AppError::Server { code: Some(code), .. } => code == "upload_incomplete",
        // v1 servers send no code; their message is the documented one.
        AppError::Server { status: 422, code: None, message, .. } => message == "Upload is incomplete.",
        _ => false,
    }
}

enum Sent {
    All,
    /// `409`: the server already assembles this recording.
    AlreadyComplete,
}

/// Percent of a file's `total` chunks the server holds (pure).
pub fn upload_percent(held: usize, total: usize) -> u8 {
    if total == 0 {
        return 100;
    }
    (held.min(total) * 100 / total) as u8
}

/// Keeps the item's progress and stores it when the percent changed, so the Library shows it as it goes.
fn report_progress(item: &mut PendingUpload, persist: &(dyn Fn(&PendingUpload) + Sync), held: usize, total: usize) {
    let percent = upload_percent(held, total);
    if item.progress != Some(percent) {
        item.progress = Some(percent);
        persist(item);
    }
}

/// Sends the chunks the server does not have yet; `held` hears how many of the file's chunks the server has after each.
async fn send_chunks(
    api: &ApiClient,
    recording_id: &str,
    path: &Path,
    plan: &[(u64, u64)],
    received: &[u64],
    held: &mut (dyn FnMut(usize) + Send),
) -> AppResult<Sent> {
    let missing = missing_chunks(plan.len() as u64, received);
    let already = plan.len() - missing.len();
    for (sent, index) in missing.into_iter().enumerate() {
        let (offset, len) = plan[index as usize];
        let mut file = std::fs::File::open(path)?;
        file.seek(SeekFrom::Start(offset))?;
        let mut bytes = vec![0u8; len as usize];
        file.read_exact(&mut bytes)?;
        match send_chunk(api, recording_id, index, bytes).await {
            Ok(()) => held(already + sent + 1),
            Err(e) if e.status() == Some(409) => return Ok(Sent::AlreadyComplete),
            Err(e) => return Err(e),
        }
    }
    Ok(Sent::All)
}

/// One chunk: transient failures (network, 408, 5xx) are retried after 2, 4 and 8 s; a 429 waits `Retry-After`
/// without using up a retry; permanent answers, maintenance and a refused version return at once (A6.DR4, v1.6).
async fn send_chunk(api: &ApiClient, recording_id: &str, index: u64, bytes: Vec<u8>) -> AppResult<()> {
    let hash = sha256_hex(&bytes);
    let (mut retries, mut waits) = (0u32, 0u32);
    loop {
        match api.upload_chunk(recording_id, index, bytes.clone(), &hash).await {
            Ok(_) => return Ok(()),
            Err(e) if e.status() == Some(429) && waits < MAX_RATE_LIMIT_WAITS => {
                waits += 1;
                tokio::time::sleep(rate_limit_wait(&e)).await;
            }
            // A permanent answer, the server holding the work (maintenance, a refused version) or a full storage: no
            // retry here.
            Err(e) if e.is_permanent() || e.hold().is_some() || e.is_storage_full() => return Err(e),
            Err(e) if retries < MAX_CHUNK_RETRIES => {
                retries += 1;
                eprintln!("[echoledger] chunk {index} retry {retries}: {e}");
                tokio::time::sleep(Duration::from_secs(2u64.pow(retries))).await;
            }
            Err(e) => return Err(e),
        }
    }
}

/// Sends the missing chunks and calls `complete`, resuming `upload_incomplete` answers and restarting from chunk 0
/// once on `verification_failed`. Returns the status `complete` reported (`ready` or `assembling`).
async fn send_and_complete(
    api: &ApiClient,
    recording_id: &str,
    path: &Path,
    chunk_size: u64,
    received: &[u64],
    item: &mut PendingUpload,
    persist: &(dyn Fn(&PendingUpload) + Sync),
) -> AppResult<String> {
    let size = std::fs::metadata(path)?.len();
    let plan = plan_chunks(size, chunk_size.max(1));
    let total = plan.len();
    let mut received = received.to_vec();
    loop {
        if let Sent::AlreadyComplete = send_chunks(api, recording_id, path, &plan, &received, &mut |held| report_progress(item, persist, held, total)).await? {
            return Ok("assembling".into());
        }
        let (mut rounds, mut waits) = (0u32, 0u32);
        let restart = loop {
            match api.complete(recording_id).await {
                Ok(answer) => return Ok(answer.status),
                Err(e) if is_upload_incomplete(&e) && rounds < MAX_INCOMPLETE_ROUNDS => {
                    rounds += 1;
                    let state = api.recording_status(recording_id).await?;
                    let on_server = state.upload.received_chunks;
                    if let Sent::AlreadyComplete = send_chunks(api, recording_id, path, &plan, &on_server, &mut |held| report_progress(item, persist, held, total)).await? {
                        return Ok("assembling".into());
                    }
                }
                Err(e) if e.code() == Some("verification_failed") => break true,
                Err(e) if e.status() == Some(429) && waits < MAX_RATE_LIMIT_WAITS => {
                    waits += 1;
                    tokio::time::sleep(rate_limit_wait(&e)).await;
                }
                Err(e) => return Err(e),
            }
        };
        if restart {
            // The server discarded every part: the whole file goes again, once.
            take_restart(item, persist)?;
            received.clear();
        }
    }
}

enum Settled {
    Ready,
    Pending,
    Gone,
}

/// Polls `GET /api/recordings/{id}` until it reports `ready`, the deadline passes, or the recording is gone. A
/// `failed` report (parts discarded) triggers the single full re-upload.
async fn settle(
    api: &ApiClient,
    slot: &UploadSlot,
    path: Option<&Path>,
    item: &mut PendingUpload,
    timing: UploadTiming,
    first_window: Duration,
    persist: &(dyn Fn(&PendingUpload) + Sync),
) -> AppResult<Settled> {
    let mut deadline = Instant::now() + first_window;
    let mut resumed = false;
    loop {
        match api.recording_status(&slot.id).await {
            Ok(RecordingUpload { upload, .. }) => match upload.status.as_str() {
                "ready" => return Ok(Settled::Ready),
                "failed" => {
                    let Some(path) = path else { return Err(AppError::msg(UNVERIFIABLE)) };
                    take_restart(item, persist)?;
                    let chunk_size = if upload.chunk_size_bytes > 0 { upload.chunk_size_bytes } else { slot.chunk_size_bytes };
                    let status = send_and_complete(api, &slot.id, path, chunk_size, &[], item, persist).await?;
                    if status == "ready" {
                        return Ok(Settled::Ready);
                    }
                    deadline = Instant::now() + timing.poll_for;
                }
                // Parts are missing (a re-upload was cut short): send them and complete again.
                "pending" | "uploading" if !resumed => {
                    resumed = true;
                    let Some(path) = path else { return Ok(Settled::Pending) };
                    let chunk_size = if upload.chunk_size_bytes > 0 { upload.chunk_size_bytes } else { slot.chunk_size_bytes };
                    let status = send_and_complete(api, &slot.id, path, chunk_size, &upload.received_chunks, item, persist).await?;
                    if status == "ready" {
                        return Ok(Settled::Ready);
                    }
                    deadline = Instant::now() + timing.poll_for;
                }
                _ => {}
            },
            Err(e) if e.status() == Some(404) && e.code() != Some("not_found") => return Ok(Settled::Gone),
            Err(e) if e.is_permanent() || e.hold().is_some() => return Err(e),
            Err(e) => eprintln!("[echoledger] checking recording {}: {e}", slot.id),
        }
        if Instant::now() + timing.poll_every > deadline {
            return Ok(Settled::Pending);
        }
        tokio::time::sleep(timing.poll_every).await;
    }
}

/// Waits for every slot that is not `ready` yet. None = the server answers 404 for one of them.
async fn settle_slots(
    api: &ApiClient,
    item: &mut PendingUpload,
    session_id: String,
    timing: UploadTiming,
    first_window: Duration,
    persist: &(dyn Fn(&PendingUpload) + Sync),
) -> AppResult<Option<UploadOutcome>> {
    for slot in item.slots.clone() {
        if slot.status == "ready" {
            continue;
        }
        let path = item.file_for(&slot.role);
        match settle(api, &slot, path.as_deref(), item, timing, first_window, persist).await? {
            Settled::Ready => set_slot(item, &slot.id, "ready"),
            Settled::Gone => return Ok(None),
            Settled::Pending => set_slot(item, &slot.id, "assembling"),
        }
        persist(item);
    }
    Ok(Some(if item.is_whole_there() { UploadOutcome::Ready { session_id } } else { UploadOutcome::Verifying { session_id } }))
}

/// A `verifying` item: one status check per slot, no session request and no chunks.
async fn check_slots(
    api: &ApiClient,
    item: &mut PendingUpload,
    timing: UploadTiming,
    persist: &(dyn Fn(&PendingUpload) + Sync),
) -> AppResult<Option<UploadOutcome>> {
    let session_id = item.sent_to();
    settle_slots(api, item, session_id, timing, Duration::ZERO, persist).await
}

// ---- Queues on disk ----------------------------------------------------------------------------------------------

fn load_json<T: Default + DeserializeOwned>(path: &Path) -> T {
    std::fs::read(path).ok().and_then(|b| serde_json::from_slice(&b).ok()).unwrap_or_default()
}

/// Atomic replace: write a temporary file, then rename it over the old one.
fn save_json<T: Serialize>(path: &Path, value: &T) -> AppResult<()> {
    let tmp = path.with_extension("json.tmp");
    std::fs::write(&tmp, serde_json::to_vec_pretty(value)?)?;
    std::fs::rename(tmp, path)?;
    Ok(())
}

#[derive(Default, Serialize, Deserialize)]
pub struct UploadQueue {
    pub items: Vec<PendingUpload>,
}

impl UploadQueue {
    pub fn load(path: &Path) -> Self {
        load_json(path)
    }

    pub fn save(&self, path: &Path) -> AppResult<()> {
        save_json(path, self)
    }

    /// The rows for the UI; `current` is the account signed in now (an item made under another one says which).
    pub fn ui_items(&self, current: Option<&crate::owner::Owner>) -> Vec<UploadItem> {
        self.items
            .iter()
            .map(|i| {
                let item = UploadItem { held_for: crate::owner::held_for(i.owner.as_ref(), current), claimable: crate::owner::claimable(i.owner.as_ref(), current), ..UploadItem::from(i) };
                // Another person's says whom it waits for, not what it is.
                if item.held_for.is_some() { UploadItem { title: None, client_id: None, ..item } } else { item }
            })
            .collect()
    }

    /// The items to send while `current` is signed in, oldest first: not failed, and not waiting for another account.
    pub fn sendable(&self, current: Option<&crate::owner::Owner>) -> Vec<String> {
        self.items
            .iter()
            .filter(|i| !i.is_failed() && !i.is_storage_full() && crate::owner::may_upload(i.owner.as_ref(), current))
            .map(PendingUpload::id)
            .collect()
    }

    /// Items that wait for another account than `current` (failed ones included).
    pub fn held(&self, current: Option<&crate::owner::Owner>) -> usize {
        self.items.iter().filter(|i| !crate::owner::may_upload(i.owner.as_ref(), current)).count()
    }

    /// The recordings kept here for full storage, oldest first, with the size of their files on this computer.
    pub fn held_storage(&self) -> Vec<(String, u64)> {
        let size = |p: &Path| std::fs::metadata(p).map(|m| m.len()).unwrap_or(0);
        self.items
            .iter()
            .filter(|i| i.is_storage_full())
            .map(|i| (i.id(), size(&i.primary) + i.mic_wav.as_deref().map_or(0, size) + i.system_wav.as_deref().map_or(0, size)))
            .collect()
    }

    /// Puts these held recordings back in the queue (the time they were first held stays); how many.
    pub fn release_storage(&mut self, ids: &[String]) -> usize {
        let mut n = 0;
        for item in self.items.iter_mut().filter(|i| i.is_storage_full() && ids.contains(&i.id())) {
            item.state = states::QUEUED.into();
            n += 1;
        }
        n
    }

    /// True when a queued import is this very file (its SHA-256).
    pub fn holds_file(&self, sha256: &str) -> bool {
        self.items.iter().any(|i| i.sha256.as_deref() == Some(sha256))
    }

    /// Items still on their way (queued, uploading or verifying); those kept for full storage wait instead.
    pub fn active(&self) -> usize {
        self.items.iter().filter(|i| !i.is_failed() && !i.is_storage_full()).count()
    }

    pub fn failed(&self) -> usize {
        self.items.iter().filter(|i| i.is_failed()).count()
    }

    /// Retry all (BE-03): every failed upload this account may send goes back to the queue, as its own Retry does (one
    /// more automatic full restart allowed again). Another account's items stay as they are. Returns how many.
    pub fn retry_failed(&mut self, current: Option<&crate::owner::Owner>) -> usize {
        let mut n = 0;
        for item in self.items.iter_mut().filter(|i| i.is_failed() && crate::owner::may_upload(i.owner.as_ref(), current)) {
            item.state = states::QUEUED.into();
            item.full_restarts = 0;
            item.attempts = 0;
            item.last_error = None;
            n += 1;
        }
        n
    }

    /// Replaces the stored copy of an item (by id) with `item`, keeping the owner stamped on the stored one: a sign-in as
    /// someone else may have stamped it while this copy was on its way, and that stamp never goes. An item discarded
    /// meanwhile is not brought back. True when it was stored.
    pub fn replace(&mut self, item: &PendingUpload) -> bool {
        let id = item.id();
        let Some(slot) = self.items.iter_mut().find(|i| i.id() == id) else { return false };
        let owner = slot.owner.clone().or_else(|| item.owner.clone());
        *slot = PendingUpload { owner, ..item.clone() };
        true
    }

    /// The current copy of item `id` to upload as `current`, the account of sign-in `asked` the round was read in, while
    /// sign-in `now` is here: none when it is gone or may not upload as that account; once someone signed in or out
    /// since, nothing more of the round goes ([`crate::owner::SignedInSince`]).
    pub fn to_upload(&self, id: &str, asked: u64, now: u64, current: Option<&crate::owner::Owner>) -> Result<Option<PendingUpload>, crate::owner::SignedInSince> {
        if asked != now {
            return Err(crate::owner::SignedInSince);
        }
        Ok(self.items.iter().find(|i| i.id() == id).filter(|i| crate::owner::may_upload(i.owner.as_ref(), current)).cloned())
    }
}

/// Streaming usage reports waiting for `POST /api/usage` (`usage.json`).
#[derive(Default, Serialize, Deserialize)]
pub struct UsageQueue {
    #[serde(default)]
    pub items: Vec<UsageReport>,
}

impl UsageQueue {
    /// At most this many reports are kept; the oldest go first.
    pub const CAP: usize = 500;

    pub fn load(path: &Path) -> Self {
        load_json(path)
    }

    pub fn save(&self, path: &Path) -> AppResult<()> {
        save_json(path, self)
    }

    pub fn push(&mut self, report: UsageReport) {
        if self.items.iter().any(|r| r.report_id == report.report_id) {
            return;
        }
        self.items.push(report);
        if self.items.len() > Self::CAP {
            let excess = self.items.len() - Self::CAP;
            self.items.drain(..excess);
        }
    }
}

/// A streaming run's usage on its way (API 2.0.0-bx): checkpoints while it streams, then its one report. Each carries
/// the sign-in its token was asked for in and its account, so it is never sent under another one.
#[derive(Clone, Debug, PartialEq)]
pub enum UsageStep {
    /// The report as it would be sent now (the `report_id` its final report will have, `streamed_ms` so far), kept in
    /// `streaming.json`: a run a crash ends costs what it streamed up to there ([`recover_checkpoints`]).
    Checkpoint(UsageReport, crate::owner::SignIn),
    /// The run's report, queued with its checkpoint dropped in the same step ([`finish_report`]).
    Final(UsageReport, crate::owner::SignIn),
}

/// About this often while a stream is open, its run's checkpoint is kept (API 2.0.0-bx).
pub const CHECKPOINT_EVERY: Duration = Duration::from_secs(30);

/// Where a streaming run's usage goes ([`UsageStep`]) and how often it is checkpointed while it streams
/// (`crate::actions::usage_sink` in the app; a list in tests). Whose each step is comes with it: the account read with
/// the API client its token was asked with.
#[derive(Clone)]
pub struct UsageSink {
    pub every: Duration,
    send: Arc<dyn Fn(UsageStep) + Send + Sync>,
}

impl UsageSink {
    pub fn new(every: Duration, send: impl Fn(UsageStep) + Send + Sync + 'static) -> Self {
        Self { every, send: Arc::new(send) }
    }

    pub fn send(&self, step: UsageStep) {
        (self.send)(step)
    }
}

/// One run's checkpoint: its report as it would be sent now, the start of the app whose run kept it, and the account its
/// token was granted to.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct Checkpoint {
    /// [`StreamingCheckpoints::this_start`] of the app that kept it: only another start's are left over from a crash; a
    /// run of this one is still streaming, and its own final report replaces its checkpoint.
    pub start: String,
    pub report: UsageReport,
    /// None: the account signed in here (the end of the sign-in stamps it with the account it was, `owner::sign_in_ends`).
    /// Never an account whose email is not known ([`pinned`]) unless `unknown`: that says only the server, and would let
    /// the report go under any account of it.
    #[serde(default)]
    pub owner: Option<crate::owner::Owner>,
    /// Its run went on after its sign-in ended while its account was not known: its report waits (`owner::hold_unknown`),
    /// never sent under the account signed in since.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub unknown: bool,
}

/// The account a report is pinned to (pure): `owner` when its email is known; none for one that names only the server
/// (an account not read yet), so a sign-in as someone else stamps it with the account it was made under instead.
pub fn pinned(owner: Option<&crate::owner::Owner>) -> Option<crate::owner::Owner> {
    owner.filter(|o| o.email.is_some()).cloned()
}

/// The checkpoints of streaming runs still open (`streaming.json`, API 2.0.0-bx), by `report_id`: each is replaced by
/// the next, and dropped when its final report is queued. One left by an earlier start of the app is that run's report
/// up to its last checkpoint, queued at the next start.
#[derive(Default, Serialize, Deserialize)]
pub struct StreamingCheckpoints {
    #[serde(default)]
    pub items: BTreeMap<String, Checkpoint>,
}

impl StreamingCheckpoints {
    pub fn load(path: &Path) -> Self {
        load_json(path)
    }

    pub fn save(&self, path: &Path) -> AppResult<()> {
        save_json(path, self)
    }

    /// This start of the app: a new id each time it starts, kept with every checkpoint its runs keep.
    pub fn this_start() -> &'static str {
        static START: OnceLock<String> = OnceLock::new();
        START.get_or_init(|| uuid::Uuid::new_v4().to_string())
    }
}

/// Keeps `report` as its run's checkpoint in `streaming.json`, replacing the one before, with the account its token was
/// granted to when that is known ([`pinned`]); the end of its sign-in stamps one without it. One still not known after
/// its sign-in ended (`switched`) is marked so ([`Checkpoint::unknown`]). The caller holds the queue lock.
pub fn keep_checkpoint(data_dir: &Path, report: UsageReport, asked: Option<&crate::owner::Owner>, switched: bool, start: &str) -> AppResult<()> {
    let path = super::sync::paths::streaming(data_dir);
    let mut kept = StreamingCheckpoints::load(&path);
    // A checkpoint stamped at a sign-in since keeps that account: the run is the same one.
    let before = kept.items.get(&report.report_id);
    let owner = pinned(asked).or_else(|| before.and_then(|c| c.owner.clone()));
    let unknown = owner.as_ref().is_none_or(|o| o.email.is_none()) && (switched || before.is_some_and(|c| c.unknown));
    let owner = owner.or_else(|| if unknown { asked.cloned() } else { None });
    kept.items.insert(report.report_id.clone(), Checkpoint { start: start.to_string(), report, owner, unknown });
    kept.save(&path)
}

/// Queues one report of `owner`'s while `current` is signed in: in `usage.json` when that account may send it, else held
/// for its own account (`owner::hold_usage`), never sent under another one. An account not known (none, or only its
/// server) is the one signed in now's while nobody signed in or out since (`switched` false); after a switch it waits
/// (`owner::hold_unknown`).
fn queue_owned(data_dir: &Path, report: UsageReport, owner: Option<&crate::owner::Owner>, current: Option<&crate::owner::Owner>, switched: bool) -> AppResult<()> {
    let known = owner.filter(|o| o.email.is_some());
    if known.is_none() && switched && let Some(server) = owner.or(current) {
        return crate::owner::hold_unknown(data_dir, server, report);
    }
    match owner.filter(|o| !crate::owner::goes_with(Some(o), current)) {
        Some(other) => crate::owner::hold_usage(data_dir, other, report),
        None => {
            let path = super::sync::paths::usage(data_dir);
            let mut queue = UsageQueue::load(&path);
            queue.push(report);
            queue.save(&path)
        }
    }
}

/// Queues a run's report and drops its checkpoint, in that order (the caller holds the queue lock): a crash between the
/// two leaves both under one `report_id`, which the queue and the server take once. The report is `owner`'s, the account
/// its token was granted to; when that names only its server (its email not read yet), the account its checkpoint was
/// stamped with at a sign-in meanwhile. With another account signed in now (`current`) it waits for its own, and one
/// still not known after a switch (`switched`: its sign-in has ended, or its checkpoint says so) waits as well.
pub fn finish_report(data_dir: &Path, report: UsageReport, owner: Option<&crate::owner::Owner>, current: Option<&crate::owner::Owner>, switched: bool) -> AppResult<()> {
    let path = super::sync::paths::streaming(data_dir);
    let mut kept = StreamingCheckpoints::load(&path);
    let checkpoint = kept.items.remove(&report.report_id);
    let switched = switched || checkpoint.as_ref().is_some_and(|c| c.unknown);
    let owner = pinned(owner).or_else(|| checkpoint.as_ref().and_then(|c| c.owner.clone())).or_else(|| owner.cloned());
    queue_owned(data_dir, report, owner.as_ref(), current, switched)?;
    if checkpoint.is_some() {
        kept.save(&path)?;
    }
    Ok(())
}

/// At start (the caller holds the queue lock): every checkpoint another start of the app left, whose run a crash or a
/// forced quit ended, is queued as that run's report up to its last checkpoint, under its own `report_id`, for its own
/// account (held when another one is signed in now, `current`; one stamped while its account was not known waits as
/// well). This start's are left alone. Returns how many.
pub fn recover_checkpoints(data_dir: &Path, start: &str, current: Option<&crate::owner::Owner>) -> AppResult<usize> {
    let path = super::sync::paths::streaming(data_dir);
    let mut kept = StreamingCheckpoints::load(&path);
    let (left, own): (BTreeMap<_, _>, BTreeMap<_, _>) = std::mem::take(&mut kept.items).into_iter().partition(|(_, c)| c.start != start);
    kept.items = own;
    if left.is_empty() {
        return Ok(0);
    }
    for checkpoint in left.values() {
        queue_owned(data_dir, checkpoint.report.clone(), checkpoint.owner.as_ref(), current, checkpoint.unknown)?;
    }
    kept.save(&path)?;
    Ok(left.len())
}

/// Server sessions to delete (`discards.json`): discarded recordings whose session was already opened.
#[derive(Default, Serialize, Deserialize)]
pub struct DiscardQueue {
    #[serde(default)]
    pub items: Vec<String>,
}

impl DiscardQueue {
    pub fn load(path: &Path) -> Self {
        load_json(path)
    }

    pub fn save(&self, path: &Path) -> AppResult<()> {
        save_json(path, self)
    }

    pub fn push(&mut self, session_id: String) {
        if !session_id.is_empty() && !self.items.contains(&session_id) {
            self.items.push(session_id);
        }
    }
}

/// The end of a call to tell the server (contract 2.0.0-z): its open session, when the call ended (ISO 8601, UTC) and
/// how long it lasted.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct CallEnd {
    pub session_id: String,
    pub ended_at: String,
    pub duration_ms: u64,
}

/// Ends of calls to send (`ends.json`), one per session: the server keeps the first, so the first queued stays.
#[derive(Default, Serialize, Deserialize)]
pub struct EndQueue {
    #[serde(default)]
    pub items: Vec<CallEnd>,
}

impl EndQueue {
    pub fn load(path: &Path) -> Self {
        load_json(path)
    }

    pub fn save(&self, path: &Path) -> AppResult<()> {
        save_json(path, self)
    }

    pub fn push(&mut self, end: CallEnd) {
        if !end.session_id.is_empty() && !self.items.iter().any(|e| e.session_id == end.session_id) {
            self.items.push(end);
        }
    }
}

/// Result of sending queued ends of calls.
#[derive(Debug, Default)]
pub struct EndDrain {
    /// Session ids to remove from the queue (stored, or refused for good).
    pub done: Vec<String>,
    pub stopped: Option<AppError>,
}

/// `PATCH /api/sessions/{id}` with each queued end, oldest first: `200` is done; a refusal for good (`404` gone, `409`
/// `not_recording` already decided, `422`, a `403` after a role change…) drops it, as `drain_usage` does, so it never
/// blocks the ends behind it; anything transient (or `NotPaired`) stops the drain so the rest waits for the next cycle.
pub async fn drain_ends(api: &ApiClient, ends: &[CallEnd]) -> EndDrain {
    let mut out = EndDrain::default();
    for end in ends {
        match api.end_call(&end.session_id, &end.ended_at, end.duration_ms).await {
            Ok(()) => out.done.push(end.session_id.clone()),
            Err(e) if e.is_permanent() && !matches!(e, AppError::NotPaired) => out.done.push(end.session_id.clone()),
            Err(e) => {
                out.stopped = Some(e);
                break;
            }
        }
    }
    out
}

/// Result of sending queued usage reports.
#[derive(Debug, Default)]
pub struct UsageDrain {
    /// Report ids to remove from the queue (accepted, duplicate, or refused for good).
    pub done: Vec<String>,
    pub sent: usize,
    pub dropped: usize,
    /// The `usage` block of the last answer.
    pub usage: Option<UsageDto>,
    /// The transient error (or `NotPaired`) that stopped the drain; the remaining reports stay queued.
    pub stopped: Option<AppError>,
}

/// Sends reports oldest first: `200`/`201` remove, a permanent refusal (e.g. `422`) drops the report, anything
/// transient stops the drain so the rest waits for the next cycle.
pub async fn drain_usage(api: &ApiClient, reports: &[UsageReport]) -> UsageDrain {
    let mut out = UsageDrain::default();
    for report in reports {
        match api.report_usage(report).await {
            Ok(answer) => {
                out.sent += 1;
                out.done.push(report.report_id.clone());
                if answer.usage.is_some() {
                    out.usage = answer.usage;
                }
            }
            Err(e) if e.is_permanent() && !matches!(e, AppError::NotPaired) => {
                eprintln!("[echoledger] usage report {} dropped: {e}", report.report_id);
                out.dropped += 1;
                out.done.push(report.report_id.clone());
            }
            Err(e) => {
                out.stopped = Some(e);
                break;
            }
        }
    }
    out
}

/// Result of deleting queued server sessions.
#[derive(Debug, Default)]
pub struct DiscardDrain {
    pub done: Vec<String>,
    /// Those also erased from the Trash (a call rule's "Don't record").
    pub erased: Vec<String>,
    pub stopped: Option<AppError>,
}

/// `DELETE /api/sessions/{id}` for each queued id: `204` and `404` (already gone) are done; a transient failure
/// stops the drain.
pub async fn drain_discards(api: &ApiClient, ids: &[String]) -> DiscardDrain {
    drain_discards_erasing(api, ids, &PurgeSet::default()).await
}

/// The same, and a session in `purge` (a call rule's "Don't record") is then erased from the Trash too (`DELETE
/// /api/bin/{id}`): gone (`404`) or refused for good counts as done; a failure that may pass keeps the session queued,
/// so the next cycle deletes it again (already in the Trash: `404`) and erases it.
pub async fn drain_discards_erasing(api: &ApiClient, ids: &[String], purge: &PurgeSet) -> DiscardDrain {
    let mut out = DiscardDrain::default();
    for id in ids {
        match api.delete_session(id).await {
            Ok(()) => {}
            Err(e) if e.status() == Some(404) => {}
            Err(e) if e.is_permanent() && !matches!(e, AppError::NotPaired) => {
                eprintln!("[echoledger] deleting session {id} refused: {e}");
            }
            Err(e) => {
                out.stopped = Some(e);
                break;
            }
        }
        if purge.contains(id) {
            match api.erase_from_bin(id).await {
                Ok(()) => {}
                Err(e) if e.status() == Some(404) || e.is_permanent() && !matches!(e, AppError::NotPaired) => {}
                Err(e) => {
                    out.stopped = Some(e);
                    break;
                }
            }
            out.erased.push(id.clone());
        }
        out.done.push(id.clone());
    }
    out
}

/// The sessions to delete: those queued, then any to erase from the Trash that a crash kept out of the queue. None that
/// another account's set-aside work names (`held`, `owner::held_sessions`): that account deletes it with its own token.
pub fn with_purges(mut discards: Vec<String>, purges: &PurgeSet, held: &std::collections::HashSet<String>) -> Vec<String> {
    discards.retain(|id| !held.contains(id));
    for id in &purges.items {
        if !discards.contains(id) && !held.contains(id) {
            discards.push(id.clone());
        }
    }
    discards
}

/// Sessions to erase from the Trash once deleted (`purges.json`).
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct PurgeSet {
    #[serde(default)]
    pub items: Vec<String>,
}

impl PurgeSet {
    pub fn load(path: &Path) -> Self {
        load_json(path)
    }

    pub fn save(&self, path: &Path) -> AppResult<()> {
        save_json(path, self)
    }

    pub fn add(&mut self, id: &str) {
        if !id.is_empty() && !self.contains(id) {
            self.items.push(id.to_string());
        }
    }

    pub fn contains(&self, id: &str) -> bool {
        self.items.iter().any(|i| i == id)
    }
}
