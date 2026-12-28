//! What stood on the screen of a call stays with its recording: the last record of every line is kept in one file when the
//! call is over, and sent once when the recording and its live captions are on the server (docs/MADAD_API.md,
//! `PUT /api/madad/calls/{session}/lines`). Lines only: never a card, a sentence or the deal.
//!
//! # Where the file waits
//!
//! - First in the folder of the recording itself ([`FILE`]). So whatever throws the recording away (Discard, Undo, a rule
//!   that keeps nothing, a start after a crash) takes the lines with it, and nobody has to think of them.
//! - Once the recording is on the server its folder goes. Then the file moves to [`FOLDER`], under the id of the session,
//!   with the account and the workspace it was sent as. It goes with that account only.
//!
//! It is deleted as soon as the server has it or says that it never will, at once when the recording is saved as audio only
//! or deleted (in the library here too), and after [`KEPT_FOR`] in any case. It holds what people said, like the captions
//! that wait beside the recording: nothing of it is ever in a log line or an error.

use std::collections::{BTreeMap, VecDeque};
use std::fs::{self, File};
use std::io::Write;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex, MutexGuard, OnceLock};
use std::time::{Duration, Instant, SystemTime};

use madad_record::output::Message;
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use crate::error::AppError;
use crate::my_account::{AccountReply, safe_id};
use crate::net::api::ApiClient;
use crate::net::sync::paths;
use crate::net::uploader::{DiscardQueue, PendingUpload};
use crate::owner::{Owner, may_upload};

/// The file in the folder of a recording.
pub const FILE: &str = "last-records.json";
/// The folder of the files whose recording is on the server.
pub const FOLDER: &str = "last_records";
/// So long the lines of a call wait, counted from its end.
pub const KEPT_FOR: Duration = Duration::from_secs(14 * 24 * 60 * 60);

/// After an answer that may be another one later it is tried again after this long, then after twice as long, and so on.
const FIRST_PAUSE: Duration = Duration::from_secs(60);
const LONGEST_PAUSE: Duration = Duration::from_secs(6 * 60 * 60);
/// A short call can be on the server before its last words are done. So many uploads are remembered for that.
const REMEMBERED: usize = 20;

/// The lines of a call that is over, as the record gave them. No `Debug`: they are what people said.
pub struct Last {
    /// The recording's client_ref, which is also the name of its folder.
    pub recording: Arc<str>,
    pub contract: String,
    /// The record's whole snapshot, in its parts.
    pub parts: Vec<Message>,
}

impl Last {
    /// Every line of the snapshot once, in its order, and nothing else that stands in it.
    fn lines(&self) -> Vec<Value> {
        #[derive(Deserialize)]
        struct Part {
            data: Data,
        }
        #[derive(Deserialize)]
        struct Data {
            #[serde(default)]
            lines: Vec<Value>,
        }
        self.parts
            .iter()
            .filter_map(|part| serde_json::from_str::<Part>(&part.json).ok())
            .flat_map(|part| part.data.lines)
            .collect()
    }
}

/// Whose a session is: the account it was sent as and the workspace this computer was in.
#[derive(Clone, Default, PartialEq, Serialize, Deserialize)]
struct Whose {
    #[serde(default)]
    owner: Option<Owner>,
    /// Its name: the server's settings say no more of it.
    #[serde(default)]
    workspace: Option<String>,
}

/// The file.
#[derive(Serialize, Deserialize)]
struct Kept {
    #[serde(flatten)]
    whose: Whose,
    contract: String,
    lines: Vec<Value>,
}

/// A recording that reached the server.
struct Uploaded {
    recording: String,
    session: String,
    whose: Whose,
    transcribe: bool,
}

/// A file in [`FOLDER`].
struct Waits {
    /// `None`: another program held the file when it was looked at. Nobody sends it before it could be read.
    whose: Option<Whose>,
    /// Not before this moment. `None`: now.
    again: Option<Instant>,
    pause: Duration,
}

#[derive(Default)]
struct Inner {
    uploaded: VecDeque<Uploaded>,
    /// By session. Read from the disk once; only this process writes there.
    waiting: Option<BTreeMap<String, Waits>>,
}

/// Why a file could not be read.
#[derive(Debug, PartialEq, Eq)]
enum Unread {
    /// It is gone, or no lines of a call: no use to anybody.
    Useless,
    /// The disk or another program (a virus scanner) refuses it now, and nothing says that it is broken.
    NotNow,
}

/// What an answer of the server means for the file.
#[derive(Debug, PartialEq, Eq)]
enum Then {
    /// The server has the lines, or will never take them.
    Delete,
    Wait,
}

pub struct LastRecords {
    data_dir: PathBuf,
    /// Held for every step on the disk, so a file never appears behind a deletion or an upload that did not see it.
    inner: Mutex<Inner>,
}

/// The ones of this app.
pub fn here(data_dir: &Path) -> &'static LastRecords {
    static HERE: OnceLock<LastRecords> = OnceLock::new();
    HERE.get_or_init(|| LastRecords::in_dir(data_dir))
}

/// Keeps the lines on a thread of its own: nothing of the call or the recording waits for the disk.
pub fn keep_apart(kept: &'static LastRecords, last: Last) {
    let run = move || kept.keep(&last);
    if let Err(e) = std::thread::Builder::new()
        .name("el-last-records".into())
        .spawn(run)
    {
        failed("kept", &e);
    }
}

impl LastRecords {
    pub fn in_dir(data_dir: &Path) -> Self {
        Self {
            data_dir: data_dir.to_path_buf(),
            inner: Mutex::default(),
        }
    }

    fn inner(&self) -> MutexGuard<'_, Inner> {
        self.inner.lock().unwrap_or_else(|p| p.into_inner())
    }

    fn folder(&self) -> PathBuf {
        self.data_dir.join(FOLDER)
    }

    fn waiting_file(&self, session: &str) -> PathBuf {
        self.folder().join(format!("{session}.json"))
    }

    /// The call is over: its lines wait beside its recording, or for its session when the recording is on the server
    /// already. A recording that is gone, or on its way out, keeps none.
    pub fn keep(&self, last: &Last) {
        let lines = last.lines();
        if lines.is_empty() || !safe_id(&last.recording) {
            return;
        }
        let mut kept = Kept {
            whose: Whose::default(),
            contract: last.contract.clone(),
            lines,
        };
        let mut inner = self.inner();
        let there = inner
            .uploaded
            .iter()
            .find(|one| *one.recording == *last.recording);
        if let Some(there) = there {
            if there.transcribe {
                kept.whose = there.whose.clone();
                let session = there.session.clone();
                self.wait(&mut inner, &session, &kept, None);
            }
            return;
        }
        let folder = paths::recordings(&self.data_dir).join(&*last.recording);
        if !folder.is_dir() || crate::recovery::is_leaving(&folder) {
            return;
        }
        if let Err(e) = write(&folder.join(FILE), &kept, None) {
            failed("kept", &e);
        }
    }

    /// The recording is on the server as `session`, and its folder goes next: its lines wait for the session from here on.
    /// `current` is the account it was sent as, `workspace` the name of the workspace it went to.
    pub fn uploaded(
        &self,
        item: &PendingUpload,
        session: &str,
        current: Option<&Owner>,
        workspace: Option<&str>,
    ) {
        if !safe_id(session) {
            return;
        }
        let whose = Whose {
            owner: current.cloned(),
            workspace: workspace.map(str::to_string),
        };
        let mut inner = self.inner();
        let file = item.dir.join(FILE);
        if item.transcribe
            && let Ok(made) = fs::metadata(&file).and_then(|of| of.modified())
            && let Ok(mut kept) = read_last_chance::<Kept>(&file)
        {
            kept.whose = whose.clone();
            self.wait(&mut inner, session, &kept, Some(made));
        }
        remove(&file);
        // The number of a recording can change on its way up; the name of its folder never does.
        let recording = item.id();
        inner.uploaded.retain(|one| one.recording != recording);
        inner.uploaded.push_back(Uploaded {
            recording,
            session: session.to_string(),
            whose,
            transcribe: item.transcribe,
        });
        while inner.uploaded.len() > REMEMBERED {
            inner.uploaded.pop_front();
        }
    }

    /// The session a recording went to since the app started.
    pub fn session_of(&self, recording: &str) -> Option<String> {
        self.inner().uploaded.iter().find(|one| one.recording == recording).map(|one| one.session.clone())
    }

    /// Whether a recording that went to the server since the app started was to be transcribed there.
    pub fn was_transcribed(&self, recording: &str) -> Option<bool> {
        self.inner().uploaded.iter().find(|one| one.recording == recording).map(|one| one.transcribe)
    }

    /// This session is deleted: its lines are never sent, also when they are not written yet.
    pub fn forget(&self, session: &str) {
        let mut inner = self.inner();
        inner.uploaded.retain(|one| one.session != session);
        self.delete(&mut inner, session);
    }

    /// At the start of every round of uploads: what is saved as audio only, deleted or too old goes, sent or not.
    pub fn tidy(&self, uploads: &[PendingUpload], deleted: &[String], now: SystemTime) {
        for session in deleted {
            self.forget(session);
        }
        let mut inner = self.inner();
        for item in uploads.iter().filter(|item| !item.transcribe) {
            remove(&item.dir.join(FILE));
        }
        for recording in names(&paths::recordings(&self.data_dir)) {
            let file = recording.join(FILE);
            if is_old(&file, now) {
                remove(&file);
            }
        }
        let old: Vec<String> = self
            .waiting(&mut inner)
            .keys()
            .filter(|session| is_old(&self.waiting_file(session), now))
            .cloned()
            .collect();
        for session in old {
            self.delete(&mut inner, &session);
        }
    }

    /// Whether lines can be sent now as `current`.
    pub fn is_due(&self, current: Option<&Owner>, now: Instant) -> bool {
        !self.due(current, now).is_empty()
    }

    fn due(&self, current: Option<&Owner>, now: Instant) -> Vec<String> {
        let mut inner = self.inner();
        self.look_again(&mut inner, now);
        self.waiting(&mut inner)
            .iter()
            .filter(|(_, waits)| {
                waits
                    .whose
                    .as_ref()
                    .is_some_and(|whose| may_upload(whose.owner.as_ref(), current))
                    && waits.may_go(now)
            })
            .map(|(session, _)| session.clone())
            .collect()
    }

    /// The files that could not be read before: whose they are, now that they can.
    fn look_again(&self, inner: &mut Inner, now: Instant) {
        let unread: Vec<String> = self
            .waiting(inner)
            .iter()
            .filter(|(_, waits)| waits.whose.is_none() && waits.may_go(now))
            .map(|(session, _)| session.clone())
            .collect();
        for session in unread {
            match read::<Whose>(&self.waiting_file(&session)) {
                Ok(whose) => {
                    self.waiting(inner).insert(session, Waits::new(Some(whose)));
                }
                Err(Unread::Useless) => self.delete(inner, &session),
                Err(Unread::NotNow) => self.pause(inner, &session, None),
            }
        }
    }

    /// Sends what is due, for `current`, the account `api` is signed in as, while this computer is in `workspace`. Without a
    /// network the rest waits too.
    pub async fn send(&self, api: &ApiClient, current: Option<&Owner>, workspace: Option<&str>) {
        // What was deleted while this round ran.
        for session in DiscardQueue::load(&paths::discards(&self.data_dir)).items {
            self.forget(&session);
        }
        for session in self.due(current, Instant::now()) {
            let file = self.waiting_file(&session);
            let kept = match read::<Kept>(&file) {
                Ok(kept) => kept,
                Err(Unread::Useless) => {
                    self.delete(&mut self.inner(), &session);
                    continue;
                }
                Err(Unread::NotNow) => {
                    self.pause(&mut self.inner(), &session, None);
                    continue;
                }
            };
            let same = kept
                .whose
                .workspace
                .as_deref()
                .is_some_and(|name| Some(name) == workspace);
            let body = json!({"contract": kept.contract, "lines": kept.lines});
            let path = format!("madad/calls/{session}/lines");
            let answer = api.account_request("PUT", &path, &body).await;
            let mut inner = self.inner();
            match answer {
                Ok(answer) if after(&answer, same) == Then::Delete => {
                    self.delete(&mut inner, &session);
                }
                Ok(answer) => self.pause(&mut inner, &session, answer.retry_after),
                // This computer is signed out: that says nothing about the lines.
                Err(AppError::NotPaired) => return,
                Err(_) => return self.pause(&mut inner, &session, None),
            }
        }
    }

    /// The files that wait for the server. What is no file of lines goes.
    fn waiting<'a>(&self, inner: &'a mut Inner) -> &'a mut BTreeMap<String, Waits> {
        inner.waiting.get_or_insert_with(|| {
            let mut waiting = BTreeMap::new();
            for file in names(&self.folder()) {
                let session = file
                    .file_name()
                    .and_then(|name| name.to_str())
                    .and_then(|name| name.strip_suffix(".json"))
                    .filter(|session| safe_id(session));
                let whose = match read::<Whose>(&file) {
                    Ok(whose) => Some(Some(whose)),
                    Err(Unread::NotNow) => Some(None),
                    Err(Unread::Useless) => None,
                };
                match session.zip(whose) {
                    Some((session, whose)) => {
                        waiting.insert(session.to_string(), Waits::new(whose));
                    }
                    None => remove(&file),
                }
            }
            waiting
        })
    }

    fn wait(&self, inner: &mut Inner, session: &str, kept: &Kept, made: Option<SystemTime>) {
        let written = fs::create_dir_all(self.folder())
            .and_then(|()| write(&self.waiting_file(session), kept, made));
        match written {
            Ok(()) => {
                self.waiting(inner)
                    .insert(session.to_string(), Waits::new(Some(kept.whose.clone())));
            }
            Err(e) => failed("kept", &e),
        }
    }

    fn delete(&self, inner: &mut Inner, session: &str) {
        if self.waiting(inner).remove(session).is_some() {
            remove(&self.waiting_file(session));
        }
    }

    fn pause(&self, inner: &mut Inner, session: &str, at_least: Option<u64>) {
        if let Some(waits) = self.waiting(inner).get_mut(session) {
            let pause = waits.pause.max(Duration::from_secs(at_least.unwrap_or(0)));
            waits.again = Some(Instant::now() + pause.min(LONGEST_PAUSE));
            waits.pause = (waits.pause * 2).min(LONGEST_PAUSE);
        }
    }
}

impl Waits {
    fn new(whose: Option<Whose>) -> Self {
        Self {
            whose,
            again: None,
            pause: FIRST_PAUSE,
        }
    }

    fn may_go(&self, now: Instant) -> bool {
        self.again.is_none_or(|again| again <= now)
    }
}

/// The table of docs/MADAD_API.md. In another workspace than the one it was sent to a recording is not found, or nobody may
/// add to it, and it is still there: `same_workspace` says that this computer is in that one.
fn after(answer: &AccountReply, same_workspace: bool) -> Then {
    match (answer.status, answer.code.as_deref()) {
        _ if answer.ok => Then::Delete,
        (409, Some("keep_nothing" | "audio_only")) | (413 | 422, _) => Then::Delete,
        (403, Some("not_allowed")) | (404, Some("session_not_found")) if same_workspace => {
            Then::Delete
        }
        // The live captions are not there yet, the switch is off there, too many requests, a fault of the server.
        _ => Then::Wait,
    }
}

/// Whole or not at all, and never in a folder that is gone. `made`: when the call ended, for a file that moves.
fn write(path: &Path, kept: &Kept, made: Option<SystemTime>) -> std::io::Result<()> {
    let half = path.with_extension("json.tmp");
    let whole = serde_json::to_vec(kept)
        .map_err(std::io::Error::from)
        .and_then(|bytes| {
            let mut file = File::create(&half)?;
            file.write_all(&bytes)?;
            made.map_or(Ok(()), |made| file.set_modified(made))
        })
        .and_then(|()| fs::rename(&half, path));
    if whole.is_err() {
        remove(&half);
    }
    whole
}

fn read<T: DeserializeOwned>(path: &Path) -> Result<T, Unread> {
    let bytes = fs::read(path).map_err(|e| match e.kind() {
        std::io::ErrorKind::NotFound => Unread::Useless,
        _ => Unread::NotNow,
    })?;
    serde_json::from_slice(&bytes).map_err(|_| Unread::Useless)
}

/// For a file whose folder goes next: a scanner that looks at a new file lets it go within a moment.
fn read_last_chance<T: DeserializeOwned>(path: &Path) -> Result<T, Unread> {
    for _ in 0..3 {
        match read(path) {
            Err(Unread::NotNow) => std::thread::sleep(Duration::from_millis(50)),
            answer => return answer,
        }
    }
    read(path)
}

fn names(folder: &Path) -> Vec<PathBuf> {
    fs::read_dir(folder)
        .into_iter()
        .flatten()
        .flatten()
        .map(|entry| entry.path())
        .collect()
}

fn is_old(path: &Path, now: SystemTime) -> bool {
    fs::metadata(path)
        .and_then(|of| of.modified())
        .is_ok_and(|made| now.duration_since(made).is_ok_and(|age| age > KEPT_FOR))
}

fn remove(path: &Path) {
    if let Err(e) = fs::remove_file(path)
        && e.kind() != std::io::ErrorKind::NotFound
    {
        failed("deleted", &e);
    }
}

/// Only the kind of the fault: a path holds the name of whoever uses this computer.
fn failed(what: &str, e: &std::io::Error) {
    eprintln!(
        "[echoledger] the last records of a call could not be {what}: {:?}",
        e.kind()
    );
}

#[cfg(test)]
mod tests;
