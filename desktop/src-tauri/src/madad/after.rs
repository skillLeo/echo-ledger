//! What the pages around a call ask the server for (docs/MADAD_API.md, MM-04a, MM-05 and MM-16b), and the file our user
//! picked before a call.
//!
//! - Every address is fixed here. A page names a call, a file or a fact, never an address.
//! - Only the call window asks, and never while the app is locked.
//! - Who may be on the call is a question. Nothing of a file is asked for before our user picked it ([`Picked`]).
//!
//! Nothing here writes a name, an id, an answer or what was typed into a log.

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::sync::{Mutex, MutexGuard};
use std::time::Duration;

use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use tauri::{AppHandle, Manager, WebviewWindow};

use super::filing::{self, Kept};
use super::{hear, last_records};
use crate::AppState;
use crate::audio::RecordingMode;
use crate::commands::NavigatePayload;
use crate::error::{AppError, AppResult};
use crate::my_account::safe_id;
use crate::net::models::CallerDto;
use crate::net::sync::paths;
use crate::net::uploader::{PendingUpload, UploadQueue};
use crate::overlay::call::CALL;
use crate::pending::{PendingDecision, PendingStore};

// ---- Who may ask, and what a refusal looks like --------------------------------------------------------------------

/// A refusal the page has its own words for.
pub(super) fn refused(code: &str, text: &str) -> AppError {
    AppError::coded(code, json!({ "text": text }))
}

fn may_ask(window: &str, locked: bool) -> AppResult<()> {
    if window != CALL {
        return Err(refused("not_allowed", "Only the call window can do that."));
    }
    if locked {
        return Err(refused("locked", "EchoLedger is locked."));
    }
    Ok(())
}

pub(super) fn asks(window: &WebviewWindow) -> AppResult<()> {
    may_ask(window.label(), window.state::<AppState>().lock.is_locked())
}

/// An id from a page: it goes into an address, so it can be nothing but an id.
fn id(id: &str) -> AppResult<&str> {
    if safe_id(id) {
        Ok(id)
    } else {
        Err(refused("not_found", "That is no longer on the server."))
    }
}

/// The server's refusal with its code and status, so the page can say it in its own language.
pub(super) fn for_page(e: AppError) -> AppError {
    let Some(status) = e.status() else { return e };
    let code = e.code().map_or_else(|| format!("http_{status}"), str::to_owned);
    AppError::coded(&code, json!({ "text": e.to_string(), "status": status }))
}

// ---- After a call --------------------------------------------------------------------------------------------------

/// Where a call that is over can be asked for.
#[derive(Debug, PartialEq, Eq)]
pub enum Place {
    /// On the server, under its session.
    Session(String),
    /// Its recording still waits on this computer.
    Here,
    /// Nothing is known here. A call that was only read has no recording, and the server knows it by the number this app
    /// gave it.
    ByNumber,
}

/// `open`: the session its live captions opened. `sent`: the session its recording went to since the app started.
pub fn place(recording: &str, open: Option<String>, waiting: &PendingStore, queue: &UploadQueue, sent: Option<String>) -> Place {
    let waits = waiting.find(recording);
    let goes = queue.items.iter().find(|item| item.id() == recording);
    let session = open
        .or_else(|| waits.and_then(PendingDecision::server_session_id).map(str::to_owned))
        .or_else(|| goes.and_then(PendingUpload::server_session))
        .or(sent)
        .filter(|session| safe_id(session));
    match session {
        Some(session) => Place::Session(session),
        None if waits.is_some() || goes.is_some() => Place::Here,
        None => Place::ByNumber,
    }
}

pub(super) fn place_of(state: &AppState, recording: &str) -> Place {
    let open = state.session_link.lock().unwrap_or_else(|p| p.into_inner()).session_for(recording);
    let sent = last_records::here(&state.data_dir).session_of(recording);
    let _queues = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    let waiting = PendingStore::load(&paths::pending(&state.data_dir));
    let queue = UploadQueue::load(&paths::uploads(&state.data_dir));
    place(recording, open, &waiting, &queue, sent)
}

/// Whether its recording has not left this computer yet.
fn waits_here(state: &AppState, recording: &str) -> bool {
    let _queues = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    PendingStore::load(&paths::pending(&state.data_dir)).find(recording).is_some()
        || UploadQueue::load(&paths::uploads(&state.data_dir)).items.iter().any(|item| item.id() == recording)
}

/// The moments between Stop and the queue: the recording is here, and nobody has said yet what becomes of it.
pub(super) fn is_on_its_way(state: &AppState, recording: &str) -> bool {
    let folder = paths::recordings(&state.data_dir).join(recording);
    state.capture.info().is_some_and(|info| info.client_ref == recording) || folder.is_dir() && !crate::recovery::is_leaving(&folder)
}

pub(super) fn not_yet() -> AppError {
    refused("not_yet", "The recording is still on this computer.")
}

/// What a call left. `not_yet`: its recording is still on this computer, so asking again brings more.
#[tauri::command]
pub async fn madad_after(window: WebviewWindow, call: String) -> AppResult<Value> {
    asks(&window)?;
    let state = window.state::<AppState>();
    let recording = hear::recording_of(&call).ok_or_else(|| refused("not_found", "This call is over."))?;
    let named = match place_of(&state, &recording) {
        Place::Session(session) => session,
        Place::Here => return Err(not_yet()),
        Place::ByNumber => id(&recording)?.to_owned(),
    };
    match state.api()?.call_after(&named).await {
        Err(e) if e.status() == Some(404) && named == recording && is_on_its_way(&state, &recording) => Err(not_yet()),
        answer => answer.map_err(for_page),
    }
}

/// What the main window opens on: the recording on the server, the one that still waits here, or the recordings when neither is
/// known yet.
fn shows(place: Place, recording: String, waits: bool) -> NavigatePayload {
    let (pending_id, recording_id) = match place {
        Place::Session(session) if !waits => (None, Some(session)),
        Place::Session(_) | Place::Here => (Some(recording), None),
        Place::ByNumber => (None, None),
    };
    NavigatePayload { view: "library".into(), pending_id, rename: false, recording_id, link: None, section: None }
}

/// "Open recording" on the page after a call: the main window comes to the front with it. The page names the call, never a recording.
#[tauri::command]
pub async fn madad_open_recording(window: WebviewWindow, call: String) -> AppResult<()> {
    asks(&window)?;
    let recording = hear::recording_of(&call).ok_or_else(|| refused("not_found", "This call is over."))?;
    let app = window.app_handle();
    let state = app.state::<AppState>();
    let payload = shows(place_of(&state, &recording), recording.clone(), waits_here(&state, &recording));
    crate::tray::show_main(app);
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
    Ok(())
}

/// "Open the full file" in the side panel: the main window comes to the front with the page of the person or project.
#[tauri::command]
pub async fn madad_open_file(window: WebviewWindow, file: String) -> AppResult<()> {
    asks(&window)?;
    let payload = NavigatePayload { view: "project".into(), pending_id: None, rename: false, recording_id: None, link: None, section: Some(id(&file)?.to_owned()) };
    let app = window.app_handle();
    crate::tray::show_main(app);
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
    Ok(())
}

/// What our user says about something that was learned, as the server takes it. No `Debug`: it holds what was typed.
#[derive(Deserialize, Serialize)]
#[serde(tag = "answer", rename_all = "snake_case")]
pub enum Answer {
    Right,
    Fix { text: String },
    NotImportant,
}

#[tauri::command]
pub async fn madad_answer(window: WebviewWindow, fact: String, answer: Answer) -> AppResult<Value> {
    asks(&window)?;
    window.state::<AppState>().api()?.answer_fact(id(&fact)?, &json!(answer)).await.map_err(for_page)
}

/// The answer to "Two prices. Which one is right?": one of the two, or nothing for "later".
fn chosen(fact: Option<&str>) -> AppResult<Value> {
    Ok(match fact {
        Some(fact) => json!({ "fact_id": id(fact)? }),
        None => json!({ "later": true }),
    })
}

#[tauri::command]
pub async fn madad_which(window: WebviewWindow, topic: String, fact: Option<String>) -> AppResult<Value> {
    asks(&window)?;
    window.state::<AppState>().api()?.answer_topic(id(&topic)?, &chosen(fact.as_deref())?).await.map_err(for_page)
}

// ---- Who the call is with ------------------------------------------------------------------------------------------

/// The file our user picked before a call. It waits for the start, and goes with the window: a call next week is not with
/// the person somebody thought of today.
#[derive(Debug, Default)]
pub struct Picked {
    waits: Option<String>,
    /// By recording: who its call is with, until that is written down beside it. `None`: nobody.
    unwritten: BTreeMap<String, Option<String>>,
    /// Goes on with every pick, so a file that is on its way to a call knows that a newer one was picked.
    turn: u32,
}

impl Picked {
    const fn new() -> Self {
        Self { waits: None, unwritten: BTreeMap::new(), turn: 0 }
    }

    fn change(&mut self, file: Option<String>) {
        self.waits = file;
        self.turn = self.turn.wrapping_add(1);
    }

    /// The call that is recorded as `recording` opens: the file that waits goes to it, as long as nobody picked again meanwhile
    /// ([`Self::is_newest`]).
    pub fn take(&mut self, recording: Option<&str>) -> Option<(String, u32)> {
        let file = self.waits.take()?;
        if let Some(recording) = recording {
            self.is_with(recording, Some(file.clone()));
        }
        Some((file, self.turn))
    }

    /// The call that is recorded as `recording` is with `file` from now on, whatever was to be written before.
    pub fn is_with(&mut self, recording: &str, file: Option<String>) {
        self.unwritten.insert(recording.to_owned(), file);
    }

    /// Writes down who that call is with. Until this says [`Kept::Written`] it stays known here.
    pub fn write(&mut self, recordings: &Path, recording: &str) -> Kept {
        let Some(file) = self.unwritten.get(recording) else { return Kept::Written };
        let kept = filing::keep(recordings, recording, file.as_deref());
        if kept == Kept::Written {
            self.unwritten.remove(recording);
        }
        kept
    }

    /// The same once more. `runs`: the call is still recorded, else this was the last time. Whether it is over with.
    fn write_again(&mut self, recordings: &Path, recording: &str, runs: bool) -> bool {
        let why = match self.write(recordings, recording) {
            Kept::Written => return true,
            _ if runs => return false,
            Kept::NoFolder => "its recording has no folder".to_owned(),
            Kept::Failed(e) => e.to_string(),
        };
        self.unwritten.remove(recording);
        eprintln!("[echoledger] who a call was with was never written down: {why}");
        true
    }

    /// The sign-in ends, or the window is closed with no call in it.
    fn forget(&mut self) {
        self.change(None);
        self.unwritten.clear();
    }

    pub fn is_newest(&self, turn: u32) -> bool {
        self.turn == turn
    }

    /// The call that runs gets it at once; without one it waits.
    pub fn pick(&mut self, file: Option<String>, runs: Option<String>, give: impl FnOnce(String, Option<String>)) {
        match runs {
            Some(call) => {
                self.change(None);
                give(call, file);
            }
            None => self.change(file),
        }
    }

    /// Who the call that is recorded now as `recording` is with, at this moment. A file that still waits is this call's: a pick
    /// in a call that runs never waits.
    pub fn person(&self, recordings: &Path, recording: &str) -> Option<String> {
        match self.unwritten.get(recording) {
            Some(file) => file.clone(),
            None => filing::person_of(recordings, recording).or_else(|| self.waits.clone()),
        }
    }

    /// Whether our user picked this very file. Anything else about a file is asked for only then.
    pub fn is(&self, file: &str) -> bool {
        self.waits.as_deref() == Some(file)
    }
}

static PICKED: Mutex<Picked> = Mutex::new(Picked::new());

fn picked() -> MutexGuard<'static, Picked> {
    PICKED.lock().unwrap_or_else(|p| p.into_inner())
}

/// The record of a call opened under this name: the file that waits goes to it.
pub fn opens(app: &AppHandle, call: &str) {
    let recording = hear::recording_of(call);
    let waits = picked().take(recording.as_deref());
    if waits.is_none() && let Some(recording) = recording {
        super::speak::look(app, recording, None);
    }
    if let Some((file, turn)) = waits {
        let (app, call) = (app.clone(), call.to_owned());
        // Asked from the worker itself, while it opens the record. Somebody picked in the call itself: the older one is not given any more.
        tauri::async_runtime::spawn(async move {
            let mut picked = picked();
            if picked.is_newest(turn) {
                give(&app, &mut picked, call, Some(file));
            }
        });
    }
}

/// The call that runs is with `file`: its record knows it from now on, and its recording is saved there.
fn give(app: &AppHandle, picked: &mut Picked, call: String, file: Option<String>) {
    if let Some(recording) = hear::recording_of(&call) {
        let recordings = paths::recordings(&app.state::<AppState>().data_dir);
        picked.is_with(&recording, file.clone());
        let kept = picked.write(&recordings, &recording);
        if kept != Kept::Written {
            if let Kept::Failed(e) = kept {
                eprintln!("[echoledger] who the call is with could not be written down yet: {e}");
            }
            let app = app.clone();
            tauri::async_runtime::spawn(write_later(&PICKED, recordings, recording.clone(), move |recording| hear::recorded_now(&app).as_deref() == Some(recording)));
        }
        // Also when nobody is picked any more: what was asked before is about another one, and our user is still our user.
        super::speak::look(app, recording, file.clone());
    }
    super::pick(call, file);
}

/// How soon it is tried again to write down who a call is with, and how often so soon: the folder of a recording is there a
/// moment after its start. Then once a second, as long as the call is recorded.
const SOON: Duration = Duration::from_millis(50);
const SO_SOON: u32 = 40;
const THEN: Duration = Duration::from_secs(1);

/// Writes down who the call is with once that can be done. Nothing waits for this, the recording least of all.
async fn write_later(picked: &Mutex<Picked>, recordings: PathBuf, recording: String, runs: impl Fn(&str) -> bool) {
    let mut tried = 0;
    loop {
        tokio::time::sleep(if tried < SO_SOON { SOON } else { THEN }).await;
        tried += 1;
        // The recorder is asked before anybody holds the pick.
        let runs = runs(&recording);
        if picked.lock().unwrap_or_else(|p| p.into_inner()).write_again(&recordings, &recording, runs) {
            return;
        }
    }
}

/// Who the call that is recorded as `recording` is with, at this moment: its next live stream is asked for with their names.
/// None: nobody was picked, or it is no call that is recorded now.
pub fn person_of(app: &AppHandle, recording: &str) -> Option<String> {
    // First, as in `madad_pick`: a record that opens meanwhile takes the file only after this.
    let picked = picked();
    if hear::recorded_now(app).as_deref() != Some(recording) {
        return None;
    }
    let recordings = paths::recordings(&app.state::<AppState>().data_dir);
    picked.person(&recordings, recording)
}

/// The window is closed with no call in it, or the sign-in ends.
pub fn forget() {
    picked().forget();
}

/// Who the call is with: `None` for nobody. `call` is the call the page shows, `None` on the page before one.
#[tauri::command]
pub async fn madad_pick(window: WebviewWindow, call: Option<String>, file: Option<String>) -> AppResult<()> {
    asks(&window)?;
    if let Some(file) = &file {
        id(file)?;
    }
    // First, so a record that opens meanwhile finds the file: it takes it only after this.
    let mut picked = picked();
    let info = window.state::<AppState>().capture.info().filter(|info| info.mode == RecordingMode::Call);
    let runs = info.and_then(|info| hear::call_of(&info.client_ref));
    if call.is_some() && call != runs {
        return Err(refused("call_over", "This call is over."));
    }
    let mut goes_to = None;
    picked.pick(file, runs, |call, file| goes_to = Some((call, file)));
    if let Some((call, file)) = goes_to {
        give(window.app_handle(), &mut picked, call, file);
    }
    Ok(())
}

/// The file that waits for the next call, for a page that is opened again.
#[tauri::command]
pub async fn madad_picked(window: WebviewWindow) -> AppResult<Option<String>> {
    asks(&window)?;
    Ok(picked().waits.clone())
}

fn only_picked(file: &str) -> AppResult<&str> {
    let file = id(file)?;
    if picked().is(file) {
        Ok(file)
    } else {
        Err(refused("not_picked", "Choose who the call is with first."))
    }
}

/// What the picked file knows, for the page before a call.
#[tauri::command]
pub async fn madad_before(window: WebviewWindow, file: String) -> AppResult<Value> {
    asks(&window)?;
    window.state::<AppState>().api()?.file_before(only_picked(&file)?).await.map_err(for_page)
}

/// Where the person of the picked file is, with the places to choose from.
#[tauri::command]
pub async fn madad_where(window: WebviewWindow, file: String) -> AppResult<Value> {
    asks(&window)?;
    window.state::<AppState>().api()?.file_where(only_picked(&file)?).await.map_err(for_page)
}

/// The answer to it: a country with or without a city, or no country for Skip.
#[tauri::command]
pub async fn madad_where_set(window: WebviewWindow, file: String, country: Option<String>, city: Option<String>) -> AppResult<Value> {
    asks(&window)?;
    let place = match (country, city) {
        (Some(country), Some(city)) => json!({ "country": country, "city": city }),
        (country, _) => json!({ "country": country }),
    };
    window.state::<AppState>().api()?.set_file_where(only_picked(&file)?, &place).await.map_err(for_page)
}

/// What this computer knows of the person on the other side, for the question who it may be.
pub fn known(app: Option<&str>, caller: Option<&CallerDto>) -> Value {
    let mut known = Map::new();
    let caller = caller.map(|caller| (caller.name.as_deref(), caller.number.as_deref())).unwrap_or_default();
    for (key, value) in [("app", app), ("name", caller.0), ("number", caller.1)] {
        if let Some(value) = value.map(str::trim).filter(|value| !value.is_empty()) {
            known.insert(key.into(), value.into());
        }
    }
    known.into()
}

/// Who may be on the call that runs: at most two files, as a question.
#[tauri::command]
pub async fn madad_who(window: WebviewWindow) -> AppResult<Value> {
    asks(&window)?;
    let state = window.state::<AppState>();
    let known = {
        let info = state.capture.info().filter(|info| info.mode == RecordingMode::Call);
        let caller = info.as_ref().and_then(|info| crate::actions::caller_here(&state, &info.client_ref));
        known(info.as_ref().map(|info| info.source_app.as_str()), caller.as_ref())
    };
    state.api()?.who_may_be_on_the_call(&known).await.map_err(for_page)
}

/// Somebody the call can be with. The list says no more of a file than this.
#[derive(Debug, PartialEq, Eq, Deserialize, Serialize)]
pub struct Person {
    id: String,
    name: String,
    #[serde(default)]
    kind: Option<String>,
}

pub fn people_in(mut answer: Value) -> Vec<Person> {
    let all = answer.get_mut("data").and_then(Value::as_array_mut).map(std::mem::take).unwrap_or_default();
    all.into_iter().filter_map(person).collect()
}

fn person(one: Value) -> Option<Person> {
    serde_json::from_value::<Person>(one).ok().filter(|one| safe_id(&one.id))
}

/// The one that was made just now.
pub fn person_in(mut answer: Value) -> Option<Person> {
    answer.get_mut("data").map(Value::take).and_then(person)
}

/// Our user's own files, for the search.
#[tauri::command]
pub async fn madad_people(window: WebviewWindow) -> AppResult<Vec<Person>> {
    asks(&window)?;
    window.state::<AppState>().api()?.clients().await.map(people_in).map_err(for_page)
}

/// "Add new": a file with the name our user typed and nothing else. Who the call is with is still theirs to pick
/// ([`madad_pick`]).
#[tauri::command]
pub async fn madad_person_new(window: WebviewWindow, name: String) -> AppResult<Person> {
    asks(&window)?;
    let name = name.trim();
    if name.is_empty() {
        return Err(refused("name_needed", "Give it a name first."));
    }
    let answer = window.state::<AppState>().api()?.create_client(&json!({ "name": name })).await.map_err(for_page)?;
    person_in(answer).ok_or_else(|| refused("not_understood", "The answer could not be read."))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn code(answer: AppResult<impl Sized>) -> String {
        answer.err().and_then(|e| e.code().map(str::to_owned)).unwrap_or_default()
    }

    #[test]
    fn only_the_call_window_asks_and_never_while_the_app_is_locked() {
        assert!(may_ask(CALL, false).is_ok());
        assert_eq!(code(may_ask(CALL, true)), "locked");
        for window in ["main", "call-bar", "pill", ""] {
            assert_eq!(code(may_ask(window, false)), "not_allowed", "{window:?}");
        }
        // Every command asks that first, before it reads or sends anything.
        for (file, source, count) in [("after.rs", include_str!("after.rs"), 13), ("share_card.rs", include_str!("share_card.rs"), 4), ("what_now.rs", include_str!("what_now.rs"), 2)] {
            let source = source.split("#[cfg(test)]").next().unwrap();
            let commands: Vec<&str> = source.split("#[tauri::command]").skip(1).collect();
            assert_eq!(commands.len(), count, "{file}");
            for command in commands {
                let (head, body) = command.split_once("{\n").unwrap();
                assert!(head.contains("window: WebviewWindow") && body.trim_start().starts_with("asks(&window)?;"), "{file}: {head}");
            }
        }
        for command in ["pub fn madad_voice(", "pub async fn madad_captions("] {
            let (_, rest) = include_str!("mod.rs").split_once(command).unwrap();
            assert!(rest.split_once("{\n").unwrap().1.trim_start().starts_with("after::asks(&window)?;"), "{command}");
        }
    }

    #[test]
    fn an_id_is_only_an_id() {
        assert_eq!(id("01K3F7QZX2").unwrap(), "01K3F7QZX2");
        for wrong in ["", "..", "a/b", "a?b=c", "../clients", "a b", "ا"] {
            assert_eq!(code(id(wrong)), "not_found", "{wrong:?}");
            assert_eq!(code(only_picked(wrong)), "not_found", "{wrong:?}");
        }
    }

    #[test]
    fn a_refusal_of_the_server_keeps_its_code_and_its_status() {
        let server = |status, code: Option<&str>| AppError::Server { status, message: "No.".into(), code: code.map(str::to_owned), retry_after_secs: None };
        let page = |e| serde_json::to_value(for_page(e)).unwrap();
        assert_eq!(page(server(422, Some("fix_needs_day")))["code"], "fix_needs_day");
        assert_eq!(page(server(409, Some("fact_changed")))["status"], 409);
        assert_eq!(page(server(404, None))["code"], "http_404");
        assert_eq!(page(AppError::NotPaired), json!(AppError::NotPaired.to_string()));
    }

    #[test]
    fn a_call_is_asked_for_by_its_session_as_soon_as_there_is_one() {
        let (none, empty) = (PendingStore::default(), UploadQueue::default());
        let session = |id: &str| Place::Session(id.to_owned());
        assert_eq!(place("one", Some("s-1".into()), &none, &empty, None), session("s-1"));
        assert_eq!(place("one", None, &none, &empty, Some("s-2".into())), session("s-2"));
        assert_eq!(place("one", None, &none, &empty, None), Place::ByNumber);
        let goes = |created: Option<&str>| UploadQueue {
            items: vec![PendingUpload { dir: "/recordings/one".into(), client_ref: "another-number".into(), created_session_id: created.map(str::to_owned), ..PendingUpload::default() }],
        };
        assert_eq!(place("one", None, &none, &goes(None), None), Place::Here);
        assert_eq!(place("one", None, &none, &goes(Some("s-3")), None), session("s-3"));
        // The number can change on the way up; the name of the folder never does. Another recording says nothing about this one.
        assert_eq!(place("another-number", None, &none, &goes(Some("s-3")), None), Place::ByNumber);
        // What came from outside goes into an address only when it is an id.
        assert_eq!(place("one", Some("../clients".into()), &none, &empty, None), Place::ByNumber);
    }

    #[test]
    fn a_recording_opens_where_it_is() {
        let opens = |place: Place, waits: bool| {
            let to = shows(place, "one".into(), waits);
            assert!(to.view == "library" && !to.rename && to.link.is_none() && to.section.is_none());
            (to.recording_id, to.pending_id)
        };
        let session = || Place::Session("s-1".into());
        assert_eq!(opens(session(), false), (Some("s-1".into()), None));
        // Its live captions opened a session, but the recording itself has not left: the list of this computer has it.
        assert_eq!(opens(session(), true), (None, Some("one".into())));
        assert_eq!(opens(Place::Here, true), (None, Some("one".into())));
        assert_eq!(opens(Place::ByNumber, false), (None, None));
    }

    #[test]
    fn one_of_two_values_is_named_by_its_id_and_nothing_means_later() {
        assert_eq!(chosen(Some("f-1")).unwrap(), json!({ "fact_id": "f-1" }));
        assert_eq!(chosen(None).unwrap(), json!({ "later": true }));
        assert_eq!(code(chosen(Some("../facts/f-1"))), "not_found");
    }

    #[test]
    fn an_answer_goes_out_as_the_server_takes_it() {
        let answer = |page: Value| json!(serde_json::from_value::<Answer>(page).ok());
        for page in [json!({"answer": "right"}), json!({"answer": "fix", "text": "4,500"}), json!({"answer": "not_important"})] {
            assert_eq!(answer(page.clone()), page);
        }
        for page in [json!({"answer": "fix"}), json!({"answer": "agreed"}), json!({})] {
            assert_eq!(answer(page), Value::Null);
        }
    }

    #[test]
    fn a_file_waits_for_the_next_call_and_goes_to_one_that_runs_at_once() {
        let mut picked = Picked::default();
        let mut given = Vec::new();
        picked.pick(Some("f-1".into()), None, |call, file| given.push((call, file)));
        assert!(given.is_empty() && picked.is("f-1") && !picked.is("f-2"));
        // Another one, then nobody.
        picked.pick(Some("f-2".into()), None, |call, file| given.push((call, file)));
        assert!(picked.is("f-2") && !picked.is("f-1"));
        picked.pick(None, None, |call, file| given.push((call, file)));
        assert!(given.is_empty() && !picked.is("f-2"));
        // The call began while the page before it was still there: it goes to that call, and does not wait for the one after.
        picked.pick(Some("f-3".into()), Some("c-1".into()), |call, file| given.push((call, file)));
        assert_eq!(given, [("c-1".to_owned(), Some("f-3".to_owned()))]);
        assert!(!picked.is("f-3"));
    }

    #[test]
    fn a_file_on_its_way_to_a_call_gives_way_to_a_newer_pick() {
        let mut picked = Picked::default();
        assert!(picked.take(Some("r-1")).is_none());
        picked.pick(Some("f-1".into()), None, |_, _| ());
        let (file, turn) = picked.take(Some("r-1")).unwrap();
        assert!(file == "f-1" && picked.is_newest(turn) && picked.take(Some("r-1")).is_none());
        picked.pick(Some("f-2".into()), Some("c-1".into()), |_, _| ());
        assert!(!picked.is_newest(turn));
    }

    /// The recordings of a test, with the folders of these.
    fn recordings(with: &[&str]) -> tempfile::TempDir {
        let recordings = tempfile::tempdir().unwrap();
        with.iter().for_each(|one| std::fs::create_dir_all(recordings.path().join(one)).unwrap());
        recordings
    }

    /// Our user picks `file` in the call that is recorded as `recording`, as [`give`] has it.
    fn picks(picked: &mut Picked, recordings: &Path, recording: &str, file: Option<&str>) -> Kept {
        let mut goes_to = None;
        picked.pick(file.map(str::to_owned), Some(format!("call of {recording}")), |call, file| goes_to = Some((call, file)));
        let (call, file) = goes_to.unwrap();
        assert_eq!(call, format!("call of {recording}"));
        picked.is_with(recording, file);
        picked.write(recordings, recording)
    }

    #[test]
    fn the_live_ear_hears_the_names_of_whoever_is_picked_for_this_call_at_every_moment() {
        let recordings = recordings(&["r-1", "r-2"]);
        let recordings = recordings.path();
        let mut picked = Picked::default();
        let now = |picked: &Picked| picked.person(recordings, "r-1");
        assert_eq!(now(&picked), None, "nobody was picked");
        // On the page before the call, and the stream is asked for before the record of the call opens.
        picked.pick(Some("f-1".into()), None, |_, _| ());
        assert_eq!(now(&picked).as_deref(), Some("f-1"));
        // The record opened and took it, and it is not written down yet.
        let (_, turn) = picked.take(Some("r-1")).unwrap();
        assert_eq!(now(&picked).as_deref(), Some("f-1"));
        assert_eq!(picked.person(recordings, "r-2"), None, "never in another call");
        assert!(picked.is_newest(turn));
        assert_eq!(picked.write(recordings, "r-1"), Kept::Written);
        assert!(picked.unwritten.is_empty());
        assert_eq!(now(&picked).as_deref(), Some("f-1"));
        // Another person in the middle of the call: the next stream hears theirs, and nothing of the first one.
        assert_eq!(picks(&mut picked, recordings, "r-1", Some("f-2")), Kept::Written);
        assert_eq!(now(&picked).as_deref(), Some("f-2"));
        // One who is picked for the call after this one is nobody of this one, and that call has nobody of this one.
        picked.pick(Some("f-3".into()), None, |_, _| ());
        assert_eq!(now(&picked).as_deref(), Some("f-2"));
        // That call is recorded already, and its record takes the file in a moment.
        assert_eq!(picked.person(recordings, "r-2").as_deref(), Some("f-3"));
        assert_eq!(picks(&mut picked, recordings, "r-1", None), Kept::Written);
        assert_eq!(now(&picked), None, "nobody");
        // Filed there already, then filed by hand.
        std::fs::write(recordings.join("r-1").join(filing::FILE), "f-4\nf-0").unwrap();
        assert_eq!(now(&picked).as_deref(), Some("f-4"));
        filing::by_hand(&recordings.join("r-1"));
        assert_eq!(now(&picked), None);
    }

    #[test]
    fn a_person_stays_known_until_the_folder_of_the_recording_is_there_and_is_written_down_then() {
        let recordings = recordings(&[]);
        let recordings = recordings.path();
        let mut picked = Picked::default();
        let now = |picked: &Picked| picked.person(recordings, "r-1");
        // Picked before the yes; the recording runs, and its folder is not there yet.
        picked.pick(Some("f-1".into()), None, |_, _| ());
        picked.take(Some("r-1")).unwrap();
        assert_eq!(picked.write(recordings, "r-1"), Kept::NoFolder);
        assert_eq!(now(&picked).as_deref(), Some("f-1"), "the first stream");
        assert!(!picked.write_again(recordings, "r-1", true));
        assert_eq!(now(&picked).as_deref(), Some("f-1"), "a stream in between");
        assert!(!recordings.join("r-1").exists(), "only the recorder makes the folder of a recording");
        // Another one, and nobody, before it is there: the newest counts, and only that.
        assert_eq!(picks(&mut picked, recordings, "r-1", Some("f-2")), Kept::NoFolder);
        assert_eq!(now(&picked).as_deref(), Some("f-2"));
        assert_eq!(picks(&mut picked, recordings, "r-1", None), Kept::NoFolder);
        assert_eq!(now(&picked), None);
        assert_eq!(picks(&mut picked, recordings, "r-1", Some("f-3")), Kept::NoFolder);
        std::fs::create_dir(recordings.join("r-1")).unwrap();
        assert!(picked.write_again(recordings, "r-1", true));
        assert_eq!(std::fs::read_to_string(recordings.join("r-1").join(filing::FILE)).unwrap(), "f-3", "what the filing reads after the call");
        assert_eq!(now(&picked).as_deref(), Some("f-3"), "a stream after it");
        // Written once: what was filed by hand later is never written over by one who still tries.
        filing::by_hand(&recordings.join("r-1"));
        assert!(picked.write_again(recordings, "r-1", true));
        assert_eq!(now(&picked), None);
        // Nobody, before the folder of the next call is there: nothing is written there.
        assert_eq!(picks(&mut picked, recordings, "r-2", None), Kept::NoFolder);
        std::fs::create_dir(recordings.join("r-2")).unwrap();
        assert!(picked.write_again(recordings, "r-2", true));
        assert_eq!(std::fs::read_dir(recordings.join("r-2")).unwrap().count(), 0);
    }

    #[test]
    fn two_calls_one_behind_the_other_each_get_their_own_person() {
        let recordings = recordings(&[]);
        let recordings = recordings.path();
        let mut picked = Picked::default();
        assert_eq!(picks(&mut picked, recordings, "r-1", Some("f-1")), Kept::NoFolder);
        // The next one is picked and begins before the first one is written down.
        picked.pick(Some("f-2".into()), None, |_, _| ());
        assert_eq!(picked.person(recordings, "r-1").as_deref(), Some("f-1"));
        picked.take(Some("r-2")).unwrap();
        assert_eq!(picked.write(recordings, "r-2"), Kept::NoFolder);
        let both = |picked: &Picked| ["r-1", "r-2"].map(|one| picked.person(recordings, one));
        assert_eq!(both(&picked), [Some("f-1".to_owned()), Some("f-2".to_owned())]);
        for one in ["r-2", "r-1"] {
            std::fs::create_dir(recordings.join(one)).unwrap();
            assert!(picked.write_again(recordings, one, false), "also right after its end");
        }
        assert_eq!(both(&Picked::default()), [Some("f-1".to_owned()), Some("f-2".to_owned())]);
        // The call after them has nobody.
        std::fs::create_dir(recordings.join("r-3")).unwrap();
        assert_eq!(picked.person(recordings, "r-3"), None);
    }

    #[test]
    fn a_pick_that_can_not_be_written_down_stays_known_as_long_as_the_call_runs_and_is_nobody_s_later() {
        let recordings = recordings(&["r-1"]);
        let recordings = recordings.path();
        let mut picked = Picked::default();
        // Something stands where the file belongs, so it cannot be written.
        std::fs::create_dir(recordings.join("r-1").join(filing::FILE)).unwrap();
        assert!(matches!(picks(&mut picked, recordings, "r-1", Some("f-1")), Kept::Failed(_)));
        for _ in 0..3 {
            assert!(!picked.write_again(recordings, "r-1", true));
            assert_eq!(picked.person(recordings, "r-1").as_deref(), Some("f-1"));
        }
        assert!(picked.write_again(recordings, "r-1", false), "the call is over: that was the last time");
        assert!(picked.unwritten.is_empty());
        // The app was killed before it was written down, or while it was: nobody, and never a part of a name.
        let after_a_kill = Picked::default();
        assert_eq!(after_a_kill.person(recordings, "r-1"), None);
        std::fs::create_dir(recordings.join("r-2")).unwrap();
        std::fs::write(recordings.join("r-2").join(filing::FILE), "").unwrap();
        assert_eq!(after_a_kill.person(recordings, "r-2"), None);
        // An id that would lead out of the recordings is written nowhere.
        assert!(matches!(picks(&mut picked, &recordings.join("r-1"), "../r-2", Some("f-1")), Kept::Failed(_)));
        assert_eq!(after_a_kill.person(recordings, "r-2"), None);
    }

    #[tokio::test]
    async fn who_the_call_is_with_is_written_down_by_itself_once_the_folder_comes() {
        let dir = recordings(&[]);
        let recordings = dir.path().to_path_buf();
        let picked = Mutex::new(Picked::default());
        assert_eq!(picks(&mut picked.lock().unwrap(), &recordings, "r-1", Some("f-1")), Kept::NoFolder);
        let comes = async {
            tokio::time::sleep(SOON * 3).await;
            assert_eq!(picked.lock().unwrap().person(&recordings, "r-1").as_deref(), Some("f-1"));
            std::fs::create_dir(recordings.join("r-1")).unwrap();
        };
        let writes = tokio::time::timeout(Duration::from_secs(20), write_later(&picked, recordings.clone(), "r-1".into(), |_| true));
        assert!(tokio::join!(comes, writes).1.is_ok());
        assert_eq!(filing::person_of(&recordings, "r-1").as_deref(), Some("f-1"));
        // Its folder never comes, because the recording was thrown away: it ends with the call, and makes no folder.
        assert_eq!(picks(&mut picked.lock().unwrap(), &recordings, "r-2", Some("f-1")), Kept::NoFolder);
        tokio::time::timeout(Duration::from_secs(20), write_later(&picked, recordings.clone(), "r-2".into(), |_| false)).await.unwrap();
        assert!(picked.lock().unwrap().unwritten.is_empty() && !recordings.join("r-2").exists());
    }

    #[test]
    fn only_the_call_that_is_recorded_now_has_a_person_for_the_live_ear() {
        let src = include_str!("after.rs");
        let of = src[src.find("pub fn person_of(").unwrap()..].split("\n}\n").next().unwrap();
        let call = of.find("if hear::recorded_now(app).as_deref() != Some(recording) {\n        return None;").expect("a note and a call that is over have nobody");
        assert!(of.find("let picked = picked();").unwrap() < call && call < of.find("picked.person(").unwrap(), "{of}");
    }

    #[test]
    fn a_newer_pick_takes_the_place_of_one_that_is_on_its_way() {
        let nowhere = Path::new("nowhere");
        let mut picked = Picked::default();
        picked.pick(Some("f-1".into()), None, |_, _| ());
        picked.take(Some("r-1"));
        picks(&mut picked, nowhere, "r-1", None);
        assert_eq!(picked.person(nowhere, "r-1"), None);
        picked.pick(Some("f-1".into()), None, |_, _| ());
        picked.take(Some("r-1"));
        assert_eq!(picked.person(nowhere, "r-1").as_deref(), Some("f-1"));
        picked.forget();
        assert_eq!(picked.person(nowhere, "r-1"), None, "the sign-in ended");
    }

    #[test]
    fn nothing_of_a_file_is_asked_for_before_it_was_picked() {
        forget();
        assert_eq!(code(only_picked("f-1")), "not_picked");
        picked().pick(Some("f-1".into()), None, |_, _| ());
        assert_eq!(only_picked("f-1").unwrap(), "f-1");
        assert_eq!(code(only_picked("f-2")), "not_picked");
        forget();
        assert_eq!(code(only_picked("f-1")), "not_picked");
    }

    #[test]
    fn only_what_is_known_is_sent_and_only_a_name_and_a_kind_are_listed() {
        assert_eq!(known(None, None), json!({}));
        let caller = |name: &str, number: Option<&str>| CallerDto { name: Some(name.into()), number: number.map(str::to_owned), source: Some("window".into()) };
        assert_eq!(known(Some("zoom"), Some(&caller(" Ali Hassan ", None))), json!({"app": "zoom", "name": "Ali Hassan"}));
        assert_eq!(known(Some("whatsapp"), Some(&caller("", Some("+966 50 123 4567")))), json!({"app": "whatsapp", "number": "+966 50 123 4567"}));
        let answer = json!({"data": [
            {"id": "f-1", "name": "Harbor Foods", "kind": "client", "description": "Owes us 5,000", "color": "red"},
            {"id": "f-2", "name": "Website"}, {"id": "../x", "name": "No id"}, {"name": "None"},
        ]});
        assert_eq!(json!(people_in(answer)), json!([{"id": "f-1", "name": "Harbor Foods", "kind": "client"}, {"id": "f-2", "name": "Website", "kind": null}]));
        assert!(people_in(json!({"message": "No."})).is_empty());
        // The one that was made just now: no more of it either, and an answer without one is no name.
        assert_eq!(json!(person_in(json!({"data": {"id": "f-3", "name": "Sara", "color": null, "parent_id": null}}))), json!({"id": "f-3", "name": "Sara", "kind": null}));
        for wrong in [json!({"data": {"id": "../x", "name": "Sara"}}), json!({"data": null}), json!({"message": "No."}), json!("No."), Value::Null] {
            assert_eq!(person_in(wrong.clone()), None, "{wrong}");
        }
    }
}
