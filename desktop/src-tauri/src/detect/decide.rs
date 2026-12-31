//! The two-way audio decision (pure). A call is an application process tree that holds the microphone AND plays
//! audio; dictation holds only the microphone. Browsers are judged by the site they show, never by name.

use std::collections::{HashMap, HashSet};

use serde::Serialize;

use super::classify::{SourceApp, classify_any, is_browser};
use super::sites::{SiteRule, SiteVerdict, app_by_name, match_site_but, never_by_name, site_of};
use super::state::{MicUseEvent, MicUseState, MicUseStateMachine};

/// Start window: both signals must hold this long before a recording starts.
pub const START_AFTER_MS: u64 = 3_000;
/// Stop window: the recorded tree must release the microphone this long before the recording stops.
pub const STOP_AFTER_MS: u64 = 5_000;
/// The unknown-app chip is offered at most once per tree in this period.
pub const ASK_AGAIN_AFTER_MS: u64 = 10 * 60 * 1_000;
/// A tree's microphone free this long ends its call: the next time it holds the microphone is a new call, with a question
/// of its own. A shorter gap (a page that lets go of it for a moment) is still the same call.
pub const NEW_CALL_AFTER_MS: u64 = 3_000;

/// One application process tree that holds the microphone.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct TreeAudio {
    pub root_pid: u32,
    /// Root image file name (Windows) / bundle id (macOS); "a protected process" if unreadable.
    pub name: String,
    pub pfn: Option<String>,
    /// Some process of the tree has an Active capture session.
    pub capture_active: bool,
    /// Some process of the tree has an Active render session.
    pub render_active: bool,
    /// Visible top-level window titles of the tree (Windows).
    pub titles: Vec<String>,
    /// Active-tab URLs (macOS with Automation granted).
    pub urls: Vec<String>,
    /// A window of the tree shows a test or exam page by the browser's own count (macOS): private windows included, yes
    /// or no only, their addresses never read.
    pub test_page: bool,
}

/// Whether the recorded call plays sound now (pure): the tree of its app (`recorded`, its root pid) runs its sound
/// output; for a call recorded by hand (no app known), any app holding the microphone does. A call app keeps its
/// output running while nobody speaks, so this is never enough alone (`audio::health::SystemSide::playing`).
pub fn call_plays(trees: &[TreeAudio], recorded: Option<u32>) -> bool {
    match recorded {
        Some(pid) => trees.iter().any(|t| t.root_pid == pid && t.render_active),
        None => trees.iter().any(|t| t.capture_active && t.render_active),
    }
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Verdict {
    Record(SourceApp),
    Ask,
    Ignore(IgnoreReason),
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum IgnoreReason {
    Dictation,
    UnknownSite,
    UnknownApp,
    NeverRecord,
    AutoOff,
    /// The call app is switched off in Settings → Auto-record.
    AppOff,
    /// The person's call rules say not to record calls in this app (contract 2.0.0-w: a Source's or the default's
    /// "Don't record", decided before the caller is known).
    CallRule,
}

impl IgnoreReason {
    pub fn as_str(self) -> &'static str {
        match self {
            IgnoreReason::Dictation => "dictation",
            IgnoreReason::UnknownSite => "unknown_site",
            IgnoreReason::UnknownApp => "unknown_app",
            IgnoreReason::NeverRecord => "never_record",
            IgnoreReason::AutoOff => "auto_off",
            IgnoreReason::AppOff => "app_off",
            IgnoreReason::CallRule => "call_rule",
        }
    }
}

/// Per-app auto-record switches (`autoRecordApps`): a call app switched off is ignored by auto mode; recording it
/// by hand still works. Apps missing from the map are on.
pub fn apply_app_switches(verdict: Verdict, apps: &HashMap<String, bool>) -> Verdict {
    match verdict {
        Verdict::Record(app) if apps.get(app.as_str()) == Some(&false) => Verdict::Ignore(IgnoreReason::AppOff),
        other => other,
    }
}

/// The person's call rules (contract 2.0.0-w): a call app whose calls they don't record (its Source's or the default's
/// "Don't record") is not started; recording it by hand still works.
pub fn apply_call_rules(verdict: Verdict, policy: &crate::call_rules::Policy) -> Verdict {
    match verdict {
        Verdict::Record(app) if policy.blocks_at_start(app.as_str()) => Verdict::Ignore(IgnoreReason::CallRule),
        // Calls aren't recorded by themselves under the account's Don't record: no "Record?" chip either, as under this
        // computer's own Don't record calls (decision 29).
        Verdict::Ask if !policy.offers_unknown_apps() => Verdict::Ignore(IgnoreReason::CallRule),
        other => other,
    }
}

/// The call app the tree's own identity names (native apps such as WhatsApp, Zoom, Teams).
pub fn native_app(t: &TreeAudio) -> Option<SourceApp> {
    classify_any(&t.name, t.pfn.as_deref())
}

/// A browser tree: a browser identity that is not a native call app (a WhatsApp package outranks its image name).
pub fn is_browser_tree(t: &TreeAudio) -> bool {
    native_app(t).is_none() && is_browser(&t.name)
}

/// What the tree is: (identified app, matched site host or rule id, blocked by a never-record rule).
pub fn identify(t: &TreeAudio, user_rules: &[SiteRule]) -> (Option<SourceApp>, Option<String>, bool) {
    identify_but(t, user_rules, &|_| false)
}

/// [`identify`] with the call apps that aren't recorded by themselves (`off`, `sites::match_site_but`).
fn identify_but(t: &TreeAudio, user_rules: &[SiteRule], off: &dyn Fn(&str) -> bool) -> (Option<SourceApp>, Option<String>, bool) {
    if is_browser_tree(t) {
        return match match_site_but(&t.titles, &t.urls, user_rules, off) {
            SiteVerdict::App { app, rule_id } => (SourceApp::from_wire(&app).filter(|a| a.desktop_knows()), Some(site_of(&rule_id, user_rules)), false),
            SiteVerdict::Never { rule_id } => (None, Some(site_of(&rule_id, user_rules)), true),
            SiteVerdict::Beside { .. } | SiteVerdict::Unknown => (None, None, false),
        };
    }
    if never_by_name(&t.name, user_rules) {
        return (None, None, true);
    }
    (native_app(t).or_else(|| app_by_name(&t.name, user_rules)), None, false)
}

/// The call page beside a never-record site whose app isn't recorded by itself (pure): its app and its site.
pub fn beside_call(t: &TreeAudio, user_rules: &[SiteRule]) -> Option<(SourceApp, String)> {
    let (app, site, _) = identify_but(t, user_rules, &|_| true);
    app.zip(site)
}

/// The decision for one tree. Native call apps and recognised sites record only with two-way audio; unknown
/// trees are ignored, or offered as a chip when `ask_unknown` is on and the tree plays audio.
pub fn decide(t: &TreeAudio, user_rules: &[SiteRule], ask_unknown: bool, auto_mode: bool) -> Verdict {
    decide_but(t, user_rules, ask_unknown, auto_mode, &|_| false)
}

/// [`decide`] with the call apps that aren't recorded by themselves (`off`), which are never asked about by name either.
fn decide_but(t: &TreeAudio, user_rules: &[SiteRule], ask_unknown: bool, auto_mode: bool, off: &dyn Fn(&str) -> bool) -> Verdict {
    if !auto_mode {
        return Verdict::Ignore(IgnoreReason::AutoOff);
    }
    let two_way = t.capture_active && t.render_active;
    let (app, _, never) = identify_but(t, user_rules, off);
    if never {
        return Verdict::Ignore(IgnoreReason::NeverRecord);
    }
    match app {
        Some(app) if two_way => Verdict::Record(app),
        Some(_) => Verdict::Ignore(IgnoreReason::Dictation),
        None if ask_unknown && two_way => Verdict::Ask,
        None if is_browser_tree(t) => Verdict::Ignore(IgnoreReason::UnknownSite),
        None => Verdict::Ignore(IgnoreReason::UnknownApp),
    }
}

/// Whether an app or page EchoLedger doesn't know is asked about (pure): any of them with "Ask about unknown apps" on
/// (`switch_on`); a page in a browser without it too, as most calls nobody told the app about are held there. A computer
/// nobody is signed in to can't record, so the switch alone decides there.
pub fn asks_about(t: &TreeAudio, switch_on: bool, signed_in: bool) -> bool {
    switch_on || (signed_in && is_browser_tree(t))
}

/// Whether the question about this tree names its call page (pure, as `prompt::asked_page` does: never with a private window
/// open), and if so whether that page is beside a never-record site.
fn names_a_call(t: &TreeAudio, user_rules: &[SiteRule], off: &dyn Fn(&str) -> bool) -> Option<bool> {
    if !is_browser_tree(t) || super::names::private_window(&t.titles) {
        return None;
    }
    match match_site_but(&t.titles, &t.urls, user_rules, off) {
        SiteVerdict::Beside { page } => page.map(|_| true),
        _ => super::web_calls::tab_site(&super::web_calls::now(), &t.urls, &t.titles)?.product.map(|_| false),
    }
}

/// The tree auto mode would record: the first `Record` with native apps before browsers, then ascending root pid.
pub fn pick_candidate(trees: &[TreeAudio], verdicts: &[Verdict]) -> Option<(u32, SourceApp)> {
    trees
        .iter()
        .zip(verdicts)
        .filter_map(|(t, v)| match v {
            Verdict::Record(app) => Some((is_browser_tree(t), t.root_pid, *app)),
            _ => None,
        })
        .min_by_key(|(browser, pid, _)| (*browser, *pid))
        .map(|(_, pid, app)| (pid, app))
}

fn holds_mic(trees: &[TreeAudio], pid: u32) -> bool {
    trees.iter().any(|t| t.root_pid == pid && t.capture_active)
}

/// What records at a look.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub enum Recording {
    #[default]
    Nothing,
    /// A voice note or the room ("Record now" with no call EchoLedger knows): only the person stops it, or a call that
    /// takes it over.
    Note,
    /// A call. `by_itself`: its call's end stops it (auto mode's, or Record on the prompt); else only the person does.
    Call { by_itself: bool },
}

/// A call whose recording ended while it went on (Stop, by hand).
#[derive(Clone, Copy, Debug)]
struct Left {
    root_pid: u32,
    app: SourceApp,
    /// Since when it has let go of the microphone.
    free_since: Option<u64>,
}

/// Feeds [`MicUseStateMachine`] once per tick. While idle or waiting, the candidate tree must stay the same and
/// keep both signals for the whole start window (a change of tree or app restarts it). Once recording, the label
/// is fixed: the recorded tree only has to keep the microphone (its audio may go quiet, tab switches never
/// relabel).
#[derive(Clone, Debug)]
pub struct CallTracker {
    machine: MicUseStateMachine,
    candidate_pid: Option<u32>,
    recorded: Option<(u32, SourceApp)>,
    adopted: Option<u32>,
    /// Since when the adopted tree has let go of the microphone.
    adopted_free: Option<u64>,
    /// The calls stopped by hand that go on, the newest last: never started again by themselves until they are over
    /// ([`NEW_CALL_AFTER_MS`]). They keep no other call from being recorded.
    left: Vec<Left>,
    /// The recording of the tree followed here has been seen running.
    running: bool,
    /// What [`Self::over`] says next, and what it says once that takes nothing from another call ([`Self::say_who_is_over`]).
    over: Vec<SourceApp>,
    gone: Vec<SourceApp>,
    /// Beside the call stopped by hand another app holds the microphone.
    others: bool,
}

impl Default for CallTracker {
    fn default() -> Self {
        Self::new()
    }
}

impl CallTracker {
    pub fn new() -> Self {
        Self { machine: MicUseStateMachine::new(START_AFTER_MS, STOP_AFTER_MS), candidate_pid: None, recorded: None, adopted: None, adopted_free: None, left: Vec::new(), running: false, over: Vec::new(), gone: Vec::new(), others: false }
    }

    pub fn state(&self) -> MicUseState {
        self.machine.state()
    }

    /// Root pid and label of the tree being recorded by auto mode.
    pub fn recorded(&self) -> Option<(u32, SourceApp)> {
        match self.machine.state() {
            MicUseState::Recording { .. } | MicUseState::Releasing { .. } => self.recorded,
            _ => None,
        }
    }

    /// The user chose "Record" for an unknown tree: follow it like a call labelled `other`, so the recording stops
    /// when that tree releases the microphone.
    pub fn adopt(&mut self, root_pid: u32) {
        self.takes_the_place(root_pid);
        self.adopted = Some(root_pid);
        self.adopted_free = None;
    }

    /// The person's Record started a recording for the tree: its call decides from now on when that ends, never one that was
    /// recorded before and stopped by hand. A tree that has let go of the microphone meanwhile ends it as any call's end does.
    pub fn started(&mut self, root_pid: u32) {
        if self.recorded().is_none_or(|(pid, _)| pid != root_pid) {
            self.leave();
            self.left.retain(|l| l.root_pid != root_pid);
            self.machine.record(SourceApp::Other);
            self.candidate_pid = Some(root_pid);
            self.recorded = Some((root_pid, SourceApp::Other));
            // It took its place as it was pressed ([`Self::adopt`]): that is said once, or its own question would go with it.
            (self.adopted, self.adopted_free) = (Some(root_pid), None);
        }
        self.running = true;
    }

    /// The person's Record for the tree waits (the call window asks for everybody's yes first): it is followed from now on as
    /// after its start, so nothing starts it a second time.
    pub fn waits(&mut self, root_pid: u32) {
        self.started(root_pid);
        self.running = false;
    }

    /// A recording runs that ends with its call and was begun by the call window, not by a start from here: the call that was
    /// stopped by hand or refused before is followed again, or nothing would end it.
    pub fn begun_again(&mut self) {
        if self.recorded().is_some() || self.adopted.is_some() {
            return;
        }
        if let Some(Left { root_pid, app, .. }) = self.left.pop() {
            self.machine.record(app);
            self.candidate_pid = Some(root_pid);
            self.recorded = Some((root_pid, app));
        }
    }

    /// Whether the call `root_pid` that was recorded goes on: it is still followed, or its recording was stopped and it holds
    /// the microphone yet. None: it has just let go of it, and the next looks tell whether it is over.
    pub fn goes_on(&self, root_pid: u32) -> Option<bool> {
        if self.recorded().is_some_and(|(pid, _)| pid == root_pid) {
            return (!matches!(self.machine.state(), MicUseState::Releasing { .. })).then_some(true);
        }
        match self.left.iter().find(|l| l.root_pid == root_pid) {
            Some(left) => left.free_since.is_none().then_some(true),
            None => Some(false),
        }
    }

    /// A log-out stopped the recording of this call, and a new one starts: the call is followed again, so its end stops that
    /// one too. No other call that was stopped by hand is.
    pub fn follow_again(&mut self, root_pid: u32) {
        if let Some(at) = self.left.iter().position(|l| l.root_pid == root_pid).filter(|_| self.recorded().is_none()) {
            let Left { app, .. } = self.left.remove(at);
            self.machine.record(app);
            self.candidate_pid = Some(root_pid);
            self.recorded = Some((root_pid, app));
        }
        // Its start is under way: a look meanwhile sees nothing recorded, and that is no stop by hand.
        if self.recorded().is_some_and(|(pid, _)| pid == root_pid) {
            self.running = false;
        }
    }

    /// Whether it is known which call a recording is of that begins now. Not when one was stopped by hand and another app holds
    /// the microphone too: a start may mean either, so only the person ends it, and never the end of the wrong one.
    pub fn knows_which(&self) -> bool {
        self.recorded().is_some() || self.adopted.is_some() || self.left.is_empty() || !self.others
    }

    /// The apps whose call is no longer the one the call window asks about, since this was asked last: stopped by hand and over
    /// now, or another one takes its place. The end of a call that is followed is [`Self::tick`]'s.
    pub fn over(&mut self) -> Vec<SourceApp> {
        std::mem::take(&mut self.over)
    }

    /// The tree's call is the one asked about from now on: not one stopped by hand, nor one that still waits.
    fn takes_the_place(&mut self, root_pid: u32) {
        let waiting = self.recorded().filter(|_| !self.running);
        let before: Vec<_> = self.left.iter().map(|l| (l.root_pid, l.app)).chain(waiting).collect();
        self.over.extend(before.into_iter().filter(|(pid, _)| *pid != root_pid).map(|(_, app)| app));
    }

    /// Calls that were stopped by hand are over ([`Self::gone`]). The call window knows a call by its app only, and one without
    /// a known app by nothing: while such a one is followed, or another one of the same app is, or was stopped and is still
    /// there, what was answered may be that one's. It is said after that.
    fn say_who_is_over(&mut self) {
        let followed = self.recorded().map(|(_, app)| app).or(self.adopted.map(|_| SourceApp::Other));
        let waits = |app: &SourceApp| followed.is_some_and(|there| there == *app || there == SourceApp::Other) || self.left.iter().any(|l| l.app == *app);
        let (later, now): (Vec<_>, Vec<_>) = std::mem::take(&mut self.gone).into_iter().partition(waits);
        self.gone = later;
        self.over.extend(now);
    }

    /// What records now, before a look decides anything: a recording that ended while its call goes on was stopped, so that
    /// call is left alone and the next one is free to start.
    pub fn sees(&mut self, records: Recording) {
        let call = matches!(records, Recording::Call { .. });
        // Not seen running yet: its start is still under way (a voice note it takes over records meanwhile), or was refused.
        if self.running && !call && self.recorded().is_some() {
            self.leave();
        }
        self.running = call && self.recorded().is_some();
    }

    /// Follows nothing any more; the tree followed until now, if any, is one stopped by hand.
    fn leave(&mut self) {
        let mut left = std::mem::take(&mut self.left);
        if let Some((root_pid, app)) = self.recorded() {
            let free_since = match self.machine.state() {
                MicUseState::Releasing { since_ms, .. } => Some(since_ms),
                _ => None,
            };
            left.retain(|l| l.root_pid != root_pid);
            left.push(Left { root_pid, app, free_since });
        }
        self.reset();
        self.left = left;
    }

    /// The call stopped by hand that goes on (the newest): what "Record now" records as a call is taken to be it.
    pub fn resumed(&self) -> Option<(u32, SourceApp)> {
        self.left.last().map(|l| (l.root_pid, l.app))
    }

    /// The tree the person chose to record from the prompt, while it holds the microphone.
    pub fn adopted(&self) -> Option<u32> {
        self.adopted
    }

    /// The tree whose question Record was pressed on, until its call is over (a moment longer than it holds the microphone).
    pub fn chosen(&self) -> Option<u32> {
        self.adopted.or_else(|| self.recorded().filter(|(_, app)| *app == SourceApp::Other).map(|(pid, _)| pid))
    }

    /// The person no longer wants the tree they chose recorded (Not now on a prompt that says it couldn't be): it is not
    /// tried again by itself. Only while nothing records.
    pub fn let_go(&mut self, root_pid: u32) {
        if self.adopted == Some(root_pid) {
            self.leave();
            self.left.retain(|l| l.root_pid != root_pid);
        }
    }

    pub fn reset(&mut self) {
        self.machine.reset();
        self.candidate_pid = None;
        self.recorded = None;
        self.adopted = None;
        self.adopted_free = None;
        self.left.clear();
        self.running = false;
    }

    /// The tree auto mode would record ([`pick_candidate`]), but for a call the person stopped.
    pub fn candidate(&self, trees: &[TreeAudio], verdicts: &[Verdict]) -> Option<(u32, SourceApp)> {
        if self.left.is_empty() {
            return pick_candidate(trees, verdicts);
        }
        let wanted: Vec<Verdict> = trees
            .iter()
            .zip(verdicts)
            .map(|(t, v)| if self.left.iter().any(|l| l.root_pid == t.root_pid) { Verdict::Ignore(IgnoreReason::AutoOff) } else { v.clone() })
            .collect();
        pick_candidate(trees, &wanted)
    }

    pub fn tick(&mut self, now_ms: u64, trees: &[TreeAudio], verdicts: &[Verdict]) -> Option<MicUseEvent> {
        if let Some(pid) = self.adopted {
            let free_ms = self.adopted_free.map_or(0, |since| now_ms.saturating_sub(since));
            self.adopted_free = if holds_mic(trees, pid) { None } else { self.adopted_free.or(Some(now_ms)) };
            // While another call is recorded, a moment without the microphone is still the same call.
            let waits = self.recorded().is_some_and(|(recorded, _)| recorded != pid) && free_ms < NEW_CALL_AFTER_MS;
            if self.adopted_free.is_some() && !waits {
                self.adopted = None;
                self.adopted_free = None;
            }
        }
        let gone = &mut self.gone;
        self.left.retain_mut(|l| {
            let free_ms = l.free_since.map_or(0, |since| now_ms.saturating_sub(since));
            l.free_since = if holds_mic(trees, l.root_pid) { None } else { l.free_since.or(Some(now_ms)) };
            if free_ms >= NEW_CALL_AFTER_MS && !gone.contains(&l.app) {
                gone.push(l.app);
            }
            free_ms < NEW_CALL_AFTER_MS
        });
        self.say_who_is_over();
        self.others = self.left.last().is_some_and(|l| trees.iter().any(|t| t.capture_active && t.root_pid != l.root_pid));
        match self.machine.state() {
            MicUseState::Idle | MicUseState::Candidate { .. } => {
                let pick = self.adopted.map(|pid| (pid, SourceApp::Other)).or_else(|| self.candidate(trees, verdicts));
                let pid = pick.map(|(pid, _)| pid);
                if self.candidate_pid.is_some() && pid.is_some() && self.candidate_pid != pid {
                    self.machine.reset(); // another tree: its start window begins now
                }
                self.candidate_pid = pid;
                let event = self.machine.update(now_ms, pick.map(|(_, app)| app));
                if let (Some(MicUseEvent::Start(app)), Some(pid)) = (event, pid) {
                    self.takes_the_place(pid);
                    self.recorded = Some((pid, app));
                }
                event
            }
            MicUseState::Recording { app } | MicUseState::Releasing { app, .. } => {
                let held = self.recorded.is_some_and(|(pid, _)| holds_mic(trees, pid));
                let event = self.machine.update(now_ms, held.then_some(app));
                if matches!(event, Some(MicUseEvent::Stop(_))) {
                    let over = self.recorded.take().map(|(pid, _)| pid);
                    self.candidate_pid = None;
                    self.running = false;
                    // Record pressed for another call while this one was recorded: that one is recorded next.
                    self.adopted = self.adopted.filter(|pid| Some(*pid) != over);
                }
                event
            }
        }
    }
}

/// What became of a call's question once it left the screen.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum After {
    /// It went by itself: nobody answered it.
    Missed,
    /// Not now, or a recording that has ended since.
    Answered,
}

/// The question of one call: kept until that call is over ([`NEW_CALL_AFTER_MS`]).
#[derive(Clone, Copy, Debug)]
struct Asked {
    at: u64,
    /// Not asked again during this call, however long it lasts, but once by name ([`AskTracker::asks_by_name`]).
    settled: bool,
    /// None while the question is on the screen, and after Never for ….
    after: Option<After>,
    /// Since when the tree has let go of the microphone.
    free_since: Option<u64>,
    /// "Record now" records while this call goes on.
    by_hand: bool,
    /// It named its call page, or the call was recorded: nothing more is asked by name.
    named: bool,
}

impl Asked {
    fn new(at: u64) -> Self {
        Self { at, settled: false, after: None, free_since: None, by_hand: false, named: false }
    }
}

/// A call that goes on with nothing recording it, after its question: the menu and the window still offer to record it.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct WayBack {
    pub root_pid: u32,
    /// Nobody answered its question.
    pub missed: bool,
}

/// When to offer the unknown-app chip: a tree whose verdict stayed `Ask` for the whole start window while nothing
/// records, at most once per tree per 10 minutes, never for a tree the user chose to ignore until it releases
/// the microphone. A call that is over ([`NEW_CALL_AFTER_MS`]) takes its question with it: the next one is asked about.
/// A question without a name doesn't count for the first call page beside a never-record site that has one: that page is
/// asked about once more.
#[derive(Clone, Debug, Default)]
pub struct AskTracker {
    since: HashMap<u32, u64>,
    shown: HashMap<u32, Asked>,
    suppressed: HashSet<u32>,
    /// The trees whose question would name their call page, and since when that is beside a never-record site.
    named: HashMap<u32, Option<u64>>,
}

impl AskTracker {
    /// "Ignore": no chip and no ask for this tree until it releases the microphone (for its call, once it was asked about).
    pub fn suppress(&mut self, root_pid: u32) {
        self.suppressed.insert(root_pid);
        self.since.remove(&root_pid);
        if let Some(asked) = self.shown.get_mut(&root_pid) {
            asked.settled = true;
        }
    }

    /// Undo on "… won't be asked about again": the tree may be asked about again.
    pub fn unsuppress(&mut self, root_pid: u32) {
        self.suppressed.remove(&root_pid);
        if let Some(asked) = self.shown.get_mut(&root_pid) {
            asked.settled = false;
        }
    }

    pub fn is_suppressed(&self, root_pid: u32) -> bool {
        self.suppressed.contains(&root_pid) || self.shown.get(&root_pid).is_some_and(|a| a.settled)
    }

    /// The tree's question went by itself: [`WayBack`] says that nobody answered it. False when its call is over already.
    pub fn missed(&mut self, root_pid: u32) -> bool {
        let Some(asked) = self.shown.get_mut(&root_pid) else { return false };
        asked.after.get_or_insert(After::Missed);
        true
    }

    /// Not now: the call isn't asked about again, but once by name ([`Self::asks_by_name`]), and can still be recorded
    /// ([`WayBack`]).
    pub fn declined(&mut self, root_pid: u32) {
        self.suppress(root_pid);
        if let Some(asked) = self.shown.get_mut(&root_pid) {
            asked.after = Some(After::Answered);
        }
    }

    /// The tree's call is being recorded: stopped by hand, it isn't asked about again, and can still be recorded.
    pub fn recorded(&mut self, now_ms: u64, root_pid: u32) {
        let asked = self.shown.entry(root_pid).or_insert(Asked::new(now_ms));
        asked.settled = true;
        asked.after = Some(After::Answered);
        asked.named = true;
    }

    /// "Record now" records while the tree's call goes on: once stopped, the call isn't asked about ([`Self::hand_let_go`]).
    fn recorded_by_hand(&mut self, now_ms: u64, root_pid: u32, asks: bool) {
        if asks {
            self.shown.entry(root_pid).or_insert(Asked::new(now_ms));
        }
        if let Some(asked) = self.shown.get_mut(&root_pid) {
            asked.by_hand = true;
            asked.named |= self.named.contains_key(&root_pid);
        }
    }

    /// Nothing records (any more): the calls that went on during a "Record now" are as after any recording stopped by hand.
    fn hand_let_go(&mut self) {
        for asked in self.shown.values_mut().filter(|a| a.by_hand) {
            // One nobody answered stays so; Never for … stays without a way back.
            if !asked.settled {
                asked.after.get_or_insert(After::Answered);
            }
            asked.settled = true;
            asked.by_hand = false;
        }
    }

    /// The tree shows a site that is never recorded while its question is on the screen, whether the question goes. Another
    /// page there later isn't asked about in this call, but once by name, and can still be recorded.
    fn never_after_all(&mut self, root_pid: u32) -> bool {
        let Some(asked) = self.shown.get_mut(&root_pid).filter(|a| a.after.is_none() && !a.settled) else { return false };
        asked.after = Some(After::Missed);
        asked.settled = true;
        true
    }

    /// The trees whose question would name their call page at `now_ms`, each with [`names_a_call`]'s answer.
    fn could_name(&mut self, now_ms: u64, trees: &[(u32, bool)]) {
        let before = std::mem::take(&mut self.named);
        self.named = trees.iter().map(|&(pid, beside)| (pid, beside.then(|| before.get(&pid).copied().flatten().unwrap_or(now_ms)))).collect();
    }

    /// Whether the tree is asked about once more, by name: its question had none and is over (Not now, or nobody answered),
    /// and a call page with one has been beside a never-record site for the start window. Never after Never for ….
    fn asks_by_name(&self, now_ms: u64, root_pid: u32) -> bool {
        self.named.get(&root_pid).copied().flatten().is_some_and(|since| now_ms.saturating_sub(since) >= START_AFTER_MS)
            && self.shown.get(&root_pid).is_some_and(|a| a.after.is_some() && !a.named)
    }

    /// Follows who holds the microphone, before anything is decided at `now_ms`: the trees whose call is over, their
    /// questions forgotten.
    pub fn follow(&mut self, now_ms: u64, trees: &[TreeAudio]) -> Vec<u32> {
        self.suppressed.retain(|pid| holds_mic(trees, *pid));
        let mut over = Vec::new();
        self.shown.retain(|pid, asked| {
            let free_ms = asked.free_since.map_or(0, |since| now_ms.saturating_sub(since));
            if holds_mic(trees, *pid) {
                asked.free_since = None;
            } else {
                asked.free_since.get_or_insert(now_ms);
            }
            if free_ms >= NEW_CALL_AFTER_MS {
                over.push(*pid);
            }
            free_ms < NEW_CALL_AFTER_MS
        });
        over
    }

    /// The call to offer still, if any: its question is over, it holds the microphone and nothing records. One nobody
    /// answered for comes first, then the newest. Never one that is not to be recorded (a never-record rule, Don't record).
    pub fn way_back(&self, trees: &[TreeAudio], verdicts: &[Verdict], recording: bool) -> Option<WayBack> {
        if recording {
            return None;
        }
        trees
            .iter()
            .zip(verdicts)
            .filter(|(t, v)| t.capture_active && matches!(v, Verdict::Ask | Verdict::Ignore(IgnoreReason::UnknownSite | IgnoreReason::UnknownApp)))
            .filter_map(|(t, _)| self.shown.get(&t.root_pid).and_then(|a| Some((a.after? == After::Missed, a.at, t.root_pid))))
            .max_by_key(|(missed, at, pid)| (*missed, *at, std::cmp::Reverse(*pid)))
            .map(|(missed, _, root_pid)| WayBack { root_pid, missed })
    }

    /// The tree to offer a chip for now, if any (lowest root pid first).
    pub fn tick(&mut self, now_ms: u64, trees: &[TreeAudio], verdicts: &[Verdict], recording: bool) -> Option<u32> {
        self.follow(now_ms, trees);
        let asking: Vec<u32> = trees
            .iter()
            .zip(verdicts)
            .filter(|(t, v)| **v == Verdict::Ask && !self.suppressed.contains(&t.root_pid))
            .map(|(t, _)| t.root_pid)
            .collect();
        self.since.retain(|pid, _| asking.contains(pid));
        for pid in &asking {
            self.since.entry(*pid).or_insert(now_ms);
        }
        if recording {
            return None;
        }
        let mut ready: Vec<u32> = asking
            .into_iter()
            .filter(|pid| self.since.get(pid).is_some_and(|s| now_ms.saturating_sub(*s) >= START_AFTER_MS))
            .filter(|pid| self.shown.get(pid).is_none_or(|a| !a.settled && now_ms.saturating_sub(a.at) >= ASK_AGAIN_AFTER_MS))
            .chain(self.named.keys().copied().filter(|pid| self.asks_by_name(now_ms, *pid)))
            .collect();
        ready.sort_unstable();
        let pid = ready.first().copied()?;
        self.suppressed.remove(&pid);
        self.shown.insert(pid, Asked { named: self.named.contains_key(&pid), ..Asked::new(now_ms) });
        Some(pid)
    }
}

/// What the person's settings and account say of calls, for one look of the loop.
#[derive(Clone, Copy, Debug)]
pub struct Wishes<'a> {
    pub rules: &'a [SiteRule],
    /// The call apps' own switches (`autoRecordApps`).
    pub apps: &'a HashMap<String, bool>,
    pub policy: &'a crate::call_rules::Policy,
    /// Calls are recorded by themselves here (never on a viewer's computer).
    pub auto_mode: bool,
    /// "Ask about unknown apps".
    pub ask_unknown: bool,
    pub signed_in: bool,
}

impl<'a> Wishes<'a> {
    /// From this computer's settings and the account's call rules; `can_record` is false for a viewer.
    pub fn of(settings: &'a crate::settings::Settings, policy: &'a crate::call_rules::Policy, can_record: bool, signed_in: bool) -> Self {
        Self {
            rules: &settings.site_rules,
            apps: &settings.auto_record_apps,
            policy,
            auto_mode: policy.auto_mode(settings) && can_record,
            ask_unknown: settings.ask_unknown_apps && can_record,
            signed_in,
        }
    }

    /// A verdict as the call apps' switches and the call rules leave it.
    fn allowed(&self, verdict: Verdict) -> Verdict {
        apply_call_rules(apply_app_switches(verdict, self.apps), self.policy)
    }

    /// Whether calls in this app (its wire value) aren't recorded by themselves: its switch is off, or a call rule says so.
    pub fn off(&self, app: &str) -> bool {
        SourceApp::from_wire(app).filter(|a| a.desktop_knows()).is_some_and(|a| self.allowed(Verdict::Record(a)) != Verdict::Record(a))
    }
}

/// What one look decides.
#[derive(Clone, Debug)]
pub struct Look {
    /// One for each tree, in their order.
    pub verdicts: Vec<Verdict>,
    pub event: Option<MicUseEvent>,
    /// The tree auto mode would record now, never a call the person stopped.
    pub candidate: Option<(u32, SourceApp)>,
    /// The tree auto mode records, and its label; while a call is recorded by hand, the one stopped before that goes on.
    pub recorded: Option<(u32, SourceApp)>,
    /// The tree to ask about now.
    pub ask: Option<u32>,
    /// The trees whose question goes if it is still on the screen: their call is over, or their page is never recorded.
    pub over: Vec<u32>,
    pub way_back: Option<WayBack>,
}

/// One look at `trees` at `now_ms` (pure but for the two trackers): what is recorded, asked about and still offered.
pub fn look(call: &mut CallTracker, ask: &mut AskTracker, now_ms: u64, trees: &[TreeAudio], wishes: &Wishes, records: Recording) -> Look {
    let recording = records != Recording::Nothing;
    call.sees(records);
    let mut over = ask.follow(now_ms, trees);
    if !recording {
        ask.hand_let_go();
    }
    // A call app that isn't recorded by itself is not asked about either, also beside a never-record site.
    let off = |app: &str| wishes.off(app);
    let mut verdicts: Vec<Verdict> = trees
        .iter()
        .map(|t| wishes.allowed(decide_but(t, wishes.rules, asks_about(t, wishes.ask_unknown, wishes.signed_in), wishes.auto_mode, &off)))
        .collect();
    over.extend(trees.iter().zip(&verdicts).filter(|(t, v)| **v == Verdict::Ignore(IgnoreReason::NeverRecord) && ask.never_after_all(t.root_pid)).map(|(t, _)| t.root_pid));
    // Record was pressed for a call that waits or was refused: its question was answered, whatever page comes in front.
    let pressed = [call.recorded().map(|(pid, _)| pid), call.adopted()];
    let named: Vec<(u32, bool)> = trees
        .iter()
        .zip(&verdicts)
        .filter(|(_, v)| **v == Verdict::Ask)
        .filter_map(|(t, _)| names_a_call(t, wishes.rules, &off).map(|beside| (t.root_pid, beside && !pressed.contains(&Some(t.root_pid)))))
        .collect();
    ask.could_name(now_ms, &named);
    // "Ignore" on the chip: the tree counts as unknown until it releases the microphone.
    for (t, v) in trees.iter().zip(verdicts.iter_mut()) {
        if *v == Verdict::Ask && ask.is_suppressed(t.root_pid) {
            *v = Verdict::Ignore(if is_browser_tree(t) { IgnoreReason::UnknownSite } else { IgnoreReason::UnknownApp });
        }
    }
    let event = if wishes.auto_mode {
        call.tick(now_ms, trees, &verdicts)
    } else {
        call.reset();
        None
    };
    // A call that is recorded, by itself or as the person chose, also under another tab's title since: not asked about
    // once it is stopped by hand.
    if recording {
        for pid in [call.recorded().map(|(pid, _)| pid), call.adopted()].into_iter().flatten().filter(|pid| holds_mic(trees, *pid)) {
            ask.recorded(now_ms, pid);
        }
    }
    // Started by hand, it follows no call: it is for every one that goes on meanwhile.
    let by_hand = matches!(records, Recording::Note | Recording::Call { by_itself: false });
    if by_hand {
        for (t, v) in trees.iter().zip(&verdicts) {
            ask.recorded_by_hand(now_ms, t.root_pid, *v == Verdict::Ask);
        }
    }
    let resumed = if records == (Recording::Call { by_itself: false }) { call.resumed() } else { None };
    let recorded = call.recorded().or(resumed);
    let chip = ask.tick(now_ms, trees, &verdicts, recording);
    let way_back = ask.way_back(trees, &verdicts, recording);
    let candidate = call.candidate(trees, &verdicts);
    Look { verdicts, event, candidate, recorded, ask: chip, over, way_back }
}
