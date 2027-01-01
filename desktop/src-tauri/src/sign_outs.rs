//! A sign-out ends the sign-in on the server too (docs/API.md `POST /api/devices/sign-out`).
//!
//! The computer is signed out first, always and at once, also without internet. The key of the sign-in that ended stays in
//! the keychain until its own server has said that it is over. It is sent from here in the background: right after the
//! sign-out, then later and later after every other answer, and at each start. Only the key that is sent ends there, so a
//! late one never ends a newer sign-in, whoever's it is.

use std::time::Duration;

use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Manager};

use crate::AppState;
use crate::error::AppResult;
use crate::net::api::ApiClient;
use crate::net::keychain::TokenStore;

/// A server that did not answer for so long has signed this computer out by itself ("not used for 90 days").
const KEPT_FOR: i64 = 90 * 24 * 60 * 60;
/// How many can wait at once: more are there only when no server ever answers.
const MOST: usize = 4;
/// A recording that goes up while its account signs out goes to its end, with the key it began with. So long is waited.
const LAST_UPLOAD: Duration = Duration::from_secs(10 * 60);

/// A sign-in that ended on this computer, and that its server does not know of yet.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct Ending {
    pub server: String,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub pins: Vec<String>,
    pub key: String,
    /// When it ended here, in seconds since 1970.
    pub at: i64,
}

/// Says where and when, never the key.
impl std::fmt::Debug for Ending {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Ending").field("server", &self.server).field("at", &self.at).finish_non_exhaustive()
    }
}

/// Adds `ending` to those that wait: each key once, the newest last.
pub fn add(waiting: &mut Vec<Ending>, ending: Ending) {
    waiting.retain(|e| e.key != ending.key);
    waiting.push(ending);
    waiting.drain(..waiting.len().saturating_sub(MOST));
}

/// The sign-in that is here now, as the one that ends; none while nobody is signed in. Read while no sign-in or sign-out
/// can change it (`AppState::sign_in_lock`): a key never goes to the server of another sign-in.
pub fn of(state: &AppState) -> Option<Ending> {
    with_key(state, state.token.lock().unwrap_or_else(|p| p.into_inner()).clone()?)
}

/// The sign-in of `key`, which this computer's settings name the server of.
pub fn with_key(state: &AppState, key: String) -> Option<Ending> {
    let settings = state.settings();
    Some(Ending { server: settings.server_url?, pins: settings.pins, key, at: chrono::Utc::now().timestamp() })
}

/// A sign-in that another one took the place of without a sign-out: its server is told too.
pub fn replaced(state: &AppState, before: Option<Ending>) {
    let Some(before) = before else { return };
    if let Err(e) = state.token_store.sign_outs(&mut |waiting| add(waiting, before.clone())) {
        eprintln!("[echoledger] the server is not told that the sign-in before ended: {e}");
    }
    state.sign_outs_wake.notify_one();
}

/// Those whose server is still to be told. One that waited too long goes, and never is it the sign-in that is `here`.
pub fn waiting(store: &dyn TokenStore, here: Option<&str>, now: i64) -> Vec<Ending> {
    let left = store.sign_outs(&mut |waiting| waiting.retain(|e| now - e.at < KEPT_FOR && here != Some(e.key.as_str())));
    left.unwrap_or_else(|e| {
        eprintln!("[echoledger] the sign-outs a server is still to be told of could not be read: {e}");
        Vec::new()
    })
}

/// Tells each one's own server. True when one is left, for later.
pub async fn tell(store: &dyn TokenStore, waiting: Vec<Ending>) -> bool {
    let mut left = false;
    for ending in waiting {
        match told(&ending).await {
            Ok(true) => {
                if let Err(e) = store.sign_outs(&mut |waiting| waiting.retain(|e| e.key != ending.key)) {
                    eprintln!("[echoledger] a sign-out its server knows of stays noted until the next start: {e}");
                }
            }
            Ok(false) => left = true,
            Err(e) => {
                eprintln!("[echoledger] the server is told of a sign-out later: {e}");
                left = true;
            }
        }
    }
    left
}

async fn told(ending: &Ending) -> AppResult<bool> {
    ApiClient::new(&ending.server, &ending.pins, Some(ending.key.clone()))?.sign_out_here().await
}

/// The wait after that many tries in a row which left something: a minute, then twice as long each time, and five minutes
/// at most, as nobody tells when the internet is back.
fn pause(tries: u32) -> Duration {
    Duration::from_secs((60 << tries.saturating_sub(1).min(3)).min(5 * 60))
}

/// At the start, after each sign-out, and again later as long as a server is still to be told.
pub fn spawn(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        let state = app.state::<AppState>();
        let mut tries = 0;
        loop {
            let waiting = {
                // Not in the middle of a sign-out: the key that ends would still look like the one that is here.
                let _one_at_a_time = state.sign_in_lock.lock().await;
                let here = state.token.lock().unwrap_or_else(|p| p.into_inner()).clone();
                waiting(state.token_store.as_ref(), here.as_deref(), chrono::Utc::now().timestamp())
            };
            let mut left = false;
            if !waiting.is_empty() {
                let _ = tokio::time::timeout(LAST_UPLOAD, state.upload_round.lock()).await;
                left = tell(state.token_store.as_ref(), waiting).await;
            }
            if left {
                tries += 1;
                let _ = tokio::time::timeout(pause(tries), state.sign_outs_wake.notified()).await;
            } else {
                tries = 0;
                state.sign_outs_wake.notified().await;
            }
        }
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ending(key: &str, at: i64) -> Ending {
        Ending { server: "https://ledger.example.test".into(), pins: Vec::new(), key: key.into(), at }
    }

    #[test]
    fn each_key_waits_once_and_the_oldest_go_when_too_many_wait() {
        let mut waiting = Vec::new();
        for (key, at) in [("1|a", 1), ("2|b", 2), ("1|a", 3)] {
            add(&mut waiting, ending(key, at));
        }
        assert_eq!(waiting, [ending("2|b", 2), ending("1|a", 3)]);
        for n in 4..9 {
            add(&mut waiting, ending(&format!("{n}|x"), n));
        }
        assert_eq!(waiting.iter().map(|e| e.at).collect::<Vec<_>>(), [5, 6, 7, 8]);
    }

    #[test]
    fn a_key_is_never_printed() {
        let text = format!("{:?}", ending("7|eld_TOKEN_PLACEHOLDER", 5));
        assert!(text.contains("ledger.example.test") && !text.contains("eld_") && !text.contains("7|"), "{text}");
    }

    #[test]
    fn a_server_that_does_not_answer_is_asked_less_and_less_often() {
        assert_eq!([1, 2, 3, 4, 5, 500].map(|n| pause(n).as_secs() / 60), [1, 2, 4, 5, 5, 5]);
    }

    #[test]
    fn what_ends_is_the_sign_in_here_with_its_own_server_and_nothing_while_signed_out() {
        let data = tempfile::tempdir().unwrap();
        let state = AppState::load(data.path().to_path_buf(), None);
        assert_eq!(of(&state), None);
        state.note_sign_in("https://ledger.example.test", &["sha256/AAAA".to_string()], "01JB", "Work laptop").unwrap();
        assert_eq!(of(&state), None, "no key, nothing to end");
        *state.token.lock().unwrap() = Some("7|eld_A".into());
        let ends = of(&state).unwrap();
        assert_eq!((ends.server.as_str(), ends.pins.as_slice(), ends.key.as_str()), ("https://ledger.example.test", ["sha256/AAAA".to_string()].as_slice(), "7|eld_A"));
        assert!((chrono::Utc::now().timestamp() - ends.at).abs() < 5);
    }

    #[test]
    fn a_sign_in_that_another_one_replaced_ends_too_and_the_new_key_stays() {
        let data = tempfile::tempdir().unwrap();
        let state = AppState::load(data.path().to_path_buf(), None);
        state.token_store.save("8|eld_B").unwrap();
        replaced(&state, None);
        replaced(&state, Some(ending("7|eld_A", 5)));
        assert_eq!(state.token_store.load().unwrap().as_deref(), Some("8|eld_B"));
        assert_eq!(waiting(state.token_store.as_ref(), Some("8|eld_B"), 6), [ending("7|eld_A", 5)]);
    }

    #[test]
    fn the_sign_out_comes_first_and_the_server_hears_of_it_after() {
        let code = include_str!("commands.rs");
        let body = |start: &str| {
            let from = &code[code.find(start).unwrap()..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        let at = |text: &str, needle: &str| text.find(needle).unwrap_or_else(|| panic!("{needle}: {text}"));
        let unpair = body("pub async fn unpair(");
        let (held, gone, memory, told) = (
            at(&unpair, "let one_at_a_time = state.sign_in_lock.lock().await;"),
            at(&unpair, "state.token_store.sign_out(crate::sign_outs::of(&state)).map_err(AppError::Keychain)?;"),
            at(&unpair, "*state.token.lock().unwrap() = None;"),
            at(&unpair, "state.sign_outs_wake.notify_one();"),
        );
        // Before the steps that can still stop the sign-out, and never waited for.
        assert!(held < gone && gone < memory && memory < told && told < at(&unpair, "state.note_sign_out()?;"), "{unpair}");
        assert!(!unpair.contains("sign_out_here") && !unpair.contains("sign_outs::tell"), "{unpair}");
        // A sign-in on top of another one: what was here is read before its settings change, and ends only once the new one
        // has taken over (one that fails gives it its place back).
        let adopt = body("async fn adopt_registration(");
        let (held, read, noted, failed, replaced) = (
            at(&adopt, "let one_at_a_time = state.sign_in_lock.lock().await;"),
            at(&adopt, "let ends = crate::sign_outs::of(&state);"),
            at(&adopt, "state.note_sign_in(api.base_url()"),
            at(&adopt, "if let Err((e, settings_back)) = handed {"),
            at(&adopt, "crate::sign_outs::replaced(&state, ends);"),
        );
        assert!(held < read && read < noted && noted < failed && failed < replaced, "{adopt}");
        // A recording that is going up is waited for: each round holds what the sender waits on.
        let actions = include_str!("actions.rs");
        assert!(actions.contains("let _round = state.upload_round.lock().await;\n                run_upload_cycle(&app).await;"));
        assert!(include_str!("lib.rs").contains("actions::spawn_upload_worker(handle.clone());\n            sign_outs::spawn(handle.clone());"));
        // What waits is read while nobody signs in or out, and that lock is let go before a server is asked.
        let source = include_str!("sign_outs.rs");
        let sender = &source[source.find("pub fn spawn(app: AppHandle) {").unwrap()..];
        let (held, here, let_go, told) = (
            at(sender, "let _one_at_a_time = state.sign_in_lock.lock().await;"),
            at(sender, "let here = state.token.lock()"),
            at(sender, "            };\n"),
            at(sender, "tell(state.token_store.as_ref(), waiting).await"),
        );
        assert!(held < here && here < let_go && let_go < told);
    }
}
