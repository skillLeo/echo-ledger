//! Screen-share privacy (v1.8.1, per window since v2.0): one service owns the capture flag of every EchoLedger window.
//! Each window is registered with its kind before it is built ([`prepare`] sets the flag on the builder, so it holds
//! before the first show) and gets the flag again whenever a choice changes ([`apply_all`]). With `ca_privacy_v2`
//! (CA-A4, [`share`]) four windows have their own Private switch: the main window, the recording controls (the pill),
//! the captions and the Live Assist card. During a call, a recording or Live Assist all four are private unless the
//! person makes one visible; outside one the main window is visible. A choice lasts until that window closes (a Visible
//! one also until a call starts or ends), in memory only. Without the flag, as before: the main window by its timed
//! hide, the pill shown, the card and the captions private unless shown on their own badge until they close. Live
//! Translate (and any later floating window) follows "Hide from screen shares" (`hideFromSharing`), which Settings'
//! 10-minute demo lifts for it. The after-call card and the dictation box are always shown, and so are the windows the
//! system makes for EchoLedger (the menu bar's and the tray's menus, tooltips).
//! [`KNOWN`] and [`protected`] are the table (docs/capture-matrix.md); nothing outside this module sets a capture flag
//! (a test reads the sources for it).
//!
//! Scope (permanent): EchoLedger leaves its own windows out of screen shares and nothing else. It never renames its
//! process, never leaves window lists, the Dock or task switchers, and does nothing about proctoring apps, lockdown
//! browsers or monitoring software, which can always see it. Only public system APIs.
//!
//! - Windows ([`win`]): `WDA_EXCLUDEFROMCAPTURE` from build 19041, read back for every window and every 5 s while a
//!   protected window is visible; older builds get a black box (or the window as it is); Remote Desktop is told.
//! - Share Check ([`check`]): a protected magenta test window and an unprotected green control, the screen captured
//!   the way meeting apps capture it, the colours counted ([`pixels`]).
//! - Mac safety net ([`bars`], [`watch`]): a whole-screen share in a meeting app not confirmed hidden on this Mac
//!   takes the floating windows, the card and the captions (and the main window while the person hides it from
//!   screen shares) off the screen until it is over.

pub mod apps;
pub mod bars;
pub mod capture;
pub mod check;
pub mod diag;
pub mod pixels;
pub mod share;
pub mod status;
pub mod watch;
pub mod win;

use std::collections::{BTreeMap, BTreeSet};
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::{Mutex, MutexGuard};
use std::time::{Duration, Instant, SystemTime};

use serde::Serialize;
use tauri::{AppHandle, Emitter, Manager, Runtime, WebviewWindow, WebviewWindowBuilder};

use crate::settings::{Settings, ShareHiding};

/// What a window is to the privacy service.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Kind {
    /// The main window: hidden during a call, a recording or Live Assist, shown outside one, unless the person chose
    /// otherwise on its toggle (or hid it for a time before 2.1, [`share::MainHide`]).
    Main,
    /// Live Translate and any later floating window: hidden unless `hideFromSharing` is off or the demo runs.
    Floating,
    /// The recording controls (the pill): hidden unless the person shows them, on their toggle.
    Pill,
    /// The after-call card: always shown in screen shares and screenshots.
    Controls,
    /// The dictation box (the person's own words as they type them): always shown.
    Dictation,
    /// The Live Assist answer card: hidden from shares unless the person shows it, on its toggle.
    Card,
    /// The live captions: hidden from shares unless the person shows them, on their toggle.
    Captions,
    /// The call window and its small bar: hidden from shares unless the person shows them, on the window's own toggle.
    Call,
    /// The page after a call (Check and Send): what is on it is for the person alone, so no switch ever shows it, not that of the call window
    /// either.
    Page,
    /// The Share Check's test window and the guided test card: always protected, like a floating window would be.
    Test,
    /// The Share Check's control window: never protected, so the capture must show it.
    Control,
}

/// The Assist card (Live Assist, Phase L): it is built through [`prepare`] like every other window.
pub const ASSIST: &str = "assist";
pub const CHECK_TEST: &str = "share-check-test";
pub const CHECK_CONTROL: &str = "share-check-control";
pub const GUIDED_CARD: &str = "share-check-card";

/// Every window EchoLedger builds today, with its kind. A window added later registers itself in [`prepare`] (an
/// unknown label is refused there in debug builds, so it cannot be forgotten).
pub const KNOWN: [(&str, Kind); 14] = [
    (crate::lifecycle::MAIN, Kind::Main),
    (crate::overlay::OVERLAY, Kind::Captions),
    (crate::overlay::DICTATION, Kind::Dictation),
    (crate::overlay::PILL, Kind::Pill),
    (crate::overlay::REVIEW, Kind::Controls),
    (crate::translate::WINDOW, Kind::Floating),
    (ASSIST, Kind::Card),
    (CHECK_TEST, Kind::Test),
    (CHECK_CONTROL, Kind::Control),
    (GUIDED_CARD, Kind::Test),
    // The "Record?" prompt's own window (CA-A6): hidden from shares, as every floating window.
    (crate::overlay::MIC_PROMPT, Kind::Floating),
    // The call window and its small bar: the call's words and what is for the person alone, left out of shares as the
    // Live Assist card is.
    (crate::overlay::call::CALL, Kind::Call),
    (crate::overlay::call::BAR, Kind::Call),
    (crate::madad::page_window::PAGE, Kind::Page),
];

/// The kind a window is built with: its entry in [`KNOWN`], a recording's own window the main window's, else a floating
/// window.
pub fn kind_for(label: &str) -> Kind {
    if crate::recording_window::is_label(label) {
        return Kind::Main;
    }
    KNOWN.iter().find(|(l, _)| *l == label).map_or(Kind::Floating, |(_, k)| *k)
}

/// Every choice that decides whether a window is left out of screen shares, at one moment.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Choice {
    /// `hideFromSharing`: Live Translate and any later floating window.
    pub hiding: ShareHiding,
    /// Settings' 10-minute demo: those windows only.
    pub demo: bool,
    /// A call, a recording or Live Assist is on ([`in_call_now`]): the four windows' default is hidden.
    pub in_call: bool,
    /// The account's "During calls, keep EchoLedger windows private" as the call started (always with the flag off).
    pub private: bool,
    /// The main window is hidden from screen shares: its toggle (or its default during a call), or a timed hide from
    /// before 2.1 whose time has not come.
    pub main_hidden: bool,
    /// The recording controls are in screen shares (their toggle; hidden by default).
    pub show_pill: bool,
    /// The Live Assist card is in screen shares (its toggle; hidden by default).
    pub show_card: bool,
    /// The captions are in screen shares (their toggle; hidden by default).
    pub show_captions: bool,
    /// The call window is in screen shares (its toggle; hidden by default). None while there is no such window
    /// ([`crate::overlay::call::switched_on`]): nothing of it is kept out then, and one that still goes away stays hidden.
    pub call: Option<bool>,
    /// The page after a call is open: nothing shows it in screen shares ([`Kind::Page`]).
    pub page: bool,
}

impl Choice {
    /// The choices now. `own`: the four windows' own choices now, in [`share::Pinned::ALL`]'s order
    /// ([`Privacy::own_choices`]). `v2`: the `ca_privacy_v2` flag (CA-A4): every window private in calls, the pill and the
    /// main window with their own toggle. Off, as before: the pill always shown, the main window only by a timed hide,
    /// the card and the captions hidden unless shown on their own toggle.
    ///
    /// `private`: the account's "During calls, keep EchoLedger windows private" as the call on now started
    /// ([`Privacy::call_private`]). With `ca_privacy_v2` it decides the four windows' default during calls; without it
    /// the card and the captions are hidden unless shown on their own toggle, as before.
    pub fn of(settings: &Settings, demo: bool, now_ms: i64, in_call: bool, private: bool, own: [Option<bool>; 4], v2: bool) -> Self {
        let [main, pill, captions, card] = own;
        let timed = share::main_hidden(settings.main_share_hide.as_ref(), now_ms);
        // Without the flag the account's switch keeps its old meaning (Live Translate's), so the defaults are private.
        let private = private || !v2;
        let (main_hidden, show_pill) = if v2 {
            (timed || !share::Pinned::Main.shown(main, in_call, private), share::Pinned::Pill.shown(pill, in_call, private))
        } else {
            (timed, true)
        };
        // During a call with the flag, Live Translate follows the switch as the call started too (a sync changes nothing).
        let hiding = match (v2 && in_call, private, settings.hide_from_sharing) {
            (true, false, _) => ShareHiding::Off,
            (true, true, ShareHiding::Off) => ShareHiding::All,
            (_, _, hiding) => hiding,
        };
        Self {
            hiding,
            demo,
            in_call,
            private,
            main_hidden,
            show_pill,
            show_card: share::Pinned::Card.shown(card, in_call, private),
            show_captions: share::Pinned::Captions.shown(captions, in_call, private),
            call: None,
            page: false,
        }
    }

    /// The same with the call window: whether there is one, and the person's own choice on it ([`Privacy::own_choice`]).
    pub fn with_call(mut self, there: bool, own: Option<bool>) -> Self {
        self.call = there.then(|| share::Pinned::Call.shown(own, self.in_call, self.private));
        self
    }

    /// Whether one of the windows with a toggle is in screen shares now.
    pub fn shown(&self, which: share::Pinned) -> bool {
        match which {
            share::Pinned::Main => !self.main_hidden,
            share::Pinned::Pill => self.show_pill,
            share::Pinned::Card => self.show_card,
            share::Pinned::Captions => self.show_captions,
            share::Pinned::Call => self.call == Some(true),
        }
    }

    /// The safety net has something to keep out of a whole-screen share: a window other than the main one that steps
    /// away for one is hidden.
    pub fn any_floating_hidden(&self) -> bool {
        self.page || self.call == Some(false) || [Kind::Floating, Kind::Pill, Kind::Card, Kind::Captions].into_iter().any(|k| protected(k, self))
    }
}

/// A call, a recording or Live Assist is on now: what the four windows' default follows. A call page beside a never-record
/// site is a call here too (`DetectState::meeting_for_share`), so nothing changes as that site opens or closes beside it.
pub fn in_call_now<R: Runtime>(app: &AppHandle<R>) -> bool {
    app.try_state::<crate::AppState>().is_some_and(|s| s.capture.is_recording() || s.detect.meeting_for_share().is_some() || s.assist.session_id().is_some())
}

/// Now, by the wall clock (Unix milliseconds).
pub fn now_ms() -> i64 {
    chrono::Utc::now().timestamp_millis()
}

/// The choices now.
pub fn choice_now<R: Runtime>(app: &AppHandle<R>) -> Choice {
    let privacy = app.try_state::<Privacy>();
    let demo = privacy.as_ref().is_some_and(|p| p.demo_active(Instant::now()));
    let in_call = in_call_now(app);
    let own = privacy.as_ref().map_or([None; 4], |p| p.own_choices());
    let call = privacy.as_ref().and_then(|p| p.own_choice(share::Pinned::Call));
    let now = now_ms();
    let v2 = privacy_v2(app);
    let private = |s: &Settings| privacy.as_ref().map_or(s.hide_from_sharing != ShareHiding::Off, |p| p.call_private(s.hide_from_sharing != ShareHiding::Off, in_call));
    let choice = app
        .try_state::<crate::AppState>()
        .map_or_else(|| Choice::of(&Settings::default(), demo, now, in_call, true, own, v2), |s| s.settings_with(|s| Choice::of(s, demo, now, in_call, private(s), own, v2)))
        .with_call(crate::overlay::call::switched_on(), call);
    Choice { page: app.get_webview_window(crate::madad::page_window::PAGE).is_some(), ..choice }
}

/// No notification now (CA-A5, pure in its inputs): with `ca_privacy_v2`, while the Mac safety net holds EchoLedger off
/// the screen for a whole-screen share (a Mac's notifications show in screen shares), and on Windows while a
/// whole-screen share is seen (Windows draws them itself, outside any window's flag: PARITY 34).
pub fn notifications_held<R: Runtime>(app: &AppHandle<R>) -> bool {
    let share = app.try_state::<Privacy>().is_some_and(|p| p.hidden_for(HideReason::Share) || (cfg!(windows) && p.whole_screen_seen()));
    holds_notifications(privacy_v2(app), share)
}

/// See [`notifications_held`] (pure).
pub fn holds_notifications(v2: bool, share_away: bool) -> bool {
    v2 && share_away
}

/// The `ca_privacy_v2` flag (CA-A4, CA-A5) as the server last said it.
pub fn privacy_v2<R: Runtime>(app: &AppHandle<R>) -> bool {
    app.try_state::<crate::AppState>().is_some_and(|s| crate::ui_flags::cached(&s).is_on("ca_privacy_v2"))
}

/// The Windows-before-2004 choice a window of `kind` gets (pure): the card and the captions are a black box at least,
/// whatever "On this Windows version" says; the others follow it.
pub fn old_windows_for(kind: Option<Kind>, old: crate::settings::OldWindowsSharing) -> crate::settings::OldWindowsSharing {
    match kind {
        Some(Kind::Card | Kind::Captions | Kind::Call | Kind::Page) => crate::settings::OldWindowsSharing::BlackBox,
        _ => old,
    }
}

/// Windows built off the screen and brought on by the privacy service only once their flag held (pure).
pub fn reveals_itself(kind: Kind) -> bool {
    matches!(kind, Kind::Card | Kind::Captions | Kind::Call | Kind::Page)
}

/// What becomes of the card or the captions once their flag was set (on the main thread, just before showing).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Reveal {
    /// On the screen.
    Show,
    /// A reason to keep it off came meanwhile (Hide EchoLedger windows, a whole-screen share): it stays put away, and
    /// the next reconcile brings it back through the same gate.
    StayAway,
    /// Its flag did not hold: it stays off, the person is told, and the next lifecycle point tries again.
    HeldBack,
}

/// The line the tray and Settings › Screen-share privacy show while a window stays off because its flag did not hold.
/// The captions' and the Live Assist card's (the windows that can be held back) in the window's language (D-252,
/// `words`); any other window's in English.
pub fn held_back_line(label: &str) -> String {
    if label == crate::overlay::OVERLAY {
        crate::words::tr("The captions couldn't be hidden from screen shares, so they stay off.")
    } else if label == ASSIST {
        crate::words::tr(&crate::words::named("The Call Assistant card couldn't be hidden from screen shares, so it stays off."))
    } else {
        format!("The {} couldn't be hidden from screen shares, so it stays off.", window_name(label))
    }
}

/// What the gate does to the window (pure): `Some(true)` takes it off the screen, `Some(false)` brings it on, none leaves
/// it. `may_show`: this pass may bring a window on (built, reconcile, a retry); a check of the windows on screen
/// (`apply_all`) only ever takes one off.
pub fn gate_step(reveal: Reveal, visible: bool, may_show: bool) -> Option<bool> {
    match reveal {
        Reveal::Show => (!visible && may_show).then_some(false),
        Reveal::StayAway | Reveal::HeldBack => visible.then_some(true),
    }
}

/// Whether the card or the captions may come on the screen once their flag was set (pure): a window shown in screen
/// shares on purpose at once; a hidden one only when its flag read back as set.
pub fn may_reveal(protect: bool, held: bool) -> bool {
    !protect || held
}

/// How long the tray's demo lasts.
pub const DEMO: Duration = Duration::from_secs(10 * 60);
/// How often the demo's timer looks at the clocks: after a sleep it ends within this.
pub const DEMO_TICK: Duration = Duration::from_secs(5);

/// The tray's demo, until when on both clocks: `Instant` (and tokio's timers with it) stops while a Mac sleeps, so the
/// wall clock ends a demo the lid was closed on.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Demo {
    pub until: Instant,
    pub wall: SystemTime,
}

impl Demo {
    pub fn starting(now: Instant, wall: SystemTime, how_long: Duration) -> Self {
        Self { until: now + how_long, wall: wall + how_long }
    }

    pub fn active(&self, now: Instant, wall: SystemTime) -> bool {
        now < self.until && wall < self.wall
    }

    /// What is left, by the clock that says less.
    pub fn left(&self, now: Instant, wall: SystemTime) -> Option<Duration> {
        let by_uptime = self.until.checked_duration_since(now)?;
        let by_wall = self.wall.duration_since(wall).ok()?;
        Some(by_uptime.min(by_wall)).filter(|d| !d.is_zero())
    }
}

/// What the demo's timer does at a tick (pure).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum DemoTick {
    /// Still on: look again later.
    Running,
    /// Over by either clock: the setting holds again.
    Over,
    /// A later demo or an early end owns the demo now: this timer stops.
    Other,
}

pub fn demo_tick(current: Option<Demo>, mine: Demo, now: Instant, wall: SystemTime) -> DemoTick {
    match current {
        Some(d) if d == mine && d.active(now, wall) => DemoTick::Running,
        Some(d) if d == mine => DemoTick::Over,
        _ => DemoTick::Other,
    }
}

/// A window as people know it (pure; docs/DESIGN_SYSTEM.md "Screen-share privacy names"), for the lines the privacy log
/// keeps and "Copy diagnostics" hands out: never a window's internal label.
pub fn window_name(label: &str) -> &'static str {
    match label {
        crate::lifecycle::MAIN => "main window",
        crate::overlay::OVERLAY => "captions",
        crate::overlay::DICTATION => "dictation box",
        crate::overlay::PILL => "recording controls",
        crate::overlay::REVIEW => "after-call card",
        crate::translate::WINDOW => "Live Translate",
        ASSIST => "Live Assist card",
        CHECK_TEST => "test window of the check",
        CHECK_CONTROL => "green square of the check",
        GUIDED_CARD => "test card",
        crate::overlay::MIC_PROMPT => "microphone prompt",
        crate::overlay::call::CALL => "call window",
        crate::overlay::call::BAR => "call window's small bar",
        crate::madad::page_window::PAGE => "page after a call",
        _ if crate::recording_window::is_label(label) => "recording window",
        _ => "floating window",
    }
}

/// Whether a window of `kind` is left out of screen shares and screenshots (pure): the capture policy. The four windows
/// with their own toggle by it: hidden during a call, a recording or Live Assist unless the person shows one, the main
/// window shown outside one (no other choice, the demo included, ever shows them); Live Translate by `hideFromSharing`
/// and the demo (its history, `git log -S create_translate_window`, shows the window was built unprotected with no
/// reason given, not as a choice, so it follows the setting). The after-call card and the dictation box never: they come
/// after the call or carry the person's own words, which they type into an app that is in the share anyway.
pub fn protected(kind: Kind, choice: &Choice) -> bool {
    match kind {
        Kind::Test | Kind::Page => true,
        Kind::Control | Kind::Controls | Kind::Dictation => false,
        Kind::Main => choice.main_hidden,
        Kind::Pill => !choice.show_pill,
        Kind::Card => !choice.show_card,
        Kind::Captions => !choice.show_captions,
        Kind::Call => choice.call != Some(true),
        Kind::Floating => !choice.demo && choice.hiding != ShareHiding::Off,
    }
}

/// Whether a window of `kind` is left out of captures now (pure): the policy ([`protected`]), and, while screen moments
/// capture a whole screen on Windows (`own_hidden`: `screens::hide_own_windows`), every EchoLedger window whatever its
/// kind (the pill, the captions, the Live Assist card, the main window…), so none of them is in the picture. The Share
/// Check's control window is the one exception: a capture must show it, or the check would read wrong.
pub fn capture_hidden(kind: Kind, choice: &Choice, own_hidden: bool) -> bool {
    shielded(kind, own_hidden) || protected(kind, choice)
}

/// A window of `kind` is hidden from captures for screen moments' whole-screen capture (pure): every kind but the Share
/// Check's control window, while `own_hidden`.
pub fn shielded(kind: Kind, own_hidden: bool) -> bool {
    own_hidden && kind != Kind::Control
}

/// Gives each window of `labels` its capture flag (`apply`: none for one that is not built, else whether its flag reads
/// back as wanted) and says whether every built one does. Each is set even after one failed.
pub fn apply_each(labels: impl IntoIterator<Item = String>, mut apply: impl FnMut(&str) -> Option<bool>) -> bool {
    let mut all = true;
    for label in labels {
        // `&=`, not `&&`: a later window is set even after one failed.
        all &= apply(&label).unwrap_or(true);
    }
    all
}

/// Why EchoLedger's windows are off the screen.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum HideReason {
    /// "Hide EchoLedger windows" (the shortcut, the tray, Settings).
    Person,
    /// A whole-screen share in a meeting app not confirmed hidden on this Mac (the safety net).
    Share,
}

/// Whether a window of `kind` must be off the screen for these reasons (pure): "Hide EchoLedger windows" takes every
/// one off; a whole-screen share EchoLedger can't exclude them from (the Mac safety net) the windows that should be
/// hidden from it (Live Translate, the Live Assist card and the captions while hidden), and the main window only while it
/// is hidden from screen shares and the person did not open it during the share (`main_asked`, see
/// [`Privacy::person_opened`]). A window the person shows is never taken off by a share. The recording controls stay
/// with the person (their line says what a share may see); the after-call card and the dictation box are in the share
/// anyway. The Share Check's windows are never put away.
pub fn away(kind: Kind, reasons: &BTreeSet<HideReason>, choice: &Choice, main_asked: bool) -> bool {
    let person = reasons.contains(&HideReason::Person);
    let share = reasons.contains(&HideReason::Share);
    match kind {
        Kind::Controls | Kind::Dictation => person,
        // CA-A5: the pill, private in calls now, steps away with the card and the captions (never while shown).
        Kind::Pill => person || (share && protected(kind, choice)),
        Kind::Floating | Kind::Card | Kind::Captions | Kind::Call | Kind::Page => person || (share && protected(kind, choice)),
        Kind::Main => person || (share && choice.main_hidden && !main_asked),
        Kind::Test | Kind::Control => false,
    }
}

/// Whether the person opened this window during the share (pure): `main_asked` is about the main window alone. A
/// recording's own window (recording_window.rs) is the main window's kind, but opening the main window during a
/// whole-screen share never brings recordings' windows back into it.
pub fn asked_for(label: &str, main_asked: bool) -> bool {
    main_asked && label == crate::lifecycle::MAIN
}

/// Whether a window's own screen-share choice ends as the window `gone` closes (pure, CA-A4): with that window, except
/// the main window's. Recordings' own windows are the main window's kind and follow its choice, so that one ends with
/// the last of the main window and them; while one of them is `open`, a choice to hide it still holds. The call window's
/// ends with the last of it and its small bar.
pub fn own_ends<'a>(which: share::Pinned, gone: &str, open: impl IntoIterator<Item = &'a str>) -> bool {
    let follows = |label: &str| match which {
        share::Pinned::Main => label == crate::lifecycle::MAIN || crate::recording_window::is_label(label),
        share::Pinned::Call => crate::overlay::call::WINDOWS.contains(&label),
        _ => false,
    };
    !open.into_iter().any(|label| label != gone && follows(label))
}

/// The privacy commands that change what is hidden, or hand out a picture of the screen or the log, answer the main
/// window only: a floating window's page has no business with them.
pub fn from_main_window(label: &str) -> crate::error::AppResult<()> {
    if label == crate::lifecycle::MAIN { Ok(()) } else { Err(crate::error::AppError::msg("Only EchoLedger's main window can do that.")) }
}

/// What an open by the person changed.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Opened {
    /// "Hide EchoLedger windows" was on: it ends.
    pub end_person_hide: bool,
    /// A whole-screen share keeps the windows off: the main window is shown anyway, the floating windows stay off.
    pub during_share: bool,
}

/// Whether the windows the system makes in EchoLedger's process are left out of screen share (pure): the menu bar's
/// menus and the tray's (the menu bar icon's menu), TextInputUI's `TUINSWindow` (the Caps Lock and input-language
/// indicator next to the text cursor), a tooltip. None of them carries live words, and they sit over the windows that
/// are shown (the main window's fields and menus, the recording controls), so since 2.0.14 they are shown: before, they
/// followed the floating windows and the tray's menu was missing from the person's own screenshots (I-02).
pub fn others_protected(_choice: &Choice) -> bool {
    false
}

/// The capture policy as a table (pure; docs/capture-matrix.md): every window EchoLedger builds, by its name, and
/// whether it is hidden from screen shares and screenshots with these choices.
pub fn policy(choice: &Choice) -> Vec<(&'static str, bool)> {
    KNOWN.iter().map(|(label, kind)| (window_name(label), protected(*kind, choice))).collect()
}

/// What is wrong with a window's read-back flag against the table, if anything (pure; the smoke test on a Mac and on
/// Windows): `read` is what the system says now.
pub fn policy_problem(label: &str, read: Option<share::Read>, choice: &Choice) -> Option<String> {
    let hidden = protected(kind_for(label), choice);
    let name = window_name(label);
    match (read, hidden) {
        (None, _) => Some(format!("{name}: its capture flag could not be read")),
        (Some(share::Read::Shown), true) => Some(format!("{name}: in screen shares and screenshots, but the capture policy hides it")),
        (Some(share::Read::Hidden | share::Read::BlackBox), false) => Some(format!("{name}: hidden from screen shares and screenshots, but the capture policy shows it")),
        _ => None,
    }
}

/// The command that puts a window away or back on Windows (pure; `ShowWindow`'s values): `SW_HIDE`, then `SW_SHOWNA`,
/// which shows it in its own state without activating it, so a minimised window stays minimised.
pub fn show_command(away: bool) -> i32 {
    if away { 0 } else { 8 }
}

/// The privacy service's state (managed by Tauri before any window is built).
#[derive(Default)]
pub struct Privacy {
    registry: Mutex<BTreeMap<String, Kind>>,
    demo: Mutex<Option<Demo>>,
    hidden: Mutex<BTreeSet<HideReason>>,
    /// The person opened the main window during the current whole-screen share: it stays on screen until the share is
    /// over.
    main_asked: AtomicBool,
    /// The windows the service took off the screen (they were on it, or for the card and the captions were about to come
    /// on), brought back when every reason is gone: the card and the captions through [`gate`].
    put_away: Mutex<BTreeSet<String>>,
    /// Windows whose page is gone ([`without_page`]): off the screen for as long as that is so.
    without_page: Mutex<BTreeSet<String>>,
    /// Windows: what the last read-back of each window found.
    pub watch: Mutex<win::Watch>,
    /// The Share Check's windows said they have drawn.
    pub drawn: tokio::sync::Notify,
    pub drawn_labels: Mutex<BTreeSet<String>>,
    /// The share the Mac safety net saw last (its meeting app), for the status.
    pub share_seen: Mutex<Option<watch::Seen>>,
    /// "Show EchoLedger windows" was chosen during a share: the safety net lets go at its next look.
    share_release: AtomicBool,
    /// Bumped by every guided-test answer, so the safety net reads the answers again at once.
    guided_answers: AtomicU64,
    /// How many whole-screen shares took the windows off in this run: the main window's notice belongs to one share.
    shares: AtomicU64,
    /// Ends the main window's hide by itself ([`spawn_main_hide_timer`]).
    pub hide_timer: Mutex<share::MainHideTimer>,
    /// macOS: windows whose flag the system refused to set when EchoLedger last set it (the badge says it couldn't hide).
    pub set_failed: Mutex<BTreeSet<String>>,
    /// The card and the captions kept off the screen because their flag did not hold (tried again at every
    /// [`apply_all`]).
    held_back: Mutex<BTreeSet<String>>,
    /// The safety net's last look saw a sharing bar on screen: "Show EchoLedger windows" can't bring them back now.
    bar_on_screen: AtomicBool,
    /// The four windows' own choices (true shown, false hidden), each until that window closes, a Visible one also until
    /// a call starts or ends (CA-A4: the next call starts private again). Kept in memory only.
    own: Mutex<BTreeMap<share::Pinned, (bool, Instant)>>,
    /// A call was on at the last look ([`Privacy::note_in_call`]), and when that last changed.
    in_call_seen: AtomicBool,
    call_changed_at: Mutex<Option<Instant>>,
    /// The account's "During calls, keep EchoLedger windows private" as it was when the call on now started: a sync in
    /// the middle of a call never changes a window (V23-11). None outside calls.
    call_private: Mutex<Option<bool>>,
    /// The Live Assist sessions whose card showed CA-A5's Mac tip.
    tip_sessions: Mutex<BTreeSet<String>>,
    /// `ca_privacy_v2` as it was last applied ([`flag_changed`]).
    v2_seen: AtomicBool,
    /// The app's own questions on screen now (FIX-11's quit question), by their window: hidden from shares whatever the
    /// settings, so the system windows' sealing (`seal_others`) leaves them as they are.
    questions: Mutex<BTreeSet<usize>>,
}

fn lock<T>(m: &Mutex<T>) -> MutexGuard<'_, T> {
    m.lock().unwrap_or_else(|p| p.into_inner())
}

impl Privacy {
    pub fn new() -> Self {
        let privacy = Self::default();
        for (label, kind) in KNOWN {
            privacy.register(label, kind);
        }
        privacy
    }

    /// Registers a window: from now on its capture flag follows the setting.
    pub fn register(&self, label: &str, kind: Kind) {
        lock(&self.registry).insert(label.to_string(), kind);
    }

    pub fn kind_of(&self, label: &str) -> Option<Kind> {
        lock(&self.registry).get(label).copied()
    }

    /// Whether a reason keeps `label`'s kind off the screen now; it only reads (see [`off_now`]).
    pub fn off_now(&self, label: &str, choice: &Choice) -> bool {
        self.kind_of(label).is_some_and(|kind| self.is_without_page(label) || away(kind, &self.reasons(), choice, asked_for(label, self.main_asked())))
    }

    /// Whether this window's page is gone ([`without_page`]).
    pub fn is_without_page(&self, label: &str) -> bool {
        lock(&self.without_page).contains(label)
    }

    /// Notes that this window's page is gone, or that it has one; true when that is new.
    pub fn note_without_page(&self, label: &str, gone: bool) -> bool {
        let mut without = lock(&self.without_page);
        if gone { without.insert(label.to_string()) } else { without.remove(label) }
    }

    /// See [`keeps_off`]: whether a reason keeps `label`'s kind off the screen now, and if so it is put away.
    pub fn keeps_off(&self, label: &str, choice: &Choice) -> bool {
        let off = self.off_now(label, choice);
        if off {
            lock(&self.put_away).insert(label.to_string());
        }
        off
    }

    /// A question of the app's own is up in this window (until [`Privacy::question_closed`]).
    pub fn question_open(&self, window: usize) {
        lock(&self.questions).insert(window);
    }

    pub fn question_closed(&self, window: usize) {
        lock(&self.questions).remove(&window);
    }

    pub fn questions(&self) -> BTreeSet<usize> {
        lock(&self.questions).clone()
    }

    pub fn registered(&self) -> Vec<(String, Kind)> {
        lock(&self.registry).iter().map(|(l, k)| (l.clone(), *k)).collect()
    }

    /// The demo is on at `now` (and by the wall clock now).
    pub fn demo_active(&self, now: Instant) -> bool {
        self.demo_active_at(now, SystemTime::now())
    }

    pub fn demo_active_at(&self, now: Instant, wall: SystemTime) -> bool {
        lock(&self.demo).is_some_and(|d| d.active(now, wall))
    }

    pub fn demo_left(&self, now: Instant) -> Option<Duration> {
        lock(&self.demo).and_then(|d| d.left(now, SystemTime::now()))
    }

    pub fn demo(&self) -> Option<Demo> {
        *lock(&self.demo)
    }

    /// Starts a demo (none ends it).
    pub fn set_demo(&self, demo: Option<Demo>) {
        *lock(&self.demo) = demo;
    }

    /// Whether `label` should be left out of shares now (none for a window that never registered); `in_call`: a call, a
    /// recording or Live Assist is on; `v2`: the `ca_privacy_v2` flag.
    pub fn wants(&self, label: &str, settings: &Settings, now: Instant, now_ms: i64, in_call: bool, v2: bool) -> Option<bool> {
        let private = self.call_private(settings.hide_from_sharing != ShareHiding::Off, in_call);
        let choice = Choice::of(settings, self.demo_active(now), now_ms, in_call, private, self.own_choices(), v2);
        Some(protected(self.kind_of(label)?, &choice.with_call(crate::overlay::call::switched_on(), self.own_choice(share::Pinned::Call))))
    }

    /// One window's own choice now.
    pub fn own_choice(&self, which: share::Pinned) -> Option<bool> {
        lock(&self.own).get(&which).map(|(shown, _)| *shown)
    }

    /// The four windows' own choices now, in [`share::Pinned::ALL`]'s order.
    pub fn own_choices(&self) -> [Option<bool>; 4] {
        let own = lock(&self.own);
        share::Pinned::ALL.map(|which| own.get(&which).map(|(shown, _)| *shown))
    }

    /// A window's toggle: its choice, or none when it is what the default says now (so the default decides again).
    pub fn set_own(&self, which: share::Pinned, keep: Option<bool>) {
        self.set_own_at(which, keep, Instant::now());
    }

    /// The same, made at `at` (a call's change resets only the choices made before it).
    pub fn set_own_at(&self, which: share::Pinned, keep: Option<bool>, at: Instant) {
        let mut own = lock(&self.own);
        match keep {
            Some(shown) => own.insert(which, (shown, at)),
            None => own.remove(&which),
        };
    }

    /// The window closed: its choice goes with it. True when it had one.
    pub fn forget_own(&self, which: share::Pinned) -> bool {
        lock(&self.own).remove(&which).is_some()
    }

    /// A choice to show the window ends now, one to hide it stays. True when there was one.
    pub fn forget_shown(&self, which: share::Pinned) -> bool {
        let mut own = lock(&self.own);
        own.get(&which).is_some_and(|(shown, _)| *shown) && own.remove(&which).is_some()
    }

    /// A call started or ended at `changed` (and stayed so, [`CALL_SETTLE`]): every Visible choice made before it goes,
    /// so the next call starts private again; one made since (the person showing a window in the new call) stays. A
    /// choice to hide is never undone by itself. True when one went.
    pub fn forget_visible_own(&self, changed: Instant) -> bool {
        let mut own = lock(&self.own);
        let before = own.len();
        own.retain(|_, (shown, at)| !*shown || *at > changed);
        own.len() != before
    }

    /// Notes whether a call is on now; true when that changed since the last note (one change, one reset: the
    /// recording's start and the watch share this).
    pub fn note_in_call(&self, now: bool, at: Instant) -> bool {
        let changed = self.in_call_seen.swap(now, Ordering::SeqCst) != now;
        if changed {
            *lock(&self.call_changed_at) = Some(at);
        }
        changed
    }

    /// A call started (`Some`: the account's switch then) or ended (`None`).
    pub fn note_call_private(&self, private: Option<bool>) {
        *lock(&self.call_private) = private;
    }

    /// Whether the account's default keeps the windows private now (pure but for the note): during a call the switch as
    /// that call started (the switch now, before the start was noted); outside one the switch now (which hides nothing
    /// then: [`share::Pinned::shown_by_default`]).
    pub fn call_private(&self, account: bool, in_call: bool) -> bool {
        if in_call { lock(&self.call_private).unwrap_or(account) } else { account }
    }

    /// The last change of a call, when it has held for [`CALL_SETTLE`] at `now`: taken once, the Visible choices made
    /// before it go then (a meeting detection that blinks never resets them).
    pub fn call_settled(&self, now: Instant) -> Option<Instant> {
        let mut at = lock(&self.call_changed_at);
        if settle_due(*at, now) { at.take() } else { None }
    }

    /// CA-A5: the Mac tip shows once per Live Assist session, even when the card's window is built again. True the
    /// first time for `session`.
    pub fn share_tip_once(&self, session: &str) -> bool {
        lock(&self.tip_sessions).insert(session.to_string())
    }

    /// What to do with the card or the captions on the main thread, right before showing: the reasons are read now, so
    /// one that came after the reveal was scheduled keeps the window off.
    pub fn reveal_decision(&self, kind: Kind, choice: &Choice, protect: bool, held: bool) -> Reveal {
        if away(kind, &self.reasons(), choice, self.main_asked()) {
            Reveal::StayAway
        } else if may_reveal(protect, held) {
            Reveal::Show
        } else {
            Reveal::HeldBack
        }
    }

    /// Records what [`Privacy::reveal_decision`] decided for `label`: kept off (put away, or held back) or on.
    pub fn revealed(&self, label: &str, reveal: Reveal) {
        match reveal {
            Reveal::Show => {
                lock(&self.held_back).remove(label);
                lock(&self.put_away).remove(label);
            }
            Reveal::StayAway => {
                // Kept off by a reason now, not by its flag: the reason is what the person is told.
                lock(&self.held_back).remove(label);
                lock(&self.put_away).insert(label.to_string());
            }
            Reveal::HeldBack => {
                lock(&self.held_back).insert(label.to_string());
            }
        }
    }

    /// This window is kept off because its flag did not hold.
    pub fn is_held_back(&self, label: &str) -> bool {
        lock(&self.held_back).contains(label)
    }

    /// The windows kept off because their flag did not hold, by label.
    pub fn held_back(&self) -> Vec<String> {
        lock(&self.held_back).iter().cloned().collect()
    }

    /// Adds or removes a reason to keep the windows off the screen; true when that changed whether the floating windows
    /// are off (they are while any reason remains). A share that is over takes the person's open with it.
    pub fn set_hidden(&self, reason: HideReason, on: bool) -> bool {
        let mut hidden = lock(&self.hidden);
        let before = !hidden.is_empty();
        if on {
            if hidden.insert(reason) && reason == HideReason::Share {
                self.shares.fetch_add(1, Ordering::SeqCst);
            }
        } else {
            hidden.remove(&reason);
            if reason == HideReason::Share {
                self.main_asked.store(false, Ordering::SeqCst);
                self.bar_on_screen.store(false, Ordering::SeqCst);
            }
        }
        before != !hidden.is_empty()
    }

    /// The share that keeps the windows off now, counted from 1 in this run (0: none yet). A notice closed during one
    /// share shows again in the next.
    pub fn share_number(&self) -> u64 {
        self.shares.load(Ordering::SeqCst)
    }

    /// What the safety net's last look saw: a sharing bar on screen or not.
    pub fn set_bar_on_screen(&self, on: bool) {
        self.bar_on_screen.store(on, Ordering::SeqCst);
    }

    /// A share of the whole screen is seen now (Windows' watcher; a Mac's safety net too).
    pub fn whole_screen_seen(&self) -> bool {
        self.share_seen.lock().unwrap_or_else(|p| p.into_inner()).as_ref().is_some_and(|seen| seen.mode == bars::Mode::Screen)
    }

    /// A whole-screen share keeps the windows off and its sharing bar is on screen: "Show EchoLedger windows" would
    /// bring nothing back (the next look takes them off again), so it is not offered.
    pub fn bar_holds(&self) -> bool {
        self.hidden_for(HideReason::Share) && self.bar_on_screen.load(Ordering::SeqCst)
    }

    /// The main window was closed: an open during the share is over with it.
    pub fn main_closed(&self) {
        self.main_asked.store(false, Ordering::SeqCst);
    }

    /// The person opened the main window (pure state, see [`opened_by_person`]).
    pub fn person_opened(&self) -> Opened {
        let reasons = self.reasons();
        let during_share = reasons.contains(&HideReason::Share);
        if during_share {
            self.main_asked.store(true, Ordering::SeqCst);
        }
        Opened { end_person_hide: reasons.contains(&HideReason::Person), during_share }
    }

    pub fn main_asked(&self) -> bool {
        self.main_asked.load(Ordering::SeqCst)
    }

    /// The main window may come on screen now: nothing keeps it off, or the person opened it during the share. A quiet
    /// open (something the person did not ask to see it for) never counts their open: it stays off while a reason keeps
    /// the main window off.
    pub fn may_show_main(&self, choice: &Choice, quiet: bool) -> bool {
        !away(Kind::Main, &self.reasons(), choice, self.main_asked() && !quiet)
    }

    /// The main window is on screen during a whole-screen share because the person opened it while it is hidden from
    /// screen shares: it says so.
    pub fn main_in_share(&self, main_hidden: bool) -> bool {
        self.hidden_for(HideReason::Share) && self.main_asked() && main_hidden
    }

    pub fn hidden_for(&self, reason: HideReason) -> bool {
        lock(&self.hidden).contains(&reason)
    }

    pub fn concealed(&self) -> bool {
        !lock(&self.hidden).is_empty()
    }

    pub fn reasons(&self) -> BTreeSet<HideReason> {
        lock(&self.hidden).clone()
    }

    /// The person chose "Show EchoLedger windows" during a share (see [`watch::Watcher::release`]).
    pub fn release_share(&self) {
        self.share_release.store(true, Ordering::SeqCst);
    }

    pub fn take_share_release(&self) -> bool {
        self.share_release.swap(false, Ordering::SeqCst)
    }

    pub fn guided_generation(&self) -> u64 {
        self.guided_answers.load(Ordering::SeqCst)
    }

    pub fn note_guided_answer(&self) {
        self.guided_answers.fetch_add(1, Ordering::SeqCst);
    }
}

/// Builds one EchoLedger window: its capture flag is set on the builder (so it holds before the first show), then it is
/// built, its flag is read back, and it goes off the screen at once when its kind is kept off. Every window EchoLedger
/// builds goes through here (a test reads the sources for it); `adjust` has the last word on the builder (the main
/// window's shield while screen moments capture a whole screen).
pub fn window<'a, R: Runtime, M: Manager<R>>(
    app: &AppHandle<R>,
    builder: WebviewWindowBuilder<'a, R, M>,
    label: &str,
    kind: Kind,
    adjust: impl FnOnce(WebviewWindowBuilder<'a, R, M>) -> WebviewWindowBuilder<'a, R, M>,
) -> tauri::Result<WebviewWindow<R>> {
    let window = adjust(prepare(app, builder, label, kind)).build()?;
    crate::page_life::watch(&window);
    built(app, &window);
    Ok(window)
}

/// Sets the capture flag on a window's builder. Every label is in [`KNOWN`] with its kind (debug builds refuse
/// another); one missing from it in a release build is registered here, so it still follows the setting.
fn prepare<'a, R: Runtime, M: Manager<R>>(app: &AppHandle<R>, builder: WebviewWindowBuilder<'a, R, M>, label: &str, kind: Kind) -> WebviewWindowBuilder<'a, R, M> {
    let Some(privacy) = app.try_state::<Privacy>() else {
        // Only a test app without the service gets here: the window is protected, never the reverse.
        return builder.content_protected(kind != Kind::Control);
    };
    // A recording's own window (recording_window.rs) has a label per recording, so it is not in KNOWN: the main window's kind.
    let recording = crate::recording_window::is_label(label) && kind == Kind::Main;
    debug_assert!(recording || privacy.kind_of(label) == Some(kind), "the {label} window is not in privacy::KNOWN as {kind:?}");
    privacy.register(label, kind);
    let own_hidden = app.try_state::<crate::AppState>().is_some_and(|s| s.screens.own_hidden());
    builder.content_protected(capture_hidden(kind, &choice_now(app), own_hidden))
}

/// Whether `label` is left out of shares now: the setting and the demo, and every window whatever they say while screen
/// moments capture a whole screen (Windows, `screens::hide_own_windows`): [`capture_hidden`].
pub fn wanted_for<R: Runtime>(app: &AppHandle<R>, label: &str) -> Option<bool> {
    let (privacy, state) = (app.try_state::<Privacy>()?, app.try_state::<crate::AppState>()?);
    let kind = privacy.kind_of(label)?;
    Some(capture_hidden(kind, &choice_now(app), state.screens.own_hidden()))
}

/// After a window was built: Windows sets and reads back its display affinity; a window built while its kind is off
/// the screen goes off at once.
fn built<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>) {
    let Some(privacy) = app.try_state::<Privacy>() else { return };
    let label = window.label().to_string();
    if let (Some(state), Some(kind), Some(protect)) = (app.try_state::<crate::AppState>(), privacy.kind_of(&label), wanted_for(app, &label)) {
        let settings = state.settings();
        enforce(app, window, protect, &settings, &Pass::default());
        if privacy.off_now(&label, &choice_now(app)) {
            lock(&privacy.put_away).insert(label);
            put_away(window, true);
        } else if reveals_itself(kind) {
            // Built off the screen: they come on only once their flag reads back as set.
            gate(app, window, true, &Pass::default());
        }
    }
}

/// The card and the captions, every time their flag is set: on the main thread the flag is set and read back (what it
/// should be is read there, so a change since this was scheduled counts), the reasons are read again, and only then is
/// the window brought on, left, or taken off ([`gate_step`]). One whose flag did not hold is taken off the screen, even
/// one already on it, the person is told, and the next lifecycle point tries again. `may_show`: built, reconcile and a
/// retry may bring it on; `apply_all`'s check of the windows on screen only takes one off.
fn gate<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>, may_show: bool, pass: &Pass) {
    let (handle, target, pass) = (app.clone(), window.clone(), pass.clone());
    let _ = window.run_on_main_thread(move || {
        let Some(privacy) = handle.try_state::<Privacy>() else { return };
        let Some(kind) = privacy.kind_of(target.label()) else { return };
        let protect = wanted_for(&handle, target.label()).unwrap_or(true);
        let mut live = LiveWindow { app: &handle, window: &target, pass: &pass };
        let was_held_back = privacy.is_held_back(target.label());
        let Some(reveal) = run_gate(&privacy, kind, &choice_now(&handle), protect, &mut live, may_show) else { return };
        if reveal == Reveal::HeldBack
            && let Some(state) = handle.try_state::<crate::AppState>()
        {
            diag::log(&state.data_dir, &format!("The {} is off the screen: its capture flag did not read back as set.", window_name(target.label())));
        }
        if was_held_back != (reveal == Reveal::HeldBack) {
            let _ = handle.emit("privacy:changed", ());
            // The tray says it too (the app's own handle; a test runtime has no tray).
            if let Some(app) = (&handle as &dyn std::any::Any).downcast_ref::<AppHandle>() {
                crate::actions::emit_status(app);
            }
        }
    });
}

/// What the gate needs of a window: its label, whether it is on screen, its flag set and read back, and to go off or on.
/// The app's windows ([`LiveWindow`]); a fake one in the tests.
pub trait GateWindow {
    fn label(&self) -> &str;
    fn visible(&self) -> bool;
    /// Sets the flag (`protect`: hidden from screen shares) and reads it back; true when it reads as wanted.
    fn flag_held(&mut self, protect: bool) -> bool;
    /// Takes the window off the screen (`true`) or brings it on.
    fn put_away(&mut self, off: bool);
}

struct LiveWindow<'a, R: Runtime> {
    app: &'a AppHandle<R>,
    window: &'a WebviewWindow<R>,
    pass: &'a Pass,
}

/// One pass of setting flags (an [`apply_all`], a window built): on Windows the top-level windows and EchoLedger's own
/// are listed once for the pass, the first time a window's owned windows need them, and shared by every window it sets.
#[derive(Clone, Default)]
#[cfg_attr(not(windows), allow(dead_code))]
pub struct Pass(std::sync::Arc<std::sync::OnceLock<PassWindows>>);

/// What a [`Pass`] lists: the top-level windows, this process's id, and EchoLedger's own windows' handles.
pub type PassWindows = (Vec<win::TopLevel>, u32, Vec<isize>);

impl Pass {
    /// The windows listed for this pass (on the main thread, where they are built and destroyed).
    #[cfg(windows)]
    fn listed_top_levels<R: Runtime>(&self, app: &AppHandle<R>) -> &PassWindows {
        self.0.get_or_init(|| {
            use win::Affinity;
            let (all, pid) = win::System.top_levels();
            (all, pid, own_hwnds(app))
        })
    }
}

impl<R: Runtime> GateWindow for LiveWindow<'_, R> {
    fn label(&self) -> &str {
        self.window.label()
    }
    fn visible(&self) -> bool {
        self.window.is_visible().unwrap_or(false)
    }
    fn flag_held(&mut self, protect: bool) -> bool {
        flag_held_here(self.app, self.window, protect, self.pass)
    }
    fn put_away(&mut self, off: bool) {
        put_away(self.window, off);
    }
}

/// The gate's work on one window, on the main thread (everything it reads is read here, when it runs): the flag set and
/// read back, the held-back state and the reasons read now, then on, off or left. A window held back may always come
/// back once its flag holds, whatever pass found it (`may_show` or held back). None when it left the window alone (off
/// the screen and not this pass's to bring on: only its flag was set).
pub fn run_gate(privacy: &Privacy, kind: Kind, choice: &Choice, protect: bool, window: &mut impl GateWindow, may_show: bool) -> Option<Reveal> {
    let held = window.flag_held(protect);
    let visible = window.visible();
    let may_show = may_show || privacy.is_held_back(window.label());
    if !may_show && !visible {
        return None;
    }
    // The reasons are read again here: one that came since this was scheduled keeps the window off.
    let reveal = if privacy.is_without_page(window.label()) { Reveal::StayAway } else { privacy.reveal_decision(kind, choice, protect, held) };
    privacy.revealed(window.label(), reveal);
    if let Some(off) = gate_step(reveal, visible, may_show) {
        window.put_away(off);
    }
    Some(reveal)
}

/// On the main thread: sets the window's flag and reads it back; true when it reads as wanted.
fn flag_held_here<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>, protect: bool, pass: &Pass) -> bool {
    #[cfg(windows)]
    {
        let (Ok(hwnd), Some(wanted)) = (window.hwnd(), affinity_for(app, window.label())) else { return false };
        let _ = protect;
        set_and_read_back(app, window.label(), hwnd.0 as isize, wanted, pass)
    }
    #[cfg(target_os = "macos")]
    {
        let _ = pass;
        let set = window.set_content_protected(protect).is_ok();
        let wanted = if protect { share::Read::Hidden } else { share::Read::Shown };
        let held = set && read_flag_here(window) == Some(wanted);
        note_flag(app, window.label(), held);
        held
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = (app, window, protect, pass);
        true
    }
}

/// The flag on one window. Windows: our own `SetWindowDisplayAffinity` with the build gate and a read-back (tao's
/// call ignores the result and has no fallback); elsewhere Tauri's `set_content_protected` (`sharingType = .none`).
fn enforce<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>, protect: bool, settings: &Settings, pass: &Pass) {
    #[cfg(windows)]
    {
        use win::Affinity;
        let Ok(hwnd) = window.hwnd() else { return };
        let hwnd = hwnd.0 as isize;
        let kind = app.try_state::<Privacy>().and_then(|p| p.kind_of(window.label()));
        let shield = kind.is_some_and(|k| shielded(k, app.try_state::<crate::AppState>().is_some_and(|s| s.screens.own_hidden())));
        let wanted = win::affinity(protect, shield, win::System.build(), old_windows_for(kind, settings.old_windows_sharing));
        let (app, label, pass) = (app.clone(), window.label().to_string(), pass.clone());
        let _ = window.run_on_main_thread(move || {
            set_and_read_back(&app, &label, hwnd, wanted, &pass);
        });
    }
    #[cfg(not(windows))]
    {
        let _ = (settings, pass);
        let refused = window.set_content_protected(protect).is_err();
        note_flag(app, window.label(), !refused);
        // Read back on the main thread too (the pill, the main window: every window, as the card's and the captions'
        // gate does), so the menus' line and the badges never claim a flag the system didn't keep (V23-11).
        #[cfg(target_os = "macos")]
        if !refused {
            let (app, label, read) = (app.clone(), window.label().to_string(), window.clone());
            let wanted = if protect { share::Read::Hidden } else { share::Read::Shown };
            let _ = window.run_on_main_thread(move || note_flag(&app, &label, read_flag_here(&read) == Some(wanted)));
        }
    }
}

/// What the last setting of `label`'s flag came to (macOS): kept for the badges and the menus' line ([`SystemFlag`]).
#[cfg(not(windows))]
fn note_flag<R: Runtime>(app: &AppHandle<R>, label: &str, held: bool) {
    if let Some(privacy) = app.try_state::<Privacy>() {
        let mut failed = lock(&privacy.set_failed);
        if held { failed.remove(label) } else { failed.insert(label.to_string()) };
    }
}

/// The privacy log's line when a window's capture flag reads back other than EchoLedger set it (pure; `read` as shown).
pub fn mismatch_line(label: &str, read: String, wanted: u32) -> String {
    format!("The capture flag of the {} read {read} right after EchoLedger set 0x{wanted:x}.", window_name(label))
}

/// Windows, on the main thread: gives `label` the affinity the capture policy wants for it now, derived here from the
/// table (`affinity_for`), never passed in, and reads it back; true when it reads as wanted. The one way code outside this
/// module sets a window's flag (screen moments' shield of every EchoLedger window).
#[cfg(windows)]
pub(crate) fn apply_policy<R: Runtime>(app: &AppHandle<R>, label: &str) -> bool {
    let Some(window) = app.get_webview_window(label) else { return false };
    let (Ok(hwnd), Some(wanted)) = (window.hwnd(), affinity_for(app, label)) else { return false };
    set_and_read_back(app, label, hwnd.0 as isize, wanted, &Pass::default())
}

/// Windows, on the main thread: a change of `window`'s styles took its flag off and Windows did not take it back
/// ([`win::kept_through`]). The card and the captions go through their gate, off the screen if it still does not hold;
/// any other window's flag is set once more, logged and said.
#[cfg(windows)]
pub(crate) fn flag_lost<R: Runtime>(window: &WebviewWindow<R>) {
    let app = window.app_handle();
    match app.try_state::<Privacy>().and_then(|p| p.kind_of(window.label())) {
        Some(kind) if reveals_itself(kind) => gate(app, window, false, &Pass::default()),
        Some(_) => {
            apply_policy(app, window.label());
        }
        None => {}
    }
}

/// Windows, on the main thread: sets one window's affinity and reads it back; records the result and logs a mismatch.
/// True when it reads as wanted.
#[cfg(windows)]
fn set_and_read_back<R: Runtime>(app: &AppHandle<R>, label: &str, hwnd: isize, wanted: u32, pass: &Pass) -> bool {
    let readback = win::apply(&win::System, hwnd, wanted);
    // The windows it owns (its menus, tooltips, dialogs) are top-level windows of their own: the same affinity, the
    // windows listed once for the pass.
    {
        let (all, pid, ours) = pass.listed_top_levels(app);
        let missed = win::apply_owned(&win::System, all, *pid, hwnd, wanted, ours);
        if !missed.is_empty()
            && let Some(state) = app.try_state::<crate::AppState>()
        {
            let line = owned_mismatch_line(label, missed.len());
            if !diag::has(&state.data_dir, &line) {
                diag::log(&state.data_dir, &line);
            }
        }
    }
    if let win::Readback::Mismatch { read, .. } = readback {
        let read = read.map_or_else(|| "nothing".to_string(), |r| format!("0x{r:x}"));
        if let Some(state) = app.try_state::<crate::AppState>() {
            diag::log(&state.data_dir, &mismatch_line(label, read, wanted));
        }
        check::report_mismatch(app);
    }
    if let Some(privacy) = app.try_state::<Privacy>() {
        lock(&privacy.watch).applied(label, wanted, readback);
    }
    readback == win::Readback::Held
}

/// Windows: the handles of EchoLedger's own registered windows that are built (they keep the flag the policy gives them).
#[cfg(windows)]
fn own_hwnds<R: Runtime>(app: &AppHandle<R>) -> Vec<isize> {
    let Some(privacy) = app.try_state::<Privacy>() else { return Vec::new() };
    privacy.registered().into_iter().filter_map(|(label, _)| Some(app.get_webview_window(&label)?.hwnd().ok()?.0 as isize)).collect()
}

/// The privacy log's line when windows a window owns did not keep its capture flag (pure; how many, never what they show).
pub fn owned_mismatch_line(label: &str, count: usize) -> String {
    format!("The capture flag of {count} window(s) the {} owns did not read back as set.", window_name(label))
}

/// Windows: the affinity `label` should have now.
#[cfg(windows)]
fn affinity_for<R: Runtime>(app: &AppHandle<R>, label: &str) -> Option<u32> {
    use win::Affinity;
    let protect = wanted_for(app, label)?;
    let state = app.try_state::<crate::AppState>()?;
    let kind = app.try_state::<Privacy>().and_then(|p| p.kind_of(label));
    let shield = kind.is_some_and(|k| shielded(k, state.screens.own_hidden()));
    Some(win::affinity(protect, shield, win::System.build(), old_windows_for(kind, state.settings().old_windows_sharing)))
}

/// Gives every built window the flag the setting wants now (after a settings change, the demo starting or ending).
pub fn apply_all<R: Runtime>(app: &AppHandle<R>) {
    let (Some(privacy), Some(state)) = (app.try_state::<Privacy>(), app.try_state::<crate::AppState>()) else { return };
    let settings = state.settings();
    // One pass: on Windows the top-level windows are listed once for all the windows it sets.
    let pass = Pass::default();
    for (label, kind) in privacy.registered() {
        let Some(window) = app.get_webview_window(&label) else { continue };
        if reveals_itself(kind) {
            // The card and the captions through the gate: one on screen whose flag stops holding goes off at once; one
            // kept off because its flag did not hold is tried again (the gate reads that when it runs).
            gate(app, &window, false, &pass);
        } else if let Some(protect) = wanted_for(app, &label) {
            enforce(app, &window, protect, &settings, &pass);
        }
    }
    for label in privacy.held_back() {
        if app.get_webview_window(&label).is_none() {
            lock(&privacy.held_back).remove(&label);
        }
    }
    // The setting decides whether a share takes the main window off too.
    reconcile(app);
    #[cfg(target_os = "macos")]
    seal_others(app);
    let _ = app.emit("privacy:changed", ());
}

/// A display as [`Points`] compares them: where it is, its size and its scale in thousandths (never its name).
pub type Display = (i32, i32, u32, u32, u64);

/// One of EchoLedger's own lifecycle points.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Point {
    /// The computer woke from sleep.
    Woke,
    /// A display came, went or changed its size or scale.
    Displays,
}

impl Point {
    /// The line the privacy log keeps.
    pub fn line(self) -> &'static str {
        match self {
            Point::Woke => "The computer woke from sleep: EchoLedger set every window's capture flag again.",
            Point::Displays => "The displays changed: EchoLedger set every window's capture flag again.",
        }
    }
}

/// A wall-clock gap this much longer than the loop's period means the computer slept (or its clock was set).
pub const WOKE_AFTER: Duration = Duration::from_secs(30);

/// EchoLedger's own lifecycle points, where every capture flag is set again (the S5 decision record: a window built or
/// shown, a display change, waking from sleep), so a flag the system dropped there is put back instead of being taken
/// for a change by something else. Pure: the wall clock and the displays come in.
#[derive(Debug, Default)]
pub struct Points {
    wall: Option<SystemTime>,
    displays: Option<Vec<Display>>,
}

impl Points {
    /// One look, `period` after the last one. `displays`: none when they could not be read (nothing is compared then).
    pub fn tick(&mut self, wall: SystemTime, period: Duration, displays: Option<Vec<Display>>) -> Option<Point> {
        let woke = self.wall.is_some_and(|last| wall.duration_since(last).is_ok_and(|gap| gap > period + WOKE_AFTER));
        self.wall = Some(wall);
        let changed = match displays {
            Some(mut now) => {
                now.sort_unstable();
                let changed = self.displays.as_ref().is_some_and(|before| *before != now);
                self.displays = Some(now);
                changed
            }
            None => false,
        };
        if woke {
            Some(Point::Woke)
        } else if changed {
            Some(Point::Displays)
        } else {
            None
        }
    }
}

/// The displays now, for [`Points`] (never on the main thread: the answer comes from it).
pub fn displays<R: Runtime>(app: &AppHandle<R>) -> Option<Vec<Display>> {
    let monitors = app.available_monitors().ok()?;
    let out: Vec<Display> = monitors
        .iter()
        .map(|m| (m.position().x, m.position().y, m.size().width, m.size().height, (m.scale_factor() * 1000.0).round() as u64))
        .collect();
    (!out.is_empty()).then_some(out)
}

/// At one of EchoLedger's own lifecycle points: every flag is set again, and the log says why.
pub fn at_point<R: Runtime>(app: &AppHandle<R>, point: Point) {
    if let Some(state) = app.try_state::<crate::AppState>() {
        diag::log(&state.data_dir, point.line());
    }
    apply_all(app);
}

/// "Hide again" (Windows): after something else on the computer changed an EchoLedger window's capture flag, the person
/// sets every flag again. EchoLedger never does it by itself (see [`win`]).
pub fn hide_again<R: Runtime>(app: &AppHandle<R>) {
    if let Some(privacy) = app.try_state::<Privacy>() {
        lock(&privacy.watch).hide_again();
    }
    apply_all(app);
}

/// A window is gone: what was read or set on it, and that it was put away, are forgotten. The main window closed during a
/// share takes the person's open with it: opened again by something else, it stays off until the share is over.
pub fn destroyed<R: Runtime>(app: &AppHandle<R>, label: &str) {
    if let Some(privacy) = app.try_state::<Privacy>() {
        lock(&privacy.watch).forget(label);
        lock(&privacy.put_away).remove(label);
        lock(&privacy.without_page).remove(label);
        lock(&privacy.held_back).remove(label);
        if label == crate::lifecycle::MAIN {
            privacy.main_closed();
        }
        // A recording's own window has a label of its own: forgotten with it, so the list never grows.
        if crate::recording_window::is_label(label) {
            lock(&privacy.registry).remove(label);
        }
        // A window's own screen-share choice ends with it (CA-A4); the main window's with the last window that follows it.
        let open = app.webview_windows();
        let which = share::Pinned::of_label(label).or_else(|| crate::recording_window::is_label(label).then_some(share::Pinned::Main));
        if let Some(which) = which
            && own_ends(which, label, open.keys().map(String::as_str))
            // The call window only goes to be built anew (its page's process ended): a choice to hide it still holds.
            && !(which == share::Pinned::Call && crate::overlay::call::stands())
            && privacy.forget_own(which)
        {
            let _ = app.emit("privacy:changed", ());
        }
    }
}

/// The tray's demo: EchoLedger shows in screen share for 10 minutes, then the setting applies again by itself (by the
/// wall clock too, so a Mac that slept through the end ends it within a few seconds of waking).
pub fn show_in_shares_for(app: &AppHandle, how_long: Duration) {
    let privacy = app.state::<Privacy>();
    let demo = Demo::starting(Instant::now(), SystemTime::now(), how_long);
    privacy.set_demo(Some(demo));
    apply_all(app);
    crate::actions::emit_status(app);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        loop {
            tokio::time::sleep(DEMO_TICK.min(how_long)).await;
            let privacy = app.state::<Privacy>();
            match demo_tick(privacy.demo(), demo, Instant::now(), SystemTime::now()) {
                DemoTick::Running => {}
                DemoTick::Other => return,
                DemoTick::Over => {
                    privacy.set_demo(None);
                    apply_all(&app);
                    crate::actions::emit_status(&app);
                    return;
                }
            }
        }
    });
}

pub fn end_demo(app: &AppHandle) {
    app.state::<Privacy>().set_demo(None);
    apply_all(app);
    crate::actions::emit_status(app);
}

// ---- Per-window choices (v2.0) ------------------------------------------------------------------------------------

/// How often the main window's hide is looked at: it shows again within this of its time.
pub const MAIN_HIDE_TICK: Duration = Duration::from_secs(2);

/// A call is detected now (the meeting app the detector sees, refreshed every second).
pub fn call_detected<R: Runtime>(app: &AppHandle<R>) -> bool {
    app.try_state::<crate::AppState>().is_some_and(|s| s.detect.meeting().is_some())
}

/// Whether the call goes on that "Until this call ends" waits for: the one detected, or a call page beside a never-record
/// site, as for a share (`DetectState::meeting_for_share`).
fn this_call_goes_on<R: Runtime>(app: &AppHandle<R>) -> bool {
    app.try_state::<crate::AppState>().is_some_and(|s| s.detect.meeting_for_share().is_some())
}

/// A choice changed: every flag follows it, every page and the tray hear of it.
fn choices_changed(app: &AppHandle, settings: &Settings) {
    let _ = app.emit("settings:changed", settings);
    apply_all(app);
    crate::actions::emit_status(app);
}

/// "Hide from screen shares" for the main window (Settings, the notice, the tray), until the time chosen. Answers the
/// one-time notice too.
pub fn hide_main(app: &AppHandle, choice: share::HideFor) -> crate::error::AppResult<share::MainHide> {
    let hide = share::hide_until(choice, chrono::Local::now(), this_call_goes_on(app)).map_err(|e| crate::error::AppError::msg(e.message()))?;
    *lock(&app.state::<Privacy>().hide_timer) = share::MainHideTimer::default();
    let updated = app.state::<crate::AppState>().update_settings(|s| {
        s.main_share_hide = Some(hide);
        s.share_notice = false;
    })?;
    choices_changed(app, &updated);
    Ok(hide)
}

/// "Show now": the main window is in screen shares again. `only`: clears that hide alone (the timer, so a hide chosen
/// meanwhile is never cleared by an older one's end).
pub fn show_main_in_shares(app: &AppHandle, only: Option<share::MainHide>) -> crate::error::AppResult<()> {
    let state = app.state::<crate::AppState>();
    let mut cleared = false;
    let updated = state.update_settings(|s| {
        if s.main_share_hide.is_some() && only.is_none_or(|h| s.main_share_hide == Some(h)) {
            s.main_share_hide = None;
            cleared = true;
        }
    })?;
    if cleared {
        choices_changed(app, &updated);
    }
    Ok(())
}

/// One of the four windows' toggle (on the window or in Settings): its choice until that window closes (a Visible one
/// also until a call starts or ends, CA-A4), except a choice that is the default now ([`share::choice_to_keep`]), which
/// isn't kept. The pill's and
/// the main window's only with `ca_privacy_v2` (they have no toggle before it). Showing the main window ends a timed hide
/// made before too.
pub fn set_shown_in_shares(app: &AppHandle, which: share::Pinned, shown: bool) -> crate::error::AppResult<()> {
    if !toggle_offered(which, privacy_v2(app)) {
        return Err(crate::error::AppError::msg("This window has no screen-share toggle yet."));
    }
    let private = choice_now(app).private;
    app.state::<Privacy>().set_own(which, share::choice_to_keep(which, shown, in_call_now(app), private));
    if which == share::Pinned::Main && shown {
        let state = app.state::<crate::AppState>();
        if state.settings_with(|s| s.main_share_hide.is_some()) {
            let updated = state.update_settings(|s| s.main_share_hide = None)?;
            let _ = app.emit("settings:changed", &updated);
        }
    }
    apply_all(app);
    crate::actions::emit_status(app);
    Ok(())
}

/// Whether a window offers its own screen-share toggle (pure): the card, the captions and the call window always; the
/// pill and the main window with `ca_privacy_v2`.
pub fn toggle_offered(which: share::Pinned, v2: bool) -> bool {
    v2 || matches!(which, share::Pinned::Card | share::Pinned::Captions | share::Pinned::Call)
}

/// How far hiding a window goes on this computer now, from what EchoLedger detects and measured ([`share::Reach`]): a
/// Remote Desktop session (Windows), and the last Share Check on this system and app version.
pub fn reach_now<R: Runtime>(app: &AppHandle<R>) -> share::Reach {
    #[cfg(windows)]
    let remote = {
        use win::Affinity;
        win::System.remote_session()
    };
    #[cfg(not(windows))]
    let remote = false;
    let last = app.try_state::<crate::AppState>().and_then(|s| check::last_check_passed(&s.data_dir));
    share::reach(cfg!(any(windows, target_os = "macos")), remote, cfg!(target_os = "macos"), last)
}

/// Every second: a call, a recording or Live Assist that starts or ends moves the four windows' default, so every flag
/// is set again then (and the windows' toggles and lines hear of it); once the change has held for [`CALL_SETTLE`], the
/// Visible choices go (with `ca_privacy_v2`).
pub fn spawn_call_watch(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        loop {
            tokio::time::sleep(CALL_WATCH_TICK).await;
            calls_changed(&app);
            let Some(privacy) = app.try_state::<Privacy>() else { continue };
            if let Some(changed) = privacy.call_settled(Instant::now())
                && privacy_v2(&app)
                && privacy.forget_visible_own(changed)
            {
                apply_all(&app);
                crate::actions::emit_status(&app);
            }
        }
    });
}

/// How often [`spawn_call_watch`] looks.
pub const CALL_WATCH_TICK: Duration = Duration::from_secs(1);
/// How long a call's start or end holds before the Visible choices go (a meeting detection that blinks never resets them).
pub const CALL_SETTLE: Duration = Duration::from_secs(3);

/// Whether a call's change noted at `changed_at` has held long enough at `now` (pure).
pub fn settle_due(changed_at: Option<Instant>, now: Instant) -> bool {
    changed_at.is_some_and(|at| now.saturating_duration_since(at) >= CALL_SETTLE)
}

/// A call, a recording or Live Assist may have started or ended: when it did, every flag follows at once (the
/// recording's start calls this itself, so its windows are hidden as they come; the watch looks every second). One
/// change is one reset, whoever saw it first.
pub fn calls_changed<R: Runtime>(app: &AppHandle<R>) {
    let Some(privacy) = app.try_state::<Privacy>() else { return };
    let in_call = in_call_now(app);
    if !privacy.note_in_call(in_call, Instant::now()) {
        return;
    }
    // A call starts with the account's switch as it is now, and keeps it until it ends (V23-11).
    let account = app.try_state::<crate::AppState>().is_none_or(|s| s.settings_with(|s| s.hide_from_sharing != ShareHiding::Off));
    privacy.note_call_private(in_call.then_some(account));
    // The call window may stay open from one call to the next: shown in the last one, it is private again at once.
    privacy.forget_shown(share::Pinned::Call);
    apply_all(app);
    if let Some(app) = (app as &dyn std::any::Any).downcast_ref::<AppHandle>() {
        crate::actions::emit_status(app);
    }
}

/// A call's recording starts: the call window, which may still be open from the one before, is private again, also where
/// the meeting itself went on in between (then [`calls_changed`] saw no change). As the answer card's, a choice to show
/// it is for one call.
pub fn call_window_private_again<R: Runtime>(app: &AppHandle<R>) {
    if app.try_state::<Privacy>().is_some_and(|privacy| privacy.forget_shown(share::Pinned::Call)) {
        apply_all(app);
    }
}

/// `ca_privacy_v2` as the server says it now (`ui_flags::announce`): every flag follows at once, the windows hear of it
/// (`privacy:changed`), and a captions place saved before grows by their line once, so its lines keep their room.
pub fn flag_changed<R: Runtime>(app: &AppHandle<R>, on: bool) {
    let Some(privacy) = app.try_state::<Privacy>() else { return };
    if privacy.v2_seen.swap(on, Ordering::SeqCst) == on {
        return;
    }
    // Off this call's path (the status update that announced the flag): every flag is set on its own task.
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let mut turned_on = false;
        if let Some(state) = app.try_state::<crate::AppState>() {
            let settings = if on {
                // V23-11: "Private during calls" on once for someone whose live words were shown, and they are told.
                // With the account's choices kept (call_rules), the account's answer decides it (`call_prefs::follow`),
                // so a second device never does it again; without them, this computer alone.
                let local_only = !crate::call_rules::flag_on(&state);
                state
                    .update_settings(|s| {
                        grow_caption_place(s);
                        if local_only {
                            turned_on = share::migrate_private_calls(s, None);
                        }
                    })
                    .unwrap_or_else(|_| state.settings())
            } else {
                state.settings()
            };
            resize_open_captions(&app, &settings);
        }
        apply_all(&app);
        if turned_on && let Some(app) = (&app as &dyn std::any::Any).downcast_ref::<AppHandle>() {
            // The account's switch follows (a sync would turn it back otherwise), and the window says so once.
            crate::call_prefs::queue(app, crate::call_prefs::HIDE_LIVE_WORDS, serde_json::Value::Bool(true));
            crate::call_prefs::queue(app, crate::call_prefs::PRIVATE_CALLS_MIGRATED, serde_json::Value::Bool(true));
            let _ = app.emit("settings:changed", &app.state::<crate::AppState>().settings());
            crate::actions::emit_status(app);
        }
    });
}

/// The captions on the screen take the size the flag gives them now: the place the person saved (grown by the line once),
/// else the size of their lines, with the line's room only while the flag is on.
fn resize_open_captions<R: Runtime>(app: &AppHandle<R>, settings: &Settings) {
    // Small by default (RD-1), the captions keep their S, M, L or dragged size.
    if crate::overlay::floating::on(crate::overlay::OVERLAY) {
        return;
    }
    let Some(window) = app.get_webview_window(crate::overlay::OVERLAY) else { return };
    match settings.caption_place {
        Some(place) => {
            crate::overlay::resize(&window, (place.w, place.h));
        }
        None => crate::overlay::resize_captions(app, settings.caption_lines, &settings.caption_style, settings.overlay_corner, false),
    }
}

/// A captions place saved before `ca_privacy_v2` grows by the line once (pure on the settings).
pub fn grow_caption_place(settings: &mut Settings) {
    if settings.caption_place_share_line {
        return;
    }
    if let Some(place) = settings.caption_place.as_mut() {
        place.h += crate::overlay::geometry::CAPTIONS_SHARE_LINE_PX;
    }
    settings.caption_place_share_line = true;
}

/// How much taller the captions' window is for their line (only with `ca_privacy_v2`).
pub fn caption_line_px<R: Runtime>(app: &AppHandle<R>) -> f64 {
    if privacy_v2(app) { crate::overlay::geometry::CAPTIONS_SHARE_LINE_PX } else { 0.0 }
}

/// Runs `then` once EchoLedger isn't held off the screen for a whole-screen share any more (CA-A5: a notification waits
/// for the share's end, then shows); at once when it isn't. Gives up after [`HELD_AT_MOST`].
pub fn after_share<R: Runtime>(app: &AppHandle<R>, then: impl FnOnce() + Send + 'static) {
    if !notifications_held(app) {
        return then();
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let started = Instant::now();
        while notifications_held(&app) && started.elapsed() < HELD_AT_MOST {
            tokio::time::sleep(Duration::from_secs(1)).await;
        }
        // A Mac's notification can wait for its answer on the thread that shows it: never on the runtime's.
        let _ = tokio::task::spawn_blocking(then).await;
    });
}

/// How long a notification waits for a whole-screen share to end at most.
pub const HELD_AT_MOST: Duration = Duration::from_secs(3 * 60 * 60);

/// The one-time notice was closed.
pub fn dismiss_share_notice(app: &AppHandle) -> crate::error::AppResult<()> {
    app.state::<crate::AppState>().update_settings(|s| s.share_notice = false)?;
    crate::actions::emit_status(app);
    Ok(())
}

/// Ends the main window's hide by itself: at its time (by the wall clock, so a sleep never stretches it), or a few
/// seconds after the call is over.
pub fn spawn_main_hide_timer(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        loop {
            tokio::time::sleep(MAIN_HIDE_TICK).await;
            let hide = app.state::<crate::AppState>().settings_with(|s| s.main_share_hide);
            let over = lock(&app.state::<Privacy>().hide_timer).tick(hide.as_ref(), now_ms(), this_call_goes_on(&app));
            if over && let Some(hide) = hide {
                let _ = show_main_in_shares(&app, Some(hide));
            }
        }
    });
}

/// What one of the four windows' toggle and line show.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct WindowShareView {
    pub which: share::Pinned,
    /// The window is in screen shares by the person's choice or the default now.
    pub shown: bool,
    /// A call, a recording or Live Assist is on (the default hides the four windows).
    pub in_call: bool,
    /// The person made a choice on this window's toggle (until it closes or the call starts or ends); false: its default.
    pub chosen: bool,
    /// The window offers its own toggle ([`toggle_offered`]).
    pub toggle: bool,
    /// `ca_privacy_v2` is on: the line at the window's foot and its frame show (CA-A4); off, the windows look as before.
    pub v2: bool,
    /// What the system reads back now.
    pub state: share::WindowShare,
    /// The quiet line under the window ([`share::share_line`]).
    pub line: share::ShareLine,
    pub line_words: &'static str,
    pub badge: &'static str,
    pub switch_label: &'static str,
    /// Why it is private when the person didn't choose it there ([`share::share_reason`]): the account's switch (its
    /// line has Change, which opens Settings) or a screen picture being taken; none otherwise.
    pub reason: Option<share::ShareReason>,
    pub reason_words: Option<&'static str>,
    /// The account's "During calls, keep EchoLedger windows private" as it is set now (not the call's): the pages' honest
    /// lines say what it does (V23-11).
    pub account_private: bool,
}

/// The real state of one window's flag, read back from the system on the main thread (never call it there).
pub struct SystemFlag<R: Runtime> {
    pub app: AppHandle<R>,
}

impl<R: Runtime> share::ShareFlag for SystemFlag<R> {
    fn is_open(&self, label: &str) -> bool {
        self.app.get_webview_window(label).is_some()
    }

    /// Setting goes through [`apply_all`]; what the system answered then is kept (macOS) or in the watch (Windows).
    fn set_share_flag(&self, label: &str, _hidden: bool) -> bool {
        let Some(privacy) = self.app.try_state::<Privacy>() else { return false };
        if lock(&privacy.set_failed).contains(label) {
            return false;
        }
        !matches!(lock(&privacy.watch).last.get(label), Some(win::Readback::Mismatch { .. }))
    }

    fn read_share_flag(&self, label: &str) -> Option<share::Read> {
        let window = self.app.get_webview_window(label)?;
        let (tx, rx) = std::sync::mpsc::channel();
        let target = window.clone();
        window
            .run_on_main_thread(move || {
                let _ = tx.send(read_flag_here(&target));
            })
            .ok()?;
        rx.recv_timeout(Duration::from_secs(2)).ok().flatten()
    }
}

/// What the system says of a window in screen shares now, read on the main thread (never call it there; the smoke test).
pub fn read_flag<R: Runtime>(app: &AppHandle<R>, label: &str) -> Option<share::Read> {
    share::ShareFlag::read_share_flag(&SystemFlag { app: app.clone() }, label)
}

/// macOS: what the window server says of window `number` in screen capture, `kCGWindowSharingState` from
/// `CGWindowListCopyWindowInfo` (0 none, 1 read-only, 2 read-write); none when it does not list the window. The smoke
/// test holds every window to the capture policy by this (FIX-01).
#[cfg(target_os = "macos")]
pub fn window_server_sharing(number: i64) -> Option<u64> {
    use objc2_core_foundation::{CFDictionary, CFNumber, CFString, CFType};
    use objc2_core_graphics::{CGWindowListCopyWindowInfo, CGWindowListOption, kCGWindowNumber, kCGWindowSharingState};
    let id = u32::try_from(number).ok()?;
    let list = CGWindowListCopyWindowInfo(CGWindowListOption::OptionIncludingWindow, id)?;
    // SAFETY: the window-list keys are constants of CoreGraphics.
    let (number_key, sharing_key): (&CFString, &CFString) = unsafe { (kCGWindowNumber, kCGWindowSharingState) };
    let field = |dict: &CFDictionary, key: &CFString| -> Option<i64> {
        // SAFETY: the key is a CFString; the value, when present, is a CF object the dictionary keeps alive.
        let value = unsafe { dict.value((key as *const CFString).cast()) } as *const CFType;
        unsafe { value.as_ref() }.and_then(|v| v.downcast_ref::<CFNumber>()).and_then(CFNumber::as_i64)
    };
    (0..list.count()).find_map(|i| {
        // SAFETY: the index is in range; each value of this array is a CFDictionary the array keeps alive.
        let item = unsafe { list.value_at_index(i) } as *const CFType;
        let dict = unsafe { item.as_ref() }.and_then(|t| t.downcast_ref::<CFDictionary>())?;
        (field(dict, number_key) == Some(number)).then(|| field(dict, sharing_key)).flatten().and_then(|s| u64::try_from(s).ok())
    })
}


/// On the main thread: what the system says of this window in screen shares (macOS `NSWindow.sharingType` none is
/// hidden; Windows `GetWindowDisplayAffinity`: WDA_EXCLUDEFROMCAPTURE hidden, WDA_MONITOR a black box); none when the
/// system did not say.
fn read_flag_here<R: Runtime>(window: &WebviewWindow<R>) -> Option<share::Read> {
    #[cfg(target_os = "macos")]
    {
        use objc2_app_kit::{NSWindow, NSWindowSharingType};
        let pointer = window.ns_window().ok()?;
        // SAFETY: Tauri hands out the window's own NSWindow, alive while `window` is, on the main thread here.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        Some(if ns_window.sharingType() == NSWindowSharingType::None { share::Read::Hidden } else { share::Read::Shown })
    }
    #[cfg(windows)]
    {
        use win::Affinity;
        let hwnd = window.hwnd().ok()?.0 as isize;
        win::System.get(hwnd).map(|a| match a {
            win::WDA_NONE => share::Read::Shown,
            win::WDA_MONITOR => share::Read::BlackBox,
            _ => share::Read::Hidden,
        })
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = window;
        None
    }
}

/// The state and the line of the window `label`, which follows `which`'s choice: its flag is set and read back.
async fn read_back<R: Runtime>(app: &AppHandle<R>, which: share::Pinned, label: &'static str) -> (share::WindowShare, share::ShareLine) {
    let choice = choice_now(app);
    let shown = choice.shown(which);
    let wanted_hidden = wanted_for(app, label).unwrap_or(!shown);
    let flag = SystemFlag { app: app.clone() };
    let state = tauri::async_runtime::spawn_blocking(move || share::apply(&flag, label, wanted_hidden))
        .await
        .unwrap_or(if wanted_hidden { share::WindowShare::CouldNotHide } else { share::WindowShare::Shown });
    // Off the screen for a whole-screen share (or the person's Hide EchoLedger windows): in no share now.
    let stepped_away = app.try_state::<Privacy>().is_some_and(|p| {
        let reasons = p.reasons();
        !reasons.is_empty() && away(kind_for(label), &reasons, &choice, asked_for(label, p.main_asked()))
    });
    // The switch and the line from the same value: a window the person shows says Visible, even while screen moments'
    // shield keeps it out of a whole-screen capture for a moment.
    let line = if shown { share::ShareLine::Visible } else { share::share_line(state, reach_now(app), stepped_away) };
    (state, line)
}

/// The call window and its small bar in screen shares now: whether the person shows them, and the one line for both,
/// that of the window of which more must be said.
pub async fn call_window_share<R: Runtime>(app: &AppHandle<R>) -> (bool, share::ShareLine) {
    let which = share::Pinned::Call;
    let mut line = share::ShareLine::Private;
    for label in crate::overlay::call::WINDOWS {
        line = line.max(read_back(app, which, label).await.1);
    }
    (choice_now(app).shown(which), line)
}

/// Whether only its own switch can bring the call window into screen shares from here on ([`share::Pinned::stays_private`]).
/// What must never be seen there, such as the lowest price, is on its page only then: a window that stays open from one
/// call to the next is shown at once when that one starts with the account's switch off, before a page could clear it.
pub fn call_window_stays_private<R: Runtime>(app: &AppHandle<R>) -> bool {
    let which = share::Pinned::Call;
    let (Some(privacy), Some(state)) = (app.try_state::<Privacy>(), app.try_state::<crate::AppState>()) else { return false };
    let account = state.settings_with(|s| s.hide_from_sharing != ShareHiding::Off);
    let choice = choice_now(app);
    which.stays_private(privacy.own_choice(which), choice.in_call, choice.private, account)
}

/// The badge of the card or the captions now (asynchronous: the system is asked on the main thread).
pub async fn window_share_now<R: Runtime>(app: &AppHandle<R>, which: share::Pinned) -> WindowShareView {
    let choice = choice_now(app);
    let shown = choice.shown(which);
    let (state, line) = read_back(app, which, which.label()).await;
    let chosen = app.try_state::<Privacy>().is_some_and(|p| p.own_choice(which).is_some());
    let v2 = privacy_v2(app);
    let toggle = toggle_offered(which, v2);
    let shielded = app.try_state::<crate::AppState>().is_some_and(|s| s.screens.own_hidden());
    let reason = share::share_reason(v2, shielded, shown, chosen, choice.in_call, choice.private);
    WindowShareView {
        which,
        shown,
        in_call: choice.in_call,
        chosen,
        toggle,
        v2,
        state,
        line,
        line_words: line.words(),
        badge: state.badge(),
        switch_label: which.switch_label(shown),
        reason,
        reason_words: reason.map(share::ShareReason::words),
        account_private: app.try_state::<crate::AppState>().is_none_or(|s| s.settings_with(|s| s.hide_from_sharing != ShareHiding::Off)),
    }
}

/// "Show EchoLedger windows" (the tray, Settings): "Hide EchoLedger windows" ends; during a whole-screen share the
/// safety net lets go at its next look. While the sharing bar is on screen it is not offered (the tray and Settings say
/// the windows come back when the screen share ends), since the next look would take them off again.
pub fn show_windows(app: &AppHandle) {
    let Some(privacy) = app.try_state::<Privacy>() else { return };
    if privacy.hidden_for(HideReason::Person) {
        set_hidden(app, HideReason::Person, false);
    }
    if privacy.hidden_for(HideReason::Share) {
        privacy.release_share();
    }
}

/// "Hide EchoLedger windows" (the shortcut): off the screen, and back on the next press.
pub fn toggle_hide_all(app: &AppHandle) {
    let on = !app.state::<Privacy>().hidden_for(HideReason::Person);
    set_hidden(app, HideReason::Person, on);
}

/// Takes EchoLedger's windows off the screen for `reason` ([`away`] says which), or brings them back once nothing
/// keeps them off. The floating windows' pages stop drawing first (`privacy:conceal`), then each window is ordered out
/// without closing (nothing is lost, and the app stays in the Dock, the menu bar, the tray and every window list).
/// Every change of a hide reason comes here (the shortcut, the tray, Settings, an open by the person, the safety net), so
/// the tray's line and the pages follow it at once.
pub fn set_hidden(app: &AppHandle, reason: HideReason, on: bool) {
    let privacy = app.state::<Privacy>();
    if privacy.set_hidden(reason, on) {
        let _ = app.emit("privacy:conceal", privacy.concealed());
        // Going off the screen: a call's notification still waiting for a click goes too (best effort), so its name is
        // not left on the shared screen.
        if privacy.concealed() {
            crate::after_call_card::withdraw_waiting(app);
        }
    }
    reconcile(app);
    let _ = app.emit("privacy:changed", ());
    crate::actions::emit_status(app);
}

/// The person opened the main window: the tray's Open, the app opened again (Dock, Finder, Launchpad, Spotlight), a
/// second launch, a clicked notification, all through `lifecycle::show_main`. "Hide EchoLedger windows" ends; during a
/// whole-screen share the main window is shown anyway with a line saying it may be in the screen share, and the floating
/// windows stay off.
pub fn opened_by_person(app: &AppHandle) {
    let Some(privacy) = app.try_state::<Privacy>() else { return };
    let opened = privacy.person_opened();
    if opened.end_person_hide {
        set_hidden(app, HideReason::Person, false);
    } else if opened.during_share {
        reconcile(app);
        let _ = app.emit("privacy:changed", ());
        crate::actions::emit_status(app);
    }
}

/// Whether the main window may come on screen now (`lifecycle::reveal_main`): an automatic reveal (a rebuilt window's
/// page drawing) never brings it back while windows are kept off, and a quiet open stays off while a reason keeps the
/// main window off, even when the person opened it earlier in the share.
pub fn may_show_main<R: Runtime>(app: &AppHandle<R>, quiet: bool) -> bool {
    let Some(privacy) = app.try_state::<Privacy>() else { return true };
    privacy.may_show_main(&choice_now(app), quiet)
}

/// Whether a reason keeps a window off the screen now, without counting it as put away: a window about to be shown on a
/// person's ask (a recording's own window brought to the front) is asked this on the main thread, as [`reconcile`] is.
pub fn off_now<R: Runtime>(app: &AppHandle<R>, label: &str) -> bool {
    app.try_state::<Privacy>().is_some_and(|privacy| privacy.off_now(label, &choice_now(app)))
}

/// A floating window that left the screen with nothing in it (a Mac: `overlay::macos::see_through`) has something drawn
/// in it again: whether a reason keeps its kind off the screen now (on the main thread, as [`reconcile`]). If one does,
/// it counts as put away, so the reconcile that ends the reason brings it back with the rest.
#[cfg(target_os = "macos")]
pub fn keeps_off<R: Runtime>(app: &AppHandle<R>, label: &str) -> bool {
    app.try_state::<Privacy>().is_some_and(|privacy| privacy.keeps_off(label, &choice_now(app)))
}

/// Puts every window where the reasons want it, on the main thread: there a window's state is read without a round trip
/// (no lock is ever held across one) and two changes never cross. A window that must be off and is on screen is ordered
/// out; one the service took off and that may come back is ordered in.
pub fn reconcile<R: Runtime>(app: &AppHandle<R>) {
    let handle = app.clone();
    let _ = app.run_on_main_thread(move || {
        let Some(privacy) = handle.try_state::<Privacy>() else { return };
        let choice = choice_now(&handle);
        for (label, kind) in privacy.registered() {
            let Some(window) = handle.get_webview_window(&label) else { continue };
            let (off, taken) = (privacy.off_now(&label, &choice), lock(&privacy.put_away).contains(&label));
            if off && !taken && window.is_visible().unwrap_or(false) {
                put_away(&window, true);
                lock(&privacy.put_away).insert(label);
            } else if !off && taken && reveals_itself(kind) {
                // The card and the captions come back only through the gate: flag set, read back, reasons read again.
                gate(&handle, &window, true, &Pass::default());
            } else if !off && taken {
                put_away(&window, false);
                lock(&privacy.put_away).remove(&label);
            }
        }
    });
}

/// A window of the call whose page is gone (`gone`) stays off the screen, whatever else happens meanwhile, and comes back
/// through [`gate`] like the first time once a new page has drawn: its capture flag is set and read back before. On Windows
/// there is something to see in such a window: WebView2's own page of a mistake, or what a page that hangs showed last.
#[cfg_attr(not(windows), allow(dead_code))]
pub fn without_page<R: Runtime>(app: &AppHandle<R>, label: &str, gone: bool) {
    if app.try_state::<Privacy>().is_some_and(|privacy| privacy.note_without_page(label, gone)) {
        reconcile(app);
    }
}

/// A question the app asks in a window of its own (FIX-11: "Stop the recording and quit?"): hidden from screen shares
/// before it shows, whatever the settings, as a question about the person's recording is theirs alone, and kept so
/// while it is up (`seal_others` leaves it; [`question_closed`] when it goes). Set here, as every window's flag is (I-02).
#[cfg(target_os = "macos")]
pub fn hide_question<R: Runtime>(app: &AppHandle<R>, window: &objc2_app_kit::NSWindow) {
    if let Some(privacy) = app.try_state::<Privacy>() {
        privacy.question_open(window as *const objc2_app_kit::NSWindow as usize);
    }
    window.setSharingType(objc2_app_kit::NSWindowSharingType::None);
}

/// The question's window went.
#[cfg(target_os = "macos")]
pub fn question_closed<R: Runtime>(app: &AppHandle<R>, window: &objc2_app_kit::NSWindow) {
    if let Some(privacy) = app.try_state::<Privacy>() {
        privacy.question_closed(window as *const objc2_app_kit::NSWindow as usize);
    }
}

/// Whether the system windows' sealing sets this window's flag (pure): not one of EchoLedger's registered windows (the
/// service sets theirs), nor a question of the app's own that is up (hidden whatever the settings).
pub fn seals(window: usize, ours: &BTreeSet<usize>, questions: &BTreeSet<usize>) -> bool {
    !ours.contains(&window) && !questions.contains(&window)
}

/// macOS: every NSWindow of this process that is not one of EchoLedger's registered windows (made by the system, see
/// [`others_protected`]) gets the sharing type the floating windows have. Public NSApplication and NSWindow API only,
/// and only this process's windows. Run whenever the setting or the demo changes, and every few seconds by the safety
/// net's loop (the system makes these windows later, `TUINSWindow` once a page has loaded).
#[cfg(target_os = "macos")]
pub fn seal_others<R: Runtime>(app: &AppHandle<R>) {
    let handle = app.clone();
    let _ = app.run_on_main_thread(move || {
        use objc2::MainThreadMarker;
        use objc2_app_kit::{NSApplication, NSWindowSharingType};
        let (Some(privacy), Some(mtm)) = (handle.try_state::<Privacy>(), MainThreadMarker::new()) else { return };
        let ours: BTreeSet<usize> = privacy.registered().iter().filter_map(|(label, _)| handle.get_webview_window(label)?.ns_window().ok()).map(|p| p as usize).collect();
        let questions = privacy.questions();
        let protect = others_protected(&choice_now(&handle));
        let sharing = if protect { NSWindowSharingType::None } else { NSWindowSharingType::ReadOnly };
        let windows = NSApplication::sharedApplication(mtm).windows();
        for i in 0..windows.count() {
            let window = windows.objectAtIndex(i);
            if seals(objc2::rc::Retained::as_ptr(&window) as usize, &ours, &questions) && window.sharingType() != sharing {
                window.setSharingType(sharing);
            }
        }
    });
}

/// Orders a window out, or back in front without taking focus (overlays are never `show()`n: tao would focus them).
fn put_away<R: Runtime>(window: &WebviewWindow<R>, away: bool) {
    #[cfg(target_os = "macos")]
    crate::overlay::macos::order(window, !away);
    #[cfg(windows)]
    {
        use windows::Win32::Foundation::HWND;
        use windows::Win32::UI::WindowsAndMessaging::{SHOW_WINDOW_CMD, ShowWindow};
        if let Ok(hwnd) = window.hwnd() {
            let hwnd = hwnd.0 as isize;
            let _ = window.run_on_main_thread(move || {
                let _ = unsafe { ShowWindow(HWND(hwnd as *mut _), SHOW_WINDOW_CMD(show_command(away))) };
            });
        }
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = if away { window.hide() } else { window.show() };
    }
}

/// Windows: every 5 s each visible window's flag is read back against what EchoLedger set. The windows are looked up on
/// the main thread when the check runs (where they are built and destroyed), so a window that went meanwhile is not
/// read. A flag that changed is logged (which window and what was read, never what it shows) and left as it is. Waking
/// from sleep and a display change are EchoLedger's own lifecycle points: there every flag is set again first.
#[cfg(windows)]
pub fn spawn_recheck(app: AppHandle) {
    tauri::async_runtime::spawn(async move {
        let mut points = Points::default();
        loop {
            tokio::time::sleep(win::RECHECK_EVERY).await;
            // Woken from sleep, or the displays changed: EchoLedger sets every flag again before anything is read back,
            // so the system dropping a flag there never reads as a change by something else.
            let reader = app.clone();
            let shown = tokio::task::spawn_blocking(move || displays(&reader)).await.ok().flatten();
            if let Some(point) = points.tick(SystemTime::now(), win::RECHECK_EVERY, shown) {
                at_point(&app, point);
                continue;
            }
            let (tx, rx) = std::sync::mpsc::channel();
            let checker = app.clone();
            let _ = app.run_on_main_thread(move || {
                let privacy = checker.state::<Privacy>();
                let watched: Vec<win::Watched> = privacy
                    .registered()
                    .into_iter()
                    .filter_map(|(label, _)| {
                        let window = checker.get_webview_window(&label)?;
                        if !window.is_visible().unwrap_or(false) {
                            return None;
                        }
                        Some(win::Watched { label, hwnd: window.hwnd().ok()?.0 as isize })
                    })
                    .collect();
                let changed = lock(&privacy.watch).tick(&win::System, &watched);
                // A menu, tooltip or dialog that a hidden window opened since its flag was set gets the same flag.
                {
                    use win::Affinity;
                    let (all, pid) = win::System.top_levels();
                    let ours = own_hwnds(&checker);
                    for w in &watched {
                        if let Some(wanted) = lock(&privacy.watch).applied_to(&w.label).filter(|a| *a != win::WDA_NONE) {
                            let _ = win::apply_owned(&win::System, &all, pid, w.hwnd, wanted, &ours);
                        }
                    }
                }
                let _ = tx.send(changed);
            });
            let changed = tokio::task::spawn_blocking(move || rx.recv_timeout(Duration::from_secs(2)).unwrap_or_default()).await.unwrap_or_default();
            if !changed.is_empty() {
                let state = app.state::<crate::AppState>();
                for c in &changed {
                    diag::log(&state.data_dir, &c.line());
                }
                check::report_mismatch(&app);
                let _ = app.emit("privacy:changed", ());
                crate::actions::emit_status(&app);
            }
        }
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    /// The choices during a call with the main window hidden or not, the pill, the card and the captions at their default
    /// (hidden).
    fn choice(hiding: ShareHiding, main_hidden: bool) -> Choice {
        Choice { hiding, demo: false, in_call: true, private: true, main_hidden, show_pill: false, show_card: false, show_captions: false, call: None, page: false }
    }

    /// A privacy service with the four windows' own choices (in `Pinned::ALL`'s order: main, pill, captions, card).
    fn chosen(own: [Option<bool>; 4]) -> Privacy {
        let privacy = Privacy::new();
        for (which, keep) in share::Pinned::ALL.into_iter().zip(own) {
            privacy.set_own(which, keep);
        }
        privacy
    }

    #[test]
    fn every_window_echoledger_builds_is_registered_with_its_kind() {
        let privacy = Privacy::new();
        for label in crate::lifecycle::LABELS {
            assert!(privacy.kind_of(label).is_some(), "{label} is not registered");
        }
        assert_eq!(privacy.kind_of(crate::translate::WINDOW), Some(Kind::Floating), "Live Translate");
        assert_eq!(privacy.kind_of(ASSIST), Some(Kind::Card), "the Assist card, before it exists");
        assert_eq!(privacy.kind_of(crate::overlay::OVERLAY), Some(Kind::Captions));
        assert_eq!(privacy.kind_of(crate::lifecycle::MAIN), Some(Kind::Main));
        for label in crate::overlay::WINDOWS {
            let kind = match label {
                ASSIST => Kind::Card,
                crate::overlay::OVERLAY => Kind::Captions,
                crate::overlay::PILL => Kind::Pill,
                crate::overlay::REVIEW => Kind::Controls,
                crate::overlay::DICTATION => Kind::Dictation,
                crate::overlay::MIC_PROMPT => Kind::Floating,
                other => panic!("{other} has no kind here"),
            };
            assert_eq!(privacy.kind_of(label), Some(kind), "{label}");
            assert_eq!(kind_for(label), kind, "{label} is built with its kind");
        }
        assert_eq!(crate::overlay::call::WINDOWS.map(kind_for), [Kind::Call; 2], "the call window and its small bar");
        assert_eq!(kind_for("notes"), Kind::Floating, "a window added later");
        // A window added later registers itself.
        privacy.register("notes", Kind::Floating);
        assert_eq!(privacy.kind_of("notes"), Some(Kind::Floating));
    }

    #[test]
    fn the_setting_decides_live_translate_and_the_toggles_decide_the_four_windows() {
        use ShareHiding::*;
        for (hiding, floating) in [(All, true), (Floating, true), (Off, false)] {
            let c = choice(hiding, false);
            assert_eq!(protected(Kind::Floating, &c), floating, "{hiding:?}");
            assert!(!protected(Kind::Main, &c), "{hiding:?}: the main window shown");
            assert!(protected(Kind::Main, &choice(hiding, true)), "{hiding:?}: the main window hidden");
            assert!(protected(Kind::Pill, &c) && protected(Kind::Card, &c) && protected(Kind::Captions, &c), "{hiding:?}: the pill, the card and the captions follow their toggles, not the setting");
            assert!(protected(Kind::Test, &c), "the test window is always protected");
            assert!(!protected(Kind::Control, &c), "the control never is");
            assert!(!protected(Kind::Controls, &c) && !protected(Kind::Controls, &choice(hiding, true)), "{hiding:?}: the after-call card is always shown");
            assert!(!protected(Kind::Dictation, &c) && !protected(Kind::Dictation, &choice(hiding, true)), "{hiding:?}: the dictation box is always shown");
        }
        let shown = Choice { show_pill: true, show_card: true, show_captions: true, ..choice(All, false) };
        assert!(!protected(Kind::Pill, &shown) && !protected(Kind::Card, &shown) && !protected(Kind::Captions, &shown), "each shown by its toggle");
        let demo = Choice { demo: true, ..choice(All, true) };
        assert!(!protected(Kind::Floating, &demo), "the demo shows the other floating windows");
        assert!(protected(Kind::Main, &demo), "the demo never shows a hidden main window");
        assert!(protected(Kind::Pill, &demo) && protected(Kind::Card, &demo) && protected(Kind::Captions, &demo), "the demo never shows the pill, the card or the captions");
        assert!(protected(Kind::Test, &demo), "even during a demo the Share Check measures the flag");
    }

    #[test]
    fn during_a_call_every_toggled_window_is_hidden_by_default_and_outside_one_the_main_window_is_shown() {
        let privacy = Privacy::new();
        let (settings, now, ms) = (Settings::default(), Instant::now(), 0);
        for label in [crate::lifecycle::MAIN, crate::overlay::PILL, crate::overlay::OVERLAY, ASSIST] {
            assert_eq!(privacy.wants(label, &settings, now, ms, true, true), Some(true), "{}: hidden during a call", window_name(label));
        }
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &settings, now, ms, false, true), Some(false), "outside a call the main window is shown");
        for label in [crate::overlay::PILL, crate::overlay::OVERLAY, ASSIST] {
            assert_eq!(privacy.wants(label, &settings, now, ms, false, true), Some(true), "{} belongs to calls: hidden by default", window_name(label));
        }
        // The after-call card and the dictation box are always shown; Live Translate follows its setting (hidden).
        for in_call in [false, true] {
            assert_eq!(privacy.wants(crate::overlay::REVIEW, &settings, now, ms, in_call, true), Some(false));
            assert_eq!(privacy.wants(crate::overlay::DICTATION, &settings, now, ms, in_call, true), Some(false));
            assert_eq!(privacy.wants(crate::translate::WINDOW, &settings, now, ms, in_call, true), Some(true));
        }
    }

    #[test]
    fn a_window_s_own_choice_wins_until_it_closes_or_the_call_starts_or_ends() {
        let (now, ms, settings) = (Instant::now(), 0, Settings::default());
        // Shown on purpose: each of the four, during a call and outside one.
        let shown = chosen([Some(true); 4]);
        for in_call in [false, true] {
            for label in [crate::lifecycle::MAIN, crate::overlay::PILL, crate::overlay::OVERLAY, ASSIST] {
                assert_eq!(shown.wants(label, &settings, now, ms, in_call, true), Some(false), "{label} in_call {in_call}");
            }
        }
        // Each on its own.
        let card_only = chosen([None, None, None, Some(true)]);
        assert_eq!(card_only.wants(ASSIST, &settings, now, ms, true, true), Some(false));
        assert_eq!(card_only.wants(crate::overlay::OVERLAY, &settings, now, ms, true, true), Some(true), "the card's toggle is not the captions'");
        assert_eq!(card_only.wants(crate::overlay::PILL, &settings, now, ms, true, true), Some(true));
        // The main window hidden on purpose outside a call.
        assert_eq!(chosen([Some(false), None, None, None]).wants(crate::lifecycle::MAIN, &settings, now, ms, false, true), Some(true));
        // A choice goes with its window, and every Visible choice when a call starts or ends: the next call is private again.
        assert!(card_only.forget_own(share::Pinned::Card) && !card_only.forget_own(share::Pinned::Card));
        assert_eq!(card_only.wants(ASSIST, &settings, now, ms, true, true), Some(true));
        assert!(shown.forget_visible_own(Instant::now()) && !shown.forget_visible_own(Instant::now()));
        for label in [crate::lifecycle::MAIN, crate::overlay::PILL, crate::overlay::OVERLAY, ASSIST] {
            assert_eq!(shown.wants(label, &settings, now, ms, true, true), Some(true), "{label}: private again");
        }
        let gone = body_of(include_str!("mod.rs"), "pub fn destroyed<");
        assert!(gone.contains("share::Pinned::of_label(label)") && gone.contains("privacy.forget_own(which)"));
        assert!(include_str!("../settings.rs").contains("pub main_share_hide") && !include_str!("../settings.rs").contains("share_shown"), "never saved");
        // A timed hide made before is honoured until it ends.
        let t = chrono::Local::now();
        let timed = Settings { main_share_hide: Some(share::hide_until(share::HideFor::Minutes15, t, false).unwrap()), ..Settings::default() };
        let privacy = Privacy::new();
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &timed, now, t.timestamp_millis(), false, true), Some(true));
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &timed, now, t.timestamp_millis() + 16 * 60_000, false, true), Some(false));
        // The demo never shows any of the four.
        privacy.set_demo(Some(Demo::starting(now, SystemTime::now(), DEMO)));
        for label in [crate::lifecycle::MAIN, crate::overlay::PILL, crate::overlay::OVERLAY, ASSIST] {
            assert_eq!(privacy.wants(label, &settings, now, ms, true, true), Some(true), "{label}");
        }
        // V23-11: the account's "During calls, keep EchoLedger windows private" off when the call started shows all four;
        // a call that started with it on keeps them private whatever arrives later.
        let off = Settings { hide_from_sharing: ShareHiding::Off, ..Settings::default() };
        for label in [crate::lifecycle::MAIN, crate::overlay::PILL, crate::overlay::OVERLAY, ASSIST] {
            assert_eq!(privacy.wants(label, &off, now, ms, true, true), Some(false), "{label}");
        }
        privacy.note_call_private(Some(true));
        for label in [crate::lifecycle::MAIN, crate::overlay::PILL, crate::overlay::OVERLAY, ASSIST] {
            assert_eq!(privacy.wants(label, &off, now, ms, true, true), Some(true), "{label}: the switch as the call started");
        }
        // Without the flag the switch is Live Translate's alone, as before.
        assert_eq!(privacy.wants(ASSIST, &off, now, ms, true, false), Some(true));
        // The toggle keeps a choice only when it isn't the default now.
        let toggle = body_of(include_str!("mod.rs"), "pub fn set_shown_in_shares(");
        assert!(toggle.contains("set_own(which, share::choice_to_keep(which, shown, in_call_now(app), private))"));
    }

    #[test]
    fn a_call_s_change_resets_once_only_visible_choices_and_only_once_it_held() {
        let privacy = Privacy::new();
        let t = Instant::now();
        // The recording's start and the watch both look: one change, one reset.
        assert!(privacy.note_in_call(true, t));
        assert!(!privacy.note_in_call(true, t + Duration::from_secs(1)), "the watch sees no second change");
        // Visible choices made before the change go once it has held; a choice to hide never goes by itself, and a Visible
        // choice made since the change (in the new call) stays.
        let before = t - Duration::from_secs(5);
        privacy.set_own_at(share::Pinned::Card, Some(true), before);
        privacy.set_own_at(share::Pinned::Main, Some(false), before);
        privacy.set_own_at(share::Pinned::Captions, Some(true), t + Duration::from_secs(1));
        assert_eq!(privacy.call_settled(t + Duration::from_secs(2)), None, "not yet: a blink of meeting detection");
        assert_eq!(privacy.call_settled(t + CALL_SETTLE), Some(t), "held: taken once");
        assert_eq!(privacy.call_settled(t + CALL_SETTLE * 2), None);
        assert!(privacy.forget_visible_own(t));
        assert_eq!(privacy.own_choices(), [Some(false), None, Some(true), None], "the main window stays hidden, the captions shown since stay");
        // A blink (on, off, on within the settle time) leaves a Visible choice made meanwhile alone until it holds.
        privacy.set_own(share::Pinned::Card, Some(true));
        let later = t + Duration::from_secs(10);
        assert!(privacy.note_in_call(false, later) && privacy.note_in_call(true, later + Duration::from_secs(1)));
        assert_eq!(privacy.call_settled(later + Duration::from_secs(2)), None);
        assert!(settle_due(Some(later), later + CALL_SETTLE) && !settle_due(None, later));
        // Only with the flag (the watch checks it), and the recording's start goes through the same note.
        let watch = body_of(include_str!("mod.rs"), "pub fn spawn_call_watch(");
        assert!(watch.contains("if let Some(changed) = privacy.call_settled(Instant::now())") && watch.contains("privacy.forget_visible_own(changed)"));
        let calls = body_of(include_str!("mod.rs"), "pub fn calls_changed<");
        assert!(calls.contains("if !privacy.note_in_call(in_call, Instant::now())"));
    }

    #[test]
    fn notifications_wait_only_while_the_flag_holds_everything_off_for_a_share() {
        assert!(holds_notifications(true, true));
        assert!(!holds_notifications(false, true), "without ca_privacy_v2, as before");
        assert!(!holds_notifications(true, false), "no whole-screen share holds EchoLedger off");
        // They wait and show afterwards (the notifications' unless their account signed out meanwhile) and the
        // after-call card's.
        let notify = include_str!("../notifications.rs");
        assert!(notify.contains("crate::privacy::after_share(app, move || held.release());"));
        assert!(include_str!("../after_call_card.rs").contains("crate::privacy::after_share(&self.app, then);"));
        let wait = body_of(include_str!("mod.rs"), "pub fn after_share<");
        assert!(wait.contains("while notifications_held(&app) && started.elapsed() < HELD_AT_MOST"));
    }

    #[test]
    fn the_flag_applies_at_once_and_a_saved_captions_place_grows_by_the_line_once() {
        let mut s = Settings { caption_place: Some(crate::overlay::place::WindowPlace { x: 10, y: 20, w: 460.0, h: 146.0 }), ..Settings::default() };
        grow_caption_place(&mut s);
        assert_eq!(s.caption_place.map(|p| p.h), Some(164.0));
        grow_caption_place(&mut s);
        assert_eq!(s.caption_place.map(|p| p.h), Some(164.0), "once");
        let mut none = Settings::default();
        grow_caption_place(&mut none);
        assert!(none.caption_place.is_none() && none.caption_place_share_line, "a place saved later already holds it");
        let changed = body_of(include_str!("mod.rs"), "pub fn flag_changed<");
        assert!(changed.contains("if privacy.v2_seen.swap(on, Ordering::SeqCst) == on") && changed.contains("apply_all(&app);"));
        assert!(changed.contains("resize_open_captions(&app, &settings);"), "open captions take their new size at once");
        let resize = body_of(include_str!("mod.rs"), "fn resize_open_captions<");
        assert!(resize.contains("crate::overlay::resize_captions(app, settings.caption_lines, &settings.caption_style, settings.overlay_corner, false)"));
        assert!(include_str!("../ui_flags.rs").contains("crate::privacy::flag_changed(app, flags.is_on(\"ca_privacy_v2\"));"));
        // The tip shows once per session, whichever card window asks.
        let privacy = Privacy::new();
        assert!(privacy.share_tip_once("s1") && !privacy.share_tip_once("s1") && privacy.share_tip_once("s2"));
    }

    #[test]
    fn without_ca_privacy_v2_the_pill_and_the_main_window_keep_their_old_rule() {
        let (now, ms, settings) = (Instant::now(), 0, Settings::default());
        let privacy = Privacy::new();
        for in_call in [false, true] {
            assert_eq!(privacy.wants(crate::overlay::PILL, &settings, now, ms, in_call, false), Some(false), "the pill shown, as before");
            assert_eq!(privacy.wants(crate::lifecycle::MAIN, &settings, now, ms, in_call, false), Some(false), "the main window only by a timed hide");
            assert_eq!(privacy.wants(ASSIST, &settings, now, ms, in_call, false), Some(true), "the card private, as before");
            assert_eq!(privacy.wants(crate::overlay::OVERLAY, &settings, now, ms, in_call, false), Some(true));
        }
        // The card's and the captions' toggles work without the flag; the pill's and the main window's don't exist.
        assert!(toggle_offered(share::Pinned::Card, false) && toggle_offered(share::Pinned::Captions, false));
        assert!(!toggle_offered(share::Pinned::Pill, false) && !toggle_offered(share::Pinned::Main, false));
        assert!(share::Pinned::ALL.iter().all(|w| toggle_offered(*w, true)));
        let shown = chosen([None, None, Some(true), Some(true)]);
        assert_eq!(shown.wants(ASSIST, &settings, now, ms, true, false), Some(false));
        // The flag is the server's, the same name in the page's list.
        assert!(crate::ui_flags::KNOWN.contains(&"ca_privacy_v2"));
        assert!(include_str!("../../../src/v2/flags.ts").contains("\"ca_privacy_v2\""));
    }

    #[test]
    fn the_call_window_is_shown_by_its_own_toggle_alone_as_the_card_is() {
        let of = |own: [Option<bool>; 4], in_call, private| Choice::of(&Settings::default(), false, 0, in_call, private, own, true);
        let everything = [Some(true); 4];
        // Whatever the other windows' toggles say, the captions' among them: hidden, until its own shows it.
        for own in [[None; 4], everything] {
            assert!(protected(Kind::Call, &of(own, true, true).with_call(true, None)));
            assert!(!protected(Kind::Call, &of(own, true, true).with_call(true, Some(true))));
        }
        assert!(protected(Kind::Captions, &of([None; 4], true, true).with_call(true, Some(true))), "and its own shows nothing else");
        // The account's switch decides where the person chose nothing, as for the card.
        for (in_call, private) in [(true, true), (true, false), (false, true), (false, false)] {
            let c = of([None; 4], in_call, private).with_call(true, None);
            assert_eq!(protected(Kind::Call, &c), protected(Kind::Card, &c), "in a call {in_call}, private {private}");
            assert_eq!(c.shown(share::Pinned::Call), !protected(Kind::Call, &c));
        }
        // No such window (its switch is off): one that still goes away stays hidden, and it is no reason to step away.
        let none = of(everything, true, true).with_call(false, Some(true));
        assert!(none.call.is_none() && protected(Kind::Call, &none));
        assert_eq!(none, of(everything, true, true));
        let all_shown = Choice { hiding: ShareHiding::Off, ..none };
        assert!(!all_shown.any_floating_hidden() && all_shown.with_call(true, None).any_floating_hidden() && !all_shown.with_call(true, Some(true)).any_floating_hidden());
        let page = Choice { page: true, main_hidden: false, ..all_shown.with_call(true, Some(true)) };
        assert!(watch::allowed(&page, false, false) && !watch::allowed(&Choice { page: false, ..page }, false, false), "the page after a call is kept out, whatever else is shown");
        // It steps away for a whole-screen share while it is hidden, and stays where the person shows it.
        let share = BTreeSet::from([HideReason::Share]);
        assert!(away(Kind::Call, &share, &of([None; 4], true, true).with_call(true, None), false));
        assert!(!away(Kind::Call, &share, &of([None; 4], true, true).with_call(true, Some(true)), false));
        // Its choice is one for both windows, and goes with the last of them.
        let (call, bar) = (crate::overlay::call::CALL, crate::overlay::call::BAR);
        assert!(!own_ends(share::Pinned::Call, bar, [call, bar]) && !own_ends(share::Pinned::Call, call, [bar, "main"]));
        assert!(own_ends(share::Pinned::Call, call, [call, "main", "overlay"]));
        // Offered always, as the card's; no page can name it for another window.
        assert!(toggle_offered(share::Pinned::Call, false));
        assert!(serde_json::from_str::<share::Pinned>("\"call\"").is_err());
        let privacy = Privacy::new();
        privacy.set_own(share::Pinned::Call, Some(true));
        assert_eq!((privacy.own_choice(share::Pinned::Call), privacy.own_choices()), (Some(true), [None; 4]));
        // The next call starts private, whatever `ca_privacy_v2` says, and a choice to hide it outlives that.
        assert!(privacy.forget_shown(share::Pinned::Call) && !privacy.forget_shown(share::Pinned::Call));
        assert_eq!(privacy.own_choice(share::Pinned::Call), None);
        privacy.set_own(share::Pinned::Call, Some(false));
        assert!(!privacy.forget_shown(share::Pinned::Call));
        assert_eq!(privacy.own_choice(share::Pinned::Call), Some(false));
        let calls = body_of(include_str!("mod.rs"), "pub fn calls_changed<");
        assert!(calls.find("privacy.forget_shown(share::Pinned::Call);").unwrap() < calls.find("apply_all(app);").unwrap(), "before any flag is set for the new call");
        // What the page may put on itself goes by what the start of a call does: the account's switch as it is now.
        let account = "s.hide_from_sharing != ShareHiding::Off";
        let stays = body_of(include_str!("mod.rs"), "pub fn call_window_stays_private<");
        assert!(calls.contains(account) && stays.contains(account) && stays.contains("which.stays_private(privacy.own_choice(which), choice.in_call, choice.private, account)"));
        let gone = body_of(include_str!("mod.rs"), "pub fn destroyed<");
        assert!(gone.find("!(which == share::Pinned::Call && crate::overlay::call::stands())").unwrap() < gone.find("privacy.forget_own(which)").unwrap());
    }

    #[test]
    fn the_card_and_the_captions_come_on_screen_only_after_their_flag_held() {
        assert!(reveals_itself(Kind::Card) && reveals_itself(Kind::Captions) && reveals_itself(Kind::Call) && reveals_itself(Kind::Page));
        assert!(!reveals_itself(Kind::Floating) && !reveals_itself(Kind::Main));
        assert!(may_reveal(true, true), "hidden and held");
        assert!(!may_reveal(true, false), "hidden but the flag did not hold: stays off");
        assert!(may_reveal(false, false), "shown on purpose");
        // Built with visible(false); in the order: the flag set and read back, then the window on.
        let overlay = include_str!("../overlay/mod.rs");
        assert!(overlay.contains(".visible(!crate::privacy::reveals_itself(crate::privacy::kind_for(label)));"));
        let reveal = body_of(include_str!("mod.rs"), "fn gate<");
        let (wanted, run) = (reveal.find("let protect = wanted_for(&handle, target.label()).unwrap_or(true);").unwrap(), reveal.find("run_gate(").unwrap());
        assert!(wanted < run, "what it should be is read on the main thread, then the gate runs");
        let steps = body_of(include_str!("mod.rs"), "pub fn run_gate(");
        let (held, back, decide, on) = (
            steps.find("window.flag_held(protect)").unwrap(),
            steps.find("privacy.is_held_back(window.label())").unwrap(),
            steps.find("privacy.reveal_decision(").unwrap(),
            steps.find("window.put_away(off)").unwrap(),
        );
        assert!(held < back && back < decide && decide < on, "flag set and read back, held-back read now, the reasons read again, then on or off");
        // Every way back on screen for the card and the captions goes through the gate: reconcile too.
        let back = body_of(include_str!("mod.rs"), "pub fn reconcile<");
        let gate = back.find("gate(&handle, &window, true, &Pass::default())").expect("reconcile uses the gate");
        assert!(gate < back.rfind("put_away(&window, false)").unwrap(), "checked before the plain way back");
        assert!(back.contains("!off && taken && reveals_itself(kind)"));
        // apply_all sends every open card and captions through it (on screen: taken off if the flag stops holding; held
        // back: tried again), never the plain set.
        let all = body_of(include_str!("mod.rs"), "pub fn apply_all<");
        assert!(all.find("gate(app, &window, false, &pass)").unwrap() < all.find("enforce(app, &window, protect, &settings, &pass)").unwrap());
        assert!(all.contains("if reveals_itself(kind)"));
        let flag = body_of(include_str!("mod.rs"), "fn flag_held_here<");
        assert!(flag.contains("set_and_read_back(app, window.label()"), "Windows: set and read back");
        assert!(flag.contains("read_flag_here(window) == Some(wanted)"), "macOS: read back");
    }

    #[test]
    fn a_window_that_left_the_screen_empty_comes_back_only_when_nothing_keeps_its_kind_off() {
        // The Record? prompt's window left the screen with nothing in it (a Mac: overlay::macos::see_through); a prompt
        // is drawn in it again.
        let privacy = Privacy::new();
        privacy.register(crate::overlay::MIC_PROMPT, Kind::Floating);
        let choice = choice(ShareHiding::All, false);
        assert!(!privacy.keeps_off(crate::overlay::MIC_PROMPT, &choice), "nothing in the way: back on the screen");
        assert!(!lock(&privacy.put_away).contains(crate::overlay::MIC_PROMPT));
        // The person hid EchoLedger's windows meanwhile: it stays off, tracked, so the reconcile that ends the hide brings
        // it back with the rest.
        privacy.set_hidden(HideReason::Person, true);
        assert!(privacy.keeps_off(crate::overlay::MIC_PROMPT, &choice));
        assert!(lock(&privacy.put_away).contains(crate::overlay::MIC_PROMPT));
        // A window the service does not know is never kept off by it.
        assert!(!privacy.keeps_off("not-a-window", &choice));
        // The Mac's way back asks it on the main thread, after the window left the list of empty ones.
        let mac = body_of(include_str!("mod.rs"), "pub fn keeps_off<");
        assert!(mac.contains("privacy.keeps_off(label, &choice_now(app))"), "{mac}");
    }

    #[test]
    fn a_reason_that_comes_between_scheduling_and_showing_keeps_the_card_off() {
        let privacy = Privacy::new();
        let choice = choice(ShareHiding::All, false);
        // Scheduled with nothing keeping it off; before the main thread runs it, the person hides EchoLedger's windows.
        privacy.set_hidden(HideReason::Person, true);
        let reveal = privacy.reveal_decision(Kind::Card, &choice, true, true);
        assert_eq!(reveal, Reveal::StayAway);
        privacy.revealed(ASSIST, reveal);
        assert!(lock(&privacy.put_away).contains(ASSIST), "tracked, so reconcile brings it back through the gate");
        // A whole-screen share instead: the same.
        let privacy = Privacy::new();
        privacy.set_hidden(HideReason::Share, true);
        assert_eq!(privacy.reveal_decision(Kind::Captions, &choice, true, true), Reveal::StayAway);
        // Nothing in the way: on screen when the flag held, held back when it did not.
        let privacy = Privacy::new();
        assert_eq!(privacy.reveal_decision(Kind::Card, &choice, true, true), Reveal::Show);
        assert_eq!(privacy.reveal_decision(Kind::Card, &choice, true, false), Reveal::HeldBack);
        privacy.revealed(ASSIST, Reveal::HeldBack);
        assert_eq!(privacy.held_back(), [ASSIST.to_string()]);
        privacy.revealed(ASSIST, Reveal::Show);
        assert!(privacy.held_back().is_empty(), "the next try that holds brings it on");
        assert_eq!(held_back_line(ASSIST), crate::words::old_name_now("The Live Assist card couldn't be hidden from screen shares, so it stays off."));
        assert_eq!(held_back_line(crate::overlay::OVERLAY), "The captions couldn't be hidden from screen shares, so they stay off.");
    }

    #[test]
    fn a_card_on_screen_whose_flag_stops_holding_goes_off_and_the_person_is_told() {
        let privacy = Privacy::new();
        let choice = choice(ShareHiding::All, false);
        // The card is on screen; the person hid it again (or the computer woke) and the flag reads back wrong.
        let reveal = privacy.reveal_decision(Kind::Card, &choice, true, false);
        assert_eq!(reveal, Reveal::HeldBack);
        assert_eq!(gate_step(reveal, true, false), Some(true), "apply_all's check takes it off the screen");
        assert_eq!(gate_step(reveal, true, true), Some(true));
        privacy.revealed(ASSIST, reveal);
        assert_eq!(privacy.held_back(), [ASSIST.to_string()], "the tray and Settings say so, and the next point tries again");
        // The next try holds: it comes back on.
        let next = privacy.reveal_decision(Kind::Card, &choice, true, true);
        assert_eq!(gate_step(next, false, true), Some(false));
        privacy.revealed(ASSIST, next);
        assert!(privacy.held_back().is_empty());
        // A flag that holds leaves a window on screen as it is; the check of the windows on screen never brings one on.
        assert_eq!(gate_step(Reveal::Show, true, false), None);
        assert_eq!(gate_step(Reveal::Show, false, false), None);
        // A reason that comes instead: off, and the reason (not the flag) is what is said.
        privacy.revealed(ASSIST, Reveal::HeldBack);
        privacy.set_hidden(HideReason::Person, true);
        let away_now = privacy.reveal_decision(Kind::Card, &choice, true, false);
        assert_eq!(away_now, Reveal::StayAway);
        assert_eq!(gate_step(away_now, true, false), Some(true));
        privacy.revealed(ASSIST, away_now);
        assert!(privacy.held_back().is_empty(), "StayAway clears the held-back line");
    }

    /// A window as the gate sees it, with a flag that holds or not.
    struct FakeWindow {
        label: &'static str,
        on_screen: bool,
        holds: bool,
        sets: usize,
    }

    impl GateWindow for FakeWindow {
        fn label(&self) -> &str {
            self.label
        }
        fn visible(&self) -> bool {
            self.on_screen
        }
        fn flag_held(&mut self, _protect: bool) -> bool {
            self.sets += 1;
            self.holds
        }
        fn put_away(&mut self, off: bool) {
            self.on_screen = !off;
        }
    }

    #[test]
    fn the_gate_takes_a_card_off_when_its_flag_fails_and_brings_it_back_when_it_holds() {
        let privacy = Privacy::new();
        let c = choice(ShareHiding::All, false);
        let mut card = FakeWindow { label: ASSIST, on_screen: true, holds: true, sets: 0 };
        // On screen, flag holds: left as it is.
        assert_eq!(run_gate(&privacy, Kind::Card, &c, true, &mut card, false), Some(Reveal::Show));
        assert!(card.on_screen);
        // A wake re-sets the flag and it fails: off the screen at once, held back.
        card.holds = false;
        assert_eq!(run_gate(&privacy, Kind::Card, &c, true, &mut card, false), Some(Reveal::HeldBack));
        assert!(!card.on_screen && privacy.is_held_back(ASSIST));
        // The next lifecycle point (apply_all, may_show false): the flag holds again, and it comes back.
        card.holds = true;
        assert_eq!(run_gate(&privacy, Kind::Card, &c, true, &mut card, false), Some(Reveal::Show));
        assert!(card.on_screen && !privacy.is_held_back(ASSIST));
        assert_eq!(card.sets, 3, "the flag is set on every pass");
        // Off the screen and not held back: apply_all only sets its flag.
        let mut captions = FakeWindow { label: crate::overlay::OVERLAY, on_screen: false, holds: true, sets: 0 };
        assert_eq!(run_gate(&privacy, Kind::Captions, &c, true, &mut captions, false), None);
        assert!(!captions.on_screen && captions.sets == 1);
    }

    #[test]
    fn a_window_without_its_page_stays_off_whatever_comes_and_is_back_through_the_gate() {
        let privacy = Privacy::new();
        let call = crate::overlay::call::CALL;
        privacy.register(call, Kind::Call);
        let c = choice(ShareHiding::All, false);
        let mut window = FakeWindow { label: crate::overlay::call::CALL, on_screen: true, holds: true, sets: 0 };
        assert!(!privacy.off_now(call, &c));
        // Its page is gone: said once, and off the screen.
        assert!(privacy.note_without_page(call, true) && !privacy.note_without_page(call, true));
        assert!(privacy.off_now(call, &c) && !privacy.off_now(crate::overlay::call::BAR, &c), "that window alone");
        assert_eq!(run_gate(&privacy, Kind::Call, &c, true, &mut window, false), Some(Reveal::StayAway));
        assert!(!window.on_screen);
        // Every other reason comes and goes, and passes that may bring it on: it stays off, also one shown on purpose.
        privacy.set_hidden(HideReason::Person, true);
        privacy.set_hidden(HideReason::Person, false);
        for protect in [true, false] {
            assert_eq!(run_gate(&privacy, Kind::Call, &c, protect, &mut window, true), Some(Reveal::StayAway));
            assert!(!window.on_screen && lock(&privacy.put_away).contains(call), "reconcile brings it back");
        }
        // The new page has drawn. While its flag does not hold it stays off, and with it held it comes.
        assert!(privacy.note_without_page(call, false) && !privacy.note_without_page(call, false));
        assert!(!privacy.off_now(call, &c));
        window.holds = false;
        assert_eq!(run_gate(&privacy, Kind::Call, &c, true, &mut window, true), Some(Reveal::HeldBack));
        assert!(!window.on_screen);
        window.holds = true;
        assert_eq!(run_gate(&privacy, Kind::Call, &c, true, &mut window, true), Some(Reveal::Show));
        assert!(window.on_screen);
        // Put away by the person when its new page draws: the person's wish holds.
        privacy.note_without_page(call, true);
        run_gate(&privacy, Kind::Call, &c, true, &mut window, false);
        privacy.set_hidden(HideReason::Person, true);
        privacy.note_without_page(call, false);
        assert_eq!(run_gate(&privacy, Kind::Call, &c, true, &mut window, true), Some(Reveal::StayAway));
        // Built, reconciled and asked by the menus: all of them read the same.
        let code = include_str!("mod.rs");
        assert!(body_of(code, "fn built<").contains("if privacy.off_now(&label, &choice_now(app)) {"));
        assert!(body_of(code, "pub fn reconcile<").contains("(privacy.off_now(&label, &choice),"));
        assert!(body_of(code, "pub fn destroyed<").contains("lock(&privacy.without_page).remove(label);"), "a new window begins without it");
    }

    #[test]
    fn a_window_held_back_comes_back_even_from_a_pass_that_was_queued_as_a_check() {
        // Two passes queued: the first holds the window back, the second was queued by apply_all (may_show false) before
        // that happened. It reads the held-back state when it runs, so a flag that now holds brings the window on.
        let privacy = Privacy::new();
        let c = choice(ShareHiding::All, false);
        let mut card = FakeWindow { label: ASSIST, on_screen: true, holds: false, sets: 0 };
        assert_eq!(run_gate(&privacy, Kind::Card, &c, true, &mut card, true), Some(Reveal::HeldBack));
        assert!(!card.on_screen);
        card.holds = true;
        assert_eq!(run_gate(&privacy, Kind::Card, &c, true, &mut card, false), Some(Reveal::Show));
        assert!(card.on_screen && !privacy.is_held_back(ASSIST), "back on screen, the line gone");
    }

    #[test]
    fn a_held_back_window_stays_off_while_a_reason_holds_it_or_its_flag_fails_again() {
        let c = choice(ShareHiding::All, false);
        // Held back, then the person hides EchoLedger's windows: the flag now holds, but the reason keeps it off; the
        // reason (not the flag) is what is said, so it leaves held-back and is tracked as put away.
        let privacy = Privacy::new();
        let mut card = FakeWindow { label: ASSIST, on_screen: true, holds: false, sets: 0 };
        assert_eq!(run_gate(&privacy, Kind::Card, &c, true, &mut card, false), Some(Reveal::HeldBack));
        privacy.set_hidden(HideReason::Person, true);
        card.holds = true;
        assert_eq!(run_gate(&privacy, Kind::Card, &c, true, &mut card, false), Some(Reveal::StayAway));
        assert!(!card.on_screen, "stays off");
        assert!(!privacy.is_held_back(ASSIST), "leaves held-back");
        assert!(lock(&privacy.put_away).contains(ASSIST), "reconcile brings it back through the gate when the reason ends");
        // Held back, and on the next check (may_show false) the flag fails again: still off, still held back.
        let privacy = Privacy::new();
        let mut captions = FakeWindow { label: crate::overlay::OVERLAY, on_screen: true, holds: false, sets: 0 };
        assert_eq!(run_gate(&privacy, Kind::Captions, &c, true, &mut captions, true), Some(Reveal::HeldBack));
        assert!(!captions.on_screen);
        assert_eq!(run_gate(&privacy, Kind::Captions, &c, true, &mut captions, false), Some(Reveal::HeldBack));
        assert!(!captions.on_screen, "stays off");
        assert!(privacy.is_held_back(crate::overlay::OVERLAY), "stays held back, and the line stays");
        assert_eq!(captions.sets, 2, "the flag was tried again");
    }

    #[test]
    fn the_card_and_the_captions_are_a_black_box_at_least_on_older_windows() {
        use crate::settings::OldWindowsSharing::{BlackBox, Show};
        assert_eq!(old_windows_for(Some(Kind::Card), Show), BlackBox);
        assert_eq!(old_windows_for(Some(Kind::Captions), Show), BlackBox);
        assert_eq!(old_windows_for(Some(Kind::Call), Show), BlackBox);
        assert_eq!(old_windows_for(Some(Kind::Floating), Show), Show, "the others follow the setting");
        assert_eq!(old_windows_for(None, Show), Show);
        assert_eq!(win::affinity(true, false, Some(18_363), old_windows_for(Some(Kind::Card), Show)), win::WDA_MONITOR);
    }

    #[test]
    fn the_main_window_s_hide_ends_by_the_clock() {
        let privacy = Privacy::new();
        let now = Instant::now();
        let t = chrono::Local::now();
        let hide = share::hide_until(share::HideFor::Minutes15, t, false).unwrap();
        let settings = Settings { main_share_hide: Some(hide), ..Settings::default() };
        let ms = t.timestamp_millis();
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &settings, now, ms, false, true), Some(true));
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &settings, now, ms + 15 * 60_000 - 1, false, true), Some(true));
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &settings, now, ms + 15 * 60_000, false, true), Some(false), "shown again by itself");
    }

    #[test]
    fn the_ten_minute_demo_returns_to_the_setting_by_itself() {
        let privacy = Privacy::new();
        let settings = Settings::default();
        let start = Instant::now();
        assert_eq!(privacy.wants(crate::translate::WINDOW, &settings, start, 0, true, true), Some(true));
        privacy.set_demo(Some(Demo::starting(start, SystemTime::now(), DEMO)));
        assert_eq!(privacy.wants(crate::translate::WINDOW, &settings, start, 0, true, true), Some(false), "shown during the demo");
        assert_eq!(privacy.wants(crate::overlay::PILL, &settings, start, 0, true, true), Some(true), "never the recording controls");
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &settings, start + Duration::from_secs(9 * 60), 0, false, true), Some(false));
        assert_eq!(privacy.wants(ASSIST, &settings, start + Duration::from_secs(9 * 60), 0, true, true), Some(true), "never the card");
        assert!(privacy.demo_left(start + Duration::from_secs(60)).is_some_and(|d| d == Duration::from_secs(9 * 60)));
        // Ten minutes later the setting holds again, without anyone touching it.
        assert_eq!(privacy.wants(crate::translate::WINDOW, &settings, start + DEMO, 0, true, true), Some(true));
        assert_eq!(privacy.wants(crate::overlay::PILL, &settings, start + DEMO, 0, true, true), Some(true));
        assert_eq!(privacy.wants(crate::lifecycle::MAIN, &settings, start + DEMO, 0, false, true), Some(false), "outside a call the main window is shown");
        assert_eq!(privacy.demo_left(start + DEMO), None);
        assert_eq!(DEMO, Duration::from_secs(600));
    }

    #[test]
    fn a_share_takes_the_main_window_off_only_with_all_windows_and_the_person_takes_all() {
        use HideReason::*;
        let reasons = |list: &[HideReason]| list.iter().copied().collect::<BTreeSet<_>>();
        for main_hidden in [true, false] {
            let c = choice(ShareHiding::All, main_hidden);
            assert!(away(Kind::Floating, &reasons(&[Share]), &c, false), "the floating windows leave a share");
            assert!(away(Kind::Card, &reasons(&[Share]), &c, false) && away(Kind::Captions, &reasons(&[Share]), &c, false), "so do the card and the captions");
            assert!(away(Kind::Main, &reasons(&[Person]), &c, false), "Hide EchoLedger windows takes every window");
            assert!(away(Kind::Floating, &reasons(&[Person]), &c, true));
        }
        assert!(away(Kind::Main, &reasons(&[Share]), &choice(ShareHiding::All, true), false), "a main window hidden from shares leaves the share");
        assert!(!away(Kind::Main, &reasons(&[Share]), &choice(ShareHiding::All, false), false), "a main window shown in shares stays");
        let shown = Choice { show_card: true, show_captions: true, ..choice(ShareHiding::All, false) };
        assert!(!away(Kind::Card, &reasons(&[Share]), &shown, false) && !away(Kind::Captions, &reasons(&[Share]), &shown, false), "shown on purpose: they stay");
        assert!(away(Kind::Card, &reasons(&[Person]), &shown, false), "Hide EchoLedger windows still takes them");
        // CA-A5: the pill, private in calls, steps away with the card and the captions; shown on purpose, it stays.
        assert!(away(Kind::Pill, &reasons(&[Share]), &choice(ShareHiding::All, false), false), "the pill leaves a whole-screen share");
        assert!(!away(Kind::Pill, &reasons(&[Share]), &Choice { show_pill: true, ..choice(ShareHiding::All, false) }, false), "shown: it stays");
        // The after-call card and the dictation box are in a share anyway: only the person's Hide EchoLedger windows
        // takes them off.
        for kind in [Kind::Controls, Kind::Dictation] {
            for hiding in [ShareHiding::All, ShareHiding::Off] {
                assert!(!away(kind, &reasons(&[Share]), &choice(hiding, true), false), "{kind:?} {hiding:?}: a share leaves it on screen");
                assert!(away(kind, &reasons(&[Person]), &choice(hiding, false), false), "{kind:?}: Hide EchoLedger windows takes it");
            }
        }
        // Live Translate shown in screen shares (the setting off) is not taken off by a share either.
        assert!(!away(Kind::Floating, &reasons(&[Share]), &choice(ShareHiding::Off, false), false));
        for kind in [Kind::Main, Kind::Floating, Kind::Pill, Kind::Controls, Kind::Dictation, Kind::Card, Kind::Captions, Kind::Call, Kind::Page, Kind::Test, Kind::Control] {
            assert!(!away(kind, &reasons(&[]), &choice(ShareHiding::All, true), false), "{kind:?}: nothing keeps it off");
        }
        // A screen recording or a share EchoLedger does not step away from (a Windows share, a window or a tab) is no
        // reason at all: only the Mac safety net's whole-screen share is, and a window the person shows always stays.
        assert!(!away(Kind::Test, &reasons(&[Person, Share]), &choice(ShareHiding::All, true), false), "the Share Check's windows are never put away");
        assert!(!away(Kind::Control, &reasons(&[Person, Share]), &choice(ShareHiding::All, true), false));
    }

    #[test]
    fn opening_echoledger_during_a_hide_shows_the_main_window_and_automatic_reveals_do_not() {
        use HideReason::*;
        let hidden = choice(ShareHiding::All, true);
        let floating_away = |p: &Privacy| away(Kind::Floating, &p.reasons(), &hidden, p.main_asked());
        // A whole-screen share took the windows off (the main window hidden from screen shares).
        let p = Privacy::new();
        p.set_hidden(Share, true);
        assert!(!p.may_show_main(&hidden, false), "a rebuilt main window's page drawing does not bring it back");
        assert!(!p.main_in_share(true));
        // The person opens EchoLedger again (the Dock, Finder, the tray's Open, a clicked notification).
        assert_eq!(p.person_opened(), Opened { end_person_hide: false, during_share: true });
        assert!(p.may_show_main(&hidden, false), "shown anyway: the person asked");
        assert!(p.main_in_share(true), "with the line that it may be in the screen share");
        assert!(floating_away(&p), "the floating windows stay off");
        // The share is over: the next share starts without that open.
        p.set_hidden(Share, false);
        assert!(!p.main_asked());
        p.set_hidden(Share, true);
        assert!(!p.may_show_main(&hidden, false));

        // Hide EchoLedger windows: an open by the person ends it (`opened_by_person` turns the reason off).
        let p = Privacy::new();
        p.set_hidden(Person, true);
        assert!(!p.may_show_main(&choice(ShareHiding::Floating, false), false));
        assert_eq!(p.person_opened(), Opened { end_person_hide: true, during_share: false });
        p.set_hidden(Person, false);
        assert!(p.may_show_main(&choice(ShareHiding::Floating, false), false) && !floating_away(&p), "everything comes back");
        assert!(!p.main_in_share(true));
    }

    #[test]
    fn a_demo_the_lid_closed_on_ends_by_the_wall_clock() {
        let (start, wall) = (Instant::now(), SystemTime::now());
        let demo = Demo::starting(start, wall, DEMO);
        assert!(demo.active(start + Duration::from_secs(60), wall + Duration::from_secs(60)));
        // Closed 2 minutes in, opened 10 hours later: uptime moved 2 minutes, the wall clock 10 hours.
        let (uptime, later) = (start + Duration::from_secs(120), wall + Duration::from_secs(10 * 3600));
        assert!(!demo.active(uptime, later), "over, though uptime says 8 minutes are left");
        assert_eq!(demo.left(uptime, later), None);
        assert_eq!(demo_tick(Some(demo), demo, uptime, later), DemoTick::Over, "the timer ends it at its next tick");
        assert_eq!(demo_tick(Some(demo), demo, uptime, wall + Duration::from_secs(120)), DemoTick::Running);
        assert_eq!(demo_tick(None, demo, uptime, later), DemoTick::Other, "ended early by the person");
        let later_demo = Demo::starting(uptime, wall, DEMO);
        assert_eq!(demo_tick(Some(later_demo), demo, uptime, later), DemoTick::Other, "a new demo owns the timer");
        assert!(DEMO_TICK <= Duration::from_secs(5), "ends within seconds of waking");
        let privacy = Privacy::new();
        privacy.set_demo(Some(demo));
        assert!(!privacy.demo_active_at(uptime, later));
    }

    #[test]
    fn only_the_main_window_may_change_what_is_hidden() {
        assert!(from_main_window(crate::lifecycle::MAIN).is_ok());
        for label in [crate::overlay::PILL, crate::overlay::OVERLAY, crate::translate::WINDOW, CHECK_TEST, CHECK_CONTROL, GUIDED_CARD] {
            assert!(from_main_window(label).is_err(), "{label}");
        }
    }

    #[test]
    fn a_window_put_back_on_windows_keeps_its_own_state() {
        assert_eq!(show_command(true), 0, "SW_HIDE");
        assert_eq!(show_command(false), 8, "SW_SHOWNA: a minimised window stays minimised, nothing is activated");
    }

    #[test]
    fn the_system_s_own_windows_are_shown_the_tray_s_menu_among_them() {
        // I-02: they followed the floating windows, so the tray's menu (and the menu bar's) left the person's own
        // screenshots. They carry no live words and sit over the windows that are shown.
        for hiding in [ShareHiding::All, ShareHiding::Floating, ShareHiding::Off] {
            for main_hidden in [false, true] {
                assert!(!others_protected(&choice(hiding, main_hidden)), "{hiding:?} {main_hidden}");
            }
        }
        assert!(!others_protected(&Choice { demo: true, ..choice(ShareHiding::All, false) }));
    }

    /// The capture policy (PLAN_V2_1_POLISH "Screen-capture rules per window", docs/capture-matrix.md), window by window,
    /// with the defaults: only the windows with live words are hidden.
    #[test]
    fn the_capture_policy_table() {
        // Outside a call (the defaults): the main window shown; the pill, the captions and the card hidden (they belong to
        // calls); Live Translate by its setting (hidden); the after-call card and the dictation box shown.
        let idle = Choice::of(&Settings::default(), false, 0, false, true, [None; 4], true);
        assert_eq!(policy(&idle), vec![
            ("main window", false),
            ("captions", true),
            ("dictation box", false),
            ("recording controls", true),
            ("after-call card", false),
            ("Live Translate", true),
            ("Live Assist card", true),
            ("test window of the check", true),
            ("green square of the check", false),
            ("test card", true),
            ("microphone prompt", true),
            ("call window", true),
            ("call window's small bar", true),
            ("page after a call", true),
        ]);
        // During a call, a recording or Live Assist: the main window is hidden too.
        let call = Choice::of(&Settings::default(), false, 0, true, true, [None; 4], true);
        assert_eq!(call, choice(ShareHiding::All, true));
        let during = policy(&call);
        assert!(during.contains(&("main window", true)));
        assert_eq!(during.iter().filter(|(_, hidden)| *hidden).count(), policy(&idle).iter().filter(|(_, hidden)| *hidden).count() + 1);
        // Each window shown by its own toggle, the others as they were (the microphone prompt has none: it follows the
        // setting, as Live Translate does). The four's never show the call window, which has a toggle of its own.
        let shown = Choice::of(&Settings::default(), false, 0, true, true, [Some(true); 4], true);
        assert!(["call window", "call window's small bar"].iter().all(|name| policy(&shown).contains(&(*name, true))));
        let shown = shown.with_call(true, Some(true));
        assert!(policy(&shown).iter().all(|(name, hidden)| !hidden || ["Live Translate", "test window of the check", "test card", "microphone prompt", "page after a call"].contains(name)));
        // The page after a call has no toggle and follows no setting: with everything shown it is still left out.
        for hiding in [ShareHiding::All, ShareHiding::Off] {
            assert!(policy(&Choice { hiding, ..shown }).contains(&("page after a call", true)), "{hiding:?}");
        }
        // "Hide from screen shares" off: Live Translate is shown; the four keep their toggles.
        let off = policy(&Choice { hiding: ShareHiding::Off, ..call });
        assert!(off.contains(&("Live Translate", false)) && off.contains(&("captions", true)) && off.contains(&("Live Assist card", true)) && off.contains(&("recording controls", true)));
        // What the smoke test says of a window whose flag is not the table's (it runs with no call).
        assert_eq!(policy_problem(crate::overlay::REVIEW, Some(share::Read::Shown), &idle), None);
        assert_eq!(policy_problem(crate::overlay::REVIEW, Some(share::Read::Hidden), &idle).unwrap(),
            "after-call card: hidden from screen shares and screenshots, but the capture policy shows it");
        assert_eq!(policy_problem(crate::overlay::PILL, Some(share::Read::Shown), &idle).unwrap(),
            "recording controls: in screen shares and screenshots, but the capture policy hides it");
        assert_eq!(policy_problem(crate::overlay::OVERLAY, Some(share::Read::Shown), &idle).unwrap(),
            "captions: in screen shares and screenshots, but the capture policy hides it");
        assert_eq!(policy_problem(crate::overlay::OVERLAY, Some(share::Read::BlackBox), &idle), None, "a black box keeps the words out");
        assert!(policy_problem(crate::lifecycle::MAIN, None, &idle).unwrap().contains("could not be read"));
    }

    /// Every `.rs` file under `dir`.
    fn sources(dir: &std::path::Path, out: &mut Vec<std::path::PathBuf>) {
        for entry in std::fs::read_dir(dir).unwrap().flatten() {
            let path = entry.path();
            if path.is_dir() {
                sources(&path, out);
            } else if path.extension().is_some_and(|e| e == "rs") {
                out.push(path);
            }
        }
    }

    #[test]
    fn the_system_windows_sealing_leaves_a_question_of_the_app_s_own_hidden_while_it_is_up() {
        let ours: BTreeSet<usize> = [1].into();
        let mut questions: BTreeSet<usize> = BTreeSet::new();
        assert!(seals(7, &ours, &questions), "a system window: sealed as the floating windows are");
        assert!(!seals(1, &ours, &questions), "EchoLedger's own: the service sets them");
        let p = Privacy::new();
        p.question_open(7);
        questions = p.questions();
        assert!(!seals(7, &ours, &questions), "the quit question stays hidden from shares while it is up");
        p.question_closed(7);
        assert!(seals(7, &ours, &p.questions()), "gone: its window is a system window again");
        // seal_others asks `seals` with the questions; the quit question records itself and is let go when answered.
        let code = include_str!("mod.rs").split("#[cfg(test)]").next().unwrap();
        let seal = &code[code.find("pub fn seal_others<R: Runtime>").unwrap()..];
        assert!(seal[..seal.find("\n}\n").unwrap()].contains("if seals(objc2::rc::Retained::as_ptr(&window) as usize, &ours, &questions)"));
        let app_life = include_str!("../app_life.rs");
        assert!(app_life.contains("crate::privacy::hide_question(app, &window);") && app_life.contains("crate::privacy::question_closed(app, &window);"));
    }

    #[test]
    fn while_screens_capture_a_whole_screen_every_echoledger_window_is_left_out_of_the_picture() {
        let everything_shown = Choice { hiding: ShareHiding::Off, demo: true, in_call: true, private: true, main_hidden: false, show_pill: true, show_card: true, show_captions: true, call: Some(true), page: true };
        let kinds = [Kind::Main, Kind::Floating, Kind::Pill, Kind::Controls, Kind::Dictation, Kind::Card, Kind::Captions, Kind::Call, Kind::Page, Kind::Test];
        for kind in kinds {
            assert!(capture_hidden(kind, &everything_shown, true), "{kind:?} is hidden while the whole screen is captured");
            assert_eq!(capture_hidden(kind, &everything_shown, false), protected(kind, &everything_shown), "{kind:?} follows the setting otherwise");
        }
        for (label, kind) in KNOWN {
            assert_eq!(capture_hidden(kind, &everything_shown, true), kind != Kind::Control, "{label}");
        }
        // The Share Check's control window must stay in a capture, or the check would read wrong.
        assert!(!capture_hidden(Kind::Control, &everything_shown, true));
        // Each built window is set and read back, even after one failed; a window not built has nothing to set.
        let mut set = Vec::new();
        let labels = ["main", "pill", "overlay", "assist", "review"].map(String::from);
        let all = apply_each(labels.clone(), |label| {
            set.push(label.to_string());
            match label {
                "review" => None,
                "overlay" => Some(false),
                _ => Some(true),
            }
        });
        assert!(!all, "one flag did not hold: no screen is captured");
        assert_eq!(set, labels.to_vec(), "every window is set");
        assert!(apply_each(labels.clone(), |label| (label != "review").then_some(true)));
        // The capture thread shields every registered window, not the main window only, and only through the policy.
        let screens = include_str!("../screens/mod.rs");
        let shield = &screens[screens.find("fn hide_own_windows(").unwrap()..];
        let shield = &shield[..shield.find("\n}\n").unwrap()];
        assert!(shield.contains("p.registered()") && shield.contains("crate::privacy::apply_each(") && shield.contains("crate::privacy::apply_policy(&handle, label)"), "{shield}");
        assert!(!shield.contains("crate::lifecycle::MAIN"), "not the main window alone");
    }

    #[test]
    fn every_window_is_built_through_the_privacy_service() {
        let mut files = Vec::new();
        sources(&std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src"), &mut files);
        let mut builders = 0;
        for file in files.iter().filter(|f| !f.ends_with("privacy/mod.rs")) {
            let text = std::fs::read_to_string(file).unwrap();
            let lines: Vec<&str> = text.lines().collect();
            for (i, line) in lines.iter().enumerate() {
                if line.contains("WebviewWindowBuilder::new(") || line.contains("WebviewWindowBuilder::from_config(") {
                    builders += 1;
                    let after = lines[i..(i + 25).min(lines.len())].join("\n");
                    assert!(after.contains("privacy::window(") || after.contains("super::window("), "{}:{} builds a window outside privacy::window", file.display(), i + 1);
                }
            }
            for private in ["privacy::prepare(", "privacy::built(", "super::prepare(", "super::built(", ".content_protected("] {
                let allowed = private == ".content_protected(" && file.ends_with("lifecycle.rs") && text.contains("|b| if shielded { b.content_protected(true) }");
                assert!(allowed || !text.contains(private), "{}: {private} outside privacy::window", file.display());
            }
            // The capture policy is set in one place (I-02): no window's flag is set anywhere else, with any API.
            let in_privacy = file.components().any(|c| c.as_os_str() == "privacy");
            for setter in ["set_content_protected(", "setSharingType(", "setSharingType:", "SetWindowDisplayAffinity("] {
                assert!(in_privacy || !text.contains(setter), "{}: {setter} outside the privacy service (src/privacy)", file.display());
            }
        }
        assert!(builders >= 4, "the main window, the overlays, the check's patches and its card: {builders}");
    }

    #[test]
    fn closing_the_main_window_during_a_share_ends_the_person_s_open_and_quiet_opens_stay_off() {
        use HideReason::*;
        let p = Privacy::new();
        let hidden = choice(ShareHiding::All, true);
        p.set_hidden(Share, true);
        p.person_opened();
        assert!(p.may_show_main(&hidden, false));
        assert!(!p.may_show_main(&hidden, true), "a quiet open never counts the person's open");
        // The person closes the main window while the share goes on; something else opens it again later.
        p.main_closed();
        assert!(!p.main_asked() && !p.main_in_share(true));
        assert!(!p.may_show_main(&hidden, false), "a rebuilt window's page drawing stays off");
        assert!(!p.may_show_main(&hidden, true));
        // Hide EchoLedger windows: quiet opens stay off too; with nothing hidden they show.
        let p = Privacy::new();
        p.set_hidden(Person, true);
        assert!(!p.may_show_main(&choice(ShareHiding::Off, false), true));
        p.set_hidden(Person, false);
        assert!(p.may_show_main(&hidden, true));
        // The main window shown in screen shares: a share never keeps it off.
        p.set_hidden(Share, true);
        assert!(p.may_show_main(&choice(ShareHiding::Floating, false), true));
    }

    #[test]
    fn windows_holds_notifications_while_a_whole_screen_share_is_seen() {
        // PARITY 34: Windows draws its notifications itself, so they show in a whole-screen share whatever the windows'
        // flags; a tab's or one window's share leaves them alone.
        let p = Privacy::new();
        assert!(!p.whole_screen_seen());
        *p.share_seen.lock().unwrap() = Some(watch::Seen { app: Some(apps::MeetingApp::Zoom), mode: bars::Mode::Screen, hid: false });
        assert!(p.whole_screen_seen());
        *p.share_seen.lock().unwrap() = Some(watch::Seen { app: Some(apps::MeetingApp::Meet), mode: bars::Mode::Tab, hid: false });
        assert!(!p.whole_screen_seen());
        let held = body_of(include_str!("mod.rs"), "pub fn notifications_held<");
        assert!(held.contains("p.hidden_for(HideReason::Share) || (cfg!(windows) && p.whole_screen_seen())"), "{held}");
        assert!(held.contains("holds_notifications(privacy_v2(app), share)"), "behind ca_privacy_v2, as on a Mac");
    }

    #[test]
    fn each_share_has_its_own_number_and_a_bar_on_screen_holds_the_windows() {
        use HideReason::*;
        let p = Privacy::new();
        assert_eq!(p.share_number(), 0);
        p.set_hidden(Share, true);
        p.set_hidden(Share, true);
        assert_eq!(p.share_number(), 1, "the same share");
        p.set_bar_on_screen(true);
        assert!(p.bar_holds(), "Show EchoLedger windows can't bring them back now");
        p.set_bar_on_screen(false);
        assert!(!p.bar_holds(), "the bar is hidden while the meeting goes on: Show works");
        p.set_bar_on_screen(true);
        p.set_hidden(Share, false);
        assert!(!p.bar_holds(), "over with the share");
        p.set_hidden(Share, true);
        assert_eq!(p.share_number(), 2, "the next share");
        assert!(!p.bar_holds(), "until the safety net sees its bar");
        // The person's hide is not a share.
        p.set_hidden(Person, true);
        assert_eq!(p.share_number(), 2);
    }

    #[test]
    fn waking_and_a_display_change_are_lifecycle_points() {
        let start = SystemTime::now();
        let one = vec![(0, 0, 2560, 1440, 2000)];
        let two = vec![(2560, 0, 1920, 1080, 1000), (0, 0, 2560, 1440, 2000)];
        let mut points = Points::default();
        assert_eq!(points.tick(start, win::RECHECK_EVERY, Some(one.clone())), None, "the first look has nothing to compare");
        let mut at = start;
        for _ in 0..3 {
            at += Duration::from_secs(5);
            assert_eq!(points.tick(at, win::RECHECK_EVERY, Some(one.clone())), None, "every 5 s, nothing changed");
        }
        at += Duration::from_secs(9);
        assert_eq!(points.tick(at, win::RECHECK_EVERY, Some(one.clone())), None, "a slow tick is not a sleep");
        at += Duration::from_secs(8 * 3600);
        assert_eq!(points.tick(at, win::RECHECK_EVERY, Some(one.clone())), Some(Point::Woke), "the lid was closed overnight");
        at += Duration::from_secs(5);
        assert_eq!(points.tick(at, win::RECHECK_EVERY, Some(two.clone())), Some(Point::Displays), "a display was plugged in");
        let mut reversed = two.clone();
        reversed.reverse();
        at += Duration::from_secs(5);
        assert_eq!(points.tick(at, win::RECHECK_EVERY, Some(reversed)), None, "the same displays in another order");
        at += Duration::from_secs(5);
        assert_eq!(points.tick(at, win::RECHECK_EVERY, None), None, "unread displays compare nothing");
        at += Duration::from_secs(5);
        assert_eq!(points.tick(at, win::RECHECK_EVERY, Some(vec![(0, 0, 2560, 1440, 1000)])), Some(Point::Displays), "a scale change");
        assert!(Point::Woke.line().contains("set every window's capture flag again"));
        // Windows sets every flag again before anything is read back; the Mac's safety net looks every 5 s.
        let recheck = body_of(include_str!("mod.rs"), "pub fn spawn_recheck(");
        assert!(recheck.find("points.tick(").unwrap() < recheck.find("privacy.watch).tick(").unwrap(), "set again before the read-back");
        assert!(include_str!("watch.rs").contains("points.tick(std::time::SystemTime::now(), SEAL_EVERY, super::displays(&app))"));
    }

    /// The body of `fn name` in `text` (from its line to the next item at the same indentation).
    fn body_of<'a>(text: &'a str, name: &str) -> &'a str {
        let start = text.find(name).unwrap_or_else(|| panic!("{name} not found"));
        let rest = &text[start..];
        let end = rest.find("\n}\n").map_or(rest.len(), |e| e + 3);
        &rest[..end]
    }

    #[test]
    fn the_tray_follows_every_change_of_a_hide_reason() {
        let source = include_str!("mod.rs");
        // One door: the person's hide (the shortcut, the tray, Settings), an open by the person and the safety net all
        // change a reason through `set_hidden`, which refreshes the status the tray's line is drawn from.
        assert!(body_of(source, "pub fn set_hidden(app").contains("crate::actions::emit_status(app);"));
        assert!(body_of(source, "pub fn toggle_hide_all(").contains("set_hidden(app, HideReason::Person, on)"));
        let opened = body_of(source, "pub fn opened_by_person(");
        assert!(opened.contains("set_hidden(app, HideReason::Person, false)") && opened.contains("crate::actions::emit_status(app);"));
        assert!(include_str!("../actions.rs").contains("(Action::HideAll, true) => {\n            crate::privacy::toggle_hide_all(&app);"), "the shortcut");
        assert!(include_str!("../commands.rs").contains("crate::privacy::toggle_hide_all(&app);"), "Settings' Hide now");
        assert!(include_str!("watch.rs").contains("super::set_hidden(&app, super::HideReason::Share, step.hide);"), "the safety net");
        // Nothing else changes a reason behind the door's back.
        let mut files = Vec::new();
        sources(&std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src"), &mut files);
        for file in &files {
            let text = std::fs::read_to_string(file).unwrap();
            let code = text.split("#[cfg(test)]").next().unwrap_or("");
            let direct = code.matches("privacy.set_hidden(").count() + code.matches("p.set_hidden(").count();
            let allowed = if file.ends_with("privacy/mod.rs") { 1 } else { 0 };
            assert_eq!(direct, allowed, "{}: a hide reason changed outside privacy::set_hidden", file.display());
        }
        // And the tray draws the line from the reasons.
        let p = Privacy::new();
        p.set_hidden(HideReason::Person, true);
        assert_eq!(crate::tray::hidden_line(&p), Some(crate::tray::Hidden::Person));
        p.set_hidden(HideReason::Person, false);
        assert_eq!(crate::tray::hidden_line(&p), None);
        p.set_hidden(HideReason::Share, true);
        assert_eq!(crate::tray::hidden_line(&p), Some(crate::tray::Hidden::Share));
        p.set_bar_on_screen(true);
        assert_eq!(crate::tray::hidden_line(&p), Some(crate::tray::Hidden::ShareBar));
    }

    #[test]
    fn the_privacy_log_names_windows_the_way_people_know_them() {
        // "Copy diagnostics" hands these lines out: docs/DESIGN_SYSTEM.md's names, never a window's internal label.
        let internal = ["pill", "overlay", "chip", "toast", "popup", "bubble", "review", "share-check"];
        let mut labels: Vec<&str> = KNOWN.iter().map(|(label, _)| *label).collect();
        labels.push("notes");
        for label in labels {
            let name = window_name(label);
            let lines = [
                mismatch_line(label, "0x0".into(), 0x11),
                win::Changed { label: label.into(), set: 0x11, read: Some(0) }.line(),
                win::Changed { label: label.into(), set: 0x11, read: None }.line(),
                owned_mismatch_line(label, 2),
            ];
            for line in lines {
                assert!(line.contains(name), "{line}");
                let words: Vec<String> = line.split(|c: char| !c.is_alphanumeric() && c != '-').map(str::to_lowercase).collect();
                for word in internal {
                    assert!(!words.iter().any(|w| w.starts_with(word)), "{label}: `{word}` in {line}");
                }
                if !name.to_lowercase().contains(&label.to_lowercase()) {
                    assert!(!words.contains(&label.to_lowercase()), "{label}: the internal label in {line}");
                }
            }
        }
        assert_eq!(window_name(crate::overlay::PILL), "recording controls");
        assert_eq!(window_name(crate::overlay::OVERLAY), "captions");
        assert_eq!(window_name(crate::overlay::REVIEW), "after-call card");
        assert_eq!(window_name(crate::translate::WINDOW), "Live Translate");
        assert_eq!(window_name("notes"), "floating window", "a window added later");
        // The log lines are made only there.
        for (file, source) in [("mod.rs", include_str!("mod.rs")), ("win.rs", include_str!("win.rs"))] {
            let code = source.split("\n#[cfg(test)]\nmod tests").next().unwrap();
            for raw in ["The {label} window", "The {} window's", "\"The {} window"] {
                assert!(!code.contains(raw), "{file}: a line made with the label itself");
            }
        }
    }

    #[test]
    fn hiding_is_kept_while_any_reason_remains() {
        let privacy = Privacy::new();
        assert!(privacy.set_hidden(HideReason::Share, true), "off the screen");
        assert!(!privacy.set_hidden(HideReason::Person, true), "already off");
        assert!(!privacy.set_hidden(HideReason::Share, false), "the person still wants them off");
        assert!(privacy.concealed());
        assert!(privacy.set_hidden(HideReason::Person, false), "back");
        assert!(!privacy.concealed());
    }
}
