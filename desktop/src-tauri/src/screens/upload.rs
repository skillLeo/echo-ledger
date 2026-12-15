//! Sending stored screens (`POST /api/sessions/{id}/screens`) once their recording reached the server. Each screen is
//! deleted here as soon as the server holds it (`201`, or `200` for an image it already has). The answers decide the
//! rest: `404 session_not_found` ends the recording's screens; `404 not_found` (an older server) and
//! `403 feature_not_in_plan` end all of them and stop the capture; a refusal of one screen drops that screen alone, the
//! recording's 401st (`409 screen_limit_reached`, or an older server's `too_many_screens`) too, and capture goes on; a
//! busy or unreachable server, or a full storage (`507 storage_full`, `403 storage_limit_reached`), is tried again later,
//! waiting longer each time. Before the first screen goes, the
//! session's project is read: one with screens switched off keeps none of them.

use std::collections::HashMap;
use std::sync::{LazyLock, Mutex, MutexGuard};

use chrono::{DateTime, Duration, Utc};

use super::store::{Manifest, ScreenKey, ScreenStore};
use crate::error::{AppError, AppResult};
use crate::net::api::ApiClient;
use crate::net::models::ScreenUpload;
use crate::owner::Owner;

/// What follows one answer of the server.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Next {
    /// The server holds the screen: delete it here.
    Sent,
    /// The server will never take this screen (too large, not an image, over the recording's limit): delete it, and
    /// send the others.
    DropScreen,
    /// No screen of this recording can go any more (the recording deleted, not allowed).
    DropRecording,
    /// The server has no screen moments: nothing can go.
    ServerMissing,
    /// The plan leaves screen moments out: nothing can go.
    NotInPlan,
    /// The device was unpaired.
    Unpaired,
    /// Busy or unreachable: try again later (after `Retry-After` seconds when the server said).
    Later(Option<u64>),
    /// The server is decoding as many pictures as it allows (`503 server_busy`): nothing failed, the same screen goes
    /// again after these seconds (its `Retry-After`).
    Busy(u64),
}

/// How long a screen waits after `503 server_busy` without a `Retry-After` (the server sends 5), and at most.
pub const BUSY_WAIT_SECS: u64 = 5;
pub const BUSY_WAIT_MAX_SECS: u64 = 60;

/// The step after an upload's answer (pure).
pub fn next_after<T>(result: &AppResult<T>) -> Next {
    let e = match result {
        Ok(_) => return Next::Sent,
        Err(AppError::NotPaired) => return Next::Unpaired,
        Err(e) => e,
    };
    // The person's storage is full (contract 2.0.0-al): the screens stay here and go once there is room, tried again
    // later like a busy server, never dropped for it.
    if e.is_storage_full() {
        return Next::Later(None);
    }
    match e.code() {
        // Over the recording's limit (MOM-01b): this screen only, never the rest of the call. An older server's code
        // also counted 120 an hour, after which screens fit again.
        Some("screen_limit_reached" | "too_many_screens") => return Next::DropScreen,
        Some("session_not_found" | "not_allowed") => return Next::DropRecording,
        Some("feature_not_in_plan") => return Next::NotInPlan,
        Some("server_busy") => return Next::Busy(e.retry_after_secs().unwrap_or(BUSY_WAIT_SECS).clamp(1, BUSY_WAIT_MAX_SECS)),
        _ => {}
    }
    if e.is_missing_route() {
        Next::ServerMissing
    } else if e.status() == Some(429) {
        Next::Later(e.retry_after_secs())
    } else if e.is_permanent() {
        Next::DropScreen
    } else {
        Next::Later(None)
    }
}

/// How long a recording's screens wait after `failures` failed tries in a row: 30 s, doubling, at most 30 minutes.
pub fn backoff(failures: u32) -> Duration {
    Duration::seconds((30i64 << failures.min(6)).min(1_800))
}

/// What one round of sending did.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Drain {
    pub sent: usize,
    pub dropped: usize,
    /// The round stopped early for everything (an older server, the plan, unpaired).
    pub stopped: Option<Next>,
    /// The server was busy decoding pictures: the round stopped, and the screens go again after these seconds.
    pub busy_for: Option<u64>,
    /// Repeats not sent: the server holds the screen they repeat (`repeat`).
    pub repeats: usize,
}

/// The words read on each screen still waiting to go, for this run of the app (MOM-01c): a screen the server could not
/// take yet (busy, away) goes again later without being read a second time. A screen leaves it once it is sent or
/// dropped.
#[derive(Default)]
pub struct ReadTexts(Mutex<HashMap<(String, String), Option<String>>>);

/// More waiting screens than a run holds at once: past it the memory starts again (a screen is then read anew).
pub const READ_TEXTS_MAX: usize = 512;

static READ_TEXTS: LazyLock<ReadTexts> = LazyLock::new(ReadTexts::default);

/// How long a screen's words are waited for: a reading still going after this sends the screen without them.
pub const OCR_WAIT: std::time::Duration = std::time::Duration::from_secs(15);

impl ReadTexts {
    fn lock(&self) -> MutexGuard<'_, HashMap<(String, String), Option<String>>> {
        self.0.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// The screen's words: read with `read`, off the async threads, the first time only, waited for [`OCR_WAIT`] at most.
    pub async fn text_for(&self, recording: &str, file: &str, picture: &[u8], read: fn(&[u8]) -> Option<String>) -> Option<String> {
        self.text_within(recording, file, picture, read, OCR_WAIT).await
    }

    /// [`Self::text_for`], waiting `wait` at most: a reading still going then leaves the screen without words (it
    /// goes as it is, and is not read again).
    pub async fn text_within(
        &self,
        recording: &str,
        file: &str,
        picture: &[u8],
        read: fn(&[u8]) -> Option<String>,
        wait: std::time::Duration,
    ) -> Option<String> {
        let key = (recording.to_string(), file.to_string());
        if let Some(text) = self.lock().get(&key) {
            return text.clone();
        }
        let picture = picture.to_vec();
        let text = match tokio::time::timeout(wait, tokio::task::spawn_blocking(move || read(&picture))).await {
            Ok(read) => read.ok().flatten(),
            Err(_) => {
                eprintln!("[echoledger] screen text: not read within {} s, sent without it", wait.as_secs());
                None
            }
        };
        let mut texts = self.lock();
        if texts.len() >= READ_TEXTS_MAX {
            texts.clear();
        }
        texts.insert(key, text.clone());
        text
    }

    pub fn forget(&self, recording: &str, file: &str) {
        self.lock().remove(&(recording.to_string(), file.to_string()));
    }

    pub fn forget_recording(&self, recording: &str) {
        self.lock().retain(|(r, _), _| r != recording);
    }

    #[cfg(test)]
    fn len(&self) -> usize {
        self.lock().len()
    }
}

/// Does the session's project keep screens? The Inbox does; a project says with its `screens` switch (missing = on).
pub async fn project_keeps_screens(api: &ApiClient, session_id: &str, clients: &mut Option<serde_json::Value>) -> AppResult<bool> {
    let session = api.session(session_id).await?;
    let Some(client_id) = session.get("client").and_then(|c| c.get("id")).and_then(serde_json::Value::as_str).map(str::to_string) else { return Ok(true) };
    if let Some(flag) = session["client"].get("screens").and_then(serde_json::Value::as_bool) {
        return Ok(flag);
    }
    if clients.is_none() {
        *clients = Some(api.clients().await?);
    }
    let listed = clients.as_ref().and_then(|c| c["data"].as_array()).and_then(|list| list.iter().find(|c| c["id"].as_str() == Some(client_id.as_str())).cloned());
    Ok(listed.and_then(|c| c.get("screens").and_then(serde_json::Value::as_bool)).unwrap_or(true))
}

/// Sends every screen that is due, oldest recording first. A failure that is not about one screen ends this round for
/// its recording (with a growing wait) or, when the server is away, for all of them. Only `current`'s screens go.
pub async fn drain(api: &ApiClient, store: &ScreenStore, key: &ScreenKey, current: Option<&Owner>, now: DateTime<Utc>) -> Drain {
    let mut drain = Drain::default();
    let mut clients: Option<serde_json::Value> = None;
    for manifest in store.due(now, current) {
        let Some(session) = manifest.session_id.clone() else { continue };
        if !manifest.project_checked {
            match project_keeps_screens(api, &session, &mut clients).await {
                Ok(true) => {
                    let _ = store.update(&manifest.recording, |m| m.project_checked = true);
                }
                Ok(false) => {
                    drain.dropped += manifest.items.len();
                    store.forget(&manifest.recording);
                    continue;
                }
                Err(e) => match next_after::<()>(&Err(e)) {
                    Next::DropRecording | Next::DropScreen | Next::ServerMissing => {
                        // The recording is gone (or unreadable): its screens have nowhere to go.
                        drain.dropped += manifest.items.len();
                        store.forget(&manifest.recording);
                        continue;
                    }
                    next @ (Next::Unpaired | Next::NotInPlan) => {
                        drain.stopped = Some(next);
                        return drain;
                    }
                    Next::Later(_) | Next::Busy(_) | Next::Sent => {
                        wait(store, &manifest, now);
                        return drain;
                    }
                },
            }
        }
        match send_recording(api, store, key, &manifest, &session, &mut drain).await {
            Some(next @ (Next::ServerMissing | Next::NotInPlan | Next::Unpaired)) => {
                drain.stopped = Some(next);
                return drain;
            }
            // Busy or away: the other recordings would meet the same server.
            Some(Next::Later(_)) => return drain,
            Some(Next::Busy(after)) => {
                drain.busy_for = Some(after);
                return drain;
            }
            _ => {}
        }
    }
    drain
}

/// Sends one recording's screens in order; returns the answer that ended it early, if one did.
async fn send_recording(api: &ApiClient, store: &ScreenStore, key: &ScreenKey, manifest: &Manifest, session: &str, drain: &mut Drain) -> Option<Next> {
    let mut confirmed = manifest.last_confirmed.clone();
    for screen in &manifest.items {
        // A repeat of the screen the server confirmed last: the server would answer with that one. A repeat of a
        // screen the server never took (refused, unreadable) goes like any other.
        if screen.repeat_of.is_some() && screen.repeat_of == confirmed {
            let _ = store.remove(&manifest.recording, &screen.file);
            drain.repeats += 1;
            continue;
        }
        let image = match store.read(&manifest.recording, screen, key) {
            Ok(image) => image,
            Err(_) => {
                // Unreadable here (another key, a damaged file): it can never be sent.
                let _ = store.remove(&manifest.recording, &screen.file);
                drain.dropped += 1;
                continue;
            }
        };
        // The slide's words, read here (MOM-01c), once even when the server takes the screen only later: searchable at
        // once, and kept unless the server's own reading of the picture has text.
        let ocr_text = READ_TEXTS.text_for(&manifest.recording, &screen.file, &image, super::ocr::read_picture).await;
        // The app and window it shows (AIX-01), as kept with it; none when nothing was known or it was an excluded app.
        let about = store.about(&manifest.recording, screen, key);
        let upload = ScreenUpload {
            at_ms: screen.at_ms,
            width: screen.width,
            height: screen.height,
            trigger: screen.trigger.clone(),
            sha256: screen.sha256.clone(),
            ocr_text,
            app: about.app,
            window_title: about.window_title,
        };
        let result = api.upload_screen(session, &upload, &image).await;
        match next_after(&result) {
            Next::Sent => {
                confirmed = Some(screen.file.clone());
                let _ = store.update(&manifest.recording, |m| m.last_confirmed = confirmed.clone());
                let _ = store.remove(&manifest.recording, &screen.file);
                READ_TEXTS.forget(&manifest.recording, &screen.file);
                drain.sent += 1;
            }
            Next::DropScreen => {
                let _ = store.remove(&manifest.recording, &screen.file);
                READ_TEXTS.forget(&manifest.recording, &screen.file);
                drain.dropped += 1;
            }
            Next::DropRecording => {
                drain.dropped += store.count(&manifest.recording);
                store.forget(&manifest.recording);
                READ_TEXTS.forget_recording(&manifest.recording);
                return None;
            }
            Next::Later(after) => {
                wait_at_least(store, manifest, Utc::now(), after);
                return Some(Next::Later(after));
            }
            Next::Busy(after) => {
                // Not a failure: the same screen goes again after the server's wait, which does not grow.
                let _ = store.update(&manifest.recording, |m| m.next_try_at = Some(Utc::now() + Duration::seconds(after as i64)));
                return Some(Next::Busy(after));
            }
            other => return Some(other),
        }
    }
    let _ = store.update(&manifest.recording, |m| {
        m.failures = 0;
        m.next_try_at = None;
    });
    None
}

fn wait(store: &ScreenStore, manifest: &Manifest, now: DateTime<Utc>) {
    wait_at_least(store, manifest, now, None);
}

/// One more failure in a row: the recording waits [`backoff`], or longer when the server asked for that.
fn wait_at_least(store: &ScreenStore, manifest: &Manifest, now: DateTime<Utc>, retry_after_secs: Option<u64>) {
    let _ = store.update(&manifest.recording, |m| {
        let asked = Duration::seconds(retry_after_secs.unwrap_or(0).min(3_600) as i64);
        m.next_try_at = Some(now + backoff(m.failures).max(asked));
        m.failures = m.failures.saturating_add(1);
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    fn server(status: u16, code: Option<&str>) -> AppResult<()> {
        Err(AppError::Server { status, message: "x".into(), code: code.map(str::to_string), retry_after_secs: None })
    }

    #[test]
    fn every_answer_has_its_next_step() {
        assert_eq!(next_after(&AppResult::Ok(())), Next::Sent);
        // Over the recording's limit: that screen only (an older server's code too, which also counted an hour).
        assert_eq!(next_after(&server(409, Some("screen_limit_reached"))), Next::DropScreen);
        assert_eq!(next_after(&server(409, Some("too_many_screens"))), Next::DropScreen);
        assert_eq!(next_after(&server(404, Some("session_not_found"))), Next::DropRecording);
        assert_eq!(next_after(&server(403, Some("not_allowed"))), Next::DropRecording);
        // A full storage keeps the screens waiting (contract 2.0.0-al), in each form the server sends it.
        assert_eq!(next_after(&server(507, Some("storage_full"))), Next::Later(None));
        assert_eq!(next_after(&server(403, Some("storage_full"))), Next::Later(None));
        assert_eq!(next_after(&server(403, Some("storage_limit_reached"))), Next::Later(None));
        assert_eq!(next_after(&server(404, Some("not_found"))), Next::ServerMissing);
        assert_eq!(next_after(&server(404, None)), Next::ServerMissing);
        assert_eq!(next_after(&server(405, Some("method_not_allowed"))), Next::ServerMissing);
        assert_eq!(next_after(&server(403, Some("feature_not_in_plan"))), Next::NotInPlan);
        assert_eq!(next_after(&server(413, Some("too_large"))), Next::DropScreen);
        assert_eq!(next_after(&server(422, Some("validation_failed"))), Next::DropScreen);
        assert_eq!(next_after(&server(500, None)), Next::Later(None));
        assert_eq!(next_after(&server(503, None)), Next::Later(None));
        assert_eq!(next_after::<()>(&Err(AppError::Network("offline".into()))), Next::Later(None));
        assert_eq!(next_after::<()>(&Err(AppError::NotPaired)), Next::Unpaired);
        let limited: AppResult<()> = Err(AppError::Server { status: 429, message: "slow".into(), code: Some("rate_limited".into()), retry_after_secs: Some(42) });
        assert_eq!(next_after(&limited), Next::Later(Some(42)));
        let busy = |secs| -> AppResult<()> { Err(AppError::Server { status: 503, message: "busy".into(), code: Some("server_busy".into()), retry_after_secs: secs }) };
        assert_eq!(next_after(&busy(Some(5))), Next::Busy(5));
        assert_eq!(next_after(&busy(None)), Next::Busy(BUSY_WAIT_SECS));
        assert_eq!(next_after(&busy(Some(0))), Next::Busy(1));
        assert_eq!(next_after(&busy(Some(3_600))), Next::Busy(BUSY_WAIT_MAX_SECS));
    }

    #[tokio::test]
    async fn a_screen_the_server_could_not_take_yet_is_not_read_again_when_it_goes_later() {
        use std::sync::atomic::{AtomicUsize, Ordering};
        static READS: AtomicUsize = AtomicUsize::new(0);
        fn read(picture: &[u8]) -> Option<String> {
            READS.fetch_add(1, Ordering::SeqCst);
            (!picture.is_empty()).then(|| String::from_utf8_lossy(picture).into_owned())
        }
        let texts = ReadTexts::default();
        assert_eq!(texts.text_for("r1", "a.webp", b"Q3 roadmap", read).await.as_deref(), Some("Q3 roadmap"));
        // The server was busy or away: the same screen goes again with the same words, not read a second time.
        assert_eq!(texts.text_for("r1", "a.webp", b"Q3 roadmap", read).await.as_deref(), Some("Q3 roadmap"));
        assert_eq!(READS.load(Ordering::SeqCst), 1);
        // A screen with no words is not read again either.
        assert_eq!(texts.text_for("r1", "blank.webp", b"", read).await, None);
        assert_eq!(texts.text_for("r1", "blank.webp", b"", read).await, None);
        assert_eq!(READS.load(Ordering::SeqCst), 2);
        // Another recording's screen of the same name is its own.
        assert_eq!(texts.text_for("r2", "a.webp", b"Invoice", read).await.as_deref(), Some("Invoice"));
        assert_eq!(READS.load(Ordering::SeqCst), 3);
        // Sent or dropped, a screen leaves the memory; a recording whose screens all went leaves with them.
        texts.forget("r1", "a.webp");
        texts.text_for("r1", "a.webp", b"Q3 roadmap", read).await;
        assert_eq!(READS.load(Ordering::SeqCst), 4);
        texts.forget_recording("r1");
        texts.text_for("r1", "blank.webp", b"", read).await;
        texts.text_for("r2", "a.webp", b"Invoice", read).await;
        assert_eq!(READS.load(Ordering::SeqCst), 5, "r2 kept");
        assert!(texts.len() <= READ_TEXTS_MAX);
    }

    #[tokio::test]
    async fn a_reading_that_takes_too_long_sends_the_screen_without_its_words() {
        fn slow(_: &[u8]) -> Option<String> {
            std::thread::sleep(std::time::Duration::from_millis(400));
            Some("too late".into())
        }
        let texts = ReadTexts::default();
        let started = std::time::Instant::now();
        let text = texts.text_within("r1", "a.webp", b"x", slow, std::time::Duration::from_millis(50)).await;
        assert_eq!(text, None, "the screen goes without its words");
        assert!(started.elapsed() < std::time::Duration::from_millis(300), "it never waits for the reading");
        // Not read again on the next try: the screen goes as it is.
        assert_eq!(texts.text_within("r1", "a.webp", b"x", slow, std::time::Duration::from_secs(5)).await, None);
        assert_eq!(OCR_WAIT, std::time::Duration::from_secs(15));
    }

    #[tokio::test]
    async fn the_memory_of_read_words_never_grows_past_its_limit() {
        fn read(_: &[u8]) -> Option<String> {
            Some("words".into())
        }
        let texts = ReadTexts::default();
        for i in 0..READ_TEXTS_MAX + 40 {
            texts.text_for("r1", &format!("{i}.webp"), b"x", read).await;
        }
        assert!(texts.len() <= READ_TEXTS_MAX);
    }

    #[test]
    fn each_screen_is_read_through_the_memory_and_leaves_it_once_it_went() {
        let code = include_str!("upload.rs");
        let send = &code[code.find("async fn send_recording(").unwrap()..code.find("fn wait(store").unwrap()];
        assert!(send.contains("READ_TEXTS.text_for(&manifest.recording, &screen.file, &image, super::ocr::read_picture)"));
        assert!(!send.contains("spawn_blocking"), "never read outside the memory");
        assert_eq!(send.matches("READ_TEXTS.forget(&manifest.recording, &screen.file)").count(), 2, "sent, and dropped");
        assert!(send.contains("READ_TEXTS.forget_recording(&manifest.recording)"), "the recording's screens dropped");
    }

    #[test]
    fn failures_wait_longer_each_time_up_to_half_an_hour() {
        assert_eq!(backoff(0), Duration::seconds(30));
        assert_eq!(backoff(1), Duration::seconds(60));
        assert_eq!(backoff(3), Duration::seconds(240));
        assert_eq!(backoff(6), Duration::seconds(1_800));
        assert_eq!(backoff(40), Duration::seconds(1_800));
    }
}
