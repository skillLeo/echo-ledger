//! Local, non-secret settings persisted as JSON in the app data dir. The device token lives in the keychain.

use std::collections::HashMap;
use std::path::Path;

use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::overlay::geometry::{Corner, PillPosition};
use crate::shortcuts::{Action, default_map};

/// "After each call" (contract 1.8.0-e; the call choice, docs/v2/copy/call-choice.md): a call is transcribed only with
/// the person's permission. `ask` (Ask me, default): the card asks, and with no answer within 8 s saves the audio only;
/// `always_transcribe` (Transcribe every call) and `always_audio` (Save audio only): no question, "Transcribing…" or
/// "Saved as audio" with Undo for 8 s. Don't record calls is `auto_mode` off ([`AfterEachCall`]).
/// v1.5's "Keep automatically" (`keep`) and "Ask me" both become `ask`: permission first.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AfterCall {
    #[default]
    #[serde(alias = "keep")]
    Ask,
    AlwaysTranscribe,
    AlwaysAudio,
}

impl AfterCall {
    /// Kept at once, without asking: `Some(transcribe)`; `None` when the card asks.
    pub fn keeps_at_once(self) -> Option<bool> {
        match self {
            AfterCall::Ask => None,
            AfterCall::AlwaysTranscribe => Some(true),
            AfterCall::AlwaysAudio => Some(false),
        }
    }
}

/// "When to ask" under Ask me (the call choice): after the call (the card, default) or at the start of the call (a 5 s
/// "Recording this call · Don't record" banner beside the pill; with no choice the call is saved as audio only).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AskWhen {
    #[default]
    After,
    Start,
}

/// "Open the call window" (flag `md_window`): for which calls it stays once the recording has begun. The question before that,
/// "Everybody said yes", always opens it. Where it doesn't stay, its small bar says that the recording goes on.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum CallWindowOpens {
    #[default]
    Always,
    /// Only for a call that is recorded into a person's or a project's file.
    WithFile,
    Never,
}

impl CallWindowOpens {
    pub fn stays(self, with_file: bool) -> bool {
        match self {
            Self::Always => true,
            Self::WithFile => with_file,
            Self::Never => false,
        }
    }
}

/// Which recordings keep screens while screen moments are on (SCR-01). Voice notes and dictation never do.
/// `calls` (the default): a call (detected, or a meeting app on when the recording started or during it); a recording
/// started by hand with no call on starts with screens off. `all_meetings`: every two-sided recording, also those
/// started by hand. The pill turns them on or off for the recording it controls either way.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ScreensDuring {
    #[default]
    Calls,
    AllMeetings,
}

/// "After each call" as Settings shows it: one choice of four. "Don't record calls" (`off`) is "Record calls
/// automatically" turned off (`auto_mode`): nothing is recorded by itself, a call recorded by hand still is, and the
/// choice made before (`after_call`) is kept for it and comes back when calls are recorded again.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AfterEachCall {
    Ask,
    AlwaysTranscribe,
    AlwaysAudio,
    Off,
}

/// What the person reads once when v1.5's "Keep automatically" became Ask me.
pub const AFTER_CALL_NOTICE: &str = "After each call now asks before transcribing. To transcribe every call as before, choose Transcribe every call";

/// "Hide EchoLedger from screen sharing" (v1.8.1, `privacy`): every window, only the floating ones, or none.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum ShareHiding {
    #[default]
    All,
    Floating,
    Off,
}

/// Windows before 10 version 2004 cannot leave a window out of a capture: a black box where EchoLedger is (the text
/// stays private), or the window shown as it is.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum OldWindowsSharing {
    #[default]
    BlackBox,
    Show,
}

/// Accepted values of `captionLines`.
pub const CAPTION_LINES: [u8; 3] = [2, 3, 5];
pub const DEFAULT_CAPTION_LINES: u8 = 3;

/// `captionLines` from a stored or requested value: 2, 3 or 5, anything else 3.
pub fn caption_lines_or_default(value: Option<u64>) -> u8 {
    value.and_then(|v| u8::try_from(v).ok()).filter(|v| CAPTION_LINES.contains(v)).unwrap_or(DEFAULT_CAPTION_LINES)
}

/// Caption text size (B4).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum CaptionSize {
    Small,
    #[default]
    Medium,
    Large,
}

/// Caption overlay width (B4).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum CaptionWidth {
    Narrow,
    #[default]
    Normal,
    Wide,
}

/// Accepted `autoHideSeconds`: never, or after 5 / 10 / 30 s without new captions.
pub const CAPTION_AUTO_HIDE: [u16; 4] = [0, 5, 10, 30];
pub const CAPTION_OPACITY_MIN: u8 = 40;
pub const CAPTION_OPACITY_MAX: u8 = 100;

/// How the caption overlay looks (B4). Hidden from screen sharing is `hideFromSharing` (`privacy`); the position is
/// `overlayCorner` (or a drag); the line count is `captionLines`.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default, rename_all = "camelCase")]
pub struct CaptionStyle {
    pub size: CaptionSize,
    pub width: CaptionWidth,
    /// Background opacity in percent, 40-100.
    pub opacity: u8,
    /// One running line per speaker without the speaker labels.
    pub compact: bool,
    /// Hide the overlay after this many seconds without new captions; 0 keeps it shown.
    pub auto_hide_seconds: u16,
    /// "#rrggbb", or none for the theme colour.
    pub me_color: Option<String>,
    pub client_color: Option<String>,
}

impl Default for CaptionStyle {
    fn default() -> Self {
        Self {
            size: CaptionSize::Medium,
            width: CaptionWidth::Normal,
            opacity: 85,
            compact: false,
            auto_hide_seconds: 0,
            me_color: None,
            client_color: None,
        }
    }
}

/// `#rrggbb` (any case).
pub fn is_hex_colour(value: &str) -> bool {
    value.len() == 7 && value.starts_with('#') && value[1..].chars().all(|c| c.is_ascii_hexdigit())
}

impl CaptionStyle {
    /// Why this style cannot be saved, if it cannot.
    pub fn problem(&self) -> Option<&'static str> {
        if !(CAPTION_OPACITY_MIN..=CAPTION_OPACITY_MAX).contains(&self.opacity) {
            return Some("Choose an opacity between 40 and 100 %.");
        }
        if !CAPTION_AUTO_HIDE.contains(&self.auto_hide_seconds) {
            return Some("Choose never, 5, 10 or 30 seconds.");
        }
        if [&self.me_color, &self.client_color].iter().any(|c| c.as_deref().is_some_and(|c| !is_hex_colour(c))) {
            return Some("Choose a colour like #3b82f6.");
        }
        None
    }

    /// The style with each out-of-range value replaced by its default (used when loading a file).
    pub fn sanitized(mut self) -> Self {
        let defaults = Self::default();
        if !(CAPTION_OPACITY_MIN..=CAPTION_OPACITY_MAX).contains(&self.opacity) {
            self.opacity = defaults.opacity;
        }
        if !CAPTION_AUTO_HIDE.contains(&self.auto_hide_seconds) {
            self.auto_hide_seconds = 0;
        }
        self.me_color = self.me_color.filter(|c| is_hex_colour(c));
        self.client_color = self.client_color.filter(|c| is_hex_colour(c));
        self
    }
}

/// Decodes `captionStyle` key by key, like the settings themselves: one bad value costs that value only.
fn tolerant_caption_style(value: Value) -> Value {
    let Value::Object(file) = value else { return serde_json::to_value(CaptionStyle::default()).unwrap_or(Value::Null) };
    let Ok(Value::Object(mut merged)) = serde_json::to_value(CaptionStyle::default()) else { return Value::Null };
    for (key, value) in file {
        let previous = merged.insert(key.clone(), value);
        if serde_json::from_value::<CaptionStyle>(Value::Object(merged.clone())).is_err() {
            match previous {
                Some(previous) => merged.insert(key, previous),
                None => merged.remove(&key),
            };
        }
    }
    let style = serde_json::from_value::<CaptionStyle>(Value::Object(merged)).unwrap_or_default().sanitized();
    serde_json::to_value(style).unwrap_or(Value::Null)
}

/// The language choices offered (docs/API.md "Languages", since v1.2): English, Urdu and Arabic first, then the
/// More languages. Anything else is Auto. Urdu and Arabic always allow English words inside.
pub const LANGUAGES: [&str; 11] = ["en", "ur", "ar", "fr", "de", "es", "it", "pt", "nl", "tr", "ru"];

/// The main choices the recording pill steps through (Auto first, then these).
pub const MAIN_LANGUAGES: [&str; 3] = ["en", "ur", "ar"];

/// A stored or requested language: one of [`LANGUAGES`], else none (Auto). v1.1 values read as today, like the
/// server: Hindi is Urdu, a mixed choice keeps its non-English language ("en+ur" is Urdu), regions are dropped.
pub fn language_or_none(value: Option<&str>) -> Option<String> {
    let value = value?.trim().to_ascii_lowercase();
    let codes: Vec<&str> = value
        .split('+')
        .map(str::trim)
        .filter(|c| !c.is_empty())
        .map(|c| c.split(['-', '_']).next().unwrap_or(c))
        .map(|c| match c {
            "hi" | "hin" | "hindi" | "urd" | "urdu" => "ur",
            "eng" | "english" => "en",
            "ara" | "arabic" => "ar",
            other => other,
        })
        .filter(|c| LANGUAGES.contains(c))
        .collect();
    let chosen = codes.iter().find(|c| **c != "en").or(codes.first())?;
    Some((*chosen).to_string())
}

/// The short label of a language on chips: "UR", "Auto" for none.
pub fn language_chip(value: Option<&str>) -> String {
    match language_or_none(value) {
        Some(code) => code.to_ascii_uppercase(),
        None => "Auto".to_string(),
    }
}
/// Keeps the shortcut entries this version knows (action name and a text accelerator).
fn known_shortcuts(value: Value) -> Value {
    let Value::Object(map) = value else { return value };
    map.into_iter()
        .filter(|(action, accelerator)| accelerator.is_string() && serde_json::from_value::<Action>(Value::String(action.clone())).is_ok())
        .collect::<serde_json::Map<_, _>>()
        .into()
}

/// Keeps the auto-record switches of call apps this version knows, with a boolean value.
fn known_app_switches(value: Value) -> Value {
    let Value::Object(map) = value else { return Value::Object(serde_json::Map::new()) };
    map.into_iter()
        .filter(|(app, on)| on.is_boolean() && crate::detect::classify::SourceApp::from_wire(app).is_some_and(|a| a.desktop_knows()))
        .collect::<serde_json::Map<_, _>>()
        .into()
}

/// Keeps the list entries that parse; drops the others one by one.
fn parsable_list<T: serde::de::DeserializeOwned>(value: Value) -> Value {
    let Value::Array(items) = value else { return Value::Array(Vec::new()) };
    items.into_iter().filter(|item| serde_json::from_value::<T>(item.clone()).is_ok()).collect::<Vec<_>>().into()
}

/// Keeps the site rules that parse; drops the others one by one.
fn parsable_site_rules(value: Value) -> Value {
    let Value::Array(rules) = value else { return Value::Array(Vec::new()) };
    rules.into_iter().filter(|rule| serde_json::from_value::<crate::detect::sites::SiteRule>(rule.clone()).is_ok()).collect::<Vec<_>>().into()
}

#[derive(Clone, Debug, Serialize, Deserialize, PartialEq)]
#[serde(default, rename_all = "camelCase")]
pub struct Settings {
    pub server_url: Option<String>,
    /// SPKI pins received at pairing ("sha256/<base64>").
    pub pins: Vec<String>,
    pub device_id: Option<String>,
    pub device_name: Option<String>,
    /// A fresh id made at each sign-in and forgotten at sign-out (2.0.0-p): what the window keeps for one sign-in only
    /// (whose My views it showed last) is tied to it, so another sign-in, or none, never reads it.
    pub sign_in_id: Option<String>,
    /// This install's id (v1.6, P3, `identity`): made once, sent with every sign-in; never exported.
    pub install_id: Option<String>,
    pub shortcuts: HashMap<Action, String>,
    /// The default keys moved so far (`shortcuts::MOVED_KEYS`): each moves once, so keys the person sets back stay. A new
    /// install starts with the new keys (the latest); a file written before it has none ([`Settings::from_value`]: 0).
    pub shortcuts_version: u32,
    /// Show live captions automatically when a recording starts.
    pub captions_on_record: bool,
    /// Detect WhatsApp / Zoom / Meet mic use and record automatically.
    pub auto_mode: bool,
    /// Coach's "Help on every call automatically": a call recorded by itself starts Live Assist on that
    /// recording, with no prep, while live_assist is on. Off unless turned on (it uses the plan's Live Assist minutes).
    pub assist_every_call: bool,
    /// "Recording reminder" (PR-H07): when a call starts recording, the pill says "Let them know you're recording" for
    /// a few seconds. On unless turned off ("Remind me" is the default; a file from before it reminds too).
    pub recording_reminder: bool,
    /// Per call app (`source_app` wire value): `false` keeps auto mode from recording it. Missing apps are on.
    pub auto_record_apps: HashMap<String, bool>,
    /// Which EchoLedger windows are left out of screen shares (WDA_EXCLUDEFROMCAPTURE / NSWindowSharingNone); replaces
    /// v1.8's `contentProtection` (floating windows only), see [`Settings::from_value`].
    /// Since v2.0 it covers only the other floating windows, and since 2.0.14 (the capture policy) only Live Translate:
    /// the recording controls, the after-call card and the dictation box are always shown; the main window, the Live
    /// Assist card and the captions have their own choices below.
    pub hide_from_sharing: ShareHiding,
    /// The main window is hidden from screen shares, and until when (v2.0); none: shown in screen shares (the default).
    pub main_share_hide: Option<crate::privacy::share::MainHide>,
    /// The one-time notice on the main window after the v2.0 update ([`crate::privacy::share::SHARE_NOTICE`]); cleared
    /// once closed or answered.
    pub share_notice: bool,
    /// Windows before build 19041: a black box (default) or shown normally.
    pub old_windows_sharing: OldWindowsSharing,
    /// "I share one window or a tab" (macOS): whole-screen shares are not watched for, the windows stay on screen.
    pub share_one_window: bool,
    /// "Send diagnostics": Share Check results (system, app version, method, result; never pictures or titles) go to
    /// the server. Off until the person turns it on.
    pub send_diagnostics: bool,
    pub overlay_corner: Corner,
    pub autostart: bool,
    /// FIX-11: EchoLedger's icon in the Mac menu bar (asked in setup; recommended), or in Windows' notification area.
    /// Always shown while recording.
    pub menu_bar_icon: bool,
    /// FIX-11: the recording's time beside the menu bar icon while it runs (in the icon's tooltip on Windows).
    pub menu_bar_timer: bool,
    /// FIX-11: the Activity number on the app's icon in the Dock (the rail's).
    pub dock_badge: bool,
    /// FIX-12 (Windows): ✕ quits instead of keeping EchoLedger in the notification area ("When I close the window").
    pub close_quits: bool,
    /// FIX-12 (Windows): the first ✕ said EchoLedger keeps running.
    pub close_tip_shown: bool,
    /// FIX-12 (Windows): the tip that Windows hides new tray icons was shown, once after install.
    pub tray_tip_shown: bool,
    /// "type" (keystrokes into the focused app) | "clipboard"
    pub dictation_output: String,
    /// Default client whose keyterms boost accuracy.
    pub client_id: Option<String>,
    /// One-time consent acknowledgement for recording calls (shown once, never nags).
    pub consent_acknowledged: bool,
    /// What happens when a call ends ("After each call", with `auto_mode` for Don't record calls): the card asks
    /// (Ask me), or the call is transcribed or saved as audio only without a question.
    pub after_call: AfterCall,
    /// v1.5's "Keep automatically" became Ask me (contract 1.8.0-e): the person is told once, with Transcribe every call one
    /// tap away ([`AFTER_CALL_NOTICE`]). Cleared once answered.
    pub after_call_notice: bool,
    /// "When to ask" under Ask me (the call choice).
    pub ask_when: AskWhen,
    /// "Open the call window".
    pub call_window_opens: CallWindowOpens,
    /// The card's first-time line ("You can change this in Settings › After each call.") was shown.
    pub card_hint_seen: bool,
    /// The same choice made on the card this many times in a row ("Always do this?" after 3).
    pub card_streak: Option<crate::after_call::CardStreak>,
    /// "Always do this?" was offered (once, ever).
    pub always_offered: bool,
    /// Automatic call recordings shorter than this many seconds are skipped quietly (0 = never; v1.5, `skipped`).
    pub skip_calls_shorter_than_s: u32,
    /// Offer the "Record / Ignore / Always ignore" chip when an unrecognised app holds the mic and plays audio. A page in a
    /// browser is asked about without it too (`detect::decide::asks_about`).
    pub ask_unknown_apps: bool,
    /// User site rules only (built-ins live in `detect::sites`); a user rule with a built-in's id replaces it.
    pub site_rules: Vec<crate::detect::sites::SiteRule>,
    /// Visible caption lines in the overlay: 2, 3 or 5 (anything else loads as 3).
    pub caption_lines: u8,
    /// Physical desktop px of the recording pill's top-left corner; set only when the user drags the pill.
    pub pill_position: Option<PillPosition>,
    /// Where the pill was last left on each display, the newest first (the pill moved to a display goes back there).
    pub pill_displays: Vec<crate::overlay::geometry::DisplaySpot>,
    /// Where the Live Assist card was dragged to (its top-left corner, like the pill's); none: top-centre. Used while no
    /// pill is on the screen; with the pill, [`Self::assist_card_offset`].
    pub assist_card_position: Option<PillPosition>,
    /// Where the person left the Live Assist card relative to the pill's window (its top-left from the pill's, logical
    /// px; PILL-06, `overlay::stack`); none: in the pill's stack.
    pub assist_card_offset: Option<PillPosition>,
    /// The Live Assist card's answer style (`keywords` | `outline` | `full` | `natural`) last chosen during a call; the next
    /// call starts with it.
    pub assist_hint_level: Option<String>,
    /// The Live Assist card's thinking level (`less` | `medium` | `more`) last chosen during a call; the next call starts
    /// with it.
    pub assist_thinking: Option<String>,
    /// The answer language chosen under each prep's boxes (`english` | `roman_urdu` | `urdu` | `arabic`), by prep id;
    /// a prep not here answers in the relay's English. The newest [`crate::assist::live::MAX_ANSWER_LANGUAGES`] are kept.
    pub assist_answer_languages: std::collections::BTreeMap<String, String>,
    /// The prep's "Screen help" switch: screen help comes on as each call's Call Assistant starts (off by default; the
    /// card turns it on or off during a call).
    pub assist_screen_help: bool,
    /// Let my phone press Help me now (V23-33): while Show on my phone is on, the phone may press Help me now and the
    /// card's chips (`companion_offer.allow_companion_actions`). On by default.
    pub assist_phone_actions: bool,
    /// Settings › Privacy › Send error reports (error_reports.rs): a panic or a window's uncaught error goes to the
    /// desktop's error reports, without its text. On by default; this computer only.
    pub error_reports: bool,
    /// What screen help looks at first: `auto` (the window being shared, else the meeting window), `meeting`, `mine`
    /// (the window in front) or `ask` (the person picks each call). On this computer only (`call_prefs::DEVICE_ONLY`).
    pub screen_help_target: String,
    /// The card's saved choices were set back to Natural once, with the new card (CA-A2): never again after that.
    pub assist_style_reset: bool,
    /// The card suggested headphones once, when the microphone heard the other side through the speakers (V23-27):
    /// never again on this computer.
    pub assist_headphones_tip: bool,
    /// The same for the captions; none: in the pill's stack (with no pill, `overlay_corner`).
    pub caption_offset: Option<PillPosition>,
    /// Where the person dragged or resized the captions to, and their size (`overlay::place`); none: in the pill's stack,
    /// or in `overlay_corner` with no pill, at the size the caption settings give.
    pub caption_place: Option<crate::overlay::place::WindowPlace>,
    /// `caption_place` already holds the captions' screen-share line (`ca_privacy_v2`): a place saved before grew by it
    /// once (`privacy::flag_changed`), so its lines keep their room.
    pub caption_place_share_line: bool,
    /// `ca_privacy_v2` turned "Private during calls" on once for a person who had the live words shown (V23-11's
    /// one-time migration); never again after that, whatever they choose.
    pub private_calls_migrated: bool,
    /// The one-time line after that migration ([`crate::privacy::share::PRIVATE_CALLS_NOTICE`]); cleared once closed.
    pub private_calls_notice: bool,
    /// The same for the Live Assist card; none: as `assist_card_offset` and `assist_card_position` say.
    pub assist_card_place: Option<crate::overlay::place::WindowPlace>,
    /// Small by default (RD-1, `ui_compact_floating`): where the captions and the card were left on each display, and
    /// their size there (`overlay::floating`). Apart from `caption_place` and `assist_card_place`, which the windows use
    /// with the flag off.
    pub floating_places: crate::overlay::compact::FloatPlaces,
    /// Where the person dragged the dictation capsule to (its size is its own); none: beside the pill, or top-centre on
    /// the corner's side with no pill.
    pub dictation_place: Option<crate::overlay::place::WindowPlace>,
    /// Where the person dragged the card after a call to (its size is its own); none: beside the pill.
    pub after_call_place: Option<crate::overlay::place::WindowPlace>,
    /// macOS only: read browser tab addresses through Apple Events to identify call sites; ignored on Windows.
    pub browser_automation: bool,
    /// macOS: the Automation permission was asked once, as the "Record?" prompt first named a browser (CA-A6); never
    /// asked again by itself (Settings › Read browser tab addresses still turns it on).
    pub browser_automation_asked: bool,
    /// Size, width, opacity, compact mode, auto-hide and speaker colours of the caption overlay.
    pub caption_style: CaptionStyle,
    /// Microphone to record (Windows endpoint id / macOS device UID); none follows the system default. A device
    /// that is not connected falls back to the default.
    pub input_device: Option<String>,
    /// Warn when a call recording has not heard the other side for 30 seconds.
    pub far_side_warning: bool,
    /// Language of new recordings: none (the client's or the console default, else automatic), `en`, `ur`, `hi` or `en+ur`.
    pub transcription_language: Option<String>,
    /// `toggle` (press to start, press again to type) or `push_to_talk` (hold the shortcut while speaking).
    pub dictation_mode: String,
    /// Tidy spacing, punctuation and capitals and drop filler words (B14).
    pub dictation_cleanup: bool,
    /// A short sound when dictation starts and stops.
    pub dictation_sounds: bool,
    /// Dictionary and replacements: `when I say X, write Y`.
    pub dictation_replacements: Vec<crate::dictation::rules::Replacement>,
    /// Voice snippets: saying the trigger inserts the text.
    pub dictation_snippets: Vec<crate::dictation::rules::Snippet>,
    /// App lock (B16): Windows Hello / Touch ID or the PIN when the app opens and after [Self::lock_after_minutes].
    pub app_lock: bool,
    /// Minutes without use before the app locks; 0 = only when it starts or with Lock now.
    pub lock_after_minutes: u32,
    /// Show new activity (transcript ready, upload failed, ...) as OS notifications (B18).
    pub activity_notifications: bool,
    /// No OS notifications between [Self::quiet_from] and [Self::quiet_to] (local "HH:MM").
    pub quiet_hours: bool,
    pub quiet_from: String,
    pub quiet_to: String,
    /// Notification categories (Phase 1C) by wire name (`notifications::Category`): `false` turns one off; missing is on.
    pub notification_categories: HashMap<String, bool>,
    /// The sound of each category where the system plays one; missing is on.
    pub notification_sounds: HashMap<String, bool>,
    /// The first-run wizard (B19) was finished or skipped. Installs paired before v1.1 count as done.
    pub onboarding_done: bool,
    /// Screen moments (v1.5): keep what was on the meeting's screen during call recordings.
    pub screen_moments: bool,
    /// What screen moments capture: `meeting_window` (the meeting app's window) or `whole_screen` (the screen it is on).
    pub screen_target: String,
    /// Apps never captured, by process or app name; password managers by default.
    pub screen_excluded_apps: Vec<String>,
    /// Meeting apps (a recording's source app: `zoom`, `google_meet`…) whose slides are not captured automatically
    /// (the pill's "Capture slides automatically", MOM-01); only "Capture screen now" keeps a screen of them.
    pub screen_auto_off: Vec<String>,
    /// Which recordings start with screens on (SCR-01): calls only, unless the person chose every meeting. A file from
    /// before it has none, so it reads as calls; a `screenMoments: false` there stays off.
    pub screens_during: ScreensDuring,
}

impl Default for Settings {
    fn default() -> Self {
        Self {
            server_url: None,
            pins: vec![],
            device_id: None,
            device_name: None,
            sign_in_id: None,
            install_id: None,
            shortcuts: default_map(),
            shortcuts_version: crate::shortcuts::SHORTCUTS_VERSION,
            captions_on_record: true,
            auto_mode: true, // recording calls is the core feature; the recording indicator and tray state stay visible
            assist_every_call: false,
            recording_reminder: true,
            auto_record_apps: HashMap::new(),
            hide_from_sharing: ShareHiding::All,
            main_share_hide: None,
            share_notice: false,
            old_windows_sharing: OldWindowsSharing::BlackBox,
            share_one_window: false,
            send_diagnostics: false,
            overlay_corner: Corner::BottomRight,
            autostart: false,
            menu_bar_icon: true,
            menu_bar_timer: true,
            dock_badge: true,
            close_quits: false,
            close_tip_shown: false,
            tray_tip_shown: false,
            dictation_output: "type".into(),
            client_id: None,
            consent_acknowledged: false,
            // Also what a file from before v1.5 (askBeforeSaving / decisionTimeout, no afterCall) loads as: permission
            // first (contract 1.8.0-e). The old keys are read and ignored.
            after_call: AfterCall::Ask,
            after_call_notice: false,
            ask_when: AskWhen::After,
            call_window_opens: CallWindowOpens::Always,
            card_hint_seen: false,
            card_streak: None,
            always_offered: false,
            skip_calls_shorter_than_s: crate::skipped::DEFAULT_SHORTER_THAN_S,
            ask_unknown_apps: false,
            site_rules: Vec::new(),
            caption_lines: DEFAULT_CAPTION_LINES,
            pill_position: None,
            pill_displays: Vec::new(),
            assist_card_position: None,
            assist_card_offset: None,
            assist_hint_level: None,
            assist_thinking: None,
            assist_answer_languages: std::collections::BTreeMap::new(),
            assist_screen_help: false,
            assist_phone_actions: true,
            error_reports: true,
            screen_help_target: "auto".into(),
            assist_style_reset: false,
            assist_headphones_tip: false,
            caption_offset: None,
            caption_place: None,
            caption_place_share_line: false,
            private_calls_migrated: false,
            private_calls_notice: false,
            assist_card_place: None,
            floating_places: crate::overlay::compact::FloatPlaces::default(),
            dictation_place: None,
            after_call_place: None,
            browser_automation: false,
            browser_automation_asked: false,
            caption_style: CaptionStyle::default(),
            input_device: None,
            far_side_warning: true,
            transcription_language: None,
            dictation_mode: "toggle".into(),
            dictation_cleanup: true,
            dictation_sounds: true,
            dictation_replacements: Vec::new(),
            dictation_snippets: Vec::new(),
            app_lock: false,
            lock_after_minutes: 5,
            activity_notifications: true,
            quiet_hours: false,
            quiet_from: "22:00".into(),
            quiet_to: "07:00".into(),
            notification_categories: HashMap::new(),
            notification_sounds: HashMap::new(),
            onboarding_done: false,
            screen_moments: true,
            screen_target: crate::screens::privacy::MEETING_WINDOW.into(),
            screen_excluded_apps: crate::screens::privacy::DEFAULT_EXCLUDED.iter().map(|s| s.to_string()).collect(),
            screen_auto_off: Vec::new(),
            screens_during: ScreensDuring::Calls,
        }
    }
}

/// Screen help's "Looks at" choices (`Settings::screen_help_target`).
pub const SCREEN_HELP_TARGETS: [&str; 4] = ["auto", "meeting", "mine", "ask"];

/// `screenTarget` from a stored or requested value: `whole_screen`, anything else the meeting window.
pub fn screen_target_or_default(value: Option<&str>) -> &'static str {
    match value {
        Some(crate::screens::privacy::WHOLE_SCREEN) => crate::screens::privacy::WHOLE_SCREEN,
        _ => crate::screens::privacy::MEETING_WINDOW,
    }
}

impl Settings {
    /// The sign-in of `before` again (its server, pins, device and sign-in id), every other setting as it is now: what a
    /// sign-in that could not be taken over leaves.
    pub fn keep_sign_in_of(&mut self, before: &Settings) {
        self.server_url = before.server_url.clone();
        self.pins = before.pins.clone();
        self.device_id = before.device_id.clone();
        self.device_name = before.device_name.clone();
        self.sign_in_id = before.sign_in_id.clone();
    }

    /// "After each call" as Settings shows it (Don't record calls when calls are not recorded by themselves).
    pub fn after_each_call(&self) -> AfterEachCall {
        if !self.auto_mode {
            return AfterEachCall::Off;
        }
        match self.after_call {
            AfterCall::Ask => AfterEachCall::Ask,
            AfterCall::AlwaysTranscribe => AfterEachCall::AlwaysTranscribe,
            AfterCall::AlwaysAudio => AfterEachCall::AlwaysAudio,
        }
    }

    /// Chooses "After each call": Don't record calls turns automatic recording off and keeps the choice made before;
    /// any other value records calls again with that choice. Choosing answers the one-time notice about it.
    pub fn set_after_each_call(&mut self, value: AfterEachCall) {
        match value {
            AfterEachCall::Off => self.auto_mode = false,
            AfterEachCall::Ask => (self.auto_mode, self.after_call) = (true, AfterCall::Ask),
            AfterEachCall::AlwaysTranscribe => (self.auto_mode, self.after_call) = (true, AfterCall::AlwaysTranscribe),
            AfterEachCall::AlwaysAudio => (self.auto_mode, self.after_call) = (true, AfterCall::AlwaysAudio),
        }
        self.after_call_notice = false;
    }

    /// Loads `settings.json`. A missing, empty or non-object file gives the defaults; inside an object, one bad
    /// value never discards the rest of the file (see [`Settings::from_value`]).
    pub fn load(path: &Path) -> Self {
        std::fs::read(path).ok().and_then(|bytes| serde_json::from_slice::<Value>(&bytes).ok()).map(Self::from_value).unwrap_or_default()
    }

    /// Tolerant decoding (A6.DR13): starts from the defaults and takes each key of the file only if the settings
    /// still decode with it, so an unknown enum value from a newer build or a hand edit costs that one key, never
    /// the pairing. Unknown shortcut actions and unparsable site rules are dropped one by one; `captionLines`
    /// outside 2 / 3 / 5 becomes 3.
    pub fn from_value(value: Value) -> Self {
        let Value::Object(file) = value else { return Self::default() };
        // A file from before the wizard (B19) that is already paired: the person has set EchoLedger up.
        let set_up_before = !file.contains_key("onboardingDone") && file.get("deviceId").is_some_and(|v| !v.is_null());
        // v1.8's "Show during screen share" (`contentProtection: false`) kept the floating windows in shares, and the main
        // window was in them anyway: that person keeps seeing both, so Off. Everyone else gets the new default (All).
        let showed_in_shares = !file.contains_key("hideFromSharing") && file.get("contentProtection") == Some(&Value::Bool(false));
        // A file from before v2.0's per-window choices (any of "all", "floating", "off", or v1.8's key): the main window is
        // shown in screen shares, and the person is told once. (The Live Assist card and the captions are hidden at every
        // start: showing them is never kept in this file.)
        let before_per_window = (file.contains_key("hideFromSharing") || file.contains_key("contentProtection")) && !file.contains_key("shareNotice");
        // v1.5's "Keep automatically" reads as Ask me: the person is told once.
        let kept_automatically = file.get("afterCall").and_then(Value::as_str) == Some("keep");
        // The default keys moved so far: a file from before the first move has no version (0), so its keys move.
        let shortcuts_from = file.get("shortcutsVersion").and_then(Value::as_u64).map_or(0, |v| u32::try_from(v).unwrap_or(u32::MAX));
        let Ok(Value::Object(mut merged)) = serde_json::to_value(Self::default()) else { return Self::default() };
        for (key, value) in file {
            let value = match key.as_str() {
                "shortcuts" => known_shortcuts(value),
                "siteRules" => parsable_site_rules(value),
                "autoRecordApps" => known_app_switches(value),
                "notificationCategories" | "notificationSounds" => crate::notifications::known_switches(value),
                "captionStyle" => tolerant_caption_style(value),
                "transcriptionLanguage" => language_or_none(value.as_str()).map_or(Value::Null, Value::from),
                "dictationMode" => Value::from(if value.as_str() == Some("push_to_talk") { "push_to_talk" } else { "toggle" }),
                "dictationReplacements" => parsable_list::<crate::dictation::rules::Replacement>(value),
                "dictationSnippets" => parsable_list::<crate::dictation::rules::Snippet>(value),
                "captionLines" => Value::from(caption_lines_or_default(value.as_u64())),
                "quietFrom" => Value::from(value.as_str().filter(|t| crate::activity::parse_hhmm(t).is_some()).unwrap_or("22:00")),
                "quietTo" => Value::from(value.as_str().filter(|t| crate::activity::parse_hhmm(t).is_some()).unwrap_or("07:00")),
                "skipCallsShorterThanS" => Value::from(
                    value.as_u64().and_then(|v| u32::try_from(v).ok()).filter(|v| crate::skipped::SHORTER_THAN_CHOICES.contains(v)).unwrap_or(crate::skipped::DEFAULT_SHORTER_THAN_S),
                ),
                "lockAfterMinutes" => Value::from(value.as_u64().and_then(|m| u32::try_from(m).ok()).filter(|m| crate::lock::LOCK_AFTER_CHOICES.contains(m)).unwrap_or(5)),
                "screenTarget" => Value::from(screen_target_or_default(value.as_str())),
                "screenExcludedApps" => {
                    let names: Vec<String> = value.as_array().map(|a| a.iter().filter_map(|v| v.as_str().map(str::to_string)).collect()).unwrap_or_default();
                    Value::from(crate::screens::privacy::tolerant_excluded(&names))
                }
                _ => value,
            };
            let previous = merged.insert(key.clone(), value);
            if serde_json::from_value::<Settings>(Value::Object(merged.clone())).is_err() {
                match previous {
                    Some(previous) => merged.insert(key, previous),
                    None => merged.remove(&key),
                };
            }
        }
        let mut settings: Settings = serde_json::from_value(Value::Object(merged)).unwrap_or_default();
        settings.onboarding_done |= set_up_before;
        settings.after_call_notice |= kept_automatically;
        if showed_in_shares {
            settings.hide_from_sharing = ShareHiding::Off;
        }
        if before_per_window {
            settings.main_share_hide = None;
            settings.share_notice = true;
        }
        // "Until I quit" ended when the last run did: this launch starts with the main window shown in screen shares.
        settings.main_share_hide = crate::privacy::share::at_launch(settings.main_share_hide);
        for action in crate::shortcuts::ADDED_LATER {
            if let Some(accelerator) = action.default_accelerator()
                && !settings.shortcuts.contains_key(&action)
            {
                // Keys the person already gave another action stay theirs: the new one starts cleared, never a clash.
                let taken = settings.shortcuts.iter().any(|(other, keys)| *other != action && crate::shortcuts::same_keys(keys, accelerator));
                settings.shortcuts.insert(action, if taken { String::new() } else { accelerator.to_string() });
            }
        }
        // Default keys that moved (Stop and save: ⌃⌥⌘R on a Mac): an old default follows, once; a chosen key stays.
        if shortcuts_from < crate::shortcuts::SHORTCUTS_VERSION {
            crate::shortcuts::move_defaults(&mut settings.shortcuts, shortcuts_from);
            settings.shortcuts_version = crate::shortcuts::SHORTCUTS_VERSION;
        }
        settings
    }

    pub fn save(&self, path: &Path) -> std::io::Result<()> {
        let tmp = path.with_extension("json.tmp");
        std::fs::write(&tmp, serde_json::to_vec_pretty(self)?)?;
        std::fs::rename(tmp, path)
    }
}

#[cfg(test)]
mod tests;
