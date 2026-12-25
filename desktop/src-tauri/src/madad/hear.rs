//! "Hear it" and "Hear it again" in the call window: which sound belongs to a proof, and where it lies. It is played by
//! the core into the person's own headphones ([`play`]), never by the page.
//!
//! - Only words somebody said aloud have a sound ([`Proof::sound`]). A rule has none, whatever a page asks, and neither
//!   has an earlier recording that the server does not call playable.
//! - An earlier recording is fetched when its card comes, not when it is pressed ([`madad_hear_ready`]), and only where it
//!   could be heard now. The piece waits in memory; the file goes after [`KEEP`].
//! - Words of this call are read from the recorder's own files while it still writes them ([`of_now`]). They are only
//!   read: the recording knows nothing of it.
//! - What plays stops with the window it was asked from, with the lock, and with the account.
//!
//! Nothing here writes a name, an id or what was said into a log.

use std::collections::VecDeque;
use std::fs::File;
use std::io::{Read, Seek, SeekFrom};
use std::path::{Path, PathBuf};
use std::sync::{Mutex, MutexGuard};
use std::time::{Duration, Instant, SystemTime};

use madad_record::record::Side;
use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Manager, WebviewWindow};
use tokio::sync::oneshot;

use crate::audio::RecordingMode;
use crate::audio::dsp::Resampler;
use crate::audio::play::clip::MAX_MS;
use crate::audio::play::{self, Answers, Clip, End, Why};
use crate::audio::types::TARGET_RATE;
use crate::error::{AppError, AppResult};
use crate::madad::apart::{Apart, Broke};
use crate::{AppState, playback_cache};

/// The recorder hands its file about a quarter of a second at a time, so words that were just said come this soon.
const PATIENCE: Duration = Duration::from_secs(1);
/// A fetched recording that no proof asked for so long goes from this computer.
const KEEP: Duration = Duration::from_secs(10 * 60);
/// How often it is looked whether what plays may go on.
const LOOK: Duration = Duration::from_millis(250);
/// How many bars the panel draws.
const BARS: usize = 48;

// ---- Which sound belongs to a proof ------------------------------------------------------------------------------

/// What a page asks to hear: a proof of the contract (docs/MADAD_CONTRACT.md, section 6.1) without its words.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum Proof {
    ThisCall {
        /// The name of its record: a window may still show a call that is over while the next one is recorded.
        call: String,
        said_by: Side,
        start_ms: u64,
        end_ms: u64,
    },
    Call(Earlier),
    VoiceNote(Earlier),
    /// A rule, a document, a day, a website, or what the user told us.
    #[serde(other)]
    Silent,
}

/// A place in an earlier recording. `recording_id` is the recording's id at the server (`GET /api/sessions/{id}`).
#[derive(Clone, Debug, PartialEq, Eq, Deserialize)]
pub struct Earlier {
    recording_id: String,
    start_ms: u64,
    end_ms: u64,
    playable: bool,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Place {
    pub start_ms: u64,
    pub end_ms: u64,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Sound {
    /// In the files of the call this computer records, or recorded last.
    Now {
        call: String,
        side: Side,
        place: Place,
    },
    /// In an earlier recording, at the server.
    Old { recording: String, place: Place },
}

impl Proof {
    /// Its sound; none for everything nobody said aloud, and for what may not be heard.
    pub fn sound(&self) -> Option<Sound> {
        let place = |start_ms, end_ms| (start_ms < end_ms).then_some(Place { start_ms, end_ms });
        match self {
            Self::ThisCall {
                call,
                said_by,
                start_ms,
                end_ms,
            } => Some(Sound::Now {
                call: call.clone(),
                side: *said_by,
                place: place(*start_ms, *end_ms)?,
            }),
            Self::Call(old) | Self::VoiceNote(old) => {
                (old.playable && copy_name(&old.recording_id).is_some()).then_some(())?;
                Some(Sound::Old {
                    recording: old.recording_id.clone(),
                    place: place(old.start_ms, old.end_ms)?,
                })
            }
            Self::Silent => None,
        }
    }
}

/// What a fetched recording is called among the player's copies, so that it goes with them when the recording is deleted
/// or the person signs out. None for anything that is not an id.
pub fn copy_name(recording: &str) -> Option<String> {
    playback_cache::file_name(recording, "proof").map(|_| format!("{recording}.proof"))
}

// ---- Reading it --------------------------------------------------------------------------------------------------

/// Words of the call that is recorded into `dir`, or was: one side's own file, at most [`MAX_MS`]. Words that are not
/// written yet are waited for as long as `patience`; then what is there is all there is.
pub fn of_now(dir: &Path, side: Side, place: Place, patience: Duration) -> Result<Clip, String> {
    let file = dir.join(match side {
        Side::Them => "system.wav",
        // One microphone hears everybody.
        Side::Me | Side::Both | Side::Unknown => "mic.wav",
    });
    let end_ms = place.end_ms.min(place.start_ms.saturating_add(MAX_MS));
    let wanted = samples_in(end_ms.saturating_sub(place.start_ms));
    let until = Instant::now() + patience;
    loop {
        // Without its folder the recording was deleted.
        if !dir.is_dir() {
            return Err("this recording is gone".into());
        }
        let read = written(&file, place.start_ms, wanted);
        let whole = read.as_ref().is_ok_and(|read| read.len() as u64 == wanted);
        if whole || Instant::now() >= until {
            return Clip::new(read?);
        }
        std::thread::sleep(Duration::from_millis(50));
    }
}

fn samples_in(ms: u64) -> u64 {
    ms.saturating_mul(u64::from(TARGET_RATE)) / 1000
}

/// Up to `count` samples from `start_ms` on of a WAV the recorder may still write. Its header tells the length it had at
/// the last flush, up to two seconds ago, so it is not asked: the sound goes as far as the file does.
fn written(file: &Path, start_ms: u64, count: u64) -> Result<Vec<f32>, String> {
    let mut file = File::open(file).map_err(|e| e.to_string())?;
    let start = sound_begins(&mut file)?.saturating_add(samples_in(start_ms).saturating_mul(2));
    file.seek(SeekFrom::Start(start))
        .map_err(|e| e.to_string())?;
    let mut bytes = Vec::new();
    file.take(count.saturating_mul(2))
        .read_to_end(&mut bytes)
        .map_err(|e| e.to_string())?;
    let samples = bytes.as_chunks().0.iter();
    Ok(samples
        .map(|two| f32::from(i16::from_le_bytes(*two)) / 32_768.0)
        .collect())
}

/// Where the samples begin in a WAV as `audio::writer::MonoWav` writes it. Any other is refused: it would be noise.
pub(super) fn sound_begins(file: &mut File) -> Result<u64, String> {
    let mut head = [0; 12];
    file.read_exact(&mut head).map_err(|e| e.to_string())?;
    if &head[..4] != b"RIFF" || &head[8..] != b"WAVE" {
        return Err("this is no WAV".into());
    }
    let mut ours = false;
    loop {
        let mut chunk = [0; 8];
        file.read_exact(&mut chunk).map_err(|e| e.to_string())?;
        let size = u32::from_le_bytes([chunk[4], chunk[5], chunk[6], chunk[7]]);
        match &chunk[..4] {
            b"data" if ours => return file.stream_position().map_err(|e| e.to_string()),
            b"data" => return Err("this WAV is not the recorder's".into()),
            b"fmt " if size >= 16 => {
                let mut format = [0; 16];
                file.read_exact(&mut format).map_err(|e| e.to_string())?;
                let (channels, bits) = ([format[2], format[3]], [format[14], format[15]]);
                let rate = u32::from_le_bytes([format[4], format[5], format[6], format[7]]);
                ours = channels == [1, 0] && bits == [16, 0] && rate == TARGET_RATE;
                skip(file, size - 16)?;
            }
            _ => skip(file, size)?,
        }
    }
}

/// The parts of a WAV lie on even places.
fn skip(file: &mut File, size: u32) -> Result<(), String> {
    let next = i64::from(size) + i64::from(size % 2);
    file.seek(SeekFrom::Current(next))
        .map_err(|e| e.to_string())?;
    Ok(())
}

/// A piece of an earlier recording's file as the server keeps it: Ogg Opus or WAV, or FLAC, as this app uploaded before it
/// used Opus. An error says nothing of the file's name.
pub fn of_old(file: &Path, place: Place) -> Result<Clip, String> {
    let mut start = [0; 4];
    let read = File::open(file).and_then(|mut file| file.read(&mut start));
    if read.map_err(|e| e.to_string())? == 4 && &start == b"fLaC" {
        return of_flac(file, place);
    }
    Clip::read(file, place.start_ms, place.end_ms)
}

/// Read from its beginning, block by block; only the piece is kept, its sides mixed to one. A file that breaks off or was
/// damaged is an error: nothing of it is played.
fn of_flac(file: &Path, place: Place) -> Result<Clip, String> {
    let mut reader = claxon::FlacReader::open(file).map_err(|e| e.to_string())?;
    let info = reader.streaminfo();
    if info.sample_rate == 0 || info.channels == 0 {
        return Err("this FLAC says nothing of its sound".into());
    }
    let frame = |ms: u64| ms.saturating_mul(u64::from(info.sample_rate)) / 1000;
    let end_ms = place.end_ms.min(place.start_ms.saturating_add(MAX_MS));
    let (start, end) = (frame(place.start_ms), frame(end_ms));
    let full = (1u64 << (info.bits_per_sample.clamp(1, 32) - 1)) as f32 * info.channels as f32;
    let (mut kept, mut at, mut room) = (Vec::new(), 0u64, Vec::new());
    let mut blocks = reader.blocks();
    while at < end {
        let Some(block) = blocks.read_next_or_eof(room).map_err(|e| e.to_string())? else {
            break;
        };
        let frames = u64::from(block.duration());
        let (from, to) = (start.saturating_sub(at).min(frames), (end - at).min(frames));
        kept.extend((from as u32..to as u32).map(|n| {
            let mixed: i64 = (0..block.channels())
                .map(|side| i64::from(block.sample(side, n)))
                .sum();
            mixed as f32 / full
        }));
        at += frames;
        room = block.into_buffer();
    }
    Clip::new(Resampler::new(info.sample_rate, TARGET_RATE).process(&kept))
}

/// How loud each part of a piece is, from 0 to 1, its loudest part 1: the bars of the panel.
pub fn levels(clip: &Clip) -> Vec<f32> {
    let samples = clip.samples();
    let bars = BARS.min(samples.len());
    let peak = |part: &[f32]| {
        part.iter()
            .fold(0.0f32, |most, sample| most.max(sample.abs()))
    };
    let most = peak(samples).max(f32::MIN_POSITIVE);
    let part = |n: usize| &samples[n * samples.len() / bars..(n + 1) * samples.len() / bars];
    // Two digits: this goes to the page as text.
    (0..bars)
        .map(|n| (peak(part(n)) / most * 100.0).round() / 100.0)
        .collect()
}

// ---- What waits, and whose turn it is ----------------------------------------------------------------------------

struct Waiting {
    recording: String,
    place: Place,
    clip: Clip,
    since: Instant,
}

/// The pieces of earlier recordings that were cut out and wait for a press, all of one account.
#[derive(Default)]
pub struct Shelf {
    owner: String,
    pieces: VecDeque<Waiting>,
}

impl Shelf {
    /// More cards than this never stand in a call window at once.
    pub const MOST: usize = 12;

    const fn new() -> Self {
        Self {
            owner: String::new(),
            pieces: VecDeque::new(),
        }
    }

    pub fn put(&mut self, owner: &str, recording: &str, place: Place, clip: Clip) {
        if self.owner != owner {
            self.pieces.clear();
            self.owner = owner.to_owned();
        }
        self.pieces
            .retain(|piece| piece.recording != recording || piece.place != place);
        if self.pieces.len() == Self::MOST {
            self.pieces.pop_front();
        }
        self.pieces.push_back(Waiting {
            recording: recording.to_owned(),
            place,
            clip,
            since: Instant::now(),
        });
    }

    /// `deleted`: whether this recording was deleted since then.
    pub fn get(
        &self,
        owner: &str,
        recording: &str,
        place: Place,
        deleted: impl Fn(&str, Instant) -> bool,
    ) -> Option<Clip> {
        self.pieces
            .iter()
            .find(|piece| {
                self.owner == owner && piece.recording == recording && piece.place == place
            })
            .filter(|piece| !deleted(recording, piece.since))
            .map(|piece| piece.clip.clone())
    }

    pub fn clear(&mut self) {
        self.pieces.clear();
    }
}

/// Which recording the newest call lies in. A call before it has no sound here any more: its words must never be looked for
/// in the files of the next one.
#[derive(Default)]
pub struct Newest(Option<(String, String)>);

impl Newest {
    const fn new() -> Self {
        Self(None)
    }

    pub fn is(&mut self, call: &str, recording: Option<String>) {
        self.0 = recording.map(|recording| (call.to_owned(), recording));
    }

    pub fn recording(&self, call: &str) -> Option<&str> {
        let (newest, recording) = self.0.as_ref()?;
        (newest == call).then_some(recording)
    }

    pub fn call(&self, recording: &str) -> Option<&str> {
        let (call, newest) = self.0.as_ref()?;
        (newest == recording).then_some(call)
    }

    pub fn forget(&mut self) {
        self.0 = None;
    }
}

/// One proof plays at a time, and the last press counts: what was stopped while it was still fetched never starts, and the
/// end of one never stops the next.
#[derive(Default)]
pub struct Turns(Mutex<u64>);

impl Turns {
    const fn new() -> Self {
        Self(Mutex::new(0))
    }

    /// Ends what plays; the number belongs to what comes now.
    pub fn next(&self, stop: impl FnOnce()) -> u64 {
        let mut turn = lock(&self.0);
        *turn += 1;
        stop();
        *turn
    }

    /// Starts it, unless another press came since.
    pub fn start(&self, mine: u64, play: impl FnOnce()) -> bool {
        let turn = lock(&self.0);
        if *turn == mine {
            play();
        }
        *turn == mine
    }

    /// Ends this one, if it is still its turn.
    pub fn end(&self, mine: u64, stop: impl FnOnce()) {
        let mut turn = lock(&self.0);
        if *turn == mine {
            *turn += 1;
            stop();
        }
    }
}

fn lock<T>(what: &Mutex<T>) -> MutexGuard<'_, T> {
    what.lock().unwrap_or_else(|p| p.into_inner())
}

/// Why a proof is only read now, in the page's words.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Cannot {
    /// The app does not play proofs yet.
    Off,
    /// Nobody is certain of headphones, or they were taken off.
    Headphones,
    /// Only the person can say whether this device is a headset, and nothing plays before they did.
    Ask,
    /// This computer would record what it plays.
    Computer,
    NoSound,
    /// It did not come now, and may the next time: no connection, a busy server, or the app is locked.
    Later,
}

impl From<Why> for Cannot {
    fn from(why: Why) -> Self {
        match why {
            Why::Off => Self::Off,
            Why::NoOutput | Why::Speakers | Why::NotCertain | Why::Changed => Self::Headphones,
            Why::Ask => Self::Ask,
            Why::WholeSystem | Why::InRecording => Self::Computer,
            Why::NoSound => Self::NoSound,
        }
    }
}

// ---- In the app --------------------------------------------------------------------------------------------------

static TURNS: Turns = Turns::new();
static SHELF: Mutex<Shelf> = Mutex::new(Shelf::new());
/// The call this computer records, or recorded last: its files stay for a while after its end.
static NEWEST: Mutex<Newest> = Mutex::new(Newest::new());
/// One recording is fetched at a time, so the second proof of the same one finds it here.
static FETCH: tokio::sync::Mutex<()> = tokio::sync::Mutex::const_new(());

/// The record of a call opens under this name, for the recording that runs now. A record that begins again after a fault
/// has a new name and the same recording.
pub fn named(app: &AppHandle, call: &str) {
    // The recorder first: nobody holds this list while he asks it.
    let runs = recorded_now(app);
    lock(&NEWEST).is(call, runs);
}

/// The call this computer records now, by its recording. Who only wants to know it asks here, and never holds the recorder.
pub fn recorded_now(app: &AppHandle) -> Option<String> {
    let runs = app.state::<AppState>().capture.info();
    runs.filter(|info| info.mode == RecordingMode::Call).map(|info| info.client_ref)
}

/// The recording of the newest call, by the name its record gave it. None: another call, or it had no recording.
pub fn recording_of(call: &str) -> Option<String> {
    lock(&NEWEST).recording(call).map(str::to_owned)
}

/// The name of the newest call, by its recording. None: its record has not opened yet, or it is another recording.
pub fn call_of(recording: &str) -> Option<String> {
    lock(&NEWEST).call(recording).map(str::to_owned)
}

/// A sign-in ends: nothing of it is heard any more.
pub fn forget() {
    TURNS.next(play::stop);
    lock(&NEWEST).forget();
    lock(&SHELF).clear();
}

/// Whether a proof can be heard now.
#[derive(Debug, Serialize)]
pub struct Ready {
    /// None: it can.
    cannot: Option<Cannot>,
    levels: Vec<f32>,
    /// The device that is asked about ([`Cannot::Ask`]).
    #[serde(skip_serializing_if = "Option::is_none")]
    device: Option<String>,
}

/// Makes a proof ready, without a sound: asked when its card comes. An earlier recording is fetched only where it could be
/// heard now, so without headphones nothing is loaded.
#[tauri::command]
pub async fn madad_hear_ready(app: AppHandle, proof: Proof) -> Ready {
    let cannot = match clip_of(&app, &proof).await {
        Ok((_, clip)) => {
            return Ready {
                cannot: None,
                levels: levels(&clip),
                device: None,
            };
        }
        Err(cannot) => cannot,
    };
    let device = match cannot {
        Cannot::Ask => away(|| play::facts().output).await.ok().flatten(),
        _ => None,
    };
    Ready {
        cannot: Some(cannot),
        levels: Vec::new(),
        device: device.map(|device| device.name),
    }
}

/// "Is this a headset?" is answered, in the call window or in the settings: kept for this device on this computer. What
/// plays stops, for it may be this one that is no headset.
#[tauri::command]
pub async fn madad_headset(app: AppHandle, device: String, headset: bool) -> AppResult<()> {
    TURNS.next(play::stop);
    let dir = app.state::<AppState>().data_dir.clone();
    let kept = away(move || play::answers::keep(&dir, &device, headset)).await;
    // What was pressed while it was being kept has read the old answer.
    TURNS.next(play::stop);
    kept.ok()
        .and_then(Result::ok)
        .ok_or_else(|| AppError::msg("This could not be saved. Please try again."))
}

/// A device that was asked about, for the settings.
#[derive(Debug, Serialize)]
pub struct Headset {
    device: String,
    headset: bool,
}

/// Every answer that is kept: empty where nobody was ever asked. None: this app does not play yet, so nobody is asked.
#[tauri::command]
pub async fn madad_headsets(app: AppHandle) -> Option<Vec<Headset>> {
    if !play::ON {
        return None;
    }
    let answers = answers(&app).await.unwrap_or_default();
    let all = answers.all().map(|(device, headset)| Headset {
        device: device.to_owned(),
        headset,
    });
    Some(all.collect())
}

async fn answers(app: &AppHandle) -> Result<Answers, Cannot> {
    let dir = app.state::<AppState>().data_dir.clone();
    away(move || Answers::read(&dir)).await
}

/// Plays a proof into the headphones. The answer comes when it is over: none when it was heard or stopped, else why it is
/// only read.
#[tauri::command]
pub async fn madad_hear(window: WebviewWindow, proof: Proof) -> Option<Cannot> {
    let turn = TURNS.next(play::stop);
    let app = window.app_handle().clone();
    let (sound, clip) = match clip_of(&app, &proof).await {
        Ok(found) => found,
        Err(cannot) => return Some(cannot),
    };
    let owner = app.state::<AppState>().sign_in_id();
    let may = || {
        window.is_visible().unwrap_or(false)
            && (matches!(sound, Sound::Now { .. }) || (owner.is_some() && owner_now(&app) == owner))
    };
    let (tell, mut ended) = oneshot::channel();
    let done = move |end| {
        let _ = tell.send(end);
    };
    let answers = match answers(&app).await {
        Ok(answers) => answers,
        Err(cannot) => return Some(cannot),
    };
    if !may() || !TURNS.start(turn, || play::play(clip, answers, done)) {
        return None;
    }
    let mut look = tokio::time::interval(LOOK);
    loop {
        tokio::select! {
            end = &mut ended => return match end {
                Ok(End::TextOnly(why)) => Some(why.into()),
                Ok(End::Finished | End::Stopped) | Err(_) => None,
            },
            _ = look.tick() => if !may() {
                TURNS.end(turn, play::stop);
            },
        }
    }
}

/// Ends the proof that plays, and the one that is still being fetched.
#[tauri::command]
pub fn madad_hear_stop() {
    TURNS.next(play::stop);
}

/// Who is signed in here; none while the app is locked.
fn owner_now(app: &AppHandle) -> Option<String> {
    let state = app.state::<AppState>();
    if state.lock.is_locked() {
        None
    } else {
        state.sign_in_id()
    }
}

async fn clip_of(app: &AppHandle, proof: &Proof) -> Result<(Sound, Clip), Cannot> {
    let sound = proof.sound().ok_or(Cannot::NoSound)?;
    let answers = answers(app).await?;
    away(move || play::could_play(answers))
        .await?
        .map_err(Cannot::from)?;
    let clip = match &sound {
        Sound::Now { call, side, place } => {
            let dir = folder(app, call).ok_or(Cannot::NoSound)?;
            let (side, place) = (*side, *place);
            away(move || of_now(&dir, side, place, PATIENCE))
                .await?
                .map_err(|_| Cannot::NoSound)?
        }
        Sound::Old { recording, place } => earlier(app, recording, *place).await?,
    };
    Ok((sound, clip))
}

/// Work that waits for the disk or the system, away from the threads the app answers on.
async fn away<T: Send + 'static>(work: impl FnOnce() -> T + Send + 'static) -> Result<T, Cannot> {
    tokio::task::spawn_blocking(work)
        .await
        .map_err(|_| Cannot::NoSound)
}

/// The folder of this call's recording. Its name is the recording's own, never a page's.
fn folder(app: &AppHandle, call: &str) -> Option<PathBuf> {
    let root = app.state::<AppState>().data_dir.join("recordings");
    lock(&NEWEST)
        .recording(call)
        .map(|recording| root.join(recording))
}

/// A piece of an earlier recording: from the shelf, from a file fetched a moment ago, or from the server.
async fn earlier(app: &AppHandle, recording: &str, place: Place) -> Result<Clip, Cannot> {
    let owner = owner_now(app).ok_or(Cannot::Later)?;
    let waits = || lock(&SHELF).get(&owner, recording, place, playback_cache::forgotten_since);
    if let Some(clip) = waits() {
        return Ok(clip);
    }
    let _one = FETCH.lock().await;
    if let Some(clip) = waits() {
        return Ok(clip);
    }
    let started = Instant::now();
    let name = copy_name(recording).ok_or(Cannot::NoSound)?;
    let root = playback_cache::root(&app.path().app_cache_dir().map_err(|_| Cannot::NoSound)?);
    let file = match playback_cache::cached(&root, &name) {
        Some(file) => file,
        None => fetch(app, recording, &root, &name).await?,
    };
    // Signed out, another account, or deleted meanwhile: neither the file nor the piece stays.
    if owner_now(app).as_ref() != Some(&owner)
        || playback_cache::forgotten_since(recording, started)
    {
        let _ = std::fs::remove_file(&file);
        return Err(Cannot::NoSound);
    }
    let reads = file.clone();
    // A file from outside: whatever stands in it, the app and a running recording go on.
    let clip = away(move || {
        let broke = |broke: Broke| format!("broke at {}", broke.0);
        let (mut reader, ()) = Apart::start("el-hear", || ((), ())).map_err(broke)?;
        reader
            .with(move |()| of_old(&reads, place))
            .map_err(broke)?
    })
    .await?;
    tauri::async_runtime::spawn(tidy(file));
    let clip = clip.map_err(|error| {
        eprintln!("[echoledger] proof: an earlier recording could not be read ({error})");
        Cannot::NoSound
    })?;
    lock(&SHELF).put(&owner, recording, place, clip.clone());
    Ok(clip)
}

/// The recording's file from the server, whole: Opus takes about 15 MB for an hour.
async fn fetch(
    app: &AppHandle,
    recording: &str,
    root: &Path,
    name: &str,
) -> Result<PathBuf, Cannot> {
    let api = app.state::<AppState>().api().map_err(|e| later(&e))?;
    let detail = api.session(recording).await.map_err(|e| later(&e))?;
    // None when its sound was deleted, is in Trash or is not there yet.
    let url = detail["playback_url"].as_str().ok_or(Cannot::NoSound)?;
    // What an app that quit left behind goes first.
    playback_cache::prune(root, None, SystemTime::now());
    std::fs::create_dir_all(root).map_err(|_| Cannot::NoSound)?;
    let file = root.join(name);
    api.download_audio(url, &file)
        .await
        .map_err(|e| later(&e))?;
    Ok(file)
}

/// Whether asking again can help.
fn later(error: &AppError) -> Cannot {
    match error {
        AppError::Network(_) => Cannot::Later,
        AppError::Server { status, .. } if *status == 429 || *status >= 500 => Cannot::Later,
        _ => Cannot::NoSound,
    }
}

/// The fetched file goes when no proof asked for it for [`KEEP`] (each time one does, `playback_cache::cached` notes it).
async fn tidy(file: PathBuf) {
    tokio::time::sleep(KEEP).await;
    let used = std::fs::metadata(&file).and_then(|meta| meta.modified());
    let since = used.ok().and_then(|used| used.elapsed().ok());
    if since.is_some_and(|since| since + LOOK >= KEEP) {
        let _ = std::fs::remove_file(&file);
    }
}
