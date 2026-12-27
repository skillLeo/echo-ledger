//! The call is saved in the file our user picked last, once it is over.
//!
//! - The pick waits beside the recording ([`FILE`]) and goes with it. A call nothing is kept of is never sent, so it is filed
//!   nowhere.
//! - Right before a recording goes to the server the app looks who else can see that file ([`file`]). Nobody: it goes there,
//!   without a question. Somebody, or nobody can say: it goes where it would have gone without a pick, and the page after the
//!   call asks once ([`Ask`]).
//! - Offline the recording waits, and its filing with it. Each try looks again: the file may have been shared since.
//! - What our user filed by hand meanwhile stays where they put it.
//!
//! A recording never waits for its filing: only what would stop its upload as well stops this. Nothing here writes a name or
//! an id into a log.

use std::collections::{BTreeMap, BTreeSet};
use std::path::Path;
use std::sync::atomic::{AtomicU32, Ordering};
use std::sync::{Mutex, MutexGuard};

use serde::Serialize;
use serde_json::{Value, json};
use tauri::{Manager, WebviewWindow};

use super::after::{asks, for_page, not_yet, refused};
use super::{hear, last_records};
use crate::AppState;
use crate::error::{AppError, AppResult};
use crate::my_account::safe_id;
use crate::net::api::ApiClient;
use crate::net::uploader::PendingUpload;

/// The file in a recording's folder: the picked one, and under it, once the recording is filed there, where it was before
/// (an empty line for nowhere).
pub const FILE: &str = "call-file.txt";

/// Who else can see a file. Both empty: nobody.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct Seen {
    /// None: the server cannot say.
    pub people: Option<usize>,
    /// Whoever has an open link to it.
    pub link: bool,
    /// Which people and which links. It never leaves this file: the page gets the number.
    #[serde(skip)]
    pub who: BTreeSet<String>,
}

impl Seen {
    fn by_nobody(&self) -> bool {
        self.people == Some(0) && !self.link
    }

    fn of(members: &Value) -> Self {
        let all = |key: &str| members[key].as_array();
        let called = |kind: &str, one: &Value, keys: [&str; 2]| format!("{kind} {}", keys.iter().find_map(|key| one[key].as_str()).unwrap_or_default());
        let (people, links) = (all("people"), all("links"));
        let who = people.into_iter().flatten().map(|one| called("person", one, ["email", "name"]));
        Self {
            people: people.map(Vec::len),
            link: links.is_some_and(|links| !links.is_empty()),
            who: who.chain(links.into_iter().flatten().map(|one| called("link", one, ["id", "url"]))).collect(),
        }
    }

    /// Somebody can see it whom the question `asked` did not count. "Other people may see it" was about anybody.
    fn by_others_than(&self, asked: &Self) -> bool {
        asked.people.is_some() && (self.people.is_none() || !self.who.is_subset(&asked.who))
    }
}

/// "Keep this call in James's file? 3 people can see it."
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Ask {
    /// The press names the question that stood on the page, so it never counts for a newer one.
    pub id: u32,
    pub file: String,
    /// Where the recording went without an answer; null for no file.
    pub was: Option<String>,
    #[serde(flatten)]
    pub seen: Seen,
}

/// By recording, until it is answered or the app ends.
static OPEN: Mutex<BTreeMap<String, Ask>> = Mutex::new(BTreeMap::new());

fn open() -> MutexGuard<'static, BTreeMap<String, Ask>> {
    OPEN.lock().unwrap_or_else(|p| p.into_inner())
}

/// The same question stays the one it is.
fn ask_about(recording: String, file: String, was: Option<String>, seen: Seen) {
    static LAST: AtomicU32 = AtomicU32::new(0);
    let mut all = open();
    if !all.get(&recording).is_some_and(|old| (&old.file, &old.was, &old.seen) == (&file, &was, &seen)) {
        all.insert(recording, Ask { id: LAST.fetch_add(1, Ordering::Relaxed) + 1, file, was, seen });
    }
}

/// The question about a recording, if there is one.
pub fn ask_of(recording: &str) -> Option<Ask> {
    open().get(recording).cloned()
}

/// The sign-in ends.
pub fn forget() {
    open().clear();
}

/// What became of a pick that was to be written beside its recording.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Kept {
    Written,
    /// The recorder makes the folder a moment after the recording started, and nobody else does. A recording that was thrown
    /// away has none either.
    NoFolder,
    Failed(std::io::ErrorKind),
}

/// Our user picked `file` for the call that is recorded as `recording`; `None` for nobody.
pub fn keep(recordings: &Path, recording: &str, file: Option<&str>) -> Kept {
    if !safe_id(recording) {
        return Kept::Failed(std::io::ErrorKind::InvalidInput);
    }
    let folder = recordings.join(recording);
    if !folder.is_dir() {
        return Kept::NoFolder;
    }
    let kept = match file {
        Some(file) => std::fs::write(folder.join(FILE), file),
        None => remove(&folder),
    };
    kept.map_or_else(|e| Kept::Failed(e.kind()), |()| Kept::Written)
}

/// Who our user picked for the call that is recorded as `recording`.
pub fn person_of(recordings: &Path, recording: &str) -> Option<String> {
    safe_id(recording).then(|| picked(&recordings.join(recording)))?.map(|picked| picked.file)
}

/// Our user filed the recording in `folder` by hand.
pub fn by_hand(folder: &Path) {
    let _ = remove(folder);
}

fn remove(folder: &Path) -> std::io::Result<()> {
    std::fs::remove_file(folder.join(FILE)).or_else(|e| if e.kind() == std::io::ErrorKind::NotFound { Ok(()) } else { Err(e) })
}

struct Picked {
    file: String,
    /// Where the recording was before it was filed; None as long as it is not.
    was: Option<Option<String>>,
}

fn picked(folder: &Path) -> Option<Picked> {
    let kept = std::fs::read_to_string(folder.join(FILE)).ok()?;
    let (file, was) = kept.split_once('\n').map_or((kept.as_str(), None), |(file, was)| (file, Some(was)));
    safe_id(file).then(|| Picked { file: file.to_owned(), was: was.map(|was| safe_id(was).then(|| was.to_owned())) })
}

/// What stops an upload too. Everything else is an answer that does not say it.
fn stops(e: &AppError) -> bool {
    matches!(e, AppError::Network(_) | AppError::NotPaired)
}

/// Who can see `file`. None: it is not there any more.
async fn who_sees(api: &ApiClient, file: &str) -> AppResult<Option<Seen>> {
    match api.project_members(file).await {
        Ok(answer) => Ok(Some(Seen::of(&answer))),
        Err(e) if stops(&e) => Err(e),
        Err(e) if e.code() == Some("client_not_found") => Ok(None),
        Err(_) => Ok(Some(Seen::default())),
    }
}

fn file_of(session: &Value) -> Option<String> {
    session["client"]["id"].as_str().map(str::to_owned)
}

/// Before `item` goes to the server, at every try: the file our user picked is its own as long as nobody else can see that
/// one. `persist` stores the item.
pub async fn file(api: &ApiClient, item: &mut PendingUpload, persist: &(dyn Fn(&PendingUpload) + Sync)) -> AppResult<()> {
    let Some(Picked { file, was: filed }) = picked(&item.dir) else { return Ok(()) };
    let was = filed.clone().unwrap_or_else(|| item.client_id.clone());
    // It is there already, or goes there without a pick too.
    if item.created_session_id.is_some() || was.as_ref() == Some(&file) {
        return Ok(());
    }
    // Its captions opened a session, and that one can be filed on every device.
    if let Some(session) = &item.server_session_id {
        match api.session(session).await {
            Err(e) if stops(&e) => return Err(e),
            Ok(there) => {
                let there = file_of(&there);
                if there != was {
                    open().remove(&item.id());
                    by_hand(&item.dir);
                    goes_to(item, there, persist);
                    return Ok(());
                }
            }
            // Not there: the upload finds out what becomes of it.
            Err(_) => {}
        }
    }
    match who_sees(api, &file).await? {
        None => {
            open().remove(&item.id());
            by_hand(&item.dir);
            goes_to(item, was, persist);
        }
        // Where it was is written down first: without that it could not go back.
        Some(seen) if seen.by_nobody() && (filed.is_some() || filed_from(&item.dir, &file, was.as_deref()).is_ok()) => {
            open().remove(&item.id());
            goes_to(item, Some(file), persist);
        }
        Some(seen) => {
            goes_to(item, was.clone(), persist);
            let seen = if seen.by_nobody() { Seen::default() } else { seen };
            ask_about(item.id(), file, was, seen);
        }
    }
    Ok(())
}

fn goes_to(item: &mut PendingUpload, place: Option<String>, persist: &(dyn Fn(&PendingUpload) + Sync)) {
    if item.client_id != place {
        item.client_id = place;
        persist(item);
    }
}

fn filed_from(folder: &Path, file: &str, was: Option<&str>) -> std::io::Result<()> {
    std::fs::write(folder.join(FILE), format!("{file}\n{}", was.unwrap_or_default()))
}

#[derive(Debug, PartialEq, Eq)]
pub enum Pressed {
    Filed,
    /// Our user filed the recording by hand meanwhile, and it stays there; or the file is gone.
    Nothing,
    /// Somebody can see the file whom the question did not count: nothing is done, and these are to be asked about.
    AskAgain(Seen),
}

/// The one button. It counts for those the question named.
pub async fn file_now(api: &ApiClient, session: &str, ask: &Ask) -> AppResult<Pressed> {
    if file_of(&api.session(session).await?) != ask.was {
        return Ok(Pressed::Nothing);
    }
    let Some(seen) = who_sees(api, &ask.file).await? else { return Ok(Pressed::Nothing) };
    if seen.by_others_than(&ask.seen) {
        return Ok(Pressed::AskAgain(seen));
    }
    api.update_session(session, &json!({ "client_id": ask.file })).await?;
    Ok(Pressed::Filed)
}

/// Whether the page after a call has to ask. Null as long as the recording is not on the server.
#[tauri::command]
pub async fn madad_filing(window: WebviewWindow, call: String) -> AppResult<Option<Ask>> {
    asks(&window)?;
    let Some(recording) = hear::recording_of(&call) else { return Ok(None) };
    let is_sent = last_records::here(&window.state::<AppState>().data_dir).session_of(&recording).is_some();
    Ok(ask_of(&recording).filter(|_| is_sent))
}

/// "Keep this call in James's file?" was pressed. `seen_changed`: others can see it than the page said, so it asks again.
#[tauri::command]
pub async fn madad_file_now(window: WebviewWindow, call: String, ask: u32) -> AppResult<bool> {
    asks(&window)?;
    let state = window.state::<AppState>();
    let over = || refused("call_over", "This call is over.");
    let recording = hear::recording_of(&call).ok_or_else(over)?;
    let changed = || refused("seen_changed", "Who can see that file has changed.");
    let ask = ask_of(&recording).ok_or_else(over).and_then(|now| if now.id == ask { Ok(now) } else { Err(changed()) })?;
    let session = last_records::here(&state.data_dir).session_of(&recording).ok_or_else(not_yet)?;
    let pressed = file_now(&state.api()?, &session, &ask).await.map_err(for_page)?;
    if let Pressed::AskAgain(seen) = pressed {
        ask_about(recording, ask.file, ask.was, seen);
        return Err(changed());
    }
    open().remove(&recording);
    if pressed == Pressed::Filed {
        let _ = crate::commands::refresh_library_inner(window.app_handle()).await;
    }
    Ok(pressed == Pressed::Filed)
}
