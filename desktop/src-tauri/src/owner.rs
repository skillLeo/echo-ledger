//! Whose queued work this is (v1.5, docs/API.md "Workspaces, roles and privacy": a recording belongs to the person who
//! made it). `account.json` names the account this computer signs in as and is kept after signing out, until the next
//! sign-in. Everything queued while that account is the one here (recordings waiting for Keep, skipped calls, uploads,
//! screens) carries no owner of its own; a sign-in as someone else first stamps it with the account it was made under, so it
//! never uploads into another person's library or to another server, and waits for that account instead. The usage
//! reports and server deletions still to send are set aside for their account the same way (`held.json`) and come
//! back when it signs in again. A live session's checkpoint (`streaming.json`, API 2.0.0-bx) is stamped as its sign-in
//! ends ([`sign_in_ends`]), and its report, sent once it ends or at the start after a crash, waits for its account the
//! same way; one whose account was not known by then never goes under another account.
//!
//! A sign-in whose account was never read (an install from before v1.5, or a sign-in the server could not tell) names
//! only its server. As it ends, everything it queued is stamped with that server alone: an account of it not known, which
//! never uploads under a later sign-in ([`may_upload`]) and waits until that server says it has no accounts
//! ([`bring_back`]) or the person adds it to an account. Each change of account is done whole or not at all
//! ([`all_or_nothing`]).
//!
//! A recording is bound to the sign-in it starts in ([`RecordingSignIns`]); whose it is is told from that as its
//! decision is stored, under the queue lock ([`recording_owner`]), and written beside its audio for a restart after a
//! crash ([`RecordingOwner`]). A sign-in a crash cut short between keeping its token and handing its queue over is
//! finished at the next start ([`finish_cut_short`]).

use std::path::{Path, PathBuf};
use std::sync::atomic::Ordering;

use serde::{Deserialize, Serialize};

use crate::dictation::rules::History;
use crate::error::AppResult;
use crate::net::api::ApiClient;
use crate::net::models::UsageReport;
use crate::net::sync::paths;
use crate::net::uploader::{CallEnd, DiscardQueue, EndQueue, PurgeSet, StreamingCheckpoints, UploadQueue, UsageQueue};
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
        self.same_server(current)
            && match (&self.email, &current.email) {
                (None, _) => true,
                (Some(mine), Some(theirs)) => mine == theirs,
                (Some(_), None) => false,
            }
    }

    /// Whether the account itself is known (its email), not only its server.
    pub fn is_known(&self) -> bool {
        self.email.is_some()
    }

    /// Its server alone: an account of that server not known.
    fn server_only(&self) -> Self {
        Self { server: self.server.clone(), email: None }
    }

    fn same_server(&self, other: &Owner) -> bool {
        self.server.eq_ignore_ascii_case(&other.server)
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

/// Whether a queued item (its `owner`, stamped as the sign-in it was made in ended; none = the current account's) may
/// upload while `current` is signed in: the account it was made under, when that is known. One stamped with its server
/// alone was made in a sign-in whose account was never read: whose it is can't be told, so it never goes with a later
/// sign-in, and waits until that server says it has no accounts ([`bring_back`]) or the person adds it to an account.
pub fn may_upload(owner: Option<&Owner>, current: Option<&Owner>) -> bool {
    owner.is_none_or(|o| o.is_known() && current.is_some_and(|c| o.may_upload_as(c)))
}

/// Whether the person signed in here (`reader`, none while nobody is) may read the words of a recording made here (its
/// `owner`, as in [`may_upload`]): only of their own.
pub fn may_read(owner: Option<&Owner>, reader: Option<&Owner>) -> bool {
    reader.is_some() && may_upload(owner, reader)
}

/// Whether the sign-in `incoming` is surely the person who was here `before`: both accounts were read, and they are one.
/// For what only that person may read on this computer.
pub fn same_person(before: Option<&Owner>, incoming: &Owner) -> bool {
    incoming.is_known() && before.is_some_and(|before| before.is_known() && before.may_upload_as(incoming))
}

/// Whether something the sign-in here asked for itself (its `owner` as known then; none = the account here) goes with
/// `current` by the account alone: the same account, or any account of a server named alone. For what nobody signed in
/// or out since (a live session's report, `net::uploader::finish_report`; the device report it sent); a queued item of
/// an earlier sign-in goes by [`may_upload`].
pub fn goes_with(owner: Option<&Owner>, current: Option<&Owner>) -> bool {
    owner.is_none_or(|o| current.is_some_and(|c| o.may_upload_as(c)))
}

/// Whether a sign-in as `incoming` leaves the work of `outgoing`, the account here until now, waiting (what it still
/// records too, the recording running): another account's, or an account not known as its sign-in ends, unless the
/// server answered that it has no accounts (`read`, `incoming` its server alone).
pub fn leaves_waiting(outgoing: Option<&Owner>, incoming: &Owner, read: bool) -> bool {
    outgoing.is_some_and(|o| !o.may_upload_as(incoming) || (!o.is_known() && !releases(incoming, read)))
}

/// The account work started in a sign-in is once that sign-in has ended as `ended_as` (pure): its own account when known
/// as it started, else the account the sign-in ended as when known by then; else its server alone, an account not known
/// (it waits, never sent under a later sign-in: [`may_upload`]). As [`whose`] tells it for a live session's usage.
pub fn owner_at_end(started: Option<&Owner>, ended_as: Option<&Owner>) -> Option<Owner> {
    let known = |o: Option<&Owner>| o.filter(|o| o.is_known()).cloned();
    known(started).or_else(|| known(ended_as)).or_else(|| started.or(ended_as).map(Owner::server_only))
}

/// Whose a recording is as its decision is stored while `now` is the sign-in here (pure; the caller holds the queue lock
/// a sign-in or sign-out moves the sign-in on under, and stores it in the same step): none, the account here, while the
/// sign-in it started in (`started`, [`RecordingSignIns`]) is still the one here, so a later hand-over stamps it with the
/// rest of that sign-in's queue; else the account that sign-in was ([`owner_at_end`], `ended_as` what it ended as). One
/// with no sign-in bound (none started this run) is the account here's.
pub fn recording_owner(started: Option<&SignIn>, now: &SignIn, ended_as: Option<&Owner>) -> Option<Owner> {
    let started = started.filter(|s| s.number != now.number)?;
    owner_at_end(started.owner.as_ref(), ended_as)
}

/// The sign-in each recording of this run started in (its client reference), bound as it starts and kept until its
/// decision is stored, so a sign-in as someone else while it ran or stopped never makes it the next account's
/// ([`recording_owner`]). The first binding stays; the newest 16 are kept.
#[derive(Default)]
pub struct RecordingSignIns(std::sync::Mutex<Vec<(String, SignIn)>>, std::sync::atomic::AtomicU64);

impl RecordingSignIns {
    fn list(&self) -> std::sync::MutexGuard<'_, Vec<(String, SignIn)>> {
        self.0.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// Binds `recording` to `sign_in`, unless it is bound already (a hand-over that came first). True when bound now.
    pub fn bind(&self, recording: &str, sign_in: SignIn) -> bool {
        let mut list = self.list();
        if list.iter().any(|(r, _)| r == recording) {
            return false;
        }
        list.push((recording.to_string(), sign_in));
        self.1.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
        let over = list.len().saturating_sub(16);
        list.drain(..over);
        true
    }

    /// How many recordings began in this run, of every kind: whether another one began since is told from it.
    pub fn begun(&self) -> u64 {
        self.1.load(std::sync::atomic::Ordering::SeqCst)
    }

    /// The sign-in `recording` started in.
    pub fn of(&self, recording: &str) -> Option<SignIn> {
        self.list().iter().find(|(r, _)| r == recording).map(|(_, s)| s.clone())
    }

    /// The recordings started in sign-in `number` whose decision is not stored yet.
    pub fn started_in(&self, number: u64) -> Vec<(String, SignIn)> {
        self.list().iter().filter(|(_, s)| s.number == number).cloned().collect()
    }

    /// Its decision is stored (or it went).
    pub fn forget(&self, recording: &str) {
        self.list().retain(|(r, _)| r != recording);
    }
}

/// `owner.json` in a recording's folder, beside its audio: the account it was made under as far as known, and the
/// sign-in it started in (`Settings::sign_in_id`; none while signed out). Written as it starts, and again by the
/// hand-over of a sign-in that replaces the one it started in ([`note_recording_owners`]), so a recording a crash cut
/// short is put back for its own account ([`recovered_owner`]).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct RecordingOwner {
    #[serde(default)]
    pub owner: Option<Owner>,
    #[serde(default)]
    pub sign_in: Option<String>,
}

/// The name of [`RecordingOwner`]'s file in a recording's folder.
pub const RECORDING_OWNER_FILE: &str = "owner.json";

impl RecordingOwner {
    pub fn load(dir: &Path) -> Option<Self> {
        let bytes = std::fs::read(dir.join(RECORDING_OWNER_FILE)).ok()?;
        serde_json::from_slice(&bytes).ok()
    }

    pub fn save(&self, dir: &Path) -> AppResult<()> {
        let path = dir.join(RECORDING_OWNER_FILE);
        let tmp = path.with_extension("json.tmp");
        std::fs::write(&tmp, serde_json::to_vec_pretty(self)?)?;
        std::fs::rename(tmp, path)?;
        Ok(())
    }
}

/// A sign-in that ends as `ended_as` (its id `sign_in`) writes whose each recording it started is (`started`, client
/// references and the sign-in each started in) into that recording's folder under `recordings`: the account it was
/// made under by then ([`owner_at_end`]). A folder that went is left. Part of the hand-over (the caller holds the queue
/// lock), so a sign-in that goes through has every such recording's account kept beside its audio.
pub fn note_recording_owners(recordings: &Path, started: &[(String, SignIn)], ended_as: Option<&Owner>, sign_in: Option<&str>) -> AppResult<()> {
    for (recording, began) in started {
        let dir = recordings.join(recording);
        if !dir.is_dir() {
            continue;
        }
        RecordingOwner { owner: owner_at_end(began.owner.as_ref(), ended_as), sign_in: sign_in.map(str::to_string) }.save(&dir)?;
    }
    Ok(())
}

/// Whose a recording put back from its folder after a crash is (pure; the caller holds the queue lock), from its
/// `owner.json` (`kept`) and the id of the sign-in here now (`sign_in_now`): none, the account here, when it started in
/// this sign-in; else the account it was made under, its server alone when that account was never known (it waits). A
/// folder without the file (written before it was kept, or not writable) counts as an account not known of the server
/// here (`current`) when someone signed in after it started (`signed_in_since`); else it is the account here's.
pub fn recovered_owner(kept: Option<&RecordingOwner>, sign_in_now: Option<&str>, signed_in_since: bool, current: Option<&Owner>) -> Option<Owner> {
    match kept {
        Some(kept) if kept.sign_in.is_some() && kept.sign_in.as_deref() == sign_in_now => None,
        Some(kept) => kept.owner.as_ref().and_then(|o| owner_at_end(Some(o), None)),
        None if signed_in_since => current.map(Owner::server_only),
        None => None,
    }
}

/// `signing_in.json`: sign-ins being taken over, one entry each, written (and synced) before its token is kept and taken
/// away once its queue is handed over, so a crash between the two is seen at the next start ([`cut_short`]). Each names
/// the server (and pins) its token is for: a token a crash left in the keychain may be for another server than the
/// settings name. An entry is never replaced by a later sign-in, and goes only with its own sign-in ([`sign_in_done`]).
#[derive(Default, Serialize, Deserialize)]
struct SigningIn {
    attempts: Vec<Attempt>,
}

#[derive(Clone, Serialize, Deserialize)]
struct Attempt {
    id: String,
    /// The server its token is for, without a trailing slash; empty for a mark that could not be read (any server).
    server: String,
    #[serde(default)]
    pins: Vec<String>,
}

/// The mark as it is: none, or `Err` when it is there but can't be read. One that names no sign-in (an older form, which
/// held only an id) can't be read either: which server its token is for is not known.
fn read_mark(data_dir: &Path) -> Result<Option<SigningIn>, ()> {
    match std::fs::read(paths::signing_in(data_dir)) {
        Ok(bytes) => match serde_json::from_slice::<SigningIn>(&bytes) {
            Ok(mark) if !mark.attempts.is_empty() => Ok(Some(mark)),
            _ => Err(()),
        },
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => Ok(None),
        Err(_) => Err(()),
    }
}

/// Keeps the mark (synced, so it is there before a token is), or takes it away once no sign-in is left in it.
fn write_mark(data_dir: &Path, mark: &SigningIn) -> AppResult<()> {
    use std::io::Write;
    let path = paths::signing_in(data_dir);
    if mark.attempts.is_empty() {
        return clear_mark(data_dir);
    }
    let tmp = path.with_extension("json.tmp");
    let mut file = std::fs::File::create(&tmp)?;
    file.write_all(&serde_json::to_vec(mark)?)?;
    file.sync_all()?;
    std::fs::rename(tmp, path)?;
    Ok(())
}

fn clear_mark(data_dir: &Path) -> AppResult<()> {
    match std::fs::remove_file(paths::signing_in(data_dir)) {
        Err(e) if e.kind() != std::io::ErrorKind::NotFound => Err(e.into()),
        _ => Ok(()),
    }
}

/// A sign-in to `server` (its `pins`) begins: its entry is added to the mark before its token is kept. A mark an earlier
/// sign-in left stays as it is (one that can't be read stays as a sign-in to a server not known). Its id, to take its
/// entry away again ([`sign_in_done`]).
pub fn begin_sign_in(data_dir: &Path, server: &str, pins: &[String]) -> AppResult<String> {
    let unreadable = || Some(SigningIn { attempts: vec![Attempt { id: String::new(), server: String::new(), pins: Vec::new() }] });
    let mut mark = read_mark(data_dir).unwrap_or_else(|()| unreadable()).unwrap_or_default();
    let id = uuid::Uuid::new_v4().to_string();
    mark.attempts.push(Attempt { id: id.clone(), server: Owner::new(server, None).server, pins: pins.to_vec() });
    write_mark(data_dir, &mark)?;
    Ok(id)
}

/// Sign-in `id` is over. `handed`: its token and queue are in place, which replaced every token kept before it, so the
/// entries before its own go too; else (undone, the keychain given back the token before) only its own goes. Entries of
/// other sign-ins stay, and so does a mark that can't be read.
pub fn sign_in_done(data_dir: &Path, id: &str, handed: bool) -> AppResult<()> {
    let Ok(Some(mut mark)) = read_mark(data_dir) else { return Ok(()) };
    let Some(at) = mark.attempts.iter().position(|a| a.id == id) else { return Ok(()) };
    if handed {
        mark.attempts.drain(..=at);
    } else {
        mark.attempts.remove(at);
    }
    write_mark(data_dir, &mark)
}

/// Whether a mark is there: a sign-in was cut short, or is being taken over now.
pub fn sign_in_cut_short(data_dir: &Path) -> bool {
    paths::signing_in(data_dir).exists()
}

/// What the start does about a sign-in a crash cut short ([`cut_short`]).
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub enum CutShort {
    /// No mark: nothing to do.
    #[default]
    Nothing,
    /// Every token it may have kept is for the server the settings name: finished as an account of that server not
    /// known yet, the settings taking the last sign-in's `pins` ([`finish_cut_short`]).
    Finish { pins: Vec<String> },
    /// A token it kept may be for another server than the settings name, or the mark can't be read: that token is
    /// forgotten before it is used and the person signs in again. The queue stays the account's before (account.json),
    /// for that sign-in's hand-over.
    Forget,
}

/// What a mark still there at the start asks for (pure but for reading it), `server` the server the settings name.
pub fn cut_short(data_dir: &Path, server: Option<&str>) -> CutShort {
    match read_mark(data_dir) {
        Ok(None) => CutShort::Nothing,
        Ok(Some(mark)) => {
            let here = server.filter(|s| !s.trim().is_empty()).map(|s| Owner::new(s, None).server);
            let same = |a: &Attempt| here.as_deref().is_some_and(|h| !a.server.is_empty() && h.eq_ignore_ascii_case(&a.server));
            match mark.attempts.last() {
                Some(last) if mark.attempts.iter().all(same) => CutShort::Finish { pins: last.pins.clone() },
                _ => CutShort::Forget,
            }
        }
        Err(()) => CutShort::Forget,
    }
}

/// A sign-in a crash cut short whose token is for the server the settings name ([`CutShort::Finish`]): the token kept
/// may be the new sign-in's while account.json and the queue are still the account's before. Until the server says
/// whose that token is, it counts as an account of its server not known: the sign-in before ends as the account it was
/// and its work waits for it (never sent with that token), and the upload worker reads the account with the token
/// ([`learn`]) before anything of an earlier account goes. `renew` keeps the settings that sign-in had (its pins, a
/// fresh id: a recording of the one before put back after this is told apart, [`recovered_owner`]). Done whole or not
/// at all, the mark going last; done all the same when the mark went meanwhile (it is known to be cut short).
pub fn finish_cut_short(data_dir: &Path, server: Option<&str>, renew: impl FnOnce() -> AppResult<()>) -> AppResult<()> {
    let outgoing = current(data_dir, server);
    let incoming = server.filter(|s| !s.trim().is_empty()).map(|s| Owner::new(s, None)).or_else(|| outgoing.as_ref().map(Owner::server_only));
    all_or_nothing(data_dir, || {
        if let Some(incoming) = &incoming {
            sign_in_ends(data_dir, outgoing.as_ref())?;
            hand_over(data_dir, outgoing.as_ref(), incoming, false)?;
            forget_person_before(data_dir, outgoing.as_ref(), incoming);
        }
        renew()?;
        clear_mark(data_dir)
    })
}

/// What this computer keeps only to show to the person who is signed in, or to use for them: their dictated texts, the list
/// of their recordings, their call rules and the log of their starts. It goes when another person signs in, in the step that
/// changes the account (its caller holds the queue lock), also when a crash cut that sign-in short. Not when the server says
/// later who the sign-in here is ([`learn`]): what was made in it is theirs.
pub fn forget_person_before(data_dir: &Path, before: Option<&Owner>, incoming: &Owner) {
    if same_person(before, incoming) {
        return;
    }
    let library = paths::library(data_dir);
    let _ = std::fs::remove_file(library.with_extension("json.tmp"));
    let list = match std::fs::remove_file(library) {
        Err(e) if e.kind() != std::io::ErrorKind::NotFound => Err(e),
        _ => Ok(()),
    };
    for (what, gone) in [("dictated texts", History::forget(&crate::dictation::history_file(data_dir))), ("list of recordings", list)] {
        if let Err(e) = gone {
            eprintln!("[echoledger] the {what} of the person before could not be deleted: {e}");
        }
    }
    crate::call_rules::clear(data_dir);
    crate::start_log::forget(data_dir);
}

/// The token of a sign-in a crash cut short was forgotten ([`CutShort::Forget`]): its mark goes.
pub fn forgotten(data_dir: &Path) -> AppResult<()> {
    clear_mark(data_dir)
}

/// Whether a sign-in as `incoming` takes back what waits for an account of its server not known: only once the server
/// answered (`read`) that it has no accounts (no email).
fn releases(incoming: &Owner, read: bool) -> bool {
    read && !incoming.is_known()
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
    /// Sessions erased from the Trash as well once deleted (a call rule's "Don't record", 2.0.0-w): the mark goes with
    /// the account's deletions, never left for the next account's drain (`purges.json`).
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    purges: Vec<String>,
    /// The work of an account of `owner`'s server not known (a sign-in whose account was never read, [`hold_unknown`]):
    /// one bucket per server, which goes back to a server without accounts only, never to an account of the server.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    unknown: bool,
}

impl HeldWork {
    /// Takes in more work, each report, deletion, end and purge mark once (the first end of a session kept, as the
    /// server keeps it).
    fn absorb(&mut self, usage: Vec<UsageReport>, discards: Vec<String>, ends: Vec<CallEnd>, purges: Vec<String>) {
        for report in usage {
            if !self.usage.iter().any(|r| r.report_id == report.report_id) {
                self.usage.push(report);
            }
        }
        for id in discards {
            if !id.is_empty() && !self.discards.contains(&id) {
                self.discards.push(id);
            }
        }
        for end in ends {
            hold_one_end(self, end);
        }
        for id in purges {
            if !id.is_empty() && !self.purges.contains(&id) {
                self.purges.push(id);
            }
        }
    }
}

impl Held {
    /// The work set aside for `owner`, made empty when there is none yet: its account's, or for an account not known
    /// (its server alone) the shared bucket of its server.
    fn bucket(&mut self, owner: &Owner) -> &mut HeldWork {
        if owner.is_known() { self.bucket_of(owner, false) } else { self.bucket_of(&owner.server_only(), true) }
    }

    /// The work set aside for `owner`, or with `unknown` for an account of its server not known ([`hold_unknown`]).
    fn bucket_of(&mut self, owner: &Owner, unknown: bool) -> &mut HeldWork {
        let at = match self.accounts.iter().position(|w| w.owner == *owner && w.unknown == unknown) {
            Some(at) => at,
            None => {
                self.accounts.push(HeldWork { owner: owner.clone(), usage: Vec::new(), discards: Vec::new(), ends: Vec::new(), purges: Vec::new(), unknown });
                self.accounts.len() - 1
            }
        };
        &mut self.accounts[at]
    }

    /// Whether `incoming` signing in takes this work back: its account's, and work of an account not known only on a
    /// server the server itself said has no accounts (`read`: it answered who `incoming` is). An account that could not
    /// be read is not taken for none: that work waits until it is ([`learn`]).
    fn comes_back(work: &HeldWork, incoming: &Owner, read: bool) -> bool {
        work.owner.may_upload_as(incoming) && !(work.unknown && !releases(incoming, read))
    }

    /// Work held under a server alone without the mark of an account not known (a deletion or an end held that way
    /// before the shared bucket, or a server's set aside as a server without accounts) joins its server's shared bucket:
    /// it goes back only once that server says it has no accounts, never with an account of it.
    fn normalise(&mut self) {
        let (loose, kept): (Vec<HeldWork>, Vec<HeldWork>) = std::mem::take(&mut self.accounts).into_iter().partition(|w| !w.unknown && !w.owner.is_known());
        self.accounts = kept;
        for work in loose {
            self.bucket(&work.owner).absorb(work.usage, work.discards, work.ends, work.purges);
        }
    }

    fn load(data_dir: &Path) -> Self {
        let mut held: Self = std::fs::read(paths::held(data_dir)).ok().and_then(|b| serde_json::from_slice(&b).ok()).unwrap_or_default();
        held.normalise();
        held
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

/// The server sessions other accounts' set-aside work names (deletions and purge marks in `held.json`), the caller
/// holding the queue lock after the account here took back its own ([`bring_back`]): the upload worker never deletes or
/// erases one of them with this account's token (`net::uploader::with_purges`).
pub fn held_sessions(data_dir: &Path) -> std::collections::HashSet<String> {
    Held::load(data_dir).accounts.into_iter().flat_map(|w| w.discards.into_iter().chain(w.purges)).collect()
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

/// Everything queued here without an owner (uploads, recordings waiting for Keep, skipped calls, screens) is `owner`'s.
/// Safe to repeat: an owner already stamped stays.
fn stamp_queues(data_dir: &Path, owner: &Owner) -> AppResult<()> {
    let uploads_path = paths::uploads(data_dir);
    let mut uploads = UploadQueue::load(&uploads_path);
    if stamp(uploads.items.iter_mut().map(|i| &mut i.owner), owner) {
        uploads.save(&uploads_path)?;
    }
    let pending_path = paths::pending(data_dir);
    let mut pending = PendingStore::load(&pending_path);
    if stamp(pending.items.iter_mut().map(|d| &mut d.owner), owner) {
        pending.save(&pending_path)?;
    }
    let skipped_path = paths::skipped(data_dir);
    let mut skipped = SkippedStore::load(&skipped_path);
    if stamp(skipped.items.iter_mut().map(|c| &mut c.decision.owner), owner) {
        skipped.save(&skipped_path)?;
    }
    ScreenStore::in_dir(data_dir).stamp(owner)
}

/// The usage reports, server deletions (with their purge marks) and ends of calls queued here are `owner`'s (an account
/// not known: its server's shared bucket) and wait in `held.json`, written before the live queues let go of them: a step
/// that fails or a crash in between leaves them in both, never in neither (the server takes each report, deletion and
/// end once; the upload worker skips a purge mark held for another account, `held_sessions`).
fn set_aside(data_dir: &Path, owner: &Owner) -> AppResult<()> {
    let (usage_path, discards_path, ends_path, purges_path) = (paths::usage(data_dir), paths::discards(data_dir), paths::ends(data_dir), paths::purges(data_dir));
    let mut usage = UsageQueue::load(&usage_path);
    let mut discards = DiscardQueue::load(&discards_path);
    let mut ends = EndQueue::load(&ends_path);
    let mut purges = PurgeSet::load(&purges_path);
    if usage.items.is_empty() && discards.items.is_empty() && ends.items.is_empty() && purges.items.is_empty() {
        return Ok(());
    }
    let mut held = Held::load(data_dir);
    let marked = !purges.items.is_empty();
    let taken = (std::mem::take(&mut usage.items), std::mem::take(&mut discards.items), std::mem::take(&mut ends.items), std::mem::take(&mut purges.items));
    held.bucket(owner).absorb(taken.0, taken.1, taken.2, taken.3);
    held.save(data_dir)?;
    usage.save(&usage_path)?;
    discards.save(&discards_path)?;
    ends.save(&ends_path)?;
    if marked {
        purges.save(&purges_path)?;
    }
    Ok(())
}

/// The sign-in here ends (a sign-out, or any sign-in that replaces it; the caller holds the queue lock, before the account
/// or the token changes): every live session still streaming whose account was not known (its checkpoint names none, or
/// only the server) is `outgoing`'s, the account this sign-in was, when its email is known by now; else it is marked as
/// not known, so its report waits ([`hold_unknown`]) instead of going under whichever account of the server comes next.
/// With that account never read, everything else it queued waits the same way: the uploads, the recordings waiting for
/// Keep, the skipped calls and the screens are stamped with its server alone ([`may_upload`]), and its usage reports,
/// server deletions and ends of calls go to its server's shared bucket. Done whole or not at all ([`all_or_nothing`]);
/// safe to repeat (a sign-out whose stamping failed is stamped again by the next sign-in).
pub fn sign_in_ends(data_dir: &Path, outgoing: Option<&Owner>) -> AppResult<()> {
    all_or_nothing(data_dir, || {
        let known = outgoing.filter(|o| o.is_known());
        if known.is_none()
            && let Some(outgoing) = outgoing
        {
            let server = outgoing.server_only();
            stamp_queues(data_dir, &server)?;
            set_aside(data_dir, &server)?;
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
    })
}

/// This computer is now signed in as `incoming` (the caller holds the queue lock). When that is someone else than
/// `outgoing`, the account here until now, everything without an owner is stamped as `outgoing`'s and its usage
/// reports, server deletions and ends of calls are set aside. Then `incoming` is remembered, and its own set-aside work
/// comes back ([`bring_back`]). `read`: the server answered who `incoming` is (an account, or that it has none), so an
/// `incoming` without an email is a server without accounts, not an account that could not be read. Done whole or not
/// at all: a step that fails leaves every queue, the account named and the screens as they were ([`all_or_nothing`]).
/// True when the account changed.
pub fn hand_over(data_dir: &Path, outgoing: Option<&Owner>, incoming: &Owner, read: bool) -> AppResult<bool> {
    all_or_nothing(data_dir, || {
        let someone_else = outgoing.filter(|o| !o.may_upload_as(incoming));
        if let Some(outgoing) = someone_else {
            stamp_queues(data_dir, outgoing)?;
            set_aside(data_dir, outgoing)?;
        }
        // The account named from here on, once the work of the one before is set aside.
        incoming.save(data_dir)?;
        bring_back(data_dir, incoming, read)?;
        if someone_else.is_some() {
            ScreenStore::in_dir(data_dir).welcome_back(incoming, chrono::Utc::now())?;
        }
        Ok(someone_else.is_some())
    })
}

/// `current`'s own work set aside comes back to be sent: its account's, and once its server said it has no accounts
/// (`read`, `current` its server alone) what waits for an account of it not known as well, the queued items stamped with
/// that server too. The live queues are written before `held.json` lets go of it and take each report, deletion and end
/// once, so this is safe to repeat (the upload worker does at the start of every round, after a hand-over a crash cut
/// short) and a step that fails loses nothing. The caller holds the queue lock.
pub fn bring_back(data_dir: &Path, current: &Owner, read: bool) -> AppResult<()> {
    let mut held = Held::load(data_dir);
    let (mine, others): (Vec<HeldWork>, Vec<HeldWork>) = std::mem::take(&mut held.accounts).into_iter().partition(|w| Held::comes_back(w, current, read));
    held.accounts = others;
    if !mine.is_empty() {
        take_in(data_dir, mine)?;
        held.save(data_dir)?;
    }
    if releases(current, read) {
        release_unknown(data_dir, current)?;
    }
    Ok(())
}

/// Held work joins the live queues (each report, deletion, end and purge mark once), written before `held.json` lets go
/// of it.
fn take_in(data_dir: &Path, work: Vec<HeldWork>) -> AppResult<()> {
    let (usage_path, discards_path, ends_path, purges_path) = (paths::usage(data_dir), paths::discards(data_dir), paths::ends(data_dir), paths::purges(data_dir));
    let mut usage = UsageQueue::load(&usage_path);
    let mut discards = DiscardQueue::load(&discards_path);
    let mut ends = EndQueue::load(&ends_path);
    let mut purges = PurgeSet::load(&purges_path);
    let marked = work.iter().any(|w| !w.purges.is_empty());
    for work in work {
        work.usage.into_iter().for_each(|r| usage.push(r));
        work.discards.into_iter().for_each(|id| discards.push(id));
        work.ends.into_iter().for_each(|end| ends.push(end));
        work.purges.iter().for_each(|id| purges.add(id));
    }
    usage.save(&usage_path)?;
    discards.save(&discards_path)?;
    ends.save(&ends_path)?;
    if marked {
        purges.save(&purges_path)?;
    }
    Ok(())
}

/// Why the claim step can't add what waits for an account never read to the account here.
pub const CLAIM_REFUSED: &str = "Sign in to your account on this server to add these recordings to it.";

/// Whether a queued item (its `owner`) is one the claim step offers to `current`, the account signed in here: made in a
/// sign-in of `current`'s server whose account was never read (its server alone), with `current` a known account of that
/// server ([`claim_listed`]).
pub fn claimable(owner: Option<&Owner>, current: Option<&Owner>) -> bool {
    owner.is_some_and(|o| !o.is_known() && current.is_some_and(|c| c.is_known() && o.same_server(c)))
}

/// The claim step's Add: of the recordings the row listed (`ids`, uploads queued here), those still made in a sign-in of
/// `current`'s server whose account was never read (its server alone, [`claimable`]) become `current`'s, the known
/// account signed in here (`server_url` the server the settings name, which must be its). So do their screens, the
/// usage reports and ends of calls of their server sessions waiting in the server's shared bucket (joining the live
/// queues, their usage counted as `current`'s), and a live session of theirs. Nothing else moves: another recording
/// waiting for an account never read and its screens, waiting decisions and skipped calls, the bucket's other reports
/// and ends, and its deletions and purge marks, which may be another account's sessions (a "not found" with this
/// token would drop them as done), stay held as they were. Done whole or not at all ([`all_or_nothing`]). The caller
/// holds the queue lock. The recordings it added, in the queue's order.
pub fn claim_listed(data_dir: &Path, current: Option<&Owner>, server_url: Option<&str>, ids: &[String]) -> AppResult<Vec<String>> {
    let on_server = |c: &&Owner| server_url.is_some_and(|url| Owner::new(url, None).same_server(c));
    let Some(current) = current.filter(|c| c.is_known()).filter(on_server) else {
        return Err(crate::error::AppError::msg(CLAIM_REFUSED));
    };
    all_or_nothing(data_dir, || {
        let uploads_path = paths::uploads(data_dir);
        let mut uploads = UploadQueue::load(&uploads_path);
        let (mut claimed, mut sessions) = (Vec::new(), Vec::new());
        for item in uploads.items.iter_mut().filter(|i| ids.contains(&i.id()) && claimable(i.owner.as_ref(), Some(current))) {
            item.owner = Some(current.clone());
            claimed.push(item.id());
            sessions.extend(item.server_session());
        }
        if claimed.is_empty() {
            return Ok(claimed);
        }
        uploads.save(&uploads_path)?;
        ScreenStore::in_dir(data_dir).give_unknown(&claimed, current)?;
        let of_theirs = |session: Option<&String>| session.is_some_and(|s| sessions.contains(s));
        let mut held = Held::load(data_dir);
        let (mut usage, mut ends) = (Vec::new(), Vec::new());
        for work in held.accounts.iter_mut().filter(|w| w.unknown && w.owner.same_server(current)) {
            let (theirs, rest): (Vec<UsageReport>, Vec<UsageReport>) = std::mem::take(&mut work.usage).into_iter().partition(|r| of_theirs(r.session_id.as_ref()));
            work.usage = rest;
            usage.extend(theirs);
            let (theirs, rest): (Vec<CallEnd>, Vec<CallEnd>) = std::mem::take(&mut work.ends).into_iter().partition(|e| of_theirs(Some(&e.session_id)));
            work.ends = rest;
            ends.extend(theirs);
        }
        if !usage.is_empty() || !ends.is_empty() {
            held.accounts.retain(|w| !(w.usage.is_empty() && w.discards.is_empty() && w.ends.is_empty() && w.purges.is_empty()));
            take_in(data_dir, vec![HeldWork { owner: current.clone(), usage, discards: Vec::new(), ends, purges: Vec::new(), unknown: false }])?;
            held.save(data_dir)?;
        }
        let path = paths::streaming(data_dir);
        let mut streaming = StreamingCheckpoints::load(&path);
        let mut changed = false;
        for checkpoint in streaming.items.values_mut().filter(|c| c.unknown && c.owner.as_ref().is_some_and(|o| o.same_server(current)) && of_theirs(c.report.session_id.as_ref())) {
            checkpoint.unknown = false;
            checkpoint.owner = Some(current.clone());
            changed = true;
        }
        if changed {
            streaming.save(&path)?;
        }
        Ok(claimed)
    })
}

/// `server` said it has no accounts: what was queued in a sign-in of it whose account was never read (stamped with that
/// server alone) is its one account's, the one here now, and waits no longer. Items of another server stay as they are.
fn release_unknown(data_dir: &Path, server: &Owner) -> AppResult<()> {
    let release = |owners: &mut dyn Iterator<Item = &mut Option<Owner>>| {
        let mut changed = false;
        for slot in owners.filter(|slot| slot.as_ref().is_some_and(|o| !o.is_known() && o.same_server(server))) {
            *slot = None;
            changed = true;
        }
        changed
    };
    let uploads_path = paths::uploads(data_dir);
    let mut uploads = UploadQueue::load(&uploads_path);
    if release(&mut uploads.items.iter_mut().map(|i| &mut i.owner)) {
        uploads.save(&uploads_path)?;
    }
    let pending_path = paths::pending(data_dir);
    let mut pending = PendingStore::load(&pending_path);
    if release(&mut pending.items.iter_mut().map(|d| &mut d.owner)) {
        pending.save(&pending_path)?;
    }
    let skipped_path = paths::skipped(data_dir);
    let mut skipped = SkippedStore::load(&skipped_path);
    if release(&mut skipped.items.iter_mut().map(|c| &mut c.decision.owner)) {
        skipped.save(&skipped_path)?;
    }
    ScreenStore::in_dir(data_dir).release_unknown(&server.server)
}

/// What a file of the queue was before a change of account.
enum Was {
    Missing,
    Bytes(Vec<u8>),
    /// Could not be read: left as it is whatever happens.
    Unreadable,
}

/// The queue files a change of account rewrites, as they were (their bytes, or that there was none), and the owner of
/// each recording's screens, taken before it: put back when a step of it fails ([`all_or_nothing`]). The caller holds the
/// queue lock, which every writer of these files takes; screens get back their owner alone, so a screen the capture
/// stored meanwhile stays.
pub struct QueueBefore {
    files: Vec<(PathBuf, Was)>,
    screens: Vec<(String, Option<Owner>)>,
}

impl QueueBefore {
    pub fn take(data_dir: &Path) -> Self {
        let queue_files = [
            paths::uploads(data_dir),
            paths::pending(data_dir),
            paths::skipped(data_dir),
            paths::usage(data_dir),
            paths::discards(data_dir),
            paths::ends(data_dir),
            paths::held(data_dir),
            paths::account(data_dir),
            paths::streaming(data_dir),
            paths::purges(data_dir),
        ];
        let files = queue_files
            .into_iter()
            .map(|path| {
                let was = match std::fs::read(&path) {
                    Ok(bytes) => Was::Bytes(bytes),
                    Err(e) if e.kind() == std::io::ErrorKind::NotFound => Was::Missing,
                    Err(_) => Was::Unreadable,
                };
                (path, was)
            })
            .collect();
        let store = ScreenStore::in_dir(data_dir);
        let screens = store.recordings().into_iter().filter_map(|r| store.load(&r).map(|m| (r, m.owner))).collect();
        Self { files, screens }
    }

    /// Every file that changed since is as it was again, and every screen's owner; what can't be put back is said in the
    /// log (the file's name only).
    pub fn put_back(&self, data_dir: &Path) {
        for (path, was) in &self.files {
            let put = match was {
                Was::Unreadable => continue,
                Was::Missing if !path.exists() => continue,
                Was::Missing => std::fs::remove_file(path),
                Was::Bytes(bytes) if std::fs::read(path).ok().as_deref() == Some(bytes.as_slice()) => continue,
                Was::Bytes(bytes) => {
                    // Its own temporary name: the one a failed save left in the way stays out of it.
                    let tmp = path.with_extension("json.before");
                    std::fs::write(&tmp, bytes).and_then(|()| std::fs::rename(&tmp, path))
                }
            };
            if let Err(e) = put {
                eprintln!("[echoledger] putting back {}: {e}", path.file_name().and_then(|n| n.to_str()).unwrap_or_default());
            }
        }
        let store = ScreenStore::in_dir(data_dir);
        for (recording, owner) in &self.screens {
            if store.load(recording).is_some_and(|m| m.owner != *owner)
                && let Err(e) = store.update(recording, |m| m.owner = owner.clone())
            {
                eprintln!("[echoledger] putting back whose screens they are: {e}");
            }
        }
    }
}

/// Runs `step`, a change of account (the caller holds the queue lock): when it fails, every queue file, the account
/// named and the owner of each recording's screens are as they were before it ([`QueueBefore`]).
pub fn all_or_nothing<T>(data_dir: &Path, step: impl FnOnce() -> AppResult<T>) -> AppResult<T> {
    let before = QueueBefore::take(data_dir);
    step().inspect_err(|_| before.put_back(data_dir))
}

/// A server session of `owner`'s to delete while another account is signed in here (one of their recordings was
/// discarded): it waits with their other work instead of going with this account's token, which may not delete it, and
/// so does its mark to erase it from the Trash (a call rule's "Don't record"). An account not known (its server alone)
/// waits in its server's shared bucket, for a server without accounts only. The caller holds the queue lock.
pub fn hold_discard(data_dir: &Path, owner: &Owner, session_id: &str) -> AppResult<()> {
    let (discards_path, purges_path) = (paths::discards(data_dir), paths::purges(data_dir));
    let mut discards = DiscardQueue::load(&discards_path);
    let mut purges = PurgeSet::load(&purges_path);
    let purge = purges.contains(session_id);
    let mut held = Held::load(data_dir);
    held.bucket(owner).absorb(Vec::new(), vec![session_id.to_string()], Vec::new(), if purge { vec![session_id.to_string()] } else { Vec::new() });
    // Held first: a step that fails leaves it in both, never in neither.
    held.save(data_dir)?;
    if discards.items.iter().any(|id| id == session_id) {
        discards.items.retain(|id| id != session_id);
        discards.save(&discards_path)?;
    }
    if purge {
        purges.items.retain(|id| id != session_id);
        purges.save(&purges_path)?;
    }
    Ok(())
}

/// Who the server sessions of a recording are deleted for ([`delete_for`]): a call rule's "Don't record", a skipped or
/// silent call, a recording discarded as it ends.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum DeleteFor {
    /// The account signed in here, whose recording it is: with its token (`discards.json`).
    Here,
    /// Another account's, or an account of a server not known (its server alone: the server's shared bucket): held for
    /// it and sent with its token at its next sign-in ([`queue_deletes`]).
    Held(Owner),
    /// A sign-in that ended with nothing known of it, not even its server: never sent with the token here.
    Nobody,
}

/// Who the server sessions of a recording that started in sign-in `started` are deleted for while `now` is the sign-in
/// here (pure; `ended_as` what that sign-in ended as, `current` the account here). With the token here only while it is
/// the recording's: its sign-in is still the one here (none bound: this run's account), or the same account signed in
/// again. Else the account the recording is, as its upload would be ([`owner_at_end`]).
pub fn delete_for(started: Option<&SignIn>, now: &SignIn, ended_as: Option<&Owner>, current: Option<&Owner>) -> DeleteFor {
    let Some(started) = started.filter(|s| s.number != now.number) else { return DeleteFor::Here };
    match owner_at_end(started.owner.as_ref(), ended_as) {
        Some(owner) if may_upload(Some(&owner), current) => DeleteFor::Here,
        Some(owner) => DeleteFor::Held(owner),
        None => DeleteFor::Nobody,
    }
}

/// Queues the server `sessions` of a recording to be deleted for `to` ([`delete_for`]), and with `erase` erased from the
/// Trash too (a call rule's "Don't record", `purges.json`). The account here's go to the live queues. Another account's
/// wait in `held.json` with its other work (an account not known: its server's shared bucket), written there before the
/// live queues let go of any copy, so the upload worker never sends them with this token ([`held_sessions`]). The
/// caller holds the queue lock.
pub fn queue_deletes(data_dir: &Path, to: &DeleteFor, sessions: &[String], erase: bool) -> AppResult<()> {
    let sessions: Vec<String> = sessions.iter().filter(|id| !id.is_empty()).cloned().collect();
    if sessions.is_empty() {
        return Ok(());
    }
    let (discards_path, purges_path) = (paths::discards(data_dir), paths::purges(data_dir));
    let mut discards = DiscardQueue::load(&discards_path);
    let mut purges = PurgeSet::load(&purges_path);
    match to {
        DeleteFor::Here => {
            sessions.iter().for_each(|id| discards.push(id.clone()));
            discards.save(&discards_path)?;
            if erase {
                sessions.iter().for_each(|id| purges.add(id));
                purges.save(&purges_path)?;
            }
        }
        DeleteFor::Held(owner) => {
            // A purge mark goes with its deletion, one queued before as well.
            let marked: Vec<String> = sessions.iter().filter(|id| erase || purges.contains(id)).cloned().collect();
            let mut held = Held::load(data_dir);
            held.bucket(owner).absorb(Vec::new(), sessions.clone(), Vec::new(), marked.clone());
            held.save(data_dir)?;
            if discards.items.iter().any(|id| sessions.contains(id)) {
                discards.items.retain(|id| !sessions.contains(id));
                discards.save(&discards_path)?;
            }
            if purges.items.iter().any(|id| marked.contains(id)) {
                purges.items.retain(|id| !marked.contains(id));
                purges.save(&purges_path)?;
            }
        }
        DeleteFor::Nobody => eprintln!("[echoledger] a deletion of a sign-in whose server is not known was not kept"),
    }
    Ok(())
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
    hold_report(data_dir, &server.server_only(), true, report)
}

fn hold_report(data_dir: &Path, owner: &Owner, unknown: bool, report: UsageReport) -> AppResult<()> {
    let usage_path = paths::usage(data_dir);
    let mut usage = UsageQueue::load(&usage_path);
    let mut held = Held::load(data_dir);
    let report_id = report.report_id.clone();
    let work = if unknown { held.bucket_of(&owner.server_only(), true) } else { held.bucket(owner) };
    work.absorb(vec![report], Vec::new(), Vec::new(), Vec::new());
    held.save(data_dir)?;
    if usage.items.iter().any(|r| r.report_id == report_id) {
        usage.items.retain(|r| r.report_id != report_id);
        usage.save(&usage_path)?;
    }
    Ok(())
}

/// The end of a call of `owner`'s while another account is signed in here (contract 2.0.0-z): it waits with their other
/// work instead of going with this account's token, which may not change their session. An account not known waits in
/// its server's shared bucket, as a deletion does. The caller holds the queue lock.
pub fn hold_end(data_dir: &Path, owner: &Owner, end: CallEnd) -> AppResult<()> {
    let ends_path = paths::ends(data_dir);
    let mut ends = EndQueue::load(&ends_path);
    let mut held = Held::load(data_dir);
    let session_id = end.session_id.clone();
    held.bucket(owner).absorb(Vec::new(), Vec::new(), vec![end], Vec::new());
    held.save(data_dir)?;
    if ends.items.iter().any(|e| e.session_id == session_id) {
        ends.items.retain(|e| e.session_id != session_id);
        ends.save(&ends_path)?;
    }
    Ok(())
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
    fn what_one_person_sees_here_goes_when_another_one_signs_in() {
        let server = "https://ledger.example.test";
        let (a, b, unread) = (Owner::new(server, Some("a@example.test")), Owner::new(server, Some("b@example.test")), Owner::new(server, None));
        let used_by = |dir: &Path, person: &Owner| {
            person.save(dir).unwrap();
            let mut history = History::default();
            history.push("2026-10-25T10:00:00Z".into(), "a private note");
            history.save(&crate::dictation::history_file(dir)).unwrap();
            for file in [paths::library(dir), paths::library(dir).with_extension("json.tmp"), dir.join("call_rules.json")] {
                std::fs::write(file, "{}").unwrap();
            }
        };
        let left = |dir: &Path| (History::load(&crate::dictation::history_file(dir)).entries.len(), paths::library(dir).exists(), dir.join("call_rules.json").exists());
        for (before, incoming, stays) in [(Some(&a), &a, true), (Some(&a), &b, false), (Some(&a), &unread, false), (Some(&unread), &a, false), (None, &a, false)] {
            let dir = tempfile::tempdir().unwrap();
            used_by(dir.path(), before.unwrap_or(&unread));
            forget_person_before(dir.path(), before, incoming);
            assert_eq!(left(dir.path()), (usize::from(stays), stays, stays), "{before:?} {incoming:?}");
            assert_eq!(paths::library(dir.path()).with_extension("json.tmp").exists(), stays);
        }
        // Whose the sign-in here is is learned later: what was dictated in it meanwhile is theirs.
        let dir = tempfile::tempdir().unwrap();
        used_by(dir.path(), &unread);
        hand_over(dir.path(), Some(&unread), &a, true).unwrap();
        assert_eq!(left(dir.path()), (1, true, true));
        // A sign-in that a crash cut short is finished at the next start, as an account nobody has read.
        let dir = tempfile::tempdir().unwrap();
        used_by(dir.path(), &a);
        begin_sign_in(dir.path(), server, &[]).unwrap();
        finish_cut_short(dir.path(), Some(server), || Ok(())).unwrap();
        assert_eq!(left(dir.path()), (0, false, false));
    }

    #[test]
    fn an_account_nobody_read_is_never_surely_the_same_person() {
        let of = |server: &str, email: Option<&str>| Owner::new(server, email);
        let (a, b, unread) = (of("https://ledger.example.test", Some("a@example.test")), of("https://ledger.example.test", Some("b@example.test")), of("https://ledger.example.test", None));
        assert!(same_person(Some(&a), &a));
        assert!(same_person(Some(&a), &of("https://ledger.example.test/", Some(" A@example.test "))), "written in another way");
        for (before, incoming) in [(Some(&a), &b), (Some(&a), &unread), (Some(&unread), &a), (Some(&unread), &unread), (None, &a), (Some(&a), &of("https://other.example.test", Some("a@example.test")))] {
            assert!(!same_person(before, incoming), "{before:?} {incoming:?}");
        }
    }

    #[test]
    fn a_recording_s_sessions_are_deleted_with_the_token_here_only_while_it_is_the_recording_s_account_s() {
        let (a, b) = (Owner::new(SERVER, Some("ayesha@example.test")), Owner::new(SERVER, Some("sara@example.test")));
        let sign_in = |number: u64, owner: Option<&Owner>| SignIn { number, signed_in: true, owner: owner.cloned() };
        let started = sign_in(0, Some(&a));
        // Its sign-in still here, or none bound (made before this run): the account here's.
        assert_eq!(delete_for(Some(&started), &started, None, Some(&a)), DeleteFor::Here);
        assert_eq!(delete_for(None, &sign_in(4, Some(&b)), None, Some(&b)), DeleteFor::Here);
        // Sara signed in during it: held for Ayesha.
        assert_eq!(delete_for(Some(&started), &sign_in(1, Some(&b)), Some(&a), Some(&b)), DeleteFor::Held(a.clone()));
        // Signed out since (the account named is still Ayesha's): hers, in the queue a sign-in as someone else sets aside.
        assert_eq!(delete_for(Some(&started), &SignIn { number: 1, signed_in: false, owner: Some(a.clone()) }, Some(&a), Some(&a)), DeleteFor::Here);
        // Ayesha again after Sara: hers, with her token.
        assert_eq!(delete_for(Some(&started), &sign_in(2, Some(&a)), Some(&a), Some(&a)), DeleteFor::Here);
        // A sign-in whose account was never read: its server's shared bucket, for a server without accounts only; told
        // by what it ended as when that came to be known.
        let unread = sign_in(0, Some(&Owner::new(SERVER, None)));
        assert_eq!(delete_for(Some(&unread), &sign_in(1, Some(&b)), None, Some(&b)), DeleteFor::Held(Owner::new(SERVER, None)));
        assert_eq!(delete_for(Some(&unread), &sign_in(1, Some(&b)), Some(&a), Some(&b)), DeleteFor::Held(a.clone()));
        // Nothing known of it at all: never with the token here.
        assert_eq!(delete_for(Some(&sign_in(0, None)), &sign_in(1, Some(&b)), None, Some(&b)), DeleteFor::Nobody);
    }

    #[test]
    fn a_recording_s_deletions_for_another_account_wait_for_its_sign_in_with_their_trash_marks() {
        use crate::net::uploader::with_purges;
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let (a, b) = (Owner::new(SERVER, Some("ayesha@example.test")), Owner::new(SERVER, Some("sara@example.test")));
        let to_delete = || with_purges(DiscardQueue::load(&paths::discards(dir)).items, &PurgeSet::load(&paths::purges(dir)), &held_sessions(dir));
        b.save(dir).unwrap();
        // Sara's own: in the live queues, erased from the Trash only when asked.
        queue_deletes(dir, &DeleteFor::Here, &["B-SKIP".into(), String::new()], false).unwrap();
        queue_deletes(dir, &DeleteFor::Here, &["B-RULE".into()], true).unwrap();
        assert_eq!(to_delete(), ["B-SKIP", "B-RULE"]);
        assert_eq!(PurgeSet::load(&paths::purges(dir)).items, ["B-RULE"]);
        // Ayesha's, with Sara signed in: held for Ayesha, a copy in the live queues taken out (held first).
        let mut purges = PurgeSet::load(&paths::purges(dir));
        purges.add("A-EARLIER");
        purges.save(&paths::purges(dir)).unwrap();
        queue_deletes(dir, &DeleteFor::Held(a.clone()), &["A-RULE".into()], true).unwrap();
        queue_deletes(dir, &DeleteFor::Held(a.clone()), &["A-SKIP".into(), "A-EARLIER".into()], false).unwrap();
        assert_eq!(to_delete(), ["B-SKIP", "B-RULE"], "nothing of Ayesha's with Sara's token");
        assert_eq!(PurgeSet::load(&paths::purges(dir)).items, ["B-RULE"], "her marks went with her deletions");
        // A sign-in whose account was never read: its server's shared bucket, which an account of the server never takes.
        queue_deletes(dir, &DeleteFor::Held(Owner::new(SERVER, None)), &["U-SILENT".into()], false).unwrap();
        // Nobody known: kept nowhere.
        queue_deletes(dir, &DeleteFor::Nobody, &["N-1".into()], true).unwrap();
        assert!(!held_sessions(dir).contains("N-1") && !to_delete().contains(&"N-1".to_string()));
        // Ayesha signs in again: hers come back, erased from the Trash where they were to be; the unknown one waits.
        hand_over(dir, Some(&b), &a, true).unwrap();
        assert_eq!(to_delete(), ["A-RULE", "A-SKIP", "A-EARLIER"]);
        let marks = PurgeSet::load(&paths::purges(dir));
        assert!(marks.contains("A-RULE") && marks.contains("A-EARLIER") && !marks.contains("A-SKIP"));
        assert!(held_sessions(dir).contains("U-SILENT") && held_sessions(dir).contains("B-RULE"));
        // Only a server without accounts takes the shared bucket's.
        hand_over(dir, Some(&a), &Owner::new(SERVER, None), true).unwrap();
        assert!(to_delete().contains(&"U-SILENT".to_string()));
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
        // The upload worker asks with the client and its sign-in's number read together (with the queues, under the
        // lock: `read_round`), and ends its round on a stale answer.
        let actions = include_str!("actions.rs");
        let round = &actions[actions.find("fn read_round(").unwrap()..];
        let round = &round[..round.find("\n}\n").unwrap()];
        let (locked, signed) = (round.find("let _guard = state.queue_lock.lock()").unwrap(), round.find("state.api_signed_in_locked()").unwrap());
        assert!(locked < signed, "{round}");
        let cycle = &actions[actions.find("async fn run_upload_cycle(").unwrap()..];
        let cycle = &cycle[cycle.find("let Ok((api, sign_in)) = signed else { return };").expect("read together")..];
        assert!(cycle.contains("if crate::owner::learn(&state, &api, sign_in.number).await.is_err() {\n            return;\n        }"), "{cycle}");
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

    #[test]
    fn a_recording_that_waits_for_another_account_shows_nothing_here() {
        use crate::pending::PendingDecision;
        use crate::skipped::{SkipReason, SkippedCall};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let now = chrono::Utc::now();
        let (a, b, unread) = (Owner::new(SERVER, Some("ayesha@example.test")), Owner::new(SERVER, Some("sara@example.test")), Owner::new(SERVER, None));
        let decision = |name: &str, owner: Option<&Owner>| {
            let folder = dir.join(name);
            let mut found = PendingDecision::recovered(folder.clone(), folder.join("recording.flac"), folder.join("mic.wav"), folder.join("system.wav"), 3_000, now, now, now);
            (found.title, found.client_name, found.owner) = (Some(format!("Call of {name}")), Some("Acme".into()), owner.cloned());
            found
        };
        // One made in this sign-in, one of each account, one of a sign-in whose account was never read.
        let all = || ["here", "a", "b", "unread"].into_iter().zip([None, Some(&a), Some(&b), Some(&unread)]).map(|(name, owner)| decision(name, owner));
        PendingStore { items: all().collect() }.save(&paths::pending(dir)).unwrap();
        SkippedStore { items: all().map(|decision| SkippedCall { decision, reason: SkipReason::TooShort, skipped_at: now }).collect() }.save(&paths::skipped(dir)).unwrap();
        for (reader, own) in [(Some(&b), &["b", "here"][..]), (Some(&a), &["a", "here"]), (Some(&unread), &["here"]), (None, &[])] {
            // Every one of them is there, and can be kept or deleted; only their own says what it is.
            let said = |items: Vec<(String, [Option<String>; 3])>| {
                let mut items: Vec<(String, bool)> = items.into_iter().map(|(id, words)| (id, words.iter().any(Option::is_some))).collect();
                items.sort();
                items
            };
            let wanted: Vec<(String, bool)> = ["a", "b", "here", "unread"].map(|id| (id.to_string(), own.contains(&id))).to_vec();
            let waiting = PendingStore::load(&paths::pending(dir)).read_by(reader);
            // What the window offers of each follows from it, and the core refuses the same.
            let (mut locked, files): (Vec<String>, _) = (waiting.ui_items().into_iter().filter(|i| i.someone_elses).map(|i| i.id).collect(), crate::pending::DecisionFiles::in_dir(dir));
            locked.sort();
            let refused = |id: &&str| files.may_change(id, reader).is_err_and(|e| e.to_string() == crate::pending::SOMEONE_ELSES);
            assert_eq!(locked, ["a", "b", "here", "unread"].into_iter().filter(refused).collect::<Vec<_>>());
            assert_eq!(locked, wanted.iter().filter(|(_, reads)| !reads).map(|(id, _)| id.clone()).collect::<Vec<_>>());
            assert_eq!(files.may_change("gone", reader).unwrap_err().to_string(), crate::pending::NOT_WAITING);
            assert_eq!(said(waiting.ui_items().into_iter().map(|i| (i.id, [i.title, i.caller_name.or(i.first_line), i.client_name.or(i.client_id)])).collect()), wanted);
            let skipped = SkippedStore::load(&paths::skipped(dir)).read_by(reader).ui_items(now);
            assert_eq!(said(skipped.into_iter().map(|i| (i.id, [i.title, i.caller_name, None])).collect()), wanted);
            // The same of what waits for its upload.
            let upload_of = |name: &str, owner: Option<&Owner>| PendingUpload { title: Some(format!("Call of {name}")), ..upload(dir, name, owner.cloned()) };
            let queue = UploadQueue { items: ["here", "a", "b", "unread"].into_iter().zip([None, Some(&a), Some(&b), Some(&unread)]).map(|(name, owner)| upload_of(name, owner)).collect() };
            if reader.is_some() {
                assert_eq!(said(queue.ui_items(reader).into_iter().map(|i| (i.id, [i.title, i.client_id, None])).collect()), wanted);
            }
        }
        // For who reads it: the file knows nothing of it, and every word is still there.
        let file = std::fs::read_to_string(paths::pending(dir)).unwrap();
        assert!(!file.contains("someone_elses") && ["here", "a", "b", "unread"].iter().all(|name| file.contains(&format!("Call of {name}"))), "{file}");
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        assert!(catalogue.contains_key(crate::pending::SOMEONE_ELSES));
        // Whatever shows them leaves the words out: the list, the card after a call with its confirmations, the skipped ones
        // twice; and once it is known who is signed in, they come back.
        let actions = include_str!("actions.rs");
        assert_eq!(actions.matches("DecisionFiles::in_dir(&state.data_dir).load().read_by(reader.as_ref())").count(), 2);
        assert_eq!(actions.matches("SkippedFiles::in_dir(&state.data_dir).load().read_by(crate::notifications::signed_in(&state).as_ref()).ui_items(").count(), 2);
        assert!(actions.contains("        emit_uploads(app);\n        emit_pending(app);\n        emit_skipped(app);\n    }\n"));
    }

    #[test]
    fn a_refused_claim_says_why_in_the_window_s_language() {
        // The Library shows the core's sentence through its catalogue (the claim row's Add): it has its Urdu.
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        assert!(catalogue.get(CLAIM_REFUSED).is_some_and(|ur| !ur.chars().any(|c| c.is_ascii_alphabetic())), "{CLAIM_REFUSED}");
    }

    #[test]
    fn the_claim_step_gives_the_known_account_of_their_server_exactly_the_recordings_the_row_listed() {
        use crate::net::uploader::{Checkpoint, StreamingCheckpoints};
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let (unknown, other) = (Owner::new(SERVER, None), Owner::new("https://other.example.test", None));
        let (a, b) = (Owner::new(SERVER, Some("ayesha@example.test")), Owner::new(SERVER, Some("sara@example.test")));
        let made = |id: &str, session: &str| PendingUpload { server_session_id: Some(session.into()), ..upload(dir, id, Some(unknown.clone())) };
        // u1 and u2 on the row; u3 made in a sign-in never read too, but not on it (it came after the row was drawn); the
        // other server's and Sara's.
        UploadQueue { items: vec![made("u1", "S-U1"), made("u2", "S-U2"), made("u3", "S-U3"), upload(dir, "o1", Some(other.clone())), upload(dir, "b1", Some(b.clone()))] }
            .save(&paths::uploads(dir))
            .unwrap();
        // The server's shared bucket: usage reports and ends of u1's, u2's and u3's sessions, a deletion with its Trash
        // mark (a recording deleted then, whose session may be anyone's); Sara's own deletion.
        let report_of = |id: &str, session: &str| UsageReport { session_id: Some(session.into()), ..report(id) };
        hold_unknown(dir, &unknown, report_of("r-u1", "S-U1")).unwrap();
        hold_unknown(dir, &unknown, report_of("r-u3", "S-U3")).unwrap();
        hold_end(dir, &unknown, call_end("S-U2")).unwrap();
        hold_end(dir, &unknown, call_end("S-U3")).unwrap();
        queue_deletes(dir, &DeleteFor::Held(unknown.clone()), &["U-DEL".into()], true).unwrap();
        hold_discard(dir, &b, "B-DEL").unwrap();
        // Screens of u1 and of u3, both of that sign-in; live sessions of u2 and of u3.
        let screens = ScreenStore::in_dir(dir);
        let key = crate::screens::store::ScreenKey::from_bytes(&[7; 32]);
        for recording in ["u1", "u3"] {
            screens.add(recording, &key, b"RIFFa", 1000, 640, 360, "change", chrono::Utc::now()).unwrap();
        }
        screens.stamp(&unknown).unwrap();
        let mut streaming = StreamingCheckpoints::default();
        for (id, session) in [("live-u2", "S-U2"), ("live-u3", "S-U3")] {
            streaming.items.insert(id.into(), Checkpoint { start: "earlier".into(), report: report_of(id, session), owner: Some(unknown.clone()), unknown: true });
        }
        streaming.save(&paths::streaming(dir)).unwrap();
        // What the row offers to Ayesha: her server's never read only.
        assert!(claimable(Some(&unknown), Some(&a)));
        assert!(!claimable(Some(&other), Some(&a)) && !claimable(Some(&b), Some(&a)) && !claimable(None, Some(&a)));
        assert!(!claimable(Some(&unknown), Some(&unknown)) && !claimable(Some(&unknown), None), "only to a known account");
        // Refused without a known account of the server the settings name: nothing changes.
        let before = files(dir);
        let listed = strings(&["u1", "u2"]);
        assert_eq!(claim_listed(dir, None, Some(SERVER), &listed).unwrap_err().to_string(), CLAIM_REFUSED);
        assert!(claim_listed(dir, Some(&unknown), Some(SERVER), &listed).is_err());
        assert!(claim_listed(dir, Some(&a), Some("https://other.example.test"), &listed).is_err());
        assert!(claim_listed(dir, Some(&a), None, &listed).is_err());
        assert_eq!(files(dir), before);
        // Ayesha adds what the row listed; Sara's and the other server's, sent along, are not hers to take.
        let added = claim_listed(dir, Some(&a), Some("https://Ledger.example.test/"), &strings(&["u1", "u2", "b1", "o1"])).unwrap();
        assert_eq!(added, ["u1", "u2"]);
        let owners: Vec<Option<Owner>> = UploadQueue::load(&paths::uploads(dir)).items.into_iter().map(|i| i.owner).collect();
        assert_eq!(owners, [Some(a.clone()), Some(a.clone()), Some(unknown.clone()), Some(other.clone()), Some(b.clone())], "u3 still waits");
        // Their session's report and end go as hers; u3's, and the deletion with its mark, stay in the bucket.
        assert_eq!(live(dir), (strings(&["r-u1"]), Vec::new(), strings(&["S-U2"])));
        assert_eq!(set_aside_for(dir, &unknown, true), (strings(&["r-u3"]), strings(&["U-DEL"]), strings(&["S-U3"])));
        assert!(!PurgeSet::load(&paths::purges(dir)).contains("U-DEL"), "its Trash mark waits with it");
        let held = held_sessions(dir);
        assert!(held.contains("U-DEL") && held.contains("B-DEL"), "never sent with her token");
        // u1's screens are hers; u3's wait.
        assert_eq!(screens.load("u1").unwrap().owner, Some(a.clone()));
        assert_eq!(screens.load("u3").unwrap().owner, Some(unknown.clone()));
        let live_now = StreamingCheckpoints::load(&paths::streaming(dir));
        assert_eq!((live_now.items["live-u2"].owner.as_ref(), live_now.items["live-u2"].unknown), (Some(&a), false));
        assert_eq!((live_now.items["live-u3"].owner.as_ref(), live_now.items["live-u3"].unknown), (Some(&unknown), true));
        // The same row again: nothing of it is left to add, and nothing changes.
        let before = files(dir);
        assert!(claim_listed(dir, Some(&a), Some(SERVER), &listed).unwrap().is_empty());
        assert_eq!(files(dir), before);
    }

    #[test]
    fn a_claim_that_can_not_finish_leaves_everything_waiting_as_it_was() {
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        UploadQueue { items: vec![PendingUpload { server_session_id: Some("S-U1".into()), ..upload(dir, "u1", Some(unknown.clone())) }] }.save(&paths::uploads(dir)).unwrap();
        hold_unknown(dir, &unknown, UsageReport { session_id: Some("S-U1".into()), ..report("u-report") }).unwrap();
        let screens = ScreenStore::in_dir(dir);
        screens.add("u1", &crate::screens::store::ScreenKey::from_bytes(&[7; 32]), b"RIFFa", 1000, 640, 360, "change", chrono::Utc::now()).unwrap();
        screens.stamp(&unknown).unwrap();
        let (uploads, held) = (std::fs::read(paths::uploads(dir)).unwrap(), std::fs::read(paths::held(dir)).unwrap());
        // usage.json can't be written (its next copy is in the way): the session's report can't join the live queue.
        std::fs::create_dir(paths::usage(dir).with_extension("json.tmp")).unwrap();
        assert!(claim_listed(dir, Some(&Owner::new(SERVER, Some("ayesha@example.test"))), Some(SERVER), &strings(&["u1"])).is_err());
        assert_eq!(std::fs::read(paths::uploads(dir)).unwrap(), uploads, "the recording still waits");
        assert_eq!(std::fs::read(paths::held(dir)).unwrap(), held, "and so does the bucket");
        assert_eq!(screens.load("u1").unwrap().owner, Some(unknown), "and its screens");
    }

    fn call_end(session: &str) -> CallEnd {
        CallEnd { session_id: session.into(), ended_at: "2026-11-25T09:42:10.000Z".into(), duration_ms: 2_530_000 }
    }

    /// Every file under `dir` with its bytes: what a step that failed must leave as it found it.
    fn files(dir: &Path) -> std::collections::BTreeMap<String, Vec<u8>> {
        let mut found = std::collections::BTreeMap::new();
        let mut todo = vec![dir.to_path_buf()];
        while let Some(at) = todo.pop() {
            for entry in std::fs::read_dir(&at).unwrap().flatten() {
                let path = entry.path();
                if path.is_dir() {
                    todo.push(path);
                } else {
                    found.insert(path.strip_prefix(dir).unwrap().display().to_string(), std::fs::read(&path).unwrap());
                }
            }
        }
        found
    }

    /// What waits in the live queues: the usage reports, the server deletions and the ends of calls.
    fn live(dir: &Path) -> (Vec<String>, Vec<String>, Vec<String>) {
        (
            UsageQueue::load(&paths::usage(dir)).items.into_iter().map(|r| r.report_id).collect(),
            DiscardQueue::load(&paths::discards(dir)).items,
            EndQueue::load(&paths::ends(dir)).items.into_iter().map(|e| e.session_id).collect(),
        )
    }

    /// What waits in held.json for `owner` (its own bucket, or its server's shared one when `unknown`).
    fn set_aside_for(dir: &Path, owner: &Owner, unknown: bool) -> (Vec<String>, Vec<String>, Vec<String>) {
        Held::load(dir)
            .accounts
            .into_iter()
            .find(|w| w.owner == *owner && w.unknown == unknown)
            .map(|w| (w.usage.into_iter().map(|r| r.report_id).collect(), w.discards, w.ends.into_iter().map(|e| e.session_id).collect()))
            .unwrap_or_default()
    }

    fn strings(items: &[&str]) -> Vec<String> {
        items.iter().map(|s| s.to_string()).collect()
    }

    /// A recording of each kind still here: one queued to upload, one waiting for Keep, one skipped call, and the screens
    /// of one already on the server.
    fn queue_one_of_each(dir: &Path) {
        use crate::pending::PendingDecision;
        use crate::skipped::{SkipReason, SkippedCall};
        let now = chrono::Utc::now();
        let decision = |name: &str| {
            let folder = dir.join(name);
            PendingDecision::recovered(folder.clone(), folder.join("recording.flac"), folder.join("mic.wav"), folder.join("system.wav"), 3_000, now, now, now)
        };
        UploadQueue { items: vec![upload(dir, "r1", None)] }.save(&paths::uploads(dir)).unwrap();
        PendingStore { items: vec![decision("p1")] }.save(&paths::pending(dir)).unwrap();
        SkippedStore { items: vec![SkippedCall { decision: decision("k1"), reason: SkipReason::TooShort, skipped_at: now }] }.save(&paths::skipped(dir)).unwrap();
        let screens = ScreenStore::in_dir(dir);
        let key = crate::screens::store::ScreenKey::from_bytes(&[7; 32]);
        screens.add("r9", &key, b"RIFFa", 1000, 640, 360, "change", now).unwrap();
        screens.link("r9", "01JSESSION").unwrap();
    }

    /// Whose each queued recording is: the upload, the one waiting for Keep, the skipped call, the screens.
    fn owners(dir: &Path) -> [Option<Owner>; 4] {
        [
            UploadQueue::load(&paths::uploads(dir)).items[0].owner.clone(),
            PendingStore::load(&paths::pending(dir)).items[0].to_upload().owner,
            SkippedStore::load(&paths::skipped(dir)).items[0].decision.owner.clone(),
            ScreenStore::in_dir(dir).load("r9").unwrap().owner,
        ]
    }

    fn queue_live(dir: &Path, usage: &[&str], discards: &[&str], ends: &[&str]) {
        let mut queue = UsageQueue::default();
        usage.iter().for_each(|id| queue.push(report(id)));
        queue.save(&paths::usage(dir)).unwrap();
        let mut queue = DiscardQueue::default();
        discards.iter().for_each(|id| queue.push(id.to_string()));
        queue.save(&paths::discards(dir)).unwrap();
        let mut queue = EndQueue::default();
        ends.iter().for_each(|id| queue.push(call_end(id)));
        queue.save(&paths::ends(dir)).unwrap();
    }

    #[test]
    fn what_a_sign_in_whose_account_was_never_read_queued_never_goes_with_a_later_sign_in() {
        // An install from before v1.5, or a sign-in the server could not tell: only the server is known. As it ends,
        // everything it queued is an account of that server not known, and waits for good: never with the next account,
        // nor any later one, nor a sign-in whose account could not be read either; only the server's word that it has no
        // accounts lets it go.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let c = Owner::new(SERVER, Some("omar@example.test"));
        let now = chrono::Utc::now();
        let screens = ScreenStore::in_dir(dir);
        unknown.save(dir).unwrap();
        queue_one_of_each(dir);
        queue_live(dir, &["u1"], &["D-OPEN"], &["E-OPEN"]);
        let everything = (strings(&["u1"]), strings(&["D-OPEN"]), strings(&["E-OPEN"]));

        // Sara signs in: the sign-in before ends as it was, its account never read.
        sign_in_ends(dir, current(dir, Some(SERVER)).as_ref()).unwrap();
        assert!(!hand_over(dir, Some(&unknown), &b, true).unwrap(), "the same server");
        assert_eq!(owners(dir), [Some(unknown.clone()), Some(unknown.clone()), Some(unknown.clone()), Some(unknown.clone())], "stamped with its server alone");
        let queue = UploadQueue::load(&paths::uploads(dir));
        assert!(queue.sendable(Some(&b)).is_empty(), "never uploaded into Sara's library");
        assert_eq!((queue.held(Some(&b)), queue.ui_items(Some(&b))[0].held_for.as_deref()), (1, Some("ledger.example.test")));
        assert!(screens.due(now, Some(&b)).is_empty());
        assert_eq!(live(dir), Default::default(), "no report, deletion or end goes with Sara's token");
        assert_eq!(set_aside_for(dir, &unknown, true), everything);

        // Omar after her, then Sara again, then a sign-in whose account could not be read: none of them takes any of it.
        for (outgoing, incoming, read) in [(&b, &c, true), (&c, &b, true), (&b, &unknown, false)] {
            sign_in_ends(dir, Some(outgoing)).unwrap();
            hand_over(dir, Some(outgoing), incoming, read).unwrap();
            assert!(UploadQueue::load(&paths::uploads(dir)).sendable(Some(incoming)).is_empty(), "{incoming:?}");
            assert!(screens.due(now, Some(incoming)).is_empty(), "{incoming:?}");
            assert_eq!(live(dir), Default::default(), "{incoming:?}");
            assert_eq!(owners(dir), [Some(unknown.clone()), Some(unknown.clone()), Some(unknown.clone()), Some(unknown.clone())]);
        }
        assert_eq!(set_aside_for(dir, &unknown, true), everything);

        // The server answers that it has no accounts (`learn`, in the same sign-in): all of it is the one account's it
        // has, the one here now, and goes.
        hand_over(dir, Some(&unknown), &unknown, true).unwrap();
        assert_eq!(owners(dir), [None, None, None, None]);
        assert_eq!(UploadQueue::load(&paths::uploads(dir)).sendable(Some(&unknown)), ["r1"]);
        assert_eq!(screens.due(now, Some(&unknown)).len(), 1);
        assert_eq!(live(dir), everything);
        assert!(!paths::held(dir).exists(), "nothing left waiting");
    }

    #[test]
    fn the_account_read_in_the_same_sign_in_keeps_the_queue_it_made() {
        // The migration from before v1.5: the upload worker reads the account in the sign-in that made the queue
        // (`learn`), which stays that account's, nothing stamped or set aside.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        unknown.save(dir).unwrap();
        queue_one_of_each(dir);
        queue_live(dir, &["u1"], &["D1"], &["E1"]);
        assert!(!hand_over(dir, current(dir, Some(SERVER)).as_ref(), &a, true).unwrap());
        assert_eq!(owners(dir), [None, None, None, None]);
        assert_eq!(UploadQueue::load(&paths::uploads(dir)).sendable(Some(&a)), ["r1"]);
        assert_eq!(live(dir), (strings(&["u1"]), strings(&["D1"]), strings(&["E1"])));
        assert!(!paths::held(dir).exists());
    }

    #[test]
    fn an_item_stamped_with_its_server_alone_waits_while_what_the_sign_in_here_asked_for_still_goes() {
        let unknown = Owner::new(SERVER, None);
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let other = Owner::new("https://other.example.test", None);
        assert!(!may_upload(Some(&unknown), Some(&b)), "never with an account of its server");
        assert!(!may_upload(Some(&unknown), Some(&unknown)), "nor with a sign-in whose account is not read either");
        assert!(!may_upload(Some(&unknown), None));
        assert!(may_upload(None, Some(&unknown)), "the sign-in here's own");
        assert!(may_upload(Some(&a), Some(&a)) && !may_upload(Some(&a), Some(&b)));
        // A live session's report of the sign-in here, nobody signed in or out since: its account read meanwhile.
        assert!(goes_with(Some(&unknown), Some(&b)));
        assert!(!goes_with(Some(&unknown), Some(&Owner::new("https://other.example.test", Some("sara@example.test")))));
        assert!(!goes_with(Some(&a), Some(&b)));
        // The recording still running at a sign-in waits as the rest of the queue of the sign-in before.
        assert!(leaves_waiting(Some(&a), &b, true));
        assert!(!leaves_waiting(Some(&a), &a, true));
        assert!(!leaves_waiting(None, &a, true), "a first sign-in");
        assert!(leaves_waiting(Some(&unknown), &b, true), "an account never read");
        assert!(leaves_waiting(Some(&unknown), &unknown, false), "an account that could not be read is not taken for none");
        assert!(!leaves_waiting(Some(&unknown), &unknown, true), "the server has no accounts");
        assert!(leaves_waiting(Some(&unknown), &other, true), "another server");
        // A queue from an older version: an item stamped with its server alone (a switch of server) waits too, failed or
        // not, and Retry all leaves it as it is.
        let data = tempfile::tempdir().unwrap();
        let mut old = upload(data.path(), "old", Some(unknown.clone()));
        old.state = crate::net::uploader::states::FAILED.into();
        let mut queue = UploadQueue { items: vec![upload(data.path(), "earlier", Some(unknown.clone())), old, upload(data.path(), "mine", None)] };
        assert_eq!(queue.sendable(Some(&b)), ["mine"]);
        assert_eq!(queue.held(Some(&b)), 2);
        assert_eq!(queue.retry_failed(Some(&b)), 0);
    }

    #[test]
    fn a_deletion_or_an_end_of_an_account_not_known_waits_in_its_server_s_bucket_until_the_server_says_it_has_none() {
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let c = Owner::new(SERVER, Some("omar@example.test"));
        b.save(dir).unwrap();
        queue_live(dir, &[], &["U-OPEN", "B-OWN"], &["U-END", "B-END"]);
        hold_discard(dir, &unknown, "U-OPEN").unwrap();
        hold_end(dir, &unknown, call_end("U-END")).unwrap();
        hold_discard(dir, &unknown, "U-OPEN").unwrap();
        assert_eq!(live(dir), (vec![], strings(&["B-OWN"]), strings(&["B-END"])), "not sent with Sara's token");
        // An older held.json kept a deletion and an end under the server alone, without the mark, and one of another
        // server: each joins its server's shared bucket, never sent with an account of it.
        let mut raw: serde_json::Value = serde_json::from_slice(&std::fs::read(paths::held(dir)).unwrap()).unwrap();
        let older = [
            serde_json::json!({"owner": {"server": SERVER}, "discards": ["OLD-OPEN", "U-OPEN"], "ends": [call_end("OLD-END")]}),
            serde_json::json!({"owner": {"server": "https://other.example.test", "email": null}, "discards": ["X-OPEN"]}),
        ];
        raw["accounts"].as_array_mut().unwrap().extend(older);
        std::fs::write(paths::held(dir), serde_json::to_vec(&raw).unwrap()).unwrap();
        assert_eq!(set_aside_for(dir, &unknown, true), (vec![], strings(&["U-OPEN", "OLD-OPEN"]), strings(&["U-END", "OLD-END"])), "one bucket, each once");
        assert_eq!(set_aside_for(dir, &Owner::new("https://other.example.test", None), true), (vec![], strings(&["X-OPEN"]), vec![]));
        assert!(Held::load(dir).accounts.iter().all(|w| w.unknown), "no bucket of a server alone that an account takes");

        // Omar, Sara again, and a sign-in whose account could not be read: none of them takes them.
        for (outgoing, incoming, read) in [(&b, &c, true), (&c, &b, true), (&b, &unknown, false)] {
            hand_over(dir, Some(outgoing), incoming, read).unwrap();
            let (_, discards, ends) = live(dir);
            assert!(!discards.iter().chain(&ends).any(|id| id.starts_with("U-") || id.starts_with("OLD-") || id.starts_with("X-")), "{incoming:?}: {discards:?} {ends:?}");
        }
        // The server says it has no accounts: they go, each once, with the token of the one account it has; Sara's wait
        // for Sara, the other server's for its server.
        hand_over(dir, Some(&unknown), &unknown, true).unwrap();
        assert_eq!(live(dir), (vec![], strings(&["U-OPEN", "OLD-OPEN"]), strings(&["U-END", "OLD-END"])));
        assert_eq!(set_aside_for(dir, &b, false), (vec![], strings(&["B-OWN"]), strings(&["B-END"])));
        assert_eq!(set_aside_for(dir, &Owner::new("https://other.example.test", None), true).1, ["X-OPEN"]);
    }

    #[test]
    fn a_hand_over_that_fails_at_any_write_leaves_everything_as_it_was_and_goes_through_whole_once_it_can() {
        // Each queue file (and a recording's screens) in the way in turn: the hand-over fails with nothing half done, not
        // a file moved, stamped or named for the next account; once it can be written, the same hand-over goes whole.
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let in_the_way = ["uploads.json", "pending.json", "skipped.json", "screens/r9/screens.json", "held.json", "usage.json", "discards.json", "ends.json", "purges.json", "account.json"];
        let mut failed = 0;
        // With Ayesha's own reports, deletions and ends to set aside, and without (the step after account.json fails).
        for ayesha_s_work in [true, false] {
            for blocked in in_the_way {
                let data = tempfile::tempdir().unwrap();
                let dir = data.path();
                a.save(dir).unwrap();
                queue_one_of_each(dir);
                // Each with a session a call rule's "Don't record" erases from the Trash as well.
                let marks: &[&str] = if ayesha_s_work { &["D-A", "D-B"] } else { &["D-B"] };
                PurgeSet { items: strings(marks) }.save(&paths::purges(dir)).unwrap();
                if ayesha_s_work {
                    queue_live(dir, &["u-a"], &["D-A"], &["E-A"]);
                }
                hold_usage(dir, &b, report("u-b")).unwrap();
                hold_discard(dir, &b, "D-B").unwrap();
                hold_end(dir, &b, call_end("E-B")).unwrap();
                let before = files(dir);
                let tmp = dir.join(blocked).with_extension("json.tmp");
                std::fs::create_dir(&tmp).unwrap();
                let result = hand_over(dir, Some(&a), &b, true);
                std::fs::remove_dir(&tmp).unwrap();
                match result {
                    Err(_) => {
                        failed += 1;
                        assert_eq!(files(dir), before, "{blocked}: nothing half done");
                        assert!(hand_over(dir, Some(&a), &b, true).unwrap(), "{blocked}: goes through once it can");
                    }
                    // Only held.json without Ayesha's work: emptied, it is removed, not written.
                    Ok(_) => assert!(!ayesha_s_work && blocked == "held.json", "{blocked}: every write fails while it is in the way"),
                }
                assert_eq!(Owner::load(dir), Some(b.clone()), "{blocked}");
                assert_eq!(owners(dir), [Some(a.clone()), Some(a.clone()), Some(a.clone()), Some(a.clone())], "{blocked}");
                assert_eq!(live(dir), (strings(&["u-b"]), strings(&["D-B"]), strings(&["E-B"])), "{blocked}: Sara's back");
                let ayesha_s = if ayesha_s_work { (strings(&["u-a"]), strings(&["D-A"]), strings(&["E-A"])) } else { Default::default() };
                assert_eq!(set_aside_for(dir, &a, false), ayesha_s, "{blocked}");
                assert!(set_aside_for(dir, &b, false) == Default::default(), "{blocked}");
                assert_eq!(PurgeSet::load(&paths::purges(dir)).items, ["D-B"], "{blocked}: Sara's mark back with her deletion");
                let ayesha_s_marks = Held::load(dir).accounts.into_iter().find(|w| w.owner == a).map(|w| w.purges).unwrap_or_default();
                assert_eq!(ayesha_s_marks, if ayesha_s_work { strings(&["D-A"]) } else { vec![] }, "{blocked}");
            }
        }
        assert_eq!(failed, in_the_way.len() * 2 - 1);
    }

    #[test]
    fn a_sign_in_that_can_not_be_taken_over_leaves_the_queue_of_the_sign_in_before_as_it_was() {
        // As adopt_registration does: the sign-in before ends (here, its account never read: everything stamped and set
        // aside), then the hand-over; when that fails, both are put back and the sign-in before goes on with its queue.
        use crate::net::uploader::keep_checkpoint;
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let unknown = Owner::new(SERVER, None);
        let b = Owner::new(SERVER, Some("sara@example.test"));
        unknown.save(dir).unwrap();
        queue_one_of_each(dir);
        queue_live(dir, &["u1"], &["D1"], &["E1"]);
        keep_checkpoint(dir, report("run-1"), None, false, "first-start").unwrap();
        let before = files(dir);
        let tmp = paths::account(dir).with_extension("json.tmp");
        std::fs::create_dir(&tmp).unwrap();
        let taken_over = all_or_nothing(dir, || sign_in_ends(dir, Some(&unknown)).and_then(|()| hand_over(dir, Some(&unknown), &b, true)));
        std::fs::remove_dir(&tmp).unwrap();
        assert!(taken_over.is_err());
        assert_eq!(files(dir), before, "nothing stamped, set aside or marked");
        assert_eq!(UploadQueue::load(&paths::uploads(dir)).sendable(current(dir, Some(SERVER)).as_ref()), ["r1"]);
        // The same step the next time, unhindered: whole.
        all_or_nothing(dir, || sign_in_ends(dir, Some(&unknown)).and_then(|()| hand_over(dir, Some(&unknown), &b, true))).unwrap();
        assert_eq!(owners(dir), [Some(unknown.clone()), Some(unknown.clone()), Some(unknown.clone()), Some(unknown.clone())]);
        assert_eq!(set_aside_for(dir, &unknown, true), (strings(&["u1"]), strings(&["D1"]), strings(&["E1"])));
    }

    #[test]
    fn taking_back_the_work_set_aside_is_safe_to_repeat_after_a_crash() {
        // A crash after account.json named Sara but before held.json let go of her work leaves it in both: the upload
        // worker takes it back at the start of its next round, each report, deletion and end once.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        b.save(dir).unwrap();
        hold_usage(dir, &b, report("u-b")).unwrap();
        hold_discard(dir, &b, "D-B").unwrap();
        hold_end(dir, &b, call_end("E-B")).unwrap();
        hold_usage(dir, &a, report("u-a")).unwrap();
        queue_live(dir, &["u-b"], &["D-B"], &["E-B"]);
        for _ in 0..2 {
            bring_back(dir, &b, true).unwrap();
            assert_eq!(live(dir), (strings(&["u-b"]), strings(&["D-B"]), strings(&["E-B"])));
            assert_eq!(set_aside_for(dir, &b, false), Default::default());
            assert_eq!(set_aside_for(dir, &a, false).0, ["u-a"], "Ayesha's waits for her");
        }
        // In the app: at the start of every round, for the account read with the token, under the queue lock.
        let actions = include_str!("actions.rs");
        let round = &actions[actions.find("fn read_round(").unwrap()..];
        let round = &round[..round.find("\n}\n").unwrap()];
        let at = |needle: &str| round.find(needle).unwrap_or_else(|| panic!("{needle}: {round}"));
        assert!(at("let _guard = state.queue_lock.lock()") < at("crate::owner::bring_back(data_dir, owner, checked)"));
        assert!(at("crate::owner::bring_back(data_dir, owner, checked)") < at("let uploads = UploadQueue::load("));
    }

    #[test]
    fn a_purge_mark_goes_with_its_account_s_deletion_and_is_never_sent_with_another_account_s_token() {
        // Security review: a call rule's "Don't record" queues a session to delete and to erase from the Trash
        // (purges.json, 2.0.0-w); the mark waits with its account's deletions as they do, and the upload worker never
        // deletes or erases another account's session, even with a mark a crash or an older version left behind.
        use crate::net::uploader::with_purges;
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let marks = || PurgeSet::load(&paths::purges(dir)).items;
        let marks_of = |owner: &Owner| Held::load(dir).accounts.into_iter().find(|w| w.owner == *owner).map(|w| w.purges).unwrap_or_default();
        a.save(dir).unwrap();
        // Ayesha's rule dropped a call (deletion and mark); a crash kept another one's deletion out of discards.json.
        queue_live(dir, &[], &["A-RULE"], &[]);
        PurgeSet { items: strings(&["A-RULE", "A-CRASH"]) }.save(&paths::purges(dir)).unwrap();

        // Sara signs in: both marks wait with Ayesha's deletions, none left for Sara's drain.
        assert!(hand_over(dir, Some(&a), &b, true).unwrap());
        assert!(marks().is_empty());
        assert_eq!(marks_of(&a), ["A-RULE", "A-CRASH"]);
        assert_eq!(set_aside_for(dir, &a, false).1, ["A-RULE"]);
        // A mark or a deletion of Ayesha's left in the live files (an older version, a crash): never in Sara's drain.
        queue_live(dir, &[], &["B-RULE", "A-RULE"], &[]);
        PurgeSet { items: strings(&["A-CRASH", "B-RULE"]) }.save(&paths::purges(dir)).unwrap();
        let to_delete = with_purges(DiscardQueue::load(&paths::discards(dir)).items, &PurgeSet::load(&paths::purges(dir)), &held_sessions(dir));
        assert_eq!(to_delete, ["B-RULE"]);

        // A recording of Ayesha's discarded while Sara is signed in: its mark goes with the deletion it waits with.
        queue_live(dir, &[], &["B-RULE", "A-LATER"], &[]);
        PurgeSet { items: strings(&["A-LATER", "B-RULE"]) }.save(&paths::purges(dir)).unwrap();
        hold_discard(dir, &a, "A-LATER").unwrap();
        assert_eq!(marks(), ["B-RULE"]);
        assert_eq!(DiscardQueue::load(&paths::discards(dir)).items, ["B-RULE"]);
        assert_eq!(marks_of(&a), ["A-RULE", "A-CRASH", "A-LATER"]);

        // Ayesha back: her deletions come back with their marks; Sara's wait with hers.
        assert!(hand_over(dir, Some(&b), &a, true).unwrap());
        assert_eq!(DiscardQueue::load(&paths::discards(dir)).items, ["A-RULE", "A-LATER"]);
        assert_eq!(marks(), ["A-RULE", "A-CRASH", "A-LATER"]);
        assert_eq!(marks_of(&b), ["B-RULE"]);
        assert_eq!(with_purges(DiscardQueue::load(&paths::discards(dir)).items, &PurgeSet::load(&paths::purges(dir)), &held_sessions(dir)), ["A-RULE", "A-LATER", "A-CRASH"]);
    }

    #[test]
    fn a_recording_stays_the_account_s_whose_sign_in_it_started_in_whoever_signs_in_before_it_is_stored() {
        // Security review: Ayesha records; Sara signs in, then Ayesha, then Sara, all before the recording's decision is
        // stored. Whose it is is told from the sign-in it started in as it is stored: Ayesha's, never Sara's.
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let unknown = Owner::new(SERVER, None);
        let sign_ins = SignIns::default();
        let at = |owner: &Owner| SignIn { number: sign_ins.number(), signed_in: true, owner: Some(owner.clone()) };
        let bound = RecordingSignIns::default();
        let started = at(&a);
        assert_eq!(bound.begun(), 0);
        assert!(bound.bind("rec-1", started.clone()));
        assert_eq!(bound.begun(), 1);
        assert_eq!(recording_owner(bound.of("rec-1").as_ref(), &at(&a), None), None, "stored in its own sign-in: the account here's");
        // Each hand-over binds the recording running to the sign-in ending, which never replaces the first.
        let mut here = a.clone();
        for next in [&b, &a, &b] {
            assert!(!bound.bind("rec-1", at(&here)), "the first sign-in stays");
            sign_ins.end(Some(here.clone()));
            here = next.clone();
        }
        assert_eq!(bound.of("rec-1"), Some(started.clone()));
        assert_eq!(bound.begun(), 1, "a hand-over begins no recording");
        assert_eq!(recording_owner(bound.of("rec-1").as_ref(), &at(&b), sign_ins.ended_as(started.number).as_ref()), Some(a.clone()));
        // A sign-in whose account was never read: an account of its server not known, which waits; the account read in
        // that sign-in before it ended counts.
        let never_read = SignIn { number: 7, signed_in: true, owner: Some(unknown.clone()) };
        let later = SignIn { number: 8, signed_in: true, owner: Some(b.clone()) };
        let held = recording_owner(Some(&never_read), &later, Some(&unknown)).unwrap();
        assert!(!held.is_known() && held.server == SERVER);
        assert!(!may_upload(Some(&held), Some(&b)) && !may_upload(Some(&held), Some(&unknown)), "never sent under a later sign-in");
        assert_eq!(recording_owner(Some(&never_read), &later, Some(&a)), Some(a.clone()), "its account read before it ended");
        // Started while signed out: the account account.json still named. Before any sign-in at all: nobody's.
        assert_eq!(recording_owner(Some(&SignIn { number: 3, signed_in: false, owner: Some(a.clone()) }), &later, None), Some(a.clone()));
        assert_eq!(recording_owner(Some(&SignIn::default()), &later, None), None);
        assert_eq!(recording_owner(None, &later, None), None, "none bound: not started this run");
        // The rule `whose` tells a live session's usage by, with an account not known as its server alone.
        for (asked, ended_as) in [(Some(&a), None), (Some(&unknown), Some(&b)), (Some(&unknown), Some(&unknown)), (None, Some(&a))] {
            let (owner, ended) = whose(&SignIn { number: 1, signed_in: true, owner: asked.cloned() }, &later, ended_as);
            assert!(ended);
            assert_eq!(owner_at_end(asked, ended_as), owner.map(|o| if o.is_known() { o } else { o.server_only() }));
        }
        // Kept until its decision is stored; the newest 16.
        assert_eq!(bound.started_in(started.number).len(), 1);
        assert!(bound.started_in(started.number + 1).is_empty());
        bound.forget("rec-1");
        assert_eq!(bound.of("rec-1"), None);
        (0..20).for_each(|i| assert!(bound.bind(&format!("r{i}"), started.clone())));
        assert_eq!(bound.started_in(started.number).len(), 16);
        assert!(bound.of("r3").is_none() && bound.of("r19").is_some());
    }

    #[test]
    fn a_recording_s_account_is_written_beside_its_audio_and_a_restart_puts_it_back_for_that_account() {
        // Security review: after a restart the sign-in counter starts again, so whose a recording cut short is comes from
        // its owner.json: the account here's only when it started in this very sign-in.
        let data = tempfile::tempdir().unwrap();
        let recordings = data.path().join("recordings");
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        let unknown = Owner::new(SERVER, None);
        let dir = recordings.join("rec-1");
        std::fs::create_dir_all(&dir).unwrap();
        RecordingOwner { owner: Some(a.clone()), sign_in: Some("S-1".into()) }.save(&dir).unwrap();
        let kept = RecordingOwner::load(&dir);
        assert_eq!(recovered_owner(kept.as_ref(), Some("S-1"), true, Some(&b)), None, "the same sign-in: the account here's");
        assert_eq!(recovered_owner(kept.as_ref(), Some("S-2"), true, Some(&b)), Some(a.clone()), "after another sign-in: Ayesha's");
        assert_eq!(recovered_owner(kept.as_ref(), None, true, Some(&b)), Some(a.clone()), "signed out since");
        // Started while signed out (no id): never taken for the account of a later time signed out.
        assert_eq!(recovered_owner(Some(&RecordingOwner { owner: Some(a.clone()), sign_in: None }), None, true, Some(&b)), Some(a.clone()));
        // The hand-over writes what the sign-in it started in ended as: an account not known as its server alone, the
        // account when it was read by then; a folder that went is left.
        std::fs::create_dir_all(recordings.join("rec-2")).unwrap();
        let never_read = SignIn { number: 4, signed_in: true, owner: Some(unknown.clone()) };
        note_recording_owners(&recordings, &[("rec-2".into(), never_read.clone()), ("gone".into(), never_read.clone())], Some(&unknown), Some("S-3")).unwrap();
        assert!(!recordings.join("gone").exists());
        let held = recovered_owner(RecordingOwner::load(&recordings.join("rec-2")).as_ref(), Some("S-4"), false, Some(&b)).unwrap();
        assert!(!held.is_known() && !may_upload(Some(&held), Some(&b)), "waits: whose it is can't be told");
        note_recording_owners(&recordings, &[("rec-2".into(), never_read)], Some(&a), Some("S-3")).unwrap();
        assert_eq!(RecordingOwner::load(&recordings.join("rec-2")), Some(RecordingOwner { owner: Some(a.clone()), sign_in: Some("S-3".into()) }));
        // No owner.json (kept before it was written): an account not known of the server here once someone signed in
        // after it started; else the account here's.
        let none = recovered_owner(None, Some("S-9"), true, Some(&b)).unwrap();
        assert!(!none.is_known() && none.server == SERVER && !may_upload(Some(&none), Some(&b)));
        assert_eq!(recovered_owner(None, Some("S-9"), false, Some(&b)), None);
    }

    #[test]
    fn a_sign_in_a_crash_cut_short_before_its_queue_was_handed_over_never_sends_that_queue_with_the_new_token() {
        // Security review: the new token is kept, then the app stops before the queue is handed over: account.json still
        // names Ayesha, the keychain has Sara's token. At the next start the mark is still there: Ayesha's sign-in ends as
        // hers and her work waits for her; the token counts as an account of its server not known until the server says
        // whose it is, and Ayesha's work never goes with it.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let a = Owner::new(SERVER, Some("ayesha@example.test"));
        let b = Owner::new(SERVER, Some("sara@example.test"));
        a.save(dir).unwrap();
        queue_one_of_each(dir);
        queue_live(dir, &["u-a"], &["d-a"], &["e-a"]);
        // The sign-in begins (its mark), its token is kept, and the app stops here.
        begin_sign_in(dir, SERVER, &strings(&["sha256/SARA"])).unwrap();
        let found = cut_short(dir, Some(SERVER));
        assert_eq!(found, CutShort::Finish { pins: strings(&["sha256/SARA"]) }, "the token is for the server the settings name");
        let mut renewed = 0;
        finish_cut_short(dir, Some(SERVER), || {
            renewed += 1;
            Ok(())
        })
        .unwrap();
        assert_eq!(renewed, 1, "its pins and a fresh sign-in id, so Ayesha's recordings put back later are told apart");
        assert!(!sign_in_cut_short(dir), "the mark goes once it is done");
        assert_eq!(owners(dir), std::array::from_fn(|_| Some(a.clone())));
        assert_eq!(live(dir), Default::default());
        assert_eq!(set_aside_for(dir, &a, false), (strings(&["u-a"]), strings(&["d-a"]), strings(&["e-a"])));
        let token_s = current(dir, Some(SERVER));
        assert_eq!(token_s, Some(Owner::new(SERVER, None)), "an account of the server not known yet");
        assert!(owners(dir).iter().all(|o| !may_upload(o.as_ref(), token_s.as_ref())));
        // The server says the token is Sara's (`learn`): Ayesha's work still waits, and comes back when she signs in.
        hand_over(dir, token_s.as_ref(), &b, true).unwrap();
        assert!(owners(dir).iter().all(|o| !may_upload(o.as_ref(), Some(&b))));
        assert_eq!(live(dir), Default::default());
        all_or_nothing(dir, || sign_in_ends(dir, Some(&b)).and_then(|()| hand_over(dir, Some(&b), &a, true))).unwrap();
        assert_eq!(live(dir), (strings(&["u-a"]), strings(&["d-a"]), strings(&["e-a"])));
        assert!(owners(dir).iter().all(|o| may_upload(o.as_ref(), Some(&a))));
        // A finish that fails at a write leaves everything as it was, the mark too (finished later); one whose mark went
        // meanwhile is finished all the same.
        begin_sign_in(dir, SERVER, &[]).unwrap();
        let blocked = paths::held(dir).with_extension("json.tmp");
        std::fs::create_dir(&blocked).unwrap();
        let before = files(dir);
        assert!(finish_cut_short(dir, Some(SERVER), || panic!("not before the hand-over")).is_err());
        assert_eq!(files(dir), before, "nothing half done");
        std::fs::remove_dir(&blocked).unwrap();
        std::fs::remove_file(paths::signing_in(dir)).unwrap();
        finish_cut_short(dir, Some(SERVER), || Ok(())).unwrap();
        assert_eq!(set_aside_for(dir, &a, false), (strings(&["u-a"]), strings(&["d-a"]), strings(&["e-a"])), "set aside without its mark");
    }

    #[test]
    fn a_second_sign_in_keeps_the_mark_of_one_not_finished_and_a_failed_one_takes_away_only_its_own() {
        // Security review: a sign-in whose mark is still there (cut short, or one whose token the keychain kept after it
        // failed) is never replaced or cleared by a later sign-in that fails: the token it may have left still counts.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        let other = "https://other.example.test";
        let _first = begin_sign_in(dir, other, &strings(&["sha256/OTHER"])).unwrap();
        // A second sign-in, to the server the settings name, fails and gives the keychain its token before back.
        let second = begin_sign_in(dir, SERVER, &[]).unwrap();
        sign_in_done(dir, &second, false).unwrap();
        assert!(sign_in_cut_short(dir), "the first one's mark stays");
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget, "its token may still be the other server's");
        sign_in_done(dir, "not-one-of-them", true).unwrap();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget);
        // A third one goes through: its token replaced every one kept before it, so their marks go with its own.
        let third = begin_sign_in(dir, SERVER, &[]).unwrap();
        sign_in_done(dir, &third, true).unwrap();
        assert!(!sign_in_cut_short(dir));
        // One that began after it (two at once) keeps its own.
        let fourth = begin_sign_in(dir, SERVER, &[]).unwrap();
        let fifth = begin_sign_in(dir, SERVER, &[]).unwrap();
        sign_in_done(dir, &fourth, true).unwrap();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Finish { pins: Vec::new() });
        sign_in_done(dir, &fifth, true).unwrap();
        assert!(!sign_in_cut_short(dir));
        // A mark that can't be read stays as a sign-in to a server not known, a later sign-in added to it.
        std::fs::write(paths::signing_in(dir), b"{not json").unwrap();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget);
        let sixth = begin_sign_in(dir, SERVER, &[]).unwrap();
        sign_in_done(dir, &sixth, false).unwrap();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget, "still any server");
        let seventh = begin_sign_in(dir, SERVER, &[]).unwrap();
        sign_in_done(dir, &seventh, true).unwrap();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Nothing);
    }

    #[test]
    fn a_mark_of_the_older_form_counts_as_one_whose_server_is_not_known() {
        // Security review: a mark kept as an id alone (or naming no sign-in) says nothing of the server its token is for:
        // it is not read as empty, and a later sign-in keeps it as a sign-in to a server not known.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        for older in [&br#"{"id":"0b6f0c1e-9d1a-4d6e-8f2b-older"}"#[..], br#"{"attempts":[]}"#, b"{}"] {
            std::fs::write(paths::signing_in(dir), older).unwrap();
            assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget);
            let failed = begin_sign_in(dir, SERVER, &[]).unwrap();
            sign_in_done(dir, &failed, false).unwrap();
            assert!(sign_in_cut_short(dir));
            assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget, "its token may still be any server's");
            let handed = begin_sign_in(dir, SERVER, &[]).unwrap();
            sign_in_done(dir, &handed, true).unwrap();
            assert!(!sign_in_cut_short(dir), "a sign-in handed over replaced it");
        }
    }

    #[test]
    fn a_token_a_crash_left_for_another_server_than_the_settings_name_is_forgotten_never_sent_there() {
        // Security review: the keychain has the new sign-in's token, but the settings still name the server before (the
        // app stopped before they were kept). That token is never used against that server: it is forgotten, and the
        // person signs in again. So is one whose mark can't be read.
        let data = tempfile::tempdir().unwrap();
        let dir = data.path();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Nothing);
        begin_sign_in(dir, "https://other.example.test/", &strings(&["sha256/OTHER"])).unwrap();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget);
        assert_eq!(cut_short(dir, None), CutShort::Forget, "no server named");
        assert_eq!(cut_short(dir, Some("https://OTHER.example.test")), CutShort::Finish { pins: strings(&["sha256/OTHER"]) }, "the same server");
        std::fs::write(paths::signing_in(dir), b"").unwrap();
        assert_eq!(cut_short(dir, Some(SERVER)), CutShort::Forget, "a mark that can't be read");
        forgotten(dir).unwrap();
        assert!(!sign_in_cut_short(dir));
    }
}
