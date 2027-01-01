//! Device token storage in the OS keychain via keyring 4.x: its own item in Windows Credential Manager; on a Mac it
//! shares one item with the screens key (`net::secrets`).
//! The token is loaded into Rust state and never crosses IPC to the webview.

use std::sync::Mutex;

use super::secrets::{self, Item, SystemItems};
use crate::lock::AppLock;
use crate::sign_outs::Ending;

pub trait TokenStore: Send + Sync {
    fn load(&self) -> Result<Option<String>, String>;
    fn save(&self, token: &str) -> Result<(), String>;
    fn forget(&self) -> Result<(), String>;
    /// Signed out: the token goes, and `ending` waits for its server to be told (`sign_outs`).
    fn sign_out(&self, ending: Option<Ending>) -> Result<(), String>;
    /// Changes the sign-ins whose server is still to be told, and says which they are then.
    fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<Ending>)) -> Result<Vec<Ending>, String>;
    /// The app lock, kept beside the token; none while there is no PIN. Read at the start (`AppState::settle_app_lock`).
    fn app_lock(&self) -> Result<Option<AppLock>, String>;
    fn set_app_lock(&self, lock: Option<AppLock>) -> Result<(), String>;
}

/// The installed app's service (its identifier): another identifier's items are named by it (`secrets::Names::of`).
pub(crate) const SERVICE: &str = "com.echoledger.desktop";
pub(crate) const USER: &str = "device-token";
/// The sign-ins whose server is still to be told that they ended (`sign_outs`).
pub(crate) const SIGN_OUTS: &str = "sign-outs";
/// The app lock, and the token with it while the lock is on (`secrets::read_lock`).
pub(crate) const APP_LOCK: &str = "app-lock";

/// The token's own item (Windows): `service` is the app identifier's (`secrets::Names::of`).
pub struct KeyringStore {
    pub service: &'static str,
}

impl TokenStore for KeyringStore {
    fn load(&self) -> Result<Option<String>, String> {
        secrets::read_token(&SystemItems, self.item(USER), self.item(APP_LOCK))
    }

    fn save(&self, token: &str) -> Result<(), String> {
        secrets::write_token(&SystemItems, self.item(USER), self.item(APP_LOCK), token)
    }

    fn forget(&self) -> Result<(), String> {
        secrets::forget_token(&SystemItems, self.item(USER), self.item(APP_LOCK))
    }

    fn sign_out(&self, ending: Option<Ending>) -> Result<(), String> {
        secrets::keep_ending(&SystemItems, self.item(SIGN_OUTS), ending);
        self.forget()
    }

    fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<Ending>)) -> Result<Vec<Ending>, String> {
        secrets::change_endings(&SystemItems, self.item(SIGN_OUTS), change)
    }

    fn app_lock(&self) -> Result<Option<AppLock>, String> {
        secrets::read_lock(&SystemItems, self.item(APP_LOCK))
    }

    fn set_app_lock(&self, lock: Option<AppLock>) -> Result<(), String> {
        secrets::write_lock(&SystemItems, self.item(USER), self.item(APP_LOCK), lock)
    }
}

impl KeyringStore {
    fn item(&self, user: &'static str) -> Item {
        Item { service: self.service, user }
    }
}

/// In-memory store for tests.
#[derive(Default)]
pub struct MemoryStore(pub Mutex<Option<String>>, Mutex<Vec<Ending>>, Mutex<Option<AppLock>>);

impl TokenStore for MemoryStore {
    fn load(&self) -> Result<Option<String>, String> {
        Ok(self.0.lock().unwrap().clone())
    }

    fn save(&self, token: &str) -> Result<(), String> {
        *self.0.lock().unwrap() = Some(token.to_string());
        Ok(())
    }

    fn forget(&self) -> Result<(), String> {
        *self.0.lock().unwrap() = None;
        Ok(())
    }

    fn sign_out(&self, ending: Option<Ending>) -> Result<(), String> {
        if let Some(ending) = ending {
            crate::sign_outs::add(&mut self.1.lock().unwrap(), ending);
        }
        self.forget()
    }

    fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<Ending>)) -> Result<Vec<Ending>, String> {
        let mut waiting = self.1.lock().unwrap();
        change(&mut waiting);
        Ok(waiting.clone())
    }

    fn app_lock(&self) -> Result<Option<AppLock>, String> {
        Ok(self.2.lock().unwrap().clone())
    }

    fn set_app_lock(&self, lock: Option<AppLock>) -> Result<(), String> {
        *self.2.lock().unwrap() = lock;
        Ok(())
    }
}
