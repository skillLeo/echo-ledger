//! Choices that follow the account (contract 2.0.0-x, CC5; behind the `call_rules` flag): the card's first-time hint,
//! its streak and its one "Always do this?", and Hide EchoLedger's live words, kept for the account so a hint seen or
//! an offer turned down on the phone is not shown again here. While the flag is on this computer's own values
//! (`Settings.card_hint_seen`, `card_streak`, `always_offered`, `hide_from_sharing`) follow the account and every change
//! here is sent, one key a request (`PATCH /api/call-rules/preferences`). Offline, the last value of each key waits
//! (`call_prefs.json`) and goes when the server answers again; the last write wins there. `block_screenshots` is never
//! shown or written here (decision 25).
//!
//! Also here: the per-contact or per-app offer, "Always transcribe calls with Ahmed?" [Yes], made once after the second
//! same choice on the card for that contact or app (counted on this computer only, `rule_offers.json`); turned down
//! or ignored, it is never offered again on any device (`POST /api/call-rules/declined`, queued like a key).

use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant};

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tauri::{AppHandle, Manager};

use crate::after_call::{CallChoice, CallDone, CardStreak};
use crate::call_rules::{self, ALWAYS_AUDIO, ALWAYS_TRANSCRIBE, name_key};
use crate::error::{AppError, AppResult};
use crate::net::models::CallRules;
use crate::settings::{Settings, ShareHiding};

pub const HINT_SEEN: &str = "hint_seen";
pub const ALWAYS_OFFERED: &str = "always_offered";
pub const STREAK: &str = "streak";
pub const HIDE_LIVE_WORDS: &str = "hide_live_words";
/// V23-11: "Private during calls" was turned on once for this account (`privacy::share::migrate_private_calls`): no
/// other device of it does it again.
pub const PRIVATE_CALLS_MIGRATED: &str = "private_calls_migrated";
/// Settings that stay on this computer and are never part of the account's preferences (the R2 lesson): screen help's
/// switch and what it looks at.
pub const DEVICE_ONLY: [&str; 2] = ["assistScreenHelp", "screenHelpTarget"];

/// The most contacts and apps whose choices are counted for the offer (the oldest goes first).
pub const OFFER_COUNTS: usize = 100;
/// The same choice this many times for a contact or app makes the offer.
pub const OFFER_AFTER: u8 = 2;
/// Sources no rule can be made for (the server refuses them): no app offer.
pub const NO_APP_OFFER: [&str; 3] = ["", "other", "voice_note"];

pub fn path(data_dir: &Path) -> PathBuf {
    data_dir.join("call_prefs.json")
}

pub fn offers_path(data_dir: &Path) -> PathBuf {
    data_dir.join("rule_offers.json")
}

/// What waits to be sent, for the sign-in it was made in: the last value of each key, and the offers turned down.
/// Another sign-in (signed out, another account) never sends it: it reads as empty, and the account's own values are on
/// the server anyway.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct Outbox {
    #[serde(default)]
    pub sign_in: Option<String>,
    #[serde(default)]
    pub keys: BTreeMap<String, Value>,
    #[serde(default)]
    pub declined: Vec<Value>,
}

impl Outbox {
    /// What waits for `sign_in`: empty when the file is another sign-in's.
    pub fn load(data_dir: &Path, sign_in: &str) -> Self {
        let read: Self = std::fs::read(path(data_dir)).ok().and_then(|b| serde_json::from_slice(&b).ok()).unwrap_or_default();
        if read.sign_in.as_deref() == Some(sign_in) { read } else { Self { sign_in: Some(sign_in.to_string()), ..Self::default() } }
    }

    pub fn save(&self, data_dir: &Path) -> AppResult<()> {
        let file = path(data_dir);
        if self.keys.is_empty() && self.declined.is_empty() {
            let _ = std::fs::remove_file(&file);
            return Ok(());
        }
        let tmp = file.with_extension("json.tmp");
        std::fs::write(&tmp, serde_json::to_vec_pretty(self)?)?;
        std::fs::rename(tmp, file)?;
        Ok(())
    }

    pub fn decline(&mut self, item: Value) {
        if !self.declined.contains(&item) {
            self.declined.push(item);
        }
    }
}

/// The streak as the contract sends it: `{"choice": "always_transcribe" | "always_audio" | "delete", "count": 1–99}`.
pub fn streak_to_wire(streak: Option<CardStreak>) -> Value {
    match streak {
        None => Value::Null,
        Some(s) => {
            let choice = match s.choice {
                CallChoice::Transcribe => ALWAYS_TRANSCRIBE,
                CallChoice::Audio => ALWAYS_AUDIO,
                CallChoice::Delete => "delete",
            };
            json!({ "choice": choice, "count": s.count.clamp(1, 99) })
        }
    }
}

/// The contract's streak as this computer keeps it; none for null or anything else.
pub fn streak_from_wire(value: &Value) -> Option<CardStreak> {
    let choice = match value.get("choice")?.as_str()? {
        ALWAYS_TRANSCRIBE => CallChoice::Transcribe,
        ALWAYS_AUDIO => CallChoice::Audio,
        "delete" => CallChoice::Delete,
        _ => return None,
    };
    let count = value.get("count")?.as_u64()?.clamp(1, 99) as u8;
    Some(CardStreak { choice, count })
}

/// Whether `value` may be sent for `key` (pure): the four keys only (`block_screenshots` never, decision 25); the hint
/// and the one offer only ever as true; the streak as the contract has it, or null; Hide live words as true or false.
pub fn sendable(key: &str, value: &Value) -> bool {
    match key {
        HINT_SEEN | ALWAYS_OFFERED => value == &Value::Bool(true),
        STREAK => value.is_null() || streak_from_wire(value).is_some_and(|s| streak_to_wire(Some(s)) == *value),
        HIDE_LIVE_WORDS => value.is_boolean(),
        PRIVATE_CALLS_MIGRATED => value == &Value::Bool(true),
        _ => false,
    }
}

/// Hide EchoLedger's live words is this computer's "Hide from screen shares" unless it is Off.
pub fn hide_live_words_of(hiding: ShareHiding) -> bool {
    hiding != ShareHiding::Off
}

/// Hide EchoLedger's live words to send when this computer's "Hide from screen shares" changed (pure): only a change
/// between Off and on is one (which windows hide is this computer's own).
pub fn hide_live_words_changed(before: ShareHiding, after: ShareHiding) -> Option<bool> {
    let (was, now) = (hide_live_words_of(before), hide_live_words_of(after));
    (was != now).then_some(now)
}

/// The account's choices (`preferences`), each read on its own: the contract's defaults for anything missing.
#[derive(Clone, Debug, PartialEq)]
pub struct AccountPrefs {
    pub hint_seen: bool,
    pub always_offered: bool,
    pub streak: Option<CardStreak>,
    pub hide_live_words: bool,
    /// The one-time turn-on of "Private during calls" happened on a device of this account (V23-11).
    pub private_calls_migrated: bool,
}

pub fn read(value: Option<&Value>) -> Option<AccountPrefs> {
    let v = value?.as_object()?;
    let flag = |key: &str, default: bool| v.get(key).and_then(Value::as_bool).unwrap_or(default);
    Some(AccountPrefs {
        hint_seen: flag(HINT_SEEN, false),
        always_offered: flag(ALWAYS_OFFERED, false),
        streak: v.get(STREAK).and_then(streak_from_wire),
        hide_live_words: flag(HIDE_LIVE_WORDS, true),
        private_calls_migrated: flag(PRIVATE_CALLS_MIGRATED, false),
    })
}

/// What this computer's values become, and what is sent, when the account's arrive (pure). A key still waiting to be
/// sent keeps this computer's value. The hint and the one offer only ever go one way: seen here and not there, the
/// account is told (never "not seen"). The streak and Hide live words are the account's.
#[derive(Clone, Debug, PartialEq)]
pub struct Merged {
    pub hint_seen: bool,
    pub always_offered: bool,
    pub streak: Option<CardStreak>,
    pub hiding: ShareHiding,
    pub send: Vec<(&'static str, Value)>,
}

pub fn merge(local: &Settings, account: &AccountPrefs, waiting: &Outbox) -> Merged {
    let held = |key: &str| waiting.keys.contains_key(key);
    let mut send = Vec::new();
    let mut one_way = |key: &'static str, here: bool, there: bool| {
        if held(key) {
            return here;
        }
        if here && !there {
            send.push((key, Value::Bool(true)));
        }
        here || there
    };
    let hint_seen = one_way(HINT_SEEN, local.card_hint_seen, account.hint_seen);
    let always_offered = one_way(ALWAYS_OFFERED, local.always_offered, account.always_offered);
    let streak = if held(STREAK) { local.card_streak } else { account.streak };
    let hiding = if held(HIDE_LIVE_WORDS) {
        local.hide_from_sharing
    } else if !account.hide_live_words {
        ShareHiding::Off
    } else if local.hide_from_sharing == ShareHiding::Off {
        ShareHiding::All
    } else {
        local.hide_from_sharing
    };
    Merged { hint_seen, always_offered, streak, hiding, send }
}

/// This sign-in's id and API client, read together under `queue_lock`: a new sign-in holds that lock from retiring the
/// last id until its own id is noted (commands::adopt_registration), so the two always belong to the same sign-in.
pub fn signed_in(state: &crate::AppState) -> Option<(String, crate::net::api::ApiClient)> {
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    Some((state.sign_in_id()?, state.api().ok()?))
}

/// The account's answer just kept: this computer's values follow it, and what it lacks of the one-way keys is sent.
pub fn follow(app: &AppHandle, rules: &CallRules) {
    let Some(account) = read(rules.preferences.as_ref()) else { return };
    let state = app.state::<crate::AppState>();
    let waiting = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let Some(sign_in) = state.sign_in_id() else { return };
        Outbox::load(&state.data_dir, &sign_in)
    };
    let before = state.settings();
    let mut merged = merge(&before, &account, &waiting);
    let changed = before.card_hint_seen != merged.hint_seen
        || before.always_offered != merged.always_offered
        || before.card_streak != merged.streak
        || before.hide_from_sharing != merged.hiding;
    if changed {
        let hiding_changed = before.hide_from_sharing != merged.hiding;
        let result = state.update_settings(|s| {
            s.card_hint_seen = merged.hint_seen;
            s.always_offered = merged.always_offered;
            s.card_streak = merged.streak;
            s.hide_from_sharing = merged.hiding;
        });
        if let Err(e) = result {
            eprintln!("[echoledger] following the account's choices: {e}");
        } else if hiding_changed {
            crate::privacy::apply_all(app);
        }
    }
    // V23-11: with ca_privacy_v2 the one-time turn-on of "Private during calls" is decided here, where the account's
    // answer says whether a device of it already did it (then never again here either).
    if crate::privacy::privacy_v2(app) {
        let mut turned_on = false;
        let held = waiting.keys.contains_key(PRIVATE_CALLS_MIGRATED);
        let account_did = account.private_calls_migrated || held;
        if let Ok(after) = state.update_settings(|s| turned_on = crate::privacy::share::migrate_private_calls(s, Some(account_did)))
            && turned_on
        {
            merged.send.push((HIDE_LIVE_WORDS, Value::Bool(true)));
            merged.send.push((PRIVATE_CALLS_MIGRATED, Value::Bool(true)));
            crate::privacy::apply_all(app);
            let _ = tauri::Emitter::emit(app, "settings:changed", &after);
            crate::actions::emit_status(app);
        }
    }
    for (key, value) in merged.send {
        queue(app, key, value);
    }
}

/// Sends `key` with `value` for this sign-in (the flag on): kept until the server has it, the last value winning.
pub fn queue(app: &AppHandle, key: &str, value: Value) {
    if !sendable(key, &value) {
        return;
    }
    let state = app.state::<crate::AppState>();
    let queued = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        match state.sign_in_id().filter(|_| call_rules::flag_on(&state)) {
            Some(sign_in) => {
                let mut outbox = Outbox::load(&state.data_dir, &sign_in);
                outbox.keys.insert(key.to_string(), value);
                if let Err(e) = outbox.save(&state.data_dir) {
                    eprintln!("[echoledger] keeping a choice to send: {e}");
                }
                true
            }
            None => false,
        }
    };
    if queued {
        spawn_drain(app);
    }
}

/// Turns down an offer for a contact or app made for `sign_in` (the flag on): kept until the server has it. Another
/// sign-in now (signed out, or another account), nothing: never into another account's list.
pub fn queue_declined(app: &AppHandle, sign_in: &str, item: Value) {
    let state = app.state::<crate::AppState>();
    let queued = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        if state.sign_in_id().as_deref() == Some(sign_in) && call_rules::flag_on(&state) {
            let mut outbox = Outbox::load(&state.data_dir, sign_in);
            outbox.decline(item);
            if let Err(e) = outbox.save(&state.data_dir) {
                eprintln!("[echoledger] keeping a turned-down offer: {e}");
            }
            true
        } else {
            false
        }
    };
    if queued {
        spawn_drain(app);
    }
}

fn spawn_drain(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move { drain(&app).await });
}

/// Forgets what waits and what was counted (signed out, or another sign-in): never sent with another account's token.
pub fn clear(data_dir: &Path) {
    let _ = std::fs::remove_file(path(data_dir));
    let _ = std::fs::remove_file(offers_path(data_dir));
}

/// [`clear`] under `queue_lock`, with the offer waiting on a confirmation: signed out, or the flag off (an old value
/// never goes weeks later when the flag comes back).
pub fn forget(state: &crate::AppState) {
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    clear(&state.data_dir);
    state.rule_offer.lock().unwrap_or_else(|p| p.into_inner()).clear();
}

/// A sign-in about to take this computer's token (called with `queue_lock` held, which the caller keeps until the new
/// sign-in's id is noted): what the last one left goes, its waiting offer too, and so does its id.
pub fn retire_sign_in(state: &crate::AppState) {
    retire_waiting(state);
    if let Err(e) = state.update_settings(|s| s.sign_in_id = None) {
        eprintln!("[echoledger] forgetting the last sign-in's id: {e}");
    }
}

/// What the last sign-in left waiting goes, its waiting offer too (called with `queue_lock` held, once a new sign-in's
/// id replaced the last one's and before its token is in place).
pub fn retire_waiting(state: &crate::AppState) {
    clear(&state.data_dir);
    state.rule_offer.lock().unwrap_or_else(|p| p.into_inner()).clear();
}

/// What one request's answer does to what waits (pure): done or refused for good, it goes; the flag off, everything
/// goes; anything else (offline, busy, the server down) stops the run and it waits.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Sent {
    Done,
    Drop,
    FlagOff,
    Wait,
}

pub fn sent_of<T>(answer: &AppResult<T>) -> Sent {
    match answer {
        Ok(_) => Sent::Done,
        Err(e) if call_rules::flag_is_off(e) => Sent::FlagOff,
        Err(AppError::Server { status: 422, .. }) => Sent::Drop,
        Err(_) => Sent::Wait,
    }
}

/// How long a 429 holds the next run back: the server's Retry-After, else a minute.
pub fn back_off<T>(answer: &AppResult<T>) -> Option<Duration> {
    match answer {
        Err(AppError::Server { status: 429, retry_after_secs, .. }) => Some(Duration::from_secs(retry_after_secs.unwrap_or(60).clamp(1, 3600))),
        _ => None,
    }
}

/// One run at a time, and none before a 429's time is over. Whether a run is on and whether another was asked for are
/// one state under one lock, so a request that comes as a run ends is never lost: it either makes that run go once
/// more, or finds no run on and starts its own.
#[derive(Debug, Default)]
pub struct Drain {
    state: std::sync::Mutex<Runs>,
    not_before: std::sync::Mutex<Option<Instant>>,
}

#[derive(Debug, Default, Clone, Copy, PartialEq, Eq)]
enum Runs {
    #[default]
    Idle,
    Running,
    /// Running, and asked for again meanwhile.
    Again,
}

impl Drain {
    /// Takes the run; false while another runs (that one runs once more when it ends, for what came meanwhile).
    pub fn start(&self) -> bool {
        let mut runs = self.state.lock().unwrap_or_else(|p| p.into_inner());
        match *runs {
            Runs::Idle => {
                *runs = Runs::Running;
                true
            }
            Runs::Running | Runs::Again => {
                *runs = Runs::Again;
                false
            }
        }
    }

    /// The run is over; true when another was asked for meanwhile (the run goes on, still held).
    pub fn end(&self) -> bool {
        let mut runs = self.state.lock().unwrap_or_else(|p| p.into_inner());
        let again = *runs == Runs::Again;
        *runs = if again { Runs::Running } else { Runs::Idle };
        again
    }

    /// Whether a run may send now.
    pub fn may_send(&self, now: Instant) -> bool {
        self.not_before.lock().unwrap_or_else(|p| p.into_inner()).is_none_or(|at| now >= at)
    }

    /// A 429: nothing is sent before `at`.
    pub fn hold_until(&self, at: Instant) {
        *self.not_before.lock().unwrap_or_else(|p| p.into_inner()) = Some(at);
    }
}

/// Sends what waits, one key a request, then the turned-down offers: when something is queued, and after each config
/// while the flag is on (actions::spawn_activity_poll). One run at a time; a 429 holds the next one back for its
/// Retry-After; anything else that may pass waits for the next config.
pub async fn drain(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    if !state.prefs_drain.start() {
        return;
    }
    loop {
        drain_once(app).await;
        if !state.prefs_drain.end() {
            return;
        }
    }
}

async fn drain_once(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    if !state.prefs_drain.may_send(Instant::now()) || !call_rules::flag_on(&state) {
        return;
    }
    let Some((sign_in, api)) = signed_in(&state) else { return };
    let sent = send_waiting(&api, &state.data_dir, &sign_in, &state.queue_lock).await;
    if let Some(wait) = sent.back_off {
        state.prefs_drain.hold_until(Instant::now() + wait);
    }
    if sent.flag_off {
        // As a call-rules route that isn't there: nothing kept, nothing waits, and the config says what is on now.
        call_rules::forget(app);
        crate::actions::refresh_config_now(app).await;
    } else if let Some(rules) = sent.answer
        && state.sign_in_id().as_deref() == Some(sign_in.as_str())
    {
        let _ = call_rules::keep(app, &rules);
    }
}

/// What a run of [`send_waiting`] came to: the last answer, whether the flag is off, and a 429's wait.
#[derive(Debug, Default)]
pub struct SentWaiting {
    pub answer: Option<CallRules>,
    pub flag_off: bool,
    pub back_off: Option<Duration>,
}

/// Sends what waits for `sign_in` only, with the token of the client given (another sign-in's file is never sent).
pub async fn send_waiting(api: &crate::net::api::ApiClient, data_dir: &Path, sign_in: &str, lock: &std::sync::Mutex<()>) -> SentWaiting {
    let mut out = SentWaiting::default();
    let waiting = Outbox::load(data_dir, sign_in);
    let change = |edit: &dyn Fn(&mut Outbox)| {
        let _guard = lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut outbox = Outbox::load(data_dir, sign_in);
        edit(&mut outbox);
        let _ = outbox.save(data_dir);
    };
    for (key, value) in waiting.keys {
        // Never anything the contract doesn't take (a file from an older build): it goes unsent.
        if !sendable(&key, &value) {
            change(&|o| {
                o.keys.remove(&key);
            });
            continue;
        }
        let answer = api.patch_call_preferences(&json!({ key.clone(): value.clone() })).await;
        match sent_of(&answer) {
            Sent::Wait => {
                out.back_off = back_off(&answer);
                return out;
            }
            Sent::FlagOff => {
                change(&|o| *o = Outbox { sign_in: o.sign_in.clone(), ..Outbox::default() });
                out.flag_off = true;
                return out;
            }
            outcome => {
                change(&|o| {
                    if o.keys.get(&key) == Some(&value) {
                        o.keys.remove(&key);
                    }
                });
                if outcome == Sent::Done {
                    out.answer = answer.ok();
                }
            }
        }
    }
    for item in waiting.declined {
        let answer = api.add_declined(&item).await;
        match sent_of(&answer) {
            Sent::Wait => {
                out.back_off = back_off(&answer);
                return out;
            }
            Sent::FlagOff => {
                change(&|o| *o = Outbox { sign_in: o.sign_in.clone(), ..Outbox::default() });
                out.flag_off = true;
                return out;
            }
            _ => change(&|o| o.declined.retain(|d| d != &item)),
        }
    }
    out
}

/// What an offer is for: a contact by name, or an app.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct RuleOffer {
    /// `contact` or `source`.
    pub kind: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub name: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub source_app: Option<String>,
    /// `always_transcribe` or `always_audio`.
    pub action: String,
}

impl RuleOffer {
    /// The rule Yes makes (`POST /api/call-rules`).
    pub fn rule(&self) -> Value {
        match self.kind.as_str() {
            "contact" => json!({ "kind": "contact", "name": self.name, "action": self.action }),
            _ => json!({ "kind": "source", "source_app": self.source_app, "action": self.action }),
        }
    }

    /// The same, turned down (`POST /api/call-rules/declined`).
    pub fn declined(&self) -> Value {
        match self.kind.as_str() {
            "contact" => json!({ "kind": "contact", "name": self.name }),
            _ => json!({ "kind": "source", "source_app": self.source_app }),
        }
    }

    fn key(&self) -> String {
        subject_key(self.name.as_deref(), self.source_app.as_deref())
    }
}

fn subject_key(name: Option<&str>, source_app: Option<&str>) -> String {
    match name.and_then(name_key) {
        Some(name) => format!("name:{name}"),
        None => format!("source:{}", source_app.unwrap_or_default()),
    }
}

/// The choices counted on this computer for each contact or app (the newest last, [`OFFER_COUNTS`] at most), and those
/// already offered here, for one sign-in: another account starts with none.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct Offers {
    #[serde(default)]
    pub sign_in: Option<String>,
    #[serde(default)]
    pub counts: Vec<(String, CallChoice, u8)>,
    #[serde(default)]
    pub offered: Vec<String>,
}

impl Offers {
    pub fn load(data_dir: &Path, sign_in: &str) -> Self {
        let read: Self = std::fs::read(offers_path(data_dir)).ok().and_then(|b| serde_json::from_slice(&b).ok()).unwrap_or_default();
        if read.sign_in.as_deref() == Some(sign_in) { read } else { Self { sign_in: Some(sign_in.to_string()), ..Self::default() } }
    }

    pub fn save(&self, data_dir: &Path) -> AppResult<()> {
        let file = offers_path(data_dir);
        let tmp = file.with_extension("json.tmp");
        std::fs::write(&tmp, serde_json::to_vec_pretty(self)?)?;
        std::fs::rename(tmp, file)?;
        Ok(())
    }

    /// One more choice on the card for a contact (by name) or else its app, and the offer it makes now, if any (pure):
    /// the second same choice in a row, Transcribe or Save audio only (never Delete: Don't record from one tap is too
    /// much), not offered here before, not turned down on any device, and with no rule for it yet. The choice always
    /// counts; `show` false (beside "Always do this?") holds the offer back, unspent, for the next same choice. No app
    /// offer for a call of no known app (`other`, `voice_note`, none): the server takes no rule for those.
    pub fn count(&mut self, rules: &CallRules, caller_name: Option<&str>, source_app: &str, choice: CallChoice, show: bool) -> Option<RuleOffer> {
        let key = subject_key(caller_name, Some(source_app));
        let count = match self.counts.iter().position(|(k, _, _)| *k == key) {
            Some(at) => {
                let (_, last, n) = self.counts.remove(at);
                if last == choice { n.saturating_add(1) } else { 1 }
            }
            None => 1,
        };
        self.counts.push((key.clone(), choice, count));
        if self.counts.len() > OFFER_COUNTS {
            let extra = self.counts.len() - OFFER_COUNTS;
            self.counts.drain(..extra);
        }
        let action = match choice {
            CallChoice::Transcribe => ALWAYS_TRANSCRIBE,
            CallChoice::Audio => ALWAYS_AUDIO,
            CallChoice::Delete => return None,
        };
        if !show || count < OFFER_AFTER || self.offered.contains(&key) {
            return None;
        }
        let name = caller_name.and_then(name_key).map(|_| call_rules::clean_name(caller_name.unwrap_or_default()));
        if name.is_none() && NO_APP_OFFER.contains(&source_app.trim()) {
            return None;
        }
        let offer = match name {
            Some(name) => RuleOffer { kind: "contact".into(), name: Some(name), source_app: None, action: action.into() },
            None => RuleOffer { kind: "source".into(), name: None, source_app: Some(source_app.to_string()), action: action.into() },
        };
        if has_rule(rules, &offer) || was_declined(rules, &offer) {
            return None;
        }
        self.offered.push(offer.key());
        if self.offered.len() > OFFER_COUNTS {
            let extra = self.offered.len() - OFFER_COUNTS;
            self.offered.drain(..extra);
        }
        Some(offer)
    }
}

impl Offers {
    /// An offer made but never shown (its confirmation grouped with other calls): it may be made again. Whether it was
    /// there.
    pub fn unoffer(&mut self, offer: &RuleOffer) -> bool {
        let key = offer.key();
        let before = self.offered.len();
        self.offered.retain(|k| *k != key);
        self.offered.len() != before
    }
}

/// The offer waiting on a confirmation now: the recording's id, the sign-in it was made for, and until when its
/// confirmation shows.
#[derive(Clone, Debug, PartialEq)]
pub struct WaitingOffer {
    pub id: String,
    pub sign_in: String,
    pub offer: RuleOffer,
    pub until: Instant,
}

/// The one offer of a rule that waits for Yes or No (pure). It lives while its confirmation shows it: answered, undone,
/// or its confirmation replaced or grouped before its time is over, it leaves; still there when the time is over, it
/// was ignored.
#[derive(Debug, Default)]
pub struct OfferSlot {
    waiting: Option<WaitingOffer>,
}

impl OfferSlot {
    /// An offer made on a card's answer, now on screen or not (`shown`: the confirmation showing now). It waits when its
    /// confirmation shows it; what comes back was never seen and is to be un-offered (this one when grouped, or one
    /// still waiting that it replaces).
    pub fn wait(&mut self, new: WaitingOffer, shown: Option<&CallDone>) -> Option<WaitingOffer> {
        if !shows(shown, &new.id) {
            return Some(new);
        }
        self.waiting.replace(new)
    }

    /// The window changed (`shown`: the confirmation showing now, `now`): an offer whose confirmation no longer shows it
    /// before its time is over (Transcribe on it, or another call grouped with it) comes back, to be un-offered. Once its
    /// time is over it stays for [`OfferSlot::expire`].
    pub fn follow(&mut self, shown: Option<&CallDone>, now: Instant) -> Option<WaitingOffer> {
        let waiting = self.waiting.as_ref()?;
        if now >= waiting.until || shows(shown, &waiting.id) {
            return None;
        }
        self.waiting.take()
    }

    /// The offer on the confirmation of `id`, taken: answered, undone, or (the timer) ignored.
    pub fn take(&mut self, id: &str) -> Option<WaitingOffer> {
        if self.waiting.as_ref().is_some_and(|w| w.id == id) { self.waiting.take() } else { None }
    }

    /// Signed out, another sign-in, or the flag off: nothing waits.
    pub fn clear(&mut self) -> Option<WaitingOffer> {
        self.waiting.take()
    }

    pub fn waiting(&self) -> Option<&WaitingOffer> {
        self.waiting.as_ref()
    }
}

/// Whether the confirmation showing now is `id`'s, with its offer.
fn shows(shown: Option<&CallDone>, id: &str) -> bool {
    shown.is_some_and(|d| d.id == id && d.offer_rule.is_some())
}

/// Whether a rule already exists for what an offer is for.
fn has_rule(rules: &CallRules, offer: &RuleOffer) -> bool {
    rules.rules.iter().any(|r| match offer.kind.as_str() {
        "contact" => r.kind == "contact" && r.name.as_deref().and_then(name_key) == offer.name.as_deref().and_then(name_key),
        _ => r.kind == "source" && r.source_app == offer.source_app,
    })
}

/// Whether the person turned this offer down on any device (`declined`, matched as rules are).
fn was_declined(rules: &CallRules, offer: &RuleOffer) -> bool {
    rules.declined.iter().any(|d| match offer.kind.as_str() {
        "contact" => d.get("kind").and_then(Value::as_str) == Some("contact")
            && d.get("name").and_then(Value::as_str).and_then(name_key) == offer.name.as_deref().and_then(name_key),
        _ => d.get("kind").and_then(Value::as_str) == Some("source") && d.get("source_app").and_then(Value::as_str) == offer.source_app.as_deref(),
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::net::models::CallRule;

    #[test]
    fn screen_help_s_settings_stay_on_this_computer() {
        for key in DEVICE_ONLY {
            assert!(!sendable(key, &Value::Bool(true)), "{key}");
            assert!(!sendable(key, &Value::String("meeting".into())), "{key}");
        }
        assert_eq!(DEVICE_ONLY, ["assistScreenHelp", "screenHelpTarget"]);
        // Nor in a settings file (export and import).
        for key in DEVICE_ONLY {
            assert!(crate::commands::NOT_PORTABLE.contains(&key), "{key}");
        }
        // An account's prefs that name them are read as if they didn't, and nothing of them is ever sent.
        let named = read(Some(&serde_json::json!({"assistScreenHelp": true, "screenHelpTarget": "mine"})));
        assert_eq!(named, read(Some(&serde_json::json!({}))));
        let local = Settings { assist_screen_help: true, screen_help_target: "mine".into(), ..Settings::default() };
        if let Some(account) = named {
            let merged = merge(&local, &account, &Outbox::default());
            assert!(merged.send.iter().all(|(key, _)| !DEVICE_ONLY.contains(key)));
        }
    }

    #[test]
    fn the_streak_reads_and_writes_the_contract_s_names_and_counts() {
        let s = |choice, count| Some(CardStreak { choice, count });
        assert_eq!(streak_to_wire(s(CallChoice::Audio, 3)), json!({"choice": "always_audio", "count": 3}));
        assert_eq!(streak_to_wire(s(CallChoice::Delete, 120)), json!({"choice": "delete", "count": 99}), "1 to 99");
        assert_eq!(streak_to_wire(None), Value::Null);
        assert_eq!(streak_from_wire(&json!({"choice": "always_transcribe", "count": 2})), s(CallChoice::Transcribe, 2));
        assert_eq!(streak_from_wire(&json!({"choice": "transcribe", "count": 2})), None, "never this computer's names");
        assert_eq!(streak_from_wire(&Value::Null), None);
        assert!(hide_live_words_of(ShareHiding::All) && hide_live_words_of(ShareHiding::Floating) && !hide_live_words_of(ShareHiding::Off));
    }

    #[test]
    fn the_account_s_choices_arrive_one_way_keys_go_up_and_waiting_keys_keep_this_computer_s() {
        let account = read(Some(&json!({"hint_seen": false, "always_offered": true, "streak": {"choice": "always_audio", "count": 2}, "hide_live_words": false, "block_screenshots": true}))).unwrap();
        let local = Settings { card_hint_seen: true, always_offered: false, card_streak: None, hide_from_sharing: ShareHiding::All, ..Settings::default() };
        let merged = merge(&local, &account, &Outbox::default());
        assert!(merged.hint_seen && merged.always_offered, "seen on either side stays seen");
        assert_eq!(merged.send, [(HINT_SEEN, Value::Bool(true))], "never false for a one-way key");
        assert_eq!(merged.streak, Some(CardStreak { choice: CallChoice::Audio, count: 2 }));
        assert_eq!(merged.hiding, ShareHiding::Off, "Hide live words: the account's");
        // Back on: from Off this computer hides everything again; a choice of its own (floating only) stays.
        let on = AccountPrefs { hide_live_words: true, ..account.clone() };
        assert_eq!(merge(&Settings { hide_from_sharing: ShareHiding::Off, ..local.clone() }, &on, &Outbox::default()).hiding, ShareHiding::All);
        assert_eq!(merge(&Settings { hide_from_sharing: ShareHiding::Floating, ..local.clone() }, &on, &Outbox::default()).hiding, ShareHiding::Floating);
        // A change made here that waits to be sent is never undone by an older answer.
        let mut waiting = Outbox::default();
        waiting.keys.insert(STREAK.into(), json!(null));
        waiting.keys.insert(HIDE_LIVE_WORDS.into(), json!(true));
        let held = merge(&local, &account, &waiting);
        assert_eq!((held.streak, held.hiding), (None, ShareHiding::All));
        // Missing keys take the contract's defaults.
        assert_eq!(read(Some(&json!({}))), Some(AccountPrefs { hint_seen: false, always_offered: false, streak: None, hide_live_words: true, private_calls_migrated: false }));
        assert_eq!(read(None), None);
    }

    #[test]
    fn a_server_that_refuses_private_calls_migrated_drops_it_once_and_the_local_marker_holds() {
        use crate::privacy::share::migrate_private_calls;
        use crate::settings::{Settings, ShareHiding};
        // A server that doesn't take the key yet answers 422: it leaves what waits, with no wait and no retry.
        let refused: AppResult<()> = Err(AppError::Server { status: 422, message: String::new(), code: Some("validation_failed".into()), retry_after_secs: None });
        assert_eq!(sent_of(&refused), Sent::Drop);
        assert_eq!(back_off(&refused), None);
        let code = include_str!("call_prefs.rs");
        let send = &code[code.find("pub async fn send_waiting(").unwrap()..];
        let send = &send[..send.find("\n}\n").unwrap()];
        assert!(send.contains("let answer = api.patch_call_preferences(&json!({ key.clone(): value.clone() })).await;"), "one key a request: the others still go");
        assert!(send.contains("if o.keys.get(&key) == Some(&value) {\n                        o.keys.remove(&key);"), "dropped from what waits");
        // The syncs after: the account never says it was done and nothing waits, yet this computer's marker keeps it done,
        // so it never turns the switch on again nor queues the key again.
        let mut s = Settings { hide_from_sharing: ShareHiding::Off, ..Settings::default() };
        assert!(migrate_private_calls(&mut s, Some(false)));
        s.hide_from_sharing = ShareHiding::Off;
        for _ in 0..3 {
            assert!(!migrate_private_calls(&mut s, Some(false)));
        }
        assert!(s.private_calls_migrated && s.hide_from_sharing == ShareHiding::Off);
        let follow = &code[code.find("let account_did = account.private_calls_migrated || held;").unwrap()..];
        assert!(follow.contains("&& turned_on\n        {\n            merged.send.push((HIDE_LIVE_WORDS, Value::Bool(true)));"), "queued only when it turned on");
    }

    #[test]
    fn what_waits_goes_once_done_or_refused_and_stays_while_the_server_can_t_take_it() {
        let server = |status: u16, code: Option<&str>| -> AppResult<()> {
            Err(AppError::Server { status, message: String::new(), code: code.map(str::to_string), retry_after_secs: None })
        };
        assert_eq!(sent_of::<()>(&Ok(())), Sent::Done);
        assert_eq!(sent_of(&server(422, Some("validation_failed"))), Sent::Drop);
        assert_eq!(sent_of(&server(404, Some("not_found"))), Sent::FlagOff);
        assert_eq!(sent_of(&server(429, None)), Sent::Wait, "the next config tries again");
        assert_eq!(sent_of(&server(503, None)), Sent::Wait);
        assert_eq!(sent_of::<()>(&Err(AppError::Network("down".into()))), Sent::Wait);
        let mut outbox = Outbox::default();
        outbox.decline(json!({"kind": "source", "source_app": "zoom"}));
        outbox.decline(json!({"kind": "source", "source_app": "zoom"}));
        assert_eq!(outbox.declined.len(), 1, "idempotent");
    }

    fn rules(rules: Vec<CallRule>, declined: Vec<Value>) -> CallRules {
        CallRules { rules, declined, ..CallRules::default() }
    }

    #[test]
    fn the_offer_comes_once_after_the_second_same_choice_for_a_contact_or_its_app() {
        let none = rules(vec![], vec![]);
        let mut offers = Offers::default();
        assert_eq!(offers.count(&none, Some("Ahmed Khan"), "whatsapp", CallChoice::Audio, true), None, "once is not yet");
        let offer = offers.count(&none, Some(" ahmed   KHAN"), "zoom", CallChoice::Audio, true).expect("the second same choice for Ahmed");
        assert_eq!(offer.rule(), json!({"kind": "contact", "name": "ahmed KHAN", "action": "always_audio"}));
        assert_eq!(offer.declined(), json!({"kind": "contact", "name": "ahmed KHAN"}));
        assert_eq!(offers.count(&none, Some("Ahmed Khan"), "zoom", CallChoice::Audio, true), None, "never twice here");
        // Without a caller, its app; a different choice starts the count again; Delete never offers.
        assert_eq!(offers.count(&none, None, "zoom", CallChoice::Transcribe, true), None);
        assert_eq!(offers.count(&none, None, "zoom", CallChoice::Audio, true), None);
        let app = offers.count(&none, None, "zoom", CallChoice::Audio, true).expect("Zoom twice the same");
        assert_eq!(app.rule(), json!({"kind": "source", "source_app": "zoom", "action": "always_audio"}));
        let mut deletes = Offers::default();
        deletes.count(&none, Some("Sara"), "zoom", CallChoice::Delete, true);
        assert_eq!(deletes.count(&none, Some("Sara"), "zoom", CallChoice::Delete, true), None);
    }

    #[test]
    fn no_offer_for_one_turned_down_anywhere_or_one_with_a_rule_already() {
        let declined = rules(vec![], vec![json!({"kind": "contact", "number": "+923001234567", "name": "Ahmed  Khan"}), json!({"kind": "source", "source_app": "zoom"})]);
        let mut offers = Offers::default();
        offers.count(&declined, Some("ahmed khan"), "whatsapp", CallChoice::Audio, true);
        assert_eq!(offers.count(&declined, Some("ahmed khan"), "whatsapp", CallChoice::Audio, true), None);
        offers.count(&declined, None, "zoom", CallChoice::Audio, true);
        assert_eq!(offers.count(&declined, None, "zoom", CallChoice::Audio, true), None);
        let ruled = rules(vec![CallRule { id: "c1".into(), kind: "contact".into(), name: Some("Sara".into()), action: "dont_record".into(), ..CallRule::default() }], vec![]);
        let mut offers = Offers::default();
        offers.count(&ruled, Some("Sara"), "zoom", CallChoice::Transcribe, true);
        assert_eq!(offers.count(&ruled, Some("Sara"), "zoom", CallChoice::Transcribe, true), None);
    }

    #[test]
    fn only_what_the_contract_takes_is_sent_and_the_one_way_keys_only_as_true() {
        assert!(sendable(HINT_SEEN, &json!(true)) && sendable(ALWAYS_OFFERED, &json!(true)));
        assert!(!sendable(HINT_SEEN, &json!(false)) && !sendable(ALWAYS_OFFERED, &json!(false)), "never false");
        assert!(!sendable(HINT_SEEN, &json!(null)) && !sendable(ALWAYS_OFFERED, &json!("true")));
        assert!(sendable(STREAK, &json!(null)) && sendable(STREAK, &json!({"choice": "always_transcribe", "count": 1})));
        assert!(sendable(STREAK, &json!({"choice": "delete", "count": 99})));
        for bad in [json!({"choice": "transcribe", "count": 2}), json!({"choice": "always_audio", "count": 0}), json!({"choice": "always_audio", "count": 100}), json!({"choice": "always_audio"}), json!(3)] {
            assert!(!sendable(STREAK, &bad), "{bad}");
        }
        assert!(sendable(HIDE_LIVE_WORDS, &json!(true)) && sendable(HIDE_LIVE_WORDS, &json!(false)) && !sendable(HIDE_LIVE_WORDS, &json!(null)));
        assert!(!sendable("block_screenshots", &json!(true)), "never written here (decision 25)");
        assert!(!sendable("card_hint_seen", &json!(true)), "never this computer's names");
    }

    #[test]
    fn hide_live_words_goes_only_when_hiding_turns_on_or_off() {
        assert_eq!(hide_live_words_changed(ShareHiding::All, ShareHiding::Off), Some(false));
        assert_eq!(hide_live_words_changed(ShareHiding::Off, ShareHiding::Floating), Some(true));
        assert_eq!(hide_live_words_changed(ShareHiding::Off, ShareHiding::All), Some(true));
        assert_eq!(hide_live_words_changed(ShareHiding::All, ShareHiding::Floating), None, "which windows hide is this computer's own");
        assert_eq!(hide_live_words_changed(ShareHiding::All, ShareHiding::All), None);
        assert_eq!(hide_live_words_changed(ShareHiding::Off, ShareHiding::Off), None);
    }

    #[test]
    fn an_offer_never_answered_may_come_again_and_a_reset_one_too() {
        let none = rules(vec![], vec![]);
        let mut offers = Offers::default();
        offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe, true);
        let offer = offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe, true).expect("offered");
        assert!(offers.unoffer(&offer), "grouped and never seen, or its choice undone");
        assert!(!offers.unoffer(&offer));
        assert_eq!(offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe, true), Some(offer.clone()), "the next same choice");
        // "Show these offers again" forgets those made here; one turned down still waits for the account's answer.
        offers.offered.clear();
        let declined = rules(vec![], vec![offer.declined()]);
        assert_eq!(offers.count(&declined, Some("Ahmed"), "zoom", CallChoice::Transcribe, true), None);
        assert_eq!(offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe, true), Some(offer));
    }

    #[test]
    fn a_new_sign_in_retires_the_last_one_s_id_and_what_it_left_before_its_token_comes() {
        let dir = tempfile::tempdir().unwrap();
        let state = crate::AppState::load(dir.path().to_path_buf(), true);
        *state.token.lock().unwrap() = Some("token-a".into());
        state.note_sign_in("https://ledger.example.test", &[], "dev-a", "Work laptop").unwrap();
        let a = state.sign_in_id().unwrap();
        let mut waiting = Outbox::load(dir.path(), &a);
        waiting.keys.insert(HINT_SEEN.into(), json!(true));
        waiting.save(dir.path()).unwrap();
        Offers { sign_in: Some(a.clone()), offered: vec!["source:zoom".into()], ..Offers::default() }.save(dir.path()).unwrap();
        // Another account signs in: A's id is gone before B's token is in place, so a run that read it sends nothing.
        retire_sign_in(&state);
        assert!(!path(dir.path()).exists() && !offers_path(dir.path()).exists());
        *state.token.lock().unwrap() = Some("token-b".into());
        assert_ne!(state.sign_in_id().as_deref(), Some(a.as_str()));
        state.note_sign_in("https://ledger.example.test", &[], "dev-b", "Work laptop").unwrap();
        let b = state.sign_in_id().unwrap();
        assert_ne!(a, b);
        assert!(Outbox::load(dir.path(), &b).keys.is_empty() && Offers::load(dir.path(), &b).offered.is_empty());
    }

    // The offer's life on screen, driven through the after-call window's Surfaces, the counts and the waiting slot as
    // actions::card_answer, call_undo, done_transcribe, refresh_after_call and the timer use them.
    const SIGN_IN: &str = "sign-in-a";

    fn confirmation(id: &str, offer: Option<RuleOffer>) -> CallDone {
        CallDone {
            kind: CallChoice::Transcribe, id: id.into(), title: None, caller_name: Some("Ahmed".into()), source_app: "zoom".into(),
            mode: crate::audio::RecordingMode::Call, duration_ms: 60_000, until: String::new(), offer_always: None, offer_rule: offer,
        }
    }

    /// Two Transcribes for Ahmed: the second answer's offer, and what the slot gives back as never seen (grouped).
    struct Screen {
        surfaces: crate::after_call::Surfaces,
        offers: Offers,
        slot: OfferSlot,
        none: CallRules,
    }

    impl Screen {
        fn new() -> Self {
            Self { surfaces: Default::default(), offers: Offers::default(), slot: OfferSlot::default(), none: rules(vec![], vec![]) }
        }

        /// A card answered as `card_answer` does it: counted, its confirmation shown (or grouped with what is on screen),
        /// and the offer waits; one never seen is un-offered at once.
        fn answer(&mut self, id: &str, now: Instant) -> Option<RuleOffer> {
            let offer = self.offers.count(&self.none, Some("Ahmed"), "zoom", CallChoice::Transcribe, true);
            let done = confirmation(id, offer.clone());
            let before = self.surfaces.show_done(done.clone(), now);
            if before != crate::after_call::Before::Nothing {
                // As actions::fold_into_group: what was on screen and this one, as the grouped card.
                let calls = crate::after_call::grouped(before, |_| None, done);
                self.surfaces.group_with(calls, now);
            }
            if let Some(offer) = offer.clone() {
                let waiting = WaitingOffer { id: id.into(), sign_in: SIGN_IN.into(), offer, until: now + Duration::from_secs(5) };
                let shown = self.surfaces.done(now).cloned();
                if let Some(unseen) = self.slot.wait(waiting, shown.as_ref()) {
                    self.offers.unoffer(&unseen.offer);
                }
            }
            offer
        }

        /// The window changed (refresh_after_call).
        fn refresh(&mut self, now: Instant) {
            let shown = self.surfaces.done(now).cloned();
            if let Some(gone) = self.slot.follow(shown.as_ref(), now) {
                self.offers.unoffer(&gone.offer);
            }
        }
    }

    #[test]
    fn ignored_until_its_confirmation_goes_the_offer_is_turned_down_once() {
        let mut screen = Screen::new();
        let t0 = Instant::now();
        assert_eq!(screen.answer("r1", t0), None);
        let offer = screen.answer("r2", t0 + Duration::from_secs(60)).expect("the second Transcribe for Ahmed");
        // The confirmation's time runs out with no answer: refreshes as it ends leave it waiting for the timer.
        screen.refresh(t0 + Duration::from_secs(66));
        let ignored = screen.slot.take("r2").expect("the timer finds it");
        assert_eq!((ignored.sign_in.as_str(), ignored.offer.declined()), (SIGN_IN, json!({"kind": "contact", "name": "Ahmed"})));
        assert_eq!(ignored.offer, offer);
        assert!(screen.slot.take("r2").is_none(), "turned down once");
        assert_eq!(screen.answer("r3", t0 + Duration::from_secs(120)), None, "spent here");
    }

    #[test]
    fn undone_the_offer_leaves_unspent_and_the_next_same_choice_makes_it_again() {
        let mut screen = Screen::new();
        let t0 = Instant::now();
        screen.answer("r1", t0);
        screen.answer("r2", t0 + Duration::from_secs(60)).expect("offered");
        // Undo (actions::call_undo): taken, never turned down, un-offered.
        let undone = screen.slot.take("r2").expect("waiting");
        screen.offers.unoffer(&undone.offer);
        assert!(screen.slot.take("r2").is_none(), "the timer finds nothing to turn down");
        assert!(screen.answer("r2", t0 + Duration::from_secs(70)).is_some(), "answered again: offered again");
    }

    #[test]
    fn grouped_with_another_call_the_offer_is_never_seen_and_stays_unspent() {
        let mut screen = Screen::new();
        let t0 = Instant::now();
        screen.answer("r1", t0);
        // Another call's confirmation is still on screen: the second answer is grouped with it.
        screen.surfaces.show_done(confirmation("other", None), t0 + Duration::from_secs(59));
        assert!(screen.answer("r2", t0 + Duration::from_secs(60)).is_some());
        assert!(screen.slot.waiting().is_none(), "nothing waits for an answer nobody saw");
        assert!(screen.answer("r3", t0 + Duration::from_secs(120)).is_some(), "the next same choice offers it");
    }

    #[test]
    fn transcribe_on_the_confirmation_or_a_call_grouped_with_it_takes_the_offer_away_unspent() {
        let t0 = Instant::now();
        // Transcribe on "Saved as audio": the same call's confirmation comes back without the offer.
        let mut screen = Screen::new();
        screen.answer("r1", t0);
        screen.answer("r2", t0 + Duration::from_secs(60)).expect("offered");
        screen.surfaces.show_done(confirmation("r2", None), t0 + Duration::from_secs(61));
        screen.refresh(t0 + Duration::from_secs(61));
        assert!(screen.slot.take("r2").is_none(), "nothing for the timer to turn down");
        assert!(screen.answer("r3", t0 + Duration::from_secs(120)).is_some(), "unspent");
        // A new call ends inside its 5 s: the two are grouped, the offer goes unspent.
        let mut screen = Screen::new();
        screen.answer("r1", t0);
        screen.answer("r2", t0 + Duration::from_secs(60)).expect("offered");
        let shown = screen.surfaces.done(t0 + Duration::from_secs(62)).cloned().unwrap();
        screen.surfaces.group_with(vec![shown, confirmation("next", None)], t0 + Duration::from_secs(62));
        screen.refresh(t0 + Duration::from_secs(62));
        assert!(screen.slot.take("r2").is_none());
        assert!(screen.answer("r3", t0 + Duration::from_secs(120)).is_some());
    }

    #[test]
    fn beside_always_do_this_the_answer_counts_but_the_offer_waits_and_no_app_offer_for_an_unknown_app() {
        let none = rules(vec![], vec![]);
        let mut offers = Offers::default();
        offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Audio, true);
        assert_eq!(offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Audio, false), None, "held back");
        assert_eq!(offers.counts.last().map(|c| c.2), Some(2), "but counted");
        assert!(offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Audio, true).is_some(), "and not spent");
        for app in ["other", "voice_note", "", " "] {
            let mut offers = Offers::default();
            offers.count(&none, None, app, CallChoice::Transcribe, true);
            assert_eq!(offers.count(&none, None, app, CallChoice::Transcribe, true), None, "{app:?}");
        }
        // A contact is offered whatever the app.
        let mut offers = Offers::default();
        offers.count(&none, Some("Sara"), "other", CallChoice::Transcribe, true);
        assert!(offers.count(&none, Some("Sara"), "other", CallChoice::Transcribe, true).is_some());
    }

    #[test]
    fn a_waiting_offer_and_what_waits_go_with_the_sign_in_and_with_the_flag() {
        let dir = tempfile::tempdir().unwrap();
        let state = crate::AppState::load(dir.path().to_path_buf(), true);
        *state.token.lock().unwrap() = Some("token-a".into());
        state.note_sign_in("https://ledger.example.test", &[], "dev-a", "Work laptop").unwrap();
        let a = state.sign_in_id().unwrap();
        let offer = RuleOffer { kind: "contact".into(), name: Some("Ahmed".into()), source_app: None, action: "always_audio".into() };
        let waiting = || WaitingOffer { id: "r1".into(), sign_in: a.clone(), offer: offer.clone(), until: Instant::now() + Duration::from_secs(5) };
        let shown = confirmation("r1", Some(offer.clone()));
        assert!(state.rule_offer.lock().unwrap().wait(waiting(), Some(&shown)).is_none());
        // Account B signs in within the 5 s: A's offer is gone, so neither its timer nor a late Yes reaches B.
        {
            let _guard = state.queue_lock.lock().unwrap();
            retire_sign_in(&state);
        }
        assert!(state.rule_offer.lock().unwrap().take("r1").is_none());
        // The flag off, or signed out: the same.
        let mut outbox = Outbox::load(dir.path(), &a);
        outbox.keys.insert(HIDE_LIVE_WORDS.into(), json!(false));
        outbox.save(dir.path()).unwrap();
        assert!(state.rule_offer.lock().unwrap().wait(waiting(), Some(&shown)).is_none());
        forget(&state);
        assert!(state.rule_offer.lock().unwrap().waiting().is_none() && !path(dir.path()).exists(), "never sent weeks later");
    }

    #[test]
    fn a_request_as_a_run_ends_is_never_lost() {
        // A run ending while a request comes, many times over, each round on its own: the request either finds no run on
        // and makes its own, or makes the run on go once more. Never neither (no run after it while it waits).
        use std::sync::atomic::{AtomicUsize, Ordering};
        use std::sync::{Arc, Barrier};
        fn ask(drain: &Drain, asked: &AtomicUsize, covered: &AtomicUsize) {
            asked.fetch_add(1, Ordering::SeqCst);
            if drain.start() {
                loop {
                    // A pass sends everything asked for before it.
                    covered.fetch_max(asked.load(Ordering::SeqCst), Ordering::SeqCst);
                    if !drain.end() {
                        break;
                    }
                }
            }
        }
        for _ in 0..5_000 {
            let drain = Arc::new(Drain::default());
            let (asked, covered) = (Arc::new(AtomicUsize::new(0)), Arc::new(AtomicUsize::new(0)));
            let together = Arc::new(Barrier::new(2));
            let threads: Vec<_> = (0..2)
                .map(|_| {
                    let (drain, asked, covered, together) = (drain.clone(), asked.clone(), covered.clone(), together.clone());
                    std::thread::spawn(move || {
                        together.wait();
                        ask(&drain, &asked, &covered);
                    })
                })
                .collect();
            for t in threads {
                t.join().unwrap();
            }
            assert_eq!(covered.load(Ordering::SeqCst), asked.load(Ordering::SeqCst), "a request had no run after it");
            assert!(drain.start(), "and nothing is left held");
        }
    }

    #[test]
    fn one_run_at_a_time_and_a_429_holds_the_next_one_back_for_its_retry_after() {
        let drain = Drain::default();
        assert!(drain.start());
        assert!(!drain.start(), "a second run waits");
        assert!(!drain.start(), "a third too: one more run covers both");
        assert!(drain.end(), "the run goes once more for what came meanwhile, still held");
        assert!(!drain.start(), "so nothing else starts meanwhile");
        assert!(drain.end());
        assert!(!drain.end(), "nothing came: done");
        assert!(drain.start(), "free again");
        assert!(!drain.end());
        let now = Instant::now();
        assert!(drain.may_send(now));
        let busy = |after: Option<u64>| -> AppResult<()> { Err(AppError::Server { status: 429, message: String::new(), code: None, retry_after_secs: after }) };
        assert_eq!(back_off(&busy(Some(30))), Some(Duration::from_secs(30)));
        assert_eq!(back_off(&busy(None)), Some(Duration::from_secs(60)), "a minute without one");
        assert_eq!(back_off::<()>(&Err(AppError::Network("down".into()))), None, "offline: the next config");
        drain.hold_until(now + Duration::from_secs(30));
        assert!(!drain.may_send(now + Duration::from_secs(29)) && drain.may_send(now + Duration::from_secs(30)));
    }

    #[test]
    fn counts_are_kept_for_a_hundred_contacts_and_apps_at_most() {
        let none = rules(vec![], vec![]);
        let mut offers = Offers::default();
        for n in 0..150 {
            offers.count(&none, Some(&format!("Person {n}")), "zoom", CallChoice::Audio, true);
        }
        assert_eq!(offers.counts.len(), OFFER_COUNTS);
        assert_eq!(offers.counts[0].0, "name:person 50", "the oldest went first");
    }

    /// V23-11 (R2): what the four windows are after the account's answer arrives, in a call or not.
    fn after_sync(privacy: &crate::privacy::Privacy, local: &Settings, account_private: bool, in_call: bool) -> crate::privacy::Choice {
        let account = AccountPrefs { hint_seen: false, always_offered: false, streak: None, hide_live_words: account_private, private_calls_migrated: false };
        let merged = merge(local, &account, &Outbox::default());
        let settings = Settings { hide_from_sharing: merged.hiding, ..local.clone() };
        let private = privacy.call_private(settings.hide_from_sharing != ShareHiding::Off, in_call);
        crate::privacy::Choice::of(&settings, false, 0, in_call, private, privacy.own_choices(), true)
    }

    #[test]
    fn a_window_shown_during_a_call_stays_shown_after_a_sync_of_the_account_s_switch() {
        use crate::privacy::share::Pinned;
        let privacy = crate::privacy::Privacy::new();
        // The call started with the account's switch on: every window private.
        privacy.note_call_private(Some(true));
        let local = Settings { hide_from_sharing: ShareHiding::All, ..Settings::default() };
        assert!(!after_sync(&privacy, &local, true, true).show_captions);
        // The person shows the captions; the account's answer (still on) arrives: they stay shown.
        privacy.set_own(Pinned::Captions, Some(true));
        let choice = after_sync(&privacy, &local, true, true);
        assert!(choice.show_captions, "a window the person showed stays shown");
        assert!(!choice.show_card && choice.main_hidden, "the others stay as the call started");
        // A sync in the middle of a call that turns the switch off changes nothing either.
        let choice = after_sync(&privacy, &local, false, true);
        assert!(!choice.show_card && choice.main_hidden && choice.show_captions);
    }

    #[test]
    fn a_new_call_starts_with_the_account_s_default_and_outside_calls_it_hides_nothing() {
        let privacy = crate::privacy::Privacy::new();
        let local = Settings::default();
        // The switch off for the account: the next call starts with every window shown.
        privacy.note_call_private(Some(false));
        let choice = after_sync(&privacy, &local, false, true);
        assert!(choice.show_card && choice.show_captions && choice.show_pill && !choice.main_hidden);
        // On again, then a new call: private from its start.
        privacy.note_call_private(Some(true));
        let choice = after_sync(&privacy, &local, true, true);
        assert!(!choice.show_card && !choice.show_captions && !choice.show_pill && choice.main_hidden);
        // Outside calls the account's switch hides nothing (the main window shows, on or off).
        privacy.note_call_private(None);
        for on in [true, false] {
            assert!(!after_sync(&privacy, &local, on, false).main_hidden);
        }
        // The core notes the switch when a call starts and forgets it when it ends.
        let code = include_str!("privacy/mod.rs");
        let calls = &code[code.find("pub fn calls_changed<").unwrap()..];
        assert!(calls[..calls.find("\n}\n").unwrap()].contains("privacy.note_call_private(in_call.then_some(account));"));
    }


    #[test]
    fn the_one_time_turn_on_is_the_account_s_so_a_second_device_never_does_it_again() {
        use crate::privacy::share::migrate_private_calls;
        // The account's marker is read with its choices, and sent like a one-way key.
        let prefs = read(Some(&json!({"hide_live_words": false, "private_calls_migrated": true}))).unwrap();
        assert!(prefs.private_calls_migrated && !prefs.hide_live_words);
        assert!(sendable(PRIVATE_CALLS_MIGRATED, &json!(true)) && !sendable(PRIVATE_CALLS_MIGRATED, &json!(false)));
        // The first device: live words shown, no marker on the account: turned on, and both keys go.
        let mut first = Settings { hide_from_sharing: ShareHiding::Off, ..Settings::default() };
        assert!(migrate_private_calls(&mut first, Some(false)));
        assert_eq!(first.hide_from_sharing, ShareHiding::All);
        // The person turns it off on the first device; the second device then gets the account's answer (switch off,
        // marker set): it keeps the person's choice, says nothing and is marked done.
        let mut second = Settings { hide_from_sharing: ShareHiding::Off, ..Settings::default() };
        assert!(!migrate_private_calls(&mut second, Some(true)));
        assert_eq!(second.hide_from_sharing, ShareHiding::Off);
        assert!(second.private_calls_migrated && !second.private_calls_notice);
        // It happens where the account's answer arrives, and the first device sends the marker with the switch.
        let code = include_str!("call_prefs.rs");
        let follow = &code[code.find("pub fn follow(app: &AppHandle, rules: &CallRules) {").unwrap()..];
        let follow = &follow[..follow.find("\n}\n").unwrap()];
        assert!(follow.contains("crate::privacy::share::migrate_private_calls(s, Some(account_did))"));
        assert!(follow.contains("merged.send.push((PRIVATE_CALLS_MIGRATED, Value::Bool(true)));"));
        // The flag's own turn-on does it only when the account's choices aren't kept.
        let flag = include_str!("privacy/mod.rs");
        assert!(flag.contains("let local_only = !crate::call_rules::flag_on(&state);"));
    }

}
