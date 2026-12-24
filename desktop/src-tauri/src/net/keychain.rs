//! Device token storage in the OS keychain via keyring 4.x: its own item in Windows Credential Manager; on a Mac it
//! shares one item with the screens key (`net::secrets`).
//! The token is loaded into Rust state and never crosses IPC to the webview.

use std::sync::Mutex;

pub trait TokenStore: Send + Sync {
    fn load(&self) -> Result<Option<String>, String>;
    fn save(&self, token: &str) -> Result<(), String>;
    fn forget(&self) -> Result<(), String>;
}

/// The installed app's service (its identifier): another identifier's items are named by it (`secrets::Names::of`).
pub(crate) const SERVICE: &str = "com.echoledger.desktop";
pub(crate) const USER: &str = "device-token";

/// The token's own item (Windows): `service` is the app identifier's (`secrets::Names::of`).
pub struct KeyringStore {
    pub service: &'static str,
}

impl TokenStore for KeyringStore {
    fn load(&self) -> Result<Option<String>, String> {
        let entry = keyring::Entry::new(self.service, USER).map_err(|e| e.to_string())?;
        match entry.get_password() {
            Ok(token) => Ok(Some(token)),
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(e) => Err(e.to_string()),
        }
    }

    fn save(&self, token: &str) -> Result<(), String> {
        keyring::Entry::new(self.service, USER).and_then(|e| e.set_password(token)).map_err(|e| e.to_string())
    }

    fn forget(&self) -> Result<(), String> {
        match keyring::Entry::new(self.service, USER).and_then(|e| e.delete_credential()) {
            Ok(()) | Err(keyring::Error::NoEntry) => Ok(()),
            Err(e) => Err(e.to_string()),
        }
    }
}

/// In-memory store for tests.
#[derive(Default)]
pub struct MemoryStore(pub Mutex<Option<String>>);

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
}
