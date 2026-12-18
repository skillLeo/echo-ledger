//! The device token and the screens key in one keychain item on a Mac.
//!
//! A Mac build signed without an Apple Team ID is trusted by the keychain one build at a time, and each keychain item
//! asks for the Mac password once per build: with one item an update asks once, not twice. Windows keeps its two
//! items (Credential Manager never asks).
//!
//! The two items of earlier versions are moved into the one item on first use and deleted only once the one item reads
//! back as written. Whenever a step of that fails, the two items stay and this run uses them as before; the next run
//! tries again. Nothing is read when the stores are made: the first read is `load_token`, once the state is managed.

#![cfg_attr(not(target_os = "macos"), allow(dead_code))]

use std::sync::{Arc, Mutex, MutexGuard};

use serde::{Deserialize, Serialize};

use super::keychain::{self, TokenStore};
use crate::screens::store::{self, KeySource};

/// A keychain item: its service and account.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub struct Item {
    pub service: &'static str,
    pub user: &'static str,
}

/// The one item (a Mac): both secrets.
pub const ONE: Item = Item { service: keychain::SERVICE, user: "app-secrets" };
/// The device token's own item (Windows, and a Mac before the move).
pub const TOKEN: Item = Item { service: keychain::SERVICE, user: keychain::USER };
/// The screens key's own item (Windows, and a Mac before the move).
pub const SCREENS_KEY: Item = Item { service: store::KEY_SERVICE, user: store::KEY_USER };

/// Keychain items as text.
pub trait Items: Send + Sync {
    fn get(&self, item: Item) -> Result<Option<String>, String>;
    fn set(&self, item: Item, value: &str) -> Result<(), String>;
    /// A missing item counts as deleted.
    fn delete(&self, item: Item) -> Result<(), String>;
}

/// The system keychain (macOS Keychain / Windows Credential Manager).
pub struct SystemItems;

impl Items for SystemItems {
    fn get(&self, item: Item) -> Result<Option<String>, String> {
        let entry = keyring::Entry::new(item.service, item.user).map_err(|e| e.to_string())?;
        match entry.get_password() {
            Ok(value) => Ok(Some(value)),
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(e) => Err(e.to_string()),
        }
    }

    fn set(&self, item: Item, value: &str) -> Result<(), String> {
        keyring::Entry::new(item.service, item.user).and_then(|e| e.set_password(value)).map_err(|e| e.to_string())
    }

    fn delete(&self, item: Item) -> Result<(), String> {
        match keyring::Entry::new(item.service, item.user).and_then(|e| e.delete_credential()) {
            Ok(()) | Err(keyring::Error::NoEntry) => Ok(()),
            Err(e) => Err(e.to_string()),
        }
    }
}

/// What the one item holds (JSON).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
struct Content {
    #[serde(default, skip_serializing_if = "Option::is_none")]
    device_token: Option<String>,
    /// Base64, as the screens key's own item keeps it.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    screens_key: Option<String>,
}

impl Content {
    fn text(&self) -> Result<String, String> {
        serde_json::to_string(self).map_err(|e| e.to_string())
    }

    fn parse(text: &str) -> Option<Self> {
        serde_json::from_str(text).ok()
    }
}

/// Where this run keeps the secrets, settled on first use.
enum Mode {
    /// The one item, with what it holds.
    One(Content),
    /// The two items of earlier versions (Windows, or a move that did not complete).
    Two,
}

/// The device token and the screens key, in one item (a Mac) or two.
pub struct Secrets {
    items: Arc<dyn Items>,
    one_item: bool,
    /// Held while the keychain is read or written, so a token saved and a key made at once both stay. Nothing else is
    /// locked under it.
    mode: Mutex<Option<Mode>>,
}

impl Secrets {
    /// Reads nothing yet. `one_item`: keep both secrets in one item (a Mac).
    pub fn new(items: Arc<dyn Items>, one_item: bool) -> Self {
        Self { items, one_item, mode: Mutex::new(None) }
    }

    /// This run's mode, settled on first use. A keychain that cannot be read is asked again next time.
    fn mode(&self) -> Result<MutexGuard<'_, Option<Mode>>, String> {
        let mut mode = self.mode.lock().unwrap_or_else(|p| p.into_inner());
        if mode.is_none() {
            *mode = Some(self.open()?);
        }
        Ok(mode)
    }

    fn open(&self) -> Result<Mode, String> {
        if !self.one_item {
            return Ok(Mode::Two);
        }
        match self.items.get(ONE)? {
            Some(text) => match Content::parse(&text) {
                Some(content) => Ok(Mode::One(content)),
                // Not written by EchoLedger as it is: left alone, and the two items used as before.
                None => {
                    eprintln!("[echoledger] keychain: the shared item has an unknown shape; the separate items are used");
                    Ok(Mode::Two)
                }
            },
            None => Ok(self.move_into_one()),
        }
    }

    /// The two items of an earlier version into the one item; the two are deleted only once it reads back as written.
    /// Any failure keeps the two items, for this run, and the next run tries again.
    fn move_into_one(&self) -> Mode {
        let (token, key) = match (self.items.get(TOKEN), self.items.get(SCREENS_KEY)) {
            (Ok(token), Ok(key)) => (token, key),
            (token, key) => {
                let e = token.err().or(key.err()).unwrap_or_default();
                eprintln!("[echoledger] keychain: the separate items could not be read, so they stay: {e}");
                return Mode::Two;
            }
        };
        if let Some(Err(e)) = key.as_deref().map(store::decode_key) {
            eprintln!("[echoledger] keychain: the screens key's item stays as it is: {e}");
            return Mode::Two;
        }
        let content = Content { device_token: token, screens_key: key };
        // A fresh install: the one item is written with the first secret.
        if content == Content::default() {
            return Mode::One(content);
        }
        let written = content.text().and_then(|text| self.items.set(ONE, &text)).and_then(|()| match self.items.get(ONE)? {
            Some(text) if Content::parse(&text).as_ref() == Some(&content) => Ok(()),
            _ => Err("the shared item did not read back as written".to_string()),
        });
        if let Err(e) = written {
            eprintln!("[echoledger] keychain: the separate items stay: {e}");
            // Gone again, so the next run moves the two items afresh and never reads a wrong copy.
            if let Err(e) = self.items.delete(ONE) {
                eprintln!("[echoledger] keychain: the shared item could not be taken back: {e}");
            }
            return Mode::Two;
        }
        for item in [TOKEN, SCREENS_KEY] {
            if let Err(e) = self.items.delete(item) {
                eprintln!("[echoledger] keychain: an old item stays (it is no longer read): {e}");
            }
        }
        Mode::One(content)
    }

    pub fn token(&self) -> Result<Option<String>, String> {
        match self.mode()?.as_ref().expect("settled") {
            Mode::One(content) => Ok(content.device_token.clone()),
            Mode::Two => self.items.get(TOKEN),
        }
    }

    pub fn save_token(&self, token: &str) -> Result<(), String> {
        let mut mode = self.mode()?;
        match mode.as_mut().expect("settled") {
            Mode::One(content) => {
                let next = Content { device_token: Some(token.to_string()), ..content.clone() };
                self.items.set(ONE, &next.text()?)?;
                *content = next;
                Ok(())
            }
            Mode::Two => self.items.set(TOKEN, token),
        }
    }

    /// Sign-out: the token goes, the screens key stays (screens still waiting for their upload are sealed with it).
    pub fn forget_token(&self) -> Result<(), String> {
        let mut mode = self.mode()?;
        match mode.as_mut().expect("settled") {
            Mode::One(content) => {
                if content.device_token.is_some() {
                    let next = Content { device_token: None, ..content.clone() };
                    self.items.set(ONE, &next.text()?)?;
                    *content = next;
                }
                // A token item a move could not delete goes too.
                if let Err(e) = self.items.delete(TOKEN) {
                    eprintln!("[echoledger] keychain: the old token item stays: {e}");
                }
                Ok(())
            }
            Mode::Two => self.items.delete(TOKEN),
        }
    }

    /// The screens key, made on first use. A key is handed out only once it is stored: a screen sealed with a key
    /// that was never kept could not be read again.
    pub fn screens_key(&self) -> Result<[u8; 32], String> {
        let mut mode = self.mode()?;
        match mode.as_mut().expect("settled") {
            Mode::One(content) => {
                if let Some(stored) = &content.screens_key {
                    return store::decode_key(stored);
                }
                let key = store::new_key()?;
                let next = Content { screens_key: Some(store::encode_key(&key)), ..content.clone() };
                self.items.set(ONE, &next.text()?)?;
                *content = next;
                Ok(key)
            }
            Mode::Two => match self.items.get(SCREENS_KEY)? {
                Some(stored) => store::decode_key(&stored),
                None => {
                    let key = store::new_key()?;
                    self.items.set(SCREENS_KEY, &store::encode_key(&key))?;
                    Ok(key)
                }
            },
        }
    }
}

/// The device token's store, over the shared secrets.
pub struct SecretToken(pub Arc<Secrets>);

impl TokenStore for SecretToken {
    fn load(&self) -> Result<Option<String>, String> {
        self.0.token()
    }

    fn save(&self, token: &str) -> Result<(), String> {
        self.0.save_token(token)
    }

    fn forget(&self) -> Result<(), String> {
        self.0.forget_token()
    }
}

/// The screens key's source, over the shared secrets.
pub struct SecretKeys(pub Arc<Secrets>);

impl KeySource for SecretKeys {
    fn load_or_create(&self) -> Result<[u8; 32], String> {
        self.0.screens_key()
    }
}

/// The app's token store and screens key source: one keychain item on a Mac, the two items elsewhere. Reads nothing.
pub fn system() -> (Box<dyn TokenStore>, Box<dyn KeySource>) {
    #[cfg(target_os = "macos")]
    {
        let secrets = Arc::new(Secrets::new(Arc::new(SystemItems), true));
        (Box::new(SecretToken(secrets.clone())), Box::new(SecretKeys(secrets)))
    }
    #[cfg(not(target_os = "macos"))]
    {
        (Box::new(keychain::KeyringStore), Box::new(store::KeychainKeys))
    }
}

#[cfg(test)]
mod tests {
    use std::collections::{HashMap, HashSet};

    use super::*;

    /// A keychain in memory that can be told to fail, and counts its reads (each read of an item from an earlier build
    /// is a password prompt on a Mac).
    #[derive(Default)]
    struct Fake {
        items: Mutex<HashMap<Item, String>>,
        broken_reads: Mutex<HashSet<Item>>,
        broken_writes: Mutex<HashSet<Item>>,
        /// Answered as written, but nothing kept.
        lost_writes: Mutex<HashSet<Item>>,
        broken_deletes: Mutex<HashSet<Item>>,
        reads: Mutex<Vec<Item>>,
    }

    impl Fake {
        fn with(items: &[(Item, &str)]) -> Arc<Self> {
            let fake = Arc::new(Self::default());
            for (item, value) in items {
                fake.items.lock().unwrap().insert(*item, value.to_string());
            }
            fake
        }
        fn value(&self, item: Item) -> Option<String> {
            self.items.lock().unwrap().get(&item).cloned()
        }
        fn has(&self, item: Item) -> bool {
            self.value(item).is_some()
        }
        fn one(&self) -> Content {
            Content::parse(&self.value(ONE).expect("the one item")).expect("JSON")
        }
        fn reads_of(&self, item: Item) -> usize {
            self.reads.lock().unwrap().iter().filter(|i| **i == item).count()
        }
        fn break_reads(&self, item: Item) {
            self.broken_reads.lock().unwrap().insert(item);
        }
        fn break_writes(&self, item: Item) {
            self.broken_writes.lock().unwrap().insert(item);
        }
        fn lose_writes(&self, item: Item) {
            self.lost_writes.lock().unwrap().insert(item);
        }
        fn break_deletes(&self, item: Item) {
            self.broken_deletes.lock().unwrap().insert(item);
        }
        fn mend(&self) {
            self.broken_reads.lock().unwrap().clear();
            self.broken_writes.lock().unwrap().clear();
            self.lost_writes.lock().unwrap().clear();
            self.broken_deletes.lock().unwrap().clear();
        }
    }

    impl Items for Fake {
        fn get(&self, item: Item) -> Result<Option<String>, String> {
            self.reads.lock().unwrap().push(item);
            if self.broken_reads.lock().unwrap().contains(&item) {
                return Err("the person said no".into());
            }
            Ok(self.value(item))
        }
        fn set(&self, item: Item, value: &str) -> Result<(), String> {
            if self.broken_writes.lock().unwrap().contains(&item) {
                return Err("the keychain is locked".into());
            }
            if !self.lost_writes.lock().unwrap().contains(&item) {
                self.items.lock().unwrap().insert(item, value.to_string());
            }
            Ok(())
        }
        fn delete(&self, item: Item) -> Result<(), String> {
            if self.broken_deletes.lock().unwrap().contains(&item) {
                return Err("the keychain is locked".into());
            }
            self.items.lock().unwrap().remove(&item);
            Ok(())
        }
    }

    /// One run of the app on a Mac over this keychain.
    fn mac(fake: &Arc<Fake>) -> (SecretToken, SecretKeys) {
        let secrets = Arc::new(Secrets::new(fake.clone(), true));
        (SecretToken(secrets.clone()), SecretKeys(secrets))
    }

    fn windows(fake: &Arc<Fake>) -> (SecretToken, SecretKeys) {
        let secrets = Arc::new(Secrets::new(fake.clone(), false));
        (SecretToken(secrets.clone()), SecretKeys(secrets))
    }

    const KEY: [u8; 32] = [7; 32];

    fn old_items() -> Arc<Fake> {
        Fake::with(&[(TOKEN, "tok-1"), (SCREENS_KEY, &store::encode_key(&KEY))])
    }

    #[test]
    fn made_without_a_read_so_the_state_is_managed_before_the_keychain_asks() {
        let fake = old_items();
        let _ = mac(&fake);
        assert!(fake.reads.lock().unwrap().is_empty());
    }

    #[test]
    fn a_fresh_install_keeps_both_secrets_in_one_item() {
        let fake = Arc::new(Fake::default());
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(None));
        assert!(fake.items.lock().unwrap().is_empty(), "nothing written before there is a secret");
        let key = keys.load_or_create().unwrap();
        token.save("tok-1").unwrap();
        let stored: Vec<Item> = fake.items.lock().unwrap().keys().copied().collect();
        assert_eq!(stored, vec![ONE], "one item");
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&key)) });
        // The next run (an update) finds both in the one item.
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(key));
        assert!(!fake.has(TOKEN) && !fake.has(SCREENS_KEY));
    }

    #[test]
    fn a_run_reads_the_one_item_once() {
        let fake = Fake::with(&[(ONE, r#"{"device_token":"tok-1"}"#)]);
        let (token, keys) = mac(&fake);
        token.load().unwrap();
        keys.load_or_create().unwrap();
        token.load().unwrap();
        assert_eq!(fake.reads_of(ONE), 1, "one read, so at most one prompt");
        assert_eq!(fake.reads_of(TOKEN) + fake.reads_of(SCREENS_KEY), 0, "the old items are not looked for again");
    }

    #[test]
    fn an_update_moves_the_two_items_into_one_and_deletes_them() {
        let fake = old_items();
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY), "the same key: the saved screens stay readable");
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&KEY)) });
        assert!(!fake.has(TOKEN) && !fake.has(SCREENS_KEY), "the old items are gone");
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert_eq!(fake.reads_of(TOKEN), 1, "read once, by the move");
    }

    #[test]
    fn a_move_with_only_the_token_keeps_it_and_makes_the_key_in_the_one_item() {
        let fake = Fake::with(&[(TOKEN, "tok-1")]);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        let key = keys.load_or_create().unwrap();
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&key)) });
        assert!(!fake.has(TOKEN) && !fake.has(SCREENS_KEY));
    }

    #[test]
    fn a_failed_write_during_the_move_keeps_the_two_items_and_uses_them() {
        let fake = old_items();
        fake.break_writes(ONE);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert!(!fake.has(ONE));
        assert_eq!(fake.value(TOKEN).as_deref(), Some("tok-1"));
        assert_eq!(fake.value(SCREENS_KEY), Some(store::encode_key(&KEY)));
        // This run goes on with the two items: a sign-in lands in the token's item.
        token.save("tok-2").unwrap();
        assert_eq!(fake.value(TOKEN).as_deref(), Some("tok-2"));
        // The next run moves them.
        fake.mend();
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-2".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert!(!fake.has(TOKEN) && !fake.has(SCREENS_KEY));
    }

    #[test]
    fn a_write_that_does_not_read_back_keeps_the_two_items() {
        let fake = old_items();
        fake.lose_writes(ONE);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert!(fake.has(TOKEN) && fake.has(SCREENS_KEY), "nothing deleted before the one item reads back");
    }

    #[test]
    fn a_one_item_that_reads_back_wrong_is_taken_back() {
        struct Garbled(Arc<Fake>);
        impl Items for Garbled {
            fn get(&self, item: Item) -> Result<Option<String>, String> {
                Ok(self.0.get(item)?.map(|v| if item == ONE { r#"{"device_token":"other"}"#.to_string() } else { v }))
            }
            fn set(&self, item: Item, value: &str) -> Result<(), String> {
                self.0.set(item, value)
            }
            fn delete(&self, item: Item) -> Result<(), String> {
                self.0.delete(item)
            }
        }
        let fake = old_items();
        let secrets = Arc::new(Secrets::new(Arc::new(Garbled(fake.clone())), true));
        assert_eq!(secrets.token(), Ok(Some("tok-1".into())));
        assert_eq!(secrets.screens_key(), Ok(KEY));
        assert!(!fake.has(ONE), "a next run moves again");
        assert!(fake.has(TOKEN) && fake.has(SCREENS_KEY));
    }

    #[test]
    fn an_old_item_that_cannot_be_read_stops_the_move_and_deletes_nothing() {
        let fake = old_items();
        fake.break_reads(SCREENS_KEY);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())), "the token as before");
        assert!(keys.load_or_create().is_err(), "no new key over one that could not be read");
        assert!(!fake.has(ONE));
        assert_eq!(fake.value(SCREENS_KEY), Some(store::encode_key(&KEY)));
        fake.mend();
        assert_eq!(keys.load_or_create(), Ok(KEY), "asked again later in the run");
    }

    #[test]
    fn an_old_key_of_the_wrong_shape_is_left_as_it_is() {
        let fake = Fake::with(&[(TOKEN, "tok-1"), (SCREENS_KEY, "not a key")]);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert!(keys.load_or_create().is_err());
        assert!(!fake.has(ONE));
        assert_eq!(fake.value(SCREENS_KEY).as_deref(), Some("not a key"));
        assert!(fake.has(TOKEN));
    }

    #[test]
    fn old_items_that_cannot_be_deleted_are_left_and_the_one_item_is_used() {
        let fake = old_items();
        fake.break_deletes(TOKEN);
        fake.break_deletes(SCREENS_KEY);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert!(fake.has(ONE));
        token.save("tok-2").unwrap();
        assert_eq!(fake.one().device_token.as_deref(), Some("tok-2"));
        // Sign-out takes the old token item too, once it can.
        fake.mend();
        token.forget().unwrap();
        assert!(!fake.has(TOKEN));
    }

    #[test]
    fn the_one_item_unreadable_is_asked_again_and_never_written_over() {
        let fake = Fake::with(&[(ONE, r#"{"device_token":"tok-1","screens_key":"BwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwcHBwc="}"#)]);
        fake.break_reads(ONE);
        let (token, keys) = mac(&fake);
        assert!(token.load().is_err());
        assert!(keys.load_or_create().is_err());
        assert!(token.save("tok-2").is_err(), "nothing written over what could not be read");
        fake.mend();
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
    }

    #[test]
    fn a_one_item_of_unknown_shape_is_left_and_the_two_items_used() {
        let fake = Fake::with(&[(ONE, "garbage"), (TOKEN, "tok-1")]);
        let (token, _) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        token.save("tok-2").unwrap();
        assert_eq!(fake.value(ONE).as_deref(), Some("garbage"));
        assert_eq!(fake.value(TOKEN).as_deref(), Some("tok-2"));
    }

    #[test]
    fn sign_out_forgets_the_token_and_keeps_the_screens_key() {
        let fake = old_items();
        let (token, keys) = mac(&fake);
        assert_eq!(keys.load_or_create(), Ok(KEY));
        token.forget().unwrap();
        assert_eq!(token.load(), Ok(None));
        assert_eq!(fake.one(), Content { device_token: None, screens_key: Some(store::encode_key(&KEY)) });
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(None));
        assert_eq!(keys.load_or_create(), Ok(KEY), "screens sealed before the sign-out stay readable");
        token.save("tok-3").unwrap();
        assert_eq!(fake.one(), Content { device_token: Some("tok-3".into()), screens_key: Some(store::encode_key(&KEY)) });
    }

    #[test]
    fn a_key_that_could_not_be_stored_is_never_handed_out() {
        let fake = Fake::with(&[(ONE, r#"{"device_token":"tok-1"}"#)]);
        let (token, keys) = mac(&fake);
        fake.break_writes(ONE);
        assert!(keys.load_or_create().is_err());
        assert!(token.save("tok-2").is_err());
        assert_eq!(token.load(), Ok(Some("tok-1".into())), "this run's copy follows what was stored");
        fake.mend();
        let key = keys.load_or_create().unwrap();
        assert_eq!(mac(&fake).1.load_or_create(), Ok(key));
    }

    #[test]
    fn a_token_saved_and_a_key_made_at_once_both_stay() {
        let fake = Arc::new(Fake::default());
        let (token, keys) = mac(&fake);
        let saver = std::thread::spawn(move || token.save("tok-1"));
        let key = keys.load_or_create().unwrap();
        saver.join().unwrap().unwrap();
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&key)) });
    }

    #[test]
    fn windows_keeps_the_two_items() {
        let fake = old_items();
        let (token, keys) = windows(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        token.save("tok-2").unwrap();
        token.forget().unwrap();
        assert!(!fake.has(ONE) && !fake.has(TOKEN));
        assert_eq!(fake.value(SCREENS_KEY), Some(store::encode_key(&KEY)), "sign-out keeps the screens key");
        let fresh = Arc::new(Fake::default());
        let (_, keys) = windows(&fresh);
        let key = keys.load_or_create().unwrap();
        assert_eq!(fresh.value(SCREENS_KEY), Some(store::encode_key(&key)));
        assert!(!fresh.has(ONE));
    }

    #[test]
    fn the_app_uses_these_stores_and_the_smoke_test_none() {
        let lib = include_str!("../lib.rs");
        let load = &lib[lib.find("    fn load(data_dir: PathBuf, smoke: bool) -> Self {").unwrap()..];
        assert!(load.contains("net::secrets::system()"), "{}", &load[..400]);
        assert!(load.contains("smoke::NoKeys") && load.contains("MemoryStore::default()"));
        let screens = include_str!("../screens/mod.rs");
        assert!(!screens.contains("KeychainKeys"));
    }
}
