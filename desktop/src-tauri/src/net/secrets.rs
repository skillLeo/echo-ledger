//! The device token and the screens key in one keychain item on a Mac.
//!
//! A Mac build signed without an Apple Team ID is trusted by the keychain one build at a time, and each keychain item
//! asks for the Mac password once per build: with one item an update asks once, not twice. Windows keeps its two
//! items (Credential Manager never asks).
//!
//! The two items of earlier versions are moved into the one item on first use. The token's item is deleted only once
//! the one item reads back as written; the screens key's item stays one more version (never read again) for an older
//! version put back. Whenever a step of that fails, the two items stay and this run uses them as before; the next run
//! tries again. A one item such a run could not take back goes before it writes anything, or the write is refused.
//! Nothing is read when the stores are made: the first read is `load_token`, once the state is managed.

#![cfg_attr(not(target_os = "macos"), allow(dead_code))]

use std::sync::{Arc, Mutex, MutexGuard};

use serde::{Deserialize, Serialize};

use super::keychain::{self, TokenStore};
use crate::lock::AppLock;
use crate::screens::store::{self, KeySource};
use crate::sign_outs::{self, Ending};

/// A keychain item: its service and account.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub struct Item {
    pub service: &'static str,
    pub user: &'static str,
}

/// The installed app's one item (a Mac): both secrets.
pub const ONE: Item = Item { service: keychain::SERVICE, user: "app-secrets" };
/// The installed app's device token item (Windows, and a Mac before the move).
pub const TOKEN: Item = Item { service: keychain::SERVICE, user: keychain::USER };
/// The installed app's screens key item (Windows, and a Mac before the move).
pub const SCREENS_KEY: Item = Item { service: store::KEY_SERVICE, user: store::KEY_USER };
/// The installed app's item of sign-ins whose server is still to be told that they ended (Windows; `sign_outs`).
pub const SIGN_OUTS: Item = Item { service: keychain::SERVICE, user: keychain::SIGN_OUTS };
/// The installed app's item of the app lock (Windows).
pub const APP_LOCK: Item = Item { service: keychain::SERVICE, user: keychain::APP_LOCK };

/// The keychain items of one app identifier (tauri.conf.json `identifier`): the one item's and the token's service is
/// the identifier, the screens key's is the identifier and `.screens`. The installed app (com.echoledger.desktop) keeps
/// the names it always had (`INSTALLED`); a build with another identifier, a development or renamed build, has items of
/// its own and never reads the installed app's.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Names {
    pub one: Item,
    pub token: Item,
    pub screens_key: Item,
    pub sign_outs: Item,
    pub app_lock: Item,
}

impl Names {
    pub const INSTALLED: Names = Names { one: ONE, token: TOKEN, screens_key: SCREENS_KEY, sign_outs: SIGN_OUTS, app_lock: APP_LOCK };

    /// The items of `identifier`. Made once a run (`system`), so the names live as long as the app.
    pub fn of(identifier: &str) -> Names {
        let service: &'static str = identifier.to_owned().leak();
        let screens: &'static str = format!("{identifier}.screens").leak();
        Names {
            one: Item { service, user: ONE.user },
            token: Item { service, user: TOKEN.user },
            screens_key: Item { service: screens, user: SCREENS_KEY.user },
            sign_outs: Item { service, user: SIGN_OUTS.user },
            app_lock: Item { service, user: APP_LOCK.user },
        }
    }
}

/// An item whose value is no text: something else than EchoLedger wrote it.
const NOT_TEXT: &str = "the item holds no text";

/// Keychain items as text.
pub trait Items: Send + Sync {
    /// [`NOT_TEXT`] when its value is none.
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
            Err(keyring::Error::BadEncoding(_)) => Err(NOT_TEXT.into()),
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
#[derive(Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
struct Content {
    #[serde(default, skip_serializing_if = "Option::is_none")]
    device_token: Option<String>,
    /// Base64, as the screens key's own item keeps it.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    screens_key: Option<String>,
    /// Sign-ins whose server is still to be told that they ended (`sign_outs`).
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    sign_outs: Vec<Ending>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    app_lock: Option<AppLock>,
    /// The device token while the app lock is on ([`Content::with`]).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    locked_token: Option<String>,
}

/// Says which secrets are there, never what they are.
impl std::fmt::Debug for Content {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        let shown = |secret: &Option<String>| if secret.is_some() { "<kept>" } else { "<none>" };
        f.debug_struct("Content")
            .field("device_token", &shown(&self.device_token))
            .field("screens_key", &shown(&self.screens_key))
            .field("sign_outs", &self.sign_outs.len())
            .field("app_lock", &self.app_lock)
            .field("locked_token", &shown(&self.locked_token))
            .finish()
    }
}

impl Content {
    fn token(&self) -> Option<String> {
        self.locked_token.clone().or_else(|| self.device_token.clone())
    }

    /// The token and the lock. While the lock is on, the token stands where versions before 2.4.1 do not look: they know
    /// nothing of it, and would open the app to whoever starts one of them.
    fn with(self, token: Option<String>, app_lock: Option<AppLock>) -> Self {
        let (device_token, locked_token) = if app_lock.as_ref().is_some_and(|lock| lock.on) { (None, token) } else { (token, None) };
        Self { device_token, locked_token, app_lock, ..self }
    }

    fn text(&self) -> Result<String, String> {
        serde_json::to_string(self).map_err(|e| e.to_string())
    }

    fn parse(text: &str) -> Option<Self> {
        serde_json::from_str(text).ok()
    }
}

/// A write refused while a leftover shared item stays, in the app's words.
const BUSY: &str = "try again in a moment.";

/// Where this run keeps the secrets, settled on first use.
enum Mode {
    /// The one item, with what it holds.
    One(Content),
    /// The two items of earlier versions (Windows, or a move that did not complete).
    Two {
        /// A one item that a move wrote but could not confirm nor take back. A next run would trust it over the two
        /// items, so nothing is written to them while it stays: it is taken back first, or the write is refused.
        one_left: bool,
    },
}

/// The device token and the screens key, in one item (a Mac) or two.
pub struct Secrets {
    items: Arc<dyn Items>,
    one_item: bool,
    /// This app identifier's items.
    names: Names,
    /// Held while the keychain is read or written, so a token saved and a key made at once both stay. Nothing else is
    /// locked under it.
    mode: Mutex<Option<Mode>>,
}

impl Secrets {
    /// Reads nothing yet. `one_item`: keep both secrets in one item (a Mac). `names`: the app identifier's items.
    pub fn new(items: Arc<dyn Items>, one_item: bool, names: Names) -> Self {
        Self { items, one_item, names, mode: Mutex::new(None) }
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
            return Ok(Mode::Two { one_left: false });
        }
        match self.items.get(self.names.one)? {
            Some(text) => match Content::parse(&text) {
                Some(content) => Ok(Mode::One(content)),
                // Not written by EchoLedger as it is: left alone, and the two items used as before.
                None => {
                    eprintln!("[echoledger] keychain: the shared item has an unknown shape; the separate items are used");
                    Ok(Mode::Two { one_left: false })
                }
            },
            None => Ok(self.move_into_one()),
        }
    }

    /// The two items of an earlier version into the one item; the token's item is deleted only once it reads back as
    /// written. The screens key's item stays one more version (never read once the one item is there), so an older
    /// version put back can still read the screens waiting for their upload. Any failure keeps the two items, for this
    /// run, and the next run tries again.
    fn move_into_one(&self) -> Mode {
        let (token, key) = match (self.items.get(self.names.token), self.items.get(self.names.screens_key)) {
            (Ok(token), Ok(key)) => (token, key),
            (token, key) => {
                let e = token.err().or(key.err()).unwrap_or_default();
                eprintln!("[echoledger] keychain: the separate items could not be read, so they stay: {e}");
                return Mode::Two { one_left: false };
            }
        };
        if let Some(Err(e)) = key.as_deref().map(store::decode_key) {
            eprintln!("[echoledger] keychain: the screens key's item stays as it is: {e}");
            return Mode::Two { one_left: false };
        }
        // The servers still to be told of a sign-out go along (an unreadable list is no reason to stay with two items).
        let sign_outs = change_endings(self.items.as_ref(), self.names.sign_outs, &mut |_| ()).unwrap_or_default();
        let content = Content { device_token: token, screens_key: key, sign_outs, ..Content::default() };
        // A fresh install: the one item is written with the first secret.
        if content == Content::default() {
            return Mode::One(content);
        }
        let written = content.text().and_then(|text| self.items.set(self.names.one, &text)).and_then(|()| match self.items.get(self.names.one)? {
            Some(text) if Content::parse(&text).as_ref() == Some(&content) => Ok(()),
            _ => Err("the shared item did not read back as written".to_string()),
        });
        if let Err(e) = written {
            eprintln!("[echoledger] keychain: the separate items stay: {e}");
            // Taken back, so the next run moves the two items afresh instead of trusting a copy that never read back
            // right. One that cannot be taken back is noted: it goes before this run writes anything (`one_left`).
            let one_left = match self.items.delete(self.names.one) {
                Ok(()) => false,
                Err(e) => {
                    eprintln!("[echoledger] keychain: the shared item could not be taken back: {e}");
                    true
                }
            };
            return Mode::Two { one_left };
        }
        for moved in [self.names.token, self.names.sign_outs] {
            if let Err(e) = self.items.delete(moved) {
                eprintln!("[echoledger] keychain: an old item stays (it is no longer read): {e}");
            }
        }
        Mode::One(content)
    }

    /// Before a write to the two items: a one item left by a move goes first, or nothing is written (a next run would
    /// read it instead, and lose the write).
    fn take_back_one(&self, one_left: &mut bool) -> Result<(), String> {
        if *one_left {
            // The person reads this after AppError::Keychain's own words; the details go to the log only.
            self.items.delete(self.names.one).map_err(|e| {
                eprintln!("[echoledger] keychain: the shared item left by an unfinished move could not be removed, so nothing is written: {e}");
                BUSY.to_string()
            })?;
            *one_left = false;
        }
        Ok(())
    }

    pub fn token(&self) -> Result<Option<String>, String> {
        match self.mode()?.as_ref().expect("settled") {
            Mode::One(content) => Ok(content.token()),
            Mode::Two { .. } => read_token(self.items.as_ref(), self.names.token, self.names.app_lock),
        }
    }

    pub fn save_token(&self, token: &str) -> Result<(), String> {
        let mut mode = self.mode()?;
        match mode.as_mut().expect("settled") {
            Mode::One(content) => {
                let next = content.clone().with(Some(token.to_string()), content.app_lock.clone());
                self.items.set(self.names.one, &next.text()?)?;
                *content = next;
                Ok(())
            }
            Mode::Two { one_left } => {
                self.take_back_one(one_left)?;
                write_token(self.items.as_ref(), self.names.token, self.names.app_lock, token)
            }
        }
    }

    /// The token goes, the screens key stays (screens still waiting for their upload are sealed with it).
    pub fn forget_token(&self) -> Result<(), String> {
        self.sign_out(None)
    }

    /// Sign-out: as `forget_token`, and `ending` waits for its server to be told: in the same write on a Mac.
    pub fn sign_out(&self, ending: Option<Ending>) -> Result<(), String> {
        let mut mode = self.mode()?;
        match mode.as_mut().expect("settled") {
            Mode::One(content) => {
                if content.token().is_some() || ending.is_some() {
                    let mut next = content.clone().with(None, content.app_lock.clone());
                    if let Some(ending) = ending {
                        sign_outs::add(&mut next.sign_outs, ending);
                    }
                    self.items.set(self.names.one, &next.text()?)?;
                    *content = next;
                }
                // A token item a move could not delete goes too.
                if let Err(e) = self.items.delete(self.names.token) {
                    eprintln!("[echoledger] keychain: the old token item stays: {e}");
                }
                Ok(())
            }
            Mode::Two { one_left } => {
                self.take_back_one(one_left)?;
                keep_ending(self.items.as_ref(), self.names.sign_outs, ending);
                forget_token(self.items.as_ref(), self.names.token, self.names.app_lock)
            }
        }
    }

    /// The sign-ins whose server is still to be told, after `change`. Never the first to open the keychain: that may ask
    /// the person for a password, and nobody has asked for anything here.
    pub fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<Ending>)) -> Result<Vec<Ending>, String> {
        let mut mode = self.mode.lock().unwrap_or_else(|p| p.into_inner());
        match mode.as_mut() {
            None => Ok(Vec::new()),
            Some(Mode::One(content)) => {
                let mut next = content.clone();
                change(&mut next.sign_outs);
                if next != *content {
                    self.items.set(self.names.one, &next.text()?)?;
                    *content = next;
                }
                Ok(content.sign_outs.clone())
            }
            Some(Mode::Two { one_left }) => {
                self.take_back_one(one_left)?;
                change_endings(self.items.as_ref(), self.names.sign_outs, change)
            }
        }
    }

    /// The app lock, beside the token. As `sign_outs`, never the first to open the keychain. A Mac has it in the one item
    /// only: there whoever deletes it is signed out with it.
    pub fn app_lock(&self) -> Result<Option<AppLock>, String> {
        match self.mode.lock().unwrap_or_else(|p| p.into_inner()).as_ref() {
            None => Err("the keychain was not opened".into()),
            Some(Mode::One(content)) => Ok(content.app_lock.clone()),
            Some(Mode::Two { .. }) if self.one_item => Ok(None),
            Some(Mode::Two { .. }) => read_lock(self.items.as_ref(), self.names.app_lock),
        }
    }

    pub fn set_app_lock(&self, lock: Option<AppLock>) -> Result<(), String> {
        let mut mode = self.mode()?;
        // A Mac that still has the separate items moves them first; where that does not go, neither does a lock.
        if self.one_item
            && let Some(Mode::Two { one_left }) = mode.as_mut()
        {
            self.take_back_one(one_left)?;
            if self.items.get(self.names.one)?.is_some() {
                return Err(BUSY.into());
            }
            *mode = Some(self.move_into_one());
            if matches!(*mode, Some(Mode::Two { .. })) {
                return Err(BUSY.into());
            }
        }
        match mode.as_mut().expect("settled") {
            Mode::One(content) => {
                // A token item that a move could not delete would sign in whoever deletes the one item, without a lock.
                if lock.as_ref().is_some_and(|lock| lock.on) {
                    self.items.delete(self.names.token).map_err(|e| {
                        eprintln!("[echoledger] keychain: an old token item stays, so there is no lock: {e}");
                        BUSY.to_string()
                    })?;
                }
                let next = content.clone().with(content.token(), lock);
                self.items.set(self.names.one, &next.text()?)?;
                *content = next;
                Ok(())
            }
            Mode::Two { one_left } => {
                self.take_back_one(one_left)?;
                write_lock(self.items.as_ref(), self.names.token, self.names.app_lock, lock)
            }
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
                self.items.set(self.names.one, &next.text()?)?;
                *content = next;
                Ok(key)
            }
            Mode::Two { one_left } => match self.items.get(self.names.screens_key)? {
                Some(stored) => store::decode_key(&stored),
                None => {
                    self.take_back_one(one_left)?;
                    let key = store::new_key()?;
                    self.items.set(self.names.screens_key, &store::encode_key(&key))?;
                    Ok(key)
                }
            },
        }
    }
}

// ---- The app lock in an item of its own (Windows) ------------------------------------------------------------------------
//
// While the lock is on, the token moves into the lock's item, out of the one that versions before 2.4.1 read: they know
// nothing of the lock, and would open the app to whoever starts one of them. In one item both have one fate: whoever deletes
// or changes it, in Credential Manager say, is signed out. So is whoever puts another sign-in beside it.

/// The lock's item (JSON).
#[derive(Clone, Serialize, Deserialize)]
struct Locked {
    lock: AppLock,
    /// Only while the lock is on.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    token: Option<String>,
}

/// One of the steps below at a time: each reads before it writes.
static LOCK_ITEM: Mutex<()> = Mutex::new(());

fn locked(items: &dyn Items, lock: Item) -> Result<Option<Locked>, String> {
    match items.get(lock) {
        Err(e) if e == NOT_TEXT => Ok(None),
        text => Ok(text?.and_then(|text| serde_json::from_str(&text).ok())),
    }
}

fn keep_locked(items: &dyn Items, token: Item, lock: Item, kept: &Locked) -> Result<(), String> {
    items.set(lock, &serde_json::to_string(kept).map_err(|e| e.to_string())?)?;
    // Behind the lock first, then out of the older versions' reach: what could not go is moved at the next start.
    if kept.lock.on
        && let Err(e) = items.delete(token)
    {
        eprintln!("[echoledger] keychain: an older version of EchoLedger could still read the sign-in: {e}");
    }
    Ok(())
}

pub(crate) fn read_lock(items: &dyn Items, lock: Item) -> Result<Option<AppLock>, String> {
    Ok(locked(items, lock)?.map(|kept| kept.lock))
}

pub(crate) fn read_token(items: &dyn Items, token: Item, lock: Item) -> Result<Option<String>, String> {
    let _guard = LOCK_ITEM.lock().unwrap_or_else(|p| p.into_inner());
    token_now(items, token, lock)
}

fn token_now(items: &dyn Items, token: Item, lock: Item) -> Result<Option<String>, String> {
    let plain = items.get(token)?;
    match locked(items, lock)? {
        Some(kept) if kept.lock.on => match plain {
            None => Ok(kept.token),
            // A step that a crash or a refused delete cut short: now out of the older versions' reach.
            Some(plain) if kept.token.as_ref() == Some(&plain) => {
                if let Err(e) = items.delete(token) {
                    eprintln!("[echoledger] keychain: an older version of EchoLedger could still read the sign-in: {e}");
                }
                Ok(Some(plain))
            }
            // Another sign-in: an older version's since, perhaps somebody else's. The app's files are that one's by now, the
            // lock is not. Nobody is signed in, neither as the one nor as the other.
            Some(_) => Ok(None),
        },
        _ => Ok(plain),
    }
}

pub(crate) fn write_token(items: &dyn Items, token: Item, lock: Item, value: &str) -> Result<(), String> {
    let _guard = LOCK_ITEM.lock().unwrap_or_else(|p| p.into_inner());
    match locked(items, lock)? {
        Some(kept) if kept.lock.on => {
            // First: one that stayed there would look like somebody else's (`token_now`).
            items.delete(token)?;
            keep_locked(items, token, lock, &Locked { token: Some(value.to_string()), ..kept })
        }
        _ => items.set(token, value),
    }
}

pub(crate) fn forget_token(items: &dyn Items, token: Item, lock: Item) -> Result<(), String> {
    let _guard = LOCK_ITEM.lock().unwrap_or_else(|p| p.into_inner());
    if let Some(kept) = locked(items, lock)?.filter(|kept| kept.token.is_some()) {
        keep_locked(items, token, lock, &Locked { token: None, ..kept })?;
    }
    items.delete(token)
}

pub(crate) fn write_lock(items: &dyn Items, token: Item, lock: Item, new: Option<AppLock>) -> Result<(), String> {
    let _guard = LOCK_ITEM.lock().unwrap_or_else(|p| p.into_inner());
    let signed_in = token_now(items, token, lock)?;
    match new {
        Some(new) if new.on => keep_locked(items, token, lock, &Locked { lock: new, token: signed_in }),
        new => {
            // The sign-in first, where every version reads it: a crash in between leaves it locked, never lost.
            if let Some(signed_in) = signed_in {
                items.set(token, &signed_in)?;
            }
            match new {
                Some(new) => keep_locked(items, token, lock, &Locked { lock: new, token: None }),
                None => items.delete(lock),
            }
        }
    }
}

/// Changes the sign-ins whose server is still to be told, in an item of their own (`item`: Windows, and a Mac that still
/// has the separate items). Written only when changed; the oldest go when the item does not hold them all (Credential
/// Manager takes 2,560 bytes).
pub(crate) fn change_endings(items: &dyn Items, item: Item, change: &mut dyn FnMut(&mut Vec<Ending>)) -> Result<Vec<Ending>, String> {
    static ONE_AT_A_TIME: Mutex<()> = Mutex::new(());
    let _guard = ONE_AT_A_TIME.lock().unwrap_or_else(|p| p.into_inner());
    let before: Vec<Ending> = items.get(item)?.and_then(|text| serde_json::from_str(&text).ok()).unwrap_or_default();
    let mut endings = before.clone();
    change(&mut endings);
    if endings == before {
        return Ok(endings);
    }
    loop {
        if endings.is_empty() {
            return items.delete(item).map(|()| endings);
        }
        match serde_json::to_string(&endings).map_err(|e| e.to_string()).and_then(|text| items.set(item, &text)) {
            Ok(()) => return Ok(endings),
            Err(_) if endings.len() > 1 => drop(endings.remove(0)),
            Err(e) => return Err(e),
        }
    }
}

/// Notes `ending` in an item of its own, before the token goes: a crash between the two loses neither. One that can't be
/// noted never stops the sign-out.
pub(crate) fn keep_ending(items: &dyn Items, item: Item, ending: Option<Ending>) {
    let Some(ending) = ending else { return };
    if let Err(e) = change_endings(items, item, &mut |endings| sign_outs::add(endings, ending.clone())) {
        eprintln!("[echoledger] keychain: the server is not told of this sign-out: {e}");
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

    fn sign_out(&self, ending: Option<Ending>) -> Result<(), String> {
        self.0.sign_out(ending)
    }

    fn sign_outs(&self, change: &mut dyn FnMut(&mut Vec<Ending>)) -> Result<Vec<Ending>, String> {
        self.0.sign_outs(change)
    }

    fn app_lock(&self) -> Result<Option<AppLock>, String> {
        self.0.app_lock()
    }

    fn set_app_lock(&self, lock: Option<AppLock>) -> Result<(), String> {
        self.0.set_app_lock(lock)
    }
}

/// The screens key's source, over the shared secrets.
pub struct SecretKeys(pub Arc<Secrets>);

impl KeySource for SecretKeys {
    fn load_or_create(&self) -> Result<[u8; 32], String> {
        self.0.screens_key()
    }
}

/// The app's token store and screens key source, in the items of its `identifier` (`Names::of`): one keychain item on a
/// Mac, the two items elsewhere. Reads nothing.
pub fn system(identifier: &str) -> (Box<dyn TokenStore>, Box<dyn KeySource>) {
    let names = Names::of(identifier);
    #[cfg(target_os = "macos")]
    {
        let secrets = Arc::new(Secrets::new(Arc::new(SystemItems), true, names));
        (Box::new(SecretToken(secrets.clone())), Box::new(SecretKeys(secrets)))
    }
    #[cfg(not(target_os = "macos"))]
    {
        (Box::new(keychain::KeyringStore { service: names.token.service }), Box::new(store::KeychainKeys { service: names.screens_key.service }))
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
        /// Reads that fail once the item is there (a read-back), while a read of a missing item answers.
        broken_read_backs: Mutex<HashSet<Item>>,
        /// Items whose value something else wrote, in no text.
        no_text: Mutex<HashSet<Item>>,
        /// The most characters an item holds.
        most: Mutex<Option<usize>>,
        writes: Mutex<usize>,
        /// Each write waits this long before it lands, so writes at once overlap.
        slow_writes: Mutex<Option<std::time::Duration>>,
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
        fn break_read_backs(&self, item: Item) {
            self.broken_read_backs.lock().unwrap().insert(item);
        }
        fn mend(&self) {
            self.broken_read_backs.lock().unwrap().clear();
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
            if self.no_text.lock().unwrap().contains(&item) {
                return Err(NOT_TEXT.into());
            }
            let value = self.value(item);
            if value.is_some() && self.broken_read_backs.lock().unwrap().contains(&item) {
                return Err("the keychain is busy".into());
            }
            Ok(value)
        }
        fn set(&self, item: Item, value: &str) -> Result<(), String> {
            if self.broken_writes.lock().unwrap().contains(&item) {
                return Err("the keychain is locked".into());
            }
            if self.most.lock().unwrap().is_some_and(|most| value.len() > most) {
                return Err("the item is too small".into());
            }
            *self.writes.lock().unwrap() += 1;
            let slow = *self.slow_writes.lock().unwrap();
            if let Some(wait) = slow {
                std::thread::sleep(wait);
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
            self.no_text.lock().unwrap().remove(&item);
            Ok(())
        }
    }

    /// One run of the app on a Mac over this keychain.
    fn mac(fake: &Arc<Fake>) -> (SecretToken, SecretKeys) {
        let secrets = Arc::new(Secrets::new(fake.clone(), true, Names::INSTALLED));
        (SecretToken(secrets.clone()), SecretKeys(secrets))
    }

    fn windows(fake: &Arc<Fake>) -> (SecretToken, SecretKeys) {
        let secrets = Arc::new(Secrets::new(fake.clone(), false, Names::INSTALLED));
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
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&key)), ..Content::default() });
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
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&KEY)), ..Content::default() });
        assert!(!fake.has(TOKEN), "the old token item is gone");
        assert_eq!(fake.value(SCREENS_KEY), Some(store::encode_key(&KEY)), "the old key item stays, for an older version put back");
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert_eq!(fake.reads_of(TOKEN), 1, "read once, by the move");
        assert_eq!(fake.reads_of(SCREENS_KEY), 1, "the old key item is not read again");
    }

    #[test]
    fn a_move_with_only_the_token_keeps_it_and_makes_the_key_in_the_one_item() {
        let fake = Fake::with(&[(TOKEN, "tok-1")]);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        let key = keys.load_or_create().unwrap();
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&key)), ..Content::default() });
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
        assert!(fake.has(ONE) && !fake.has(TOKEN));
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
        let secrets = Arc::new(Secrets::new(Arc::new(Garbled(fake.clone())), true, Names::INSTALLED));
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
        assert_eq!(fake.one(), Content { device_token: None, screens_key: Some(store::encode_key(&KEY)), ..Content::default() });
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(None));
        assert_eq!(keys.load_or_create(), Ok(KEY), "screens sealed before the sign-out stay readable");
        token.save("tok-3").unwrap();
        assert_eq!(fake.one(), Content { device_token: Some("tok-3".into()), screens_key: Some(store::encode_key(&KEY)), ..Content::default() });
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
        assert_eq!(token.load(), Ok(None), "settled, so both writes below start from the same empty item");
        // Each write takes a while: without the store's lock the later one would land over the first, from a copy
        // that has only its own secret.
        *fake.slow_writes.lock().unwrap() = Some(std::time::Duration::from_millis(60));
        let start = Arc::new(std::sync::Barrier::new(2));
        let both = start.clone();
        let saver = std::thread::spawn(move || {
            both.wait();
            token.save("tok-1")
        });
        start.wait();
        let key = keys.load_or_create().unwrap();
        saver.join().unwrap().unwrap();
        assert_eq!(fake.one(), Content { device_token: Some("tok-1".into()), screens_key: Some(store::encode_key(&key)), ..Content::default() });
    }

    #[test]
    fn the_two_items_mode_uses_the_separate_items() {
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
    fn windows_keeps_the_stores_it_had() {
        let source = include_str!("secrets.rs");
        let system = &source[source.find("pub fn system(identifier: &str)").unwrap()..];
        let system = &system[..system.find("\n}\n").unwrap()];
        assert!(system.contains("let names = Names::of(identifier);"), "{system}");
        let other = &system[system.find("#[cfg(not(target_os = \"macos\"))]").expect("a branch for Windows")..];
        assert!(
            other.contains("(Box::new(keychain::KeyringStore { service: names.token.service }), Box::new(store::KeychainKeys { service: names.screens_key.service }))"),
            "{other}"
        );
        assert!(!other.contains("Secrets::new"), "{other}");
        let mac = &system[system.find("#[cfg(target_os = \"macos\")]").expect("a branch for a Mac")..];
        assert!(mac.contains("Secrets::new(Arc::new(SystemItems), true, names)"), "{mac}");
    }

    #[test]
    fn the_installed_app_keeps_the_keychain_items_it_always_had() {
        let installed = Names::of("com.echoledger.desktop");
        assert_eq!(installed, Names::INSTALLED);
        assert_eq!(installed.one, Item { service: "com.echoledger.desktop", user: "app-secrets" });
        assert_eq!(installed.token, Item { service: "com.echoledger.desktop", user: "device-token" });
        assert_eq!(installed.screens_key, Item { service: "com.echoledger.desktop.screens", user: "screens-key" });
        // The identifier the app is built with is the installed app's.
        let conf: serde_json::Value = serde_json::from_str(include_str!("../../tauri.conf.json")).unwrap();
        assert_eq!(Names::of(conf["identifier"].as_str().unwrap()), Names::INSTALLED);
    }

    #[test]
    fn a_build_with_another_identifier_has_items_of_its_own() {
        let installed = [ONE, TOKEN, SCREENS_KEY, SIGN_OUTS, APP_LOCK];
        for identifier in ["com.echoledger.desktop.dev", "com.echoledger.desktop-dev", "com.example.renamed", "com.echoledger.desktop.screens"] {
            let names = Names::of(identifier);
            for item in [names.one, names.token, names.screens_key, names.sign_outs, names.app_lock] {
                assert!(!installed.contains(&item), "{identifier}: {item:?} is the installed app's");
            }
            assert_eq!((names.one.service, names.token.service), (identifier, identifier));
            assert_eq!(names.screens_key.service, format!("{identifier}.screens"));
        }

        // Signed in on the installed app; a development build on the same Mac (or Windows PC) neither reads nor
        // changes its items.
        for one_item in [true, false] {
            let fake = Fake::with(&[(ONE, r#"{"device_token":"tok-owner"}"#), (TOKEN, "tok-owner-old"), (SCREENS_KEY, &store::encode_key(&KEY))]);
            let dev = Arc::new(Secrets::new(fake.clone(), one_item, Names::of("com.echoledger.desktop.dev")));
            let (token, keys) = (SecretToken(dev.clone()), SecretKeys(dev));
            assert_eq!(token.load().unwrap(), None, "the installed app's token is not this build's");
            let key = keys.load_or_create().unwrap();
            assert_ne!(key, KEY, "the installed app's screens key is not this build's");
            token.save("tok-dev").unwrap();
            token.forget().unwrap();
            assert_eq!(fake.reads_of(ONE) + fake.reads_of(TOKEN) + fake.reads_of(SCREENS_KEY), 0, "nothing of the installed app's was read");
            assert_eq!(fake.value(ONE).as_deref(), Some(r#"{"device_token":"tok-owner"}"#));
            assert_eq!(fake.value(TOKEN).as_deref(), Some("tok-owner-old"));
            assert_eq!(fake.value(SCREENS_KEY), Some(store::encode_key(&KEY)));
        }
    }

    /// A move that wrote the one item but could neither confirm it nor take it back.
    fn leftover(fake: &Arc<Fake>) {
        fake.break_read_backs(ONE);
        fake.break_deletes(ONE);
    }

    #[test]
    fn a_leftover_one_item_is_taken_back_before_a_write_or_the_write_is_refused() {
        let fake = old_items();
        leftover(&fake);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())), "the two items, as before");
        assert!(fake.has(ONE), "written, not confirmed, not taken back");
        assert_eq!(keys.load_or_create(), Ok(KEY), "a read writes nothing");
        assert!(token.save("tok-2").is_err(), "refused: the next run would read the leftover instead");
        assert!(token.forget().is_err(), "refused: the next run would sign in again from the leftover");
        assert_eq!(fake.value(TOKEN).as_deref(), Some("tok-1"));
        // The keychain answers again later in the run: the leftover goes first, then the writes land.
        fake.mend();
        token.save("tok-2").unwrap();
        assert!(!fake.has(ONE));
        assert_eq!(fake.value(TOKEN).as_deref(), Some("tok-2"));
        token.forget().unwrap();
        // The next run moves what this run wrote, never the leftover.
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(None), "the sign-out holds");
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert_eq!(fake.one(), Content { device_token: None, screens_key: Some(store::encode_key(&KEY)), ..Content::default() });
    }

    #[test]
    fn a_refused_write_says_so_in_plain_words() {
        let fake = old_items();
        leftover(&fake);
        let (token, _) = mac(&fake);
        let said = token.save("tok-2").unwrap_err();
        assert_eq!(said, BUSY);
        let shown = crate::error::AppError::Keychain(said).to_string();
        assert_eq!(shown, "This computer's secure storage did not answer, so the sign-in could not be kept: try again in a moment.");
        assert!(!shown.contains("shared") && !shown.contains("move") && !shown.contains("item"), "{shown}");
    }

    #[test]
    fn a_leftover_one_item_a_run_only_read_holds_what_the_two_items_held() {
        let fake = old_items();
        leftover(&fake);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        assert!(fake.has(ONE), "left behind, and nothing written in this run");
        // The keychain answers again, with no write in between.
        fake.broken_read_backs.lock().unwrap().clear();
        fake.broken_deletes.lock().unwrap().clear();
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        token.save("tok-2").unwrap();
        token.forget().unwrap();
        token.save("tok-3").unwrap();
        assert_eq!(fake.one(), Content { device_token: Some("tok-3".into()), screens_key: Some(store::encode_key(&KEY)), ..Content::default() });
        assert!(!fake.has(TOKEN), "the sign-out took the old token item too");
        assert_eq!(mac(&fake).0.load(), Ok(Some("tok-3".into())));
    }

    #[test]
    fn a_leftover_one_item_never_replaces_a_key_made_after_it() {
        // Only the token before: the key is made this run, after the move left its one item behind.
        let fake = Fake::with(&[(TOKEN, "tok-1")]);
        leftover(&fake);
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert!(keys.load_or_create().is_err(), "no key a next run would not find");
        assert!(!fake.has(SCREENS_KEY));
        fake.mend();
        let key = keys.load_or_create().unwrap();
        token.save("tok-2").unwrap();
        assert!(!fake.has(ONE));
        assert_eq!(fake.value(SCREENS_KEY), Some(store::encode_key(&key)));
        let (token, keys) = mac(&fake);
        assert_eq!(keys.load_or_create(), Ok(key), "the screens sealed this run stay readable");
        assert_eq!(token.load(), Ok(Some("tok-2".into())));
    }

    #[test]
    fn a_leftover_one_item_from_a_read_back_that_came_back_wrong_is_handled_alike() {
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
        fake.break_deletes(ONE);
        let secrets = Secrets::new(Arc::new(Garbled(fake.clone())), true, Names::INSTALLED);
        assert_eq!(secrets.token(), Ok(Some("tok-1".into())));
        assert!(secrets.save_token("tok-2").is_err());
        fake.mend();
        secrets.save_token("tok-2").unwrap();
        assert!(!fake.has(ONE));
        let (token, _) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-2".into())));
    }

    #[test]
    fn what_is_kept_never_shows_in_a_log() {
        let content = Content { device_token: Some("tok-secret".into()), screens_key: Some(store::encode_key(&KEY)), ..Content::default() };
        let locked = format!("{:?}", Content { app_lock: Some(lock("hash-secret")), ..content.clone() });
        assert!(!locked.contains("hash-secret") && !locked.contains("tok-secret"), "{locked}");
        let shown = format!("{content:?}");
        assert!(!shown.contains("tok-secret") && !shown.contains(&store::encode_key(&KEY)), "{shown}");
        assert_eq!(shown, r#"Content { device_token: "<kept>", screens_key: "<kept>", sign_outs: 0, app_lock: None, locked_token: "<none>" }"#);
    }

    #[test]
    fn the_app_uses_these_stores_and_the_smoke_test_none() {
        let lib = include_str!("../lib.rs");
        let load = &lib[lib.find("    fn load(data_dir: PathBuf, keychain: Option<&str>) -> Self {").unwrap()..];
        assert!(load.contains("net::secrets::system(identifier)"), "{}", &load[..600]);
        // The identifier the app runs with, from its own config: never a name written here.
        assert!(lib.contains("app.manage(AppState::load(data_dir, (!smoke_test).then_some(app.config().identifier.as_str())));"));
        assert!(load.contains("smoke::NoKeys") && load.contains("MemoryStore::default()"));
        let screens = include_str!("../screens/mod.rs");
        assert!(!screens.contains("KeychainKeys"));
    }

    fn ending(key: &str, at: i64) -> Ending {
        Ending { server: "https://ledger.example.test".into(), pins: vec!["sha256/AAAA".into()], key: key.into(), at }
    }

    fn all(token: &SecretToken) -> Vec<Ending> {
        token.sign_outs(&mut |_| ()).unwrap()
    }

    #[test]
    fn a_sign_out_forgets_the_token_and_keeps_it_for_its_server_in_one_write() {
        let fake = old_items();
        let (token, keys) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        *fake.writes.lock().unwrap() = 0;
        token.sign_out(Some(ending("tok-1", 5))).unwrap();
        assert_eq!(*fake.writes.lock().unwrap(), 1, "each write of an item may ask for the Mac password");
        assert_eq!(fake.one(), Content { device_token: None, screens_key: Some(store::encode_key(&KEY)), sign_outs: vec![ending("tok-1", 5)], ..Content::default() });
        // The next run is signed out, and still knows what its server is to be told.
        let (token, _) = mac(&fake);
        assert_eq!((token.load(), all(&token)), (Ok(None), vec![ending("tok-1", 5)]));
        // A new sign-in, and a key made for the screens, leave it there.
        token.save("tok-2").unwrap();
        assert_eq!(all(&token), [ending("tok-1", 5)]);
        assert_eq!(keys.load_or_create(), Ok(KEY));
        // Told: it goes, and nothing else does.
        assert_eq!(token.sign_outs(&mut |waiting| waiting.clear()), Ok(Vec::new()));
        assert_eq!(fake.one(), Content { device_token: Some("tok-2".into()), screens_key: Some(store::encode_key(&KEY)), ..Content::default() });
        *fake.writes.lock().unwrap() = 0;
        assert_eq!(all(&token), []);
        assert_eq!(*fake.writes.lock().unwrap(), 0, "a look writes nothing");
    }

    #[test]
    fn a_sign_out_the_keychain_refuses_changes_nothing() {
        let fake = old_items();
        let (token, _) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        fake.break_writes(ONE);
        assert!(token.sign_out(Some(ending("tok-1", 5))).is_err());
        assert_eq!((token.load(), all(&token)), (Ok(Some("tok-1".into())), vec![]));
        assert_eq!(fake.one().device_token.as_deref(), Some("tok-1"));
    }

    #[test]
    fn two_items_keep_it_in_one_of_its_own_and_the_sign_out_never_fails_for_it() {
        let fake = old_items();
        let (token, keys) = windows(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        token.sign_out(Some(ending("tok-1", 5))).unwrap();
        assert!(!fake.has(TOKEN) && !fake.has(ONE) && fake.has(SIGN_OUTS));
        assert_eq!(keys.load_or_create(), Ok(KEY));
        let (token, _) = windows(&fake);
        assert_eq!((token.load(), all(&token)), (Ok(None), vec![ending("tok-1", 5)]));
        token.sign_outs(&mut |waiting| waiting.clear()).unwrap();
        assert!(!fake.has(SIGN_OUTS), "nothing waits: no item is left");
        // What can't be noted never keeps a person signed in.
        token.save("tok-2").unwrap();
        fake.break_writes(SIGN_OUTS);
        token.sign_out(Some(ending("tok-2", 6))).unwrap();
        assert_eq!((token.load(), all(&token)), (Ok(None), vec![]));
        // A note nobody can read is as good as none.
        fake.mend();
        fake.set(SIGN_OUTS, "garbage").unwrap();
        token.sign_out(Some(ending("tok-3", 7))).unwrap();
        assert_eq!(all(&token), [ending("tok-3", 7)]);
    }

    #[test]
    fn the_oldest_go_when_the_item_does_not_hold_them_all() {
        let fake = Arc::new(Fake::default());
        *fake.most.lock().unwrap() = Some(serde_json::to_string(&[ending("tok-3", 3), ending("tok-4", 4)]).unwrap().len());
        let (token, _) = windows(&fake);
        assert_eq!(token.load(), Ok(None));
        for n in 1..5 {
            token.sign_out(Some(ending(&format!("tok-{n}"), n))).unwrap();
        }
        assert_eq!(all(&token), [ending("tok-3", 3), ending("tok-4", 4)]);
    }

    #[test]
    fn the_sign_outs_never_open_the_keychain_first() {
        let fake = Fake::with(&[(ONE, r#"{"sign_outs":[{"server":"https://ledger.example.test","key":"tok-1","at":5}]}"#)]);
        let (token, _) = mac(&fake);
        assert_eq!(all(&token), []);
        assert!(fake.reads.lock().unwrap().is_empty(), "that may ask the person for a password");
        assert_eq!(token.load(), Ok(None));
        assert_eq!(all(&token).iter().map(|e| e.key.as_str()).collect::<Vec<_>>(), ["tok-1"]);
        assert_eq!(fake.reads_of(ONE), 1);
    }

    #[test]
    fn sign_outs_told_and_noted_at_once_all_count() {
        // The list on Windows is read, changed and written: a sign-out noted in between would be written over.
        let fake = Arc::new(Fake::default());
        keep_ending(fake.as_ref(), SIGN_OUTS, Some(ending("tok-1", 1)));
        let (has_read, read) = std::sync::mpsc::channel();
        let other = fake.clone();
        let told = std::thread::spawn(move || {
            change_endings(other.as_ref(), SIGN_OUTS, &mut |waiting| {
                has_read.send(()).unwrap();
                std::thread::sleep(std::time::Duration::from_millis(80));
                waiting.retain(|e| e.key != "tok-1");
            })
        });
        read.recv().unwrap();
        keep_ending(fake.as_ref(), SIGN_OUTS, Some(ending("tok-2", 2)));
        told.join().unwrap().unwrap();
        assert_eq!(change_endings(fake.as_ref(), SIGN_OUTS, &mut |_| ()), Ok(vec![ending("tok-2", 2)]));
    }

    fn lock(hash: &str) -> AppLock {
        AppLock { pin_hash: hash.into(), on: true }
    }

    #[test]
    fn the_app_lock_stands_beside_the_token_and_outlives_a_sign_in() {
        for one_item in [true, false] {
            let fake = old_items();
            let open = || if one_item { mac(&fake) } else { windows(&fake) };
            let (token, keys) = open();
            assert_eq!(token.load(), Ok(Some("tok-1".into())));
            assert_eq!(token.app_lock(), Ok(None));
            token.set_app_lock(Some(lock("hash-1"))).unwrap();
            // The next run finds both, and a sign-out, a new sign-in or a screens key made meanwhile leave the lock.
            let (token, _) = open();
            assert_eq!((token.load(), token.app_lock()), (Ok(Some("tok-1".into())), Ok(Some(lock("hash-1")))), "{one_item}");
            token.sign_out(Some(ending("tok-1", 5))).unwrap();
            let (token, _) = open();
            assert_eq!((token.load(), token.app_lock()), (Ok(None), Ok(Some(lock("hash-1")))), "{one_item}");
            token.save("tok-2").unwrap();
            assert_eq!(keys.load_or_create(), Ok(KEY));
            token.set_app_lock(Some(lock("hash-2"))).unwrap();
            let (token, _) = open();
            assert_eq!((token.load(), token.app_lock()), (Ok(Some("tok-2".into())), Ok(Some(lock("hash-2")))), "{one_item}");
            token.set_app_lock(None).unwrap();
            let (token, _) = open();
            assert_eq!((token.load(), token.app_lock()), (Ok(Some("tok-2".into())), Ok(None)), "{one_item}");
        }
    }

    #[test]
    fn whoever_takes_the_lock_away_is_signed_out_with_it() {
        let fake = old_items();
        let (token, _) = mac(&fake);
        token.load().unwrap();
        token.set_app_lock(Some(lock("hash-1"))).unwrap();
        fake.delete(ONE).unwrap();
        let (token, _) = mac(&fake);
        assert_eq!((token.load(), token.app_lock()), (Ok(None), Ok(None)), "a Mac");

        // Windows: what a person can do in Credential Manager, where a value is never shown.
        let own = r#"{"lock":{"pin_hash":"a PIN of their own","on":true}}"#;
        let off = r#"{"lock":{"pin_hash":"hash-1","on":false}}"#;
        for changed in [None, Some(own), Some(off), Some("garbage"), Some(""), Some("no text")] {
            for signed_in_after_the_lock in [false, true] {
                let fake = old_items();
                let (token, _) = windows(&fake);
                token.set_app_lock(Some(lock("hash-1"))).unwrap();
                if signed_in_after_the_lock {
                    token.sign_out(None).unwrap();
                    token.save("tok-1").unwrap();
                }
                match changed {
                    None => fake.delete(APP_LOCK).unwrap(),
                    Some("no text") => drop(fake.no_text.lock().unwrap().insert(APP_LOCK)),
                    Some(text) => fake.set(APP_LOCK, text).unwrap(),
                }
                assert_eq!(windows(&fake).0.load(), Ok(None), "{changed:?}");
            }
        }
    }

    #[test]
    fn while_the_lock_is_on_an_older_version_finds_no_sign_in() {
        // What 2.3.4 and 2.4.0 read: on a Mac the field `device_token` of the one item, on Windows the token's own item.
        let older = |fake: &Fake, one_item: bool| {
            if one_item { serde_json::from_str::<serde_json::Value>(&fake.value(ONE).unwrap()).unwrap()["device_token"].as_str().map(str::to_string) } else { fake.value(TOKEN) }
        };
        for one_item in [true, false] {
            let fake = old_items();
            let open = || if one_item { mac(&fake).0 } else { windows(&fake).0 };
            let token = open();
            assert_eq!(token.load(), Ok(Some("tok-1".into())));
            assert_eq!(older(&fake, one_item).as_deref(), Some("tok-1"), "without a lock every version reads it");
            token.set_app_lock(Some(lock("hash-1"))).unwrap();
            assert_eq!(older(&fake, one_item), None, "{one_item}: locked");
            token.save("tok-2").unwrap();
            assert_eq!(older(&fake, one_item), None, "{one_item}: signed in again behind the lock");
            assert_eq!(open().load(), Ok(Some("tok-2".into())));
            token.set_app_lock(Some(AppLock { on: false, ..lock("hash-1") })).unwrap();
            assert_eq!(older(&fake, one_item).as_deref(), Some("tok-2"), "{one_item}: off again");
            let token = open();
            assert_eq!((token.load(), token.app_lock()), (Ok(Some("tok-2".into())), Ok(Some(AppLock { on: false, ..lock("hash-1") }))));
            token.forget().unwrap();
            assert_eq!((older(&fake, one_item), open().load()), (None, Ok(None)), "{one_item}");
        }
    }

    #[test]
    fn a_sign_in_beside_the_locked_one_is_nobody_s() {
        // Windows: 2.3.0, 2.3.4 or 2.4.0 signed somebody in while the lock was on (or a person wrote it in Credential Manager).
        let fake = old_items();
        windows(&fake).0.set_app_lock(Some(lock("hash-1"))).unwrap();
        fake.set(TOKEN, "tok-of-somebody-else").unwrap();
        for _ in 0..2 {
            let (token, _) = windows(&fake);
            assert_eq!((token.load(), token.app_lock()), (Ok(None), Ok(Some(lock("hash-1")))));
        }
        // Nor is it there once the lock goes, as it does where nobody is signed in (`AppState::settle_app_lock`).
        let (token, _) = windows(&fake);
        token.sign_out(None).unwrap();
        token.set_app_lock(None).unwrap();
        let (token, _) = windows(&fake);
        assert_eq!((token.load(), token.app_lock()), (Ok(None), Ok(None)));
        // It could not be deleted: nothing else goes either, and it is still nobody's.
        let fake = old_items();
        windows(&fake).0.set_app_lock(Some(lock("hash-1"))).unwrap();
        fake.set(TOKEN, "tok-of-somebody-else").unwrap();
        fake.break_deletes(TOKEN);
        assert!(windows(&fake).0.sign_out(None).is_err());
        assert_eq!(windows(&fake).0.load(), Ok(None));
    }

    #[test]
    fn a_token_that_could_not_be_deleted_never_comes_back_over_a_newer_one() {
        let fake = old_items();
        let (token, _) = windows(&fake);
        fake.break_deletes(TOKEN);
        token.set_app_lock(Some(lock("hash-1"))).unwrap();
        assert!(fake.has(TOKEN), "left behind");
        // Another sign-in over this one is refused as long as that is so, and the one before stays.
        assert!(token.save("tok-2").is_err());
        assert_eq!(windows(&fake).0.load(), Ok(Some("tok-1".into())));
        fake.mend();
        token.save("tok-2").unwrap();
        assert!(!fake.has(TOKEN));
        assert_eq!(windows(&fake).0.load(), Ok(Some("tok-2".into())));
    }

    #[test]
    fn a_mac_with_the_lock_on_has_no_old_token_item_left() {
        let fake = old_items();
        fake.break_deletes(TOKEN);
        let (token, _) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())));
        assert!(fake.has(ONE) && fake.has(TOKEN), "moved, and the old item stayed");
        assert!(token.set_app_lock(Some(lock("hash-1"))).is_err());
        assert_eq!(token.app_lock(), Ok(None));
        fake.mend();
        token.set_app_lock(Some(lock("hash-1"))).unwrap();
        // Whoever deletes the one item now finds nobody signed in.
        fake.delete(ONE).unwrap();
        let (token, _) = mac(&fake);
        assert_eq!((token.load(), token.app_lock()), (Ok(None), Ok(None)));
    }

    #[test]
    fn a_step_that_a_crash_cut_short_leaves_it_locked_and_signed_in() {
        // On: behind the lock first, the other item goes after. It could not go: the next start moves it.
        let fake = old_items();
        let (token, _) = windows(&fake);
        fake.break_deletes(TOKEN);
        token.set_app_lock(Some(lock("hash-1"))).unwrap();
        fake.mend();
        assert!(fake.has(TOKEN) && fake.has(APP_LOCK));
        let (token, _) = windows(&fake);
        assert_eq!((token.load(), token.app_lock()), (Ok(Some("tok-1".into())), Ok(Some(lock("hash-1")))));
        assert!(!fake.has(TOKEN));
        // Off: the sign-in first. The lock's item could not be written: still locked, still signed in.
        fake.break_writes(APP_LOCK);
        assert!(token.set_app_lock(Some(AppLock { on: false, ..lock("hash-1") })).is_err());
        assert!(fake.has(TOKEN));
        fake.mend();
        let (token, _) = windows(&fake);
        assert_eq!((token.load(), token.app_lock()), (Ok(Some("tok-1".into())), Ok(Some(lock("hash-1")))));
        // A lock the key store does not take changes nothing.
        let fake = old_items();
        let (token, _) = windows(&fake);
        fake.break_writes(APP_LOCK);
        assert!(token.set_app_lock(Some(lock("hash-1"))).is_err());
        assert_eq!((token.load(), token.app_lock()), (Ok(Some("tok-1".into())), Ok(None)));
    }

    #[test]
    fn a_mac_with_two_items_has_a_lock_only_once_they_are_one() {
        let fake = old_items();
        fake.break_writes(ONE);
        let (token, _) = mac(&fake);
        assert_eq!(token.load(), Ok(Some("tok-1".into())), "the move failed: the two items stay");
        assert!(token.set_app_lock(Some(lock("hash-1"))).is_err(), "a lock that somebody could delete alone is none");
        assert_eq!(token.app_lock(), Ok(None));
        assert!(fake.has(TOKEN) && !fake.has(APP_LOCK));
        // A sign-out was noted meanwhile, in an item of its own: it moves along.
        keep_ending(fake.as_ref(), SIGN_OUTS, Some(ending("tok-0", 5)));
        fake.mend();
        token.set_app_lock(Some(lock("hash-1"))).unwrap();
        assert!(fake.has(ONE) && !fake.has(TOKEN) && !fake.has(SIGN_OUTS));
        assert_eq!(all(&token), [ending("tok-0", 5)]);
        let (token, keys) = mac(&fake);
        assert_eq!((token.load(), token.app_lock(), keys.load_or_create()), (Ok(Some("tok-1".into())), Ok(Some(lock("hash-1"))), Ok(KEY)));
        // An item that EchoLedger did not write is never written over for it.
        let fake = Fake::with(&[(ONE, "garbage"), (TOKEN, "tok-1")]);
        let (token, _) = mac(&fake);
        token.load().unwrap();
        assert!(token.set_app_lock(Some(lock("hash-1"))).is_err());
        assert_eq!(fake.value(ONE).as_deref(), Some("garbage"));
    }

    #[test]
    fn the_app_lock_never_opens_the_keychain_first() {
        let fake = old_items();
        let (token, _) = mac(&fake);
        assert!(token.app_lock().is_err());
        assert!(fake.reads.lock().unwrap().is_empty());
    }

    #[test]
    fn windows_notes_a_sign_out_the_same_way() {
        let source = include_str!("keychain.rs");
        let windows = &source[source.find("impl TokenStore for KeyringStore {").unwrap()..];
        let windows = &windows[..windows.find("\n}\n").unwrap()];
        assert!(windows.contains("        secrets::keep_ending(&SystemItems, self.item(SIGN_OUTS), ending);\n        self.forget()\n"), "{windows}");
        assert!(windows.contains("        secrets::change_endings(&SystemItems, self.item(SIGN_OUTS), change)\n"), "{windows}");
        // And reads the token and the lock through the same steps as the two items above.
        for step in ["read_token", "write_token", "forget_token", "write_lock"] {
            assert!(windows.contains(&format!("secrets::{step}(&SystemItems, self.item(USER), self.item(APP_LOCK)")), "{step}: {windows}");
        }
        assert!(windows.contains("secrets::read_lock(&SystemItems, self.item(APP_LOCK))"), "{windows}");
    }
}
