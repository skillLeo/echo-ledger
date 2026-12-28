//! "What now?" when a call ends (flag `md_page`): how today's question about its recording stands (Transcribe, Save audio
//! only, Delete), so the call window never asks a second one beside it, and the way to the call's page on the server
//! (docs/MADAD_API.md, "What now?" and "Check").
//!
//! Nothing here touches a recording, its files or what was chosen for it: this only reads them. Nothing is sent to anybody.

use serde::Serialize;
use tauri::{AppHandle, Manager, WebviewWindow};

use super::after::{Place, asks, is_on_its_way, not_yet, place_of, refused};
use super::{hear, last_records, page_window};
use crate::AppState;
use crate::after_call::CallChoice;
use crate::error::{AppError, AppResult};
use crate::my_account::safe_id;
use crate::net::sync::paths;
use crate::net::uploader::UploadQueue;
use crate::pending::PendingStore;

/// What becomes of the recording of a call that is over.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Stands {
    /// Its files are being closed: nobody knows yet.
    Closing,
    /// Today's question waits for its answer.
    Asked,
    Transcribe,
    Audio,
    Delete,
    /// It was too short, a rule let it go, or it was deleted.
    Gone,
}

/// (pure) `sent`: whether it was to be transcribed, once it is on the server.
pub fn stands(recording: &str, closing: bool, waiting: &PendingStore, queue: &UploadQueue, sent: Option<bool>) -> Stands {
    let kept = |transcribe: bool| if transcribe { Stands::Transcribe } else { Stands::Audio };
    if let Some(waits) = waiting.find(recording) {
        return match waits.chosen() {
            _ if waits.discarding() => Stands::Delete,
            Some(CallChoice::Transcribe) => Stands::Transcribe,
            Some(CallChoice::Audio) => Stands::Audio,
            Some(CallChoice::Delete) => Stands::Delete,
            None => Stands::Asked,
        };
    }
    if let Some(goes) = queue.items.iter().find(|item| item.id() == recording) {
        return kept(goes.transcribe);
    }
    match sent {
        Some(transcribe) => kept(transcribe),
        None if closing => Stands::Closing,
        None => Stands::Gone,
    }
}

#[tauri::command]
pub async fn madad_what_now(window: WebviewWindow, call: String) -> AppResult<Stands> {
    asks(&window)?;
    let state = window.state::<AppState>();
    let Some(recording) = hear::recording_of(&call) else { return Ok(Stands::Gone) };
    // Asked before the files are read: a recording that is stored in between is then found there.
    let closing = is_on_its_way(&state, &recording);
    let sent = last_records::here(&state.data_dir).was_transcribed(&recording);
    let _queues = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    Ok(stands(&recording, closing, &PendingStore::load(&paths::pending(&state.data_dir)), &UploadQueue::load(&paths::uploads(&state.data_dir)), sent))
}

/// The page of the call `session` on `server` (pure): Check, which shows "What now?" itself while there is nothing to check.
/// `copy`: the other person gets a copy and is asked for no answer.
pub fn page_address(server: &str, session: &str, lang: &str, copy: bool) -> AppResult<String> {
    if !safe_id(session) {
        return Err(refused("not_found", "That is no longer on the server."));
    }
    let lang = ["en", "ar", "ur"].into_iter().find(|known| *known == lang).unwrap_or("en");
    Ok(format!("{}/madad/calls/{session}/page/check?lang={lang}{}", server.trim().trim_end_matches('/'), if copy { "&how=pdf" } else { "" }))
}

/// Opens it in the browser: the pages after a call stand behind the sign-in of the web.
pub fn open_page(app: &AppHandle, session: &str, lang: &str, copy: bool) -> AppResult<()> {
    use tauri_plugin_opener::OpenerExt;
    let server = app.state::<AppState>().settings().server_url.ok_or(AppError::NotPaired)?;
    let page = page_address(&server, session, lang, copy)?;
    app.opener().open_url(page, None::<&str>).map_err(|_| refused("no_browser", "The browser could not be opened."))
}

/// Where the page of the call opened.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Opened {
    /// In a window of its own ([`page_window`]).
    Window,
    Browser,
}

/// "Summary to confirm" and "Only send a copy". The page names the call, never a session or an address. Whatever keeps the window from
/// opening, the browser opens as it always did.
#[tauri::command]
pub async fn madad_page_open(window: WebviewWindow, call: String, lang: String, copy: bool) -> AppResult<Opened> {
    asks(&window)?;
    let recording = hear::recording_of(&call).ok_or_else(|| refused("not_found", "This call is over."))?;
    let state = window.state::<AppState>();
    match place_of(&state, &recording) {
        Place::Session(session) => {
            if page_window::open(window.app_handle(), &session, &lang, copy).await.is_ok() {
                return Ok(Opened::Window);
            }
            asks(&window)?; // locked meanwhile: nothing opens
            open_page(window.app_handle(), &session, &lang, copy).map(|()| Opened::Browser)
        }
        Place::Here => Err(not_yet()),
        Place::ByNumber if is_on_its_way(&state, &recording) => Err(not_yet()),
        Place::ByNumber => Err(refused("not_found", "That is no longer on the server.")),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::net::uploader::PendingUpload;

    fn waits(change: serde_json::Value) -> PendingStore {
        let mut item = serde_json::json!({
            "id": "one", "client_ref": "one", "source_app": "zoom", "auto": true, "mode": "call", "title": null, "client_id": null, "client_name": null,
            "started_at": "2026-12-28T10:00:00Z", "ended_at": "2026-12-28T10:10:00Z", "duration_ms": 600_000, "first_line": null, "created_at": "2026-12-28T10:10:00Z",
        });
        let upload = serde_json::to_value(PendingUpload { dir: "/recordings/one".into(), client_ref: "one".into(), ..PendingUpload::default() }).unwrap();
        for (key, value) in upload.as_object().unwrap().iter().chain(change.as_object().unwrap()) {
            item[key] = value.clone();
        }
        PendingStore { items: vec![serde_json::from_value(item).unwrap()] }
    }

    fn goes(transcribe: bool) -> UploadQueue {
        UploadQueue { items: vec![PendingUpload { dir: "/recordings/one".into(), client_ref: "another".into(), transcribe, ..PendingUpload::default() }] }
    }

    #[test]
    fn a_second_question_waits_until_the_first_one_is_answered() {
        let (none, empty) = (PendingStore::default(), UploadQueue::default());
        let at = "2026-12-28T10:10:08Z";
        assert_eq!(stands("one", true, &none, &empty, None), Stands::Closing);
        assert_eq!(stands("one", true, &waits(serde_json::json!({ "keep_at": at })), &empty, None), Stands::Asked);
        assert_eq!(stands("one", false, &waits(serde_json::json!({})), &empty, None), Stands::Asked);
        for (choice, is) in [("transcribe", Stands::Transcribe), ("audio", Stands::Audio), ("delete", Stands::Delete)] {
            assert_eq!(stands("one", true, &waits(serde_json::json!({ "chosen": choice, "keep_at": at })), &empty, None), is, "{choice}");
        }
        assert_eq!(stands("one", true, &waits(serde_json::json!({ "discard_at": at })), &empty, None), Stands::Delete);
    }

    #[test]
    fn what_was_chosen_stays_known_on_its_way_to_the_server_and_there() {
        let (none, empty) = (PendingStore::default(), UploadQueue::default());
        assert_eq!(stands("one", true, &none, &goes(true), None), Stands::Transcribe);
        assert_eq!(stands("one", true, &none, &goes(false), None), Stands::Audio);
        assert_eq!(stands("one", false, &none, &empty, Some(true)), Stands::Transcribe);
        assert_eq!(stands("one", false, &none, &empty, Some(false)), Stands::Audio);
        // Another recording says nothing about this one, and one that nobody has any more is gone.
        assert_eq!(stands("two", false, &none, &goes(true), None), Stands::Gone);
    }

    #[test]
    fn the_page_opens_only_for_an_id_and_in_a_language_it_has() {
        let page = |session: &str, lang: &str, copy| page_address("https://echo.example/", session, lang, copy);
        assert_eq!(page("01K3F7", "ur", false).unwrap(), "https://echo.example/madad/calls/01K3F7/page/check?lang=ur");
        assert_eq!(page("01K3F7", "ar", true).unwrap(), "https://echo.example/madad/calls/01K3F7/page/check?lang=ar&how=pdf");
        assert_eq!(page("01K3F7", "en&how=x", false).unwrap(), "https://echo.example/madad/calls/01K3F7/page/check?lang=en");
        for wrong in ["", "..", "a/b", "a?b", "a#b"] {
            assert!(page(wrong, "en", false).is_err(), "{wrong:?}");
        }
    }
}
