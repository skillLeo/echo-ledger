//! The two-way audio decision (pure). A call is an application process tree that holds the microphone AND plays
//! audio; dictation holds only the microphone. Browsers are judged by the site they show, never by name.

use std::collections::{HashMap, HashSet};

use serde::Serialize;

use super::classify::{SourceApp, classify_any, is_browser};
use super::sites::{SiteRule, SiteVerdict, app_by_name, match_site, never_by_name, site_of};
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
    if is_browser_tree(t) {
        return match match_site(&t.titles, &t.urls, user_rules) {
            SiteVerdict::App { app, rule_id } => (SourceApp::from_wire(&app).filter(|a| a.desktop_knows()), Some(site_of(&rule_id, user_rules)), false),
            SiteVerdict::Never { rule_id } => (None, Some(site_of(&rule_id, user_rules)), true),
            SiteVerdict::Unknown => (None, None, false),
        };
    }
    if never_by_name(&t.name, user_rules) {
        return (None, None, true);
    }
    (native_app(t).or_else(|| app_by_name(&t.name, user_rules)), None, false)
}

/// The decision for one tree. Native call apps and recognised sites record only with two-way audio; unknown
/// trees are ignored, or offered as a chip when `ask_unknown` is on and the tree plays audio.
pub fn decide(t: &TreeAudio, user_rules: &[SiteRule], ask_unknown: bool, auto_mode: bool) -> Verdict {
    if !auto_mode {
        return Verdict::Ignore(IgnoreReason::AutoOff);
    }
    let two_way = t.capture_active && t.render_active;
    let (app, _, never) = identify(t, user_rules);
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
    /// Calls stopped by hand that went on while the person had another one recorded, and since when each has let go of the
    /// microphone: not started again by themselves until they are over ([`STOP_AFTER_MS`]).
    left: HashMap<u32, Option<u64>>,
    /// What records now is, or was until its call ended, the recording of a tree followed here.
    follows: bool,
}

impl Default for CallTracker {
    fn default() -> Self {
        Self::new()
    }
}

impl CallTracker {
    pub fn new() -> Self {
        Self { machine: MicUseStateMachine::new(START_AFTER_MS, STOP_AFTER_MS), candidate_pid: None, recorded: None, adopted: None, left: HashMap::new(), follows: false }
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
        self.adopted = Some(root_pid);
    }

    /// The person's Record started a recording for the tree: its call decides from now on when that ends, never one that was
    /// recorded before and stopped by hand. A tree that has let go of the microphone meanwhile ends it as any call's end does.
    pub fn started(&mut self, root_pid: u32) {
        let before = self.recorded().map(|(pid, _)| pid);
        if before == Some(root_pid) {
            return;
        }
        self.left.extend(before.map(|pid| (pid, None)));
        self.left.remove(&root_pid);
        self.machine.record(SourceApp::Other);
        self.candidate_pid = Some(root_pid);
        self.recorded = Some((root_pid, SourceApp::Other));
    }

    /// The tree the person chose to record from the prompt, while it holds the microphone.
    pub fn adopted(&self) -> Option<u32> {
        self.adopted
    }

    /// The person no longer wants the tree they chose recorded (Not now on a prompt that says it couldn't be): it is not
    /// tried again by itself. Only while nothing records.
    pub fn let_go(&mut self, root_pid: u32) {
        if self.adopted == Some(root_pid) {
            let mut left = std::mem::take(&mut self.left);
            left.extend(self.recorded().filter(|(pid, _)| *pid != root_pid).map(|(pid, _)| (pid, None)));
            self.reset();
            self.left = left;
        }
    }

    pub fn reset(&mut self) {
        self.machine.reset();
        self.candidate_pid = None;
        self.recorded = None;
        self.adopted = None;
        self.left.clear();
    }

    /// The tree auto mode would record ([`pick_candidate`]), but for a call the person stopped.
    pub fn candidate(&self, trees: &[TreeAudio], verdicts: &[Verdict]) -> Option<(u32, SourceApp)> {
        if self.left.is_empty() {
            return pick_candidate(trees, verdicts);
        }
        let wanted: Vec<Verdict> = trees
            .iter()
            .zip(verdicts)
            .map(|(t, v)| if self.left.contains_key(&t.root_pid) { Verdict::Ignore(IgnoreReason::AutoOff) } else { v.clone() })
            .collect();
        pick_candidate(trees, &wanted)
    }

    /// Whether what records now follows no tree (pure but for what it remembers): "Record now", which the person stops.
    fn by_hand(&mut self, recording: bool, followed: bool) -> bool {
        self.follows = recording && (self.follows || followed);
        recording && !self.follows
    }

    pub fn tick(&mut self, now_ms: u64, trees: &[TreeAudio], verdicts: &[Verdict]) -> Option<MicUseEvent> {
        if self.adopted.is_some_and(|pid| !holds_mic(trees, pid)) {
            self.adopted = None;
        }
        self.left.retain(|pid, free_since| {
            *free_since = if holds_mic(trees, *pid) { None } else { free_since.or(Some(now_ms)) };
            free_since.is_none_or(|since| now_ms.saturating_sub(since) < STOP_AFTER_MS)
        });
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
                    self.recorded = Some((pid, app));
                }
                event
            }
            MicUseState::Recording { app } | MicUseState::Releasing { app, .. } => {
                let held = self.recorded.is_some_and(|(pid, _)| holds_mic(trees, pid));
                let event = self.machine.update(now_ms, held.then_some(app));
                if matches!(event, Some(MicUseEvent::Stop(_))) {
                    self.recorded = None;
                    self.candidate_pid = None;
                    self.adopted = None;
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
    /// Not asked again during this call, however long it lasts.
    settled: bool,
    /// None while the question is on the screen, and after Never for ….
    after: Option<After>,
    /// Since when the tree has let go of the microphone.
    free_since: Option<u64>,
    /// "Record now" records while this call goes on.
    by_hand: bool,
}

impl Asked {
    fn new(at: u64) -> Self {
        Self { at, settled: false, after: None, free_since: None, by_hand: false }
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
#[derive(Clone, Debug, Default)]
pub struct AskTracker {
    since: HashMap<u32, u64>,
    shown: HashMap<u32, Asked>,
    suppressed: HashSet<u32>,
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

    /// Not now: the call isn't asked about again, and can still be recorded ([`WayBack`]).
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
    }

    /// "Record now" records while the tree's call goes on: once stopped, the call isn't asked about ([`Self::hand_let_go`]).
    fn recorded_by_hand(&mut self, now_ms: u64, root_pid: u32, asks: bool) {
        if asks {
            self.shown.entry(root_pid).or_insert(Asked::new(now_ms));
        }
        if let Some(asked) = self.shown.get_mut(&root_pid) {
            asked.by_hand = true;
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
    /// page there later isn't asked about in this call, and can still be recorded.
    fn never_after_all(&mut self, root_pid: u32) -> bool {
        let Some(asked) = self.shown.get_mut(&root_pid).filter(|a| a.after.is_none() && !a.settled) else { return false };
        asked.after = Some(After::Missed);
        asked.settled = true;
        true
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
            .collect();
        ready.sort_unstable();
        let pid = ready.first().copied()?;
        self.shown.insert(pid, Asked::new(now_ms));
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
}

/// What one look decides.
#[derive(Clone, Debug)]
pub struct Look {
    /// One for each tree, in their order.
    pub verdicts: Vec<Verdict>,
    pub event: Option<MicUseEvent>,
    /// The tree auto mode would record now, never a call the person stopped.
    pub candidate: Option<(u32, SourceApp)>,
    /// The tree auto mode records, and its label.
    pub recorded: Option<(u32, SourceApp)>,
    /// The tree to ask about now.
    pub ask: Option<u32>,
    /// The trees whose question goes if it is still on the screen: their call is over, or their page is never recorded.
    pub over: Vec<u32>,
    pub way_back: Option<WayBack>,
}

/// One look at `trees` at `now_ms` (pure but for the two trackers): what is recorded, asked about and still offered.
/// `recording` is whether anything records now.
pub fn look(call: &mut CallTracker, ask: &mut AskTracker, now_ms: u64, trees: &[TreeAudio], wishes: &Wishes, recording: bool) -> Look {
    let mut over = ask.follow(now_ms, trees);
    if !recording {
        ask.hand_let_go();
    }
    let mut verdicts: Vec<Verdict> = trees
        .iter()
        .map(|t| decide(t, wishes.rules, asks_about(t, wishes.ask_unknown, wishes.signed_in), wishes.auto_mode))
        .map(|v| apply_call_rules(apply_app_switches(v, wishes.apps), wishes.policy))
        .collect();
    over.extend(trees.iter().zip(&verdicts).filter(|(t, v)| **v == Verdict::Ignore(IgnoreReason::NeverRecord) && ask.never_after_all(t.root_pid)).map(|(t, _)| t.root_pid));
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
    let recorded = call.recorded();
    // A call that is recorded, by itself or as the person chose, also under another tab's title since: not asked about
    // once it is stopped by hand. "Record now" follows none: it is for every call that goes on meanwhile.
    let followed = recorded.map(|(pid, _)| pid).or(call.adopted());
    if call.by_hand(recording, followed.is_some()) {
        for (t, v) in trees.iter().zip(&verdicts) {
            ask.recorded_by_hand(now_ms, t.root_pid, *v == Verdict::Ask);
        }
    } else if recording && let Some(pid) = followed.filter(|pid| holds_mic(trees, *pid)) {
        ask.recorded(now_ms, pid);
    }
    let chip = ask.tick(now_ms, trees, &verdicts, recording);
    let way_back = ask.way_back(trees, &verdicts, recording);
    let candidate = call.candidate(trees, &verdicts);
    Look { verdicts, event, candidate, recorded, ask: chip, over, way_back }
}
