//! Whose queued work this is (v1.5, docs/API.md "Workspaces, roles and privacy": a recording belongs to the person who
//! made it). `account.json` names the account this computer signs in as and is kept after signing out, until the next
//! sign-in. Everything queued while that account is the one here (recordings waiting for Keep, skipped calls, uploads,
//! screens) carries no owner of its own; a sign-in as someone else first stamps it with the account it was made under, so it
//! never uploads into another person's library or to another server, and waits for that account instead. The usage
//! reports and server deletions still to send are set aside for their account the same way (`held.json`) and come
//! back when it signs in again. A live session's checkpoint (`streaming.json`, API 2.0.0-bx) is stamped as its sign-in
//! ends ([`sign_in_ends`]), and its report, sent once it ends or at the start after a crash, waits for its account the
//! same way; one whose account was not known by then never goes under another account.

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

/// One sign-in on this computer as a token or key was asked for in it: its number (`AppState::sign_in_number`, moved on
/// by every sign-in and sign-out), whether a token is in place (none after a sign-out, while `owner` still names the
/// last account, `account.json` being kept) and its account as far as known then.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct SignIn {
    pub number: u64,
    pub signed_in: bool,
    pub owner: Option<Owner>,
}

impl SignIn {
    /// Whether what was asked for in this sign-in may go on in `now` (pure): never while nobody is signed in (`now` after
    /// a sign-out), else only on a positive match, the same sign-in (nobody signed in or out since), or both accounts
    /// known and the same. An account not known yet is never taken for the one signed in now.
    pub fn same_as(&self, now: &SignIn) -> bool {
        now.signed_in
            && (self.number == now.number
                || matches!((&self.owner, &now.owner), (Some(a), Some(b)) if a.email.is_some() && a.email == b.email && a.server.eq_ignore_ascii_case(&b.server)))
    }
}

/// The sign-ins of this run ([`SignIn`]): the number of the one here, moved on by every sign-in and sign-out (under the
/// queue lock), and the account each one that ended was by its end, the newest 16.
#[derive(Default)]
pub struct SignIns {
    number: std::sync::atomic::AtomicU64,
    ended: std::sync::Mutex<Vec<(u64, Option<Owner>)>>,
}

impl SignIns {
    pub fn number(&self) -> u64 {
        self.number.load(Ordering::SeqCst)
    }

    /// The sign-in here ends as `ended_as`, the account it was: read before the next one hands the queue over and
    /// remembers its own, so it is never taken for the next one's.
    pub fn end(&self, ended_as: Option<Owner>) {
        let mut ended = self.ended.lock().unwrap_or_else(|p| p.into_inner());
        ended.push((self.number(), ended_as));
        let over = ended.len().saturating_sub(16);
        ended.drain(..over);
        self.number.fetch_add(1, Ordering::SeqCst);
    }

    /// The account sign-in `number` was as it ended (as far as known then); none while it is the one here.
    pub fn ended_as(&self, number: u64) -> Option<Owner> {
        self.ended.lock().unwrap_or_else(|p| p.into_inner()).iter().rev().find(|(n, _)| *n == number).and_then(|(_, owner)| owner.clone())
    }
}

/// Whose the usage of a run granted in sign-in `asked` is, while `now` is the sign-in here (pure): its own account when
/// known; once that sign-in has ended, the account it was by its end (`ended_as`) when that is known; else what is known
/// (the server alone, or nothing). With whether its sign-in has ended: an account not known after that waits, never
/// sent under the one signed in now (`net::uploader::finish_report`).
pub fn whose(asked: &SignIn, now: &SignIn, ended_as: Option<&Owner>) -> (Option<Owner>, bool) {
    let known = |o: Option<&Owner>| o.filter(|o| o.email.is_some()).cloned();
    let ended = asked.number != now.number;
    let owner = known(asked.owner.as_ref()).or_else(|| if ended { known(ended_as) } else { None }).or_else(|| asked.owner.clone());
    (owner, ended)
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
    /// Usage of a live session whose account was not known when someone else signed in ([`hold_unknown`]): only its
    /// server is known, so it goes back to a server without accounts only, never to an account of the server.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    unknown: bool,
}

impl Held {
    /// The work set aside for `owner`, made empty when there is none yet.
    fn bucket(&mut self, owner: &Owner) -> &mut HeldWork {
        self.bucket_of(owner, false)
    }

    /// The work set aside for `owner`, or with `unknown` for an account of its server not known ([`hold_unknown`]).
    fn bucket_of(&mut self, owner: &Owner, unknown: bool) -> &mut HeldWork {
        let at = match self.accounts.iter().position(|w| w.owner == *owner && w.unknown == unknown) {
            Some(at) => at,
            None => {
                self.accounts.push(HeldWork { owner: owner.clone(), usage: Vec::new(), discards: Vec::new(), ends: Vec::new(), unknown });
                self.accounts.len() - 1
            }
        };
        &mut self.accounts[at]
    }

    /// Whether `incoming` signing in takes this work back: its account's, and work of an account not known only on a
    /// server the server itself said has no accounts (`read`: it answered who `incoming` is). An account that could not
    /// be read is not taken for none: that work waits until it is ([`learn`]).
    fn comes_back(work: &HeldWork, incoming: &Owner, read: bool) -> bool {
        work.owner.may_upload_as(incoming) && !(work.unknown && (incoming.email.is_some() || !read))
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

/// The sign-in here ends (a sign-out, or any sign-in that replaces it; the caller holds the queue lock, before the account
/// or the token changes): every live session still streaming whose account was not known (its checkpoint names none, or
/// only the server) is `outgoing`'s, the account this sign-in was, when its email is known by now; else it is marked as
/// not known, so its report waits ([`hold_unknown`]) instead of going under whichever account of the server comes next.
/// With that account never read, the usage reports queued in it wait the same way.
pub fn sign_in_ends(data_dir: &Path, outgoing: Option<&Owner>) -> AppResult<()> {
    let known = outgoing.filter(|o| o.email.is_some());
    if known.is_none()
        && let Some(server) = outgoing
    {
        let usage_path = paths::usage(data_dir);
        let mut usage = UsageQueue::load(&usage_path);
        if !usage.items.is_empty() {
            let mut held = Held::load(data_dir);
            let work = held.bucket_of(server, true);
            for report in usage.items.drain(..) {
                if !work.usage.iter().any(|r| r.report_id == report.report_id) {
                    work.usage.push(report);
                }
            }
            held.save(data_dir)?;
            usage.save(&usage_path)?;
        }
    }
    let path = paths::streaming(data_dir);
    let mut streaming = StreamingCheckpoints::load(&path);
    let mut changed = false;
    for checkpoint in streaming.items.values_mut().filter(|c| !c.unknown && c.owner.as_ref().is_none_or(|o| o.email.is_none())) {
        match known {
            Some(owner) => checkpoint.owner = Some(owner.clone()),
            None => {
                checkpoint.unknown = true;
                checkpoint.owner = checkpoint.owner.take().or_else(|| outgoing.cloned());
            }
        }
        changed = true;
    }
    if changed {
        streaming.save(&path)?;
    }
    Ok(())
}

/// This computer is now signed in as `incoming` (the caller holds the queue lock). When that is someone else than
/// `outgoing`, the account here until now, everything without an owner is stamped as `outgoing`'s and its usage
/// reports, server deletions and ends of calls are set aside. Then `incoming`'s own set-aside work comes back, and `incoming` is
/// remembered. `read`: the server answered who `incoming` is (an account, or that it has none), so an `incoming` without
/// an email is a server without accounts, not an account that could not be read. True when the account changed.
pub fn hand_over(data_dir: &Path, outgoing: Option<&Owner>, incoming: &Owner, read: bool) -> AppResult<bool> {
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
    let (mine, others): (Vec<HeldWork>, Vec<HeldWork>) = std::mem::take(&mut held.accounts).into_iter().partition(|w| Held::comes_back(w, incoming, read));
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
    hold_report(data_dir, owner, false, report)
}

/// A usage report of a live session whose account was not known (only `server`'s address) when someone else signed in
/// here: whose it is can't be told, so it never goes with the account signed in now, nor with any later account of that
/// server; it waits for a server without accounts only (the server closes its grant unreported). Once per `report_id`.
/// The caller holds the queue lock.
pub fn hold_unknown(data_dir: &Path, server: &Owner, report: UsageReport) -> AppResult<()> {
    hold_report(data_dir, &Owner { server: server.server.clone(), email: None }, true, report)
}

fn hold_report(data_dir: &Path, owner: &Owner, unknown: bool, report: UsageReport) -> AppResult<()> {
    let usage_path = paths::usage(data_dir);
    let mut usage = UsageQueue::load(&usage_path);
    if usage.items.iter().any(|r| r.report_id == report.report_id) {
        usage.items.retain(|r| r.report_id != report.report_id);
        usage.save(&usage_path)?;
    }
    let mut held = Held::load(data_dir);
    let work = held.bucket_of(owner, unknown);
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
pub async fn learn(state: &crate::AppState, api: &ApiClient, sign_in: u64) -> Result<Option<Owner>, SignedInSince> {
    let server = api.base_url().to_string();
    // Asked for with sign-in `sign_in`'s client: every answer, the one known already too, counts only while that sign-in
    // is still the one here, read under the queue lock a sign-in or sign-out moves it on under.
    {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        if !answer_counts(sign_in, state.sign_in_number()) {
            return Err(SignedInSince);
        }
        let known = current(&state.data_dir, Some(&server));
        if known.as_ref().is_some_and(|o| o.email.is_some()) || state.owner_checked.load(Ordering::SeqCst) {
            return Ok(known);
        }
    }
    let answer = api.account().await;
    let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
    // An answer, or none, that comes after a sign-in or sign-out is not the one here's, and changes nothing (neither the
    // account nor whether it was read).
    if !answer_counts(sign_in, state.sign_in_number()) {
        return Err(SignedInSince);
    }
    let before = current(&state.data_dir, Some(&server));
    let Ok(account) = answer else { return Ok(before) };
    let learned = Owner::new(&server, account.as_ref().map(|a| a.email.as_str()));
    // The server answered: an account, or that it has none (which takes back the usage of an account not known).
    if let Err(e) = hand_over(&state.data_dir, before.as_ref(), &learned, true) {
        eprintln!("[echoledger] remembering the account: {e}");
        return Ok(before);
    }
    // Read, under the lock a sign-in sets it under too, once it is remembered.
    state.owner_checked.store(true, Ordering::SeqCst);
    Ok(Some(learned))
}

/// Someone signed in or out while the account was asked for ([`learn`]).
#[derive(Debug, PartialEq, Eq)]
pub struct SignedInSince;

/// Whether an account read with sign-in `asked`'s client counts with sign-in `now` here (pure): only in the same one.
fn answer_counts(asked: u64, now: u64) -> bool {
    asked == now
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

        assert!(hand_over(dir, Some(&a), &b, true).unwrap(), "another account");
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
        assert!(hand_over(dir, Some(&b), &a, true).unwrap());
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
        keep_checkpoint(dir, report("run-a1"), Some(&a), false, "first-start").unwrap();
        keep_checkpoint(dir, report("run-a2"), None, false, "first-start").unwrap();
        keep_checkpoint(dir, report("run-a3"), None, false, "first-start").unwrap();

        // Sara signs in while they run: the checkpoint without an account is stamped as Ayesha's.
        sign_in_ends(dir, Some(&a)).unwrap();
        assert!(hand_over(dir, Some(&a), &b, true).unwrap());
        let kept = StreamingCheckpoints::load(&paths::streaming(dir));
        assert!(kept.items.values().all(|c| c.owner.as_ref() == Some(&a)), "all three are Ayesha's");
        // Sara's own run streams too.
        keep_checkpoint(dir, report("run-b1"), Some(&b), false, "first-start").unwrap();
        // Ayesha's first run ends after the switch: its report waits for her, never in Sara's queue.
        finish_report(dir, report("run-a1"), Some(&a), Some(&b), true).unwrap();
        // One whose report names no account: the account its checkpoint was stamped with.
        finish_report(dir, report("run-a3"), None, Some(&b), true).unwrap();
        assert!(queued().is_empty(), "nothing of Ayesha's goes with Sara's token: {:?}", queued());
        assert_eq!(held_for(&a), ["run-a1", "run-a3"]);

        // A crash ends the rest; the next start, Sara still signed in, queues each for its own account.
        assert_eq!(recover_checkpoints(dir, "second-start", Some(&b)).unwrap(), 2);
        assert_eq!(queued(), ["run-b1"], "Sara's own run");
        assert_eq!(held_for(&a), ["run-a1", "run-a3", "run-a2"], "Ayesha's waits for her");
        assert!(StreamingCheckpoints::load(&paths::streaming(dir)).items.is_empty());
        // Recovered twice (a report already held): once.
        keep_checkpoint(dir, report("run-a2"), Some(&a), false, "first-start").unwrap();
        recover_checkpoints(dir, "second-start", Some(&b)).unwrap();
        assert_eq!(held_for(&a), ["run-a1", "run-a3", "run-a2"]);

        // Ayesha signs in again: hers come back to be sent; Sara's waits for Sara.
        assert!(hand_over(dir, Some(&b), &a, true).unwrap());
        assert_eq!(queued(), ["run-a1", "run-a3", "run-a2"]);
        assert_eq!(held_for(&b), ["run-b1"]);
        assert!(held_for(&a).is_empty());
    }

    #[test]
    fn a_live_session_granted_before_its_account_was_read_is_the_account_s_signed_in_until_the_switch() {
        // A run whose token was asked for while account.json named only the server: never pinned to "any account of the
        // server", so the end of its sign-in stamps it with the account it ran under, read by then.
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
        keep_checkpoint(dir, report("run-1"), Some(&unknown), false, "first-start").unwrap();
        keep_checkpoint(dir, report("run-2"), Some(&unknown), false, "first-start").unwrap();
        assert_eq!(stamped("run-1"), None);
        // An older file pinned one to the server alone: the switch replaces it as well.
        let path = paths::streaming(dir);
        let mut kept = StreamingCheckpoints::load(&path);
        kept.items.get_mut("run-2").unwrap().owner = Some(unknown.clone());
        kept.save(&path).unwrap();
        // The account is read (Ayesha): the same sign-in, nothing stamped.
        assert!(!hand_over(dir, Some(&unknown), &a, true).unwrap());
        assert_eq!(stamped("run-1"), None);
        // Sara signs in while they run: both are Ayesha's.
        sign_in_ends(dir, Some(&a)).unwrap();
        assert!(hand_over(dir, Some(&a), &b, true).unwrap());
        assert_eq!((stamped("run-1"), stamped("run-2")), (Some(a.clone()), Some(a.clone())));
        // The run's next checkpoint names only the server still: the stamp stays, its account known.
        keep_checkpoint(dir, report("run-1"), Some(&unknown), true, "first-start").unwrap();
        assert_eq!(stamped("run-1"), Some(a.clone()));
        assert!(!StreamingCheckpoints::load(&path).items["run-1"].unknown);
        // It ends: its checkpoint's account, not the server alone (which Sara's token would have sent).
        finish_report(dir, report("run-1"), Some(&unknown), Some(&b), true).unwrap();
        // The other one a crash ends: Ayesha's too.
        assert_eq!(recover_checkpoints(dir, "second-start", Some(&b)).unwrap(), 1);
        assert!(queued().is_empty(), "nothing goes with Sara's token: {:?}", queued());
        assert_eq!(held_for(&a), ["run-1", "run-2"]);
        // A run with no checkpoint and only its server known still goes to that server alone, never another's.
        finish_report(dir, report("run-3"), Some(&Owner::new("https://other.example.test", None)), Some(&b), false).unwrap();
        assert_eq!(held_for(&Owner::new("https://other.example.test", None)), ["run-3"]);
    }

    #[test]
    fn what_was_asked_for_in_one_sign_in_goes_on_only_in_the_same_one_or_the_same_known_account() {
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let unknown = Owner::new(SERVER, None);
        let at = |number, owner: Option<&Owner>| SignIn { number, signed_in: true, owner: owner.cloned() };
        // The same sign-in: what was learnt since (its account read) is the same one.
        assert!(at(3, Some(&unknown)).same_as(&at(3, Some(&a))));
        assert!(at(3, None).same_as(&at(3, None)));
        // Another sign-in: only both accounts known and the same.
        assert!(at(3, Some(&a)).same_as(&at(4, Some(&Owner::new("https://ledger.example.test/", Some("AYESHA@example.test"))))));
        assert!(!at(3, Some(&a)).same_as(&at(4, Some(&b))));
        assert!(!at(3, Some(&unknown)).same_as(&at(4, Some(&a))), "an account not known is never the one signed in now");
        assert!(!at(3, Some(&a)).same_as(&at(4, Some(&unknown))));
        assert!(!at(3, Some(&unknown)).same_as(&at(4, Some(&unknown))));
        assert!(!at(3, None).same_as(&at(4, None)));
        assert!(!at(3, Some(&a)).same_as(&at(4, Some(&Owner::new("https://other.example.test", Some("ayesha@example.test"))))), "another server");
        // Signed out (no token; account.json still names the account): nothing matches, by number or by email.
        let out = |number, owner: Option<&Owner>| SignIn { number, signed_in: false, owner: owner.cloned() };
        assert!(!at(3, Some(&a)).same_as(&out(4, Some(&a))), "a token in flight across a sign-out");
        assert!(!at(3, Some(&a)).same_as(&out(3, Some(&a))));
        assert!(!at(3, None).same_as(&out(3, None)));

        // Whose a run's usage is, and whether its sign-in has ended.
        assert_eq!(whose(&at(3, Some(&a)), &at(4, Some(&b)), None), (Some(a.clone()), true), "its own account, known");
        assert_eq!(whose(&at(3, Some(&unknown)), &at(3, Some(&a)), None), (Some(unknown.clone()), false), "the same sign-in: the one here");
        assert_eq!(whose(&at(3, Some(&unknown)), &at(4, Some(&b)), Some(&a)), (Some(a.clone()), true), "read by the end of its sign-in");
        assert_eq!(whose(&at(3, Some(&unknown)), &at(4, Some(&b)), Some(&unknown)), (Some(unknown.clone()), true), "never read");
        assert_eq!(whose(&at(3, Some(&unknown)), &at(4, None), None), (Some(unknown.clone()), true), "signed out since");
    }

    #[test]
    fn a_live_session_whose_account_was_never_read_waits_after_a_switch_instead_of_going_under_the_next_account() {
        // An account not known is never taken for the one signed in after a switch: its usage waits with only its server
        // known, for a server without accounts alone, never for an account of the server.
        use crate::net::uploader::{StreamingCheckpoints, finish_report, keep_checkpoint, recover_checkpoints};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let c = Owner::new(SERVER, Some("omar@example.test"));
        let queued = || UsageQueue::load(&paths::usage(dir)).items.into_iter().map(|r| r.report_id).collect::<Vec<_>>();
        let waiting = || Held::load(dir).accounts.into_iter().filter(|w| w.unknown).flat_map(|w| w.usage.into_iter().map(|r| r.report_id)).collect::<Vec<_>>();
        unknown.save(dir).unwrap();
        // While nobody signed in or out, a run whose account was not read is the one here's.
        finish_report(dir, report("ended"), Some(&unknown), Some(&unknown), false).unwrap();
        assert_eq!(queued(), ["ended"]);
        // Two runs stream; the account is never read before Sara signs in.
        keep_checkpoint(dir, report("run-1"), Some(&unknown), false, "first-start").unwrap();
        keep_checkpoint(dir, report("run-2"), Some(&unknown), false, "first-start").unwrap();
        sign_in_ends(dir, Some(&unknown)).unwrap();
        assert!(!hand_over(dir, Some(&unknown), &b, true).unwrap());
        assert!(queued().is_empty(), "the report queued in it waits: {:?}", queued());
        let kept = StreamingCheckpoints::load(&paths::streaming(dir));
        assert!(kept.items.values().all(|c| c.unknown && c.owner.as_ref() == Some(&unknown)), "marked as not known");
        // Its next checkpoint, after the switch, keeps the mark.
        keep_checkpoint(dir, report("run-1"), Some(&unknown), true, "first-start").unwrap();
        assert!(StreamingCheckpoints::load(&paths::streaming(dir)).items["run-1"].unknown);
        // One ends under Sara, one granted before the switch ends before its first checkpoint, a crash ends the last.
        finish_report(dir, report("run-1"), Some(&unknown), Some(&b), true).unwrap();
        finish_report(dir, report("no-checkpoint"), Some(&unknown), Some(&b), true).unwrap();
        assert_eq!(recover_checkpoints(dir, "second-start", Some(&b)).unwrap(), 1);
        assert!(queued().is_empty(), "nothing goes with Sara's token: {:?}", queued());
        assert_eq!(waiting(), ["ended", "run-1", "no-checkpoint", "run-2"]);
        // Another account of the server signing in, or Sara again, takes none of it.
        sign_in_ends(dir, Some(&b)).unwrap();
        assert!(hand_over(dir, Some(&b), &c, true).unwrap());
        sign_in_ends(dir, Some(&c)).unwrap();
        assert!(hand_over(dir, Some(&c), &b, true).unwrap());
        assert!(queued().is_empty(), "{:?}", queued());
        assert_eq!(waiting(), ["ended", "run-1", "no-checkpoint", "run-2"]);
        // Only the server without accounts it may have been takes it back.
        hand_over(dir, Some(&b), &unknown, true).unwrap();
        assert_eq!(queued(), ["ended", "run-1", "no-checkpoint", "run-2"]);
        assert!(waiting().is_empty());
    }

    #[test]
    fn usage_of_an_account_not_known_goes_back_only_once_the_server_said_it_has_no_accounts() {
        // An account that could not be read is not a server without accounts: the usage of an account not known waits
        // until the server has answered (`learn`), and goes back only when it answered that it has none.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let queued = || UsageQueue::load(&paths::usage(dir)).items.into_iter().map(|r| r.report_id).collect::<Vec<_>>();
        let waiting = || Held::load(dir).accounts.into_iter().filter(|w| w.unknown).flat_map(|w| w.usage.into_iter().map(|r| r.report_id)).collect::<Vec<_>>();
        b.save(dir).unwrap();
        hold_unknown(dir, &unknown, report("u1")).unwrap();
        // A sign-in whose account could not be read (the server did not answer): names the server alone, but waits.
        hand_over(dir, Some(&b), &unknown, false).unwrap();
        assert!(queued().is_empty(), "{:?}", queued());
        assert_eq!(waiting(), ["u1"]);
        // The server answers later with an account: still not that account's.
        hand_over(dir, Some(&unknown), &b, true).unwrap();
        assert_eq!(waiting(), ["u1"]);
        // It answers that it has no accounts: back to be sent.
        hand_over(dir, Some(&b), &unknown, true).unwrap();
        assert_eq!(queued(), ["u1"]);
        assert!(waiting().is_empty());
        // In the app: a sign-in passes whether the server answered; `learn` hands over only once it has.
        let code = include_str!("owner.rs");
        let learn = &code[code.find("pub async fn learn(").unwrap()..code.find("#[cfg(test)]").unwrap()];
        assert!(learn.find("let Ok(account) = answer else { return Ok(before) };") < learn.find("hand_over(&state.data_dir, before.as_ref(), &learned, true)"), "{learn}");
    }

    #[test]
    fn an_account_answer_that_comes_after_a_sign_in_or_sign_out_changes_nothing() {
        // Security review: the account is asked for with one sign-in's client; every return of `learn` (the account known
        // already, the server not answering, its answer) counts only while that sign-in is still the one here, checked
        // under the queue lock, before the account is remembered or counted as read.
        assert!(answer_counts(4, 4));
        assert!(!answer_counts(4, 5), "signed in or out while it was asked");
        let code = include_str!("owner.rs");
        let learn = &code[code.find("pub async fn learn(").unwrap()..code.find("/// Someone signed in or out while the account was asked for").unwrap()];
        let at = |from: usize, needle: &str| from + learn[from..].find(needle).unwrap_or_else(|| panic!("{needle}: {learn}"));
        let check = "if !answer_counts(sign_in, state.sign_in_number()) {\n";
        assert_eq!(learn.matches(check).count(), 2, "{learn}");
        assert_eq!(learn.matches("return Err(SignedInSince);").count(), 2, "{learn}");
        // Before the question: the lock, the check, then the account known already.
        let lock = at(0, "let _guard = state.queue_lock.lock()");
        let first = at(lock, check);
        let early = at(first, "return Ok(known);");
        let asked = at(early, "let answer = api.account().await;");
        assert!(learn[lock..asked].contains("\n    }\n"), "the first lock is let go before the question: {learn}");
        assert_eq!(learn.matches(".await").count(), 1, "nothing else waits: {learn}");
        // After it: the lock again, the check, and only then the server not answering, the hand-over and "read".
        let relock = at(asked, "let _guard = state.queue_lock.lock()");
        let second = at(relock, check);
        let failed = at(second, "let Ok(account) = answer else { return Ok(before) };");
        let handed = at(failed, "hand_over(&state.data_dir, before.as_ref(), &learned, true)");
        let read = at(handed, "state.owner_checked.store(true, Ordering::SeqCst);");
        assert!(read > handed && learn[..second].matches("return Ok(").count() == 1, "{learn}");
        assert_eq!(learn.matches("owner_checked.store(").count(), 1, "{learn}");
        // The upload worker asks with the client and its sign-in's number read together, and ends its round on a
        // stale answer.
        let actions = include_str!("actions.rs");
        let cycle = &actions[actions.find("let Ok((api, sign_in)) = state.api_signed_in() else { return };").expect("read together")..];
        assert!(cycle.contains("let Ok(learned) = crate::owner::learn(&state, &api, sign_in.number).await else { return };"));
    }

    #[test]
    fn a_stamping_that_failed_at_a_sign_out_is_done_by_the_next_sign_in_before_it_is_accepted() {
        // The sign-out clears its token whatever happens; account.json still names the account, so the next sign-in
        // stamps the same live sessions as that account, and stops if it can't.
        use crate::net::uploader::{StreamingCheckpoints, keep_checkpoint};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        a.save(dir).unwrap();
        keep_checkpoint(dir, report("run-1"), None, false, "first-start").unwrap();
        let stamped = || StreamingCheckpoints::load(&paths::streaming(dir)).items.get("run-1").and_then(|c| c.owner.clone());
        // The file can't be written (its next copy is in the way): the sign-out's stamping fails, nothing changed.
        let blocked = paths::streaming(dir).with_extension("json.tmp");
        std::fs::create_dir(&blocked).unwrap();
        assert!(sign_in_ends(dir, current(dir, Some(SERVER)).as_ref()).is_err());
        assert_eq!(stamped(), None);
        // The next sign-in stamps first, as the account still named: Ayesha's.
        std::fs::remove_dir(&blocked).unwrap();
        sign_in_ends(dir, current(dir, Some(SERVER)).as_ref()).unwrap();
        assert_eq!(stamped(), Some(a.clone()));
        // Again changes nothing.
        sign_in_ends(dir, Some(&Owner::new(SERVER, Some("sara@example.test")))).unwrap();
        assert_eq!(stamped(), Some(a));
    }

    #[test]
    fn a_sign_in_ends_as_the_account_it_was_never_as_the_next_one() {
        // Security review: Ayesha's sign-in ends as Sara signs in straight after; it is recorded as Ayesha's (read
        // before the hand-over remembers Sara), never as Sara's.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        a.save(dir).unwrap();
        let sign_ins = SignIns::default();
        let ayesha_s = sign_ins.number();
        assert_eq!(sign_ins.ended_as(ayesha_s), None, "the one here has not ended");
        // As adopt_registration does: the account before is read, the queue handed over, then the sign-in ends as it.
        let outgoing = current(dir, Some(SERVER));
        assert!(hand_over(dir, outgoing.as_ref(), &b, true).unwrap());
        assert_eq!(current(dir, Some(SERVER)), Some(b.clone()), "account.json names Sara by now");
        sign_ins.end(outgoing.clone());
        assert_eq!(sign_ins.ended_as(ayesha_s), Some(a.clone()));
        assert_ne!(sign_ins.ended_as(ayesha_s), Some(b.clone()));
        assert_eq!(sign_ins.number(), ayesha_s + 1);
        // A sign-in whose account was never read ends as that: unknown, never the next account.
        let unknown = sign_ins.number();
        sign_ins.end(Some(Owner::new(SERVER, None)));
        assert_eq!(sign_ins.ended_as(unknown), Some(Owner::new(SERVER, None)));
        // A usage report of Ayesha's sign-in, read only with the server's address, is hers.
        let asked = SignIn { number: ayesha_s, signed_in: true, owner: Some(Owner::new(SERVER, None)) };
        let now = SignIn { number: sign_ins.number(), signed_in: true, owner: Some(b.clone()) };
        assert_eq!(whose(&asked, &now, sign_ins.ended_as(ayesha_s).as_ref()), (Some(a), true));
        // Only the newest 16 are kept.
        (0..20).for_each(|_| sign_ins.end(None));
        assert_eq!(sign_ins.ended_as(ayesha_s), None);
        // In the app: the account before is read before the hand-over and passed as it ends; a sign-out passes the
        // account here.
        let commands = include_str!("commands.rs");
        let adopt = &commands[commands.find("async fn adopt_registration(").unwrap()..];
        let adopt = &adopt[..adopt.find("\n}\n").unwrap()];
        let read = adopt.find("let outgoing = state.owner();").unwrap();
        let handed = adopt.find("crate::owner::hand_over(&state.data_dir, outgoing.as_ref(), &incoming, read)").unwrap();
        let ended = adopt.find("state.end_sign_in(outgoing.clone());").expect("ended as the account before");
        assert!(read < handed && handed < ended, "{adopt}");
        let unpair = &commands[commands.find("pub async fn unpair(").unwrap()..];
        let unpair = &unpair[..unpair.find("\n}\n").unwrap()];
        assert!(unpair.contains("state.end_sign_in(outgoing);"), "{unpair}");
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

        assert!(!hand_over(dir, Some(&a), &Owner::new("https://ledger.example.test/", Some("AYESHA@example.test")), true).unwrap());
        assert_eq!(UploadQueue::load(&paths::uploads(dir)).items[0].owner, None);
        assert_eq!(UsageQueue::load(&paths::usage(dir)).items.len(), 1);
        // A first sign-in, and an install from before v1.5 whose account was not known, keep the queue as it is.
        assert!(!hand_over(dir, None, &a, true).unwrap());
        assert!(!hand_over(dir, Some(&Owner::new(SERVER, None)), &a, true).unwrap());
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
        hand_over(dir, Some(&b), &a, true).unwrap();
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
        assert!(hand_over(dir, Some(&a), &b, true).unwrap());
        assert!(sessions().is_empty());
        // A call Ayesha made that ended while Sara is signed in waits for Ayesha too; Sara's own goes now.
        hold_end(dir, &a, end("A-LATER")).unwrap();
        hold_end(dir, &a, end("A-LATER")).unwrap();
        let mut ends = EndQueue::load(&paths::ends(dir));
        ends.push(end("B-OWN"));
        ends.save(&paths::ends(dir)).unwrap();
        assert_eq!(sessions(), ["B-OWN"]);

        // Ayesha back: both of hers come back once; Sara's waits for Sara.
        assert!(hand_over(dir, Some(&b), &a, true).unwrap());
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

        hand_over(dir, Some(&a), &Owner::new("https://other.example.test", None), true).unwrap();
        let kept = PendingStore::load(&paths::pending(dir)).items[0].to_upload();
        assert_eq!(kept.owner.as_ref(), Some(&a), "Keep carries the owner into the upload queue");
        assert_eq!(SkippedStore::load(&paths::skipped(dir)).items[0].decision.owner.as_ref(), Some(&a));
    }
}
