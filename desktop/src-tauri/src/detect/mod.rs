//! Auto mode records real calls only. A call is an application process tree that holds the microphone AND plays
//! audio for the whole start window; holding only the microphone is dictation or a voice message and is never
//! recorded. Native call apps (WhatsApp, Zoom, Teams) are identified by process identity; browsers only by the site
//! they show (window titles on Windows, active-tab URLs on macOS), with a built-in never-record list. The label is
//! decided once when the recording starts and kept until it stops. Voice notes are never auto-recorded.

pub mod callers;
pub mod classify;
pub mod decide;
pub mod names;
pub mod outcome;
pub mod own;
pub mod prompt;
pub mod sites;
pub mod state;
pub mod web_calls;

use std::collections::{HashMap, HashSet};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Mutex, MutexGuard, OnceLock};

pub use prompt::{ASK_HOLD_MS, ASK_RESUME_MS, ASK_SECONDS, AskClock, ChipSubject, Hold, PROMPT_SECONDS, always_rule_for, asked_page, chip_subject, first_look, first_look_rule, front_pages, hosts_only, never_rule_for, with_site_rule};
use std::time::{Duration, Instant};

use serde::Serialize;
use tauri::{AppHandle, Emitter, Manager};

use crate::error::{AppError, AppResult};
use classify::SourceApp;
use decide::{AskTracker, CallTracker, IgnoreReason, Look, Recording, TreeAudio, Verdict, Wishes, beside_call, decide, identify, is_browser_tree, look, pick_candidate};
use outcome::Sees;
use sites::{SiteRule, strip_browser_suffix};
use state::MicUseEvent;
/// Shown for a process whose identity cannot be read.
pub const PROTECTED: &str = "a protected process";

/// One line of "Why a call wasn't recorded" (Settings › Calls & meetings): an application holding the microphone and
/// what auto mode does with it, which the app says in plain words ("Google Meet: Will be recorded").
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct MicUser {
    /// "chrome.exe", "WhatsApp.exe", a bundle id, or "a protected process".
    pub name: String,
    /// The `source_app` it is identified as, e.g. "google_meet"; None when not identified.
    pub app: Option<String>,
    /// Always true for listed entries.
    pub holds_mic: bool,
    /// The same process tree has an active render (output) session.
    pub plays_audio: bool,
    /// Browsers: matched host or rule id, e.g. "meet.google.com"; None otherwise.
    pub site: Option<String>,
    /// "auto_record" | "recording" | "ignored" | "ask" | "off".
    pub decision: String,
    /// When ignored: "dictation" | "unknown_site" | "unknown_app" | "never_record" | "auto_off" | "app_off" | "call_rule".
    pub reason: Option<String>,
}

/// The explainer line for one tree. `recording` is the tree auto mode is recording and the label it decided at
/// start (kept even when the tree now shows another site).
pub fn explain(t: &TreeAudio, verdict: &Verdict, user_rules: &[SiteRule], recording: Option<(u32, SourceApp)>) -> MicUser {
    let (mut identified, mut site, _) = identify(t, user_rules);
    // Beside a never-record site, a call page whose app isn't recorded by itself is what its switch or call rule leaves out.
    if identified.is_none()
        && matches!(verdict, Verdict::Ignore(IgnoreReason::AppOff | IgnoreReason::CallRule))
        && let Some((app, at)) = beside_call(t, user_rules)
    {
        (identified, site) = (Some(app), Some(at));
    }
    let recorded = recording.filter(|(pid, _)| *pid == t.root_pid).map(|(_, app)| app);
    let (decision, reason) = match (recorded, verdict) {
        (Some(_), _) => ("recording", None),
        (None, Verdict::Record(_)) => ("auto_record", None),
        (None, Verdict::Ask) => ("ask", None),
        (None, Verdict::Ignore(IgnoreReason::AutoOff)) => ("off", Some(IgnoreReason::AutoOff)),
        (None, Verdict::Ignore(reason)) => ("ignored", Some(*reason)),
    };
    MicUser {
        name: t.name.clone(),
        app: recorded.or(identified).map(|a| a.as_str().to_string()),
        holds_mic: t.capture_active,
        plays_audio: t.render_active,
        site,
        decision: decision.into(),
        reason: reason.map(|r| r.as_str().to_string()),
    }
}

/// Whether an app using the microphone is left unrecorded (pure): ignored, or auto-record is off.
pub fn not_recorded(user: &MicUser) -> bool {
    matches!(user.decision.as_str(), "ignored" | "off")
}

/// An app that used the microphone without being recorded, and when it was last seen so. Kept in memory while
/// EchoLedger runs, one entry per app, so Settings › Calls & meetings can explain a call from earlier, not only one
/// happening while that page is open. Names and reasons only: no sound, no words, no window titles.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct NotRecorded {
    pub user: MicUser,
    pub at: chrono::DateTime<chrono::Utc>,
}

/// How many apps not recorded are kept, the most recently seen.
pub const KEPT_NOT_RECORDED: usize = 8;

/// The same app as far as "not recorded" goes: the same program, on the same website for a browser.
fn same_app(a: &MicUser, b: &MicUser) -> bool {
    a.name == b.name && a.site == b.site
}

/// What is kept after a look (pure): every app of this look that is not recorded, each in its own entry seen now, then
/// the apps kept before that this look did not see again, as they were; newest first, at most [`KEPT_NOT_RECORDED`].
pub fn keep_not_recorded(users: &[MicUser], kept: Vec<NotRecorded>, now: chrono::DateTime<chrono::Utc>) -> Vec<NotRecorded> {
    let mut next: Vec<NotRecorded> = Vec::new();
    for user in users.iter().filter(|u| not_recorded(u)) {
        if !next.iter().any(|k| same_app(&k.user, user)) {
            next.push(NotRecorded { user: user.clone(), at: now });
        }
    }
    let older: Vec<NotRecorded> = kept.into_iter().filter(|k| !next.iter().any(|n| same_app(&n.user, &k.user))).collect();
    next.extend(older);
    // Stable: this look's apps keep their order, then the older ones by their time.
    next.sort_by_key(|k| std::cmp::Reverse(k.at));
    next.truncate(KEPT_NOT_RECORDED);
    next
}

/// Whether an app looks like a call (pure): a call app EchoLedger knows, or one that plays sound. An app that only
/// holds the microphone (a noise filter, a voice changer, dictation) comes after any of those.
fn call_like(user: &MicUser) -> bool {
    user.app.is_some() || user.plays_audio
}

/// The one "Why a call wasn't recorded" explains (pure): of the apps kept (newest first), only those not using the
/// microphone now (the list above it explains those), the newest that looks like a call, else the newest of the rest.
/// So an app always holding the microphone (a noise filter, a browser tab) never hides the call that was missed.
pub fn last_not_recorded(kept: &[NotRecorded], now_using: &[MicUser]) -> Option<NotRecorded> {
    let gone = || kept.iter().filter(|k| !now_using.iter().any(|u| same_app(u, &k.user)));
    gone().find(|k| call_like(&k.user)).or_else(|| gone().next()).cloned()
}

/// Milliseconds of a steady clock (the prompt's).
fn steady_ms() -> u64 {
    static START: OnceLock<Instant> = OnceLock::new();
    START.get_or_init(Instant::now).elapsed().as_millis() as u64
}

/// The application trees holding a microphone right now (EchoLedger excluded). Windows reads window titles of
/// browser trees; macOS reads tab URLs only when `browser_automation` is on. With the prompt's second look (`v2`) a
/// Mac names a Safari tab's WebKit process Safari's and keeps only the host of each tab's address.
pub fn observe(browser_automation: bool, v2: bool) -> Vec<TreeAudio> {
    #[cfg(windows)]
    {
        let _ = (browser_automation, v2); // titles need no permission on Windows
        // Call apps' titles too, for caller names (since v1.2).
        crate::audio::platform::windows::observe_trees(|image| classify::is_browser_image(image) || classify::classify_windows(image, None).is_some())
    }
    #[cfg(target_os = "macos")]
    {
        let mut trees = crate::audio::platform::macos::observe_trees(browser_automation, v2);
        // Only the site of each tab is kept, whatever the flag: a page's full address never leaves this look.
        for t in trees.iter_mut() {
            t.urls = front_pages(&t.urls);
        }
        trees
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = (browser_automation, v2);
        Vec::new()
    }
}

/// Windows, the prompt's second look: the hosts a browser tree's address bars show, read once per tree while it holds
/// the microphone (`read`, UI Automation; again beside a never-record site, [`read_again`]) and kept until it lets go, put
/// in its `urls` before anything is decided, so a rule kept by host holds where titles alone would not say the site (pure
/// but for `read`).
pub fn fill_address_hosts(trees: &mut [TreeAudio], kept: &mut HashMap<u32, AddressRead>, mut read: impl FnMut(u32) -> Option<Vec<String>>) {
    kept.retain(|pid, _| trees.iter().any(|t| t.root_pid == *pid && t.capture_active));
    // Never while a private window is open: which tab uses the microphone can't be told.
    for t in trees.iter_mut().filter(|t| t.capture_active && t.urls.is_empty() && is_browser_tree(t) && !names::private_window(&t.titles)) {
        let entry = kept.entry(t.root_pid).or_default();
        // A read that ran out of time is never kept: it is tried once more, on a later look.
        if entry.hosts.is_none() && entry.tries < ADDRESS_TRIES {
            entry.tries += 1;
            entry.hosts = read(t.root_pid).map(|urls| front_pages(&urls));
        }
        t.urls = entry.hosts.clone().unwrap_or_default();
    }
}

/// How many times a browser's address bars are read while it holds the microphone (one more after a timed-out read).
pub const ADDRESS_TRIES: u8 = 2;

/// Adds the pages that aren't there yet.
fn add_missing(pages: &mut Vec<String>, more: Vec<String>) {
    for page in more {
        if !pages.contains(&page) {
            pages.push(page);
        }
    }
}

/// Windows, beside a never-record site: the address bars are read again once the browser's windows changed their titles, at
/// most every [`prompt::TAB_READ_EVERY_MS`], as a call opened since isn't known by its title there (`sites::match_site_but`).
/// The never-record pages known stay beside what is read. `seen` keeps when each browser was last read and its titles then; a
/// read that fails or finds nothing keeps what was known and is tried again in as long (pure but for `read`).
pub fn read_again(
    trees: &mut [TreeAudio],
    kept: &mut HashMap<u32, AddressRead>,
    seen: &mut HashMap<u32, (u64, Vec<String>)>,
    now_ms: u64,
    rules: &[SiteRule],
    mut read: impl FnMut(u32) -> Option<Vec<String>>,
) {
    seen.retain(|pid, _| kept.contains_key(pid));
    for t in trees.iter_mut().filter(|t| t.capture_active) {
        let (_, never) = sites::never_pages(&[], &t.urls, rules);
        if never.is_empty() {
            continue;
        }
        let mut titles = t.titles.clone();
        titles.sort();
        let (at, known) = seen.entry(t.root_pid).or_insert_with(|| (now_ms, titles.clone()));
        if *known == titles || now_ms.saturating_sub(*at) < prompt::TAB_READ_EVERY_MS {
            continue;
        }
        *at = now_ms;
        let Some(mut pages) = read(t.root_pid).map(|urls| front_pages(&urls)).filter(|pages| !pages.is_empty()) else { continue };
        *known = titles;
        add_missing(&mut pages, never);
        if let Some(entry) = kept.get_mut(&t.root_pid) {
            entry.hosts = Some(pages.clone());
        }
        t.urls = pages;
    }
}

/// The never-record pages seen in front of a browser's windows while it holds the microphone ([`keep_never_pages`]).
#[derive(Debug)]
pub struct NeverPages {
    /// Since when it has let go of the microphone.
    free_since: Option<u64>,
    titles: Vec<String>,
    urls: Vec<String>,
}

/// A never-record page seen in front while its browser holds the microphone counts until it lets go, as its voice chat may go
/// on in a tab behind another one: `seen` keeps those pages and each look has them again (pure). A gap too short for a new
/// call ([`decide::NEW_CALL_AFTER_MS`]) is no letting go.
pub fn keep_never_pages(trees: &mut [TreeAudio], seen: &mut HashMap<u32, NeverPages>, now_ms: u64, rules: &[SiteRule]) {
    seen.retain(|pid, kept| {
        let free_ms = kept.free_since.map_or(0, |since| now_ms.saturating_sub(since));
        let held = trees.iter().any(|t| t.root_pid == *pid && t.capture_active);
        kept.free_since = if held { None } else { kept.free_since.or(Some(now_ms)) };
        free_ms < decide::NEW_CALL_AFTER_MS
    });
    for t in trees.iter_mut().filter(|t| t.capture_active && is_browser_tree(t)) {
        if let Some(kept) = seen.remove(&t.root_pid) {
            // No address known now (a private window, a read that failed): what stands in front stays unknown.
            if t.urls.is_empty() && !kept.urls.is_empty() {
                t.urls.push(sites::UNREAD.to_string());
            }
            add_missing(&mut t.titles, kept.titles);
            add_missing(&mut t.urls, kept.urls);
        }
        let (titles, urls) = sites::never_pages(&t.titles, &t.urls, rules);
        seen.insert(t.root_pid, NeverPages { free_since: None, titles, urls });
    }
}

/// What was read of one browser tree's address bars: its hosts once a read answered in time, and how many reads ran.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct AddressRead {
    pub hosts: Option<Vec<String>>,
    pub tries: u8,
}

/// One-shot: the call app auto mode would record now with the built-in rules (read-only, no state).
pub fn detect_call_app() -> Option<SourceApp> {
    let trees = observe(false, false);
    let verdicts: Vec<Verdict> = trees.iter().map(|t| decide(t, &[], false, true)).collect();
    pick_candidate(&trees, &verdicts).map(|(_, app)| app)
}

/// One-shot: the explainer lines with the built-in rules (read-only, no state). The app itself serves the list
/// the auto-mode loop keeps ([`DetectState::mic_users`]).
pub fn mic_users() -> Vec<MicUser> {
    observe(false, false).iter().map(|t| explain(t, &decide(t, &[], false, true), &[], None)).collect()
}

/// Why auto mode started a recording, as the start log says it.
pub const AUTO_WHY: &str = "a known call app or meeting site held the microphone and played sound for 3 s";
/// Why the backup start started one.
pub const BACKUP_WHY: &str = "auto mode saw a meeting for 5 s and no recording had started";
/// Why the chip's Record started one.
pub const CHIP_WHY: &str = "Record pressed on the Record? chip for an unknown app holding the microphone and playing sound";

/// The start log's line for a start nobody pressed (pure): the tree that set it off, its pid, the label, what it did,
/// and for a browser the meeting site it showed, by its host or rule (never a tab's address or a window title).
pub fn trigger_line(by: crate::start_log::StartedBy, t: &TreeAudio, label: SourceApp, rules: &[SiteRule], why: &str) -> String {
    let browser = is_browser_tree(t);
    let (identified, site, _) = identify(t, rules);
    let site = site.filter(|_| browser && identified.is_some());
    let trigger = crate::start_log::Trigger { app: &t.name, pid: t.root_pid, label: label.as_str(), holds_mic: t.capture_active, plays_sound: t.render_active, browser, site: site.as_deref() };
    crate::start_log::trigger_line(by, &trigger, why)
}

/// A tree the prompt was offered for, kept (in memory only) until it is answered or goes.
#[derive(Clone, Debug)]
struct AskTarget {
    root_pid: u32,
    /// The process (bundle id or image name): what a rule keeps for an app.
    name: String,
    /// The tree as it was seen, to name its site again once the Automation permission is given (macOS), and the first
    /// look's host or title for its rule.
    tree: TreeAudio,
    /// The name the system gives its app.
    system: Option<String>,
    chip: ChipSubject,
    clock: AskClock,
    /// The prompt in its second look (`ca_mic_prompt_v2`): going counts as Not now.
    v2: bool,
    /// A prep armed for now (its id and title): the prompt offers to start the Assistant with it.
    prep: Option<(String, String)>,
    /// Answered to record, and nothing records its call: open again with the reason ([`start_refused`]).
    refused: bool,
}

impl AskTarget {
    /// The prompt for the same call once more (Undo after Never for …, a start that was refused), its whole time from
    /// `now_ms`.
    fn again(&self, now_ms: u64) -> AskTarget {
        let seconds = if self.v2 { PROMPT_SECONDS } else { ASK_SECONDS };
        AskTarget { clock: AskClock::new(now_ms, seconds), refused: false, ..self.clone() }
    }
}

/// A call nothing records, offered in the menu bar icon's menu and in the window's status line once its question is over
/// ([`decide::WayBack`]): "Record this call?".
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct CallOffer {
    root_pid: u32,
    /// The process (bundle id or image name).
    name: String,
    /// Nobody answered its question: the icon shows its dot too.
    pub missed: bool,
}

/// Auto-mode state shared between the detection loop and the commands.
#[derive(Default)]
pub struct DetectState {
    users: Mutex<Vec<MicUser>>,
    asks: Mutex<HashMap<String, AskTarget>>,
    call: Mutex<CallTracker>,
    ask: Mutex<AskTracker>,
    /// The call still offered, refreshed each look.
    offer: Mutex<Option<CallOffer>>,
    far_side: Mutex<crate::audio::health::FarSideMonitor>,
    /// Whether another app plays sound, read at most every 5 s (the far-side warning on a Mac).
    playing: Mutex<crate::audio::health::PlayingCache>,
    meeting: Mutex<Option<crate::screens::platform::MeetingTree>>,
    /// The browser that may be in a call nobody can name ([`browser_on_mic`]), and whether no other app may be in one
    /// ([`alone_on_mic`]), refreshed each look.
    browser: Mutex<Option<(u32, bool)>>,
    /// The browser with a call page beside a never-record site while no call is known ([`call_beside`]), refreshed each look.
    beside: Mutex<Option<(u32, SourceApp)>>,
    /// The recording a start by hand began for a browser ([`DetectState::browser_to_follow`]): its client_ref and that
    /// browser, whose sound it follows.
    for_browser: Mutex<Option<(String, u32)>>,
    /// When the loop last looked (the Ready check's heartbeat, Phase 1C).
    looked: Mutex<Option<Instant>>,
    /// Starts a detected meeting that did not start recording after 5 s (Phase 1C).
    watchdog: Mutex<crate::call_guard::Watchdog>,
    /// The apps not recorded and when, newest first ([`keep_not_recorded`]), for "Why a call wasn't recorded".
    missed: Mutex<Vec<NotRecorded>>,
    /// Never for …'s change while its line shows, and the prompt Undo brings back (none when it couldn't be saved).
    undo: Mutex<Option<(NeverUndo, Option<AskTarget>)>>,
    /// Whether the pointer is over the prompt now (the click-through poll says it only when it changes).
    pointer_over: AtomicBool,
    /// The trees showing a test or exam page now (the assessment group), refreshed each look.
    test_pages: Mutex<HashSet<u32>>,
    /// The recordings started on a test or exam page: the Assistant never starts on them.
    no_assistant: Mutex<HashSet<String>>,
    /// Windows: the hosts each browser tree holding the microphone shows ([`fill_address_hosts`]).
    address_hosts: Mutex<HashMap<u32, AddressRead>>,
    /// Windows: when those of a browser beside a never-record site were last read, and its titles then ([`read_again`]).
    address_titles: Mutex<HashMap<u32, (u64, Vec<String>)>>,
    /// The never-record pages each browser showed since it holds the microphone ([`keep_never_pages`]).
    never_pages: Mutex<HashMap<u32, NeverPages>>,
}

fn lock<T>(m: &Mutex<T>) -> MutexGuard<'_, T> {
    m.lock().unwrap_or_else(|p| p.into_inner())
}

impl DetectState {
    /// The last observation with its decisions (refreshed once per second by the loop).
    pub fn mic_users(&self) -> Vec<MicUser> {
        lock(&self.users).clone()
    }

    /// The last app that used the microphone without being recorded since EchoLedger started, and when.
    pub fn last_not_recorded(&self) -> Option<NotRecorded> {
        let kept = lock(&self.missed).clone();
        let now_using = lock(&self.users).clone();
        last_not_recorded(&kept, &now_using)
    }

    /// The call that goes on with nothing recording it, after its question ([`record_offered`] records it).
    pub fn offer(&self) -> Option<CallOffer> {
        lock(&self.offer).clone()
    }

    /// Keeps what this look offers; whether that changed.
    fn offers(&self, now: Option<CallOffer>) -> bool {
        let mut offer = lock(&self.offer);
        let changed = *offer != now;
        *offer = now;
        changed
    }

    /// Takes out the prompts of these trees ([`Look::over`]).
    fn take_over(&self, over: &[u32]) -> Vec<String> {
        lock(&self.asks).extract_if(|_, t| over.contains(&t.root_pid)).map(|(id, _)| id).collect()
    }

    /// Takes out the prompts that say nothing records their call: a call records now.
    fn take_refused(&self) -> Vec<String> {
        lock(&self.asks).extract_if(|_, t| t.refused).map(|(id, _)| id).collect()
    }

    /// Whether the loop looked at the microphone within `limit` (it stops only if its thread died).
    pub fn looked_within(&self, limit: Duration) -> bool {
        crate::readiness::looked_within(*lock(&self.looked), Instant::now(), limit)
    }

    /// The meeting app screen moments look at (refreshed once per second by the loop).
    pub fn meeting(&self) -> Option<crate::screens::platform::MeetingTree> {
        lock(&self.meeting).clone()
    }

    /// What Record now records with both sides: the meeting, else a browser that may be in a call ([`browser_on_mic`]).
    pub fn call_to_record(&self) -> Option<SourceApp> {
        self.meeting().map(|m| m.app).or_else(|| lock(&self.browser).map(|_| SourceApp::Other))
    }

    /// The browser that may be in a call nobody can name ([`browser_on_mic`]), also beside another app: a share's
    /// meeting that was in it goes on (`privacy::watch`).
    pub fn browser_on_mic(&self) -> Option<u32> {
        lock(&self.browser).map(|(pid, _)| pid)
    }

    /// The meeting a screen share belongs to (`privacy::watch`), its process tree and app: the known call, else a call page
    /// beside a never-record site. The app's own windows go by it too: in a share (`privacy::in_call_now`), and the main
    /// window's hide until the call ends. Nowhere else does that page count as the call: the pictures, screen help and a start
    /// by hand ask [`DetectState::meeting`]. While only that page is there the first two hold back (`screens::mode_now`,
    /// `screen_help::resolve`).
    pub fn meeting_for_share(&self) -> Option<(u32, SourceApp)> {
        self.meeting().map(|m| (m.root_pid, m.app)).or_else(|| *lock(&self.beside))
    }

    /// The browser a start by hand would record, whose sound is then the one followed: the known call's, when that is in one;
    /// with none known, also beside a never-record site, the browser that may be in a call, when no other app may be. While the
    /// call goes on whose question was answered with Record, that call's browser or none.
    pub(crate) fn browser_to_follow(&self) -> Option<u32> {
        let chosen = lock(&self.call).chosen();
        let browser = match self.meeting() {
            Some(meeting) => meeting.browser.then_some(meeting.root_pid),
            None => lock(&self.browser).filter(|(_, alone)| *alone).map(|(pid, _)| pid),
        };
        browser.filter(|pid| chosen.is_none_or(|chosen| chosen == *pid))
    }

    /// A start by hand began this recording for that browser.
    pub(crate) fn began_for_browser(&self, client_ref: String, root_pid: u32) {
        *lock(&self.for_browser) = Some((client_ref, root_pid));
    }

    /// The browser the running recording (its client_ref) was begun for, while it holds the microphone at this look: once it
    /// has let go its call may be over, and what plays next must not be lost for it.
    /// Known limit: a page that lets go of the microphone at every mute isn't followed while it is muted.
    fn browser_followed(&self, running: Option<&str>, trees: &[TreeAudio]) -> Option<u32> {
        let begun_for = lock(&self.for_browser).as_ref().filter(|(of, _)| running == Some(of.as_str())).map(|(_, pid)| *pid);
        begun_for.filter(|pid| trees.iter().any(|t| t.root_pid == *pid && t.capture_active))
    }
}

/// Whether the window titles of the call followed say who a recording is with (pure): never those of another app than the
/// recording's own. One that names no app ("other": the shortcut, or a page nobody knows) takes the call's.
fn names_its_caller(recording_source: &str, followed: SourceApp) -> bool {
    recording_source == followed.as_str() || recording_source == SourceApp::Other.as_str()
}

/// The meeting app of this moment: the tree auto mode records, else the call app or site that holds the microphone
/// and plays audio (also with auto mode off, for a recording started by hand).
pub fn meeting_tree(trees: &[TreeAudio], rules: &[SiteRule], recorded: Option<(u32, SourceApp)>) -> Option<crate::screens::platform::MeetingTree> {
    let pick = recorded.or_else(|| {
        let verdicts: Vec<Verdict> = trees.iter().map(|t| decide(t, rules, false, true)).collect();
        pick_candidate(trees, &verdicts)
    })?;
    let tree = trees.iter().find(|t| t.root_pid == pick.0)?;
    Some(crate::screens::platform::MeetingTree { root_pid: tree.root_pid, app: pick.1, name: tree.name.clone(), browser: is_browser_tree(tree) })
}

/// The browser that holds the microphone and plays sound while no known call does (pure): a call may be in any of its
/// pages, also behind a never-record site, so Record now takes the computer's sound too. Never for one that only plays: music
/// beside a voice note holds no microphone. Not a meeting ([`meeting_tree`]): nothing else may take it for a call.
pub fn browser_on_mic(trees: &[TreeAudio], meeting: bool) -> Option<u32> {
    trees.iter().filter(|t| !meeting && t.capture_active && t.render_active && is_browser_tree(t)).map(|t| t.root_pid).min()
}

/// The browser that holds the microphone and plays sound with a call page beside a never-record site, while no call is known
/// (pure), and that page's app: whatever else stands in its windows, and until it lets go of the microphone once that site was
/// seen ([`keep_never_pages`]). A screen share may belong to it ([`DetectState::meeting_for_share`]). Not a meeting
/// ([`meeting_tree`]): it is recorded, asked about and named as before.
fn call_beside(trees: &[TreeAudio], rules: &[SiteRule], meeting: bool) -> Option<(u32, SourceApp)> {
    let two_way = trees.iter().filter(|t| !meeting && t.capture_active && t.render_active && is_browser_tree(t));
    two_way.filter_map(|t| sites::call_page_beside(&t.titles, &t.urls, rules).map(|app| (t.root_pid, app))).min_by_key(|(pid, _)| *pid)
}

/// Whether no other app than `root_pid` holds the microphone and plays sound (pure): one that does, a softphone, may be the
/// call as well, and its sound must not be lost for the browser's.
fn alone_on_mic(trees: &[TreeAudio], root_pid: u32) -> bool {
    !trees.iter().any(|t| t.root_pid != root_pid && t.capture_active && t.render_active)
}

/// The interface flag of the prompt's second look (CA-A6): its words and choices, its place at the top right, its 12 s,
/// the Automation permission asked once.
pub const PROMPT_FLAG: &str = "ca_mic_prompt_v2";

/// What the prompt's page is told (pure): names and a host only, never a page's title or address. The first look
/// (`v2` off) says what it always did but for names: a browser's host, else its page's title (`first_site`).
pub fn ask_payload(id: &str, name: &str, chip: &ChipSubject, v2: bool, assist: bool, prep: Option<&(String, String)>) -> crate::commands::AskPayload {
    crate::commands::AskPayload {
        id: id.to_string(),
        name: name.to_string(),
        app: chip.app.clone(),
        browser: chip.browser,
        site: chip.site.as_ref().map(|s| s.host.clone()),
        product: chip.site.as_ref().and_then(|s| s.product.clone()),
        mark: chip.mark.clone(),
        can_rule: chip.can_rule,
        ai: chip.site.as_ref().is_some_and(|s| s.ai),
        assessment: chip.test_page,
        v2,
        // Never on a test or exam page.
        assist: v2 && assist && !chip.test_page,
        prep: prep.filter(|_| v2 && assist && !chip.test_page).map(|(id, title)| crate::commands::PromptPrep { id: id.clone(), title: title.clone() }),
        seconds: if v2 { PROMPT_SECONDS } else { ASK_SECONDS },
    }
}

/// The first look's payload (pure): its names, and its site as before (the tab's host, else its page's title).
pub fn first_look_payload(id: &str, t: &TreeAudio, system: Option<&str>) -> crate::commands::AskPayload {
    let (chip, site) = first_look(t, system);
    crate::commands::AskPayload { site, ..ask_payload(id, &t.name, &chip, false, false, None) }
}

fn target_payload(id: &str, target: &AskTarget, assist: bool) -> crate::commands::AskPayload {
    if target.v2 {
        ask_payload(id, &target.name, &target.chip, true, assist, target.prep.as_ref())
    } else {
        first_look_payload(id, &target.tree, target.system.as_deref())
    }
}

/// Shows the prompt: its own window in the second look, the after-call window's chip in the first.
fn show_target(app: &AppHandle, payload: crate::commands::AskPayload) {
    if payload.v2 { crate::overlay::show_prompt(app, payload) } else { crate::overlay::show_ask(app, payload) }
}

/// The prompt `id` is over, in whichever look it showed: each window goes only while it is still that prompt's.
fn hide_target(app: &AppHandle, id: &str) {
    crate::overlay::hide_prompt(app, id);
    crate::overlay::hide_ask(app, id);
}

/// The name the system gives a tree's app: its bundle's display name on a Mac, its file's description on Windows. A Mac
/// process with no bundle id goes by its program (the app it runs inside, else its file's name: BA-09), never as "a
/// protected process".
fn system_name(t: &TreeAudio) -> Option<String> {
    if names::known_app(&t.name).is_some() {
        return None; // named already, nothing to ask the system
    }
    #[cfg(target_os = "macos")]
    {
        if t.name == PROTECTED {
            return crate::audio::platform::macos::process_path(t.root_pid).and_then(|path| names::program_name(&path));
        }
        crate::audio::platform::macos::app_display_name(&t.name)
    }
    #[cfg(windows)]
    {
        crate::audio::platform::windows::app_description(t.root_pid)
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        None
    }
}

/// A prep armed for now (its id and title), when Live Assist is on.
fn prep_due(state: &crate::AppState) -> Option<(String, String)> {
    let now = chrono::Utc::now();
    state.assist.armed().iter().find(|a| a.armed_at <= now && now <= a.until).map(|a| (a.prep_id.clone(), a.title.clone()))
}

/// Windows (second look): the addresses a browser tree's windows show in their address bars (UI Automation, on a
/// worker of its own with a deadline); none when it ran out of time, and elsewhere.
fn address_bars(root_pid: u32) -> Option<Vec<String>> {
    #[cfg(windows)]
    {
        crate::audio::platform::windows::address_bars(root_pid)
    }
    #[cfg(not(windows))]
    {
        let _ = root_pid;
        None
    }
}

/// Goes once its clock says so; looks again often enough to follow what holds it. In the second look, and for a page asked
/// about without "Ask about unknown apps", going counts as Not now (the tree isn't offered again until it lets go of the
/// microphone), also for a prompt another has replaced on the screen by then: that one stays, with its own time. Its call
/// can still be recorded while it goes on ([`CallOffer`]).
fn expire_ask_later(app: &AppHandle, id: String) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        loop {
            let left = {
                let state = app.state::<crate::AppState>();
                let asks = lock(&state.detect.asks);
                match asks.get(&id) {
                    Some(target) => target.clock.left(steady_ms()),
                    None => return, // answered
                }
            };
            match left {
                Some(ms) => tokio::time::sleep(Duration::from_millis(ms.min(250))).await,
                None => {
                    let state = app.state::<crate::AppState>();
                    let gone = lock(&state.detect.asks).remove(&id);
                    if let Some(target) = gone {
                        let once = target.v2 || !state.settings().ask_unknown_apps;
                        let mut ask = lock(&state.detect.ask);
                        // Never for a call that is over: the one after it is asked about.
                        if ask.missed(target.root_pid) && once {
                            ask.suppress(target.root_pid);
                        }
                        drop(ask);
                        hide_target(&app, &id);
                    }
                    return;
                }
            }
        }
    });
}

/// The prompt's menu open (its page, `ask_hold`), or closed: it stays while it is open.
pub fn hold_ask(app: &AppHandle, id: &str, open: bool) {
    let state = app.state::<crate::AppState>();
    set_hold(app, &state, id, Hold::Menu, open);
}

/// The pointer over the prompt's window, or gone from it (the click-through poll): the prompt showing stays while it is
/// there.
pub fn pointer_over_prompt<R: tauri::Runtime>(app: &tauri::AppHandle<R>, over: bool) {
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    // Said first: a prompt being opened again reads it under the lock below ([`ask_again`]).
    state.detect.pointer_over.store(over, Ordering::SeqCst);
    let ids: Vec<String> = lock(&state.detect.asks).iter().filter(|(_, t)| t.v2).map(|(id, _)| id.clone()).collect();
    for id in ids {
        set_hold(app, &state, &id, Hold::Pointer, over);
    }
}

/// `why` holds the prompt `id` (`on`), or no longer does. Its page is told whether anything holds it (`ask:held`, which
/// names it: a page showing another one leaves it): it goes only when the core says so (`ask:hide`), and its line stands
/// still while it is held.
fn set_hold<R: tauri::Runtime>(app: &tauri::AppHandle<R>, state: &crate::AppState, id: &str, why: Hold, on: bool) {
    let held = {
        let mut asks = lock(&state.detect.asks);
        let Some(target) = asks.get_mut(id) else { return };
        let before = target.clock.held();
        target.clock.set(steady_ms(), why, on);
        let now = target.clock.held();
        (target.v2 && now != before).then_some(now)
    };
    if let Some(held) = held {
        let _ = app.emit_to(crate::overlay::MIC_PROMPT, "ask:held", serde_json::json!({ "id": id, "held": held }));
    }
}

/// Whether to ask for the Automation permission as the prompt shows (pure): a Mac, the second look, a browser that can
/// report its tab addresses (`scriptable`) and whose addresses aren't read yet, never asked before.
pub fn asks_automation(mac: bool, v2: bool, browser: bool, scriptable: bool, reading: bool, asked: bool) -> bool {
    mac && v2 && browser && scriptable && !reading && !asked
}

/// macOS: asks once for the Automation permission (the system's prompt, with Info.plist's reason), off the detection
/// loop, the prompt held while its dialog is open. Allowed: tab addresses are read from now on, and the prompt still on
/// the screen names its site.
fn ask_automation_later(app: &AppHandle, id: String, bundle: String) {
    let state = app.state::<crate::AppState>();
    if let Ok(settings) = state.update_settings(|s| s.browser_automation_asked = true) {
        let _ = app.emit("settings:changed", &settings);
    }
    set_hold(app, &state, &id, Hold::Dialog, true);
    let app = app.clone();
    std::thread::Builder::new()
        .name("el-automation-ask".into())
        .spawn(move || {
            #[cfg(target_os = "macos")]
            let read = crate::audio::platform::macos::ask_tab_urls(&bundle);
            #[cfg(not(target_os = "macos"))]
            let read: Option<prompt::TabRead> = {
                let _ = &bundle;
                None
            };
            let state = app.state::<crate::AppState>();
            let Some(read) = read else {
                eprintln!("[echoledger] tab addresses: not allowed");
                set_hold(&app, &state, &id, Hold::Dialog, false);
                return;
            };
            if let Ok(settings) = state.update_settings(|s| s.browser_automation = true) {
                let _ = app.emit("settings:changed", &settings);
            }
            eprintln!("[echoledger] tab addresses: allowed ({} site(s))", read.hosts_to_use().len());
            let assist = crate::assist::enabled(&crate::ui_flags::cached(&state));
            let settings = state.settings();
            let policy = crate::call_rules::Policy::of(&state);
            let wishes = Wishes::of(&settings, &policy, true, true);
            let payload = {
                let mut asks = lock(&state.detect.asks);
                let Some(target) = asks.get_mut(&id) else { return };
                read.apply(&mut target.tree);
                (target.tree, target.chip) = asked_page(&target.tree, wishes.rules, &|app: &str| wishes.off(app), target.system.as_deref(), &web_calls::now());
                target_payload(&id, target, assist)
            };
            crate::overlay::put_prompt(&app, payload);
            set_hold(&app, &state, &id, Hold::Dialog, false);
        })
        .ok();
}

pub fn spawn_auto_mode(app: AppHandle) {
    std::thread::Builder::new()
        .name("el-auto-mode".into())
        .spawn(move || {
            let clock = Instant::now();
            loop {
                std::thread::sleep(Duration::from_millis(1_000));
                let state = app.state::<crate::AppState>();
                let settings = state.settings();
                let v2 = crate::ui_flags::cached(&state).is_on(PROMPT_FLAG);
                let mut trees = observe(settings.browser_automation, v2);
                // Windows: a browser's address bar says its site, for its rules too (the second look).
                if v2 && cfg!(windows) {
                    fill_address_hosts(&mut trees, &mut lock(&state.detect.address_hosts), address_bars);
                    let (mut kept, mut seen) = (lock(&state.detect.address_hosts), lock(&state.detect.address_titles));
                    read_again(&mut trees, &mut kept, &mut seen, clock.elapsed().as_millis() as u64, &settings.site_rules, address_bars);
                }
                keep_never_pages(&mut trees, &mut lock(&state.detect.never_pages), clock.elapsed().as_millis() as u64, &settings.site_rules);
                tick(&app, &settings, clock.elapsed().as_millis() as u64, &trees);
            }
        })
        .expect("spawn auto-mode thread");
}

/// One detection step: decisions, the start/stop state machine, the unknown-app chip and the explainer list.
fn tick(app: &AppHandle, settings: &crate::settings::Settings, now_ms: u64, trees: &[TreeAudio]) {
    let state = app.state::<crate::AppState>();
    let detect = &state.detect;
    *lock(&detect.looked) = Some(Instant::now());
    let records = match state.capture.info().map(|i| i.mode) {
        None => Recording::Nothing,
        Some(crate::audio::RecordingMode::Call) => Recording::Call { by_itself: state.auto_started.load(std::sync::atomic::Ordering::SeqCst) },
        Some(_) => Recording::Note,
    };
    let recording = records != Recording::Nothing;
    // Begun by everybody's yes, it ends with its call too, also with one that was stopped or refused before (`said_yes`).
    if records == (Recording::Call { by_itself: true }) && crate::said_yes::gate::runs() {
        lock(&detect.call).begun_again();
    }
    // A call that is read only ends when its app has let the microphone go, and its rest stays unrecorded until then.
    let on_calls: Vec<u32> = trees.iter().filter(|t| t.capture_active).map(|t| t.root_pid).collect();
    crate::read_only::app::calls_seen(app, &on_calls, now_ms);
    // A call records after all (this loop's own second try, a shortcut): a prompt that says it isn't goes.
    if state.capture.info().is_some_and(|i| i.mode == crate::audio::RecordingMode::Call) {
        recorded_after_all(app);
    }
    let rules = &settings.site_rules;
    // A viewer records nothing (v1.5): no automatic start and no "Record?" chip, as if auto-record were off.
    let can_record = state.viewer_refusal().is_none();
    // The account's call rules while the flag is on (2.0.0-w), else this computer's own switch.
    let policy = crate::call_rules::Policy::of(&state);
    let wishes = Wishes::of(settings, &policy, can_record, state.is_paired());
    let auto_mode = wishes.auto_mode;
    let Look { verdicts, event, candidate, recorded, ask: chip, over, way_back } = look(&mut lock(&detect.call), &mut lock(&detect.ask), now_ms, trees, &wishes, records);
    calls_over(app);

    // The watchdog (Phase 1C, A5): the meeting auto mode would record, recorded by now or started here.
    let detected = candidate.map(|(_, app)| app).filter(|_| auto_mode).or(recorded.map(|(_, app)| app).filter(|_| auto_mode));
    // Read first: no lock is held while the backup start is logged and set going.
    // A start that waits for the computer is neither a recording nor a meeting without one: that is looked at when it is over.
    let is_opening = detected.is_some() && state.capture.is_opening();
    let backup = if is_opening { None } else { lock(&detect.watchdog).tick(now_ms, detected, recording) };
    if let Some(source) = backup {
        let set_off = candidate.or(recorded).and_then(|(pid, _)| trees.iter().find(|t| t.root_pid == pid));
        if let Some(t) = set_off {
            crate::start_log::note(&state.data_dir, &trigger_line(crate::start_log::StartedBy::Backup, t, source, rules, BACKUP_WHY));
        }
        let app = app.clone();
        tauri::async_runtime::spawn(crate::start_log::by(crate::start_log::StartedBy::Backup, async move { crate::actions::start_backup(&app, source).await }));
    }

    let silent_ms = state.capture.far_side_silent_ms();
    // The one "not hearing the other side" warning (a quiet tap gives zeros, so on a Mac only while another app plays).
    let enabled = crate::audio::health::far_side_enabled(settings.far_side_warning, silent_ms, cfg!(target_os = "macos"), || {
        lock(&detect.playing).get(Instant::now(), crate::audio::platform::others_playing)
    });
    if let Some(payload) = lock(&detect.far_side).tick(silent_ms, enabled) {
        eprintln!("[echoledger] capture: {}", if payload.silent { format!("the other side was silent for {} s while another app played: the person is told", payload.seconds) } else { "the warning about the other side is taken back".into() });
        let _ = app.emit("capture:far_side", payload);
    }
    // The system-side check's "Can't hear your computer's sound" (a Mac): whether the call's own app runs its sound
    // output, from the trees just read; only once the call's first 20 s were silence.
    let wants = cfg!(target_os = "macos") && state.capture.system_side().is_some_and(|side| crate::audio::health::wants_playing(&side));
    let playing = wants && crate::detect::decide::call_plays(trees, recorded.filter(|_| recording).map(|(pid, _)| pid));
    state.system_playing.store(playing, std::sync::atomic::Ordering::SeqCst);

    *lock(&detect.test_pages) = trees.iter().filter(|t| shows_test_page(t)).map(|t| t.root_pid).collect();

    let users: Vec<MicUser> = trees.iter().zip(&verdicts).map(|(t, v)| explain(t, v, rules, recorded.filter(|_| recording))).collect();
    {
        let mut missed = lock(&detect.missed);
        *missed = keep_not_recorded(&users, std::mem::take(&mut *missed), chrono::Utc::now());
    }
    *lock(&detect.users) = users;
    let meeting = meeting_tree(trees, rules, recorded.filter(|_| recording));
    // Windows 10 records their voice from one device, the call app's (audio::sound_route): while auto mode records a call,
    // the app it records, until the recording stops (also once that app has let the microphone go).
    let follows = crate::audio::sound_route::call_app_root(recording, recorded.map(|(pid, _)| pid), meeting.as_ref().map(|m| m.root_pid));
    // Once no call is known (a never-record site beside it), a recording begun by hand for a browser follows that browser
    // while it holds the microphone, and no other recording does.
    let follows = follows.or_else(|| detect.browser_followed(state.capture.info().map(|i| i.client_ref).as_deref(), trees));
    crate::audio::sound_route::set_call_app(follows);
    let browser = browser_on_mic(trees, meeting.is_some());
    *lock(&detect.beside) = call_beside(trees, rules, meeting.is_some());
    *lock(&detect.meeting) = meeting;
    *lock(&detect.browser) = browser.map(|pid| (pid, alone_on_mic(trees, pid)));

    // Caller names (since v1.2): who the recorded call is with, from its app's window titles.
    if recording
        && let Some((pid, source)) = recorded
        && state.capture.info().is_some_and(|i| names_its_caller(&i.source_app, source))
        && let Some(t) = trees.iter().find(|t| t.root_pid == pid)
        && let Some(name) = callers::caller_name(source, t)
    {
        crate::actions::set_recording_caller(app, name);
    }

    match event {
        Some(MicUseEvent::Start(source)) => {
            let tree = recorded.and_then(|(pid, _)| trees.iter().find(|t| t.root_pid == pid));
            // Record was pressed for this call while another one was recorded, or its start was refused then.
            let pressed = tree.filter(|t| lock(&detect.call).adopted() == Some(t.root_pid)).map(|t| (t.root_pid, t.name.clone()));
            // Which app set it off and why, before it starts (start_log).
            if let Some(t) = tree.filter(|_| pressed.is_none()) {
                crate::start_log::note(&state.data_dir, &trigger_line(crate::start_log::StartedBy::Auto, t, source, rules, AUTO_WHY));
            }
            let app = app.clone();
            let test_page = recorded.is_some_and(|(pid, _)| lock(&detect.test_pages).contains(&pid));
            tauri::async_runtime::spawn(crate::start_log::by(crate::start_log::StartedBy::Auto, async move {
                let started = match &pressed {
                    Some((pid, name)) => crate::start_log::by(crate::start_log::StartedBy::Chip, record_tree(&app, Some((*pid, name)))).await,
                    None => crate::actions::start_call_recording(&app, source.as_str(), true).await,
                };
                waits(&app, pressed.as_ref().map(|(pid, _)| *pid), &started);
                if started.is_ok() && test_page {
                    held_off(&app);
                }
                if let Err(e) = started {
                    eprintln!("[echoledger] auto-mode start failed: {e}");
                    // A call that is not being recorded is never silent about it (Phase 1B).
                    crate::refusal::say(&app, &e.to_string(), crate::refusal::asked_by_meeting(&e));
                    // Full storage with the safety net off: the pill says it too, with Free up space.
                    if crate::storage::recording_blocked(crate::storage::current(&app).as_ref()) {
                        crate::storage::blocked_call(&app, source.as_str());
                    }
                }
            }));
        }
        Some(MicUseEvent::Stop(source)) => {
            crate::said_yes::gate::call_over(app, source.as_str());
            let app = app.clone();
            tauri::async_runtime::spawn(async move {
                if let Err(e) = crate::actions::stop_recording(&app, true).await {
                    eprintln!("[echoledger] auto-mode stop failed: {e}");
                }
            });
        }
        None => {}
    }

    // A question still on the screen for a call that is over goes, as the next call has its own; so does one about a page
    // that turned out to be on the never-record list.
    for id in detect.take_over(&over) {
        hide_target(app, &id);
    }
    let offer = way_back.and_then(|w| trees.iter().find(|t| t.root_pid == w.root_pid).map(|t| CallOffer { root_pid: w.root_pid, name: t.name.clone(), missed: w.missed }));
    if detect.offers(offer) {
        // The icon, its menu and the window say it, off this loop: a look never waits for them.
        let app = app.clone();
        tauri::async_runtime::spawn(async move { crate::actions::emit_status(&app) });
    }

    if let Some(pid) = chip
        && let Some(t) = trees.iter().find(|t| t.root_pid == pid)
    {
        let flags = crate::ui_flags::cached(&state);
        let v2 = flags.is_on(PROMPT_FLAG);
        let assist = crate::assist::enabled(&flags);
        let system = system_name(t);
        let (tree, chip) = asked_page(t, rules, &|app: &str| wishes.off(app), system.as_deref(), &web_calls::now());
        let id = uuid::Uuid::new_v4().to_string();
        let prep = if v2 && assist { prep_due(&state) } else { None };
        let seconds = if v2 { PROMPT_SECONDS } else { ASK_SECONDS };
        let scriptable = classify::browser_script(&tree.name).is_some();
        let ask_os = asks_automation(cfg!(target_os = "macos"), v2, chip.browser, scriptable, settings.browser_automation, settings.browser_automation_asked);
        let target = AskTarget { root_pid: pid, name: tree.name.clone(), tree: tree.clone(), system, chip, clock: AskClock::new(steady_ms(), seconds), v2, prep, refused: false };
        let payload = target_payload(&id, &target, assist);
        // A new prompt takes the window: an Undo still showing is over.
        *lock(&detect.undo) = None;
        lock(&detect.asks).insert(id.clone(), target);
        show_target(app, payload);
        expire_ask_later(app, id.clone());
        if ask_os {
            ask_automation_later(app, id, tree.name.clone());
        }
    }
}

/// The next call is asked for, also in the same app: one that was stopped by hand is over, or another takes its place.
fn calls_over(app: &AppHandle) {
    let over = lock(&app.state::<crate::AppState>().detect.call).over();
    for source in over {
        crate::said_yes::gate::call_over(app, source.as_str());
    }
}

/// The call whose end stops the recording that runs (its root pid).
pub fn followed(app: &AppHandle) -> Option<u32> {
    lock(&app.state::<crate::AppState>().detect.call).recorded().map(|(pid, _)| pid)
}

/// [`decide::CallTracker::goes_on`].
pub fn goes_on(app: &AppHandle, root_pid: u32) -> Option<bool> {
    lock(&app.state::<crate::AppState>().detect.call).goes_on(root_pid)
}

/// [`decide::CallTracker::follow_again`].
pub fn follow_again(app: &AppHandle, root_pid: u32) {
    lock(&app.state::<crate::AppState>().detect.call).follow_again(root_pid);
}

/// [`decide::CallTracker::knows_which`], for a recording that everybody's yes begins now.
pub fn knows_which(app: &AppHandle) -> bool {
    lock(&app.state::<crate::AppState>().detect.call).knows_which()
}

/// The recording the chip's Record started (pure): the one running after it, when it isn't the one running before.
pub fn chip_started(before: Option<&str>, after: Option<String>) -> Option<String> {
    after.filter(|now| before != Some(now.as_str()))
}

/// Every answer the prompt takes.
pub const ANSWERS: [&str; 8] = ["record", "record_assist", "assist", "ignore", "always_ignore", "never", "always_record", "settings"];
/// The answers that record the call.
pub const RECORDS: [&str; 4] = ["record", "record_assist", "assist", "always_record"];

/// The prompt's answer:
/// - `record` starts a call recording labelled `other` that stops when the tree releases the microphone;
/// - `record_assist` records and starts the Assistant; `assist` does with the prep armed for now;
/// - `ignore` (Not now) silences the tree until it releases the microphone;
/// - `never` (and the first look's `always_ignore`) also keeps "Never for" the site or app;
/// - `always_record` keeps "Always record" the site or app and records now;
/// - `settings` is Not now with Settings › Calls & meetings opened.
///
/// The prompt goes with its answer, but for one that records: it goes once the call records, and stays with the reason when
/// nothing does ([`outcome`]).
pub async fn answer_ask(app: &AppHandle, id: &str, answer: &str) -> AppResult<()> {
    if !ANSWERS.contains(&answer) {
        return Err(AppError::msg("Unknown answer."));
    }
    let state = app.state::<crate::AppState>();
    let target = lock(&state.detect.asks).remove(id);
    // Never for … in the second look: the prompt says so for 5 s, with Undo ([`undo_never`]), then goes.
    let confirms = answer == "never" && target.as_ref().is_some_and(|t| t.v2);
    let keep = |rule: Option<SiteRule>| -> AppResult<Option<(Vec<SiteRule>, Vec<SiteRule>)>> {
        let Some(rule) = rule else { return Ok(None) };
        let mut before = Vec::new();
        let settings = state.update_settings(|s| {
            before = s.site_rules.clone();
            s.site_rules = with_site_rule(&s.site_rules, rule);
        })?;
        let _ = app.emit("settings:changed", &settings);
        Ok(Some((before, settings.site_rules.clone())))
    };
    let test_page = target.as_ref().is_some_and(|t| t.chip.test_page);
    if refuses_on_test_page(answer, test_page) {
        let e = AppError::msg(crate::words::tr(&crate::words::named(TEST_PAGE_NO_ASSISTANT)));
        start_refused(app, id, target, &e.to_string());
        return Err(e);
    }
    // Not to be recorded: auto mode no longer tries it by itself either, after a start that was refused.
    if !RECORDS.contains(&answer)
        && !state.capture.is_recording()
        && let Some(t) = &target
    {
        lock(&state.detect.call).let_go(t.root_pid);
    }
    match answer {
        answer if RECORDS.contains(&answer) => {
            let rule = match &target {
                Some(t) if answer == "always_record" => keep(always_rule_for(uuid::Uuid::new_v4().to_string(), &t.name, &t.chip)).map(|_| ()),
                _ => Ok(()),
            };
            let record = async {
                record_now(app, target.as_ref()).await?;
                if test_page {
                    held_off(app);
                }
                Ok::<(), AppError>(())
            };
            let assistant = (answer == "record_assist" || answer == "assist").then_some(async {
                let prep = target.as_ref().and_then(|t| t.prep.clone()).filter(|_| answer == "assist").map(|(id, _)| id);
                crate::assist::live::start(app, prep, None, false, None).await.map(|_| ())
            });
            outcome::run(rule, record, assistant, |sees| match sees {
                Sees::Recorded => hide_target(app, id),
                Sees::NotRecorded(why) => start_refused(app, id, target.clone(), &why),
                // As a call that isn't recorded is said: at once, never held for the call's end.
                Sees::Without(why) => crate::refusal::say(app, &why, crate::refusal::Asked::Meeting),
            })
            .await?;
        }
        "ignore" | "settings" => {
            hide_target(app, id);
            if let Some(t) = &target {
                lock(&state.detect.ask).declined(t.root_pid);
            }
            if answer == "settings" {
                crate::actions::open_settings(app, CHIP_SETTINGS);
            }
        }
        _ => {
            // never, always_ignore: the chip already went when there is no target, nothing to keep. The first look keeps
            // what it always did (a host, else a page's title); the second the site by host or the app.
            if let Some(t) = &target {
                lock(&state.detect.ask).suppress(t.root_pid);
                let rule_id = uuid::Uuid::new_v4().to_string();
                let rule = if t.v2 {
                    never_rule_for(rule_id, &t.name, &t.chip)
                } else {
                    let host = t.tree.urls.iter().find_map(|u| sites::url_host(u));
                    let title = t.tree.titles.iter().map(|s| strip_browser_suffix(s).trim().to_string()).find(|s| !s.is_empty());
                    first_look_rule(rule_id, &t.name, is_browser_tree(&t.tree), host.as_deref(), title.as_deref())
                };
                let kept = keep(rule);
                if !confirms {
                    // The first look goes once its rule is kept; else it stays, its page saying that it wasn't.
                    if kept.is_ok() { hide_target(app, id) } else { ask_again(app, id, target.clone(), false) }
                }
                if confirms {
                    // Kept: the line says so with Undo; not kept: the line says that. Either way the prompt goes in 5 s.
                    let (before, after) = kept.as_ref().ok().cloned().flatten().unwrap_or_default();
                    let again = kept.is_ok().then(|| t.clone());
                    *lock(&state.detect.undo) = Some((NeverUndo { id: id.to_string(), before, after }, again));
                    hide_after_undo_time(app, id.to_string());
                }
                kept?;
            } else {
                hide_target(app, id);
            }
        }
    }
    Ok(())
}

/// Nothing records the call the prompt `id` was answered for, and `why`: the prompt is open again with the reason (its page
/// has it from the answer), and the main window comes to the front with the same words. The call is still followed: auto
/// mode tries it again by itself within seconds, and the prompt goes once that works ([`recorded_after_all`]).
///
/// A start that only waits for everybody's yes is no refusal: the call window is open with that question, so the prompt goes.
fn start_refused(app: &AppHandle, id: &str, target: Option<AskTarget>, why: &str) {
    if crate::said_yes::gate::says_it(why) {
        hide_target(app, id);
        return;
    }
    ask_again(app, id, target, true);
    crate::refusal::say_in_front(app, why);
}

/// The prompt `id`, answered and still on the screen, is open again: its whole time from now, held by a pointer that is over
/// it (where the press came from). One that was over as it was answered has nothing more to ask.
fn ask_again(app: &AppHandle, id: &str, target: Option<AskTarget>, refused: bool) {
    let Some(target) = target else {
        hide_target(app, id);
        return;
    };
    let state = app.state::<crate::AppState>();
    let held = {
        let mut asks = lock(&state.detect.asks);
        let now = steady_ms();
        let mut again = AskTarget { refused, ..target.again(now) };
        again.clock.set(now, Hold::Pointer, again.v2 && state.detect.pointer_over.load(Ordering::SeqCst));
        let held = again.v2.then(|| again.clock.held());
        asks.insert(id.to_string(), again);
        held
    };
    if let Some(held) = held {
        let _ = app.emit_to(crate::overlay::MIC_PROMPT, "ask:held", serde_json::json!({ "id": id, "held": held }));
    }
    expire_ask_later(app, id.to_string());
}

/// A call records after all: the prompts that say it isn't go, and the main window's last message says that it does.
fn recorded_after_all(app: &AppHandle) {
    let over = app.state::<crate::AppState>().detect.take_refused();
    for id in &over {
        hide_target(app, id);
    }
    if !over.is_empty() {
        crate::actions::toast_to(app, RECORDED_AFTER_ALL, crate::actions::Target::Page("record"));
    }
}

/// What the main window says then, in place of why the call was not recorded.
pub const RECORDED_AFTER_ALL: &str = "Recording this call";

/// Why the prompt refuses the Assistant on a test or exam page, through `words::named` ("Live Assist" without
/// `ca_names`).
pub const TEST_PAGE_NO_ASSISTANT: &str = "Call Assistant stays off on test and exam pages.";

/// Whether an answer starts the Assistant on a test or exam page (pure): never there.
pub fn refuses_on_test_page(answer: &str, test_page: bool) -> bool {
    test_page && matches!(answer, "record_assist" | "assist")
}

/// Whether a browser tree shows a test or exam page (the assessment group) in any window, a private one's too
/// ([`prompt::is_test_page`]: the browser's own count, its tabs' hosts or its titles).
pub fn shows_test_page(t: &TreeAudio) -> bool {
    prompt::is_test_page(t, &web_calls::now())
}

/// The recording running now was started on a test or exam page: the Assistant never starts on it.
pub(crate) fn held_off(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    if let Some(info) = state.capture.info() {
        lock(&state.detect.no_assistant).insert(info.client_ref);
    }
}

/// Whether the Assistant stays off for the recording `client_ref` (V23-13): started on a test or exam page, or the
/// tree it follows (or the call stopped before that goes on) shows one now. "Help on every call" asks this before it
/// starts anything.
pub fn assistant_held_off<R: tauri::Runtime>(app: &tauri::AppHandle<R>, client_ref: &str) -> bool {
    let Some(state) = app.try_state::<crate::AppState>() else { return false };
    if lock(&state.detect.no_assistant).contains(client_ref) {
        return true;
    }
    let following = {
        let call = lock(&state.detect.call);
        call.recorded().map(|(pid, _)| pid).or(call.adopted()).or(call.resumed().map(|(pid, _)| pid))
    };
    following.is_some_and(|pid| lock(&state.detect.test_pages).contains(&pid))
}

/// "Help on every call" on a call (pure): only when its setting lets it, never on a test or exam page.
pub fn helps_on_every_call(setting_lets: bool, test_page: bool) -> bool {
    setting_lets && !test_page
}

/// How long "… won't be asked about again. Undo" stays after Never for ….
pub const UNDO_SECONDS: u64 = 5;

/// What Never for … changed, kept while its Undo shows.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct NeverUndo {
    pub id: String,
    pub before: Vec<SiteRule>,
    pub after: Vec<SiteRule>,
}

/// The rules after Undo (pure): as they were before Never for … when nothing changed them since; else only what it added
/// taken away and what it took away put back.
pub fn undone_rules(now: &[SiteRule], undo: &NeverUndo) -> Vec<SiteRule> {
    if now == undo.after.as_slice() {
        return undo.before.clone();
    }
    let added: Vec<&str> = undo.after.iter().filter(|r| !undo.before.contains(r)).map(|r| r.id.as_str()).collect();
    let mut rules: Vec<SiteRule> = now.iter().filter(|r| !added.contains(&r.id.as_str())).cloned().collect();
    for removed in undo.before.iter().filter(|r| !undo.after.contains(r)) {
        if !rules.iter().any(|r| r.id == removed.id) {
            rules.push(removed.clone());
        }
    }
    rules
}

/// The prompt goes [`UNDO_SECONDS`] after Never for …, unless Undo or a new prompt came first.
fn hide_after_undo_time(app: &AppHandle, id: String) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(Duration::from_secs(UNDO_SECONDS)).await;
        let state = app.state::<crate::AppState>();
        let mine = {
            let mut undo = lock(&state.detect.undo);
            if undo.as_ref().is_some_and(|(u, _)| u.id == id) { undo.take() } else { None }
        };
        if mine.is_some() {
            crate::overlay::hide_prompt(&app, &id);
        }
    });
}

/// Undo on "… won't be asked about again": the rules as they were, and the prompt back for that call, its time from the
/// start, while its app still holds the microphone; else the prompt goes.
pub fn undo_never(app: &AppHandle, id: &str) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let undo = {
        let mut kept = lock(&state.detect.undo);
        if kept.as_ref().is_some_and(|(u, _)| u.id == id) { kept.take() } else { None }
    };
    let Some((undo, Some(target))) = undo else {
        crate::overlay::hide_prompt(app, id);
        return Ok(());
    };
    let settings = match state.update_settings(|s| s.site_rules = undone_rules(&s.site_rules, &undo)) {
        Ok(settings) => settings,
        Err(e) => {
            // Not written: Undo stays (it can be pressed again, unless a newer Never took its place), and the prompt
            // still goes 5 s from now, never left up.
            let mut kept = lock(&state.detect.undo);
            kept.get_or_insert((undo, Some(target)));
            drop(kept);
            hide_after_undo_time(app, id.to_string());
            return Err(e);
        }
    };
    let _ = app.emit("settings:changed", &settings);
    // Never for … kept it silent until it lets go of the microphone (the tracker forgets it then): still there, asked again.
    let holding = {
        let mut ask = lock(&state.detect.ask);
        let holding = ask.is_suppressed(target.root_pid);
        ask.unsuppress(target.root_pid);
        holding
    };
    if !holding {
        crate::overlay::hide_prompt(app, id);
        return Ok(());
    }
    let again = target.again(steady_ms());
    let next = uuid::Uuid::new_v4().to_string();
    let payload = target_payload(&next, &again, crate::assist::enabled(&crate::ui_flags::cached(&state)));
    lock(&state.detect.asks).insert(next.clone(), again);
    show_target(app, payload);
    expire_ask_later(app, next);
    Ok(())
}

/// Records the call still offered after its question (the menu's and the window's "Record this call?"): the same start as
/// Record on its prompt. Nothing when it is over, or recorded already.
pub async fn record_offered(app: &AppHandle) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    let Some(offer) = state.detect.offer().filter(|_| !state.capture.is_recording()) else { return Ok(()) };
    let test_page = lock(&state.detect.test_pages).contains(&offer.root_pid);
    let started = record_tree(app, Some((offer.root_pid, &offer.name))).await;
    waits(app, Some(offer.root_pid), &started);
    started?;
    if test_page {
        held_off(app);
    }
    Ok(())
}

/// Records the tree the prompt was for.
async fn record_now(app: &AppHandle, target: Option<&AskTarget>) -> AppResult<()> {
    let started = record_tree(app, target.map(|t| (t.root_pid, t.name.as_str()))).await;
    waits(app, target.map(|t| t.root_pid), &started);
    started
}

/// After [`record_tree`]: the call window asks first, whether everybody agrees or whether a call that is read only is to be
/// recorded, and that is this call's question now. Nothing presses Record once more, no prompt comes back, and "Record this
/// call?" stays.
fn waits(app: &AppHandle, tree: Option<u32>, started: &AppResult<()>) {
    let state = app.state::<crate::AppState>();
    let asks = match started {
        Err(why) => matches!(why, AppError::WaitsForYes),
        Ok(()) => !state.capture.is_recording() && crate::read_only::app::is_on(app),
    };
    if let Some(root_pid) = tree.filter(|_| asks) {
        lock(&state.detect.call).waits(root_pid);
        lock(&state.detect.ask).declined(root_pid);
    }
}

/// Records a tree (its root pid and its process), as a call labelled `other` followed until it lets go of the microphone.
async fn record_tree(app: &AppHandle, tree: Option<(u32, &str)>) -> AppResult<()> {
    let state = app.state::<crate::AppState>();
    if let Some((root_pid, name)) = tree {
        lock(&state.detect.call).adopt(root_pid);
        calls_over(app);
        // The app it was for (its name and pid; its page's title and address are never logged).
        let tree = TreeAudio { root_pid, name: name.to_string(), pfn: None, capture_active: true, render_active: true, titles: Vec::new(), urls: Vec::new(), test_page: false };
        crate::start_log::note(&state.data_dir, &trigger_line(crate::start_log::StartedBy::Chip, &tree, SourceApp::Other, &[], CHIP_WHY));
    }
    let before = state.capture.info().map(|i| i.client_ref);
    crate::actions::start_call_recording(app, SourceApp::Other.as_str(), true).await?;
    // Asked for by the person (decision 28): the call rules never delete it. Only a recording this click started:
    // one already running (recorded by itself) keeps its rules.
    if let Some(started) = chip_started(before.as_deref(), state.capture.info().map(|i| i.client_ref)) {
        crate::recovery::mark_by_hand(&crate::net::sync::paths::recordings(&state.data_dir).join(&started));
        state.chip_recording.set(&started, ());
        // Its call decides when it ends: this one's, also when it let go of the microphone while the recording started.
        if let Some((root_pid, _)) = tree {
            lock(&state.detect.call).started(root_pid);
            lock(&state.detect.ask).recorded(steady_ms(), root_pid);
        }
    }
    Ok(())
}

/// Where the prompt's Settings… opens: Calls & meetings › Websites, where the sites and apps it kept rules for are.
pub const CHIP_SETTINGS: &str = "calls.sites";

#[cfg(test)]
mod tests {
    use super::*;

    fn user(name: &str, decision: &str, reason: Option<&str>) -> MicUser {
        MicUser { name: name.into(), app: None, holds_mic: true, plays_audio: false, site: None, decision: decision.into(), reason: reason.map(str::to_string) }
    }

    fn at(minute: u32) -> chrono::DateTime<chrono::Utc> {
        chrono::DateTime::from_timestamp(1_763_380_800 + i64::from(minute) * 60, 0).unwrap()
    }

    fn call(name: &str, app: &str, reason: &str) -> MicUser {
        MicUser { app: Some(app.into()), plays_audio: true, ..user(name, "ignored", Some(reason)) }
    }

    /// One look after another: what is kept, and the line's app with what uses the microphone now.
    fn looks(steps: &[(u32, &[MicUser])]) -> (Vec<NotRecorded>, Option<NotRecorded>) {
        let mut kept = Vec::new();
        let mut now_using: &[MicUser] = &[];
        for (minute, users) in steps {
            kept = keep_not_recorded(users, kept, at(*minute));
            now_using = users;
        }
        let last = last_not_recorded(&kept, now_using);
        (kept, last)
    }

    #[test]
    fn the_last_app_not_recorded_is_kept_with_its_reason_and_time_after_it_stops() {
        let slack = user("slack.exe", "ignored", Some("unknown_app"));
        let meet = user("chrome.exe", "recording", None);
        // While it is listed, the list explains it: the line is for apps gone from it.
        let (kept, last) = looks(&[(0, &[meet.clone(), slack.clone()])]);
        assert_eq!(kept, vec![NotRecorded { user: slack.clone(), at: at(0) }]);
        assert_eq!(last, None);
        // Still there a minute later: the time moves on; then it stopped, and a recorded call came and went.
        let (_, last) = looks(&[(0, std::slice::from_ref(&slack)), (1, std::slice::from_ref(&slack)), (5, std::slice::from_ref(&meet)), (30, &[])]);
        assert_eq!(last, Some(NotRecorded { user: slack.clone(), at: at(1) }));
        // Auto-record off counts too; a later one comes first.
        let zoom = call("zoom.us", "zoom", "auto_off");
        let (_, last) = looks(&[(0, std::slice::from_ref(&slack)), (1, &[]), (40, &[MicUser { decision: "off".into(), ..zoom.clone() }]), (41, &[])]);
        assert_eq!(last.map(|k| (k.user.name, k.at)), Some(("zoom.us".to_string(), at(40))));
        // Recorded, about to be recorded or asked about is not "not recorded".
        for decision in ["recording", "auto_record", "ask"] {
            assert!(keep_not_recorded(&[user("x", decision, None)], Vec::new(), at(0)).is_empty(), "{decision}");
        }
    }

    #[test]
    fn an_app_always_on_the_microphone_never_hides_the_call_that_was_missed() {
        // A noise filter holds the microphone all day, listed first; Zoom's call is not recorded (its switch is off).
        let krisp = user("Krisp", "ignored", Some("unknown_app"));
        let zoom = call("zoom.us", "zoom", "app_off");
        let (kept, last) = looks(&[(0, &[krisp.clone(), zoom.clone()]), (20, &[krisp.clone(), zoom.clone()]), (21, std::slice::from_ref(&krisp))]);
        assert_eq!(kept.len(), 2, "one entry per app");
        // The call ended, the filter is still listed: the line explains Zoom, and is not hidden by the filter.
        assert_eq!(last, Some(NotRecorded { user: zoom.clone(), at: at(20) }));
        // A voice changer seen after the call, gone since: the call still comes first, as it looks like a call.
        let changer = user("Voice changer", "ignored", Some("dictation"));
        let (_, last) = looks(&[(0, &[krisp.clone(), zoom.clone()]), (20, &[krisp.clone(), changer.clone()]), (25, std::slice::from_ref(&krisp))]);
        assert_eq!(last.map(|k| k.user.name), Some("zoom.us".to_string()));
        // Nothing that looks like a call was missed: the newest of the rest.
        let (_, last) = looks(&[(0, std::slice::from_ref(&changer)), (3, std::slice::from_ref(&krisp)), (4, &[])]);
        assert_eq!(last, Some(NotRecorded { user: krisp.clone(), at: at(3) }));
        // A browser counts per website.
        let tab = |site: &str| MicUser { site: Some(site.into()), ..user("chrome.exe", "ignored", Some("unknown_site")) };
        let (kept, _) = looks(&[(0, &[tab("a.example")]), (1, &[tab("b.example")])]);
        assert_eq!(kept.len(), 2);
    }

    #[test]
    fn a_start_nobody_pressed_logs_the_app_its_pid_why_and_a_meeting_site_by_host_only() {
        use crate::start_log::StartedBy;
        let tab = TreeAudio {
            root_pid: 39_684,
            name: "com.google.Chrome".into(),
            pfn: None,
            capture_active: true,
            render_active: true,
            titles: vec!["Weekly pricing review with Acme - Google Chrome".into()],
            urls: vec!["https://meet.google.com/abc-defg-hij?authuser=someone@example.com".into()],
            test_page: false,
        };
        let line = trigger_line(StartedBy::Auto, &tab, SourceApp::GoogleMeet, &[], AUTO_WHY);
        assert_eq!(line, format!("auto start: app com.google.Chrome (pid 39684) as google_meet; microphone yes, sound out yes; why: {AUTO_WHY}; meeting site yes (meet.google.com)"));
        for private in ["abc-defg", "authuser", "example.com", "Acme", "pricing"] {
            assert!(!line.contains(private), "{private} in {line}");
        }
        let whatsapp = TreeAudio { root_pid: 25_748, name: "net.whatsapp.WhatsApp".into(), titles: Vec::new(), urls: Vec::new(), ..tab.clone() };
        assert!(trigger_line(StartedBy::Backup, &whatsapp, SourceApp::Whatsapp, &[], BACKUP_WHY).starts_with("backup start: app net.whatsapp.WhatsApp (pid 25748) as whatsapp;"));
        // An unknown page the chip was answered for: no site.
        let other = TreeAudio { urls: vec!["https://example.org/room/42".into()], ..tab };
        let line = trigger_line(StartedBy::Chip, &other, SourceApp::Other, &[], CHIP_WHY);
        assert!(line.ends_with("meeting site no") && !line.contains("example.org"), "{line}");
    }

    #[test]
    fn every_start_nobody_pressed_is_logged_and_named() {
        let code = include_str!("mod.rs");
        let tick = &code[code.find("fn tick(app: &AppHandle").unwrap()..];
        let tick = &tick[..tick.find("\n}\n").unwrap()];
        assert!(tick.contains("trigger_line(crate::start_log::StartedBy::Auto, t, source, rules, AUTO_WHY)"));
        assert!(tick.contains("spawn(crate::start_log::by(crate::start_log::StartedBy::Auto, async move {"));
        assert!(tick.contains("trigger_line(crate::start_log::StartedBy::Backup, t, source, rules, BACKUP_WHY)"));
        assert!(tick.contains("spawn(crate::start_log::by(crate::start_log::StartedBy::Backup, async move { crate::actions::start_backup("));
        let answer = &code[code.find("pub async fn answer_ask(").unwrap()..];
        assert!(answer.contains("trigger_line(crate::start_log::StartedBy::Chip, &tree, SourceApp::Other, &[], CHIP_WHY)"));
        let commands = include_str!("../commands.rs");
        assert!(commands.contains("crate::start_log::by(crate::start_log::StartedBy::Chip, crate::detect::answer_ask(&app, &id, &answer)).await?;"));
    }

    fn browser(name: &str, urls: &[&str], titles: &[&str]) -> TreeAudio {
        TreeAudio {
            root_pid: 4_200,
            name: name.into(),
            pfn: None,
            capture_active: true,
            render_active: true,
            titles: titles.iter().map(|t| t.to_string()).collect(),
            urls: hosts_only(&urls.iter().map(|u| u.to_string()).collect::<Vec<_>>()),
            test_page: false,
        }
    }

    fn native(name: &str) -> TreeAudio {
        TreeAudio { titles: Vec::new(), urls: Vec::new(), ..browser(name, &[], &[]) }
    }

    fn payload(t: &TreeAudio, system: Option<&str>, v2: bool) -> crate::commands::AskPayload {
        ask_payload("a1", &t.name, &chip_subject(t, system, &web_calls::CallSites::fallback()), v2, true, Some(&("p1".to_string(), "Kestrel Foods call".to_string())))
    }

    /// Anything that looks like a bundle id (com.x.y) or a file name (name.exe), outside the `name` it is sent under and
    /// the site's host (shown as the site's name).
    fn identities_shown(p: &crate::commands::AskPayload) -> Vec<String> {
        let mut json = serde_json::to_value(p).unwrap();
        json.as_object_mut().unwrap().remove("name");
        json.as_object_mut().unwrap().remove("site");
        let text = json.to_string();
        let bundle = regex::Regex::new(r"\b[a-z][a-z0-9-]*\.[a-z0-9-]+\.[A-Za-z0-9.-]*[A-Za-z][A-Za-z0-9-]*\b").unwrap();
        let exe = regex::Regex::new(r"(?i)\b[\w-]+\.exe\b").unwrap();
        bundle.find_iter(&text).chain(exe.find_iter(&text)).map(|m| m.as_str().to_string())
            .collect()
    }

    /// The seven cases of CA-A6 and V23-13's eighth (Screen Recording not granted), as the prompt's page is told them.
    #[test]
    fn the_prompt_names_the_site_or_the_app_in_the_plan_s_eight_cases() {
        let said = |p: &crate::commands::AskPayload| (p.app.clone(), p.browser, p.site.clone(), p.product.clone(), p.can_rule, p.ai);
        let s = |v: &str| Some(v.to_string());
        // 1. Meet in Chrome (a Mac with tab addresses read).
        let meet = payload(&browser("com.google.Chrome", &["https://meet.google.com/abc-defg-hij?authuser=1"], &[]), None, true);
        assert_eq!(said(&meet), (s("Google Chrome"), true, s("meet.google.com"), s("Google Meet"), true, false));
        assert_eq!(meet.mark.as_deref(), Some("google_meet"));
        // 2. Zoom web in Edge (Windows: its address bar).
        let zoom = payload(&browser("msedge.exe", &["app.zoom.us/wc/123/join"], &["Zoom - Microsoft\u{200b} Edge"]), None, true);
        assert_eq!(said(&zoom), (s("Microsoft Edge"), true, s("zoom.us"), s("Zoom"), true, false));
        // 3. Teams web in Safari (its WebKit process named Safari's: `prompt::name_web_processes`).
        let teams = payload(&browser("com.apple.Safari", &["https://teams.microsoft.com/v2/"], &[]), None, true);
        assert_eq!(said(&teams), (s("Safari"), true, s("teams.microsoft.com"), s("Microsoft Teams"), true, false));
        // 4. claude.ai voice: by its host, an AI site ("Never for" first).
        let claude = payload(&browser("com.google.Chrome", &["https://claude.ai/chat/0b9e"], &[]), None, true);
        assert_eq!(said(&claude), (s("Google Chrome"), true, s("claude.ai"), None, true, true));
        // 5. An unknown site: by its host.
        let unknown = payload(&browser("com.google.Chrome", &["https://rooms.example.org/r/42?k=secret"], &[]), None, true);
        assert_eq!(said(&unknown), (s("Google Chrome"), true, s("rooms.example.org"), None, true, false));
        // 6. Two browser windows on two other sites: which one can't be told.
        let two = payload(&browser("com.google.Chrome", &["https://docs.example.com/d/1", "https://notes.example.org/n"], &[]), None, true);
        assert_eq!(said(&two), (s("Google Chrome"), true, None, None, false, false));
        // 8. Screen Recording not granted: nothing is read from window titles on a Mac either; the app's name.
        let no_screen = payload(&browser("com.apple.Safari", &[], &[]), None, true);
        assert_eq!(said(&no_screen), (s("Safari"), true, None, None, false, false));
        // 7. The Automation permission denied: no addresses, so the same.
        let denied = payload(&browser("com.google.Chrome", &[], &[]), None, true);
        assert_eq!(said(&denied), (s("Google Chrome"), true, None, None, false, false));
        for p in [&meet, &zoom, &teams, &claude, &unknown, &two, &denied, &no_screen] {
            assert_eq!(identities_shown(p), Vec::<String>::new());
            assert_eq!((p.v2, p.seconds, p.prep.as_ref().map(|p| p.title.as_str())), (true, PROMPT_SECONDS, Some("Kestrel Foods call")));
        }
    }

    #[test]
    fn no_bundle_id_or_file_name_reaches_the_prompt() {
        for (identity, system) in [("com.google.Chrome", None), ("com.tinyspeck.slackmacgap", Some("Slack")), ("Softphone.exe", None), ("com.zoiper.zoiper5", None), ("C:\\Apps\\MicroSIP.exe", Some("MicroSIP")), (PROTECTED, None), ("com.apple.WebKit.GPU", None)] {
            for v2 in [false, true] {
                let p = payload(&browser(identity, &[], &[]), system, v2);
                assert_eq!(identities_shown(&p), Vec::<String>::new(), "{identity}");
            }
        }
        // The checker finds them.
        let leaky = crate::commands::AskPayload { app: Some("com.google.Chrome".into()), ..payload(&browser("x", &[], &[]), None, true) };
        assert_eq!(identities_shown(&leaky), ["com.google.Chrome"]);
        let exe = crate::commands::AskPayload { app: Some("chrome.exe".into()), ..payload(&browser("x", &[], &[]), None, true) };
        assert_eq!(identities_shown(&exe), ["chrome.exe"]);
    }

    #[test]
    fn a_program_with_no_bundle_id_is_named_in_both_looks_and_keeps_no_rule() {
        // BA-09: a Mac command-line tool holding the microphone; the system's name for it is its program's.
        for v2 in [false, true] {
            let p = payload(&browser(PROTECTED, &[], &[]), Some("callsim"), v2);
            assert_eq!((p.app.as_deref(), p.can_rule), (Some("callsim"), false), "v2 {v2}");
            assert_eq!(identities_shown(&p), Vec::<String>::new());
            // Nothing could be read: no name, and the page says "An app".
            assert_eq!(payload(&browser(PROTECTED, &[], &[]), None, v2).app, None);
        }
        let code = include_str!("mod.rs");
        let system = &code[code.find("fn system_name(t: &TreeAudio)").unwrap()..];
        let system = &system[..system.find("\n}\n").unwrap()];
        assert!(system.contains("if t.name == PROTECTED {\n            return crate::audio::platform::macos::process_path(t.root_pid).and_then(|path| names::program_name(&path));"));
    }

    #[test]
    fn windows_reads_a_browser_s_address_bar_once_while_it_holds_the_microphone_and_its_rules_follow() {
        let edge = |pid: u32, titles: &[&str]| TreeAudio { root_pid: pid, urls: Vec::new(), ..browser("msedge.exe", &[], titles) };
        let mut kept = HashMap::new();
        let mut reads = Vec::new();
        let mut read = |pid: u32| {
            reads.push(pid);
            Some(vec!["claude.ai/new".to_string(), "rooms.example.org/r/42?k=secret".to_string()])
        };
        let mut trees = vec![edge(10, &["New chat - Claude - Microsoft\u{200b} Edge"]), native("Softphone.exe")];
        fill_address_hosts(&mut trees, &mut kept, &mut read);
        fill_address_hosts(&mut trees, &mut kept, &mut read);
        assert_eq!(trees[0].urls, ["claude.ai", "rooms.example.org"], "hosts only");
        assert!(trees[1].urls.is_empty(), "an app has no address bar");
        // It lets go of the microphone: forgotten; holding it again reads again.
        fill_address_hosts(&mut [], &mut kept, &mut read);
        assert!(kept.is_empty());
        let mut again = vec![edge(10, &[])];
        fill_address_hosts(&mut again, &mut kept, &mut read);
        assert_eq!(reads, [10, 10], "once per time it holds the microphone");
        // A read that ran out of time is not kept: tried once more on a later look, then left.
        let mut slow_reads = 0;
        let mut slow = |_: u32| {
            slow_reads += 1;
            if slow_reads == 2 { Some(vec!["https://meet.google.com/x".to_string()]) } else { None }
        };
        let mut late = HashMap::new();
        let mut tab = vec![edge(12, &[])];
        fill_address_hosts(&mut tab, &mut late, &mut slow);
        assert!(tab[0].urls.is_empty());
        let mut tab = vec![edge(12, &[])];
        fill_address_hosts(&mut tab, &mut late, &mut slow);
        assert_eq!(tab[0].urls, ["meet.google.com"], "the second read, in time");
        let mut never = |_: u32| None;
        let mut gone = HashMap::new();
        for _ in 0..4 {
            fill_address_hosts(&mut [edge(13, &[])], &mut gone, &mut never);
        }
        assert_eq!(gone.get(&13), Some(&AddressRead { hosts: None, tries: ADDRESS_TRIES }), "twice at most");
        // Titles alone say nothing of an unknown site; with the address bar's host, its rules hold.
        let room = |titles: &[&str]| edge(11, titles);
        let rule = |app: &str| SiteRule { id: "r".into(), app: app.into(), host: Some("rooms.example.org".into()), title_prefix: None, title_contains: None, title_equals: None, priority: 50, enabled: true, label: None };
        let titled = room(&["Weekly sync - Microsoft\u{200b} Edge"]);
        assert_eq!(decide(&titled, &[rule("never")], true, true), Verdict::Ask, "titles only");
        let mut read_room = |_: u32| Some(vec!["https://rooms.example.org/r/42".to_string()]);
        let mut filled = vec![titled.clone()];
        fill_address_hosts(&mut filled, &mut HashMap::new(), &mut read_room);
        assert_eq!(decide(&filled[0], &[rule("never")], true, true), Verdict::Ignore(IgnoreReason::NeverRecord));
        assert_eq!(decide(&filled[0], &[rule("other")], true, true), Verdict::Record(SourceApp::Other));
    }

    #[test]
    fn a_call_opened_beside_claude_has_its_address_read_within_15_s() {
        let mut kept = HashMap::new();
        let mut seen = HashMap::new();
        // One look of the loop: what the browser is judged by, and how many reads ran. No answer: a read that failed.
        let mut look = |pid: u32, second: u64, titles: &[&str], answer: &[&str]| {
            let mut reads = 0;
            let mut read = |_: u32| {
                reads += 1;
                (!answer.is_empty()).then(|| answer.iter().map(|u| u.to_string()).collect::<Vec<_>>())
            };
            let mut trees = vec![TreeAudio { root_pid: pid, ..browser("chrome.exe", &[], titles) }];
            fill_address_hosts(&mut trees, &mut kept, &mut read);
            read_again(&mut trees, &mut kept, &mut seen, second * 1_000, &[], &mut read);
            (trees.remove(0), reads)
        };
        let claude = ["New chat - Claude - Google Chrome"];
        let both = ["New chat - Claude - Google Chrome", "Meet - abc-defg-hij - Google Chrome"];
        let (t, reads) = look(20, 0, &claude, &["claude.ai/new"]);
        assert_eq!((t.urls, reads), (vec!["claude.ai".to_string()], 1));
        // Nothing changed: not read again.
        assert_eq!(look(20, 60, &claude, &["claude.ai/new"]).1, 0);
        // A second window: read again; a read that fails leaves what was known, and the next one waits 15 s.
        let (t, reads) = look(20, 61, &both, &[]);
        assert_eq!((t.urls, reads), (vec!["claude.ai".to_string()], 1));
        assert_eq!(look(20, 70, &both, &["claude.ai/new"]).1, 0);
        let (t, reads) = look(20, 76, &both, &["claude.ai/new", "meet.google.com/abc-defg-hij"]);
        assert_eq!((decide(&t, &[], true, true), reads), (Verdict::Ask, 1), "asked about, it never starts by itself there");
        assert_eq!(t.urls, ["claude.ai", "meet.google.com"]);
        let (after, reads) = look(20, 100, &both, &[]);
        assert_eq!((after.urls, reads), (t.urls, 0), "kept while the windows stay the same");
        // Its tab goes behind another one: a new read adds to what is known of Claude and never forgets it.
        let behind = ["News - Google Chrome", "Meet - abc-defg-hij - Google Chrome"];
        let (t, reads) = look(20, 116, &behind, &["news.example.com", "meet.google.com/abc-defg-hij"]);
        assert_eq!((decide(&t, &[], true, true), reads), (Verdict::Ask, 1));
        assert_eq!(t.urls, ["news.example.com", "meet.google.com", "claude.ai"]);
        assert_eq!(look(20, 140, &["News - Google Chrome"], &["news.example.com"]).0.urls, ["news.example.com", "claude.ai"], "and the next one keeps it too");
        // Without a never-record site: once, as before.
        assert_eq!(look(21, 200, &["Weekly sync - Google Chrome"], &["docs.example.com/d/1"]).1, 1);
        assert_eq!(look(21, 300, &["Weekly sync - Google Chrome", "Meet - abc-defg-hij - Google Chrome"], &[]).1, 0);
    }

    #[test]
    fn a_never_record_page_behind_another_tab_counts_also_where_no_address_is_known() {
        let mut seen = HashMap::new();
        let mut look = |pid: u32, titles: &[&str], urls: &[&str]| {
            let mut trees = [TreeAudio { root_pid: pid, ..browser("chrome.exe", urls, titles) }];
            keep_never_pages(&mut trees, &mut seen, 0, &[]);
            decide(&trees[0], &[], true, true)
        };
        // Titles alone: the news comes in front of ChatGPT, WhatsApp Web stands in a second window.
        assert_eq!(look(20, &["ChatGPT - Google Chrome", "WhatsApp - Google Chrome"], &[]), Verdict::Ask);
        assert_eq!(look(20, &["News - Google Chrome", "WhatsApp - Google Chrome"], &[]), Verdict::Ask);
        // No address any more (a private window opened, a read failed): a call may stand there now, so it isn't silent.
        assert_eq!(look(21, &[], &["claude.ai"]), Verdict::Ignore(IgnoreReason::NeverRecord));
        assert_eq!(look(21, &[], &[]), Verdict::Ask);
    }

    #[test]
    fn a_never_record_page_seen_is_kept_before_every_look_decides() {
        let code = include_str!("mod.rs");
        let turn = &code[code.find("pub fn spawn_auto_mode(app: AppHandle)").unwrap()..code.find("fn tick(app: &AppHandle").unwrap()];
        let at = |words: &str| turn.find(words).unwrap_or_else(|| panic!("{words}: {turn}"));
        assert!(at("read_again(&mut trees,") < at("keep_never_pages(&mut trees,") && at("keep_never_pages(&mut trees,") < at("tick(&app, &settings,"), "{turn}");
        // On a Mac as well, and with the prompt's first look: outside what only Windows' second look does.
        assert!(turn.contains("                }\n                keep_never_pages(&mut trees, &mut lock(&state.detect.never_pages),"), "{turn}");
    }

    #[test]
    fn a_chromium_window_whose_name_read_timed_out_has_no_address_bar_read() {
        // Windows, as observe_trees does it: the windows' accessible names are read; the read ran out of time.
        let open = vec![(101_isize, 20_u32, "Meet - abc - Google Chrome".to_string()), (102, 20, "Docs - Google Chrome".to_string())];
        let mut privacy = names::WindowPrivacy::default();
        let asked = privacy.to_read(&open);
        privacy.read(&asked, None);
        let titles: Vec<String> = open.iter().map(|(hwnd, pid, title)| names::judged_title(title.clone(), privacy.private(*hwnd, *pid))).collect();
        let mut trees = vec![TreeAudio { root_pid: 20, urls: Vec::new(), titles, ..browser("chrome.exe", &[], &[]) }];
        let mut reads = 0;
        fill_address_hosts(&mut trees, &mut HashMap::new(), |_| {
            reads += 1;
            Some(vec!["https://meet.google.com/abc".to_string()])
        });
        assert_eq!(reads, 0, "fail closed: no address bar is read");
        assert!(trees[0].urls.is_empty());
        // The second read answers, both windows normal: the address bars are read then.
        let asked = privacy.to_read(&open);
        privacy.read(&asked, Some(&open.iter().map(|(hwnd, _, title)| (*hwnd, title.clone())).collect::<Vec<_>>()));
        let titles: Vec<String> = open.iter().map(|(hwnd, pid, title)| names::judged_title(title.clone(), privacy.private(*hwnd, *pid))).collect();
        let mut trees = vec![TreeAudio { root_pid: 20, urls: Vec::new(), titles, ..browser("chrome.exe", &[], &[]) }];
        fill_address_hosts(&mut trees, &mut HashMap::new(), |_| {
            reads += 1;
            Some(vec!["https://meet.google.com/abc".to_string()])
        });
        assert_eq!((reads, trees[0].urls.clone()), (1, vec!["meet.google.com".to_string()]));
    }

    #[test]
    fn undo_puts_the_rules_back_as_they_were() {
        let rule = |id: &str, host: &str, app: &str| SiteRule { id: id.into(), app: app.into(), host: Some(host.into()), title_prefix: None, title_contains: None, title_equals: None, priority: 100, enabled: true, label: None };
        let before = vec![rule("a", "slack.com", "other")];
        let after = vec![rule("n", "slack.com", "never")];
        let undo = NeverUndo { id: "p".into(), before: before.clone(), after: after.clone() };
        assert_eq!(undone_rules(&after, &undo), before, "nothing changed since: as before");
        // A rule added meanwhile in Settings stays.
        let mut later = after.clone();
        later.push(rule("x", "example.org", "never"));
        assert_eq!(undone_rules(&later, &undo), vec![rule("x", "example.org", "never"), rule("a", "slack.com", "other")]);
    }

    #[test]
    fn a_prompt_s_end_names_it_and_a_late_word_for_it_never_reaches_the_next_one() {
        let code = include_str!("mod.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        // Every end says which prompt it means; the windows decide whether it still has them (`overlay::AskedFor`).
        assert!(body("fn expire_ask_later(").contains("hide_target(&app, &id);"));
        assert!(body("pub async fn answer_ask(").contains("hide_target(app, id);"));
        assert!(body("fn hide_after_undo_time(").contains("crate::overlay::hide_prompt(&app, &id);"));
        assert_eq!(body("pub fn undo_never(").matches("crate::overlay::hide_prompt(app, id);").count(), 2);
        let hide = body("fn hide_target(");
        assert!(hide.contains("crate::overlay::hide_prompt(app, id);") && hide.contains("crate::overlay::hide_ask(app, id);"), "{hide}");
        // A replaced prompt still counts as Not now when its time is over.
        let over = body("fn expire_ask_later(");
        assert!(over.find(".suppress(target.root_pid);").unwrap() < over.find("hide_target(&app, &id);").unwrap(), "{over}");
        // Its site named late (the Automation permission) and what holds it are its own too.
        let named = body("fn ask_automation_later(");
        assert!(named.contains("crate::overlay::put_prompt(&app, payload);") && !named.contains("show_prompt("), "{named}");
        assert!(body("fn set_hold<").contains("\"ask:held\", serde_json::json!({ \"id\": id, \"held\": held }));"));
    }

    #[test]
    fn the_prompt_goes_only_once_the_call_records_and_a_refused_start_leaves_it_open_with_the_reason() {
        let code = include_str!("mod.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        let answer = body("pub async fn answer_ask(");
        let (before, arms) = answer.split_once("    match answer {\n").expect("the answers");
        assert!(!before.contains("hide_target("), "never before the start was tried: {before}");
        let (records, rest) = arms.split_once("\"ignore\" | \"settings\" => {").expect("the answers that record come first");
        assert!(records.trim_start().starts_with("answer if RECORDS.contains(&answer) => {"), "{records}");
        assert_eq!(records.matches("hide_target(").count(), 1, "{records}");
        assert!(records.contains("Sees::Recorded => hide_target(app, id),"));
        assert!(records.contains("Sees::NotRecorded(why) => start_refused(app, id, target.clone(), &why),"));
        assert!(records.contains("Sees::Without(why) => crate::refusal::say(app, &why, crate::refusal::Asked::Meeting),"));
        assert!(RECORDS.iter().all(|a| ANSWERS.contains(a)));
        // Not now goes at once; a rule that couldn't be kept leaves the first look open.
        assert!(rest.trim_start().starts_with("hide_target(app, id);"), "{rest}");
        assert!(rest.contains("if kept.is_ok() { hide_target(app, id) } else { ask_again(app, id, target.clone(), false) }"));
        // Refused: open again with its whole time, held by the pointer that pressed, and the main window in front.
        let refused = body("fn start_refused(");
        assert!(refused.find("ask_again(app, id, target, true);").unwrap() < refused.find("crate::refusal::say_in_front(app, why);").unwrap());
        let again = body("fn ask_again(");
        assert!(again.contains("again.v2 && state.detect.pointer_over.load(Ordering::SeqCst)") && again.contains("expire_ask_later(app, id.to_string());"), "{again}");
        // A call that records after all takes it away: each look of the loop asks.
        let tick = body("fn tick(app: &AppHandle");
        assert!(tick.contains("is_some_and(|i| i.mode == crate::audio::RecordingMode::Call) {\n        recorded_after_all(app);"));
        let tab = browser("com.google.Chrome", &["https://claude.ai/new"], &[]);
        let target = |refused: bool| AskTarget {
            root_pid: tab.root_pid,
            name: tab.name.clone(),
            tree: tab.clone(),
            system: None,
            chip: chip_subject(&tab, None, &web_calls::CallSites::fallback()),
            clock: AskClock::new(0, PROMPT_SECONDS),
            v2: true,
            prep: None,
            refused,
        };
        let detect = DetectState::default();
        lock(&detect.asks).insert("open".into(), target(false));
        lock(&detect.asks).insert("refused".into(), target(true));
        assert_eq!(detect.take_refused(), ["refused"]);
        assert!(lock(&detect.asks).contains_key("open"), "one nobody answered keeps its own time");
        assert!(detect.take_refused().is_empty());
        assert!(!target(true).again(5_000).refused, "Undo's prompt says nothing of a refused start");
    }

    #[test]
    fn a_call_that_waits_for_everybody_s_yes_is_asked_about_in_one_place() {
        let code = include_str!("mod.rs");
        let refused = &code[code.find("\nfn start_refused(").unwrap()..];
        let refused = &refused[..refused.find("\n}\n").unwrap()];
        let waits = refused.find("if crate::said_yes::gate::says_it(why) {\n        hide_target(app, id);\n        return;\n    }").expect("the prompt goes: the call window asks");
        assert!(waits < refused.find("ask_again(app, id, target, true);").unwrap(), "{refused}");
        assert!(crate::said_yes::gate::says_it(&AppError::WaitsForYes.to_string()));
        assert!(!crate::said_yes::gate::says_it(&crate::storage::blocked_text()), "a real refusal opens it again");
    }

    #[test]
    fn a_refused_call_is_tried_again_by_itself_until_the_person_says_not_now() {
        let trees = [native("Softphone.exe")];
        let pid = trees[0].root_pid;
        let looks = |tracker: &mut CallTracker, from: u64| -> Vec<(u64, MicUseEvent)> {
            (from..from + 8).filter_map(|s| tracker.tick(s * 1_000, &trees, &[Verdict::Ask]).map(|e| (s, e))).collect()
        };
        // Record pressed: followed from then on, so auto mode starts it itself 3 s later if nothing records it.
        let mut tracker = CallTracker::new();
        tracker.adopt(pid);
        assert_eq!(looks(&mut tracker, 0), [(3, MicUseEvent::Start(SourceApp::Other))]);
        // Not now on the prompt that says it isn't recorded: before that try, and after it.
        let mut tracker = CallTracker::new();
        tracker.adopt(pid);
        tracker.tick(0, &trees, &[Verdict::Ask]);
        tracker.let_go(pid);
        assert_eq!((looks(&mut tracker, 1), tracker.adopted()), (Vec::new(), None));
        tracker.adopt(pid);
        looks(&mut tracker, 20);
        assert!(tracker.recorded().is_some());
        tracker.let_go(pid + 1);
        assert!(tracker.recorded().is_some(), "another app's answer changes nothing");
        tracker.let_go(pid);
        assert_eq!((tracker.recorded(), looks(&mut tracker, 40)), (None, Vec::new()));
        let code = include_str!("mod.rs");
        assert!(code.contains("if !RECORDS.contains(&answer)\n        && !state.capture.is_recording()\n"), "never while something records");
    }

    #[test]
    fn undo_brings_the_prompt_back_for_that_call_and_a_never_not_kept_still_goes() {
        let tab = browser("com.google.Chrome", &["https://claude.ai/new"], &[]);
        let chip = chip_subject(&tab, None, &web_calls::CallSites::fallback());
        let mut clock = AskClock::new(1_000, PROMPT_SECONDS);
        clock.set(3_000, Hold::Pointer, true);
        let target = AskTarget { root_pid: tab.root_pid, name: tab.name.clone(), tree: tab.clone(), system: None, chip, clock, v2: true, prep: None, refused: false };
        let again = target.again(60_000);
        assert_eq!((again.root_pid, again.chip.site.as_ref().map(|s| s.host.as_str())), (4_200, Some("claude.ai")));
        assert_eq!(again.clock.left(60_000), Some(PROMPT_SECONDS * 1_000), "its whole time again, nothing holding it");
        // The code: Undo asks again only while the call holds the microphone; a Never not kept shows its line and goes.
        let code = include_str!("mod.rs");
        let undo = &code[code.find("pub fn undo_never(").unwrap()..];
        let undo = &undo[..undo.find("\n}\n").unwrap()];
        assert!(undo.contains("let holding = ask.is_suppressed(target.root_pid);") && undo.contains("show_target(app, payload);") && undo.contains("expire_ask_later(app, next);"));
        // The rules not written back: Undo can be pressed again, and the prompt still goes 5 s later (never left up).
        let failed = &undo[undo.find("Err(e) => {").expect("a failed write is handled")..];
        let failed = &failed[..failed.find("return Err(e);").unwrap()];
        assert!(failed.contains("kept.get_or_insert((undo, Some(target)));") && failed.contains("hide_after_undo_time(app, id.to_string());"));
        let answer = &code[code.find("pub async fn answer_ask(").unwrap()..];
        let answer = &answer[..answer.find("\n}\n").unwrap()];
        let (before, after) = answer.split_once("hide_after_undo_time(app, id.to_string());").unwrap();
        assert!(before.contains("let kept = keep(rule);") && before.contains("let again = kept.is_ok().then(|| t.clone());"));
        assert!(after.trim_start().starts_with("}\n                kept?;"), "the error comes after the prompt's time is set");
    }

    #[test]
    fn a_test_page_is_checked_before_anything_starts() {
        // Help on every call: the test page holds the Assistant off before it starts, never after.
        let actions = include_str!("../actions.rs");
        let help = &actions[actions.find("fn help_on_every_call(").unwrap()..];
        let help = &help[..help.find("\n}\n").unwrap()];
        let held = help.find("crate::detect::assistant_held_off(&app, &client_ref)").expect("asked");
        assert!(held < help.find("crate::assist::live::start_automatic(").unwrap());
        // The prompt's answers: refused before anything records (no recording left behind a refusal), and said.
        let code = include_str!("mod.rs");
        let answer = &code[code.find("pub async fn answer_ask(").unwrap()..];
        let answer = &answer[..answer.find("\n}\n").unwrap()];
        let refused = answer.find("if refuses_on_test_page(answer, test_page) {\n        let e = AppError::msg(crate::words::tr(&crate::words::named(TEST_PAGE_NO_ASSISTANT)));\n        start_refused(app, id, target, &e.to_string());\n        return Err(e);").expect("refused");
        assert!(refused < answer.find("record_now(app, target.as_ref()).await?;").unwrap());
        assert!(refused < answer.find("keep(always_rule_for(").unwrap(), "and nothing kept either");
    }

    #[test]
    fn the_assistant_never_starts_on_a_test_page_even_with_help_on_every_call() {
        let every_call = crate::actions::assists_every_call(true, true, true);
        assert!(every_call, "Help on every call on, an automatic call, Call Assistant on");
        assert!(!helps_on_every_call(every_call, true), "a test page: nothing starts");
        assert!(helps_on_every_call(every_call, false));
        assert!(refuses_on_test_page("record_assist", true) && refuses_on_test_page("assist", true));
        assert!(!refuses_on_test_page("record", true) && !refuses_on_test_page("record_assist", false));
        // A test page by its address, by its title (Windows), never a call beside it.
        assert!(shows_test_page(&browser("com.google.Chrome", &["https://www.hackerrank.com/test/1"], &[])));
        assert!(shows_test_page(&browser("msedge.exe", &[], &["Task 1 - Codility - Microsoft\u{200b} Edge"])));
        // In a private window too: the browser's count (a Mac), the title with its marker taken off (Windows).
        assert!(shows_test_page(&TreeAudio { test_page: true, ..browser("com.google.Chrome", &[], &[]) }));
        assert!(shows_test_page(&browser("chrome.exe", &[], &["Task 1 - Codility - Google Chrome (Incognito)"])));
        assert!(!shows_test_page(&browser("chrome.exe", &[], &["Meet - abc - Google Chrome (Incognito)"])));
        assert!(!shows_test_page(&browser("com.google.Chrome", &["https://meet.google.com/x"], &[])));
        assert!(!shows_test_page(&native("Softphone.exe")));
    }

    #[test]
    fn a_private_window_names_no_site_in_either_look_and_only_a_test_page_holds_the_assistant_off() {
        // A call in Incognito, or beside an Incognito window (a Mac's read): "A website in Google Chrome", no rule.
        let mut tab = browser("com.google.Chrome", &[], &[]);
        prompt::tab_read_from("1, 0, https://meet.google.com/abc", true).unwrap().apply(&mut tab);
        let first = first_look_payload("a1", &tab, None);
        assert_eq!((first.app.as_deref(), first.site.as_deref(), first.can_rule, first.browser, first.assessment), (Some("Google Chrome"), None, false, true, false));
        let second = payload(&tab, None, true);
        assert_eq!((second.site.as_deref(), second.can_rule, second.assessment, second.assist, second.prep.is_some()), (None, false, false, true, true), "the Assistant allowed");
        // A test page in any window, a private one's too: recording only, in both looks.
        prompt::tab_read_from("1, 1, https://meet.google.com/abc", true).unwrap().apply(&mut tab);
        let first = first_look_payload("a2", &tab, None);
        assert_eq!((first.site.as_deref(), first.can_rule, first.assessment), (None, false, true));
        let second = payload(&tab, None, true);
        assert_eq!((second.site.as_deref(), second.assessment, second.assist, second.prep.is_some()), (None, true, false, false));
        // Windows: the title of a test page in an Incognito window.
        let titled = payload(&browser("chrome.exe", &[], &["Task 1 - Codility - Google Chrome (Incognito)"]), None, true);
        assert_eq!((titled.site.as_deref(), titled.assessment, titled.assist), (None, true, false));
    }

    #[test]
    fn a_test_or_exam_page_offers_recording_only() {
        let p = payload(&browser("com.google.Chrome", &["https://www.hackerrank.com/test/abc"], &[]), None, true);
        assert_eq!((p.site.as_deref(), p.assessment, p.assist, p.prep.is_some()), (Some("hackerrank.com"), true, false, false));
        assert!(sites::is_assessment("https://leetcode.com/assessment/1") && !sites::is_assessment("https://leetcode.com/problems/1"));
    }

    #[test]
    fn the_first_look_says_what_it_always_did_but_for_names() {
        let tab = browser("chrome.exe", &[], &["Voice memo studio - Google Chrome"]);
        let p = first_look_payload("a1", &tab, None);
        assert_eq!((p.app.as_deref(), p.site.as_deref(), p.v2, p.seconds, p.can_rule), (Some("Google Chrome"), Some("Voice memo studio"), false, ASK_SECONDS, true));
        let app = first_look_payload("a2", &native("com.zoiper.zoiper5"), None);
        assert_eq!((app.app.as_deref(), app.site), (Some("Zoiper5"), None));
    }

    #[test]
    fn the_first_look_keeps_its_8_seconds_and_offers_no_assistant() {
        let p = payload(&browser("com.google.Chrome", &["https://claude.ai/x"], &[]), None, false);
        assert_eq!((p.v2, p.seconds, p.assist, p.prep.is_some()), (false, ASK_SECONDS, false, false));
    }

    #[test]
    fn automation_is_asked_once_on_a_mac_for_a_browser_in_the_second_look() {
        assert!(asks_automation(true, true, true, true, false, false));
        assert!(!asks_automation(false, true, true, true, false, false), "Windows reads its address bar");
        assert!(!asks_automation(true, false, true, true, false, false), "the first look never asks");
        assert!(!asks_automation(true, true, false, true, false, false), "an app needs no address");
        assert!(!asks_automation(true, true, true, false, false, false), "Firefox can't report its tabs: nothing to ask, and asked stays unset");
        assert!(!asks_automation(true, true, true, true, true, false), "already read");
        assert!(!asks_automation(true, true, true, true, false, true), "asked once");
        // Which browsers can report them: Chrome, Edge, Brave, Arc and Safari; never Firefox.
        for (bundle, scriptable) in [("com.google.Chrome", true), ("com.apple.Safari", true), ("company.thebrowser.Browser", true), ("org.mozilla.firefox", false)] {
            assert_eq!(classify::browser_script(bundle).is_some(), scriptable, "{bundle}");
        }
    }

    #[test]
    fn the_prompt_is_told_names_and_a_host_never_a_title_or_an_address() {
        let tab = browser("com.google.Chrome", &["https://claude.ai/chat/0b9e-private?share=1"], &["Pricing review with Acme - Google Chrome"]);
        let json = serde_json::to_string(&payload(&tab, None, true)).unwrap();
        for private in ["chat/", "0b9e", "share=", "Pricing", "Acme", "https"] {
            assert!(!json.contains(private), "{private} in {json}");
        }
    }

    #[test]
    fn every_answer_the_page_sends_is_taken() {
        let ts = include_str!("../../../src/lib/ipc.ts");
        let line = ts.lines().find(|l| l.starts_with("export type AskAnswer =")).unwrap();
        let sent: Vec<&str> = line.split('"').skip(1).step_by(2).collect();
        assert!(sent.iter().all(|a| ANSWERS.contains(a)), "{sent:?}");
        assert_eq!(sent.len(), ANSWERS.len());
    }

    #[test]
    fn only_the_most_recent_apps_are_kept() {
        let mut kept = Vec::new();
        for minute in 0..12u32 {
            kept = keep_not_recorded(&[user(&format!("app{minute}"), "ignored", Some("unknown_app"))], kept, at(minute));
        }
        assert_eq!(kept.len(), KEPT_NOT_RECORDED);
        assert_eq!(kept[0].user.name, "app11");
        assert_eq!(kept[KEPT_NOT_RECORDED - 1].user.name, "app4");
    }

    #[test]
    fn a_call_that_is_over_takes_its_own_question_off_the_screen_and_no_other() {
        let detect = DetectState::default();
        let clock = AskClock::new(1_000, PROMPT_SECONDS);
        for (id, root_pid) in [("ask-1", 4_200), ("ask-2", 5_300)] {
            let tab = TreeAudio { root_pid, ..browser("com.google.Chrome", &[], &[]) };
            let chip = chip_subject(&tab, None, &web_calls::CallSites::fallback());
            lock(&detect.asks).insert(id.into(), AskTarget { root_pid, name: tab.name.clone(), tree: tab, system: None, chip, clock, v2: true, prep: None, refused: false });
        }
        assert_eq!(detect.take_over(&[]), Vec::<String>::new());
        assert_eq!(detect.take_over(&[4_200, 9_999]), ["ask-1"]);
        assert_eq!(lock(&detect.asks).keys().cloned().collect::<Vec<_>>(), ["ask-2"]);
        assert_eq!(detect.take_over(&[4_200]), Vec::<String>::new(), "once");
    }

    #[test]
    fn a_recording_takes_no_name_from_a_call_of_another_app() {
        // WhatsApp recorded by hand while a stopped Meet's page is still open: Meet's title names nobody there.
        assert!(!names_its_caller("whatsapp", SourceApp::GoogleMeet));
        assert!(names_its_caller("google_meet", SourceApp::GoogleMeet));
        // Started with the shortcut, or for a page nobody knows: a recording that names no app itself.
        assert!(names_its_caller("other", SourceApp::GoogleMeet) && names_its_caller("other", SourceApp::Other));
        let code = include_str!("mod.rs");
        let tick = &code[code.find("fn tick(app: &AppHandle").unwrap()..];
        let named = &tick[tick.find("// Caller names (since v1.2)").unwrap()..tick.find("crate::actions::set_recording_caller(app, name);").unwrap()];
        assert!(named.contains("state.capture.info().is_some_and(|i| names_its_caller(&i.source_app, source))"), "{named}");
    }

    #[test]
    fn a_record_that_had_to_wait_starts_as_record_pressed() {
        let code = include_str!("mod.rs");
        let tick = &code[code.find("fn tick(app: &AppHandle").unwrap()..];
        let start = &tick[tick.find("Some(MicUseEvent::Start(source)) => {").unwrap()..tick.find("Some(MicUseEvent::Stop(source)) => {").unwrap()];
        // Logged, kept and followed as the press it was (record_tree); every other start is auto mode's own.
        assert!(start.contains("filter(|t| lock(&detect.call).adopted() == Some(t.root_pid))"), "{start}");
        assert!(start.contains("crate::start_log::by(crate::start_log::StartedBy::Chip, record_tree(&app, Some((*pid, name)))).await"), "{start}");
        assert!(start.contains("None => crate::actions::start_call_recording(&app, source.as_str(), true).await,"), "{start}");
    }

    #[test]
    fn record_now_takes_both_sides_of_a_call_in_a_browser_nobody_can_name() {
        use crate::call_guard::{RecordNow, record_now};
        // As the loop keeps it, and as Record now asks for it.
        let pressed = |trees: &[TreeAudio]| {
            let detect = DetectState::default();
            let meeting = meeting_tree(trees, &[], None);
            *lock(&detect.browser) = browser_on_mic(trees, meeting.is_some()).map(|pid| (pid, alone_on_mic(trees, pid)));
            *lock(&detect.meeting) = meeting;
            record_now(false, detect.call_to_record())
        };
        let other = RecordNow::Call(SourceApp::Other);
        // A page nobody knows, alone or beside Claude, or a call page that merely stands open there; Claude alone, as the
        // call may be in a tab behind it.
        for urls in [&["calls.example.test"][..], &["claude.ai", "calls.example.test"], &["claude.ai", "meet.google.com"], &["claude.ai"], &[]] {
            assert_eq!(pressed(&[browser("com.google.Chrome", urls, &[])]), other, "{urls:?}");
        }
        assert_eq!(pressed(&[browser("chrome.exe", &[], &["ChatGPT - Google Chrome", "Counter 4 - Google Chrome"])]), other);
        // A call page goes by its name where no never-record site is beside it, also beside another browser.
        let meet = browser("com.google.Chrome", &["meet.google.com"], &[]);
        assert_eq!(pressed(&[TreeAudio { root_pid: 7, ..browser("com.google.Chrome", &[], &[]) }, meet]), RecordNow::Call(SourceApp::GoogleMeet));
        // Music in a browser holds no microphone, and dictation plays nothing: the room, by the microphone alone.
        let music = TreeAudio { capture_active: false, ..browser("com.google.Chrome", &["music.example.test"], &[]) };
        let dictation = TreeAudio { render_active: false, ..browser("com.google.Chrome", &["claude.ai"], &[]) };
        for trees in [&[music][..], &[dictation], &[native("Softphone.exe")], &[]] {
            assert_eq!(pressed(trees), RecordNow::InPerson, "{trees:?}");
        }
        // Nothing else takes such a browser for a meeting.
        assert_eq!(meeting_tree(&[browser("com.google.Chrome", &["claude.ai", "calls.example.test"], &[])], &[], None), None);
        let actions = include_str!("../actions.rs");
        let body = |name: &str| actions.split_once(name).and_then(|(_, rest)| rest.split_once("\n}\n")).map(|(body, _)| body).expect("the function");
        assert!(body("pub async fn record_now(").contains("state.detect.call_to_record()"));
        // New voice note never asks what is on the screen: it stays a voice note.
        assert!(body("async fn toggle_note(").contains("start_microphone_or_sound(app, mode, \"voice_note\")") && !body("async fn toggle_note(").contains("call_to_record"));
    }

    #[test]
    fn the_sound_follows_a_browser_only_for_the_recording_a_start_by_hand_began_for_it() {
        // As the loop keeps them.
        let looked = |trees: &[TreeAudio]| {
            let detect = DetectState::default();
            let meeting = meeting_tree(trees, &[], None);
            *lock(&detect.browser) = browser_on_mic(trees, meeting.is_some()).map(|pid| (pid, alone_on_mic(trees, pid)));
            *lock(&detect.meeting) = meeting;
            detect
        };
        let page = browser("com.google.Chrome", &["calls.example.test"], &[]);
        let softphone = TreeAudio { root_pid: 5_300, ..native("Softphone.exe") };
        let (with_softphone, page_alone) = ([page.clone(), softphone], [page]);
        // A softphone recorded by hand while a page holds the microphone too: both sides, by its own sound route.
        let both = looked(&with_softphone);
        assert_eq!((both.call_to_record(), both.browser_to_follow()), (Some(SourceApp::Other), None));
        assert_eq!(both.browser_followed(Some("by-hand"), &with_softphone), None);
        // The page alone: its browser's sound, for that recording and no other.
        let alone = looked(&page_alone);
        assert_eq!((alone.browser_to_follow(), alone.browser_followed(Some("by-hand"), &page_alone)), (Some(4_200), None));
        alone.began_for_browser("now".into(), 4_200);
        assert_eq!(alone.browser_followed(Some("now"), &page_alone), Some(4_200));
        assert_eq!((alone.browser_followed(Some("by-hand"), &page_alone), alone.browser_followed(None, &page_alone)), (None, None));
        // Only the one place where a call's recording has begun says so, and the loop asks for the recording that runs.
        let actions = include_str!("../actions.rs");
        let begins = actions.split_once("pub async fn start_call_recording_with(").and_then(|(_, rest)| rest.split_once("\n}\n")).map(|(body, _)| body).expect("the function");
        let said = "\n    };\n    if let Some(root_pid) = browser {\n        state.detect.began_for_browser(info.client_ref.clone(), root_pid);\n    }\n";
        assert!(actions.matches("began_for_browser(").count() == 1 && begins.contains(said));
        let code = include_str!("mod.rs");
        let tick = &code[code.find("fn tick(app: &AppHandle").unwrap()..];
        let tick = &tick[..tick.find("\n}\n").unwrap()];
        assert!(tick.contains("follows.or_else(|| detect.browser_followed(state.capture.info().map(|i| i.client_ref).as_deref(), trees))"));
    }

    #[test]
    fn a_browser_is_followed_only_while_it_holds_the_microphone() {
        let titles = ["Meet - abc-defg-hij - Google Chrome", "New chat - Claude - Google Chrome"];
        let softphone = TreeAudio { root_pid: 5_300, ..native("Softphone.exe") };
        // A Meet recorded by hand, alone and with Claude open beside it.
        for meet in [browser("chrome.exe", &[], &titles[..1]), browser("chrome.exe", &[], &titles)] {
            let detect = after_a_look(std::slice::from_ref(&meet));
            assert_eq!(detect.browser_to_follow(), Some(4_200), "{meet:?}");
            detect.began_for_browser("now".into(), 4_200);
            let quiet = TreeAudio { render_active: false, ..meet.clone() };
            let left = TreeAudio { capture_active: false, ..quiet.clone() };
            let music = TreeAudio { capture_active: false, ..meet.clone() };
            for (trees, followed) in [
                (vec![meet], Some(4_200)),
                // Nobody speaks there for a moment.
                (vec![quiet.clone()], Some(4_200)),
                // The Meet is over and the next call runs in an app nobody knows, with the browser still open, playing music or
                // closed: nothing is followed.
                (vec![left, softphone.clone()], None),
                (vec![music, softphone.clone()], None),
                (vec![softphone.clone()], None),
                // The browser takes the microphone again.
                (vec![quiet, softphone.clone()], Some(4_200)),
            ] {
                // As the loop asks (Windows 10), with auto mode off.
                let known = meeting_tree(&trees, &[], None).map(|m| m.root_pid);
                let follows = crate::audio::sound_route::call_app_root(true, None, known).or_else(|| detect.browser_followed(Some("now"), &trees));
                assert_eq!(follows, followed, "{trees:?}");
            }
        }
    }

    #[test]
    fn a_known_call_recorded_by_hand_keeps_its_browsers_sound_with_a_never_page_in_front() {
        // Auto mode off, one look of the loop: what is known, kept as the loop keeps it.
        let looks = |detect: &DetectState, trees: &[TreeAudio]| {
            let meeting = meeting_tree(trees, &[], None);
            *lock(&detect.browser) = browser_on_mic(trees, meeting.is_some()).map(|pid| (pid, alone_on_mic(trees, pid)));
            *lock(&detect.meeting) = meeting.clone();
            meeting.map(|m| m.root_pid)
        };
        // Whose sound a recording follows then (Windows 10), by its client_ref.
        let follows = |detect: &DetectState, trees: &[TreeAudio], meeting: Option<u32>, running: &str| {
            crate::audio::sound_route::call_app_root(true, None, meeting).or_else(|| detect.browser_followed(Some(running), trees))
        };
        let titles = ["Meet - abc-defg-hij - Google Chrome", "New chat - Claude - Google Chrome"];
        let looked = [
            (browser("com.google.Chrome", &["meet.google.com"], &[]), browser("com.google.Chrome", &["meet.google.com", "claude.ai"], &[])),
            (browser("chrome.exe", &[], &titles[..1]), browser("chrome.exe", &[], &titles)),
        ];
        for (meet, beside_claude) in looked {
            let (meet, beside_claude) = ([meet], [beside_claude]);
            let detect = DetectState::default();
            // A Meet call, recorded with Record now: marked for that recording.
            assert_eq!(looks(&detect, &meet), Some(4_200), "{meet:?}");
            assert_eq!((detect.call_to_record(), detect.browser_to_follow()), (Some(SourceApp::GoogleMeet), Some(4_200)));
            detect.began_for_browser("now".into(), 4_200);
            assert_eq!(follows(&detect, &meet, Some(4_200), "now"), Some(4_200));
            // Claude opens in another window: no call is known any more, and the same browser is still the one followed.
            let meeting = looks(&detect, &beside_claude);
            assert_eq!(meeting, None, "{beside_claude:?}");
            assert_eq!(follows(&detect, &beside_claude, meeting, "now"), Some(4_200));
            // The mark is that recording's own: another one by hand follows no browser.
            assert_eq!(follows(&detect, &beside_claude, meeting, "by-hand"), None);
        }
        // A call in an app of its own marks nothing, also with a browser on the microphone beside it.
        let whatsapp = TreeAudio { root_pid: 900, ..native("WhatsApp.exe") };
        for trees in [vec![whatsapp.clone()], vec![whatsapp, browser("chrome.exe", &["calls.example.test"], &[])]] {
            let detect = DetectState::default();
            assert_eq!(looks(&detect, &trees), Some(900), "{trees:?}");
            assert_eq!((detect.call_to_record(), detect.browser_to_follow()), (Some(SourceApp::Whatsapp), None));
        }
    }

    /// What one look of the loop keeps, with auto mode off.
    fn after_a_look(trees: &[TreeAudio]) -> DetectState {
        let detect = DetectState::default();
        let meeting = meeting_tree(trees, &[], None);
        *lock(&detect.beside) = call_beside(trees, &[], meeting.is_some());
        *lock(&detect.browser) = browser_on_mic(trees, meeting.is_some()).map(|pid| (pid, alone_on_mic(trees, pid)));
        *lock(&detect.meeting) = meeting;
        detect
    }

    /// What the loop keeps at each of these looks, a second apart, the never-record pages seen before among them.
    fn second_by_second(looks: impl IntoIterator<Item = TreeAudio>) -> Vec<DetectState> {
        let mut never = HashMap::new();
        let look = |(second, tree): (u64, TreeAudio)| {
            let mut trees = [tree];
            keep_never_pages(&mut trees, &mut never, second * 1_000, &[]);
            after_a_look(&trees)
        };
        (0u64..).zip(looks).map(look).collect()
    }

    /// A page in front of a browser's window: its host and its title.
    type Page = (&'static str, &'static str);
    const MEET: Page = ("meet.google.com", "Meet - abc-defg-hij - Google Chrome");
    const CLAUDE: Page = ("claude.ai", "New chat - Claude - Google Chrome");
    const REPORT: Page = ("docs.google.com", "Report - Google Docs - Google Chrome");

    /// How such pages are read: by their addresses on a Mac, on Windows by their titles, with the hosts where the address bars
    /// were read.
    const READS: [&str; 3] = ["addresses", "titles", "titles and hosts"];

    /// A browser that holds the microphone and plays sound with these pages in front of its windows, as they are read.
    fn in_front(how: &str, pages: &[Page]) -> TreeAudio {
        let hosts: Vec<&str> = pages.iter().map(|(host, _)| *host).collect();
        let titles: Vec<&str> = pages.iter().map(|(_, title)| *title).collect();
        match how {
            "addresses" => browser("com.google.Chrome", &hosts, &[]),
            "titles" => browser("chrome.exe", &[], &titles),
            _ => browser("chrome.exe", &hosts, &titles),
        }
    }

    /// Where the product code says `what`, and how often: "privacy/mod.rs: 2" (tests aren't counted).
    fn said_in(what: &str) -> Vec<String> {
        let src = std::path::Path::new(concat!(env!("CARGO_MANIFEST_DIR"), "/src"));
        let (mut folders, mut said) = (vec![src.to_path_buf()], Vec::new());
        while let Some(folder) = folders.pop() {
            for entry in std::fs::read_dir(folder).unwrap().map(|entry| entry.unwrap().path()) {
                if entry.is_dir() {
                    folders.push(entry);
                } else if entry.extension().is_some_and(|end| end == "rs") {
                    let text = std::fs::read_to_string(&entry).unwrap();
                    let times = text.split("\nmod tests {").next().unwrap().matches(what).count();
                    if times > 0 {
                        let file = entry.strip_prefix(src).unwrap().display().to_string().replace('\\', "/");
                        said.push(format!("{file}: {times}"));
                    }
                }
            }
        }
        said.sort();
        said
    }

    #[test]
    fn a_page_recorded_from_its_question_is_the_browser_followed_or_none_is() {
        let page = browser("com.google.Chrome", &["calls.example.test"], &[]);
        let meet = TreeAudio { root_pid: 5_300, ..browser("com.microsoft.edgemac", &["meet.google.com"], &[]) };
        // Meet is known in another browser: followed for a start by hand, but not once Record was pressed on the page's question,
        // nor while the page may only have let go of the microphone for a moment.
        let detect = after_a_look(&[page.clone(), meet.clone()]);
        assert_eq!(detect.browser_to_follow(), Some(5_300));
        lock(&detect.call).adopt(4_200);
        assert_eq!(detect.browser_to_follow(), None);
        lock(&detect.call).waits(4_200);
        assert_eq!(detect.browser_to_follow(), None);
        let after = [1_000, 4_000, 6_000].map(|now| {
            lock(&detect.call).tick(now, std::slice::from_ref(&meet), &[Verdict::Ignore(IgnoreReason::AutoOff)]);
            detect.browser_to_follow()
        });
        assert_eq!(after, [None, None, Some(5_300)], "the page's call is over after 5 s");
        // The page's own browser is followed, and none for an app that is no browser.
        let alone = after_a_look(&[page]);
        lock(&alone.call).waits(4_200);
        assert_eq!(alone.browser_to_follow(), Some(4_200));
        let beside = after_a_look(&[TreeAudio { root_pid: 900, ..native("Softphone.exe") }, meet.clone()]);
        lock(&beside.call).waits(900);
        assert_eq!(beside.browser_to_follow(), None);
        // A call that the app found by itself takes nothing from the next one.
        let next = after_a_look(std::slice::from_ref(&meet));
        let found = browser("com.google.Chrome", &["meet.google.com"], &[]);
        for now in [0, 1_000, 2_000, 3_000] {
            lock(&next.call).tick(now, std::slice::from_ref(&found), &[Verdict::Record(SourceApp::GoogleMeet)]);
        }
        assert_eq!(lock(&next.call).recorded(), Some((4_200, SourceApp::GoogleMeet)));
        assert_eq!(next.browser_to_follow(), Some(5_300));
    }

    #[test]
    fn every_start_by_hand_says_its_browser_once_its_recording_has_begun() {
        let actions = include_str!("../actions.rs");
        let body = |code: &'static str, head: &str| code.split_once(head).and_then(|(_, rest)| rest.split_once("\n}\n")).map(|(body, _)| body).unwrap_or_else(|| panic!("{head}"));
        // Asked after the call window's yes and as the capture starts, said once it runs: one that waits or is refused says nothing.
        let begins = body(actions, "pub async fn start_call_recording_with(");
        let places = [
            "crate::said_yes::gate::before_start(app, source_app, auto, captions)?;",
            "let browser = if crate::said_yes::gate::pressed_by_hand(auto) { state.detect.browser_to_follow() } else { None };",
            "state.capture.start(",
            "state.detect.began_for_browser(",
        ]
        .map(|part| begins.find(part).unwrap_or_else(|| panic!("{part}")));
        assert!(places.is_sorted(), "{places:?}");
        assert_eq!(actions.matches("browser_to_follow()").count(), 1);
        // Each start of a call goes through that place, and says whether it is one by hand (`false`).
        let (detect, live) = (include_str!("mod.rs"), include_str!("../assist/live.rs"));
        for (code, start, says) in [
            // By hand: Start in a window, Record now, the shortcut that saves, captions and Live Assist while nothing records.
            (include_str!("../commands.rs"), "pub async fn start_recording(", "start_call_recording(&app, source_app.as_deref().or(meeting).unwrap_or(\"other\"), false)"),
            (actions, "pub async fn record_now(", "start_call_recording(app, source.as_str(), false)"),
            (actions, "pub async fn toggle_recording(", "start_call_recording(app, \"other\", false)"),
            (actions, "pub async fn toggle_captions(", "start_call_recording_with(app, \"other\", false, true)"),
            (live, "async fn recording_session(", "start_call_recording_with(app, source, false, true)"),
            // The app's own, and Record on a question.
            (actions, "pub async fn start_backup(", "start_call_recording(app, source.as_str(), true)"),
            (detect, "\nfn tick(", "start_call_recording(&app, source.as_str(), true)"),
            (detect, "\nasync fn record_tree(", "start_call_recording(app, SourceApp::Other.as_str(), true)"),
            // As they were asked for: after the yes, the next part of a call, and what passes it on.
            (include_str!("../said_yes/gate.rs"), "async fn begin(", "start_call_recording_with(app, &source, by_itself, wants.captions)"),
            (include_str!("../app_life/goes_on.rs"), "\nasync fn start(", "start_call_recording_with(app, &was.source, was.by_itself, was.captions)"),
            (actions, "pub async fn start_call_recording(", "start_call_recording_with(app, source_app, auto, captions)"),
        ] {
            assert!(body(code, start).contains(says), "{start}");
        }
    }

    #[test]
    fn a_call_page_beside_a_never_record_site_is_a_meeting_for_a_share_and_the_apps_own_windows() {
        let titles = ["Meet - abc-defg-hij - Google Chrome", "New chat - Claude - Google Chrome"];
        let meet = [browser("com.google.Chrome", &["claude.ai", "meet.google.com"], &[]), browser("chrome.exe", &[], &titles)];
        for beside in &meet {
            let detect = after_a_look(std::slice::from_ref(beside));
            assert_eq!(detect.meeting_for_share(), Some((4_200, SourceApp::GoogleMeet)), "{beside:?}");
            assert_eq!((detect.meeting(), detect.call_to_record(), detect.browser_on_mic()), (None, Some(SourceApp::Other), Some(4_200)), "{beside:?}");
            // Music holds no microphone, and dictation plays nothing.
            for one_way in [TreeAudio { capture_active: false, ..beside.clone() }, TreeAudio { render_active: false, ..beside.clone() }] {
                assert_eq!(after_a_look(&[one_way]).meeting_for_share(), None, "{beside:?}");
            }
        }
        // As before: a page nobody can name, a never-record site alone, and an app nobody knows.
        for urls in [&["calls.example.test"][..], &["claude.ai", "calls.example.test"], &["claude.ai"], &[]] {
            assert_eq!(after_a_look(&[browser("com.google.Chrome", urls, &[])]).meeting_for_share(), None, "{urls:?}");
        }
        assert_eq!(after_a_look(&[native("Softphone.exe")]).meeting_for_share(), None);
        // A call that is known goes first.
        let whatsapp = TreeAudio { root_pid: 900, ..native("WhatsApp.exe") };
        let in_edge = TreeAudio { root_pid: 5_300, ..browser("msedge.exe", &["meet.google.com"], &[]) };
        for (known, is) in [(whatsapp, (900, SourceApp::Whatsapp)), (in_edge, (5_300, SourceApp::GoogleMeet))] {
            assert_eq!(after_a_look(&[meet[0].clone(), known]).meeting_for_share(), Some(is));
        }
        // The loop keeps it at each look. Only the share watch asks for it, once on each system, for the app's own windows the
        // question whether a call is on and the main window's hide until the call ends, and the pictures and screen help, once
        // each, to hold back.
        let code = include_str!("mod.rs");
        let tick = &code[code.find("fn tick(app: &AppHandle").unwrap()..];
        let tick = &tick[..tick.find("\n}\n").unwrap()];
        assert!(tick.contains("*lock(&detect.beside) = call_beside(trees, rules, meeting.is_some());\n    *lock(&detect.meeting) = meeting;"));
        assert_eq!(said_in(".meeting_for_share()"), ["assist/screen_help.rs: 1", "privacy/mod.rs: 2", "privacy/watch.rs: 2", "screens/mod.rs: 1"]);
        let privacy = include_str!("../privacy/mod.rs");
        let in_call = privacy.split_once("pub fn in_call_now<").and_then(|(_, rest)| rest.split_once("\n}\n")).map(|(body, _)| body).expect("the function");
        assert!(in_call.contains("s.capture.is_recording() || s.detect.meeting_for_share().is_some() || s.assist.session_id().is_some()"), "{in_call}");
    }

    #[test]
    fn a_never_record_page_that_opens_or_closes_beside_a_call_changes_nothing_for_the_apps_own_windows() {
        let titles = ["Meet - abc-defg-hij - Google Chrome", "New chat - Claude - Google Chrome"];
        let looked = [
            (browser("com.google.Chrome", &["meet.google.com"], &[]), browser("com.google.Chrome", &["meet.google.com", "claude.ai"], &[])),
            (browser("chrome.exe", &[], &titles[..1]), browser("chrome.exe", &[], &titles)),
        ];
        for (meet, beside_claude) in looked {
            let (privacy, mut never, start) = (crate::privacy::Privacy::new(), HashMap::new(), Instant::now());
            // A Meet, Claude opened in another window and closed again, and the Meet over, with nothing recorded: a call from its
            // start to its end, and one change at each of the two.
            let over = TreeAudio { capture_active: false, render_active: false, ..meet.clone() };
            let mut told = Vec::new();
            for (second, tree) in (0u64..).zip([&over, &meet, &beside_claude, &beside_claude, &meet, &meet, &over]) {
                let mut trees = [tree.clone()];
                keep_never_pages(&mut trees, &mut never, second * 1_000, &[]);
                let in_call = after_a_look(&trees).meeting_for_share().is_some();
                told.push((in_call, privacy.note_in_call(in_call, start + Duration::from_secs(second))));
            }
            let goes_on = (true, false);
            assert_eq!(told, [(false, false), (true, true), goes_on, goes_on, goes_on, goes_on, (false, true)], "{meet:?}");
        }
    }

    #[test]
    fn a_call_beside_a_never_record_site_goes_on_until_it_is_over_whatever_else_is_opened() {
        // A Meet; Claude in a second window; a document in a third; the document in the place of Claude, which is only remembered
        // from then on; that window closed.
        let shown: [&[Page]; 9] =
            [&[MEET], &[MEET, CLAUDE], &[MEET, CLAUDE], &[MEET, CLAUDE, REPORT], &[MEET, CLAUDE, REPORT], &[MEET, REPORT], &[MEET, REPORT], &[MEET], &[MEET]];
        for how in READS {
            let over = TreeAudio { capture_active: false, render_active: false, ..in_front(how, &[MEET]) };
            let looks = [over.clone()].into_iter().chain(shown.iter().map(|pages| in_front(how, pages))).chain([over]);
            let calls: Vec<_> = second_by_second(looks).iter().map(DetectState::meeting_for_share).collect();
            let on = Some((4_200, SourceApp::GoogleMeet));
            assert_eq!(calls, [None, on, on, on, on, on, on, on, on, on, None], "{how}");
            // The app's own windows hear of its start and of its end.
            let privacy = crate::privacy::Privacy::new();
            let changes = calls.iter().filter(|call| privacy.note_in_call(call.is_some(), Instant::now())).count();
            assert_eq!(changes, 2, "{how}");
        }
    }

    #[test]
    fn a_voice_chat_on_a_never_record_site_beside_an_ordinary_page_is_no_call() {
        // Also once that site is only remembered.
        let shown: [&[Page]; 5] = [&[CLAUDE], &[CLAUDE, REPORT], &[CLAUDE, REPORT], &[REPORT], &[REPORT]];
        for how in READS {
            for detect in second_by_second(shown.map(|pages| in_front(how, pages))) {
                assert_eq!((detect.meeting_for_share(), detect.meeting()), (None, None), "{how}");
            }
        }
    }

    #[test]
    fn the_hide_until_this_call_ends_lives_through_a_never_record_page_and_ends_after_the_call() {
        use crate::privacy::share::{HideFor, MainHideTimer, hide_until};
        // Each for eight seconds, longer than the timer waits once a call is gone.
        let shown: [&[Page]; 5] = [&[MEET], &[MEET, CLAUDE], &[MEET, CLAUDE, REPORT], &[MEET, REPORT], &[MEET]];
        for how in READS {
            let over = TreeAudio { capture_active: false, render_active: false, ..in_front(how, &[MEET]) };
            let looks = shown.iter().flat_map(|pages| std::iter::repeat_n(in_front(how, pages), 8)).chain(std::iter::repeat_n(over, 8));
            let goes_on: Vec<bool> = second_by_second(looks).iter().map(|detect| detect.meeting_for_share().is_some()).collect();
            // It can be chosen at any moment of the call, and not after it.
            let chosen = |second: usize| hide_until(HideFor::CallEnds, chrono::Local::now(), goes_on[second]);
            assert!((0..40).all(|second| chosen(second).is_ok()) && (40..48).all(|second| chosen(second).is_err()), "{how}");
            // The timer looks every other second: the call is over from the 40th on, the hide six seconds later.
            let (hide, mut timer) = (chosen(0).expect("a call is on"), MainHideTimer::default());
            let ends: Vec<usize> = (0..48usize).step_by(2).filter(|&second| timer.tick(Some(&hide), second as i64 * 1_000, goes_on[second])).collect();
            assert_eq!(ends, [46], "{how}");
        }
    }

    #[test]
    fn a_start_by_hand_follows_the_browser_of_a_call_page_beside_a_never_record_site_only_with_no_other_app_on_the_microphone() {
        let softphone = TreeAudio { root_pid: 5_300, ..native("Softphone.exe") };
        for how in READS {
            for (trees, followed) in [
                // A known call, whatever else is on the microphone.
                (vec![in_front(how, &[MEET]), softphone.clone()], Some(4_200)),
                // Beside that site no call is known: the browser alone on the microphone keeps its sound.
                (vec![in_front(how, &[MEET, CLAUDE])], Some(4_200)),
                (vec![in_front(how, &[MEET, CLAUDE, REPORT])], Some(4_200)),
                // With the softphone there either of the two may be in a call, and the softphone's other side must not be lost.
                (vec![in_front(how, &[MEET, CLAUDE]), softphone.clone()], None),
                (vec![in_front(how, &[MEET, CLAUDE, REPORT]), softphone.clone()], None),
                (vec![in_front(how, &[CLAUDE, REPORT]), softphone.clone()], None),
            ] {
                let detect = after_a_look(&trees);
                assert_eq!(detect.browser_to_follow(), followed, "{trees:?}");
                // Record was pressed on the other app's question: its call isn't in a browser.
                lock(&detect.call).waits(5_300);
                assert_eq!(detect.browser_to_follow(), None, "{trees:?}");
            }
        }
    }

    #[test]
    fn beside_a_never_record_site_the_pictures_and_screen_help_are_given_no_meeting() {
        let given = |how: &str, pages: &[Page]| after_a_look(&[in_front(how, pages)]).meeting().map(|m| (m.root_pid, m.app, m.browser));
        for how in READS {
            // A call page, also with an ordinary page there: its browser, whose window they look for.
            for pages in [&[MEET][..], &[MEET, REPORT]] {
                assert_eq!(given(how, pages), Some((4_200, SourceApp::GoogleMeet, true)), "{how}: {pages:?}");
            }
            // With that site in front of a window they are given none: its window must not be taken for the call's.
            for pages in [&[MEET, CLAUDE][..], &[MEET, CLAUDE, REPORT], &[CLAUDE, REPORT], &[CLAUDE]] {
                assert_eq!(given(how, pages), None, "{how}: {pages:?}");
            }
        }
    }

    #[test]
    fn every_place_that_counts_a_call_page_beside_a_never_record_site_is_known() {
        // Only a share's meeting reads what the loop keeps of it.
        assert_eq!(said_in("lock(&self.beside)"), ["detect/mod.rs: 1"]);
        // The pictures and screen help ask for the meeting, which that page isn't; nor does it make a recording a call.
        let (screens, help) = (include_str!("../screens/mod.rs"), include_str!("../assist/screen_help.rs"));
        for (code, head, says) in [
            (screens, "fn capture_loop(", "let meeting = state.detect.meeting();\n        live.follow(settings.screens_during, meeting.is_some());"),
            (help, "fn listed(", "let meeting = state.detect.meeting();"),
            (help, "fn resolve(", "let meeting = state.detect.meeting();"),
        ] {
            let body = code.split_once(head).and_then(|(_, rest)| rest.split_once("\n}\n")).map(|(body, _)| body).unwrap_or_else(|| panic!("{head}"));
            assert!(body.contains(says), "{head}");
        }
        // The hide until the call ends asks at its start and at each look of its timer, by one name. What a page offers and what
        // waits in a call go by the call detected.
        assert_eq!(said_in("this_call_goes_on("), ["privacy/mod.rs: 2"]);
        assert_eq!(said_in("call_detected("), ["overlay/in_call.rs: 1", "privacy/check.rs: 1"]);
        let privacy = include_str!("../privacy/mod.rs");
        for (head, says) in [
            ("pub fn hide_main(", "share::hide_until(choice, chrono::Local::now(), this_call_goes_on(app))"),
            ("pub fn spawn_main_hide_timer(", ".tick(hide.as_ref(), now_ms(), this_call_goes_on(&app))"),
            ("fn this_call_goes_on<", "s.detect.meeting_for_share().is_some()"),
            ("pub fn call_detected<", "s.detect.meeting().is_some()"),
        ] {
            let body = privacy.split_once(head).and_then(|(_, rest)| rest.split_once("\n}\n")).map(|(body, _)| body).unwrap_or_else(|| panic!("{head}"));
            assert!(body.contains(says), "{head}");
        }
    }

    #[test]
    fn a_change_of_the_call_offered_is_told_once_and_never_waited_for() {
        let detect = DetectState::default();
        let offer = |missed: bool| Some(CallOffer { root_pid: 4_200, name: "com.google.Chrome".into(), missed });
        // Every look says what is offered; only a change is passed on (the window, the icon and its menu).
        let told: Vec<bool> = [None, offer(true), offer(true), offer(false), None, None].into_iter().map(|now| detect.offers(now)).collect();
        assert_eq!(told, [false, true, false, true, true, false]);
        assert_eq!(detect.offer(), None);
        // In the loop: a recording's start and stop come first, and the status is told off the loop.
        let code = include_str!("mod.rs");
        let tick = &code[code.find("fn tick(app: &AppHandle").unwrap()..];
        let tick = &tick[..tick.find("\n}\n").unwrap()];
        let (before, after) = tick.split_once("if detect.offers(offer) {").expect("the loop keeps what is offered");
        assert!(before.contains("Some(MicUseEvent::Start(source)) => {") && before.contains("Some(MicUseEvent::Stop(source)) => {"));
        assert!(after.contains("tauri::async_runtime::spawn(async move { crate::actions::emit_status(&app) });"));
        assert_eq!(tick.matches("emit_status").count(), 1);
    }

    #[test]
    fn it_says_names_reasons_and_a_time_only() {
        let kept = NotRecorded { user: user("slack.exe", "ignored", Some("unknown_app")), at: at(0) };
        let json = serde_json::to_value(&kept).unwrap();
        assert_eq!(json["at"], "2025-11-17T12:00:00Z");
        assert_eq!(json["user"]["name"], "slack.exe");
        assert_eq!(json["user"]["reason"], "unknown_app");
        let keys: Vec<&str> = json["user"].as_object().unwrap().keys().map(String::as_str).collect();
        assert_eq!(keys.len(), 7, "{keys:?}");
    }
}
