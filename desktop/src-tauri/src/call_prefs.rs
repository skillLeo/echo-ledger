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

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tauri::{AppHandle, Manager};

use crate::after_call::{CallChoice, CardStreak};
use crate::call_rules::{self, ALWAYS_AUDIO, ALWAYS_TRANSCRIBE, name_key};
use crate::error::{AppError, AppResult};
use crate::net::models::CallRules;
use crate::settings::{Settings, ShareHiding};

pub const HINT_SEEN: &str = "hint_seen";
pub const ALWAYS_OFFERED: &str = "always_offered";
pub const STREAK: &str = "streak";
pub const HIDE_LIVE_WORDS: &str = "hide_live_words";

/// The most contacts and apps whose choices are counted for the offer (the oldest goes first).
pub const OFFER_COUNTS: usize = 100;
/// The same choice this many times for a contact or app makes the offer.
pub const OFFER_AFTER: u8 = 2;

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
}

pub fn read(value: Option<&Value>) -> Option<AccountPrefs> {
    let v = value?.as_object()?;
    let flag = |key: &str, default: bool| v.get(key).and_then(Value::as_bool).unwrap_or(default);
    Some(AccountPrefs {
        hint_seen: flag(HINT_SEEN, false),
        always_offered: flag(ALWAYS_OFFERED, false),
        streak: v.get(STREAK).and_then(streak_from_wire),
        hide_live_words: flag(HIDE_LIVE_WORDS, true),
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

/// The account's answer just kept: this computer's values follow it, and what it lacks of the one-way keys is sent.
pub fn follow(app: &AppHandle, rules: &CallRules) {
    let Some(account) = read(rules.preferences.as_ref()) else { return };
    let state = app.state::<crate::AppState>();
    let Some(sign_in) = state.sign_in_id() else { return };
    let waiting = Outbox::load(&state.data_dir, &sign_in);
    let before = state.settings();
    let merged = merge(&before, &account, &waiting);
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
    let Some(sign_in) = state.sign_in_id().filter(|_| call_rules::flag_on(&state)) else { return };
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut outbox = Outbox::load(&state.data_dir, &sign_in);
        outbox.keys.insert(key.to_string(), value);
        if let Err(e) = outbox.save(&state.data_dir) {
            eprintln!("[echoledger] keeping a choice to send: {e}");
        }
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move { drain(&app).await });
}

/// Turns down an offer for a contact or app for this sign-in (the flag on): kept until the server has it.
pub fn queue_declined(app: &AppHandle, item: Value) {
    let state = app.state::<crate::AppState>();
    let Some(sign_in) = state.sign_in_id().filter(|_| call_rules::flag_on(&state)) else { return };
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut outbox = Outbox::load(&state.data_dir, &sign_in);
        outbox.decline(item);
        if let Err(e) = outbox.save(&state.data_dir) {
            eprintln!("[echoledger] keeping a turned-down offer: {e}");
        }
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move { drain(&app).await });
}

/// Forgets what waits and what was counted (signed out, or another sign-in): never sent with another account's token.
pub fn clear(data_dir: &Path) {
    let _ = std::fs::remove_file(path(data_dir));
    let _ = std::fs::remove_file(offers_path(data_dir));
}

/// A sign-in about to take this computer's token (called with `queue_lock` held, before the token changes): what the
/// last one left goes, and so does its id, so a run of [`drain`] that read that id finds it changed and sends nothing,
/// and a choice made meanwhile is kept under an id no sign-in will have.
pub fn retire_sign_in(state: &crate::AppState) {
    clear(&state.data_dir);
    if let Err(e) = state.update_settings(|s| s.sign_in_id = None) {
        eprintln!("[echoledger] forgetting the last sign-in's id: {e}");
    }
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

/// Sends what waits, one key a request, then the turned-down offers; stops at the first failure that may pass (the
/// next config, every 60 s, tries again: a 429 waits there too).
pub async fn drain(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let Some(sign_in) = state.sign_in_id() else { return };
    let Ok(api) = state.api() else { return };
    // The token taken is this sign-in's: a new sign-in retires the id before its token comes (retire_sign_in).
    if state.sign_in_id().as_deref() != Some(sign_in.as_str()) {
        return;
    }
    let sent = send_waiting(&api, &state.data_dir, &sign_in, &state.queue_lock).await;
    if sent.flag_off {
        call_rules::forget(app);
    } else if let Some(rules) = sent.answer
        && state.sign_in_id().as_deref() == Some(sign_in.as_str())
    {
        let _ = call_rules::keep(app, &rules);
    }
}

/// What a run of [`send_waiting`] came to: the last answer, and whether the flag is off.
#[derive(Debug, Default)]
pub struct SentWaiting {
    pub answer: Option<CallRules>,
    pub flag_off: bool,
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
            Sent::Wait => return out,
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
            Sent::Wait => return out,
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
    /// much), not offered here before, not turned down on any device, and with no rule for it yet.
    pub fn count(&mut self, rules: &CallRules, caller_name: Option<&str>, source_app: &str, choice: CallChoice) -> Option<RuleOffer> {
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
        if count < OFFER_AFTER || self.offered.contains(&key) {
            return None;
        }
        let name = caller_name.and_then(name_key).map(|_| call_rules::clean_name(caller_name.unwrap_or_default()));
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
        assert_eq!(read(Some(&json!({}))), Some(AccountPrefs { hint_seen: false, always_offered: false, streak: None, hide_live_words: true }));
        assert_eq!(read(None), None);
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
        assert_eq!(offers.count(&none, Some("Ahmed Khan"), "whatsapp", CallChoice::Audio), None, "once is not yet");
        let offer = offers.count(&none, Some(" ahmed   KHAN"), "zoom", CallChoice::Audio).expect("the second same choice for Ahmed");
        assert_eq!(offer.rule(), json!({"kind": "contact", "name": "ahmed KHAN", "action": "always_audio"}));
        assert_eq!(offer.declined(), json!({"kind": "contact", "name": "ahmed KHAN"}));
        assert_eq!(offers.count(&none, Some("Ahmed Khan"), "zoom", CallChoice::Audio), None, "never twice here");
        // Without a caller, its app; a different choice starts the count again; Delete never offers.
        assert_eq!(offers.count(&none, None, "zoom", CallChoice::Transcribe), None);
        assert_eq!(offers.count(&none, None, "zoom", CallChoice::Audio), None);
        let app = offers.count(&none, None, "zoom", CallChoice::Audio).expect("Zoom twice the same");
        assert_eq!(app.rule(), json!({"kind": "source", "source_app": "zoom", "action": "always_audio"}));
        let mut deletes = Offers::default();
        deletes.count(&none, Some("Sara"), "zoom", CallChoice::Delete);
        assert_eq!(deletes.count(&none, Some("Sara"), "zoom", CallChoice::Delete), None);
    }

    #[test]
    fn no_offer_for_one_turned_down_anywhere_or_one_with_a_rule_already() {
        let declined = rules(vec![], vec![json!({"kind": "contact", "number": "+923001234567", "name": "Ahmed  Khan"}), json!({"kind": "source", "source_app": "zoom"})]);
        let mut offers = Offers::default();
        offers.count(&declined, Some("ahmed khan"), "whatsapp", CallChoice::Audio);
        assert_eq!(offers.count(&declined, Some("ahmed khan"), "whatsapp", CallChoice::Audio), None);
        offers.count(&declined, None, "zoom", CallChoice::Audio);
        assert_eq!(offers.count(&declined, None, "zoom", CallChoice::Audio), None);
        let ruled = rules(vec![CallRule { id: "c1".into(), kind: "contact".into(), name: Some("Sara".into()), action: "dont_record".into(), ..CallRule::default() }], vec![]);
        let mut offers = Offers::default();
        offers.count(&ruled, Some("Sara"), "zoom", CallChoice::Transcribe);
        assert_eq!(offers.count(&ruled, Some("Sara"), "zoom", CallChoice::Transcribe), None);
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
        offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe);
        let offer = offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe).expect("offered");
        assert!(offers.unoffer(&offer), "grouped and never seen, or its choice undone");
        assert!(!offers.unoffer(&offer));
        assert_eq!(offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe), Some(offer.clone()), "the next same choice");
        // "Show these offers again" forgets those made here; one turned down still waits for the account's answer.
        offers.offered.clear();
        let declined = rules(vec![], vec![offer.declined()]);
        assert_eq!(offers.count(&declined, Some("Ahmed"), "zoom", CallChoice::Transcribe), None);
        assert_eq!(offers.count(&none, Some("Ahmed"), "zoom", CallChoice::Transcribe), Some(offer));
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

    #[test]
    fn counts_are_kept_for_a_hundred_contacts_and_apps_at_most() {
        let none = rules(vec![], vec![]);
        let mut offers = Offers::default();
        for n in 0..150 {
            offers.count(&none, Some(&format!("Person {n}")), "zoom", CallChoice::Audio);
        }
        assert_eq!(offers.counts.len(), OFFER_COUNTS);
        assert_eq!(offers.counts[0].0, "name:person 50", "the oldest went first");
    }
}
