//! The person's storage (contract 2.0.0-al, docs/API.md "Storage (since 2.0.0-al)"): what `GET /api/v1/storage` says,
//! the free-up answer, sizes in words, and the safety net's rule for recordings kept on this computer while the storage
//! is full. The server decides the level, the sizes and the days; nothing here knows a plan's size or a level's percent.

use std::time::{Duration, Instant};

use serde::{Deserialize, Serialize};

pub const MB: u64 = 1024 * 1024;
pub const GB: u64 = 1024 * MB;

/// A held recording is sent again at most this often while the server cannot say how much room there is (a server
/// without `GET /api/v1/storage`): nothing loops, nothing is lost.
pub const BLIND_RETRY: Duration = Duration::from_secs(60 * 60);

fn ok_level() -> String {
    "ok".into()
}

/// `GET /api/v1/storage`'s `data`, as the server sends it.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct StorageSpace {
    #[serde(default)]
    pub used_bytes: u64,
    /// None: Unlimited.
    #[serde(default)]
    pub total_bytes: Option<u64>,
    #[serde(default)]
    pub free_bytes: Option<u64>,
    #[serde(default)]
    pub percent: Option<f64>,
    /// `ok`, `notice`, `warning`, `urgent` or `full`.
    #[serde(default = "ok_level")]
    pub level: String,
    #[serde(default)]
    pub hours_left: Option<f64>,
    #[serde(default)]
    pub bytes_per_hour: u64,
    #[serde(default)]
    pub breakdown: StorageBreakdown,
    #[serde(default)]
    pub plan: StoragePlan,
    #[serde(default)]
    pub bonus_bytes: u64,
    #[serde(default)]
    pub addon_bytes: u64,
    #[serde(default)]
    pub addons_allowed: bool,
    #[serde(default)]
    pub full_device_days: u32,
    #[serde(default)]
    pub levels: StorageLevels,
    #[serde(default)]
    pub text: String,
    /// The storage add-ons counting now (since 2.0.0-an).
    #[serde(default)]
    pub addons: Vec<StorageAddon>,
    /// Where Get more storage opens on the website (since 2.0.0-an): the packs, or the plans. Opened only on the
    /// signed-in server ([`get_more_link`]).
    #[serde(default)]
    pub get_more_url: Option<String>,
    /// The person's own Keep recordings for (since 2.0.0-ao): `Some(Some(days))`, `Some(None)` when nothing is deleted
    /// (the server's null), `None` from an older server (no field: the window says GET /api/storage's days then).
    #[serde(default, deserialize_with = "days_or_null", skip_serializing_if = "Option::is_none")]
    pub retention_days: Option<Option<u32>>,
}

/// `retention_days` as sent: a whole number of days or null; anything else reads as not said.
fn days_or_null<'de, D: serde::Deserializer<'de>>(deserializer: D) -> Result<Option<Option<u32>>, D::Error> {
    let value = serde_json::Value::deserialize(deserializer)?;
    Ok(match value {
        serde_json::Value::Null => Some(None),
        serde_json::Value::Number(n) => n.as_u64().and_then(|d| u32::try_from(d).ok()).map(Some),
        _ => None,
    })
}

/// A running storage add-on (2.0.0-an): its name ("+5 GB"), size, period and when it ends.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct StorageAddon {
    #[serde(default)]
    pub id: Option<u64>,
    #[serde(default)]
    pub name: Option<String>,
    #[serde(default)]
    pub bytes: u64,
    #[serde(default)]
    pub period: Option<String>,
    #[serde(default)]
    pub starts_at: Option<String>,
    #[serde(default)]
    pub ends_at: Option<String>,
}

/// `GET /api/v1/storage/addons` (2.0.0-an), what the Storage page shows of it: whether the plan takes add-ons, the ones
/// counting now and the renewals that start later.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct StorageAddons {
    #[serde(default)]
    pub allowed: bool,
    #[serde(default)]
    pub active: Vec<StorageAddon>,
    #[serde(default)]
    pub upcoming: Vec<StorageAddon>,
}

/// Get more storage's page (pure): `url` when it is on the signed-in `server` (the same scheme, host and port; https,
/// or a server on this computer while building, as the sign-in allows), else none, and nothing opens.
pub fn get_more_link(url: &str, server: Option<&str>) -> Option<String> {
    let page = reqwest::Url::parse(url.trim()).ok()?;
    let home = reqwest::Url::parse(server?.trim()).ok()?;
    let secure_or_local = page.scheme() == "https" || crate::net::pinning::is_local_dev(home.as_str());
    let same = page.scheme() == home.scheme()
        && page.host_str().is_some()
        && page.host_str() == home.host_str()
        && page.port_or_known_default() == home.port_or_known_default()
        && page.username().is_empty()
        && page.password().is_none();
    (secure_or_local && same).then(|| page.to_string())
}

impl Default for StorageSpace {
    fn default() -> Self {
        Self {
            used_bytes: 0,
            total_bytes: None,
            free_bytes: None,
            percent: None,
            level: ok_level(),
            hours_left: None,
            bytes_per_hour: 0,
            breakdown: StorageBreakdown::default(),
            plan: StoragePlan::default(),
            bonus_bytes: 0,
            addon_bytes: 0,
            addons_allowed: false,
            full_device_days: 0,
            levels: StorageLevels::default(),
            text: String::new(),
            addons: Vec::new(),
            get_more_url: None,
            retention_days: None,
        }
    }
}

impl StorageSpace {
    pub fn unlimited(&self) -> bool {
        self.total_bytes.is_none()
    }
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct StorageBreakdown {
    #[serde(default)]
    pub audio: u64,
    #[serde(default)]
    pub screens: u64,
    #[serde(default)]
    pub files: u64,
    #[serde(default)]
    pub trash: u64,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct StoragePlan {
    #[serde(default)]
    pub key: String,
    #[serde(default)]
    pub name: String,
    #[serde(default)]
    pub storage_bytes: Option<u64>,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct StorageLevels {
    #[serde(default)]
    pub notice: f64,
    #[serde(default)]
    pub warning: f64,
    #[serde(default)]
    pub urgent: f64,
    #[serde(default)]
    pub full: f64,
}

/// The recordings kept on this computer because the storage is full: how many, and their size here.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, Serialize)]
pub struct HeldSummary {
    pub count: usize,
    pub bytes: u64,
}

/// `POST /api/v1/storage/free-up`'s body.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct FreeUpRequest {
    #[serde(default)]
    pub preview: bool,
    #[serde(default)]
    pub old_audio_days: Option<u32>,
    #[serde(default)]
    pub large_imports: bool,
    /// Left out unless set: the server's own default (20 MB) stands.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub large_min_mb: Option<u32>,
    #[serde(default)]
    pub empty_trash: bool,
}

/// One choice of Free up space: how many, how much, whether the space comes back now, and whether it can be undone.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct FreeUpItem {
    #[serde(default)]
    pub count: u64,
    #[serde(default)]
    pub bytes: u64,
    #[serde(default)]
    pub frees_now: bool,
    #[serde(default)]
    pub permanent: bool,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct FreeUpItems {
    #[serde(default)]
    pub old_audio: FreeUpItem,
    #[serde(default)]
    pub large_imports: FreeUpItem,
    #[serde(default)]
    pub empty_trash: FreeUpItem,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct FreeUpTotal {
    #[serde(default)]
    pub count: u64,
    #[serde(default)]
    pub bytes: u64,
}

/// `POST /api/v1/storage/free-up`'s `data`: the counts, and the new storage once applied.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct FreeUp {
    #[serde(default)]
    pub preview: bool,
    #[serde(default)]
    pub items: FreeUpItems,
    #[serde(default)]
    pub total: FreeUpTotal,
    #[serde(default)]
    pub storage: Option<StorageSpace>,
}

/// After an upload was refused for full storage, held recordings wait at least this long before going again, doubling
/// with each refusal in a row up to [`BACKOFF_CAP`]: the server counts uploads still under way, so a storage that looks
/// roomy is not enough to send the same recording again at once.
pub const BACKOFF_FIRST: Duration = Duration::from_secs(2 * 60);
pub const BACKOFF_CAP: Duration = Duration::from_secs(6 * 60 * 60);

/// How long held recordings wait after `refusals` refusals in a row (pure): none before the first, then 2 min, 4 min,
/// 8 min… at most 6 h.
pub fn backoff(refusals: u32) -> Duration {
    if refusals == 0 {
        return Duration::ZERO;
    }
    let doublings = refusals - 1;
    if doublings >= 8 {
        return BACKOFF_CAP;
    }
    (BACKOFF_FIRST * (1u32 << doublings)).min(BACKOFF_CAP)
}

/// The storage as it stood when an upload was refused: what "more room" is measured against.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Snapshot {
    pub used_bytes: u64,
    /// None: Unlimited.
    pub total_bytes: Option<u64>,
}

impl Snapshot {
    pub fn of(space: &StorageSpace) -> Self {
        Self { used_bytes: space.used_bytes, total_bytes: space.total_bytes }
    }

    /// Whether `space` has more room than this (pure): less used, a bigger total, or Unlimited now.
    pub fn grew_to(&self, space: &StorageSpace) -> bool {
        space.used_bytes < self.used_bytes
            || match (self.total_bytes, space.total_bytes) {
                (Some(_), None) => true,
                (Some(was), Some(now)) => now > was,
                (None, _) => false,
            }
    }
}

/// What a refusal for full storage said of the storage (`507 storage_full`, or the same fields on an older code): the
/// storage then, and how many days the plan keeps a recording here.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Refusal {
    /// None when the answer had no `used_bytes`: the next `GET /api/v1/storage` stands in.
    pub snapshot: Option<Snapshot>,
    pub full_device_days: Option<u32>,
}

/// The refusal in an error answer's body (pure); none when it says nothing of the storage.
pub fn refusal_from(body: &serde_json::Value) -> Option<Refusal> {
    let number = |key: &str| body.get(key).and_then(serde_json::Value::as_u64);
    let snapshot = number("used_bytes").map(|used_bytes| Snapshot { used_bytes, total_bytes: number("total_bytes") });
    let full_device_days = number("full_device_days").map(|d| u32::try_from(d).unwrap_or(u32::MAX));
    (snapshot.is_some() || full_device_days.is_some()).then_some(Refusal { snapshot, full_device_days })
}

/// The last refusal for full storage the client read (an error answer has no room for it): taken by the upload that got it.
static LAST_REFUSAL: std::sync::Mutex<Option<Refusal>> = std::sync::Mutex::new(None);

/// Keeps what the last refusal for full storage said (net/api.rs, as it reads the answer).
pub fn stash_refusal(refusal: Option<Refusal>) {
    *LAST_REFUSAL.lock().unwrap_or_else(|p| p.into_inner()) = refusal;
}

/// What the last refusal for full storage said, once.
pub fn take_refusal() -> Option<Refusal> {
    LAST_REFUSAL.lock().unwrap_or_else(|p| p.into_inner()).take()
}

/// The days the plan keeps a refused recording here (pure): the refusal's own, else the storage's last answer.
pub fn days_at_refusal(refusal: Option<&Refusal>, space: Option<&StorageSpace>) -> Option<u32> {
    refusal.and_then(|r| r.full_device_days).or_else(|| space.map(|s| s.full_device_days))
}

/// What this computer knows of the storage: the last answer, whether the server has no such route (older), and the
/// refusals for full storage in a row (when the last one was, and the storage then).
#[derive(Clone, Debug, Default, PartialEq)]
pub struct StorageSlot {
    pub space: Option<StorageSpace>,
    pub missing_route: bool,
    pub refused_at: Option<Instant>,
    pub refusals: u32,
    pub snapshot: Option<Snapshot>,
    /// Refused without the storage in the answer: the next answer of `GET /api/v1/storage` is the snapshot.
    pub snapshot_pending: bool,
}

impl StorageSlot {
    /// An upload was refused for full storage at `now` (pure).
    pub fn refused(&mut self, now: Instant, refusal: Option<Refusal>) {
        self.refused_at = Some(now);
        self.refusals = self.refusals.saturating_add(1);
        self.snapshot = refusal.and_then(|r| r.snapshot);
        self.snapshot_pending = self.snapshot.is_none();
    }

    /// The server's answer about the storage (pure); it is the snapshot when a refusal waited for one. More room than
    /// at the last refusal starts the wait over at that moment: the held recordings go at once, and a refusal after it
    /// waits from the first step.
    pub fn kept(&mut self, space: Option<StorageSpace>, missing_route: bool) {
        if self.snapshot_pending
            && let Some(space) = &space
        {
            self.snapshot = Some(Snapshot::of(space));
            self.snapshot_pending = false;
        }
        self.space = space;
        self.missing_route = missing_route;
        if self.grew() {
            self.settle();
        }
    }

    /// Whether the storage has more room than at the last refusal (pure); none known yet is not more.
    pub fn grew(&self) -> bool {
        matches!((&self.snapshot, &self.space), (Some(snapshot), Some(space)) if snapshot.grew_to(space))
    }

    /// The storage has more room than at the last refusal: the next refusal starts the wait from the first step (pure).
    pub fn settle(&mut self) {
        self.refused_at = None;
        self.refusals = 0;
        self.snapshot = None;
        self.snapshot_pending = false;
    }
}

/// "1.8 GB", "2 GB", "512 MB", "31.5 MB" (pure): GB from 1 GB (1024³ bytes), one decimal rounded half up, without a
/// trailing .0; anything above 0 bytes is at least 0.1 MB. Every app says sizes the same way (web/tests/Fixtures/sizes.json).
pub fn size_text(bytes: u64) -> String {
    // Tenths of a MB, rounded half up, in whole numbers so no float decides a boundary.
    let tenths_mb = (u128::from(bytes) * 10 + u128::from(MB) / 2) / u128::from(MB);
    if bytes > 0 && tenths_mb == 0 {
        return "0.1 MB".into();
    }
    if bytes < GB && tenths_mb < 10_240 {
        return tenths(tenths_mb, "MB");
    }
    let tenths_gb = (u128::from(bytes) * 10 + u128::from(GB) / 2) / u128::from(GB);
    tenths(tenths_gb, "GB")
}

fn tenths(n: u128, unit: &str) -> String {
    if n.is_multiple_of(10) { format!("{} {unit}", n / 10) } else { format!("{}.{} {unit}", n / 10, n % 10) }
}

/// The held recordings that may be sent again (pure): all with unlimited storage; none while full; otherwise, oldest
/// first, each that fits in the free space still left.
pub fn to_resume(held: &[(String, u64)], space: &StorageSpace) -> Vec<String> {
    if space.unlimited() {
        return held.iter().map(|(id, _)| id.clone()).collect();
    }
    if space.level == "full" {
        return Vec::new();
    }
    let Some(mut room) = space.free_bytes else { return Vec::new() };
    let mut out = Vec::new();
    for (id, bytes) in held {
        if *bytes <= room {
            out.push(id.clone());
            room -= bytes;
        }
    }
    out
}

/// The held recordings to send again now (pure): after a refusal, only once the storage has more room than then AND the
/// wait after the refusals in a row is over ([`backoff`]); then what the storage has room for. From a server that cannot
/// say, all of them once an hour (`last_blind` is the last such try). None known yet: they wait.
pub fn release_now(held: &[(String, u64)], slot: &StorageSlot, last_blind: Option<Instant>, now: Instant) -> Vec<String> {
    if slot.space.is_none() && slot.missing_route {
        let waited = slot.refused_at.is_none_or(|t| now.duration_since(t) >= backoff(slot.refusals));
        return if waited && last_blind.is_none_or(|t| now.duration_since(t) >= BLIND_RETRY) { held.iter().map(|(id, _)| id.clone()).collect() } else { Vec::new() };
    }
    if let Some(at) = slot.refused_at
        && (!slot.grew() || now.duration_since(at) < backoff(slot.refusals))
    {
        return Vec::new();
    }
    match &slot.space {
        Some(space) => to_resume(held, space),
        None => Vec::new(),
    }
}

/// Whether the storage warns on the tray (pure): urgent or full, never with unlimited storage.
pub fn alarming(space: Option<&StorageSpace>) -> bool {
    space.is_some_and(|s| !s.unlimited() && matches!(s.level.as_str(), "urgent" | "full"))
}

/// The tray menu's storage line (pure but for the window's language): "Storage full", or "Storage almost full: 1.9 GB
/// of 2 GB" when urgent; none otherwise, and none with unlimited storage.
pub fn tray_line(space: Option<&StorageSpace>) -> Option<String> {
    use crate::words::{tr, tr_with};
    let space = space.filter(|s| !s.unlimited())?;
    match space.level.as_str() {
        "full" => Some(tr("Storage full")),
        "urgent" => {
            let (used, total) = (size_text(space.used_bytes), size_text(space.total_bytes.unwrap_or_default()));
            Some(tr_with("Storage almost full: :used of :total", &[("used", &used), ("total", &total)]))
        }
        _ => None,
    }
}

/// The notification when a recording is kept on this computer because the storage is full (title, body).
pub fn held_notification() -> (String, String) {
    use crate::words::tr;
    (tr("Not saved to your account: storage full"), tr("It's kept on this computer."))
}

/// The safety net's notification due for a recording that waited `waited_days` whole days here, with the plan keeping
/// it `n` days (pure): 1, 2 and 3 on days n-2, n-1 and n (each at least day 1), 4 once more than n days passed; 0 none
/// yet. With 0 days the safety net is off: never.
pub fn stage_due(waited_days: u64, n: u32) -> u8 {
    if n == 0 {
        return 0;
    }
    let n = u64::from(n);
    if waited_days > n {
        4
    } else if waited_days >= n {
        3
    } else if waited_days >= n.saturating_sub(1).max(1) {
        2
    } else if waited_days >= n.saturating_sub(2).max(1) {
        1
    } else {
        0
    }
}

/// One safety-net notification: how many recordings, how many days, and whether their days are over.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct HeldNotice {
    pub count: usize,
    pub days: u64,
    pub passed: bool,
}

/// The safety-net notifications due now for the held recordings (pure), each stage once per recording: a recording
/// whose due stage is past its last one takes it (stages skipped are never sent late). At most one notification for the
/// days waited and one for the days over; nothing is ever deleted. `fallback_days`: the storage's answer for recordings
/// held before their refusal said its days.
pub fn held_notices(items: &mut [crate::net::uploader::PendingUpload], fallback_days: Option<u32>, now: chrono::DateTime<chrono::Utc>) -> Vec<HeldNotice> {
    let mut waiting = HeldNotice { count: 0, days: 0, passed: false };
    let mut over = HeldNotice { count: 0, days: 0, passed: true };
    for item in items.iter_mut().filter(|i| i.is_storage_full()) {
        let Some(at) = item.storage_full_at.as_deref().and_then(|t| chrono::DateTime::parse_from_rfc3339(t).ok()) else { continue };
        let waited = u64::try_from((now - at.with_timezone(&chrono::Utc)).num_days()).unwrap_or(0);
        let n = item.storage_full_days.or(fallback_days).unwrap_or(0);
        let due = stage_due(waited, n);
        if due <= item.storage_stage {
            continue;
        }
        item.storage_stage = due;
        if due == 4 {
            over.count += 1;
            over.days = over.days.max(u64::from(n));
        } else {
            waiting.count += 1;
            waiting.days = waiting.days.max(waited);
        }
    }
    [waiting, over].into_iter().filter(|n| n.count > 0).collect()
}

/// A safety-net notification's line, in the window's language.
pub fn held_notice_text(notice: &HeldNotice) -> String {
    use crate::words::tr_count_with;
    let days = notice.days.to_string();
    match (notice.passed, notice.days == 1) {
        (false, true) => tr_count_with(":count recording has waited a day on this computer. Free up space to upload it.|:count recordings have waited a day on this computer. Free up space to upload them.", notice.count, &[]),
        (false, false) => tr_count_with(":count recording has waited :days days on this computer. Free up space to upload it.|:count recordings have waited :days days on this computer. Free up space to upload them.", notice.count, &[("days", &days)]),
        (true, true) => tr_count_with("Storage still full: :count recording waited more than a day. Free up space to upload it.|Storage still full: :count recordings waited more than a day. Free up space to upload them.", notice.count, &[]),
        (true, false) => tr_count_with("Storage still full: :count recording waited more than :days days. Free up space to upload it.|Storage still full: :count recordings waited more than :days days. Free up space to upload them.", notice.count, &[("days", &days)]),
    }
}

/// Whether calls are not recorded at all now (pure): the storage is known full and the plan keeps no recording on this
/// computer for it (`full_device_days` 0: the safety net is off). Never with Unlimited storage or before an answer.
pub fn recording_blocked(space: Option<&StorageSpace>) -> bool {
    space.is_some_and(|s| !s.unlimited() && s.level == "full" && s.full_device_days == 0)
}

/// Why a recording didn't start while [`recording_blocked`], in the window's language.
pub fn blocked_text() -> String {
    crate::words::tr("Not recorded: your storage is full. Free up space to record calls again.")
}

/// What the pill says of the storage while a recording runs (pure): "urgent" or "full", none otherwise and never with
/// Unlimited storage.
pub fn recording_level(space: Option<&StorageSpace>) -> Option<&'static str> {
    match space.filter(|s| !s.unlimited())?.level.as_str() {
        "urgent" => Some("urgent"),
        "full" => Some("full"),
        _ => None,
    }
}

// ---- On the app --------------------------------------------------------------------------------------------------

/// Keeps what the server said of the storage (`None` with `missing_route`: an older server), sends again the held
/// recordings that now fit, and says the status (the banner, the tray, Settings › Storage follow it).
pub fn keep(app: &tauri::AppHandle, space: Option<StorageSpace>, missing_route: bool) {
    use tauri::Manager;
    let state = app.state::<crate::AppState>();
    state.storage.lock().unwrap_or_else(|p| p.into_inner()).kept(space, missing_route);
    release_held(app);
    crate::actions::emit_status(app);
}

/// Notes that an upload was just refused for full storage (with what the refusal said of the storage): held recordings
/// wait for more room than then, and for the wait after the refusals in a row.
pub fn note_refused(app: &tauri::AppHandle, refusal: Option<Refusal>) {
    use tauri::Manager;
    app.state::<crate::AppState>().storage.lock().unwrap_or_else(|p| p.into_inner()).refused(Instant::now(), refusal);
}

/// Asks `GET /api/v1/storage` now and keeps the answer. A failure changes nothing (the last answer stays).
pub async fn refresh(app: &tauri::AppHandle) -> crate::error::AppResult<Option<StorageSpace>> {
    use tauri::Manager;
    let state = app.state::<crate::AppState>();
    let api = state.api()?;
    let space = api.storage_space().await?;
    let missing = space.is_none();
    keep(app, space.clone(), missing);
    Ok(space)
}

/// The storage as last said (none before the first answer, or from an older server).
pub fn current(app: &tauri::AppHandle) -> Option<StorageSpace> {
    use tauri::Manager;
    app.try_state::<crate::AppState>().and_then(|s| s.storage.lock().unwrap_or_else(|p| p.into_inner()).space.clone())
}

/// Puts the held recordings that fit back in the queue (no network) and wakes the upload worker for them; how many.
pub fn release_held(app: &tauri::AppHandle) -> usize {
    use tauri::Manager;
    let state = app.state::<crate::AppState>();
    let slot = state.storage.lock().unwrap_or_else(|p| p.into_inner()).clone();
    let path = crate::net::sync::paths::uploads(&state.data_dir);
    let released = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = crate::net::uploader::UploadQueue::load(&path);
        let held = queue.held_storage();
        if held.is_empty() {
            return 0;
        }
        let mut blind = state.storage_blind_try.lock().unwrap_or_else(|p| p.into_inner());
        let now = Instant::now();
        let ids = release_now(&held, &slot, *blind, now);
        if ids.is_empty() {
            return 0;
        }
        if slot.space.is_none() {
            *blind = Some(now);
        }
        let n = queue.release_storage(&ids);
        let _ = queue.save(&path);
        n
    };
    if released > 0 {
        state.upload_notify.notify_one();
        crate::actions::emit_uploads(app);
    }
    released
}

/// How many recordings wait here for room, and their size on this computer.
pub fn held_summary(queue: &crate::net::uploader::UploadQueue) -> HeldSummary {
    let held = queue.held_storage();
    HeldSummary { count: held.len(), bytes: held.iter().map(|(_, b)| b).sum() }
}

/// Sends the safety net's notifications due now (each once per recording, kept in the queue so a restart doesn't send
/// it again); a click on one opens Free up space.
pub fn notify_held(app: &tauri::AppHandle) {
    use tauri::Manager;
    let state = app.state::<crate::AppState>();
    let fallback = current(app).map(|s| s.full_device_days);
    let path = crate::net::sync::paths::uploads(&state.data_dir);
    let notices = {
        let _guard = state.queue_lock.lock().unwrap_or_else(|p| p.into_inner());
        let mut queue = crate::net::uploader::UploadQueue::load(&path);
        let notices = held_notices(&mut queue.items, fallback, chrono::Utc::now());
        if !notices.is_empty() {
            let _ = queue.save(&path);
        }
        notices
    };
    for notice in &notices {
        if crate::notifications::send(app, crate::notifications::Category::Usage, &crate::words::tr("Storage full"), &held_notice_text(notice)) {
            note_notified(app);
        }
    }
}

/// A storage notification just went out: a click on it (bringing the app forward) opens Free up space.
pub fn note_notified(app: &tauri::AppHandle) {
    use tauri::Manager;
    *app.state::<crate::AppState>().storage_notified.lock().unwrap_or_else(|p| p.into_inner()) = Some(Instant::now());
}

/// A call auto mode would have recorded was not, as the storage is full with the safety net off: the notification
/// (refusal::say) opens Free up space, and the pill says it for a few seconds with Free up space, unless EchoLedger's
/// windows are off the screen.
pub fn blocked_call(app: &tauri::AppHandle, source_app: &str) {
    use tauri::Manager;
    note_notified(app);
    let state = app.state::<crate::AppState>();
    let concealed = app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.concealed());
    if concealed || state.capture.is_recording() {
        return;
    }
    crate::overlay::set_pill_visible(app, true);
    crate::lifecycle::emit(app, crate::overlay::PILL, "pill:blocked", serde_json::json!({}));
    // The after-call card beside it: "Not recorded · storage full", Free up space and Not now.
    crate::actions::show_refused(app, source_app);
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(BLOCKED_PILL).await;
        if !app.state::<crate::AppState>().capture.is_recording() {
            crate::overlay::set_pill_visible(&app, false);
        }
    });
}

/// How long the pill says a call isn't recorded for full storage.
pub const BLOCKED_PILL: Duration = Duration::from_secs(8);

/// Signed out, or another account signed in: nothing of the last account's storage stays (its answer, its refusals, a
/// refusal not yet read, the blind tries and a notification's click).
pub fn forget(app: &tauri::AppHandle) {
    use tauri::Manager;
    let state = app.state::<crate::AppState>();
    *state.storage.lock().unwrap_or_else(|p| p.into_inner()) = StorageSlot::default();
    *state.storage_blind_try.lock().unwrap_or_else(|p| p.into_inner()) = None;
    *state.storage_notified.lock().unwrap_or_else(|p| p.into_inner()) = None;
    let _ = take_refusal();
}

#[cfg(test)]
mod tests {
    use super::*;

    fn space(level: &str, total: Option<u64>, free: Option<u64>) -> StorageSpace {
        StorageSpace { level: level.into(), total_bytes: total, free_bytes: free, used_bytes: total.unwrap_or(0).saturating_sub(free.unwrap_or(0)), ..StorageSpace::default() }
    }

    fn held(items: &[(&str, u64)]) -> Vec<(String, u64)> {
        items.iter().map(|(id, b)| (id.to_string(), *b)).collect()
    }

    #[test]
    fn sizes_read_as_the_phone_says_them() {
        assert_eq!(size_text(0), "0 MB");
        assert_eq!(size_text(512 * MB), "512 MB");
        assert_eq!(size_text(31 * MB + MB / 2), "31.5 MB");
        assert_eq!(size_text(GB * 18 / 10), "1.8 GB");
        assert_eq!(size_text(2 * GB), "2 GB");
        assert_eq!(size_text(1023 * MB + MB * 96 / 100), "1 GB");
        assert_eq!(size_text(1_932_735_283), "1.8 GB");
        assert_eq!(size_text(14_680_064), "14 MB");
        assert_eq!(size_text(1), "0.1 MB");
    }

    /// The cases every app checks (web/tests/Fixtures/sizes.json): the tray and the notices say sizes as the pages do.
    #[test]
    fn sizes_follow_the_cases_every_app_shares() {
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../../web/tests/Fixtures/sizes.json");
        let fixture: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(&path).expect("sizes.json")).expect("JSON");
        let cases = fixture["cases"].as_array().expect("cases");
        assert!(!cases.is_empty());
        for case in cases {
            let bytes = case["bytes"].as_u64().expect("bytes");
            assert_eq!(size_text(bytes), case["text"].as_str().expect("text"), "{bytes} bytes");
        }
    }

    #[test]
    fn held_recordings_go_again_only_when_they_fit() {
        let three = held(&[("a", 30 * MB), ("b", 80 * MB), ("c", 10 * MB)]);
        assert!(to_resume(&three, &space("full", Some(2 * GB), Some(0))).is_empty(), "none while full");
        assert!(to_resume(&three, &space("full", Some(2 * GB), Some(GB))).is_empty(), "full says full whatever the bytes");
        assert_eq!(to_resume(&three, &space("urgent", Some(2 * GB), Some(100 * MB))), vec!["a", "c"], "oldest first, each that still fits");
        assert_eq!(to_resume(&three, &space("ok", Some(2 * GB), Some(GB))), vec!["a", "b", "c"]);
        assert_eq!(to_resume(&three, &space("full", None, None)), vec!["a", "b", "c"], "unlimited sends them all");
        assert!(to_resume(&three, &space("warning", Some(2 * GB), None)).is_empty(), "no free bytes said: they wait");
    }

    #[test]
    fn a_server_that_cannot_say_gets_them_once_an_hour() {
        let one = held(&[("a", MB)]);
        let now = Instant::now();
        let unknown = StorageSlot::default();
        assert!(release_now(&one, &unknown, None, now).is_empty(), "not asked yet: they wait");
        let older = StorageSlot { missing_route: true, ..StorageSlot::default() };
        assert_eq!(release_now(&one, &older, None, now), vec!["a"]);
        assert!(release_now(&one, &older, Some(now), now + Duration::from_secs(600)).is_empty(), "not again within the hour");
        assert_eq!(release_now(&one, &older, Some(now), now + BLIND_RETRY), vec!["a"]);
        let full = StorageSlot { space: Some(space("full", Some(GB), Some(0))), ..StorageSlot::default() };
        assert!(release_now(&one, &full, None, now).is_empty());
    }

    #[test]
    fn the_wait_after_refusals_doubles_up_to_six_hours() {
        assert_eq!(backoff(0), Duration::ZERO);
        assert_eq!(backoff(1), Duration::from_secs(120));
        assert_eq!(backoff(2), Duration::from_secs(240));
        assert_eq!(backoff(3), Duration::from_secs(480));
        assert_eq!(backoff(8), Duration::from_secs(120 * 128));
        assert_eq!(backoff(9), BACKOFF_CAP);
        assert_eq!(backoff(40), BACKOFF_CAP);
    }

    /// The storage after a GET: `used` of 2 GB, the free bytes as the GET counts them (uploads under way left out).
    fn read(used: u64, free: u64) -> StorageSpace {
        StorageSpace { used_bytes: used, free_bytes: Some(free), ..space("urgent", Some(2 * GB), Some(free)) }
    }

    #[test]
    fn a_roomy_answer_the_refusal_contradicts_sends_nothing_again_until_the_room_grows() {
        let one = held(&[("a", MB)]);
        let t0 = Instant::now();
        let mut slot = StorageSlot::default();
        // The GET says there is room, the upload is refused anyway (the server counts uploads still under way).
        slot.kept(Some(read(GB, GB)), false);
        assert_eq!(release_now(&one, &slot, None, t0), vec!["a"], "room said: it goes");
        slot.refused(t0, Some(Refusal { snapshot: Some(Snapshot { used_bytes: GB, total_bytes: Some(2 * GB) }), full_device_days: Some(7) }));
        // The next GETs say the same free bytes: not sent again, however long it waits.
        slot.kept(Some(read(GB, GB)), false);
        assert!(release_now(&one, &slot, None, t0 + Duration::from_secs(30)).is_empty());
        assert!(release_now(&one, &slot, None, t0 + Duration::from_secs(24 * 3600)).is_empty(), "the same room is not more room");
        // Space freed: it goes at once.
        slot.kept(Some(read(GB - 50 * MB, GB + 50 * MB)), false);
        assert_eq!(release_now(&one, &slot, None, t0 + Duration::from_secs(60)), vec!["a"], "more room");
    }

    #[test]
    fn a_refusal_that_saw_less_room_than_the_last_answer_still_waits_its_backoff() {
        let one = held(&[("a", MB)]);
        let t0 = Instant::now();
        let mut slot = StorageSlot::default();
        // The last answer: 1 GB used of 2 GB. The refusal saw 1.5 GB used (uploads still under way on the server), so
        // the known answer reads as more room than the refusal at once: not a reason to send again at once.
        slot.kept(Some(read(GB, GB)), false);
        slot.refused(t0, Some(Refusal { snapshot: Some(Snapshot { used_bytes: GB + GB / 2, total_bytes: Some(2 * GB) }), full_device_days: None }));
        assert!(slot.grew() && slot.refused_at.is_some());
        assert!(release_now(&one, &slot, None, t0 + Duration::from_secs(60)).is_empty(), "within the wait after the refusal");
        assert_eq!(release_now(&one, &slot, None, t0 + backoff(1)), vec!["a"], "the wait over");
    }

    #[test]
    fn refused_again_without_more_room_doubles_the_wait() {
        // A server that cannot say its storage: the held recordings are tried blind, after the wait.
        let one = held(&[("a", MB)]);
        let t0 = Instant::now();
        let mut slot = StorageSlot::default();
        slot.kept(None, true);
        slot.refused(t0, None);
        // A new recording refused a minute later, before any more room: the wait doubles from then.
        let t1 = t0 + Duration::from_secs(60);
        slot.refused(t1, None);
        assert_eq!(slot.refusals, 2);
        assert_eq!(backoff(2), Duration::from_secs(240));
        assert!(release_now(&one, &slot, None, t1 + backoff(1)).is_empty(), "2 min is not enough after two refusals");
        assert_eq!(release_now(&one, &slot, None, t1 + Duration::from_secs(240)), vec!["a"]);
    }

    #[test]
    fn a_refusal_without_the_storage_takes_the_next_answer_as_its_snapshot() {
        let one = held(&[("a", MB)]);
        let t0 = Instant::now();
        let mut slot = StorageSlot::default();
        slot.kept(Some(read(GB, GB)), false);
        slot.refused(t0, None);
        assert!(slot.snapshot_pending && !slot.grew(), "no snapshot yet: not more room");
        assert!(release_now(&one, &slot, None, t0 + Duration::from_secs(3600)).is_empty());
        slot.kept(Some(read(GB, GB)), false);
        assert_eq!(slot.snapshot, Some(Snapshot { used_bytes: GB, total_bytes: Some(2 * GB) }));
        assert!(release_now(&one, &slot, None, t0 + Duration::from_secs(3600)).is_empty(), "the same answer again");
        slot.kept(Some(read(GB - 1, GB + 1)), false);
        assert_eq!(release_now(&one, &slot, None, t0 + Duration::from_secs(3600)), vec!["a"]);
    }

    #[test]
    fn more_storage_or_unlimited_is_more_room() {
        let before = Snapshot { used_bytes: 2 * GB, total_bytes: Some(2 * GB) };
        assert!(before.grew_to(&space("ok", Some(10 * GB), Some(8 * GB))), "storage added");
        assert!(before.grew_to(&StorageSpace { used_bytes: 2 * GB, ..space("ok", None, None) }), "unlimited now");
        assert!(before.grew_to(&StorageSpace { used_bytes: 2 * GB - 1, ..space("full", Some(2 * GB), Some(1)) }), "space freed");
        assert!(!before.grew_to(&StorageSpace { used_bytes: 2 * GB, ..space("full", Some(2 * GB), Some(0)) }));
        assert!(!before.grew_to(&StorageSpace { used_bytes: 2 * GB + 5, ..space("full", Some(GB), Some(0)) }), "a smaller plan");
    }

    #[test]
    fn a_refusal_body_says_the_storage_and_the_days() {
        let body = serde_json::json!({"message": "Storage full", "code": "storage_full", "limit": "storage_bytes", "used_bytes": 2147483648u64,
            "total_bytes": 2147483648u64, "incoming_bytes": 5242880, "level": "full", "full_device_days": 7});
        assert_eq!(refusal_from(&body), Some(Refusal { snapshot: Some(Snapshot { used_bytes: 2 * GB, total_bytes: Some(2 * GB) }), full_device_days: Some(7) }));
        assert_eq!(refusal_from(&serde_json::json!({"code": "storage_limit_reached", "message": "x"})), None);
        assert_eq!(refusal_from(&serde_json::json!({"full_device_days": 0})), Some(Refusal { snapshot: None, full_device_days: Some(0) }));
        assert_eq!(days_at_refusal(refusal_from(&body).as_ref(), Some(&StorageSpace { full_device_days: 3, ..StorageSpace::default() })), Some(7));
        assert_eq!(days_at_refusal(None, Some(&StorageSpace { full_device_days: 3, ..StorageSpace::default() })), Some(3));
        assert_eq!(days_at_refusal(None, None), None);
        stash_refusal(refusal_from(&body));
        assert_eq!(take_refusal().and_then(|r| r.full_device_days), Some(7));
        assert_eq!(take_refusal(), None, "taken once");
    }

    #[test]
    fn the_tray_line_says_full_or_almost_full_only() {
        assert_eq!(tray_line(Some(&space("full", Some(2 * GB), Some(0)))).as_deref(), Some("Storage full"));
        let urgent = StorageSpace { used_bytes: GB * 19 / 10, ..space("urgent", Some(2 * GB), Some(GB / 10)) };
        assert_eq!(tray_line(Some(&urgent)).as_deref(), Some("Storage almost full: 1.9 GB of 2 GB"));
        assert_eq!(tray_line(Some(&space("warning", Some(2 * GB), Some(GB / 5)))), None);
        assert_eq!(tray_line(Some(&space("full", None, None))), None, "unlimited never warns");
        assert_eq!(tray_line(None), None);
        assert!(alarming(Some(&urgent)) && !alarming(Some(&space("warning", Some(GB), Some(1)))) && !alarming(Some(&space("full", None, None))) && !alarming(None));
    }

    #[test]
    fn the_documented_answers_read() {
        let get: serde_json::Value = serde_json::from_str(r#"{"data": {"used_bytes": 1932735283, "total_bytes": 2147483648, "free_bytes": 214748365, "percent": 90.0,
          "level": "warning", "hours_left": 14.6, "bytes_per_hour": 14680064,
          "breakdown": {"audio": 1800000000, "screens": 100000000, "files": 20000000, "trash": 12735283},
          "plan": {"key": "free", "name": "Free", "storage_bytes": 2147483648},
          "bonus_bytes": 0, "addon_bytes": 0, "addons_allowed": false, "full_device_days": 7,
          "levels": {"notice": 80, "warning": 90, "urgent": 95, "full": 100},
          "text": "1.8 GB of 2 GB used"}}"#).unwrap();
        let s: StorageSpace = serde_json::from_value(get["data"].clone()).unwrap();
        assert_eq!((s.level.as_str(), s.total_bytes, s.full_device_days, s.plan.name.as_str()), ("warning", Some(2_147_483_648), 7, "Free"));
        assert_eq!(s.breakdown.trash, 12_735_283);
        assert_eq!(s.levels.urgent, 95.0);
        let unlimited: StorageSpace = serde_json::from_str(r#"{"used_bytes": 5, "total_bytes": null, "level": "ok"}"#).unwrap();
        assert!(unlimited.unlimited());
        let free: FreeUp = serde_json::from_str(r#"{"preview": false, "items": {"old_audio": {"count": 3, "bytes": 31457280, "frees_now": false, "permanent": false},
          "large_imports": {"count": 1, "bytes": 26214400, "frees_now": false, "permanent": false},
          "empty_trash": {"count": 2, "bytes": 8388608, "frees_now": true, "permanent": true}},
          "total": {"count": 6, "bytes": 66060288}, "storage": {"used_bytes": 1, "total_bytes": 2, "level": "ok"}}"#).unwrap();
        assert!(free.items.empty_trash.permanent && !free.items.old_audio.frees_now);
        assert_eq!(free.total.bytes, 66_060_288);
        assert_eq!(free.storage.unwrap().level, "ok");
    }

    fn held_item(at: &str, days: Option<u32>, stage: u8) -> crate::net::uploader::PendingUpload {
        crate::net::uploader::PendingUpload {
            state: crate::net::uploader::states::STORAGE_FULL.into(),
            storage_full_at: Some(at.into()),
            storage_full_days: days,
            storage_stage: stage,
            ..crate::net::uploader::PendingUpload::default()
        }
    }

    #[test]
    fn the_safety_net_tells_on_its_last_three_days_and_once_they_are_over() {
        // Seven days: on days 5, 6 and 7, then once more than 7 days passed.
        let seven: Vec<u8> = (0..=9).map(|d| stage_due(d, 7)).collect();
        assert_eq!(seven, [0, 0, 0, 0, 0, 1, 2, 3, 4, 4]);
        // Few days: never before the first day, each stage at least day 1.
        assert_eq!((0..=3).map(|d| stage_due(d, 1)).collect::<Vec<_>>(), [0, 3, 4, 4]);
        assert_eq!((0..=3).map(|d| stage_due(d, 2)).collect::<Vec<_>>(), [0, 2, 3, 4]);
        assert_eq!((0..=4).map(|d| stage_due(d, 3)).collect::<Vec<_>>(), [0, 1, 2, 3, 4]);
        // No days: the safety net is off, nothing to tell.
        assert!((0..30).all(|d| stage_due(d, 0) == 0));
    }

    #[test]
    fn each_stage_is_told_once_and_a_late_look_tells_only_the_newest() {
        use chrono::TimeZone;
        let start = "2026-12-01T10:00:00+00:00";
        let day = |n: i64| chrono::Utc.with_ymd_and_hms(2026, 12, 1, 10, 0, 0).unwrap() + chrono::Duration::days(n) + chrono::Duration::minutes(1);
        let mut items = vec![held_item(start, Some(7), 0)];
        assert!(held_notices(&mut items, None, day(4)).is_empty());
        assert_eq!(held_notices(&mut items, None, day(5)), [HeldNotice { count: 1, days: 5, passed: false }]);
        assert!(held_notices(&mut items, None, day(5)).is_empty(), "once a stage");
        assert_eq!(items[0].storage_stage, 1);
        // The app was closed for days 6 and 7: the newest stage only, once.
        assert_eq!(held_notices(&mut items, None, day(7)), [HeldNotice { count: 1, days: 7, passed: false }]);
        assert_eq!(items[0].storage_stage, 3);
        assert_eq!(held_notices(&mut items, None, day(8)), [HeldNotice { count: 1, days: 7, passed: true }]);
        assert!(held_notices(&mut items, None, day(30)).is_empty(), "the days over are told once");
        assert_eq!(items[0].state, crate::net::uploader::states::STORAGE_FULL, "never deleted, never failed");
        // Two recordings over their days at once: one notification; the storage's days stand in for one without its own.
        let mut two = vec![held_item(start, None, 3), held_item(start, Some(7), 3), crate::net::uploader::PendingUpload::default()];
        assert_eq!(held_notices(&mut two, Some(7), day(9)), [HeldNotice { count: 2, days: 7, passed: true }]);
        // Without days the safety net is off.
        let mut off = vec![held_item(start, Some(0), 0)];
        assert!(held_notices(&mut off, Some(7), day(20)).is_empty());
    }

    #[test]
    fn the_safety_net_s_lines() {
        assert_eq!(held_notice_text(&HeldNotice { count: 1, days: 5, passed: false }), "1 recording has waited 5 days on this computer. Free up space to upload it.");
        assert_eq!(held_notice_text(&HeldNotice { count: 2, days: 1, passed: false }), "2 recordings have waited a day on this computer. Free up space to upload them.");
        assert_eq!(held_notice_text(&HeldNotice { count: 3, days: 7, passed: true }), "Storage still full: 3 recordings waited more than 7 days. Free up space to upload them.");
        assert_eq!(held_notice_text(&HeldNotice { count: 1, days: 1, passed: true }), "Storage still full: 1 recording waited more than a day. Free up space to upload it.");
    }

    #[test]
    fn full_storage_without_the_safety_net_records_nothing() {
        let full = |days: u32| StorageSpace { full_device_days: days, ..space("full", Some(2 * GB), Some(0)) };
        assert!(recording_blocked(Some(&full(0))));
        assert!(!recording_blocked(Some(&full(7))), "with the safety net, recordings wait here");
        assert!(!recording_blocked(Some(&StorageSpace { full_device_days: 0, ..space("urgent", Some(2 * GB), Some(GB / 10)) })));
        assert!(!recording_blocked(Some(&StorageSpace { full_device_days: 0, ..space("full", None, None) })), "unlimited");
        assert!(!recording_blocked(None), "not known yet");
        assert_eq!(blocked_text(), "Not recorded: your storage is full. Free up space to record calls again.");
    }

    #[test]
    fn the_pill_says_almost_full_or_full() {
        assert_eq!(recording_level(Some(&space("urgent", Some(GB), Some(1)))), Some("urgent"));
        assert_eq!(recording_level(Some(&space("full", Some(GB), Some(0)))), Some("full"));
        assert_eq!(recording_level(Some(&space("warning", Some(GB), Some(9)))), None);
        assert_eq!(recording_level(Some(&space("full", None, None))), None, "unlimited");
        assert_eq!(recording_level(None), None);
    }

    #[test]
    fn signing_out_leaves_nothing_of_the_storage() {
        let mut slot = StorageSlot::default();
        slot.kept(Some(space("full", Some(GB), Some(0))), false);
        slot.refused(Instant::now(), None);
        slot.refused(Instant::now(), None);
        assert_ne!(slot, StorageSlot::default());
        // What `forget` puts in its place.
        slot = StorageSlot::default();
        assert!(slot.space.is_none() && slot.refused_at.is_none() && slot.refusals == 0 && slot.snapshot.is_none() && !slot.snapshot_pending);
    }

    #[test]
    fn a_click_on_a_storage_notification_opens_free_up_space() {
        let payload = serde_json::to_value(crate::actions::free_up_payload()).unwrap();
        assert_eq!(payload["view"], "free-up");
        assert!(payload.get("section").is_none() && payload["recordingId"].is_null());
    }

    #[test]
    fn more_room_starts_the_wait_over_the_moment_it_grows() {
        let one = held(&[("a", MB)]);
        let t0 = Instant::now();
        let mut slot = StorageSlot::default();
        slot.kept(Some(read(GB, GB)), false);
        let at = |used| Some(Refusal { snapshot: Some(Snapshot { used_bytes: used, total_bytes: Some(2 * GB) }), full_device_days: None });
        slot.refused(t0, at(GB));
        slot.refused(t0, at(GB));
        slot.kept(Some(read(GB, GB)), false);
        assert_eq!(slot.refusals, 2, "the same room: the wait stays");
        slot.kept(Some(read(GB - 50 * MB, GB + 50 * MB)), false);
        assert_eq!(slot.refusals, 0, "more room: the wait starts over as it grows, before anything is sent");
        assert_eq!(release_now(&one, &slot, None, t0 + Duration::from_secs(1)), vec!["a"], "and they go at once");
        slot.refused(t0 + Duration::from_secs(2), at(GB - 50 * MB));
        assert_eq!(slot.refusals, 1, "a refusal after it waits from the first step");
    }

    #[test]
    fn a_call_not_recorded_shows_the_after_call_card() {
        let code = include_str!("storage.rs");
        let body = &code[code.find("pub fn blocked_call(").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("crate::actions::show_refused(app, source_app)"), "{body}");
    }

    #[test]
    fn a_click_on_a_storage_notification_opens_free_up_space_with_the_window_open_too() {
        let actions = include_str!("actions.rs");
        let outside = &actions[actions.find("pub fn show_main_from_outside(").unwrap()..];
        let outside = &outside[..outside.find("\n}\n").unwrap()];
        let storage = &outside[outside.find("storage_notified").unwrap()..];
        assert!(storage.contains("if storage.is_some() {"), "{storage}");
        assert!(!storage.contains("main_exists"), "an open window is brought forward and opens the sheet as well");
    }

    #[test]
    fn signing_out_and_another_account_forget_the_storage() {
        let commands = include_str!("commands.rs");
        for start in ["pub async fn unpair(", "async fn adopt_registration("] {
            let at = commands.find(start).unwrap_or_else(|| panic!("{start}"));
            let body = &commands[at..at + commands[at..].find("\n}\n").unwrap()];
            assert!(body.contains("crate::storage::forget("), "{start} forgets the storage");
        }
        let code = include_str!("storage.rs");
        let forget = &code[code.find("pub fn forget(").unwrap()..];
        let forget = &forget[..forget.find("\n}\n").unwrap()];
        for part in ["StorageSlot::default()", "storage_blind_try", "storage_notified", "take_refusal()"] {
            assert!(forget.contains(part), "forget clears {part}");
        }
    }

    #[test]
    fn get_more_opens_only_a_page_of_the_signed_in_server() {
        let server = "https://echo.example.test";
        let more = "https://echo.example.test/app/settings/storage/more?pack=3&period=month";
        assert_eq!(get_more_link(more, Some(server)).as_deref(), Some(more));
        assert!(get_more_link("https://ECHO.example.test:443/app/settings/storage/more", Some("https://echo.example.test/")).is_some());
        for other in ["https://elsewhere.example/app/settings/storage/more", "http://echo.example.test/more", "https://echo.example.test:8443/more",
                      "https://echo.example.test.evil.example/more", "https://user@evil.example/more", "javascript:alert(1)", "not a url", ""] {
            assert_eq!(get_more_link(other, Some(server)), None, "{other}");
        }
        assert_eq!(get_more_link(more, None), None, "signed out");
        // A server on this computer while building, as the sign-in allows it.
        assert!(get_more_link("http://localhost:8000/app/settings/storage/more", Some("http://localhost:8000")).is_some());
        assert!(get_more_link("http://localhost:9000/more", Some("http://localhost:8000")).is_none());
    }

    #[test]
    fn the_storage_says_its_running_add_ons_and_where_get_more_opens() {
        let body = serde_json::json!({"used_bytes": 1, "total_bytes": 2, "level": "ok",
            "addons": [{"id": 7, "name": "+5 GB", "bytes": 5368709120u64, "period": "month", "starts_at": "2026-12-15T10:00:00+00:00", "ends_at": "2027-01-15T10:00:00+00:00"}],
            "get_more_url": "https://echo.example.test/app/settings/storage/more"});
        let space: StorageSpace = serde_json::from_value(body).unwrap();
        assert_eq!(space.addons.len(), 1);
        assert_eq!(space.addons[0].name.as_deref(), Some("+5 GB"));
        assert_eq!(space.addons[0].bytes, 5_368_709_120);
        assert_eq!(space.addons[0].ends_at.as_deref(), Some("2027-01-15T10:00:00+00:00"));
        assert_eq!(space.get_more_url.as_deref(), Some("https://echo.example.test/app/settings/storage/more"));
        // Said on to the window as read; an older server sends neither.
        let sent = serde_json::to_value(&space).unwrap();
        assert_eq!(sent["get_more_url"], "https://echo.example.test/app/settings/storage/more");
        let older: StorageSpace = serde_json::from_value(serde_json::json!({"used_bytes": 1, "total_bytes": 2})).unwrap();
        assert!(older.addons.is_empty() && older.get_more_url.is_none());
    }

    #[test]
    fn the_storage_says_the_person_s_own_days_kept_forever_or_nothing_from_an_older_server() {
        let read = |extra: serde_json::Value| -> StorageSpace {
            let mut body = serde_json::json!({"used_bytes": 1, "total_bytes": 2});
            body.as_object_mut().unwrap().extend(extra.as_object().unwrap().clone());
            serde_json::from_value(body).unwrap()
        };
        // 2.0.0-ao: the days in use for this person (their Keep recordings for), null when nothing is deleted.
        let chosen = read(serde_json::json!({"retention_days": 14}));
        assert_eq!(chosen.retention_days, Some(Some(14)));
        assert_eq!(serde_json::to_value(&chosen).unwrap()["retention_days"], 14);
        let forever = read(serde_json::json!({"retention_days": null}));
        assert_eq!(forever.retention_days, Some(None));
        let sent = serde_json::to_value(&forever).unwrap();
        assert!(sent.as_object().unwrap().contains_key("retention_days") && sent["retention_days"].is_null(), "null is said on as null");
        // An older server: no field, and none said on (the window falls back to GET /api/storage's days).
        let older = read(serde_json::json!({}));
        assert_eq!(older.retention_days, None);
        assert!(!serde_json::to_value(&older).unwrap().as_object().unwrap().contains_key("retention_days"));
        // Anything else is not a day count: read as not said.
        assert_eq!(read(serde_json::json!({"retention_days": "14"})).retention_days, None);
    }
}
