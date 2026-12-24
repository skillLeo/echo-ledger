//! Customizing the sidebar (contract 2.0.0-cg, docs/API.md "Customizing the sidebar"). The window reads and changes the
//! person's layout through the account actions (`my_account`: `sidebar` and `sidebar_save`) and keeps the last answer
//! itself; this part tells it when to read it again: the 60-second config's `sidebar.version` moved (another device
//! changed the layout), or the person's flag went on or off. The event carries `{"version": N}`, or `null` once the
//! flag is off (the sidebar is then as before).

use std::sync::atomic::{AtomicU64, Ordering};

use tauri::{AppHandle, Emitter, Manager};

/// The person's flag (`GET /api/config` → `ui_flags`).
pub const FLAG: &str = "sidebar_custom";
/// What the window hears.
pub const EVENT: &str = "sidebar:changed";

/// Nothing said yet since the app started.
const UNTOLD: u64 = u64::MAX;
/// The flag is off.
const OFF: u64 = u64::MAX - 1;

/// What the window was last told (or knows already, from its own change).
static TOLD: AtomicU64 = AtomicU64::new(UNTOLD);

/// What a config says: the layout's version while the flag is on (0 when the server sends none), `OFF` otherwise.
pub fn said(flag_on: bool, version: Option<u64>) -> u64 {
    if flag_on { version.unwrap_or(0).min(OFF - 1) } else { OFF }
}

/// Whether the window is to hear `now` after `told`: when it differs, but not for a flag that was never on.
pub fn tell(told: u64, now: u64) -> bool {
    told != now && !(told == UNTOLD && now == OFF)
}

/// The event's payload for `now`.
pub fn payload(now: u64) -> serde_json::Value {
    if now == OFF { serde_json::Value::Null } else { serde_json::json!({ "version": now }) }
}

/// After each config: tells the window when the layout's version moved or the flag changed.
pub fn notice(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let now = {
        let config = state.server_config.lock().unwrap_or_else(|p| p.into_inner());
        let Some(config) = config.as_ref() else { return };
        said(config.ui().is_on(FLAG), config.sidebar.as_ref().and_then(|s| s.version))
    };
    let told = TOLD.swap(now, Ordering::SeqCst);
    if tell(told, now) {
        let _ = app.emit(EVENT, payload(now));
    }
}

/// The window changed the layout itself (`sidebar_save` answered `answer`): the next config with that version is
/// nothing new, so it isn't read again.
pub fn saved(answer: &serde_json::Value) {
    if let Some(version) = answer.get("version").and_then(serde_json::Value::as_u64) {
        TOLD.store(said(true, Some(version)), Ordering::SeqCst);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_window_hears_a_new_version_and_the_flag_going_on_or_off_only() {
        // The first config with the flag on: the window reads the layout.
        assert!(tell(UNTOLD, said(true, Some(0))));
        assert_eq!(payload(said(true, Some(3))), serde_json::json!({ "version": 3 }));
        // The same version again: nothing to read.
        assert!(!tell(said(true, Some(3)), said(true, Some(3))));
        // Another device changed it.
        assert!(tell(said(true, Some(3)), said(true, Some(4))));
        // The flag went off: the sidebar is as before.
        assert!(tell(said(true, Some(4)), said(false, Some(4))));
        assert_eq!(payload(said(false, None)), serde_json::Value::Null);
        // A flag that was never on says nothing.
        assert!(!tell(UNTOLD, said(false, None)));
        assert!(!tell(said(false, None), said(false, None)));
        // An older server sends no version: 0, read once.
        assert_eq!(said(true, None), 0);
        assert_ne!(said(true, Some(u64::MAX)), OFF, "a version never reads as the flag off");
    }

    #[test]
    fn the_windows_own_change_is_not_read_again_at_the_next_config() {
        saved(&serde_json::json!({ "version": 7, "order": [] }));
        assert!(!tell(TOLD.load(Ordering::SeqCst), said(true, Some(7))));
        assert!(tell(TOLD.load(Ordering::SeqCst), said(true, Some(8))));
        saved(&serde_json::json!({ "code": "not_found" }));
        assert_eq!(TOLD.load(Ordering::SeqCst), said(true, Some(7)), "an answer without a version changes nothing");
    }
}
