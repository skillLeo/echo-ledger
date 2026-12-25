//! Screen-share visibility per window. With `ca_privacy_v2` (CA-A4) four windows each have their own Private switch
//! ([`Pinned`]): the main window, the recording controls (the pill), the captions and the Live Assist card. During a
//! call, a recording or Live Assist all four are private by default; outside one the main window is visible (the pill,
//! the captions and the card belong to calls, so they are always private by default). A choice on a window lasts until
//! it closes, a Visible one also until a call starts or ends; one that is the default isn't kept ([`choice_to_keep`]).
//! Pure: the clock, the call and the system's answers come in, so every rule is tested with a fake clock and a fake
//! platform layer.
//!
//! - [`WindowShare`] is what a window's toggle says, read back from the system ([`ShareFlag`]), never only the saved
//!   choice: a flag the system did not keep says plainly that it could not be hidden. [`ShareLine`] is the quiet line
//!   under the window, which never claims more than the system keeps (docs/capture-matrix.md "The line").
//! - [`HideFor`] and [`MainHide`]: the main window's timed hide from before 2.1, still honoured until it ends.

use chrono::{DateTime, Datelike, Duration as ChronoDuration, Local, LocalResult, NaiveTime, TimeZone};
use serde::{Deserialize, Serialize};

/// "Custom…": from 1 minute to 7 days.
pub const CUSTOM_MIN_MINUTES: u32 = 1;
pub const CUSTOM_MAX_MINUTES: u32 = 7 * 24 * 60;
/// "Until tomorrow": 08:00 local time the next day.
pub const TOMORROW_AT: (u32, u32) = (8, 0);
/// A call that is no longer detected for this long is over (one missed look of the detector is not the end of a call).
pub const CALL_GONE_AFTER_MS: i64 = 5_000;

/// The one-time line on the main window after the update (with its Hide button).
pub const SHARE_NOTICE: &str = "EchoLedger now shows in screen shares unless you hide it.";
/// Said once after `ca_privacy_v2` turned "Private during calls" on for someone who had the live words shown (V23-11).
pub const PRIVATE_CALLS_NOTICE: &str = "Private during calls is now on: the main window, recording controls, captions and assistant card are left out of screen shares in calls. Turn it off in Settings.";

/// V23-11's one-time migration with `ca_privacy_v2` (pure): someone whose live words were shown (`hide_from_sharing`
/// off) gets "Private during calls" on once, and is told so; anyone else keeps theirs. Marked done either way, so a
/// later choice is never overridden. `account_did`: the account's own marker (`call_prefs::PRIVATE_CALLS_MIGRATED`,
/// none while the account's choices aren't kept): another device of it did it already, so this one doesn't. True when
/// it turned the switch on.
pub fn migrate_private_calls(settings: &mut crate::settings::Settings, account_did: Option<bool>) -> bool {
    if settings.private_calls_migrated {
        return false;
    }
    settings.private_calls_migrated = true;
    if account_did == Some(true) {
        return false;
    }
    if settings.hide_from_sharing != crate::settings::ShareHiding::Off {
        return false;
    }
    settings.hide_from_sharing = crate::settings::ShareHiding::All;
    settings.private_calls_notice = true;
    true
}

/// What the person picks under "Hide from screen shares".
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case", tag = "kind")]
pub enum HideFor {
    /// "Until this call ends": offered only while a call is detected.
    CallEnds,
    /// "15 min".
    Minutes15,
    /// "1 hour".
    Hour1,
    /// "Until tomorrow": 08:00 local time the next day.
    Tomorrow,
    /// "Until I turn it off".
    UntilOff,
    /// "Until I quit" (the menu bar's Live › Hide from Screen Shares): until Stop Hiding or EchoLedger quits; never
    /// carried into the next launch (`Settings::from_value` drops it).
    UntilQuit,
    /// "Custom…", in minutes (1 minute to 7 days).
    Custom { minutes: u32 },
}

/// Until when the main window is hidden from screen shares (kept in the settings).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case", tag = "kind")]
pub enum HideUntil {
    /// Until the call that was on when it was chosen is over.
    CallEnds,
    /// Until this moment (Unix milliseconds, so a changed time zone or a sleep never stretches it).
    At { at_ms: i64 },
    /// Until the person shows it again.
    UntilOff,
    /// Until the person shows it again or EchoLedger quits: the next launch starts with it shown.
    UntilQuit,
}

/// The main window's hide, as kept in `settings.json` (`mainShareHide`).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct MainHide {
    pub until: HideUntil,
    /// When it was chosen (Unix milliseconds).
    pub since_ms: i64,
}

/// Why a hide could not be chosen.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum HideRefused {
    /// "Until this call ends" with no call detected.
    NoCall,
    /// "Custom…" outside 1 minute to 7 days.
    CustomOutOfRange,
}

impl HideRefused {
    pub fn message(self) -> &'static str {
        match self {
            HideRefused::NoCall => "No call is on now. Choose how long to hide EchoLedger from screen shares.",
            HideRefused::CustomOutOfRange => "Choose between 1 minute and 7 days.",
        }
    }
}

/// 08:00 local on the day after `now` (the first valid local time from 08:00 on a day the clocks change).
pub fn tomorrow_morning(now: DateTime<Local>) -> DateTime<Local> {
    let day = now.date_naive() + ChronoDuration::days(1);
    let at = NaiveTime::from_hms_opt(TOMORROW_AT.0, TOMORROW_AT.1, 0).unwrap_or_default();
    let naive = day.and_time(at);
    match Local.from_local_datetime(&naive) {
        LocalResult::Single(t) => t,
        LocalResult::Ambiguous(first, _) => first,
        // 08:00 does not exist that day (the clocks moved): an hour later does.
        LocalResult::None => Local.from_local_datetime(&(naive + ChronoDuration::hours(1))).earliest().unwrap_or(now + ChronoDuration::days(1)),
    }
}

/// What a choice means now (pure): "Until this call ends" needs a call, "Custom…" 1 minute to 7 days.
pub fn hide_until(choice: HideFor, now: DateTime<Local>, call_detected: bool) -> Result<MainHide, HideRefused> {
    let now_ms = now.timestamp_millis();
    let after = |minutes: i64| HideUntil::At { at_ms: now_ms + minutes * 60_000 };
    let until = match choice {
        HideFor::CallEnds if !call_detected => return Err(HideRefused::NoCall),
        HideFor::CallEnds => HideUntil::CallEnds,
        HideFor::Minutes15 => after(15),
        HideFor::Hour1 => after(60),
        HideFor::Tomorrow => HideUntil::At { at_ms: tomorrow_morning(now).timestamp_millis() },
        HideFor::UntilOff => HideUntil::UntilOff,
        HideFor::UntilQuit => HideUntil::UntilQuit,
        HideFor::Custom { minutes } if !(CUSTOM_MIN_MINUTES..=CUSTOM_MAX_MINUTES).contains(&minutes) => return Err(HideRefused::CustomOutOfRange),
        HideFor::Custom { minutes } => after(i64::from(minutes)),
    };
    Ok(MainHide { until, since_ms: now_ms })
}

/// The choices the list offers now, in order (pure): "Until this call ends" only while a call is detected.
pub fn choices(call_detected: bool) -> Vec<&'static str> {
    let mut out = Vec::new();
    if call_detected {
        out.push("Until this call ends");
    }
    out.extend(["15 min", "1 hour", "Until tomorrow", "Until I turn it off", "Custom…"]);
    out
}

/// A hide read at launch (pure): "until I quit" ended with the last run, so it is gone; any other is kept.
pub fn at_launch(hide: Option<MainHide>) -> Option<MainHide> {
    hide.filter(|h| h.until != HideUntil::UntilQuit)
}

/// Whether the main window is hidden at `now_ms` (pure): a time that has passed no longer hides it, even before the timer
/// clears it; "until this call ends" hides until the timer sees the call is over.
pub fn main_hidden(hide: Option<&MainHide>, now_ms: i64) -> bool {
    match hide.map(|h| h.until) {
        None => false,
        Some(HideUntil::At { at_ms }) => now_ms < at_ms,
        Some(HideUntil::CallEnds | HideUntil::UntilOff | HideUntil::UntilQuit) => true,
    }
}

/// Ends the main window's hide by itself (pure; one per app, ticked every couple of seconds).
#[derive(Debug, Default)]
pub struct MainHideTimer {
    /// Since when no call has been detected, during "until this call ends".
    call_gone_since: Option<i64>,
}

impl MainHideTimer {
    /// One look: true when the hide is over and must be cleared (its time came, or the call has been gone for
    /// [`CALL_GONE_AFTER_MS`]).
    pub fn tick(&mut self, hide: Option<&MainHide>, now_ms: i64, call_detected: bool) -> bool {
        match hide.map(|h| h.until) {
            Some(HideUntil::At { at_ms }) => {
                self.call_gone_since = None;
                now_ms >= at_ms
            }
            Some(HideUntil::CallEnds) => {
                if call_detected {
                    self.call_gone_since = None;
                    return false;
                }
                let since = *self.call_gone_since.get_or_insert(now_ms);
                let over = now_ms - since >= CALL_GONE_AFTER_MS;
                if over {
                    self.call_gone_since = None;
                }
                over
            }
            Some(HideUntil::UntilOff | HideUntil::UntilQuit) | None => {
                self.call_gone_since = None;
                false
            }
        }
    }
}

/// The menus' line while the main window is hidden (pure, greyed above Hide from Screen Shares › and its Stop Hiding):
/// "Hidden from screen shares until 14:30", "… until you show it", "… until this call ends"; another day says which.
/// In the window's language (D-252, `words`): each case its own line, so a language can put "until" where it goes.
pub fn menu_line(hide: &MainHide, now: DateTime<Local>) -> String {
    use crate::words::{tr, tr_with};
    match hide.until {
        HideUntil::UntilOff => tr("Hidden from screen shares until you show it"),
        HideUntil::UntilQuit => tr("Hidden from screen shares until you quit EchoLedger"),
        HideUntil::CallEnds => tr("Hidden from screen shares until this call ends"),
        HideUntil::At { at_ms } => {
            let Some(at) = Local.timestamp_millis_opt(at_ms).single() else { return tr("Hidden from screen shares for a while") };
            let days = (at.date_naive() - now.date_naive()).num_days();
            let time = at.format("%H:%M").to_string();
            match days {
                ..=0 => tr_with("Hidden from screen shares until :time", &[("time", &time)]),
                1 => tr_with("Hidden from screen shares until tomorrow :time", &[("time", &time)]),
                _ => {
                    let day = format!("{} {}", weekday(at.weekday()), at.day());
                    tr_with("Hidden from screen shares until :day :time", &[("day", &day), ("time", &time)])
                }
            }
        }
    }
}

/// A day's short name ("Fri") in the window's language.
fn weekday(day: chrono::Weekday) -> String {
    use chrono::Weekday::*;
    crate::words::tr(match day {
        Mon => "Mon",
        Tue => "Tue",
        Wed => "Wed",
        Thu => "Thu",
        Fri => "Fri",
        Sat => "Sat",
        Sun => "Sun",
    })
}

/// "until 14:30", "until tomorrow 08:00", "until Fri 21 Nov 14:30", "until you show it", "until this call ends" (pure).
pub fn until_words(hide: &MainHide, now: DateTime<Local>) -> String {
    match hide.until {
        HideUntil::UntilOff => "until you show it".into(),
        HideUntil::UntilQuit => "until you quit EchoLedger".into(),
        HideUntil::CallEnds => "until this call ends".into(),
        HideUntil::At { at_ms } => {
            let Some(at) = Local.timestamp_millis_opt(at_ms).single() else { return "for a while".into() };
            let days = (at.date_naive() - now.date_naive()).num_days();
            let time = at.format("%H:%M");
            match days {
                ..=0 => format!("until {time}"),
                1 => format!("until tomorrow {time}"),
                _ => format!("until {} {} {time}", at.format("%a"), at.day()).replace("  ", " "),
            }
        }
    }
}

/// The four windows with their own show/hide toggle in screen shares (since 2.1), each on its own.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Pinned {
    /// The main window (its toggle at the top right, beside the line).
    Main,
    /// The recording controls (the pill; an icon on the pill).
    Pill,
    /// The live captions (in their header).
    Captions,
    /// The Live Assist answer card (in its header).
    Card,
    /// The call window with its small bar (its own page only): what it says of prices and offers is for the person, so
    /// the captions' switch never shows it. No page can name it, and no list has it ([`Pinned::ALL`]).
    #[serde(skip_deserializing)]
    Call,
}

impl Pinned {
    /// The four, in the order Settings and the menus list them (the call window has its switch in itself alone).
    pub const ALL: [Pinned; 4] = [Pinned::Main, Pinned::Pill, Pinned::Captions, Pinned::Card];

    pub fn of_label(label: &str) -> Option<Self> {
        match label {
            crate::lifecycle::MAIN => Some(Pinned::Main),
            crate::overlay::PILL => Some(Pinned::Pill),
            super::ASSIST => Some(Pinned::Card),
            crate::overlay::OVERLAY => Some(Pinned::Captions),
            crate::overlay::call::CALL | crate::overlay::call::BAR => Some(Pinned::Call),
            _ => None,
        }
    }

    pub fn label(self) -> &'static str {
        match self {
            Pinned::Main => crate::lifecycle::MAIN,
            Pinned::Pill => crate::overlay::PILL,
            Pinned::Card => super::ASSIST,
            Pinned::Captions => crate::overlay::OVERLAY,
            Pinned::Call => crate::overlay::call::CALL,
        }
    }

    /// The window's own switch, in its own words.
    pub fn switch_label(self, shown: bool) -> &'static str {
        match (self, shown) {
            (Pinned::Main | Pinned::Call, false) => "Show this window in screen shares",
            (Pinned::Main | Pinned::Call, true) => "Hide this window from screen shares",
            (Pinned::Pill, false) => "Show the controls in screen shares",
            (Pinned::Pill, true) => "Hide the controls from screen shares",
            (Pinned::Card, false) => "Show this card in screen shares",
            (Pinned::Card, true) => "Hide this card from screen shares",
            (Pinned::Captions, false) => "Show captions in screen shares",
            (Pinned::Captions, true) => "Hide captions from screen shares",
        }
    }

    /// Whether the window is in screen shares when the person made no choice on it (pure). During a call, a recording or
    /// Live Assist (`in_call`) the account's "During calls, keep EchoLedger windows private" (`private`, as it was when
    /// the call started) decides for all four: private, none is; off, all are. Outside a call the account decides nothing:
    /// the main window is shown, and the pill, the captions and the card, which belong to calls, stay hidden whenever they
    /// are open, so a call that just ended never shows them.
    pub fn shown_by_default(self, in_call: bool, private: bool) -> bool {
        match self {
            Pinned::Main => !(in_call && private),
            Pinned::Pill | Pinned::Captions | Pinned::Card | Pinned::Call => in_call && !private,
        }
    }

    /// Whether the window is in screen shares now (pure): the person's choice on it, else the default.
    pub fn shown(self, own: Option<bool>, in_call: bool, private: bool) -> bool {
        own.unwrap_or(self.shown_by_default(in_call, private))
    }

    /// Whether only a press on the window itself can bring it into screen shares from here on (pure): it is out of them
    /// now, and the start of the next call leaves it out too. That start forgets a choice to show it, keeps one to hide
    /// it, and goes by the account's switch as it is then (`account`: as it is now).
    pub fn stays_private(self, own: Option<bool>, in_call: bool, private: bool, account: bool) -> bool {
        !self.shown(own, in_call, private) && !self.shown(own.filter(|shown| !shown), true, account)
    }
}

/// What is kept when the person turns a window's toggle to `shown` (pure): nothing when that is the default now (so the
/// default decides again), else their choice, until that window closes (a Visible one also until a call starts or ends).
pub fn choice_to_keep(which: Pinned, shown: bool, in_call: bool, private: bool) -> Option<bool> {
    (shown != which.shown_by_default(in_call, private)).then_some(shown)
}

/// Why a window is private when the person didn't choose it there: the account's "During calls, keep EchoLedger windows
/// private", or (Windows) screen moments keeping every EchoLedger window out of a whole-screen picture for a moment.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ShareReason {
    Account,
    Shield,
}

impl ShareReason {
    /// What the window's own line and its Settings row say (the account's with Change, which opens Settings).
    pub fn words(self) -> &'static str {
        match self {
            ShareReason::Account => "Set for your account",
            ShareReason::Shield => "Hidden while a screen picture is taken",
        }
    }
}

/// The reason a window shows (pure): the shield while it holds, else the account's default when it hid a window the
/// person made no choice on during a call (`ca_privacy_v2` only); none for a window that is shown or that they chose.
pub fn share_reason(v2: bool, shielded: bool, shown: bool, chosen: bool, in_call: bool, private: bool) -> Option<ShareReason> {
    if !v2 {
        return None;
    }
    if shielded {
        Some(ShareReason::Shield)
    } else if !shown && !chosen && in_call && private {
        Some(ShareReason::Account)
    } else {
        None
    }
}

/// How far hiding a window goes on this computer, as far as EchoLedger can tell (pure, from what it detects and
/// measures; never assumed from the system's version alone).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Reach {
    /// EchoLedger keeps a hidden window out of screen shares and recordings: by its capture flag, and on a Mac also by
    /// stepping it off the screen during a whole-screen share in a meeting app not confirmed to leave it out.
    Covered,
    /// A Mac whose Share Check never ran on this macOS and app version: not measured yet.
    NotChecked,
    /// Measured otherwise: the last Share Check on this system and app version saw EchoLedger's test window in the
    /// capture, so a whole-screen share may show a hidden window.
    MeasuredVisible,
    /// This is a Remote Desktop session: the remote side sees EchoLedger's windows.
    RemoteDesktop,
    /// No capture flag on this system.
    Nothing,
}

/// [`Reach`] from what EchoLedger detects (pure): a system with a capture flag (`supported`), a Remote Desktop session, a
/// Mac, and the last Share Check here (`Some(true)` passed, `Some(false)` failed, none never ran or could not measure).
pub fn reach(supported: bool, remote: bool, mac: bool, last_check: Option<bool>) -> Reach {
    if !supported {
        Reach::Nothing
    } else if remote {
        Reach::RemoteDesktop
    } else if last_check == Some(false) {
        Reach::MeasuredVisible
    } else if mac && last_check.is_none() {
        Reach::NotChecked
    } else {
        Reach::Covered
    }
}

/// The quiet line at the foot of a window with its own toggle (and beside it in Settings): what screen shares and
/// recordings can see of it now (CA-A4's words). "Private" whenever EchoLedger hides the window (its flag held, or it
/// stepped the window off the screen for a whole-screen share); a caution only where EchoLedger detects or measured
/// that it can't cover it, or a Mac never checked; "Visible" when the window is shown (docs/capture-matrix.md "The line").
// In the order of what is said when two windows share one line: the later, the more must be said.
#[derive(Clone, Copy, Debug, PartialEq, Eq, PartialOrd, Ord, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ShareLine {
    /// Green: "Private · only you can see this".
    Private,
    /// A Mac not checked yet: "Not checked on this Mac · Run Share Check" (with the button).
    NotChecked,
    /// Amber: "Whole-screen shares may show this · share one window or a tab" (the last Share Check here failed).
    MayShow,
    /// Amber: "Others see a black box here" (Windows before 10 version 2004).
    BlackBox,
    /// Amber: "Visible in Remote Desktop".
    RemoteDesktop,
    /// Red: "Couldn't keep this window private. It may show in screen shares." (the phone's words).
    CouldNotHide,
    /// The warning colour: "Visible · others can see this in screen shares and recordings".
    Visible,
}

impl ShareLine {
    pub fn words(self) -> &'static str {
        match self {
            ShareLine::Private => "Private · only you can see this",
            ShareLine::NotChecked => "Not checked on this Mac",
            ShareLine::MayShow => "Whole-screen shares may show this · share one window or a tab",
            ShareLine::BlackBox => "Others see a black box here",
            ShareLine::RemoteDesktop => "Visible in Remote Desktop",
            ShareLine::CouldNotHide => "Couldn't keep this window private. It may show in screen shares.",
            ShareLine::Visible => "Visible · others can see this in screen shares and recordings",
        }
    }
}

/// The line for a window (pure): what the system read back ([`WindowShare`]), how far hiding goes here ([`Reach`]), and
/// whether EchoLedger stepped the window off the screen for a whole-screen share now (`stepped_away`: it is in no share
/// then, whatever the share can capture).
pub fn share_line(state: WindowShare, reach: Reach, stepped_away: bool) -> ShareLine {
    match state {
        WindowShare::Shown => ShareLine::Visible,
        WindowShare::CouldNotHide => ShareLine::CouldNotHide,
        _ if stepped_away => ShareLine::Private,
        WindowShare::BlackBox => ShareLine::BlackBox,
        WindowShare::Hidden | WindowShare::NotOpen => match reach {
            Reach::Covered => ShareLine::Private,
            Reach::NotChecked => ShareLine::NotChecked,
            Reach::MeasuredVisible | Reach::Nothing => ShareLine::MayShow,
            Reach::RemoteDesktop => ShareLine::RemoteDesktop,
        },
    }
}

/// What a card or captions badge says: the window's real state, read back from the system.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum WindowShare {
    /// The system says the window is left out of screen shares.
    Hidden,
    /// The system says it is in screen shares (the person shows it, or a window not open opens shown).
    Shown,
    /// Windows before 10 version 2004: people see a black box where the window is (WDA_MONITOR).
    BlackBox,
    /// It should be hidden, but the open window's flag did not read back as set, or the system could not say.
    CouldNotHide,
    /// The window is not open and opens hidden: nothing to read.
    NotOpen,
}

impl WindowShare {
    pub fn badge(self) -> &'static str {
        match self {
            WindowShare::Hidden | WindowShare::NotOpen => "Hidden from screen shares",
            WindowShare::Shown => "Shown in screen shares",
            WindowShare::BlackBox => "Shows as a black box",
            WindowShare::CouldNotHide => "Couldn't keep this window private. It may show in screen shares.",
        }
    }
}

/// What the system reads back for a window's flag.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Read {
    /// Left out of screen shares (macOS sharing type none, Windows WDA_EXCLUDEFROMCAPTURE).
    Hidden,
    /// A black box in screen shares (Windows WDA_MONITOR).
    BlackBox,
    /// In screen shares.
    Shown,
}

/// The platform layer under a badge (macOS `NSWindow.sharingType`, Windows `Set/GetWindowDisplayAffinity`): mocked in
/// tests.
pub trait ShareFlag {
    /// The window exists now.
    fn is_open(&self, label: &str) -> bool;
    /// Sets the window's flag; false when the system refused.
    fn set_share_flag(&self, label: &str, hidden: bool) -> bool;
    /// Reads the flag back; none when the system did not say.
    fn read_share_flag(&self, label: &str) -> Option<Read>;
}

/// The badge from what the system answered (pure). A window that is not open is NotOpen when it opens hidden, Shown when
/// it opens shown (never "couldn't hide": there is nothing to read). For an open one only a read-back is believed: hidden is Hidden, a black box is BlackBox; a
/// window meant to be hidden whose set failed, whose read says shown, or whose read failed could not be hidden.
pub fn window_share(open: bool, wanted_hidden: bool, set_ok: bool, read: Option<Read>) -> WindowShare {
    if !open {
        return if wanted_hidden { WindowShare::NotOpen } else { WindowShare::Shown };
    }
    match (wanted_hidden, read) {
        (true, _) if !set_ok => WindowShare::CouldNotHide,
        (_, Some(Read::Hidden)) => WindowShare::Hidden,
        (_, Some(Read::BlackBox)) => WindowShare::BlackBox,
        (true, _) => WindowShare::CouldNotHide,
        (false, _) => WindowShare::Shown,
    }
}

/// Sets one window's flag through the platform layer and reads it back.
pub fn apply(flag: &dyn ShareFlag, label: &str, hidden: bool) -> WindowShare {
    if !flag.is_open(label) {
        return window_share(false, hidden, false, None);
    }
    let set_ok = flag.set_share_flag(label, hidden);
    window_share(true, hidden, set_ok, flag.read_share_flag(label))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::cell::RefCell;
    use std::collections::BTreeMap;

    fn at(y: i32, m: u32, d: u32, h: u32, min: u32) -> DateTime<Local> {
        Local.with_ymd_and_hms(y, m, d, h, min, 0).earliest().unwrap()
    }

    const MIN: i64 = 60_000;

    #[test]
    fn each_duration_hides_for_its_time_and_shows_again_by_itself() {
        let now = at(2026, 11, 18, 14, 0);
        let t = now.timestamp_millis();
        for (choice, minutes) in [(HideFor::Minutes15, 15), (HideFor::Hour1, 60), (HideFor::Custom { minutes: 1 }, 1), (HideFor::Custom { minutes: CUSTOM_MAX_MINUTES }, 7 * 24 * 60)] {
            let hide = hide_until(choice, now, false).unwrap();
            assert_eq!(hide.until, HideUntil::At { at_ms: t + minutes * MIN }, "{choice:?}");
            assert_eq!(hide.since_ms, t);
            let mut timer = MainHideTimer::default();
            assert!(main_hidden(Some(&hide), t + minutes * MIN - 1), "{choice:?}: hidden until its time");
            assert!(!timer.tick(Some(&hide), t + minutes * MIN - 1, false), "{choice:?}: not yet");
            assert!(!main_hidden(Some(&hide), t + minutes * MIN), "{choice:?}: shown at its time, even before the timer looks");
            assert!(timer.tick(Some(&hide), t + minutes * MIN, false), "{choice:?}: the timer clears it");
        }
    }

    #[test]
    fn until_tomorrow_is_08_00_local_the_next_day() {
        for now in [at(2026, 11, 18, 14, 0), at(2026, 11, 18, 0, 30), at(2026, 11, 18, 23, 59), at(2026, 12, 31, 9, 0)] {
            let hide = hide_until(HideFor::Tomorrow, now, false).unwrap();
            let HideUntil::At { at_ms } = hide.until else { panic!("a time") };
            let when = Local.timestamp_millis_opt(at_ms).unwrap();
            assert_eq!(when.date_naive(), now.date_naive() + ChronoDuration::days(1), "{now}");
            assert_eq!((when.format("%H:%M").to_string()), "08:00", "{now}");
            assert!(main_hidden(Some(&hide), when.timestamp_millis() - 1));
            assert!(MainHideTimer::default().tick(Some(&hide), when.timestamp_millis(), false), "shown at 08:00");
        }
    }

    #[test]
    fn until_i_turn_it_off_never_ends_by_itself() {
        let now = at(2026, 11, 18, 14, 0);
        let hide = hide_until(HideFor::UntilOff, now, true).unwrap();
        assert_eq!(hide.until, HideUntil::UntilOff);
        let mut timer = MainHideTimer::default();
        for days in [0, 1, 30, 365] {
            let later = now.timestamp_millis() + days * 24 * 60 * MIN;
            assert!(main_hidden(Some(&hide), later));
            assert!(!timer.tick(Some(&hide), later, false));
        }
    }

    #[test]
    fn custom_is_one_minute_to_seven_days() {
        let now = at(2026, 11, 18, 14, 0);
        assert_eq!(hide_until(HideFor::Custom { minutes: 0 }, now, false), Err(HideRefused::CustomOutOfRange));
        assert_eq!(hide_until(HideFor::Custom { minutes: CUSTOM_MAX_MINUTES + 1 }, now, false), Err(HideRefused::CustomOutOfRange));
        assert!(hide_until(HideFor::Custom { minutes: 90 }, now, false).is_ok());
        assert_eq!(HideRefused::CustomOutOfRange.message(), "Choose between 1 minute and 7 days.");
    }

    #[test]
    fn until_this_call_ends_needs_a_call_and_clears_when_it_ends() {
        let now = at(2026, 11, 18, 14, 0);
        let t = now.timestamp_millis();
        assert_eq!(hide_until(HideFor::CallEnds, now, false), Err(HideRefused::NoCall), "offered only while a call is detected");
        assert_eq!(choices(false), ["15 min", "1 hour", "Until tomorrow", "Until I turn it off", "Custom…"]);
        assert_eq!(choices(true)[0], "Until this call ends");
        let hide = hide_until(HideFor::CallEnds, now, true).unwrap();
        assert_eq!(hide.until, HideUntil::CallEnds);
        let mut timer = MainHideTimer::default();
        // Two hours of call: still hidden.
        for s in (0..7200).step_by(2) {
            assert!(!timer.tick(Some(&hide), t + s * 1000, true));
        }
        // One missed look of the detector is not the end of the call.
        let gap = t + 7_200_000;
        assert!(!timer.tick(Some(&hide), gap, false));
        assert!(!timer.tick(Some(&hide), gap + 2_000, false));
        assert!(!timer.tick(Some(&hide), gap + 4_000, true), "the call is back");
        assert!(!timer.tick(Some(&hide), gap + 6_000, false));
        assert!(!timer.tick(Some(&hide), gap + 6_000 + CALL_GONE_AFTER_MS - 1, false));
        assert!(main_hidden(Some(&hide), gap + 10_000), "hidden until the timer sees the call is over");
        assert!(timer.tick(Some(&hide), gap + 6_000 + CALL_GONE_AFTER_MS, false), "the call is over: shown again");
    }

    #[test]
    fn nothing_hidden_is_shown() {
        assert!(!main_hidden(None, 0));
        assert!(!MainHideTimer::default().tick(None, 0, false));
    }

    #[test]
    fn the_menus_say_until_when() {
        let now = at(2026, 11, 18, 14, 0);
        let fifteen = hide_until(HideFor::Minutes15, now, false).unwrap();
        assert_eq!(menu_line(&fifteen, now), "Hidden from screen shares until 14:15");
        let half_past = MainHide { until: HideUntil::At { at_ms: at(2026, 11, 18, 14, 30).timestamp_millis() }, since_ms: 0 };
        assert_eq!(menu_line(&half_past, now), "Hidden from screen shares until 14:30");
        assert_eq!(menu_line(&hide_until(HideFor::UntilOff, now, false).unwrap(), now), "Hidden from screen shares until you show it");
        assert_eq!(menu_line(&hide_until(HideFor::CallEnds, now, true).unwrap(), now), "Hidden from screen shares until this call ends");
        assert_eq!(menu_line(&hide_until(HideFor::Tomorrow, now, false).unwrap(), now), "Hidden from screen shares until tomorrow 08:00");
        let week = hide_until(HideFor::Custom { minutes: 3 * 24 * 60 }, now, false).unwrap();
        assert_eq!(menu_line(&week, now), "Hidden from screen shares until Sat 21 14:00");
    }

    /// The platform layer, as the system would answer.
    #[derive(Default)]
    struct FakeFlag {
        closed: bool,
        /// Windows before 2004: a hidden flag reads back as a black box.
        black_box: bool,
        refuse_set: bool,
        /// What the system reads back, by label; none when its call fails.
        keeps: bool,
        read_fails: bool,
        flags: RefCell<BTreeMap<String, bool>>,
    }

    impl ShareFlag for FakeFlag {
        fn is_open(&self, _label: &str) -> bool {
            !self.closed
        }
        fn set_share_flag(&self, label: &str, hidden: bool) -> bool {
            if self.refuse_set {
                return false;
            }
            self.flags.borrow_mut().insert(label.into(), hidden && self.keeps);
            true
        }
        fn read_share_flag(&self, label: &str) -> Option<Read> {
            if self.read_fails {
                return None;
            }
            Some(match (*self.flags.borrow().get(label).unwrap_or(&false), self.black_box) {
                (true, false) => Read::Hidden,
                (true, true) => Read::BlackBox,
                (false, _) => Read::Shown,
            })
        }
    }

    #[test]
    fn the_badge_says_what_the_system_reads_back() {
        let ok = FakeFlag { keeps: true, ..FakeFlag::default() };
        assert_eq!(apply(&ok, "assist", true), WindowShare::Hidden);
        assert_eq!(apply(&ok, "assist", false), WindowShare::Shown);
        // The system took the call but did not keep the window hidden: the badge says so, not the saved choice.
        let dropped = FakeFlag { keeps: false, ..FakeFlag::default() };
        assert_eq!(apply(&dropped, "overlay", true), WindowShare::CouldNotHide);
        // The system refused the call.
        let refused = FakeFlag { refuse_set: true, keeps: true, ..FakeFlag::default() };
        assert_eq!(apply(&refused, "overlay", true), WindowShare::CouldNotHide);
        // The system could not say.
        let silent = FakeFlag { keeps: true, read_fails: true, ..FakeFlag::default() };
        assert_eq!(apply(&silent, "assist", true), WindowShare::CouldNotHide);
        assert_eq!(apply(&silent, "assist", false), WindowShare::Shown, "shown on purpose: nothing to hide");
        // The phone's words: what failed, then what it means.
        assert_eq!(WindowShare::CouldNotHide.badge(), "Couldn't keep this window private. It may show in screen shares.");
        assert_eq!(ShareLine::CouldNotHide.words(), WindowShare::CouldNotHide.badge());
        assert_eq!(WindowShare::Hidden.badge(), "Hidden from screen shares");
        assert_eq!(WindowShare::Shown.badge(), "Shown in screen shares");
        // Older Windows: a black box, said as such.
        let old = FakeFlag { keeps: true, black_box: true, ..FakeFlag::default() };
        assert_eq!(apply(&old, "overlay", true), WindowShare::BlackBox);
        assert_eq!(WindowShare::BlackBox.badge(), "Shows as a black box");
    }

    #[test]
    fn a_window_that_is_not_open_is_not_open_never_couldn_t_hide() {
        // Settings asks about the card while no call is on: nothing to read, and it will open hidden.
        let closed = FakeFlag { closed: true, keeps: false, read_fails: true, ..FakeFlag::default() };
        assert_eq!(apply(&closed, "assist", true), WindowShare::NotOpen);
        assert_eq!(apply(&closed, "assist", false), WindowShare::Shown, "it opens shown: never said as hidden");
        assert_eq!(WindowShare::NotOpen.badge(), "Hidden from screen shares");
        assert_eq!(window_share(false, true, false, None), WindowShare::NotOpen);
        // An open window that reads back wrong still says it could not be hidden.
        assert_eq!(window_share(true, true, true, Some(Read::Shown)), WindowShare::CouldNotHide);
        assert_eq!(window_share(true, true, true, None), WindowShare::CouldNotHide);
    }

    #[test]
    fn the_four_windows_switches_are_their_own() {
        assert_eq!(Pinned::of_label(super::super::ASSIST), Some(Pinned::Card));
        assert_eq!(Pinned::of_label(crate::overlay::OVERLAY), Some(Pinned::Captions));
        assert_eq!(Pinned::of_label(crate::lifecycle::MAIN), Some(Pinned::Main));
        assert_eq!(Pinned::of_label(crate::overlay::PILL), Some(Pinned::Pill));
        assert_eq!(Pinned::of_label(crate::overlay::REVIEW), None, "the after-call card has no toggle");
        assert_eq!(Pinned::of_label(crate::overlay::DICTATION), None);
        assert_eq!(crate::overlay::call::WINDOWS.map(Pinned::of_label), [Some(Pinned::Call); 2], "the call window's own, never the captions'");
        assert!(!Pinned::ALL.contains(&Pinned::Call), "in no menu");
        for which in Pinned::ALL {
            assert_eq!(Pinned::of_label(which.label()), Some(which));
        }
        assert_eq!(Pinned::Card.switch_label(false), "Show this card in screen shares");
        assert_eq!(Pinned::Captions.switch_label(true), "Hide captions from screen shares");
        assert_eq!(Pinned::Main.switch_label(true), "Hide this window from screen shares");
        assert_eq!(Pinned::Pill.switch_label(false), "Show the controls in screen shares");
    }

    #[test]
    fn during_a_call_every_window_is_hidden_by_default_and_the_main_window_is_shown_outside_one() {
        for which in Pinned::ALL {
            assert!(!which.shown_by_default(true, true), "{which:?}: hidden during a call, a recording or Live Assist");
            assert!(!which.shown(None, true, true));
        }
        assert!(Pinned::Main.shown_by_default(false, true), "outside a call the main window is shown");
        for which in [Pinned::Pill, Pinned::Captions, Pinned::Card, Pinned::Call] {
            assert!(!which.shown_by_default(false, true), "{which:?} belongs to calls: hidden by default whenever it is open");
        }
        // The person's choice wins, during a call and outside one.
        assert!(Pinned::Card.shown(Some(true), true, true) && !Pinned::Main.shown(Some(false), false, true));
    }

    #[test]
    fn a_window_stays_private_only_where_the_next_call_leaves_it_out_too() {
        for which in [Pinned::Pill, Pinned::Captions, Pinned::Card, Pinned::Call] {
            for (own, in_call, private, account, stays) in [
                // Nothing chosen, the account's switch on: private in this call, between calls and in the next one.
                (None, true, true, true, true),
                (None, false, true, true, true),
                // The switch off: between two calls it is private, and the next one shows it without a press.
                (None, false, false, false, false),
                // Turned off during a call: that call stays as it started, the next one doesn't.
                (None, true, true, false, false),
                // In screen shares now.
                (None, true, false, false, false),
                (Some(true), true, true, true, false),
                (Some(true), false, true, true, false),
                // A choice to hide it outlives the next call's start.
                (Some(false), true, false, false, true),
                (Some(false), false, false, false, true),
            ] {
                assert_eq!(which.stays_private(own, in_call, private, account), stays, "{which:?}: own {own:?}, in a call {in_call}, private {private}, account {account}");
            }
        }
    }

    #[test]
    fn the_account_s_switch_decides_only_during_calls() {
        // Off for the account: in a call every window shows unless the person hides it there.
        for which in Pinned::ALL {
            assert!(which.shown_by_default(true, false), "{which:?}");
            assert!(!which.shown(Some(false), true, false));
        }
        // Outside calls the account hides nothing: the main window shows either way; the call windows stay as before.
        for private in [true, false] {
            assert!(Pinned::Main.shown_by_default(false, private));
            for which in [Pinned::Pill, Pinned::Captions, Pinned::Card] {
                assert!(!which.shown_by_default(false, private), "{which:?}");
            }
        }
        // A choice that is the default under the account's switch isn't kept.
        assert_eq!(choice_to_keep(Pinned::Captions, true, true, false), None);
        assert_eq!(choice_to_keep(Pinned::Captions, false, true, false), Some(false));
    }

    #[test]
    fn the_flag_turns_private_during_calls_on_once_for_someone_who_had_the_live_words_shown() {
        use crate::settings::{Settings, ShareHiding};
        // Shown before: on once, and told.
        let mut shown = Settings { hide_from_sharing: ShareHiding::Off, ..Settings::default() };
        assert!(migrate_private_calls(&mut shown, None));
        assert_eq!(shown.hide_from_sharing, ShareHiding::All);
        assert!(shown.private_calls_notice && shown.private_calls_migrated);
        // Never again, whatever they choose after.
        shown.hide_from_sharing = ShareHiding::Off;
        shown.private_calls_notice = false;
        assert!(!migrate_private_calls(&mut shown, None));
        assert_eq!(shown.hide_from_sharing, ShareHiding::Off);
        assert!(!shown.private_calls_notice);
        // Already private: nothing to say, but marked done.
        let mut private = Settings::default();
        assert!(!migrate_private_calls(&mut private, None));
        assert!(private.private_calls_migrated && !private.private_calls_notice);
        assert_eq!(PRIVATE_CALLS_NOTICE, "Private during calls is now on: the main window, recording controls, captions and assistant card are left out of screen shares in calls. Turn it off in Settings.");
        // It runs when the flag turns on; the account's switch follows and the main window says it once.
        let code = include_str!("mod.rs");
        let changed = &code[code.find("pub fn flag_changed<").unwrap()..];
        let changed = &changed[..changed.find("\n}\n").unwrap()];
        assert!(changed.contains("turned_on = share::migrate_private_calls(s, None);"));
        assert!(changed.contains("crate::call_prefs::queue(app, crate::call_prefs::HIDE_LIVE_WORDS, serde_json::Value::Bool(true));"));
        let commands = include_str!("../commands.rs");
        assert!(commands.contains("private_calls_notice: (settings.private_calls_notice && crate::privacy::privacy_v2(app)).then_some(crate::privacy::share::PRIVATE_CALLS_NOTICE),"));
    }

    #[test]
    fn a_window_says_why_it_is_private_when_the_person_did_not_choose_it() {
        use super::ShareReason as R;
        // The account's default hid it in a call.
        assert_eq!(share_reason(true, false, false, false, true, true), Some(R::Account));
        assert_eq!(R::Account.words(), "Set for your account");
        // The person's own choice, a shown window, outside a call, or the account's switch off: no reason line.
        assert_eq!(share_reason(true, false, false, true, true, true), None);
        assert_eq!(share_reason(true, false, true, false, true, true), None);
        assert_eq!(share_reason(true, false, false, false, false, true), None);
        assert_eq!(share_reason(true, false, false, false, true, false), None);
        // Screen moments' shield, whatever else.
        assert_eq!(share_reason(true, true, true, true, false, false), Some(R::Shield));
        assert_eq!(R::Shield.words(), "Hidden while a screen picture is taken");
        // Without ca_privacy_v2 the windows look as before.
        assert_eq!(share_reason(false, true, false, false, true, true), None);
    }

    #[test]
    fn a_choice_is_kept_until_changed_and_a_choice_that_is_the_default_is_not_kept() {
        // During a call: showing a window is a choice; hiding it again is the default, so nothing is kept.
        for which in Pinned::ALL {
            assert_eq!(choice_to_keep(which, true, true, true), Some(true), "{which:?}");
            assert_eq!(choice_to_keep(which, false, true, true), None, "{which:?}");
        }
        // Outside a call: hiding the main window is a choice; showing it again is the default (so the next call hides it).
        assert_eq!(choice_to_keep(Pinned::Main, false, false, true), Some(false));
        assert_eq!(choice_to_keep(Pinned::Main, true, false, true), None);
        assert_eq!(choice_to_keep(Pinned::Card, true, false, true), Some(true));
    }

    #[test]
    fn the_line_never_claims_more_than_the_system_keeps() {
        use super::{Reach as R, ShareLine as L, WindowShare as S};
        // "Private" whenever EchoLedger hides the window: its flag read back as hidden (no blanket caution on a newer
        // macOS: only what is detected or measured counts).
        assert_eq!(share_line(S::Hidden, R::Covered, false), L::Private);
        assert_eq!(share_line(S::NotOpen, R::Covered, false), L::Private, "opens hidden");
        // A Mac whose Share Check never ran says so, with the button to run it.
        assert_eq!(share_line(S::Hidden, R::NotChecked, false), L::NotChecked);
        // A caution only where EchoLedger detects or measured that it can't cover it.
        assert_eq!(share_line(S::Hidden, R::MeasuredVisible, false), L::MayShow, "the last Share Check here saw the test window");
        assert_eq!(share_line(S::Hidden, R::Nothing, false), L::MayShow, "no capture flag on this system");
        assert_eq!(share_line(S::Hidden, R::RemoteDesktop, false), L::RemoteDesktop);
        assert_eq!(share_line(S::BlackBox, R::Covered, false), L::BlackBox, "Windows before 2004");
        // Off the screen for a whole-screen share (the Mac's step-away): in no share, whatever was measured.
        assert_eq!(share_line(S::Hidden, R::MeasuredVisible, true), L::Private);
        assert_eq!(share_line(S::Hidden, R::NotChecked, true), L::Private);
        assert_eq!(share_line(S::BlackBox, R::Covered, true), L::Private);
        // Shown on purpose, or a flag that did not hold, wherever.
        for reach in [R::Covered, R::NotChecked, R::MeasuredVisible, R::RemoteDesktop, R::Nothing] {
            assert_eq!(share_line(S::Shown, reach, false), L::Visible);
            assert_eq!(share_line(S::CouldNotHide, reach, false), L::CouldNotHide);
            assert_eq!(share_line(S::CouldNotHide, reach, true), L::CouldNotHide, "never private for a flag that did not hold");
        }
        // CA-A4's words.
        assert_eq!(L::Private.words(), "Private · only you can see this");
        assert_eq!(L::Visible.words(), "Visible · others can see this in screen shares and recordings");
        assert_eq!(L::NotChecked.words(), "Not checked on this Mac");
        assert_eq!(L::MayShow.words(), "Whole-screen shares may show this · share one window or a tab");
        assert_eq!(L::BlackBox.words(), "Others see a black box here");
        // How far hiding goes, from what is detected and measured only.
        assert_eq!(reach(true, false, false, None), R::Covered, "Windows: the read-back says it");
        assert_eq!(reach(true, false, true, Some(true)), R::Covered, "a Mac that passed");
        assert_eq!(reach(true, false, true, None), R::NotChecked, "a Mac never checked");
        assert_eq!(reach(true, false, true, Some(false)), R::MeasuredVisible);
        assert_eq!(reach(true, false, false, Some(false)), R::MeasuredVisible);
        assert_eq!(reach(true, true, false, Some(false)), R::RemoteDesktop, "Remote Desktop is said first");
        assert_eq!(reach(false, false, false, None), R::Nothing);
    }
}
