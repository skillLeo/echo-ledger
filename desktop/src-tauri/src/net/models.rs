//! Wire types for docs/API.md. Library items keep every server field (flattened) for the UI.

use std::collections::HashMap;

use serde::{Deserialize, Serialize};

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct DeviceDto {
    pub id: String,
    pub name: String,
    pub platform: String,
    pub source_device: String,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct UploadConfig {
    pub chunk_size_bytes: u64,
    pub max_recording_bytes: u64,
    #[serde(default)]
    pub accepted_mimes: Vec<String>,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct ProviderConfig {
    pub provider: String,
    pub mode: String,
    #[serde(default)]
    pub required_artifacts: Option<Vec<String>>,
    #[serde(default)]
    pub preferred_primary: Option<String>,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct CaptionsConfig {
    pub channels: String,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct ServerConfig {
    pub device: DeviceDto,
    pub server_time: String,
    pub retention_days: u32,
    pub upload: UploadConfig,
    #[serde(default)]
    pub providers: HashMap<String, ProviderConfig>,
    #[serde(default)]
    pub captions: CaptionsConfig,
    /// The server's own public keys (the device security list). Absent or null: the server said nothing about them, and
    /// the stored pins stay; only a list, even an empty one, is followed (`net::pinning::follow_server`).
    #[serde(default)]
    pub pins: Option<Vec<String>>,
    /// The Live Assist relay host's public keys, its key and a backup (contract 1.9.0-g): sent while `live_assist` is on
    /// for the person. Empty or missing means Live Assist can't connect yet; never the server's `pins`.
    #[serde(default, deserialize_with = "lenient_list")]
    pub relay_pins: Vec<String>,
    /// `"1.1"` on v1.1 servers, absent on v1 servers (docs/API.md "Conventions").
    #[serde(default, deserialize_with = "lenient")]
    pub api_version: Option<String>,
    /// This month's usage and limit (since v1.1). A malformed block never breaks the config.
    #[serde(default, deserialize_with = "lenient")]
    pub usage: Option<UsageDto>,
    /// Bookmark tag presets (since v1.1).
    #[serde(default, deserialize_with = "lenient")]
    pub markers: Option<MarkersConfig>,
    /// How unsure words appear in copied text (since v1.3, plan A4).
    #[serde(default, deserialize_with = "lenient")]
    pub unsure: Option<UnsureConfig>,
    /// The workspace's plan and its features (since v1.5).
    #[serde(default, deserialize_with = "lenient")]
    pub plan: Option<PlanDto>,
    /// The device's workspace and its person's role there (since v1.5).
    #[serde(default, deserialize_with = "lenient")]
    pub workspace: Option<WorkspaceDto>,
    /// This version is below the minimum the admin set (since v1.6, P2.7); `null` when it is not.
    #[serde(default, deserialize_with = "lenient")]
    pub app_update: Option<AppUpdateDto>,
    /// A banner the admin put up for everyone (since v1.6, P2.7).
    #[serde(default, deserialize_with = "lenient")]
    pub announcement: Option<AnnouncementDto>,
    /// The server is in maintenance (since v1.6, P2.7): uploads wait.
    #[serde(default, deserialize_with = "lenient")]
    pub maintenance: Option<MaintenanceDto>,
    /// The interface flags for this person (contract 2.0.0-a), as sent: `ui_flags::UiFlags::read` makes them safe.
    #[serde(default)]
    pub ui_flags: Option<serde_json::Value>,
    /// The person chose "Switch back to classic" (contract 2.0.0-a); anything but `true` is off.
    #[serde(default, deserialize_with = "lenient_bool")]
    pub ui_classic: bool,
    /// The design switch (contract 2.0.0-g), as sent: `ui_flags::UiDesign::read` makes it safe.
    #[serde(default)]
    pub ui_design: Option<serde_json::Value>,
    /// `{"keep_hours": 168}` (contract 2.0.0-b): how long a deleted recording can be restored; read with
    /// [`ServerConfig::trash_keep_hours`].
    #[serde(default)]
    pub trash: Option<serde_json::Value>,
    /// The person's call settings (contract 2.0.0-w), only while their `call_rules` flag is on; none otherwise (and from
    /// an older server). Its `version` says when `GET /api/call-rules` is to be read again.
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub call_rules: Option<CallRulesConfig>,
    /// The support contact (`{"whatsapp": "+92 …", "whatsapp_url": "https://wa.me/…"}`), read with
    /// `crate::app_feedback::contact`; none from an older server, and a malformed one never breaks the config.
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub support: Option<crate::app_feedback::SupportConfig>,
    /// The person's sidebar (contract 2.0.0-cg), only while their `sidebar_custom` flag is on; none otherwise (and from
    /// an older server). Its `version` says when `GET /api/settings/sidebar` is to be read again (`crate::sidebar`).
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub sidebar: Option<SidebarConfig>,
}

/// `sidebar` in `GET /api/config` (contract 2.0.0-cg): `{"version": 4}`.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct SidebarConfig {
    #[serde(default, deserialize_with = "lenient")]
    pub version: Option<u64>,
}

/// `call_rules` in `GET /api/config` (contract 2.0.0-w; `preferences` since 2.0.0-x), each field read on its own.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct CallRulesConfig {
    /// `ask`, `always_transcribe`, `always_audio` or `dont_record`; none when the person never chose on any device.
    #[serde(default, deserialize_with = "lenient")]
    pub after_call: Option<String>,
    /// `after_call` or `at_start`.
    #[serde(default, deserialize_with = "lenient")]
    pub ask_when: Option<String>,
    /// `dont_keep` or `keep`.
    #[serde(default, deserialize_with = "lenient")]
    pub short_calls: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub short_call_seconds: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub version: Option<u64>,
    /// The choices that follow the account (2.0.0-x), as sent.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub preferences: Option<serde_json::Value>,
}

/// `GET /api/call-rules` (contract 2.0.0-w), and the answer of every route that changes the settings: the person's
/// settings and rules, contact, group, Source, then by name.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct CallRules {
    #[serde(default, deserialize_with = "lenient")]
    pub after_call: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub ask_when: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub short_calls: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub short_call_seconds: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub version: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub updated_at: Option<String>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub rules: Vec<CallRule>,
    /// The contacts and Sources whose "Always … for Ahmed?" offer was turned down (2.0.0-x), newest first, as sent.
    #[serde(default, deserialize_with = "lenient_list")]
    pub declined: Vec<serde_json::Value>,
    /// The choices that follow the account (2.0.0-x), as sent.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub preferences: Option<serde_json::Value>,
}

/// One call rule: for a contact (`number` and/or `name`), a contact group (Android only) or a Source (`source_app`).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct CallRule {
    pub id: String,
    /// `contact`, `group` or `source`.
    pub kind: String,
    #[serde(default, deserialize_with = "lenient")]
    pub number: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub name: Option<String>,
    /// `favourites`, `saved_contacts` or `unknown_numbers`.
    #[serde(default, deserialize_with = "lenient")]
    pub group: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub source_app: Option<String>,
    /// `ask`, `always_transcribe`, `always_audio` or `dont_record`.
    pub action: String,
    #[serde(default, deserialize_with = "lenient")]
    pub created_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub updated_at: Option<String>,
}

/// How long a deleted recording can be restored when the server does not say (contract 2.0.0-b): the server's own
/// default, `trash.keep_hours` 168 (7 days since RET-01).
pub const TRASH_KEEP_HOURS: u64 = 168;

impl ServerConfig {
    /// The interface flags of this config (contract 2.0.0-a).
    pub fn ui(&self) -> crate::ui_flags::UiFlags {
        crate::ui_flags::UiFlags::read(self.ui_flags.as_ref(), self.ui_classic).with_design(self.ui_design.as_ref())
    }

    /// How many hours a deleted recording can be restored (contract 2.0.0-b): 168 when the server is older or sends no
    /// usable whole number.
    pub fn trash_keep_hours(&self) -> u64 {
        self.trash.as_ref().and_then(|t| t.get("keep_hours")).and_then(serde_json::Value::as_u64).filter(|h| *h > 0).unwrap_or(TRASH_KEEP_HOURS)
    }
}

/// `PUT /api/account/ui`'s answer (contract 2.0.0-a): the new flags and choice.
#[derive(Clone, Debug, Default, Deserialize)]
pub struct UiAnswer {
    #[serde(default)]
    pub ui_flags: Option<serde_json::Value>,
    #[serde(default, deserialize_with = "lenient_bool")]
    pub ui_classic: bool,
    /// Since 2.0.0-g.
    #[serde(default)]
    pub ui_design: Option<serde_json::Value>,
}

/// `config.app_update` (docs/API.md "Updates, announcements and maintenance"). `refused`: the server answers this
/// version's other requests with `426 update_required` until it is updated.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct AppUpdateDto {
    #[serde(default)]
    pub minimum: String,
    #[serde(default)]
    pub required: bool,
    #[serde(default)]
    pub refused: bool,
    #[serde(default)]
    pub message: String,
    #[serde(default)]
    pub url: Option<String>,
}

/// `config.announcement`: `level` is `info` or `warning`; the banner stays until `until` (none: until it is taken down).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct AnnouncementDto {
    pub text: String,
    #[serde(default = "AnnouncementDto::default_level")]
    pub level: String,
    #[serde(default)]
    pub until: Option<String>,
}

impl AnnouncementDto {
    fn default_level() -> String {
        "info".into()
    }
}

/// `config.maintenance`: the server's message and when it should be back (none: not said).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct MaintenanceDto {
    #[serde(default)]
    pub message: String,
    #[serde(default)]
    pub until: Option<String>,
}

/// `config.unsure` (docs/API.md "GET /api/config"): `[?word]` (brackets), `word(?)` (suffix) or plain (off) in copies,
/// the confidence below which a word is unsure, and whether copies start with the note line.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct UnsureConfig {
    #[serde(default = "UnsureConfig::default_style")]
    pub style: String,
    #[serde(default = "UnsureConfig::default_threshold")]
    pub threshold: f64,
    #[serde(default = "UnsureConfig::default_note")]
    pub note: bool,
    #[serde(default)]
    pub note_text: String,
}

impl UnsureConfig {
    fn default_style() -> String {
        "brackets".into()
    }
    fn default_threshold() -> f64 {
        0.5
    }
    fn default_note() -> bool {
        true
    }
}

impl Default for UnsureConfig {
    fn default() -> Self {
        Self {
            style: Self::default_style(),
            threshold: Self::default_threshold(),
            note: Self::default_note(),
            note_text: "Note: [?word] = the transcription is unsure about this word; [unclear] = inaudible audio.".into(),
        }
    }
}

/// `config.markers` (docs/API.md "GET /api/config").
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct MarkersConfig {
    #[serde(default)]
    pub tags: Vec<String>,
}

impl ServerConfig {
    pub fn required_artifacts(&self, use_case: &str) -> Vec<String> {
        self.providers
            .get(use_case)
            .and_then(|p| p.required_artifacts.clone())
            .unwrap_or_else(|| vec!["primary".to_string()])
    }

    /// True when the server speaks the v1.1 contract (open sessions, `session_id` on `stt/token`, `POST /api/usage`).
    /// Absent `api_version` means a v1 server: the app then uses the v1 flows.
    pub fn is_v1_1(&self) -> bool {
        let Some(version) = self.api_version.as_deref() else { return false };
        let mut parts = version.trim().split('.').map(|p| p.parse::<u32>());
        match (parts.next(), parts.next()) {
            (Some(Ok(major)), Some(Ok(minor))) => (major, minor) >= (1, 1),
            (Some(Ok(major)), None) => major >= 2,
            _ => false,
        }
    }

    /// Whether the workspace's plan includes screen moments (since v1.5; a feature missing from the plan is on). `None`
    /// from a server without plans.
    pub fn screens_in_plan(&self) -> Option<bool> {
        self.plan.as_ref().map(|p| p.features.get("screen_moments") != Some(&false))
    }

    /// Whether the plan has `feature` (`live_translate`, `screen_moments`, `ai_notes`, `connector`): a server without
    /// plans, or a plan that does not name the feature, leaves it on.
    pub fn has_feature(&self, feature: &str) -> bool {
        self.plan.as_ref().is_none_or(|p| p.features.get(feature) != Some(&false))
    }
}

/// `config.plan` (since v1.5): the features (one missing from the map is on), the limits (`null` = no limit) and what
/// the workspace used. A malformed limits or used block is dropped on its own, never the features.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanDto {
    #[serde(default)]
    pub key: Option<String>,
    #[serde(default)]
    pub name: Option<String>,
    #[serde(default)]
    pub features: HashMap<String, bool>,
    #[serde(default, deserialize_with = "lenient")]
    pub limits: Option<PlanLimits>,
    #[serde(default, deserialize_with = "lenient")]
    pub used: Option<PlanUsed>,
}

/// `config.plan.limits` (since v1.5); `None` is no limit.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanLimits {
    #[serde(default)]
    pub monthly_minutes: Option<f64>,
    #[serde(default)]
    pub storage_bytes: Option<u64>,
    #[serde(default)]
    pub retention_days: Option<u32>,
    #[serde(default)]
    pub seats: Option<u32>,
}

/// `config.plan.used` (since v1.5): this month's minutes and the storage the workspace holds.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanUsed {
    #[serde(default)]
    pub minutes: Option<f64>,
    #[serde(default)]
    pub storage_bytes: Option<u64>,
}

/// `config.workspace` (since v1.5): the device's workspace and its person's role there (`owner`, `admin`, `member`
/// or `viewer`).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct WorkspaceDto {
    #[serde(default)]
    pub name: Option<String>,
    #[serde(default)]
    pub role: Option<String>,
}

/// The fields of `POST /api/sessions/{id}/screens` beside the image (since v1.5).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct ScreenUpload {
    pub at_ms: u64,
    pub width: u32,
    pub height: u32,
    pub trigger: String,
    pub sha256: String,
    /// The text read on the picture on this computer (since 2.0.0-ak, MOM-01c; `screens::ocr`); none sends none.
    pub ocr_text: Option<String>,
    /// The app and window it shows (since 2.1, AIX-01; `screens::about_screen`); none sends none.
    pub app: Option<String>,
    pub window_title: Option<String>,
}

/// Deserialises an optional value, turning a value of the wrong shape into `None` instead of failing the parent.
fn is_true(value: &bool) -> bool {
    *value
}

fn is_false(value: &bool) -> bool {
    !value
}

fn lenient<'de, D, T>(deserializer: D) -> Result<Option<T>, D::Error>
where
    D: serde::Deserializer<'de>,
    T: serde::de::DeserializeOwned,
{
    let value = Option::<serde_json::Value>::deserialize(deserializer)?;
    Ok(value.and_then(|v| serde_json::from_value(v).ok()))
}

/// Monthly limit state shown on every screen (`AppStatus.budget`).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum BudgetState {
    Ok,
    Warn,
    Reached,
}

impl BudgetState {
    /// From the last `config.usage`; `blocked` (a `403 budget_exceeded` since that config) forces `Reached`.
    pub fn from_usage(usage: Option<&UsageDto>, blocked: bool) -> Self {
        match usage {
            _ if blocked => Self::Reached,
            Some(u) if u.limit_reached => Self::Reached,
            Some(u) if u.warn => Self::Warn,
            _ => Self::Ok,
        }
    }
}

/// `config.usage` (docs/API.md "GET /api/config", since v1.1).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct UsageDto {
    pub month: String,
    pub time_zone: String,
    pub period_start: String,
    pub period_end: String,
    pub minutes: f64,
    pub cost_usd: f64,
    pub limit_minutes: Option<u64>,
    pub limit_usd: Option<f64>,
    pub warn_at_percent: u8,
    pub warn: bool,
    pub limit_reached: bool,
}

#[derive(Clone, Debug, Deserialize)]
pub struct RegisterResponse {
    pub device: DeviceDto,
    pub token: String,
    pub token_expires_at: Option<String>,
    pub config: ServerConfig,
}

/// What `POST /api/auth/password` sends besides the platform and versions (since v1.5).
#[derive(Clone, Copy, Debug)]
pub struct PasswordSignIn<'a> {
    pub email: &'a str,
    pub password: &'a str,
    pub otp: Option<&'a str>,
    pub name: &'a str,
}

/// The answer to a password sign-in: this computer's token (as from pairing), or a request for the two-factor code.
#[derive(Clone, Debug)]
pub enum PasswordAnswer {
    SignedIn(Box<RegisterResponse>),
    OtpRequired,
}

/// `GET /api/account` (since v1.5), handed to the account page as the server wrote it.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct AccountDto {
    #[serde(default)]
    pub name: String,
    #[serde(default)]
    pub email: String,
    #[serde(default)]
    pub email_verified: bool,
    #[serde(default)]
    pub two_factor: bool,
    #[serde(default)]
    pub google: bool,
    #[serde(default)]
    pub created_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub workspace: Option<AccountWorkspace>,
    #[serde(default)]
    pub deletes_at: Option<String>,
    /// The server's operator (v1.6 shell): the avatar menu then offers the console's admin panel. Missing (a server
    /// that does not say) is false, and the menu leaves it out.
    #[serde(default, alias = "is_super_admin", deserialize_with = "lenient_bool")]
    pub super_admin: bool,
    /// Every workspace the person belongs to (v1.6 shell, for the switcher); empty when the server does not list them.
    #[serde(default, deserialize_with = "lenient_list")]
    pub workspaces: Vec<AccountWorkspaceEntry>,
    /// The person's picture (since 2.0.0-l): a signed link and the version it is kept by; none shows the initials.
    #[serde(default)]
    pub avatar_url: Option<String>,
    #[serde(default)]
    pub avatar_version: Option<u64>,
    /// The account has a password (one made with Google may not); `None` from a server before 2.0.0-l.
    #[serde(default)]
    pub has_password: Option<bool>,
    /// How Arabic and Urdu speak of the person, `her` or `him`; `None`: not said.
    #[serde(default)]
    pub spoken_to_as: Option<String>,
    /// An email change waiting for its code, and until when.
    #[serde(default)]
    pub pending_email: Option<String>,
    #[serde(default)]
    pub pending_email_expires_at: Option<String>,
    /// The server takes phone passkeys (the desktop adds them on the website either way).
    #[serde(default)]
    pub passkeys_available: Option<bool>,
    /// The colour of the initials' circle without a photo, 0–7 (since 2.0.0-r, BE-06), picked once by the server so it
    /// is the same on every device; `None` (an older server, or anything else) lets the app derive one from the email.
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub avatar_color: Option<u8>,
    /// The apps' and the console's interface language, "en" or "ur" (since 2.0.0-r, BE-06): the same setting everywhere.
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub language: Option<String>,
    /// How long the person's recordings are kept and what goes (since 2.0.0-am, STO-A), the same on every device; `None`
    /// from an older server (or an answer this can't read), which leaves Settings' rows out.
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub retention: Option<Retention>,
}

/// `account.retention` and `GET /api/settings/retention` (2.0.0-am): the person's choice, what applies now and with no
/// choice, the plan's most, each choice and Custom…'s range, and how long Trash keeps what goes. Every `None` is sent to
/// the window as `null`, which means something there (never chose, never deleted, no limit).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct Retention {
    /// 1–3650 days, 0 for Never delete; `None` when the person never chose and the plan's days apply.
    #[serde(default, deserialize_with = "lenient")]
    pub days: Option<u32>,
    /// "audio" (transcripts, summaries and screens stay) or "all"; anything else reads as "audio", the default.
    #[serde(default = "audio_scope", deserialize_with = "retention_scope")]
    pub scope: String,
    /// What applies now; `None` when nothing is deleted.
    #[serde(default, deserialize_with = "lenient")]
    pub effective_days: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub default_days: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub max_days: Option<u32>,
    #[serde(default, deserialize_with = "lenient_bool")]
    pub never_allowed: bool,
    #[serde(default, deserialize_with = "lenient_list")]
    pub options: Vec<RetentionOption>,
    #[serde(default, deserialize_with = "lenient")]
    pub custom: Option<RetentionRange>,
    #[serde(default, deserialize_with = "lenient")]
    pub trash_days: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub trash_hours: Option<u32>,
}

/// One choice of `retention.options` (0 is Never delete): whether it can be chosen here, and the plan that allows it.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct RetentionOption {
    pub days: u32,
    #[serde(default, deserialize_with = "lenient_bool")]
    pub available: bool,
    #[serde(default, deserialize_with = "lenient")]
    pub lowest_plan: Option<String>,
}

/// Custom…'s range now (`retention.custom`).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct RetentionRange {
    pub min: u32,
    pub max: u32,
}

/// `GET /api/settings/retention/preview` (2.0.0-am): what a choice would move to Trash at the next run.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct RetentionPreview {
    #[serde(default)]
    pub days: u32,
    #[serde(default = "audio_scope", deserialize_with = "retention_scope")]
    pub scope: String,
    #[serde(default)]
    pub recordings: u64,
    #[serde(default)]
    pub bytes: u64,
    #[serde(default, deserialize_with = "lenient")]
    pub trash_days: Option<u32>,
}

fn audio_scope() -> String {
    "audio".to_string()
}

fn retention_scope<'de, D>(deserializer: D) -> Result<String, D::Error>
where
    D: serde::Deserializer<'de>,
{
    Ok(match lenient::<D, String>(deserializer)?.as_deref() {
        Some("all") => "all".to_string(),
        _ => audio_scope(),
    })
}

/// One of the person's workspaces in `account.workspaces` (v1.6 shell).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct AccountWorkspaceEntry {
    #[serde(default)]
    pub id: serde_json::Value,
    #[serde(default)]
    pub name: String,
    #[serde(default)]
    pub role: Option<String>,
    /// The one this device works in.
    #[serde(default)]
    pub current: Option<bool>,
}

/// A flag that is false unless the server sends `true` (anything else, `null` included, is false).
fn lenient_bool<'de, D>(deserializer: D) -> Result<bool, D::Error>
where
    D: serde::Deserializer<'de>,
{
    Ok(matches!(Option::<serde_json::Value>::deserialize(deserializer)?, Some(serde_json::Value::Bool(true))))
}

/// `account.workspace`: the device's workspace and the person's role in it.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct AccountWorkspace {
    #[serde(default)]
    pub id: serde_json::Value,
    #[serde(default)]
    pub name: String,
    #[serde(default)]
    pub role: String,
}

/// `POST /api/account/export` and `GET /api/account/export/{id}` (since v1.5).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct AccountExport {
    pub id: String,
    pub status: String,
    #[serde(default)]
    pub url: Option<String>,
    #[serde(default)]
    pub expires_at: Option<String>,
}

/// An export for AI the server makes on its queue (since 2.1, AIX-01): the `202` of
/// `GET /api/transcripts/{id}/export?format=ai_zip|ai_pdf` and `GET /api/ai-exports/{id}`.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct AiExport {
    pub id: String,
    /// `making`, `ready` or `failed`.
    pub status: String,
    /// The signed link to the file (no token), once `ready`.
    #[serde(default)]
    pub url: Option<String>,
    #[serde(default)]
    pub filename: Option<String>,
    #[serde(default)]
    pub expires_at: Option<String>,
    /// Why it failed, in the person's words.
    #[serde(default)]
    pub error: Option<String>,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct AudioSpec {
    pub encoding: String,
    pub sample_rate: u32,
    pub channels: u16,
    pub frame_ms: u32,
}

/// One streaming credential (docs/API.md "POST /api/stt/token"). Contains short-lived tokens only, in its address
/// (AssemblyAI, ElevenLabs), its `api_key` (Soniox's key since API 2.0.0-ck, sent with the connection) or, from an older
/// server, its first message (Soniox's key, which the app moves to the connection): its Debug leaves all of them out, so
/// no log ever holds one.
#[derive(Clone, Default, Serialize, Deserialize)]
pub struct Grant {
    pub channel: String,
    pub transport: String,
    #[serde(default)]
    pub protocol: Option<String>,
    #[serde(default)]
    pub ws_url: Option<String>,
    #[serde(default)]
    pub max_session_seconds: Option<u64>,
    /// The latest the socket may open with this grant (RFC 3339; 15 s after the answer since API 2.0.0-by): one that
    /// fails to open after it asks for a new token once (`stt::stream::run_session_into`).
    #[serde(default)]
    pub redeem_by: Option<String>,
    #[serde(default)]
    pub audio: Option<AudioSpec>,
    #[serde(default)]
    pub init_messages: Vec<serde_json::Value>,
    /// Soniox's temporary key (`soniox_rt_header` grants, API 2.0.0-ck): it goes with the connection as
    /// `Authorization: Bearer`, never in a message (`stt::stream::soniox_opening`).
    #[serde(default)]
    pub api_key: Option<String>,
}

impl std::fmt::Debug for Grant {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Grant")
            .field("channel", &self.channel)
            .field("transport", &self.transport)
            .field("protocol", &self.protocol)
            .field("ws_url", &self.ws_url.as_ref().map(|_| "…"))
            .field("max_session_seconds", &self.max_session_seconds)
            .field("redeem_by", &self.redeem_by)
            .field("audio", &self.audio)
            .field("init_messages", &self.init_messages.len())
            .field("api_key", &self.api_key.as_ref().map(|_| "…"))
            .finish()
    }
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct SttTokenResponse {
    pub provider: Option<String>,
    pub mode: String,
    pub expires_at: Option<String>,
    #[serde(default)]
    pub keyterms: Vec<String>,
    #[serde(default)]
    pub grants: Vec<Grant>,
    /// The grant the server keeps for this token (API 2.0.0-bx; only for an engine it pays for), named by every usage
    /// report of the run it starts, one with nothing used included.
    #[serde(default)]
    pub grant_id: Option<String>,
    /// Another engine can take over should this one refuse the stream as full: the app then asks again at once and names
    /// this one (`refused`). None from a server that never changes engines.
    #[serde(default)]
    pub other_engine: Option<bool>,
    /// Another engine stands behind this one (API 2.0.0-dd): it takes over when this one is lost before it began, or
    /// refuses for good.
    #[serde(default)]
    pub falls_back: bool,
    /// The server's choice of an engine may have taken its time (API 2.0.0-dd): the stream gets what was said since the
    /// token was asked for.
    #[serde(default)]
    pub keeps_sound: bool,
}

#[derive(Clone, Debug, Serialize)]
pub struct ArtifactDto {
    pub role: String,
    pub mime: String,
    pub codec: Option<String>,
    pub channels: u16,
    pub sample_rate: Option<u32>,
    pub size_bytes: u64,
    pub sha256: String,
    pub duration_ms: Option<u64>,
}

/// A bookmark on the recording's timeline (since v1.1): recorded time, optional preset tag and short note.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct MarkerDto {
    pub at_ms: u64,
    #[serde(default)]
    pub tag: Option<String>,
    #[serde(default)]
    pub note: Option<String>,
}

/// A paused stretch (since v1.1): at recorded time `at_ms` the recording paused for `paused_ms` of wall time.
/// The language chip changed during the recording (since v1.2): the recording time and the new language (none =
/// Auto). The server cuts the audio at these times and transcribes each piece in its language.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct LanguageMarkDto {
    pub at_ms: u64,
    pub language: Option<String>,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PauseDto {
    pub at_ms: u64,
    pub paused_ms: u64,
}

#[derive(Clone, Debug, Serialize)]
pub struct CreateSessionRequest {
    pub client_ref: String,
    pub source_app: String,
    /// Contract 2.0.0-ag (REC-02): "in_person" for Record now's recording in the room, so the server separates the
    /// speakers of its one channel; left out (null) for anything else. An older server ignores the key.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub recording_mode: Option<String>,
    pub client_id: Option<String>,
    /// Contract 2.0.0-dt: a person picked this project for this recording. Without it no share link of the project shows the
    /// recording before the project's maker said yes. Sent only when it is so; an older server ignores the key.
    #[serde(skip_serializing_if = "is_false")]
    pub client_picked: bool,
    pub title: Option<String>,
    pub started_at: String,
    pub ended_at: Option<String>,
    pub duration_ms: Option<u64>,
    pub language: Option<String>,
    pub artifacts: Vec<ArtifactDto>,
    /// Sent only when there are some, so a v1 server never sees the keys.
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub markers: Vec<MarkerDto>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub pauses: Vec<PauseDto>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub language_marks: Vec<LanguageMarkDto>,
    /// Who the recording was with, when this computer saw it (since v1.2: a meeting window's title).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub caller: Option<CallerDto>,
    /// Contract 1.8.0-e: `false` uploads the recording as audio only (no transcript); sent only then, since absent is
    /// `true` and older servers never see the key.
    #[serde(skip_serializing_if = "is_true")]
    pub transcribe: bool,
}

/// Open session (since v1.1): `POST /api/sessions` without the `artifacts` key, status `recording`. Created only
/// when live captions need a token.
#[derive(Clone, Debug, Serialize)]
pub struct OpenSessionRequest {
    pub client_ref: String,
    pub source_app: String,
    /// Contract 2.0.0-ag (REC-02): "in_person" for Record now's recording in the room, so the server separates the
    /// speakers of its one channel; left out (null) for anything else. An older server ignores the key.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub recording_mode: Option<String>,
    pub client_id: Option<String>,
    /// Contract 2.0.0-dt: a person picked this project for this recording. Without it no share link of the project shows the
    /// recording before the project's maker said yes. Sent only when it is so; an older server ignores the key.
    #[serde(skip_serializing_if = "is_false")]
    pub client_picked: bool,
    pub title: Option<String>,
    pub started_at: String,
    pub language: Option<String>,
}

/// `POST /api/sessions/{id}/finish` (since v1.1). `client_id` is sent only when `Some`: a present key (even
/// `null`) replaces the stored client, an absent key keeps it.
#[derive(Clone, Debug, Serialize)]
pub struct FinishSessionRequest {
    pub ended_at: String,
    pub duration_ms: u64,
    pub title: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub client_id: Option<Option<String>>,
    /// As on create; never without `client_id`. With a null one: a person picked no project (2.0.0-dv).
    #[serde(skip_serializing_if = "is_false")]
    pub client_picked: bool,
    /// The Keep card's language (since v1.1.2), always sent: null is automatic (the client's or the console default).
    pub language: Option<String>,
    pub artifacts: Vec<ArtifactDto>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub markers: Vec<MarkerDto>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub pauses: Vec<PauseDto>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub language_marks: Vec<LanguageMarkDto>,
    /// Who the recording was with, when this computer saw it (since v1.2: a meeting window's title).
    #[serde(skip_serializing_if = "Option::is_none")]
    pub caller: Option<CallerDto>,
    /// Contract 1.8.0-e: `false` uploads the recording as audio only (no transcript); sent only then, since absent is
    /// `true` and older servers never see the key.
    #[serde(skip_serializing_if = "is_true")]
    pub transcribe: bool,
}

/// Caller names (since v1.2): who a recording was with and where the name came from (`window_title` here).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct CallerDto {
    #[serde(default)]
    pub name: Option<String>,
    #[serde(default)]
    pub number: Option<String>,
    #[serde(default)]
    pub source: Option<String>,
}

/// One streaming period (socket open to close) for `POST /api/usage` (since v1.1); queued in `usage.json`.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct UsageReport {
    /// UUID v4 generated on the device; the server stores each id once.
    pub report_id: String,
    /// `live_captions` | `dictation` | `practice` | `game_translate` | `watch_translate`
    pub use_case: String,
    pub provider: String,
    #[serde(default)]
    pub session_id: Option<String>,
    pub streamed_ms: u64,
    /// Provider sockets in the period, 1-2.
    pub channels: u8,
    pub ended_at: String,
    /// The `grant_id` of the token the period streamed under (API 2.0.0-bx): the report counts against that grant, and
    /// one of 0 ms settles a token never used. Left out when the token had none (matched by time, as before).
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub grant_id: Option<String>,
}

/// The stored report as the server returns it (`201` new, `200` with `duplicate: true` for a repeat).
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct UsageReceipt {
    pub id: Option<String>,
    pub report_id: String,
    pub use_case: String,
    pub provider: String,
    pub session_id: Option<String>,
    pub streamed_ms: u64,
    pub channels: u8,
    pub billed_ms: Option<u64>,
    pub cost_usd: Option<f64>,
    pub occurred_at: Option<String>,
    pub duplicate: bool,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct UsageAnswer {
    #[serde(default)]
    pub report: UsageReceipt,
    #[serde(default, deserialize_with = "lenient")]
    pub usage: Option<UsageDto>,
}

/// `202` answer of `POST /api/recordings/{id}/complete`: `assembling` or `ready`.
#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct CompleteResponse {
    #[serde(default)]
    pub status: String,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct UploadState {
    pub chunk_size_bytes: u64,
    pub total_chunks: u64,
    #[serde(default)]
    pub received_chunks: Vec<u64>,
    pub status: String,
    /// A readable reason when `status` is `failed` (since v1.1), otherwise `null`.
    #[serde(default)]
    pub error: Option<String>,
}

#[derive(Clone, Debug, Default, Serialize, Deserialize)]
pub struct RecordingUpload {
    pub id: String,
    pub role: String,
    pub upload: UploadState,
}

#[derive(Clone, Debug, Deserialize)]
pub struct CreateSessionResponse {
    pub session: LibraryItem,
    pub recordings: Vec<RecordingUpload>,
    #[serde(default)]
    pub required_artifacts: Vec<String>,
}

/// Library item; `deleted == true` is a sync tombstone. Other fields pass through to the UI untouched.
#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct LibraryItem {
    pub id: String,
    #[serde(default)]
    pub deleted: bool,
    pub updated_at: String,
    #[serde(flatten)]
    pub rest: serde_json::Map<String, serde_json::Value>,
}

/// One of the person's lists (contract 2.0.0-m): a label with a name, a colour and its place in the Library's row.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct ListDto {
    /// The name in lower case: the list's key in the paths and in every label it matches.
    pub key: String,
    pub name: String,
    /// "#rrggbb", or none (drawn in the neutral colour).
    pub color: Option<String>,
    pub position: u32,
    /// The person's recordings in it, not in Trash.
    pub count: u64,
    /// Its icon (contract 2.0.0-ce): a name from the shared icon list, or none for its dot (and from an older server).
    #[serde(default)]
    pub icon: Option<String>,
}

/// `GET /api/lists`, `PUT /api/lists/order`.
#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct ListsResponse {
    pub data: Vec<ListDto>,
}

/// `POST /api/lists`, `PATCH /api/lists/{key}`.
#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct ListResponse {
    pub data: ListDto,
}

/// `DELETE /api/lists/{key}`: the recordings that lost the label.
#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct ListDeleted {
    pub key: String,
    pub changed: u64,
    /// Until when `POST /api/lists/{key}/restore` brings it back (contract 2.0.0-ce: a minute); none from an older server.
    #[serde(default)]
    pub restore_until: Option<String>,
}

/// `POST /api/lists/{key}/restore` (contract 2.0.0-ce): the list back, and the recordings that got its label again.
#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct ListRestored {
    pub data: ListDto,
    pub changed: u64,
}

/// `POST /api/lists/defaults` (contract 2.0.0-ce): the whole row of lists, and the keys of the defaults just added.
#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct ListDefaults {
    pub data: Vec<ListDto>,
    pub added: Vec<String>,
}

#[derive(Clone, Debug, Deserialize)]
pub struct LibraryResponse {
    pub data: Vec<LibraryItem>,
    pub next_cursor: Option<String>,
    pub server_time: String,
    /// The person's saved views' version (since 2.0.0-p): when it differs from the one the app has, it reads
    /// `GET /api/views` again. None from an older server.
    #[serde(default)]
    pub views_version: Option<u64>,
}

#[derive(Clone, Debug, Serialize, Deserialize)]
pub struct SegmentDto {
    pub channel: u8,
    pub speaker: String,
    pub start_ms: u64,
    pub end_ms: u64,
    pub text: String,
    /// Word timings as the server sent them (with `confidence` 0-1 when the engine scored the word).
    #[serde(default)]
    pub words: Vec<serde_json::Value>,
    /// The engine was not sure of this line (since v1.2); this app never sends it.
    #[serde(default, skip_serializing_if = "std::ops::Not::not")]
    pub uncertain: bool,
    /// Double-check: what a second engine heard on this line when it disagreed (since v1.2); never sent.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub check: Option<serde_json::Value>,
}

#[derive(Clone, Debug, Serialize)]
pub struct DeviceTranscript {
    pub kind: String,
    pub provider: String,
    pub language: Option<String>,
    pub segments: Vec<SegmentDto>,
}

/// `POST /api/devices/report` (since v1.5): what a device check found, sent only when the person chose to.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct DeviceReport {
    pub platform: &'static str,
    pub app_version: String,
    pub brand: Option<String>,
    pub model: String,
    pub os_version: String,
    pub checks: Vec<DeviceReportCheck>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct DeviceReportCheck {
    pub key: &'static str,
    pub state: crate::mac_check::CheckState,
    pub detail: Option<String>,
}

impl DeviceReport {
    /// The Mac or Windows check's report in the server's form, cut to its limits (`brand`, `model`, `os_version` 64
    /// characters, `app_version` 32; the details already fit). A maker the system did not give is null.
    pub fn of_check(report: &crate::mac_check::CheckReport) -> Self {
        let cut = |text: &str, most: usize| text.chars().take(most).collect::<String>();
        Self {
            platform: report.platform,
            app_version: cut(&report.app_version, 32),
            brand: (!report.brand.is_empty()).then(|| cut(&report.brand, 64)),
            model: cut(&report.model, 64),
            os_version: cut(&report.os_version, 64),
            checks: report.items.iter().map(|i| DeviceReportCheck { key: i.key, state: i.state, detail: Some(i.detail.clone()) }).collect(),
        }
    }
}

#[derive(Clone, Debug, Deserialize)]
pub struct DeviceReportAnswer {
    pub data: DeviceReportReceipt,
}

#[derive(Clone, Debug, Deserialize)]
pub struct DeviceReportReceipt {
    pub reported_at: String,
}

/// `GET /api/auth/options` (Phase 1C): what a sign-in screen offers on this server. Every field is optional, so a server
/// that leaves one out reads as before (email and password, no sign-up page, no reset link).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct AuthOptions {
    #[serde(default = "yes", alias = "password")]
    pub password: bool,
    #[serde(default)]
    pub google: bool,
    #[serde(default, alias = "sign_up")]
    pub sign_up: bool,
    #[serde(default, alias = "sign_up_url")]
    pub sign_up_url: Option<String>,
    #[serde(default, alias = "reset_url")]
    pub reset_url: Option<String>,
    #[serde(default, alias = "browser_sign_in")]
    pub browser_sign_in: bool,
    /// Email codes are offered (since v1.6).
    #[serde(default)]
    pub code: bool,
    /// What a new password needs (since 2.0.0-l), so the app can say it before sending; the server still decides.
    #[serde(default, alias = "password_rules")]
    pub password_rules: Option<PasswordRules>,
}

/// `password_rules` of `GET /api/auth/options` (since 2.0.0-l).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PasswordRules {
    #[serde(default)]
    pub min: u32,
    #[serde(default)]
    pub letters: bool,
    #[serde(default)]
    pub numbers: bool,
}

fn yes() -> bool {
    true
}

// ---- Sign-up and sign-in with an email code (since v1.6, P1) -------------------------------------------------------

/// `POST /api/auth/start`: whether the email has an account and what it can sign in with. `account` is `existing`,
/// `new`, or (made by the app, never sent) `older` for a server without the route.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct AuthStart {
    #[serde(default)]
    pub account: String,
    #[serde(default)]
    pub methods: Vec<String>,
    #[serde(default, alias = "sign_up")]
    pub sign_up: bool,
}

/// `POST /api/auth/code`: a code is on its way (`sent`), or one went out a moment ago and a new one may be asked for in
/// `resend_after` seconds (`429 resend_too_soon`).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct CodeSent {
    #[serde(default = "sixty", alias = "resend_after")]
    pub resend_after: u64,
    #[serde(default, alias = "expires_in")]
    pub expires_in: Option<u64>,
    #[serde(default = "yes")]
    pub sent: bool,
}

fn sixty() -> u64 {
    60
}

/// The answer to `POST /api/auth/code/verify`: this computer's token (an existing account), the two-factor code first,
/// or a new email's sign-up token (kept in the core, never shown to the page).
#[derive(Clone, Debug)]
pub enum CodeAnswer {
    SignedIn(Box<RegisterResponse>),
    OtpRequired,
    Profile { sign_up_token: String },
}

/// What a sign-in route sends about this computer besides its own fields (since v1.6 with `install_id`).
#[derive(Clone, Debug, Default)]
pub struct ThisDevice {
    pub name: String,
    pub platform: &'static str,
    pub os_version: String,
}

// ---- Entitlements, the transcription key and upgrade requests (since v1.6, P1) -------------------------------------

/// `GET /api/me/entitlements`, as the windows read it (snake_case, like the server). Each part is read on its own: a
/// malformed one is left out, never the rest. Colours are `#rrggbb` only; a feature or limit the app does not know is
/// kept (the server alone decides). The features keep the order the server sent: its registry's, which Plan & usage
/// lists them in.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct Entitlements {
    #[serde(default, deserialize_with = "lenient")]
    pub plan: Option<EntitlementPlan>,
    #[serde(default)]
    pub features: Features,
    #[serde(default, deserialize_with = "lenient_map")]
    pub limits: std::collections::BTreeMap<String, LimitEntitlement>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub engines: Vec<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub transcription_key: Option<TranscriptionKeyState>,
    #[serde(default, deserialize_with = "lenient")]
    pub upgrade_request: Option<UpgradeRequest>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub plans: Vec<OfferedPlan>,
    /// Since 1.9.0-v (V23-15): Call Assistant's tiers and features on this plan, as the relay token has them; none from
    /// an older server (the rows that need it are left out).
    #[serde(default, deserialize_with = "lenient")]
    pub call_assistant: Option<CallAssistantPlan>,
    /// Since 1.9.0-t (V23-14): Get ready's limits (`limits.prep`, the same as every prep's `limits`), never a meter;
    /// read by [`Entitlements::from_answer`].
    #[serde(default, skip_deserializing)]
    pub prep_limits: Option<PrepLimits>,
}

/// Call Assistant's tiers (CA-A10), lightest first: what a plan may hold and Get ready may be asked for.
pub const TIERS: [&str; 3] = ["light", "standard", "best"];

/// `call_assistant` in the entitlements (1.9.0-v): the tiers Go deeper and Get ready may use (`light`, `standard`,
/// `best`), the plan's features (`screen_help`, `project_folder`), and whether the 7-day trial's own counts apply.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct CallAssistantPlan {
    #[serde(default, deserialize_with = "lenient_list")]
    pub tiers: Vec<String>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub features: Vec<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub trial: Option<bool>,
}

impl Entitlements {
    /// The entitlements from the server's answer, read from its text so the features keep the server's order (a
    /// `serde_json::Value` would sort them): `limits.prep` (Get ready's limits, an object of numbers and tiers) is read
    /// on its own and is not a meter of `limits`.
    pub fn from_answer(text: &str) -> crate::error::AppResult<Self> {
        let mut entitlements: Entitlements = serde_json::from_str(text)?;
        entitlements.limits.remove("prep");
        entitlements.prep_limits = serde_json::from_str::<serde_json::Value>(text)
            .ok()
            .and_then(|answer| answer.pointer("/limits/prep").cloned())
            .and_then(|p| serde_json::from_value(p).ok());
        Ok(entitlements)
    }
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct EntitlementPlan {
    #[serde(default)]
    pub key: String,
    #[serde(default)]
    pub name: String,
    #[serde(default, deserialize_with = "lenient")]
    pub badge: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub color: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub expires_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub trial_minutes_left: Option<f64>,
    /// Since 2.0.0-cw: on this plan the person's own key goes on once the month's minutes are used up.
    #[serde(default, deserialize_with = "lenient")]
    pub own_key_after_minutes: Option<bool>,
    /// Since 2.0.0-aq: the free trial while it runs, else none.
    #[serde(default, deserialize_with = "lenient")]
    pub trial: Option<RunningTrial>,
    /// Since 2.0.0-ap: the plan approved to start when this one ends (a lower plan waiting), else none.
    #[serde(default, deserialize_with = "lenient")]
    pub next: Option<NextPlan>,
    /// Since 2.0.0-bt: the free trial this account may still start, else none.
    #[serde(default, deserialize_with = "lenient")]
    pub trial_offer: Option<TrialOffer>,
}

/// The free trial while it runs (`plan.trial`): the days left, and the plan it goes back to.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct RunningTrial {
    #[serde(default, deserialize_with = "lenient")]
    pub ends_at: Option<String>,
    pub days_left: i64,
    #[serde(default, deserialize_with = "lenient")]
    pub after: Option<String>,
}

/// A free trial that may still start (`plan.trial_offer`): the console's page for it, its days and the plan it gives.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct TrialOffer {
    pub url: String,
    pub days: i64,
    pub plan: String,
}

/// A plan change waiting to start (`plan.next`, and `waiting` in the plan-change preview; since 2.0.0-ap).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct NextPlan {
    pub key: String,
    #[serde(default)]
    pub name: String,
    #[serde(default, deserialize_with = "lenient")]
    pub starts_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub until: Option<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct FeatureEntitlement {
    #[serde(default)]
    pub enabled: bool,
    #[serde(default, deserialize_with = "lenient")]
    pub name: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub description: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub cost: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub lowest_plan: Option<String>,
}

/// The features by key, in the order the server sent them (its registry's). Sent on as a JSON object in that same
/// order, which the page keeps. An entry that does not parse is left out on its own; anything but an object is none.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Features(Vec<(String, FeatureEntitlement)>);

impl Features {
    pub fn get(&self, key: &str) -> Option<&FeatureEntitlement> {
        self.0.iter().find(|(k, _)| k == key).map(|(_, f)| f)
    }

    pub fn contains_key(&self, key: &str) -> bool {
        self.get(key).is_some()
    }

    /// The keys in the server's order.
    pub fn keys(&self) -> impl Iterator<Item = &str> {
        self.0.iter().map(|(k, _)| k.as_str())
    }

    pub fn len(&self) -> usize {
        self.0.len()
    }

    pub fn is_empty(&self) -> bool {
        self.0.is_empty()
    }

    fn insert(&mut self, key: String, feature: FeatureEntitlement) {
        match self.0.iter_mut().find(|(k, _)| *k == key) {
            Some(entry) => entry.1 = feature,
            None => self.0.push((key, feature)),
        }
    }
}

impl std::ops::Index<&str> for Features {
    type Output = FeatureEntitlement;

    fn index(&self, key: &str) -> &FeatureEntitlement {
        self.get(key).unwrap_or_else(|| panic!("no feature {key}"))
    }
}

impl Serialize for Features {
    fn serialize<S: serde::Serializer>(&self, serializer: S) -> Result<S::Ok, S::Error> {
        use serde::ser::SerializeMap;
        let mut map = serializer.serialize_map(Some(self.0.len()))?;
        for (key, feature) in &self.0 {
            map.serialize_entry(key, feature)?;
        }
        map.end()
    }
}

impl<'de> Deserialize<'de> for Features {
    fn deserialize<D: serde::Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> {
        struct InOrder;

        impl<'de> serde::de::Visitor<'de> for InOrder {
            type Value = Features;

            fn expecting(&self, f: &mut std::fmt::Formatter) -> std::fmt::Result {
                f.write_str("the features by key")
            }

            fn visit_map<A: serde::de::MapAccess<'de>>(self, mut map: A) -> Result<Features, A::Error> {
                let mut features = Features::default();
                while let Some((key, value)) = map.next_entry::<String, serde_json::Value>()? {
                    if let Ok(feature) = serde_json::from_value(value) {
                        features.insert(key, feature);
                    }
                }
                Ok(features)
            }

            fn visit_seq<A: serde::de::SeqAccess<'de>>(self, mut seq: A) -> Result<Features, A::Error> {
                while seq.next_element::<serde::de::IgnoredAny>()?.is_some() {}
                Ok(Features::default())
            }

            fn visit_unit<E>(self) -> Result<Features, E> {
                Ok(Features::default())
            }

            fn visit_none<E>(self) -> Result<Features, E> {
                Ok(Features::default())
            }

            fn visit_bool<E>(self, _: bool) -> Result<Features, E> {
                Ok(Features::default())
            }

            fn visit_i64<E>(self, _: i64) -> Result<Features, E> {
                Ok(Features::default())
            }

            fn visit_u64<E>(self, _: u64) -> Result<Features, E> {
                Ok(Features::default())
            }

            fn visit_f64<E>(self, _: f64) -> Result<Features, E> {
                Ok(Features::default())
            }

            fn visit_str<E>(self, _: &str) -> Result<Features, E> {
                Ok(Features::default())
            }
        }

        deserializer.deserialize_any(InOrder)
    }
}

/// One limit: `limit: null` is no limit; `used` only where the server counts it.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct LimitEntitlement {
    #[serde(default, deserialize_with = "lenient")]
    pub limit: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub used: Option<f64>,
    /// When the monthly minutes start again (since v1.7, `monthly_minutes` only): the 1st of next month.
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub resets_at: Option<String>,
}

/// The person's own transcription key: whether one is set and its last four characters, never the key.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct TranscriptionKeyState {
    #[serde(default, deserialize_with = "lenient")]
    pub provider: Option<String>,
    #[serde(default)]
    pub set: bool,
    #[serde(default, deserialize_with = "lenient")]
    pub last4: Option<String>,
}

/// An upgrade request (`POST /api/upgrade-requests`, `GET /api/upgrade-requests/latest`).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct UpgradeRequest {
    #[serde(default)]
    pub id: String,
    #[serde(default)]
    pub plan: String,
    /// `pending`, `approved` or `declined`.
    #[serde(default)]
    pub status: String,
    #[serde(default, deserialize_with = "lenient")]
    pub message: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub payment_instructions: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub created_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub decided_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub reply: Option<String>,
    /// A promo code on the request (since v1.6.2), its discount and the price after it, as the server shows it.
    #[serde(default, deserialize_with = "lenient")]
    pub promo_code: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub percent: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub amount_due: Option<String>,
    /// A 100 % code approves the request at once (since v1.6.2): the plan switched on, and until when.
    #[serde(default, deserialize_with = "lenient")]
    pub approved_plan: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub approved_until: Option<String>,
    /// Payment receipts (since v1.7): the reference to write on the transfer, the amount in whole rupees, how to pay
    /// and what was sent, and the request's steps so far.
    #[serde(default, deserialize_with = "lenient")]
    pub reference_code: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub amount_due_pkr: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub currency: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub payment: Option<PaymentState>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub timeline: Vec<TimelineStep>,
    /// Since 2.0.0-ap: `higher` or `lower` as it was when asked (none for storage and older requests), and when the
    /// approved plan starts (a lower plan: when the paid one ends; none until approved).
    #[serde(default, deserialize_with = "lenient")]
    pub change: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub starts_at: Option<String>,
}

/// How a request is paid for and where it stands (since v1.7, `payment` of the request).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PaymentState {
    /// `awaiting_payment`, `in_review`, `needs_receipt`, `approved`, `declined` or `cancelled`.
    #[serde(default)]
    pub stage: String,
    #[serde(default, deserialize_with = "lenient_list")]
    pub accounts: Vec<PaymentAccount>,
    #[serde(default, deserialize_with = "lenient")]
    pub note: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub review_hours: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub paid_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub reference: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub payer_name: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub proof_request: Option<ProofRequest>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub proofs: Vec<Proof>,
    #[serde(default, deserialize_with = "lenient")]
    pub max_proofs: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub max_bytes: Option<u64>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub accepts: Vec<String>,
}

/// One account the money goes to: the bank account, or since 2.0.0-bw a JazzCash mobile account (`method`).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PaymentAccount {
    /// `bank` or `jazzcash` (its `title` is the account's name, `account_number` 03 and 9 digits, no branch or IBAN).
    /// An older server sends none: the page reads that as a bank.
    #[serde(default, deserialize_with = "lenient")]
    pub method: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub bank: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub branch: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub title: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub account_number: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub iban: Option<String>,
}

/// Staff asked for a new receipt: why, and when.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct ProofRequest {
    #[serde(default, deserialize_with = "lenient")]
    pub note: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub at: Option<String>,
}

/// One receipt on a request. Its file is read through the core (`upgrade_request_proof_file`), never by its URL: the
/// URLs need the device token, which the page never has, so they are not sent on to it.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct Proof {
    #[serde(default)]
    pub id: String,
    /// `image` or `pdf`.
    #[serde(default)]
    pub kind: String,
    #[serde(default, deserialize_with = "lenient")]
    pub mime: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub name: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub bytes: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub width: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub height: Option<u32>,
    #[serde(default, deserialize_with = "lenient")]
    pub created_at: Option<String>,
    #[serde(default)]
    pub locked: bool,
    #[serde(default, deserialize_with = "lenient", skip_serializing)]
    pub thumb_url: Option<String>,
    #[serde(default, deserialize_with = "lenient", skip_serializing)]
    pub file_url: Option<String>,
}

/// One step of a request (`requested`, `receipt_sent`, `receipt_requested`, `decided`, `cancelled`) and when.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct TimelineStep {
    #[serde(default)]
    pub step: String,
    #[serde(default, deserialize_with = "lenient")]
    pub at: Option<String>,
}

/// A receipt's file as the page shows it: its type and its bytes in base64, made into a `blob:` URL and let go.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ProofFile {
    pub mime: String,
    pub data: String,
}

/// `POST /api/promo-codes/check` (since v1.6.2): a valid code for the plan asked, its discount and the prices before
/// and after it as the server writes them. `free` is a 100 % code: nothing to pay, the plan switches on at once.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PromoCheck {
    #[serde(default)]
    pub code: String,
    #[serde(default)]
    pub plan: String,
    #[serde(default, deserialize_with = "lenient")]
    pub plan_name: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub percent: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub price: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub final_price: Option<String>,
    #[serde(default)]
    pub free: bool,
    #[serde(default, deserialize_with = "lenient")]
    pub months: Option<u32>,
}

/// What the upgrade sheet hears about a promo code: it applies, it does not, it is for another plan (which the sheet
/// offers), or the server has no promo codes yet (an older one: the field goes).
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(tag = "result", rename_all = "snake_case")]
pub enum PromoAnswer {
    Valid { check: PromoCheck },
    Invalid { message: String },
    OtherPlan { plan: String, message: String },
    Unsupported,
}

/// A plan on offer, for the comparison sheet (cheapest first).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct OfferedPlan {
    #[serde(default)]
    pub key: String,
    #[serde(default)]
    pub name: String,
    #[serde(default, deserialize_with = "lenient")]
    pub badge: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub color: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub price: Option<String>,
    /// Since v1.7: the price in whole rupees (none when free or not set) and as the apps write it ("Rs 2,999 a month").
    #[serde(default, deserialize_with = "lenient")]
    pub price_pkr: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub price_text: Option<String>,
    /// Up to five lines about the plan, when the server sends them.
    #[serde(default, deserialize_with = "lenient_list")]
    pub highlights: Vec<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub description: Option<String>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub features: Vec<String>,
    /// Each limit's number, `null` for no limit; anything else is left out.
    #[serde(default, deserialize_with = "limit_numbers")]
    pub limits: std::collections::BTreeMap<String, Option<f64>>,
    /// Since 2.0.0-ap: `current`, `higher` or `lower` against the plan in use; none from an older server (or any other
    /// word), where the window ranks the plans itself.
    #[serde(default, deserialize_with = "plan_change_word")]
    pub change: Option<String>,
}

/// `current`, `higher` or `lower`; anything else is none.
fn plan_change_word<'de, D>(deserializer: D) -> Result<Option<String>, D::Error>
where
    D: serde::Deserializer<'de>,
{
    let value = Option::<serde_json::Value>::deserialize(deserializer)?;
    Ok(value.and_then(|v| v.as_str().map(str::to_string)).filter(|w| matches!(w.as_str(), "current" | "higher" | "lower")))
}

/// `GET /api/v1/plan-change?plan=` (since 2.0.0-ap): what moving to a plan would do, before anything is asked. Each part
/// is read on its own; a missing or malformed one is none (the window then leaves its row out).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanChangePreview {
    #[serde(default, deserialize_with = "lenient")]
    pub plan: Option<OfferedPlan>,
    #[serde(default, deserialize_with = "plan_change_word")]
    pub change: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub current: Option<PlanChangeCurrent>,
    /// false: this person may not ask for any change (`403 not_allowed`).
    #[serde(default, deserialize_with = "lenient")]
    pub allowed: Option<bool>,
    /// false: nothing to pay, approved at once (a lower plan that costs nothing).
    #[serde(default, deserialize_with = "lenient")]
    pub payment: Option<bool>,
    /// true: asking needs `confirm_retention` (recordings kept for fewer days).
    #[serde(default, deserialize_with = "lenient")]
    pub needs_confirm: Option<bool>,
    #[serde(default, deserialize_with = "lenient")]
    pub starts_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub waiting: Option<NextPlan>,
    #[serde(default, deserialize_with = "lenient")]
    pub storage: Option<PlanChangeStorage>,
    #[serde(default, deserialize_with = "lenient")]
    pub monthly_minutes: Option<PlanChangeCount>,
    #[serde(default, deserialize_with = "lenient")]
    pub devices: Option<PlanChangeCount>,
    #[serde(default, deserialize_with = "lenient")]
    pub seats: Option<PlanChangeCount>,
    #[serde(default, deserialize_with = "lenient")]
    pub retention_days: Option<PlanChangeKeeping>,
    #[serde(default, deserialize_with = "lenient_list")]
    pub features_lost: Vec<String>,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanChangeCurrent {
    #[serde(default)]
    pub key: String,
    #[serde(default)]
    pub name: String,
    #[serde(default, deserialize_with = "lenient")]
    pub expires_at: Option<String>,
}

/// The person's storage against what the new plan gives them; `over`: new recordings would wait on the device.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanChangeStorage {
    #[serde(default)]
    pub used_bytes: f64,
    #[serde(default, deserialize_with = "lenient")]
    pub total_bytes: Option<f64>,
    #[serde(default)]
    pub over: bool,
    #[serde(default)]
    pub over_bytes: f64,
    /// The new plan takes no storage add-ons (those running keep running until they end).
    #[serde(default)]
    pub addons_lost: bool,
}

/// Minutes, devices or seats used against the new plan's limit (none: no limit).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanChangeCount {
    #[serde(default)]
    pub used: f64,
    #[serde(default, deserialize_with = "lenient")]
    pub limit: Option<f64>,
    #[serde(default)]
    pub over: bool,
}

/// How long recordings are kept now and on the new plan (none: never deleted); with `shorter`, what would move to Trash
/// today and the server's own sentence for it, in the person's app language.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct PlanChangeKeeping {
    #[serde(default, deserialize_with = "lenient")]
    pub now: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub new: Option<f64>,
    #[serde(default)]
    pub shorter: bool,
    #[serde(default, deserialize_with = "lenient")]
    pub scope: Option<String>,
    #[serde(default)]
    pub recordings: f64,
    #[serde(default)]
    pub bytes: f64,
    #[serde(default, deserialize_with = "lenient")]
    pub warn_days: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub trash_days: Option<f64>,
    #[serde(default, deserialize_with = "lenient")]
    pub message: Option<String>,
}

/// What cancelling the plan change waiting to start says (`POST /api/v1/plan-change/cancel`, since 2.0.0-ap): the
/// request now cancelled, or why not, as the window reads it by `result`.
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(tag = "result", rename_all = "snake_case")]
pub enum PlanCancelAnswer {
    Cancelled { request: Box<UpgradeRequest> },
    /// `403 not_allowed`: only the workspace's owner or an admin may.
    NotAllowed { message: String },
    /// `404 not_found` (or an older server): no change waits.
    NoneWaiting,
    /// `409 plan_change_started`: it started already.
    Started,
}

/// What asking for a plan says (since 2.0.0-ap): the request made (or the one already on its way), or why not, as the
/// window reads it by `result`.
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(tag = "result", rename_all = "snake_case")]
pub enum PlanChangeAnswer {
    Made { request: Box<UpgradeRequest> },
    /// `403 not_allowed`: only the workspace's owner or an admin may change its plan.
    NotAllowed { message: String },
    /// `422 needs_confirm`: a plan that keeps recordings for fewer days needs the box ticked first.
    NeedsConfirm { message: String, retention_days: Option<PlanChangeKeeping> },
    /// `409 plan_change_waiting`: a change already waits to start.
    Waiting { plan: Option<String>, starts_at: Option<String>, message: String },
}

/// A badge's text: short, one line ("PRO"), none when there is nothing to show.
fn badge_text(text: Option<String>) -> Option<String> {
    text.map(|t| t.split_whitespace().collect::<Vec<_>>().join(" ").chars().take(16).collect::<String>()).filter(|t| !t.is_empty())
}

fn colour(value: Option<String>) -> Option<String> {
    value.map(|c| c.trim().to_ascii_lowercase()).filter(|c| crate::settings::is_hex_colour(c))
}

impl Entitlements {
    /// Badges cut to one short line, colours that are not `#rrggbb` dropped (the page puts them in styles), plans
    /// without a key dropped.
    pub fn checked(mut self) -> Self {
        if let Some(plan) = self.plan.as_mut() {
            plan.badge = badge_text(plan.badge.take());
            plan.color = colour(plan.color.take());
        }
        self.plans.retain(|p| !p.key.trim().is_empty());
        for plan in &mut self.plans {
            plan.badge = badge_text(plan.badge.take());
            plan.color = colour(plan.color.take());
            plan.highlights = std::mem::take(&mut plan.highlights).into_iter().map(|h| h.trim().to_string()).filter(|h| !h.is_empty()).take(5).collect();
        }
        self
    }
}

/// A list whose entries that do not parse are dropped one by one.
fn lenient_list<'de, D, T>(deserializer: D) -> Result<Vec<T>, D::Error>
where
    D: serde::Deserializer<'de>,
    T: serde::de::DeserializeOwned,
{
    let value = Option::<serde_json::Value>::deserialize(deserializer)?;
    Ok(match value {
        Some(serde_json::Value::Array(items)) => items.into_iter().filter_map(|i| serde_json::from_value(i).ok()).collect(),
        _ => Vec::new(),
    })
}

/// A map whose entries that do not parse are dropped one by one.
fn lenient_map<'de, D, T>(deserializer: D) -> Result<std::collections::BTreeMap<String, T>, D::Error>
where
    D: serde::Deserializer<'de>,
    T: serde::de::DeserializeOwned,
{
    let value = Option::<serde_json::Value>::deserialize(deserializer)?;
    Ok(match value {
        Some(serde_json::Value::Object(map)) => map.into_iter().filter_map(|(k, v)| serde_json::from_value(v).ok().map(|v| (k, v))).collect(),
        _ => std::collections::BTreeMap::new(),
    })
}

/// A plan's limits: numbers, and `null` for no limit.
fn limit_numbers<'de, D>(deserializer: D) -> Result<std::collections::BTreeMap<String, Option<f64>>, D::Error>
where
    D: serde::Deserializer<'de>,
{
    let value = Option::<serde_json::Value>::deserialize(deserializer)?;
    Ok(match value {
        Some(serde_json::Value::Object(map)) => map
            .into_iter()
            .filter_map(|(k, v)| match v {
                serde_json::Value::Null => Some((k, None)),
                serde_json::Value::Number(n) => n.as_f64().map(|n| (k, Some(n))),
                _ => None,
            })
            .collect(),
        _ => std::collections::BTreeMap::new(),
    })
}

/// `POST /api/diagnostics/share-checks` (since v1.8.1): what one Share Check found, and nothing else.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct ShareCheckReport {
    /// `windows` | `macos`.
    pub platform: String,
    /// "10.0.26100" or "27.3 (26C5035r)", at most 64 characters.
    pub os_build: String,
    pub app_version: String,
    /// `wgc` | `dxgi` | `sck` | `readback` | `guided`.
    pub method: String,
    /// `pass` | `fail` | `error`.
    pub result: String,
    /// `permission_missing` | `capture_failed` | `control_missing` | `old_windows` | `remote_desktop` | `flag_mismatch`.
    pub reason: Option<String>,
    /// `zoom` | `meet` | `teams` | `slack` | `whatsapp` | `other` (the guided test).
    pub meeting_app: Option<String>,
    pub meeting_app_version: Option<String>,
    /// `screen` | `window` | `tab`.
    pub share_mode: Option<String>,
}

/// `POST /api/assist/sessions`'s body (docs/API_ASSIST.md "Sessions").
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct AssistStartRequest {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub prep_id: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub mode: Option<String>,
    pub platform: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub recording_session_id: Option<String>,
    pub practice: bool,
    /// The transports this app can use (contract 1.9.0-q): the server picks one for the session. Left out when empty
    /// (the server then reads `["relay"]`).
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub transports: Vec<String>,
}

impl AssistStartRequest {
    /// What this app can use: the relay's WebSocket and HTTP mode.
    pub fn transports() -> Vec<String> {
        vec!["relay".into(), "http".into()]
    }
}

/// HTTP mode's block (contract 1.9.0-q): where each message is posted, and the session as `ready` would say it.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize)]
pub struct AssistHttpDto {
    pub live_url: String,
    pub ready: crate::assist::protocol::Ready,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Deserialize)]
pub struct AssistSessionDto {
    pub id: String,
    #[serde(default)]
    pub auto_saved: bool,
    #[serde(default)]
    pub mode: String,
    #[serde(default)]
    pub practice: bool,
}

/// The relay block: where to connect, with which token, until when.
#[derive(Clone, PartialEq, Eq, Deserialize)]
pub struct AssistRelayDto {
    pub url: String,
    pub token: String,
    pub expires_at: chrono::DateTime<chrono::Utc>,
}

impl std::fmt::Debug for AssistRelayDto {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("AssistRelayDto").field("url", &self.url).field("expires_at", &self.expires_at).finish_non_exhaustive()
    }
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Deserialize)]
pub struct AssistPlanDto {
    #[serde(default)]
    pub modes: Vec<String>,
    #[serde(default)]
    pub seconds_left: Option<u64>,
    /// The month's assist seconds, when the server says.
    #[serde(default, deserialize_with = "lenient")]
    pub seconds_total: Option<u64>,
}

/// `201` of `POST /api/assist/sessions`. The `stt` block is kept as sent: the live captions read it.
#[derive(Clone, Debug, Deserialize)]
pub struct AssistStartAnswer {
    pub session: AssistSessionDto,
    /// `relay` or `http` (contract 1.9.0-q); a server before it answers none, which is the relay.
    #[serde(default)]
    pub transport: Option<String>,
    #[serde(default)]
    pub relay: Option<AssistRelayDto>,
    #[serde(default)]
    pub http: Option<AssistHttpDto>,
    #[serde(default)]
    pub stt: Option<serde_json::Value>,
    /// The session's names for the recording's captions beside it (1.9.0-w, `stt::terms`); none without a recording.
    #[serde(default)]
    pub captions: Option<serde_json::Value>,
    #[serde(default, deserialize_with = "lenient")]
    pub plan: Option<AssistPlanDto>,
}

/// `200` of `POST /api/assist/sessions/{id}/token`: new relay and speech tokens.
#[derive(Clone, Debug, Deserialize)]
pub struct AssistTokenAnswer {
    #[serde(default)]
    pub relay: Option<AssistRelayDto>,
    #[serde(default)]
    pub http: Option<AssistHttpDto>,
    #[serde(default)]
    pub stt: Option<serde_json::Value>,
    /// The session's names for the recording's captions, as now (1.9.0-w).
    #[serde(default)]
    pub captions: Option<serde_json::Value>,
    /// The assist time left now, when the server says.
    #[serde(default, deserialize_with = "lenient")]
    pub plan: Option<AssistPlanDto>,
}

/// `409 session_active` (contract 1.9.0-k): the person's Live Assist session that is active now.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct ActiveAssist {
    pub session_id: String,
    #[serde(default)]
    pub practice: bool,
    #[serde(default)]
    pub device_id: Option<String>,
}

/// A text field that may come as `null`: read as empty.
fn text<'de, D>(deserializer: D) -> Result<String, D::Error>
where
    D: serde::Deserializer<'de>,
{
    Ok(match Option::<serde_json::Value>::deserialize(deserializer)? {
        Some(serde_json::Value::String(s)) => s,
        _ => String::new(),
    })
}

fn text_or(value: String, default: &str) -> String {
    if value.is_empty() { default.to_string() } else { value }
}

/// A project file attached to a prep (the server extracts its text and counts its tokens). Its `text` comes only on
/// the single read of a prep (contract 1.9.0-m) and goes to the relay, never to a window.
#[derive(Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PrepDocument {
    #[serde(default, alias = "id", deserialize_with = "text")]
    pub file_id: String,
    #[serde(default, deserialize_with = "text")]
    pub name: String,
    #[serde(default, deserialize_with = "lenient")]
    pub tokens: Option<u64>,
    #[serde(default, skip_serializing, deserialize_with = "lenient")]
    pub text: Option<String>,
}

/// A document's words stay out of logs.
impl std::fmt::Debug for PrepDocument {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PrepDocument").field("file_id", &self.file_id).field("tokens", &self.tokens).finish_non_exhaustive()
    }
}

/// A Live Assist prep (docs/API_ASSIST.md "Preps"), in the card's shape: every field present, `null` text as empty.
#[derive(Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct Prep {
    #[serde(default, deserialize_with = "text")]
    pub id: String,
    /// `interview` | `boss` | `existing_client` | `new_client` | `general`.
    #[serde(default, deserialize_with = "text")]
    pub meeting_type: String,
    #[serde(default, deserialize_with = "text")]
    pub title: String,
    #[serde(default, deserialize_with = "text")]
    pub counterpart: String,
    #[serde(default, deserialize_with = "text")]
    pub company: String,
    #[serde(default, deserialize_with = "lenient")]
    pub project_id: Option<String>,
    #[serde(default, deserialize_with = "text")]
    pub goals: String,
    #[serde(default, deserialize_with = "text")]
    pub done: String,
    #[serde(default, deserialize_with = "text")]
    pub not_done: String,
    #[serde(default, deserialize_with = "text")]
    pub to_discuss: String,
    #[serde(default, deserialize_with = "text")]
    pub instructions: String,
    /// `keywords` | `outline` | `full`.
    #[serde(default, deserialize_with = "text")]
    pub hint_level: String,
    /// `fast` | `balanced` | `deep` | `max`.
    #[serde(default, deserialize_with = "text")]
    pub mode: String,
    /// `off` | `urdu` | `roman_urdu` | `arabic`.
    #[serde(default, deserialize_with = "text")]
    pub language_help: String,
    #[serde(default, deserialize_with = "lenient")]
    pub scheduled_at: Option<String>,
    /// `draft` | `scheduled` | `armed` | `done` | `cancelled`.
    #[serde(default, deserialize_with = "text")]
    pub status: String,
    #[serde(default, deserialize_with = "lenient_list")]
    pub documents: Vec<PrepDocument>,
    /// Get ready (1.9.0-t): how Me introduces themself (the opening's hello).
    #[serde(default, deserialize_with = "text")]
    pub my_name: String,
    /// A client meeting reads its project's brief and memory (the server's default: yes).
    #[serde(default, deserialize_with = "lenient")]
    pub use_project: Option<bool>,
    #[serde(default, deserialize_with = "lenient")]
    pub keep: Option<bool>,
    /// The composer's bubbles, in their boxes.
    #[serde(default, deserialize_with = "lenient_list")]
    pub items: Vec<PrepItem>,
    /// What Get ready made of them.
    #[serde(default, deserialize_with = "lenient")]
    pub prep: Option<PrepBuild>,
    /// The plan's limits for preps: the composer shows and keeps to them, never a number of its own.
    #[serde(default, deserialize_with = "lenient")]
    pub limits: Option<PrepLimits>,
    /// When it last changed: Coming up lists its drafts newest first.
    #[serde(default, deserialize_with = "lenient")]
    pub updated_at: Option<String>,
    /// The voice notes it has taken in, those removed since too: the plan's voice-note limit counts these, not the
    /// bubbles still there.
    #[serde(default, deserialize_with = "lenient")]
    pub voice_notes_added: Option<u32>,
}

/// One bubble of a prep's composer (`items[]`, 1.9.0-t): typed text, a file, a photo, a voice note or the saved CV, in its
/// box (`section`: `job` | `cv` | `extra` | `client_asked` | `my_work` | `notes`). Its words (`text`) come on the single
/// read and an item's own answers; they are the person's own, shown in the bubble.
#[derive(Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PrepItem {
    #[serde(default, deserialize_with = "text")]
    pub id: String,
    #[serde(default, deserialize_with = "text")]
    pub section: String,
    /// `text` | `file` | `voice` | `saved_cv` | `project`.
    #[serde(default, deserialize_with = "text")]
    pub kind: String,
    #[serde(default, deserialize_with = "lenient")]
    pub name: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub mime: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub size_bytes: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub pages: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub duration_ms: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub library_file_id: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub language: Option<String>,
    /// `ready` | `reading` | `failed`.
    #[serde(default, deserialize_with = "text")]
    pub status: String,
    #[serde(default, deserialize_with = "lenient")]
    pub error: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub edited: Option<bool>,
    #[serde(default, deserialize_with = "lenient")]
    pub position: Option<i64>,
    #[serde(default, deserialize_with = "lenient")]
    pub text: Option<String>,
}

impl PrepItem {
    /// One bubble from an answer: the object itself or under `data`.
    pub fn from_answer(answer: serde_json::Value) -> crate::error::AppResult<Self> {
        let object = match answer {
            serde_json::Value::Object(mut map) if map.get("data").is_some_and(serde_json::Value::is_object) => map.remove("data").unwrap_or_default(),
            other => other,
        };
        serde_json::from_value::<PrepItem>(object).ok().filter(|i| !i.id.is_empty()).ok_or_else(|| crate::error::AppError::msg("The server sent a prep this app can't read."))
    }
}

/// What people wrote and said stays out of logs.
impl std::fmt::Debug for PrepItem {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PrepItem").field("id", &self.id).field("section", &self.section).field("kind", &self.kind).field("status", &self.status).finish_non_exhaustive()
    }
}

/// `prep` of a prep (1.9.0-t): Get ready's state (`none` | `building` | `ready` | `stale` | `failed`) and, on the single
/// read, its `result` (what the window shows as "Here's what I understood"). The `pack` is what the live assistant reads:
/// it goes to the relay, never to a window.
#[derive(Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PrepBuild {
    #[serde(default, deserialize_with = "text")]
    pub status: String,
    #[serde(default, deserialize_with = "lenient")]
    pub tier: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub model: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub built_at: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub error: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub notice: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub corrections_used: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub corrections_left: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub result: Option<serde_json::Value>,
    #[serde(default, skip_serializing, deserialize_with = "lenient")]
    pub pack: Option<String>,
}

impl std::fmt::Debug for PrepBuild {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PrepBuild").field("status", &self.status).field("tier", &self.tier).finish_non_exhaustive()
    }
}

/// A plan's limits for preps (`limits` of a prep and `limits.prep` of the entitlements, 1.9.0-t): each one only when the
/// server sent it, so a row it would fill is left out rather than guessed.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PrepLimits {
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub files: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub files_per_box: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub pages: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub voice_notes: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub saved_cvs: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub voice_notes_month: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub corrections: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub file_mb: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub photo_mb: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub voice_seconds: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub item_chars: Option<u64>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub tiers: Option<Vec<String>>,
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub default_tier: Option<String>,
    /// The server reads a spoken answer's words without keeping a voice note (`voice-words`): the quick questions'
    /// microphone shows only then.
    #[serde(default, deserialize_with = "lenient", skip_serializing_if = "Option::is_none")]
    pub voice_words: Option<bool>,
}

/// A saved CV ("My documents", `GET /api/assist/library`, 1.9.0-t): reused by later preps.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct LibraryFile {
    #[serde(default, deserialize_with = "text")]
    pub id: String,
    #[serde(default, deserialize_with = "text")]
    pub kind: String,
    #[serde(default, deserialize_with = "text")]
    pub name: String,
    #[serde(default, deserialize_with = "lenient")]
    pub mime: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub size_bytes: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub pages: Option<u64>,
    #[serde(default, deserialize_with = "lenient")]
    pub language: Option<String>,
    #[serde(default, deserialize_with = "text")]
    pub status: String,
    #[serde(default, deserialize_with = "lenient")]
    pub error: Option<String>,
    #[serde(default, deserialize_with = "lenient")]
    pub created_at: Option<String>,
}

impl LibraryFile {
    /// The saved CVs from an answer: a bare array or under `data`; entries that can't be read are left out.
    pub fn list_from_answer(answer: serde_json::Value) -> Vec<Self> {
        let items = match answer {
            serde_json::Value::Array(items) => items,
            serde_json::Value::Object(mut map) => match map.remove("data") {
                Some(serde_json::Value::Array(items)) => items,
                _ => Vec::new(),
            },
            _ => Vec::new(),
        };
        items.into_iter().filter_map(|i| serde_json::from_value::<LibraryFile>(i).ok()).filter(|f| !f.id.is_empty()).collect()
    }

    /// One saved CV from an answer: the object itself or under `data`.
    pub fn from_answer(answer: serde_json::Value) -> crate::error::AppResult<Self> {
        let object = match answer {
            serde_json::Value::Object(mut map) if map.get("data").is_some_and(serde_json::Value::is_object) => map.remove("data").unwrap_or_default(),
            other => other,
        };
        serde_json::from_value::<LibraryFile>(object).ok().filter(|f| !f.id.is_empty()).ok_or_else(|| crate::error::AppError::msg("The server sent a document this app can't read."))
    }
}

impl Prep {
    /// The defaults the contract names for what the server left out.
    pub fn completed(mut self) -> Self {
        self.meeting_type = text_or(std::mem::take(&mut self.meeting_type), "general");
        self.hint_level = text_or(std::mem::take(&mut self.hint_level), "outline");
        self.mode = text_or(std::mem::take(&mut self.mode), "balanced");
        self.language_help = text_or(std::mem::take(&mut self.language_help), "off");
        self.status = text_or(std::mem::take(&mut self.status), "draft");
        self
    }

    /// One prep from an answer: the object itself or under `data`.
    pub fn from_answer(answer: serde_json::Value) -> crate::error::AppResult<Self> {
        let object = match answer {
            serde_json::Value::Object(mut map) if map.get("data").is_some_and(serde_json::Value::is_object) => map.remove("data").unwrap_or_default(),
            other => other,
        };
        serde_json::from_value::<Prep>(object).map(Prep::completed).map_err(|_| crate::error::AppError::msg("The server sent a prep this app can't read."))
    }

    /// A list of preps: a bare array or under `data`; entries that can't be read are left out.
    pub fn list_from_answer(answer: serde_json::Value) -> Vec<Self> {
        let items = match answer {
            serde_json::Value::Array(items) => items,
            serde_json::Value::Object(mut map) => match map.remove("data") {
                Some(serde_json::Value::Array(items)) => items,
                _ => Vec::new(),
            },
            _ => Vec::new(),
        };
        items.into_iter().filter_map(|i| serde_json::from_value::<Prep>(i).ok()).filter(|p| !p.id.is_empty()).map(Prep::completed).collect()
    }
}

/// What people wrote stays out of logs.
impl std::fmt::Debug for Prep {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Prep").field("id", &self.id).field("meeting_type", &self.meeting_type).field("status", &self.status).finish_non_exhaustive()
    }
}

/// A prep as the card saves it (`POST /api/assist/preps`, or `PATCH` with its id); the id is never in the body.
#[derive(Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct PrepDraft {
    #[serde(default, skip_serializing)]
    pub id: Option<String>,
    pub meeting_type: String,
    #[serde(default)]
    pub title: String,
    #[serde(default)]
    pub counterpart: String,
    #[serde(default)]
    pub company: String,
    #[serde(default)]
    pub project_id: Option<String>,
    #[serde(default)]
    pub goals: String,
    #[serde(default)]
    pub done: String,
    #[serde(default)]
    pub not_done: String,
    #[serde(default)]
    pub to_discuss: String,
    #[serde(default)]
    pub instructions: String,
    #[serde(default)]
    pub hint_level: String,
    #[serde(default)]
    pub mode: String,
    #[serde(default)]
    pub language_help: String,
    #[serde(default)]
    pub scheduled_at: Option<String>,
}

impl std::fmt::Debug for PrepDraft {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("PrepDraft").field("id", &self.id).field("meeting_type", &self.meeting_type).finish_non_exhaustive()
    }
}

// ---- Help (docs/API.md 2.0.0-d "Help") ----------------------------------------------------------------------------

/// `{"data": [...]}`, the help routes' lists, handed to the window as they come.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct DataList<T> {
    pub data: Vec<T>,
}

/// One section of the user guide (`GET /api/help/guides?q=`).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct HelpGuideHit {
    pub id: String,
    pub title: String,
    #[serde(default)]
    pub excerpt: String,
}

/// A section of the user guide in full (`GET /api/help/guides/{id}`).
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct HelpGuide {
    pub id: String,
    pub title: String,
    pub markdown: String,
}

/// One release's notes (`GET /api/help/whats-new?platform=`), newest first.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct WhatsNewRelease {
    pub version: String,
    pub platform: String,
    /// ISO 8601; null when the server does not know it.
    #[serde(default)]
    pub released_at: Option<String>,
    #[serde(default)]
    pub notes: String,
}

// ---- Screens (docs/API.md "Screen moments", 2.0.0-e "Meeting assets") ----------------------------------------------

/// A screen of a recording as the server sends it. Every field may be missing from an older server; the lists go to
/// the window as the server sent them, so the window shows the server's own `file_name` and `said`.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct ScreenMoment {
    pub id: String,
    /// "Screen 7": the recording's screens in time order from 1.
    pub index: u32,
    pub at_ms: u64,
    pub width: u32,
    pub height: u32,
    pub trigger: String,
    pub ocr_text: Option<String>,
    pub description: Option<String>,
    pub image_url: String,
    pub thumb_url: String,
    pub created_at: Option<String>,
    /// Since 2.0.0-e: its name in the meeting pack's `screens/` folder, `S07_14-32_invoice-page.webp`.
    pub file_name: Option<String>,
    /// Since 2.0.0-e: the transcript lines within 15 s of it, `Speaker: text` each; null without a transcript.
    pub said: Option<String>,
}

/// `POST /api/sessions/{id}/screens`'s answer: `201` with the new screen, or `200` with the one the server already had
/// (the same picture, or a near-duplicate of the screen before or after it).
#[derive(Clone, Debug, Default, Deserialize)]
#[serde(default)]
pub struct UploadedScreen {
    pub data: ScreenMoment,
}

/// The answer to `POST` / `DELETE /api/sessions/opened` (contract 2.0.0-y, Mark as read / unread for many): the
/// recordings marked, and every other id as it was sent (another workspace's, another person's, in the bin, none at
/// all), which is never an error for the whole batch. Without a `done` list it is not this answer (an older server).
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct OpenedMany {
    pub done: Vec<String>,
    #[serde(default)]
    pub not_found: Vec<String>,
}
