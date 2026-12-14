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
    #[serde(default)]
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

/// After an upload was refused for full storage, held recordings wait at least this long before going again, unless the
/// storage has more room meanwhile (space freed, storage added): the server may count uploads still under way, so a
/// storage that looks roomy is not enough to send the same recording again at once.
pub const REFUSAL_PAUSE: Duration = Duration::from_secs(2 * 60);

/// What this computer knows of the storage: the last answer, whether the server has no such route (older), and when an
/// upload was last refused for full storage.
#[derive(Clone, Debug, Default)]
pub struct StorageSlot {
    pub space: Option<StorageSpace>,
    pub missing_route: bool,
    pub refused_at: Option<Instant>,
}

/// Whether the storage has more room than before (pure): less used, or a bigger total (or none: Unlimited).
pub fn room_grew(old: Option<&StorageSpace>, new: Option<&StorageSpace>) -> bool {
    match (old, new) {
        (Some(old), Some(new)) => {
            new.used_bytes < old.used_bytes || new.unlimited() && !old.unlimited() || matches!((old.total_bytes, new.total_bytes), (Some(a), Some(b)) if b > a)
        }
        _ => false,
    }
}

/// "1.8 GB", "2 GB", "512 MB", "31.5 MB" (pure): GB from 1 GB (1024³ bytes), one decimal rounded half up, without a
/// trailing .0. The phone says sizes the same way.
pub fn size_text(bytes: u64) -> String {
    // Tenths of a MB, rounded half up, in whole numbers so no float decides a boundary.
    let tenths_mb = (u128::from(bytes) * 10 + u128::from(MB) / 2) / u128::from(MB);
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

/// The held recordings to send again now (pure): what the storage has room for, or, from a server that cannot say,
/// all of them once an hour (`last_blind` is the last such try). None known yet, or just refused: they wait.
pub fn release_now(held: &[(String, u64)], slot: &StorageSlot, last_blind: Option<Instant>, now: Instant) -> Vec<String> {
    if slot.refused_at.is_some_and(|t| now.duration_since(t) < REFUSAL_PAUSE) {
        return Vec::new();
    }
    match &slot.space {
        Some(space) => to_resume(held, space),
        None if slot.missing_route && last_blind.is_none_or(|t| now.duration_since(t) >= BLIND_RETRY) => held.iter().map(|(id, _)| id.clone()).collect(),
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

// ---- On the app --------------------------------------------------------------------------------------------------

/// Keeps what the server said of the storage (`None` with `missing_route`: an older server), sends again the held
/// recordings that now fit, and says the status (the banner, the tray, Settings › Storage follow it).
pub fn keep(app: &tauri::AppHandle, space: Option<StorageSpace>, missing_route: bool) {
    use tauri::Manager;
    let state = app.state::<crate::AppState>();
    {
        let mut slot = state.storage.lock().unwrap_or_else(|p| p.into_inner());
        if room_grew(slot.space.as_ref(), space.as_ref()) {
            slot.refused_at = None;
        }
        slot.space = space;
        slot.missing_route = missing_route;
    }
    release_held(app);
    crate::actions::emit_status(app);
}

/// Notes that an upload was just refused for full storage: held recordings wait [`REFUSAL_PAUSE`] or for more room.
pub fn note_refused(app: &tauri::AppHandle) {
    use tauri::Manager;
    app.state::<crate::AppState>().storage.lock().unwrap_or_else(|p| p.into_inner()).refused_at = Some(Instant::now());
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
        assert_eq!(size_text(1), "0 MB");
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
        let older = StorageSlot { space: None, missing_route: true, refused_at: None };
        assert_eq!(release_now(&one, &older, None, now), vec!["a"]);
        assert!(release_now(&one, &older, Some(now), now + Duration::from_secs(600)).is_empty(), "not again within the hour");
        assert_eq!(release_now(&one, &older, Some(now), now + BLIND_RETRY), vec!["a"]);
        let full = StorageSlot { space: Some(space("full", Some(GB), Some(0))), missing_route: false, refused_at: None };
        assert!(release_now(&one, &full, None, now).is_empty());
    }

    #[test]
    fn a_refused_recording_waits_a_little_before_going_again() {
        let one = held(&[("a", MB)]);
        let now = Instant::now();
        let roomy = StorageSlot { space: Some(space("urgent", Some(GB), Some(10 * MB))), missing_route: false, refused_at: Some(now) };
        assert!(release_now(&one, &roomy, None, now + Duration::from_secs(30)).is_empty(), "the server may count uploads under way");
        assert_eq!(release_now(&one, &roomy, None, now + REFUSAL_PAUSE), vec!["a"]);
        // More room ends the wait at once (keep clears the mark).
        let before = space("full", Some(GB), Some(0));
        let freed = StorageSpace { used_bytes: before.used_bytes - 1, ..space("urgent", Some(GB), Some(1)) };
        assert!(room_grew(Some(&before), Some(&freed)));
        assert!(room_grew(Some(&before), Some(&space("ok", Some(2 * GB), Some(GB)))), "storage added");
        assert!(room_grew(Some(&before), Some(&space("ok", None, None))), "unlimited now");
        assert!(!room_grew(Some(&before), Some(&before)));
        assert!(!room_grew(None, Some(&before)));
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
}
