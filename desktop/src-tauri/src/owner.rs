//! Whose queued work this is (v1.5, docs/API.md "Workspaces, roles and privacy": a recording belongs to the person who
//! made it). `account.json` names the account this computer signs in as and is kept after signing out, until the next
//! sign-in. Everything queued while that account is the one here (recordings waiting for Keep, skipped calls, uploads,
//! screens) carries no owner of its own; a sign-in as someone else first stamps it with the account it was made under, so it
//! never uploads into another person's library or to another server, and waits for that account instead. The usage
//! reports and server deletions still to send are set aside for their account the same way (`held.json`) and come
//! back when it signs in again. A live session's checkpoint (`streaming.json`, API 2.0.0-bx) is stamped too, and its
//! report, sent once it ends or at the start after a crash, waits for its account the same way.

use std::path::Path;
use std::sync::atomic::Ordering;

use serde::{Deserialize, Serialize};

use crate::error::AppResult;
use crate::net::api::ApiClient;
use crate::net::models::UsageReport;
use crate::net::sync::paths;
use crate::net::uploader::{CallEnd, DiscardQueue, EndQueue, StreamingCheckpoints, UploadQueue, UsageQueue};
use crate::pending::PendingStore;
use crate::screens::store::ScreenStore;
use crate::skipped::SkippedStore;

/// An account on a server. A server without accounts (older than v1.5) has no email: the server is all that is known.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct Owner {
    /// The server's base URL, without a trailing slash.
    pub server: String,
    /// The account's email in lower case.
    #[serde(default)]
    pub email: Option<String>,
}

impl Owner {
    pub fn new(server: &str, email: Option<&str>) -> Self {
        let email = email.map(|e| e.trim().to_lowercase()).filter(|e| !e.is_empty());
        Self { server: server.trim().trim_end_matches('/').to_string(), email }
    }

    /// Whether what was made under this account may upload while `current` is signed in: the same server, and the
    /// same account when this one's is known. A known account never uploads while the signed-in one is unknown.
    pub fn may_upload_as(&self, current: &Owner) -> bool {
        self.server.eq_ignore_ascii_case(&current.server)
            && match (&self.email, &current.email) {
                (None, _) => true,
                (Some(mine), Some(theirs)) => mine == theirs,
                (Some(_), None) => false,
            }
    }

    /// The account as the app names it: the email, else the server's address.
    pub fn label(&self) -> String {
        self.email.clone().unwrap_or_else(|| self.server.trim_start_matches("https://").trim_start_matches("http://").to_string())
    }

    /// The account in `account.json`; none before the first sign-in (or from an install older than v1.5).
    pub fn load(data_dir: &Path) -> Option<Self> {
        let bytes = std::fs::read(paths::account(data_dir)).ok()?;
        serde_json::from_slice::<Self>(&bytes).ok().filter(|o| !o.server.is_empty())
    }

    pub fn save(&self, data_dir: &Path) -> AppResult<()> {
        let path = paths::account(data_dir);
        let tmp = path.with_extension("json.tmp");
        std::fs::write(&tmp, serde_json::to_vec_pretty(self)?)?;
        std::fs::rename(tmp, path)?;
        Ok(())
    }
}

/// Whose work without an owner is now: the account in `account.json`, else the server this computer was signed in to
/// (an install from before v1.5 that has not read its account yet).
pub fn current(data_dir: &Path, server_url: Option<&str>) -> Option<Owner> {
    Owner::load(data_dir).or_else(|| server_url.filter(|s| !s.trim().is_empty()).map(|s| Owner::new(s, None)))
}

/// Whether a queued item (its `owner`, none = the current account's) may upload while `current` is signed in.
pub fn may_upload(owner: Option<&Owner>, current: Option<&Owner>) -> bool {
    owner.is_none_or(|o| current.is_some_and(|c| o.may_upload_as(c)))
}

/// The account a queued item waits for, when it is not the one signed in now.
pub fn held_for(owner: Option<&Owner>, current: Option<&Owner>) -> Option<String> {
    if may_upload(owner, current) { None } else { owner.map(Owner::label) }
}

/// `held.json`: what each other account still has to send.
#[derive(Default, Serialize, Deserialize)]
struct Held {
    #[serde(default)]
    accounts: Vec<HeldWork>,
}

#[derive(Serialize, Deserialize)]
struct HeldWork {
    owner: Owner,
    #[serde(default)]
    usage: Vec<UsageReport>,
    #[serde(default)]
    discards: Vec<String>,
    /// Ends of calls to send (contract 2.0.0-z), one per session.
    #[serde(default)]
    ends: Vec<CallEnd>,
}

impl Held {
    /// The work set aside for `owner`, made empty when there is none yet.
    fn bucket(&mut self, owner: &Owner) -> &mut HeldWork {
        let at = match self.accounts.iter().position(|w| w.owner == *owner) {
            Some(at) => at,
            None => {
                self.accounts.push(HeldWork { owner: owner.clone(), usage: Vec::new(), discards: Vec::new(), ends: Vec::new() });
                self.accounts.len() - 1
            }
        };
        &mut self.accounts[at]
    }

    fn load(data_dir: &Path) -> Self {
        std::fs::read(paths::held(data_dir)).ok().and_then(|b| serde_json::from_slice(&b).ok()).unwrap_or_default()
    }

    fn save(&self, data_dir: &Path) -> AppResult<()> {
        let path = paths::held(data_dir);
        if self.accounts.is_empty() {
            return match std::fs::remove_file(&path) {
                Err(e) if e.kind() != std::io::ErrorKind::NotFound => Err(e.into()),
                _ => Ok(()),
            };
        }
        let tmp = path.with_extension("json.tmp");
        std::fs::write(&tmp, serde_json::to_vec_pretty(self)?)?;
        std::fs::rename(tmp, path)?;
        Ok(())
    }
}

/// Stamps every item without an owner as `owner`'s; true when one was.
fn stamp<'a>(owners: impl Iterator<Item = &'a mut Option<Owner>>, owner: &Owner) -> bool {
    let mut changed = false;
    for slot in owners.filter(|slot| slot.is_none()) {
        *slot = Some(owner.clone());
        changed = true;
    }
    changed
}

/// [`stamp`], and with `owner`'s email known, also every item that names only `owner`'s server (made while the account
/// here was not read yet): it is `owner`'s, never left to go under whichever account of the server signs in next. True
/// when one changed.
fn stamp_known<'a>(owners: impl Iterator<Item = &'a mut Option<Owner>>, owner: &Owner) -> bool {
    let mut changed = false;
    for slot in owners {
        let unknown = match slot {
            None => true,
            Some(o) => o.email.is_none() && owner.email.is_some() && o.server.eq_ignore_ascii_case(&owner.server),
        };
        if unknown {
            *slot = Some(owner.clone());
            changed = true;
        }
    }
    changed
}

/// This computer is now signed in as `incoming` (the caller holds the queue lock). When that is someone else than
/// `outgoing`, the account here until now, everything without an owner is stamped as `outgoing`'s and its usage
/// reports, server deletions and ends of calls are set aside. Then `incoming`'s own set-aside work comes back, and `incoming` is
/// remembered. True when the account changed.
pub fn hand_over(data_dir: &Path, outgoing: Option<&Owner>, incoming: &Owner) -> AppResult<bool> {
    let usage_path = paths::usage(data_dir);
    let discards_path = paths::discards(data_dir);
    let ends_path = paths::ends(data_dir);
    let mut usage = UsageQueue::load(&usage_path);
    let mut discards = DiscardQueue::load(&discards_path);
    let mut ends = EndQueue::load(&ends_path);
    let mut held = Held::load(data_dir);
    let someone_else = outgoing.filter(|o| !o.may_upload_as(incoming));
    if let Some(outgoing) = someone_else {
        let uploads_path = paths::uploads(data_dir);
        let mut uploads = UploadQueue::load(&uploads_path);
        if stamp(uploads.items.iter_mut().map(|i| &mut i.owner), outgoing) {
            uploads.save(&uploads_path)?;
        }
        let pending_path = paths::pending(data_dir);
        let mut pending = PendingStore::load(&pending_path);
        if stamp(pending.items.iter_mut().map(|d| &mut d.owner), outgoing) {
            pending.save(&pending_path)?;
        }
        let skipped_path = paths::skipped(data_dir);
        let mut skipped = SkippedStore::load(&skipped_path);
        if stamp(skipped.items.iter_mut().map(|c| &mut c.decision.owner), outgoing) {
            skipped.save(&skipped_path)?;
        }
        // A live session still streaming, or one a crash ended, is the account's it was granted to: one that names only
        // this server (its account not read then) is that account's too, now that it is known.
        let streaming_path = paths::streaming(data_dir);
        let mut streaming = StreamingCheckpoints::load(&streaming_path);
        if stamp_known(streaming.items.values_mut().map(|c| &mut c.owner), outgoing) {
            streaming.save(&streaming_path)?;
        }
        let screens = ScreenStore::in_dir(data_dir);
        screens.stamp(outgoing)?;
        screens.welcome_back(incoming, chrono::Utc::now())?;
        if !usage.items.is_empty() || !discards.items.is_empty() || !ends.items.is_empty() {
            let work = held.bucket(outgoing);
            work.usage.append(&mut usage.items);
            for id in discards.items.drain(..) {
                if !work.discards.contains(&id) {
                    work.discards.push(id);
                }
            }
            for end in ends.items.drain(..) {
                hold_one_end(work, end);
            }
        }
    }
    let (mine, others): (Vec<HeldWork>, Vec<HeldWork>) = std::mem::take(&mut held.accounts).into_iter().partition(|w| w.owner.may_upload_as(incoming));
    held.accounts = others;
    for work in mine {
        work.usage.into_iter().for_each(|r| usage.push(r));
        work.discards.into_iter().for_each(|id| discards.push(id));
        work.ends.into_iter().for_each(|end| ends.push(end));
    }
    usage.save(&usage_path)?;
    discards.save(&discards_path)?;
    ends.save(&ends_path)?;
    held.save(data_dir)?;
    incoming.save(data_dir)?;
    Ok(someone_else.is_some())
}

/// A server session of `owner`'s to delete while another account is signed in here (one of their recordings was
/// discarded): it waits with their other work instead of going with this account's token, which may not delete it.
/// The caller holds the queue lock.
pub fn hold_discard(data_dir: &Path, owner: &Owner, session_id: &str) -> AppResult<()> {
    let discards_path = paths::discards(data_dir);
    let mut discards = DiscardQueue::load(&discards_path);
    if discards.items.iter().any(|id| id == session_id) {
        discards.items.retain(|id| id != session_id);
        discards.save(&discards_path)?;
    }
    let mut held = Held::load(data_dir);
    let work = held.bucket(owner);
    if !session_id.is_empty() && !work.discards.iter().any(|id| id == session_id) {
        work.discards.push(session_id.to_string());
    }
    held.save(data_dir)
}

/// A usage report of `owner`'s while another account is signed in here (API 2.0.0-bx: a live session granted to them
/// that ended after the switch, or that a crash ended and the next start found): it waits with their other work instead
/// of going with this account's token, which would count it as this account's. Once per `report_id`. The caller holds
/// the queue lock.
pub fn hold_usage(data_dir: &Path, owner: &Owner, report: UsageReport) -> AppResult<()> {
    let usage_path = paths::usage(data_dir);
    let mut usage = UsageQueue::load(&usage_path);
    if usage.items.iter().any(|r| r.report_id == report.report_id) {
        usage.items.retain(|r| r.report_id != report.report_id);
        usage.save(&usage_path)?;
    }
    let mut held = Held::load(data_dir);
    let work = held.bucket(owner);
    if !work.usage.iter().any(|r| r.report_id == report.report_id) {
        work.usage.push(report);
    }
    held.save(data_dir)
}

/// The end of a call of `owner`'s while another account is signed in here (contract 2.0.0-z): it waits with their other
/// work instead of going with this account's token, which may not change their session. The caller holds the queue lock.
pub fn hold_end(data_dir: &Path, owner: &Owner, end: CallEnd) -> AppResult<()> {
    let ends_path = paths::ends(data_dir);
    let mut ends = EndQueue::load(&ends_path);
    if ends.items.iter().any(|e| e.session_id == end.session_id) {
        ends.items.retain(|e| e.session_id != end.session_id);
        ends.save(&ends_path)?;
    }
    let mut held = Held::load(data_dir);
    hold_one_end(held.bucket(owner), end);
    held.save(data_dir)
}

/// One end per session, the first kept (the server keeps the first).
fn hold_one_end(work: &mut HeldWork, end: CallEnd) {
    if !end.session_id.is_empty() && !work.ends.iter().any(|e| e.session_id == end.session_id) {
        work.ends.push(end);
    }
}

/// Who this computer is signed in as, read from the server when `account.json` does not say yet: an install from
/// before v1.5, or a sign-in whose account could not be read. Asked again only until the server has answered once
/// this run (an older server answers that it has no accounts).
pub async fn learn(state: &crate::AppState, api: &ApiClient) -> Option<Owner> {
    let server = api.base_url().to_string();
    let known = current(&state.data_dir, Some(&server));
    if known.as_ref().is_some_and(|o| o.email.is_some()) || state.owner_checked.load(Ordering::SeqCst) {
        return known;
    }
    let Ok(account) = api.account().await else { return known };
    state.owner_checked.store(true, Ordering::SeqCst);
    let learned = Owner::new(&server, account.as_ref().map(|a| a.email.as_str()));
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    let before = current(&state.data_dir, Some(&server));
    if let Err(e) = hand_over(&state.data_dir, before.as_ref(), &learned) {
        eprintln!("[echoledger] remembering the account: {e}");
        return before;
    }
    Some(learned)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::net::uploader::PendingUpload;

    const SERVER: &str = "https://ledger.example.test";

    fn upload(dir: &Path, name: &str, owner: Option<Owner>) -> PendingUpload {
        PendingUpload { client_ref: name.into(), dir: dir.join(name), primary: dir.join(name).join("recording.flac"), owner, ..PendingUpload::default() }
    }

    fn report(id: &str) -> UsageReport {
        UsageReport { report_id: id.into(), use_case: "live_captions".into(), provider: "assemblyai".into(), streamed_ms: 60_000, channels: 2, ..UsageReport::default() }
    }

    #[test]
    fn a_recording_uploads_only_for_the_account_and_server_it_was_made_under() {
        let a = Owner::new("https://Ledger.example.test/", Some(" Ayesha@Example.test "));
        assert_eq!(a, Owner { server: "https://Ledger.example.test".into(), email: Some("ayesha@example.test".into()) });
        assert!(a.may_upload_as(&Owner::new(SERVER, Some("ayesha@example.test"))), "the host's case and the email's case do not matter");
        assert!(!a.may_upload_as(&Owner::new(SERVER, Some("sara@example.test"))), "another account");
        assert!(!a.may_upload_as(&Owner::new("https://other.example.test", Some("ayesha@example.test"))), "another server");
        assert!(!a.may_upload_as(&Owner::new(SERVER, None)), "an account not read yet is not taken for this one");
        // An older server has no accounts: only its address is known.
        let old = Owner::new(SERVER, None);
        assert!(old.may_upload_as(&Owner::new(SERVER, Some("sara@example.test"))));
        assert!(!old.may_upload_as(&Owner::new("https://other.example.test", None)));

        assert!(may_upload(None, None), "an item without an owner is the current account's");
        assert!(!may_upload(Some(&a), None));
        assert_eq!(held_for(Some(&a), Some(&Owner::new(SERVER, Some("sara@example.test")))).as_deref(), Some("ayesha@example.test"));
        assert_eq!(held_for(Some(&old), Some(&Owner::new("https://other.example.test", None))).as_deref(), Some("ledger.example.test"));
        assert_eq!(held_for(None, Some(&a)), None);
    }

    #[test]
    fn the_account_is_remembered_and_an_older_install_falls_back_to_its_server() {
        let data = tempfile::tempdir().unwrap();
        assert_eq!(current(data.path(), None), None);
        assert_eq!(current(data.path(), Some(SERVER)), Some(Owner::new(SERVER, None)));
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        a.save(data.path()).unwrap();
        assert_eq!(Owner::load(data.path()), Some(a.clone()));
        assert_eq!(current(data.path(), Some("https://other.example.test")), Some(a), "account.json wins");
    }

    #[test]
    fn signing_in_as_someone_else_keeps_the_queue_for_the_account_that_made_it() {
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        a.save(dir).unwrap();
        let earlier = Owner::new("https://other.example.test", Some("ayesha@example.test"));
        UploadQueue { items: vec![upload(dir, "r1", None), upload(dir, "r2", Some(earlier.clone()))] }.save(&paths::uploads(dir)).unwrap();
        let mut usage = UsageQueue::default();
        usage.push(report("u1"));
        usage.save(&paths::usage(dir)).unwrap();
        let mut discards = DiscardQueue::default();
        discards.push("01JS".into());
        discards.save(&paths::discards(dir)).unwrap();

        let screens = ScreenStore::in_dir(dir);
        let key = crate::screens::store::ScreenKey::from_bytes(&[7; 32]);
        screens.add("r9", &key, b"RIFFa", 1000, 640, 360, "change", chrono::Utc::now()).unwrap();
        screens.link("r9", "01JSESSION").unwrap();

        assert!(hand_over(dir, Some(&a), &b).unwrap(), "another account");
        assert!(screens.due(chrono::Utc::now(), Some(&b)).is_empty(), "A's screens of a recording already sent wait for A too");
        let queue = UploadQueue::load(&paths::uploads(dir));
        assert_eq!(queue.items[0].owner.as_ref(), Some(&a), "made while A was signed in");
        assert_eq!(queue.items[1].owner.as_ref(), Some(&earlier), "an owner already stamped stays");
        assert!(queue.items.iter().all(|i| !may_upload(i.owner.as_ref(), Some(&b))), "nothing of A's goes to B");
        assert!(UsageQueue::load(&paths::usage(dir)).items.is_empty(), "A's usage is not reported as B's");
        assert!(DiscardQueue::load(&paths::discards(dir)).items.is_empty());
        assert_eq!(Owner::load(dir), Some(b.clone()));

        // B's own work stays B's; A signs in again and gets back what was set aside.
        let mut usage = UsageQueue::default();
        usage.push(report("u2"));
        usage.save(&paths::usage(dir)).unwrap();
        assert!(hand_over(dir, Some(&b), &a).unwrap());
        assert_eq!(screens.due(chrono::Utc::now(), Some(&a)).len(), 1);
        let usage: Vec<String> = UsageQueue::load(&paths::usage(dir)).items.into_iter().map(|r| r.report_id).collect();
        assert_eq!(usage, ["u1"]);
        assert_eq!(DiscardQueue::load(&paths::discards(dir)).items, ["01JS"]);
        assert!(may_upload(UploadQueue::load(&paths::uploads(dir)).items[0].owner.as_ref(), Some(&a)));
        let held = Held::load(dir);
        assert_eq!(held.accounts.len(), 1);
        assert_eq!(held.accounts[0].owner, b);
        assert_eq!(held.accounts[0].usage[0].report_id, "u2");
    }

    #[test]
    fn a_live_session_s_usage_stays_with_the_account_it_was_granted_to_across_a_sign_in_and_a_crash() {
        // API 2.0.0-bx: a run's checkpoint and report are its token's account's, never sent under the one signed in later.
        use crate::net::uploader::{StreamingCheckpoints, finish_report, keep_checkpoint, recover_checkpoints};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let queued = || UsageQueue::load(&paths::usage(dir)).items.into_iter().map(|r| r.report_id).collect::<Vec<_>>();
        let held_for = |owner: &Owner| {
            Held::load(dir).accounts.into_iter().find(|w| w.owner == *owner).map(|w| w.usage.into_iter().map(|r| r.report_id).collect::<Vec<_>>()).unwrap_or_default()
        };
        a.save(dir).unwrap();
        // Ayesha's runs stream: one granted with her account known, one whose checkpoint names none (hers, signed in).
        keep_checkpoint(dir, report("run-a1"), Some(&a), "first-start").unwrap();
        keep_checkpoint(dir, report("run-a2"), None, "first-start").unwrap();
        keep_checkpoint(dir, report("run-a3"), None, "first-start").unwrap();

        // Sara signs in while they run: the checkpoint without an account is stamped as Ayesha's.
        assert!(hand_over(dir, Some(&a), &b).unwrap());
        let kept = StreamingCheckpoints::load(&paths::streaming(dir));
        assert!(kept.items.values().all(|c| c.owner.as_ref() == Some(&a)), "all three are Ayesha's");
        // Sara's own run streams too.
        keep_checkpoint(dir, report("run-b1"), Some(&b), "first-start").unwrap();
        // Ayesha's first run ends after the switch: its report waits for her, never in Sara's queue.
        finish_report(dir, report("run-a1"), Some(&a), Some(&b)).unwrap();
        // One whose report names no account: the account its checkpoint was stamped with.
        finish_report(dir, report("run-a3"), None, Some(&b)).unwrap();
        assert!(queued().is_empty(), "nothing of Ayesha's goes with Sara's token: {:?}", queued());
        assert_eq!(held_for(&a), ["run-a1", "run-a3"]);

        // A crash ends the rest; the next start, Sara still signed in, queues each for its own account.
        assert_eq!(recover_checkpoints(dir, "second-start", Some(&b)).unwrap(), 2);
        assert_eq!(queued(), ["run-b1"], "Sara's own run");
        assert_eq!(held_for(&a), ["run-a1", "run-a3", "run-a2"], "Ayesha's waits for her");
        assert!(StreamingCheckpoints::load(&paths::streaming(dir)).items.is_empty());
        // Recovered twice (a report already held): once.
        keep_checkpoint(dir, report("run-a2"), Some(&a), "first-start").unwrap();
        recover_checkpoints(dir, "second-start", Some(&b)).unwrap();
        assert_eq!(held_for(&a), ["run-a1", "run-a3", "run-a2"]);

        // Ayesha signs in again: hers come back to be sent; Sara's waits for Sara.
        assert!(hand_over(dir, Some(&b), &a).unwrap());
        assert_eq!(queued(), ["run-a1", "run-a3", "run-a2"]);
        assert_eq!(held_for(&b), ["run-b1"]);
        assert!(held_for(&a).is_empty());
    }

    #[test]
    fn a_live_session_granted_before_its_account_was_read_is_the_account_s_signed_in_until_the_switch() {
        // A run whose token was asked for while account.json named only the server: never pinned to "any account of the
        // server", so a sign-in as someone else stamps it with the account it ran under.
        use crate::net::uploader::{StreamingCheckpoints, finish_report, keep_checkpoint, pinned, recover_checkpoints};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let queued = || UsageQueue::load(&paths::usage(dir)).items.into_iter().map(|r| r.report_id).collect::<Vec<_>>();
        let held_for = |owner: &Owner| {
            Held::load(dir).accounts.into_iter().find(|w| w.owner == *owner).map(|w| w.usage.into_iter().map(|r| r.report_id).collect::<Vec<_>>()).unwrap_or_default()
        };
        let stamped = |id: &str| StreamingCheckpoints::load(&paths::streaming(dir)).items.get(id).and_then(|c| c.owner.clone());
        assert_eq!(pinned(Some(&unknown)), None, "the server alone pins nothing");
        assert_eq!(pinned(Some(&a)), Some(a.clone()));
        unknown.save(dir).unwrap();
        keep_checkpoint(dir, report("run-1"), Some(&unknown), "first-start").unwrap();
        keep_checkpoint(dir, report("run-2"), Some(&unknown), "first-start").unwrap();
        assert_eq!(stamped("run-1"), None);
        // An older file pinned one to the server alone: the switch replaces it as well.
        let path = paths::streaming(dir);
        let mut kept = StreamingCheckpoints::load(&path);
        kept.items.get_mut("run-2").unwrap().owner = Some(unknown.clone());
        kept.save(&path).unwrap();
        // The account is read (Ayesha): the same one, nothing stamped yet.
        assert!(!hand_over(dir, Some(&unknown), &a).unwrap());
        assert_eq!(stamped("run-1"), None);
        // Sara signs in while they run: both are Ayesha's.
        assert!(hand_over(dir, Some(&a), &b).unwrap());
        assert_eq!((stamped("run-1"), stamped("run-2")), (Some(a.clone()), Some(a.clone())));
        // The run's next checkpoint names only the server still: the stamp stays.
        keep_checkpoint(dir, report("run-1"), Some(&unknown), "first-start").unwrap();
        assert_eq!(stamped("run-1"), Some(a.clone()));
        // It ends: its checkpoint's account, not the server alone (which Sara's token would have sent).
        finish_report(dir, report("run-1"), Some(&unknown), Some(&b)).unwrap();
        // The other one a crash ends: Ayesha's too.
        assert_eq!(recover_checkpoints(dir, "second-start", Some(&b)).unwrap(), 1);
        assert!(queued().is_empty(), "nothing goes with Sara's token: {:?}", queued());
        assert_eq!(held_for(&a), ["run-1", "run-2"]);
        // A run with no checkpoint and only its server known still goes to that server alone, never another's.
        finish_report(dir, report("run-3"), Some(&Owner::new("https://other.example.test", None)), Some(&b)).unwrap();
        assert_eq!(held_for(&Owner::new("https://other.example.test", None)), ["run-3"]);
    }

    #[test]
    fn signing_in_again_as_the_same_account_changes_nothing() {
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        UploadQueue { items: vec![upload(dir, "r1", None)] }.save(&paths::uploads(dir)).unwrap();
        let mut usage = UsageQueue::default();
        usage.push(report("u1"));
        usage.save(&paths::usage(dir)).unwrap();

        assert!(!hand_over(dir, Some(&a), &Owner::new("https://ledger.example.test/", Some("AYESHA@example.test"))).unwrap());
        assert_eq!(UploadQueue::load(&paths::uploads(dir)).items[0].owner, None);
        assert_eq!(UsageQueue::load(&paths::usage(dir)).items.len(), 1);
        // A first sign-in, and an install from before v1.5 whose account was not known, keep the queue as it is.
        assert!(!hand_over(dir, None, &a).unwrap());
        assert!(!hand_over(dir, Some(&Owner::new(SERVER, None)), &a).unwrap());
        assert_eq!(UploadQueue::load(&paths::uploads(dir)).items[0].owner, None);
        assert!(!paths::held(dir).exists(), "nothing set aside");
    }

    #[test]
    fn a_session_of_another_account_s_discarded_recording_waits_for_that_account() {
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let mut discards = DiscardQueue::default();
        discards.push("A-OPEN".into());
        discards.push("B-OWN".into());
        discards.save(&paths::discards(dir)).unwrap();

        hold_discard(dir, &a, "A-OPEN").unwrap();
        assert_eq!(DiscardQueue::load(&paths::discards(dir)).items, ["B-OWN"], "not sent with Sara's token");
        b.save(dir).unwrap();
        hand_over(dir, Some(&b), &a).unwrap();
        let back = DiscardQueue::load(&paths::discards(dir)).items;
        assert!(back.contains(&"A-OPEN".to_string()), "deleted once Ayesha is back: {back:?}");
        assert!(!back.contains(&"B-OWN".to_string()), "Sara's deletion waits for Sara");
    }

    #[test]
    fn the_end_of_another_account_s_call_waits_for_that_account() {
        // Contract 2.0.0-z: an end is sent with its account's token only, as a deletion is.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let end = |session: &str| CallEnd { session_id: session.into(), ended_at: "2026-11-25T09:42:10.000Z".into(), duration_ms: 2_530_000 };
        let sessions = || EndQueue::load(&paths::ends(dir)).items.into_iter().map(|e| e.session_id).collect::<Vec<_>>();
        let mut ends = EndQueue::default();
        ends.push(end("A-QUEUED"));
        ends.save(&paths::ends(dir)).unwrap();

        // Sara signs in: Ayesha's queued end is set aside, not sent with Sara's token.
        a.save(dir).unwrap();
        assert!(hand_over(dir, Some(&a), &b).unwrap());
        assert!(sessions().is_empty());
        // A call Ayesha made that ended while Sara is signed in waits for Ayesha too; Sara's own goes now.
        hold_end(dir, &a, end("A-LATER")).unwrap();
        hold_end(dir, &a, end("A-LATER")).unwrap();
        let mut ends = EndQueue::load(&paths::ends(dir));
        ends.push(end("B-OWN"));
        ends.save(&paths::ends(dir)).unwrap();
        assert_eq!(sessions(), ["B-OWN"]);

        // Ayesha back: both of hers come back once; Sara's waits for Sara.
        assert!(hand_over(dir, Some(&b), &a).unwrap());
        assert_eq!(sessions(), ["A-QUEUED", "A-LATER"]);
        let held = Held::load(dir);
        assert_eq!(held.accounts.len(), 1);
        assert_eq!(held.accounts[0].owner, b);
        assert_eq!(held.accounts[0].ends, [end("B-OWN")]);
    }

    #[test]
    fn waiting_recordings_and_skipped_calls_are_stamped_too() {
        use crate::pending::PendingDecision;
        use crate::skipped::{SkipReason, SkippedCall};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let now = chrono::Utc::now();
        let decision = |name: &str| {
            let folder = dir.join(name);
            PendingDecision::recovered(folder.clone(), folder.join("recording.flac"), folder.join("mic.wav"), folder.join("system.wav"), 3_000, now, now, now)
        };
        PendingStore { items: vec![decision("p1")] }.save(&paths::pending(dir)).unwrap();
        SkippedStore { items: vec![SkippedCall { decision: decision("k1"), reason: SkipReason::TooShort, skipped_at: now }] }.save(&paths::skipped(dir)).unwrap();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));

        hand_over(dir, Some(&a), &Owner::new("https://other.example.test", None)).unwrap();
        let kept = PendingStore::load(&paths::pending(dir)).items[0].to_upload();
        assert_eq!(kept.owner.as_ref(), Some(&a), "Keep carries the owner into the upload queue");
        assert_eq!(SkippedStore::load(&paths::skipped(dir)).items[0].decision.owner.as_ref(), Some(&a));
    }
}
