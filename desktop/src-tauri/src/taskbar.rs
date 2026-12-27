//! FIX-12 (PLAN_V2_1_POLISH): EchoLedger on Windows' taskbar and in its notification area.
//!
//! - The taskbar's right click (Jump List): Tasks that follow the moment as the Mac's Dock menu does, Record now or Stop
//!   recording · New voice note or Stop voice note · Import audio files… · Call Assistant, and a Hide from screen shares
//!   group (the four times, Stop hiding while hidden), each starting EchoLedger.exe with `--action=…`; written again when
//!   the moment changes (`tasks_follow`, from the status). The single-instance plugin hands a second start's arguments to
//!   the running app, a first start reads its own. Each runs as the menu bar's command does (`native_menu::picked`), so
//!   the core records with the window closed.
//! - The taskbar icon: a small red dot while recording (never animated), and the progress of a long import.
//! - Open with: the audio types EchoLedger takes are added to Explorer's Open with (HKCU …\OpenWithProgids), never made
//!   EchoLedger's by default; a file opened that way is imported as the Import button's (`dock::opened`, its guard).
//! - Closing: ✕ keeps EchoLedger in the notification area (said once, with how to quit), or quits as "When I close the
//!   window" says; once after install, a tip that Windows 11 hides new tray icons.
//! - S4: "Transcribe with EchoLedger" in Explorer's classic right-click menu for the audio and video files the Import
//!   button takes (imported as Open with's are); a "Recent recordings" group in the Jump List (none while the app lock is
//!   on, so no title shows on a locked computer), each opening its recording; the thumbnail buttons are `thumbs.rs`.

use std::path::PathBuf;

use tauri::{AppHandle, Manager};

/// Every `--action=` value a Jump List entry starts EchoLedger with, and the command it runs: the Tasks' and the Hide
/// from screen shares group's. Only these are taken from a start's arguments.
pub const JUMP_ACTIONS: [(&str, &str); 10] = [
    ("new-recording", "file.newRecording"),
    ("stop-recording", "live.stopRecording"),
    ("new-voice-note", "file.newVoiceNote"),
    ("import", "file.importAudio"),
    ("live-assist", "live.openAssistant"),
    ("hide-15", "live.hide15"),
    ("hide-60", "live.hide60"),
    ("hide-until-quit", "live.hideUntilQuit"),
    ("hide-until-off", "live.hideUntilOff"),
    ("stop-hiding", "live.stopHiding"),
];

/// Every task's words, before translation (for the words check).
pub const JUMP_WORDS: [&str; 6] = ["Record now", "Stop recording", "New voice note", "Stop voice note", "Import audio files…", ASSISTANT_TASK];

/// The moment the Jump List follows, as the Dock's menu does (`dock::dock_lines`): a recording, a voice note into the
/// microphone, whether this computer records (a viewer's doesn't), and whether the main window is hidden from shares.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct JumpMoment {
    pub recording: bool,
    pub mic_note: bool,
    pub can_record: bool,
    pub hiding: bool,
}

impl JumpMoment {
    /// Nothing running on a computer that records.
    pub const IDLE: JumpMoment = JumpMoment { recording: false, mic_note: false, can_record: true, hiding: false };
}

/// The Jump List's Tasks for the moment, in order (pure): the `--action=` value and Windows' words, before translation.
/// As the Dock's menu: Record now or Stop recording, New voice note (Stop voice note while one runs, none during another
/// recording), neither on a viewer's computer; then Import audio files… and Call Assistant, always.
pub fn jump_tasks(moment: JumpMoment) -> Vec<(&'static str, &'static str)> {
    let mut tasks = Vec::new();
    if moment.can_record || moment.recording {
        tasks.push(if moment.recording { ("stop-recording", "Stop recording") } else { ("new-recording", "Record now") });
        if !moment.recording || moment.mic_note {
            tasks.push(("new-voice-note", if moment.mic_note { "Stop voice note" } else { "New voice note" }));
        }
    }
    tasks.push(("import", "Import audio files…"));
    tasks.push(("live-assist", ASSISTANT_TASK));
    tasks
}

/// The Jump List's Hide from screen shares group (pure): the set every menu has in Windows' words
/// (`native_menu::hide_from_shares`), the four times and Stop hiding while the main window is hidden, as `--action=`
/// values and words before translation.
pub fn jump_hide(hiding: bool) -> Vec<(&'static str, &'static str)> {
    crate::native_menu::hide_from_shares(hiding, false)
        .into_iter()
        .filter_map(|line| match line {
            crate::native_menu::HideLine::Item { id, label } => {
                let action = crate::native_menu::picked_action(id)?;
                JUMP_ACTIONS.iter().find(|(_, a)| *a == action).map(|(arg, _)| (*arg, label))
            }
            crate::native_menu::HideLine::Separator => None,
        })
        .collect()
}

/// The Jump List's assistant task: it can't follow the moment, so one fixed item, "Call Assistant", that opens the
/// running session's card or the window's assistant page (`native_menu::CoreStep::Assistant`).
pub const ASSISTANT_TASK: &str = "Call Assistant";

/// A task's words as the Jump List shows them (pure), before translation: without `ca_names` the assistant's is "Start
/// Live Assist", as before.
pub fn jump_title(title: &str, names: bool) -> &str {
    if title == ASSISTANT_TASK && !names { "Start Live Assist" } else { title }
}

/// The Hide from screen shares entries a write adds (pure): each as its full argument and its words, without the ones
/// the person removed from the list in this write (`removed`, their arguments).
pub fn hide_group(hide: &[(&'static str, &'static str)], removed: &[String]) -> Vec<(String, &'static str)> {
    hide.iter().map(|(arg, title)| (format!("--action={arg}"), *title)).filter(|(arg, _)| !removed.contains(arg)).collect()
}

/// The command a start's arguments ask for (pure): `--action=new-recording` and so on, only as the start's one argument
/// (the Jump List's task starts `EchoLedger.exe --action=…` and nothing else); none otherwise.
pub fn jump_action(args: &[String]) -> Option<&'static str> {
    let [_, only] = args else { return None };
    let wanted = only.strip_prefix("--action=")?;
    JUMP_ACTIONS.iter().find(|(arg, _)| *arg == wanted).map(|(_, action)| *action)
}

/// Runs a Jump List task as the menu bar's command (its routing: the core's commands with the window closed, the
/// window's own opened quietly). True when the arguments held one.
pub fn run_jump_task(app: &AppHandle, args: &[String]) -> bool {
    // A recent recording's entry: the main window opens on it (once it is built: lifecycle keeps the event till then).
    if let Some(id) = jump_recording(args) {
        crate::tray::show_main(app);
        let payload = crate::commands::NavigatePayload { view: "library".into(), pending_id: None, rename: false, recording_id: Some(id), link: None, section: None };
        crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
        return true;
    }
    let Some(action) = jump_action(args) else { return false };
    let Some(id) = crate::native_menu::item_id(&crate::native_menu::Pick::of(action)) else { return false };
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        if let Err(e) = crate::start_log::by(crate::start_log::StartedBy::JumpList, crate::native_menu::picked(&app, &id)).await {
            crate::refusal::say(&app, &e.to_string(), crate::refusal::Asked::Other);
        }
    });
    true
}

/// The audio types Open with offers EchoLedger for (the plan's list, the Mac's too: tauri.macos.conf.json).
pub const AUDIO_TYPES: [&str; 9] = ["m4a", "mp3", "wav", "aac", "ogg", "opus", "amr", "flac", "webm"];

/// Files a start was handed (Explorer's Open with, or its Transcribe with EchoLedger): existing files of a type the
/// Import button takes, audio or video (pure but for the check that they exist).
pub fn opened_files(args: &[String]) -> Vec<PathBuf> {
    args.iter()
        .skip(1)
        .filter(|a| !a.starts_with('-'))
        .map(PathBuf::from)
        .filter(|p| crate::files::is_importable(p))
        .filter(|p| p.is_file())
        .collect()
}

/// The verb Explorer's classic right-click menu shows for a file EchoLedger takes (its key's name, and its words).
pub const TRANSCRIBE_VERB: &str = "EchoLedger.Transcribe";
pub const TRANSCRIBE_WORDS: &str = "Transcribe with EchoLedger";

/// The types "Transcribe with EchoLedger" is added for (pure): those the Import button takes that already open with
/// something on this computer (`has_handler`). A type with none would take EchoLedger's verb as its default, so a
/// double-click would import the file: never.
pub fn context_menu_types(has_handler: impl Fn(&str) -> bool) -> Vec<&'static str> {
    crate::files::IMPORT_EXTENSIONS.into_iter().filter(|ext| has_handler(ext)).collect()
}

/// The registry key of the verb for one type.
pub fn context_menu_key(ext: &str) -> String {
    format!(r"Software\Classes\SystemFileAssociations\.{ext}\shell\{TRANSCRIBE_VERB}")
}

/// The registry values that add "Transcribe with EchoLedger" to Explorer's classic right-click menu for `types`, for
/// this user only (pure): the verb under the type's SystemFileAssociations (never its default handler), its words
/// (`words`, in the window's language), EchoLedger's icon, and its command, which hands the file over as Open with
/// does (imported, then transcribed).
pub fn context_menu_values(exe: &str, words: &str, types: &[&str]) -> Vec<(String, String, String)> {
    let mut values = Vec::new();
    for ext in types {
        let verb = context_menu_key(ext);
        values.push((verb.clone(), String::new(), words.to_string()));
        values.push((verb.clone(), "Icon".into(), format!("\"{exe}\",0")));
        values.push((format!(r"{verb}\command"), String::new(), format!("\"{exe}\" \"%1\"")));
    }
    values
}

/// The Jump List's group of recent recordings: its title, and how many it lists.
pub const RECENT_TITLE: &str = "Recent recordings";
pub const RECENT_MAX: usize = 5;

/// How many recent recordings the list shows when Windows has room for `slots` entries (pure): none when it has none.
pub fn recent_room(slots: u32) -> usize {
    RECENT_MAX.min(slots as usize)
}

/// The argument a recent recording's entry starts EchoLedger with.
pub fn open_recording_arg(id: &str) -> String {
    format!("--open-recording={id}")
}

/// A recording the start asks to open (pure): `--open-recording=<id>` as the start's one argument (the Jump List's
/// entry starts `EchoLedger.exe --open-recording=…` and nothing else), with a recording's id: a ULID (26 characters of
/// Crockford's base 32, either case, the first 0–7).
pub fn jump_recording(args: &[String]) -> Option<String> {
    let [_, only] = args else { return None };
    let id = only.strip_prefix("--open-recording=")?;
    is_ulid(id).then(|| id.to_string())
}

/// Whether `id` is a ULID, as the server's recordings have (pure).
pub fn is_ulid(id: &str) -> bool {
    const CROCKFORD: &str = "0123456789ABCDEFGHJKMNPQRSTVWXYZ";
    id.len() == 26 && id.starts_with(|c: char| ('0'..='7').contains(&c)) && id.chars().all(|c| CROCKFORD.contains(c.to_ascii_uppercase()))
}

/// The recent recordings the Jump List lists (pure): the newest first (the Library's order), none in Trash or deleted,
/// none the person removed from the list (Windows keeps those out), at most `max`; a recording with no title is
/// `untitled` ("Recording", as the Library names it). None while the app lock is on.
pub fn recent_entries(items: &[crate::net::models::LibraryItem], removed: &[String], max: usize, untitled: &str, app_lock: bool) -> Vec<(String, String)> {
    if app_lock {
        return Vec::new();
    }
    items
        .iter()
        .filter(|i| !i.deleted && i.rest.get("deleted_at").is_none_or(|v| v.is_null()) && i.rest.get("in_bin").and_then(|v| v.as_bool()) != Some(true))
        .filter(|i| jump_recording(&["EchoLedger.exe".into(), open_recording_arg(&i.id)]).is_some())
        .filter(|i| !removed.contains(&i.id))
        .take(max)
        .map(|i| {
            let title = i.rest.get("title").and_then(|v| v.as_str()).map(str::trim).filter(|t| !t.is_empty()).unwrap_or(untitled);
            (i.id.clone(), title.chars().take(200).collect())
        })
        .collect()
}

/// The registry values that add EchoLedger to Open with for the audio types, for this user only (pure): a ProgID that
/// opens a file with EchoLedger, and that ProgID under each type's OpenWithProgids. Never a type's default (its own
/// default value is not touched), so the person's player stays theirs.
pub fn open_with_values(exe: &str) -> Vec<(String, String, String)> {
    let prog_id = "EchoLedger.Audio";
    let mut values = vec![
        (format!(r"Software\Classes\{prog_id}"), String::new(), "Audio to transcribe with EchoLedger".into()),
        (format!(r"Software\Classes\{prog_id}\shell\open\command"), String::new(), format!("\"{exe}\" \"%1\"")),
    ];
    for ext in AUDIO_TYPES {
        values.push((format!(r"Software\Classes\.{ext}\OpenWithProgids"), prog_id.into(), String::new()));
    }
    values
}

/// What ✕ on the main window does (pure): kept in the notification area (said the first time), or quit.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum OnClose {
    Keep { first_time: bool },
    Quit,
}

pub fn on_close(quit: bool, told_before: bool) -> OnClose {
    if quit { OnClose::Quit } else { OnClose::Keep { first_time: !told_before } }
}

/// The notification the first ✕ gives (Windows).
pub const STILL_RUNNING: (&str, &str) = (
    "EchoLedger is still running",
    "It stays in the notification area so calls are still recorded. To quit, right-click its icon and choose Quit.",
);

/// The first ✕'s words when EchoLedger's icon is hidden ("Show EchoLedger in the notification area" off, nothing
/// recording): no icon to right-click, so how to open it and quit it without one.
pub const STILL_RUNNING_NO_ICON: (&str, &str) = (
    "EchoLedger is still running",
    "It keeps running in the background so calls are still recorded. To open it, start EchoLedger again. To quit, press Ctrl+K in EchoLedger and choose Quit EchoLedger.",
);

/// What the first ✕ says (pure): its icon named only when the icon shows.
pub fn still_running(icon_shown: bool) -> (&'static str, &'static str) {
    if icon_shown { STILL_RUNNING } else { STILL_RUNNING_NO_ICON }
}

/// The one-time tip after install (Windows 11 hides new tray icons).
pub const TRAY_TIP: (&str, &str) = (
    "Keep EchoLedger's icon in view",
    "Windows hides new icons: drag EchoLedger's icon from ^ onto the taskbar to always see when it records.",
);

/// ✕ on the main window (Windows): the setting decides. Quit: the close is held and EchoLedger quits as the tray's
/// Quit does (asking first while recording). Keep: the window closes, EchoLedger stays, and the first time says so.
/// True when the close goes on.
pub fn main_close_requested(app: &AppHandle) -> bool {
    // An installer closes every window while the app ends: nothing goes on running, so nothing says so.
    if crate::app_life::ending() {
        return true;
    }
    let state = app.state::<crate::AppState>();
    let settings = state.settings();
    match on_close(settings.close_quits, settings.close_tip_shown) {
        OnClose::Quit => {
            let app = app.clone();
            tauri::async_runtime::spawn(async move { crate::app_life::quit(&app).await });
            false
        }
        OnClose::Keep { first_time } => {
            if first_time {
                let (title, body) = still_running(crate::tray::icon_shown(settings.menu_bar_icon, state.capture.is_recording()));
                crate::notifications::send(app, crate::notifications::Category::Other, &crate::words::tr(title), &crate::words::tr(body));
                let _ = state.update_settings(|s| s.close_tip_shown = true);
            }
            true
        }
    }
}

/// Once after install (Windows): the tray tip, kept for later while the icon is hidden (it names the icon).
pub fn tray_tip_once(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let settings = state.settings();
    if settings.tray_tip_shown || !settings.menu_bar_icon {
        return;
    }
    let (title, body) = TRAY_TIP;
    crate::notifications::send(app, crate::notifications::Category::Other, &crate::words::tr(title), &crate::words::tr(body));
    let _ = state.update_settings(|s| s.tray_tip_shown = true);
}

/// The taskbar's progress for an import of several files (n of m), or none when done (Windows; never on a Mac, whose
/// Dock shows no progress of EchoLedger's).
pub fn import_progress(app: &AppHandle, done: usize, total: usize) {
    #[cfg(windows)]
    {
        use tauri::window::{ProgressBarState, ProgressBarStatus};
        let Some(window) = app.get_webview_window(crate::lifecycle::MAIN) else { return };
        let state = match progress_percent(done, total) {
            Some(percent) => ProgressBarState { status: Some(ProgressBarStatus::Normal), progress: Some(percent) },
            None => ProgressBarState { status: Some(ProgressBarStatus::None), progress: None },
        };
        let _ = window.set_progress_bar(state);
    }
    #[cfg(not(windows))]
    let _ = (app, done, total);
}

/// An import's progress in percent (pure): none for one file, or once all are done.
pub fn progress_percent(done: usize, total: usize) -> Option<u64> {
    (total > 1 && done < total).then(|| (done * 100 / total) as u64)
}

/// What the taskbar icon's one overlay shows (Windows, pure): the red dot while recording, else the count the Dock
/// shows on a Mac (Activity and the calls waiting here, with the same setting: PARITY 37), else nothing.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Overlay {
    Nothing,
    Recording,
    Count(String),
}

pub fn overlay_for(recording: bool, count: u32) -> Overlay {
    if recording {
        Overlay::Recording
    } else {
        crate::dock::badge_label(count).map_or(Overlay::Nothing, Overlay::Count)
    }
}

/// The taskbar icon's overlay (Windows): the small red dot while recording, else the count, else none. Drawn when the
/// recording starts or ends, when the count changes and when the main window is built; never animated.
pub fn overlay(app: &AppHandle, recording: bool) {
    #[cfg(windows)]
    {
        let Some(window) = app.get_webview_window(crate::lifecycle::MAIN) else { return };
        let picture = match overlay_for(recording, crate::dock::shown()) {
            Overlay::Nothing => None,
            Overlay::Recording => Some(red_dot()),
            Overlay::Count(label) => {
                let size = count_size(window.scale_factor().unwrap_or(1.0));
                Some(tauri::image::Image::new_owned(count_rgba(&label, size), size, size))
            }
        };
        let _ = window.set_overlay_icon(picture);
    }
    #[cfg(not(windows))]
    let _ = (app, recording);
}

/// The count's picture size (pure): 16 px, 32 px from 150 % on, so its digits stay sharp where Windows draws it larger.
pub fn count_size(scale: f64) -> u32 {
    if scale >= 1.5 { 32 } else { 16 }
}

/// The count's colour: the app's accent (`--el-role-accent-default`), with white digits.
pub const COUNT_COLOUR: [u8; 3] = [0x0F, 0x6E, 0x6A];

/// Digits of five by seven for one or two of them, and of three by five for "99+" (rows top first, bits left first).
const BIG: [[u8; 7]; 10] = [
    [0b01110, 0b10001, 0b10011, 0b10101, 0b11001, 0b10001, 0b01110],
    [0b00100, 0b01100, 0b00100, 0b00100, 0b00100, 0b00100, 0b01110],
    [0b01110, 0b10001, 0b00001, 0b00010, 0b00100, 0b01000, 0b11111],
    [0b11111, 0b00010, 0b00100, 0b00010, 0b00001, 0b10001, 0b01110],
    [0b00010, 0b00110, 0b01010, 0b10010, 0b11111, 0b00010, 0b00010],
    [0b11111, 0b10000, 0b11110, 0b00001, 0b00001, 0b10001, 0b01110],
    [0b00110, 0b01000, 0b10000, 0b11110, 0b10001, 0b10001, 0b01110],
    [0b11111, 0b00001, 0b00010, 0b00100, 0b01000, 0b01000, 0b01000],
    [0b01110, 0b10001, 0b10001, 0b01110, 0b10001, 0b10001, 0b01110],
    [0b01110, 0b10001, 0b10001, 0b01111, 0b00001, 0b00010, 0b01100],
];
const SMALL: [[u8; 5]; 11] = [
    [0b111, 0b101, 0b101, 0b101, 0b111],
    [0b010, 0b110, 0b010, 0b010, 0b111],
    [0b111, 0b001, 0b111, 0b100, 0b111],
    [0b111, 0b001, 0b111, 0b001, 0b111],
    [0b101, 0b101, 0b111, 0b001, 0b001],
    [0b111, 0b100, 0b111, 0b001, 0b111],
    [0b111, 0b100, 0b111, 0b101, 0b111],
    [0b111, 0b001, 0b001, 0b001, 0b001],
    [0b111, 0b101, 0b111, 0b101, 0b111],
    [0b111, 0b101, 0b111, 0b001, 0b111],
    [0b000, 0b010, 0b111, 0b010, 0b000],
];

/// The count's picture (pure): a round badge in [`COUNT_COLOUR`] filling `size` (16 or 32) inside a white ring (1 px
/// at 16, 2 at 32, so the accent stands off the app's icon and a dark taskbar), its edges smooth (a pixel's alpha is how
/// much of it the circle covers), its label ("1" to "99", "99+") in white in the middle, on clear.
pub fn count_rgba(label: &str, size: u32) -> Vec<u8> {
    let n = size as usize;
    let scale = (n / 16).max(1);
    let mut rgba = vec![0u8; n * n * 4];
    let outer = n as f32 / 2.0;
    let inner = outer - scale as f32;
    for y in 0..n {
        for x in 0..n {
            let (covered, accent) = badge_cover(x, y, n, outer, inner);
            if covered > 0.0 {
                // The accent's share of what the badge covers here; the rest is the ring's white.
                let share = accent / covered;
                let mix = |c: u8| (c as f32 * share + 255.0 * (1.0 - share)).round() as u8;
                let [r, g, b] = COUNT_COLOUR;
                rgba[(y * n + x) * 4..(y * n + x) * 4 + 4].copy_from_slice(&[mix(r), mix(g), mix(b), (covered * 255.0).round() as u8]);
            }
        }
    }
    let chars: Vec<char> = label.chars().collect();
    let small = chars.len() > 2;
    let (width, height) = if small { (3, 5) } else { (5, 7) };
    let total = chars.len() * width + chars.len().saturating_sub(1);
    let left = (16usize.saturating_sub(total) / 2) * scale;
    let top = ((16 - height) / 2) * scale;
    for (i, c) in chars.iter().enumerate() {
        let rows: Vec<u8> = match (small, c.to_digit(10)) {
            (false, Some(d)) => BIG[d as usize].to_vec(),
            (true, Some(d)) => SMALL[d as usize].to_vec(),
            (true, None) if *c == '+' => SMALL[10].to_vec(),
            _ => continue,
        };
        let x0 = left + i * (width + 1) * scale;
        for (row, bits) in rows.iter().enumerate() {
            for col in 0..width {
                if bits >> (width - 1 - col) & 1 == 1 {
                    for (sy, sx) in (0..scale).flat_map(|sy| (0..scale).map(move |sx| (sy, sx))) {
                        let (x, y) = (x0 + col * scale + sx, top + row * scale + sy);
                        if x < n && y < n {
                            rgba[(y * n + x) * 4..(y * n + x) * 4 + 4].copy_from_slice(&[255, 255, 255, 255]);
                        }
                    }
                }
            }
        }
    }
    rgba
}

/// How much of pixel (`x`, `y`) of an `n` × `n` picture the badge covers, and how much of it the accent inside the ring
/// does (pure), from 4 × 4 points in the pixel: circles of `outer` and `inner` around the picture's middle.
fn badge_cover(x: usize, y: usize, n: usize, outer: f32, inner: f32) -> (f32, f32) {
    const SAMPLES: usize = 4;
    let middle = n as f32 / 2.0;
    let (mut covered, mut accent) = (0u32, 0u32);
    for sy in 0..SAMPLES {
        for sx in 0..SAMPLES {
            let dx = x as f32 + (sx as f32 + 0.5) / SAMPLES as f32 - middle;
            let dy = y as f32 + (sy as f32 + 0.5) / SAMPLES as f32 - middle;
            let d = (dx * dx + dy * dy).sqrt();
            covered += u32::from(d <= outer);
            accent += u32::from(d <= inner);
        }
    }
    let all = (SAMPLES * SAMPLES) as f32;
    (covered as f32 / all, accent as f32 / all)
}

/// The overlay's picture (pure): a 16 × 16 red dot, the recording red the tray uses, on clear.
pub fn red_dot_rgba() -> Vec<u8> {
    let [r, g, b, _] = crate::tray::dot_colour(crate::tray::TrayState::Recording).unwrap_or([229, 72, 77, 255]);
    let mut rgba = vec![0u8; 16 * 16 * 4];
    for y in 0..16 {
        for x in 0..16 {
            let (dx, dy) = (x as f32 - 7.5, y as f32 - 7.5);
            let inside = (dx * dx + dy * dy).sqrt() <= 6.5;
            if inside {
                let at = (y * 16 + x) * 4;
                rgba[at..at + 4].copy_from_slice(&[r, g, b, 255]);
            }
        }
    }
    rgba
}

#[cfg(windows)]
fn red_dot() -> tauri::image::Image<'static> {
    tauri::image::Image::new_owned(red_dot_rgba(), 16, 16)
}

/// Whether this is the installed EchoLedger (pure but for the check that the file exists): a release build in the folder
/// the installer made, next to its uninstall.exe. A dev build, or a build run from anywhere else, never writes to the
/// person's registry or Jump List (whose tasks would start that build).
pub fn installed_release(debug_build: bool, exe: &std::path::Path) -> bool {
    !debug_build && exe.parent().is_some_and(|dir| dir.join("uninstall.exe").is_file())
}

/// Windows: the Jump List's Tasks and recent recordings (for the app's id, the one its Start menu and pinned shortcuts
/// carry), Open with and Transcribe with EchoLedger, set at each start of the installed app (all idempotent), on a
/// thread of their own (COM). The uninstaller removes what Open with and the right-click menu wrote
/// (windows/hooks.nsh).
pub fn register(app: &AppHandle) {
    #[cfg(windows)]
    {
        if !std::env::current_exe().is_ok_and(|exe| installed_release(cfg!(debug_assertions), &exe)) {
            return;
        }
        let request = jump_request();
        let app = app.clone();
        std::thread::spawn(move || {
            write_jump_list(&app, request, &recent_candidates(&app));
            // Open with and the right-click menu are EchoLedger's: EchoLedger Test would take them over, and leave dead
            // ones when it is removed (package.rs).
            if crate::package::TEST_APP {
                return;
            }
            if let Err(e) = win::add_open_with() {
                eprintln!("[echoledger] Open with was not registered: {e}");
            }
            if let Err(e) = win::add_context_menu() {
                eprintln!("[echoledger] Transcribe with EchoLedger was not registered: {e}");
            }
        });
    }
    #[cfg(not(windows))]
    let _ = app;
}

/// Windows: the Jump List's words and the right-click menu's again in the window's language now (D-252), when it
/// changes; the installed app only, as at start.
pub fn jump_list_again(app: &AppHandle) {
    #[cfg(windows)]
    {
        if !std::env::current_exe().is_ok_and(|exe| installed_release(cfg!(debug_assertions), &exe)) {
            return;
        }
        let request = jump_request();
        let app = app.clone();
        std::thread::spawn(move || {
            write_jump_list(&app, request, &recent_candidates(&app));
            if !crate::package::TEST_APP {
                let _ = win::add_context_menu();
            }
        });
    }
    #[cfg(not(windows))]
    let _ = app;
}

/// The moment the Jump List was last asked to follow (none before the status first told it).
#[cfg(windows)]
static MOMENT_ASKED: std::sync::Mutex<Option<JumpMoment>> = std::sync::Mutex::new(None);

/// The status changed (`commands::status`): the Jump List written again, on a thread of its own, when its moment did
/// (a recording or voice note started or stopped, hiding from shares began or ended); the installed app only. The write
/// reads the moment as it writes (`moment_now`), so the last one shows the moment now.
pub fn tasks_follow(app: &AppHandle, moment: JumpMoment) {
    #[cfg(windows)]
    {
        if MOMENT_ASKED.lock().unwrap_or_else(|p| p.into_inner()).replace(moment) == Some(moment) {
            return;
        }
        if !std::env::current_exe().is_ok_and(|exe| installed_release(cfg!(debug_assertions), &exe)) {
            return;
        }
        let request = jump_request();
        let app = app.clone();
        std::thread::spawn(move || write_jump_list(&app, request, &recent_candidates(&app)));
    }
    #[cfg(not(windows))]
    let _ = (app, moment);
}

/// The moment now, as the Dock's menu reads it as it opens.
#[cfg(windows)]
fn moment_now(app: &AppHandle) -> JumpMoment {
    let state = app.state::<crate::AppState>();
    let recording = state.capture.info();
    let settings = state.settings();
    JumpMoment {
        recording: recording.is_some(),
        mic_note: recording.as_ref().is_some_and(|r| crate::call_guard::is_mic_note(r.mode, &r.source_app)),
        can_record: state.viewer_refusal().is_none(),
        hiding: crate::privacy::share::main_hidden(settings.main_share_hide.as_ref(), crate::privacy::now_ms()),
    }
}

/// The recent recordings the Jump List lists last (their ids and titles, before the ones the person removed are left
/// out), so a Library sync that changes none of them writes nothing.
#[cfg(windows)]
static RECENT_WRITTEN: std::sync::Mutex<Option<Vec<(String, String)>>> = std::sync::Mutex::new(None);

/// Each Jump List write asked for has a number, given when it is asked for: a write finds a newer one asked for since and
/// leaves the list to it, so an older Library's titles never come back after a sign-out or the app lock.
static JUMP_REQUESTS: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(0);

/// A new Jump List write is asked for: its number.
pub fn jump_request() -> u64 {
    JUMP_REQUESTS.fetch_add(1, std::sync::atomic::Ordering::SeqCst) + 1
}

/// Whether the write asked for as `request` still goes (pure): none newer was asked for since.
pub fn still_latest(request: u64, latest: u64) -> bool {
    request == latest
}

/// The recent recordings a write lists (pure): none while signed out or with the app lock on, whatever the Library it
/// was handed held.
pub fn recent_listed(items: &[crate::net::models::LibraryItem], signed_in: bool) -> &[crate::net::models::LibraryItem] {
    if signed_in { items } else { &[] }
}

/// The Library changed (a sync; `items` as it is now, newest first): the Jump List again when its recent recordings did
/// (Windows; the installed app only). Called with the Library's lock held: nothing here waits.
pub fn recent_maybe_changed(app: &AppHandle, items: &[crate::net::models::LibraryItem]) {
    #[cfg(windows)]
    {
        if !std::env::current_exe().is_ok_and(|exe| installed_release(cfg!(debug_assertions), &exe)) {
            return;
        }
        let app_lock = app.state::<crate::AppState>().settings().app_lock;
        let now = recent_entries(items, &[], RECENT_MAX, "", app_lock);
        if RECENT_WRITTEN.lock().unwrap_or_else(|p| p.into_inner()).as_ref() == Some(&now) {
            return;
        }
        let request = jump_request();
        let candidates: Vec<_> = items.iter().take(RECENT_CANDIDATES).cloned().collect();
        let app = app.clone();
        std::thread::spawn(move || write_jump_list(&app, request, &candidates));
    }
    #[cfg(not(windows))]
    let _ = (app, items);
}

/// The recent recordings must change now, whatever was written last: the app lock turned on or off, a sign-out
/// (Windows; the installed app only). A write asked for before is left to this one.
pub fn recent_now(app: &AppHandle) {
    #[cfg(windows)]
    {
        if !std::env::current_exe().is_ok_and(|exe| installed_release(cfg!(debug_assertions), &exe)) {
            return;
        }
        *RECENT_WRITTEN.lock().unwrap_or_else(|p| p.into_inner()) = None;
        let request = jump_request();
        let app = app.clone();
        std::thread::spawn(move || write_jump_list(&app, request, &recent_candidates(&app)));
    }
    #[cfg(not(windows))]
    let _ = app;
}

/// How many of the newest recordings the recent group may pick from (more than it shows, for the ones removed).
#[cfg_attr(not(windows), allow(dead_code))]
const RECENT_CANDIDATES: usize = RECENT_MAX * 4;

/// The newest recordings the recent group may pick from: on a thread of its own (never a runtime's: it waits for the
/// Library's lock).
#[cfg_attr(not(windows), allow(dead_code))]
fn recent_candidates(app: &AppHandle) -> Vec<crate::net::models::LibraryItem> {
    let state = app.state::<crate::AppState>();
    tauri::async_runtime::block_on(async { state.library.lock().await.items.iter().take(RECENT_CANDIDATES).cloned().collect() })
}

/// One Jump List write at a time (the start's, a language change's, a Library change's, the app lock's, a sign-out's);
/// one asked for before a newer one is left out. Whether the person is signed in and the app lock are read as it writes
/// (`win::set_jump_list` puts each title through words::tr): whichever writes last writes the moment now.
#[cfg(windows)]
static JUMP_LIST: std::sync::Mutex<()> = std::sync::Mutex::new(());

#[cfg(windows)]
fn write_jump_list(app: &AppHandle, request: u64, candidates: &[crate::net::models::LibraryItem]) {
    let _one = JUMP_LIST.lock().unwrap_or_else(|p| p.into_inner());
    if !still_latest(request, JUMP_REQUESTS.load(std::sync::atomic::Ordering::SeqCst)) {
        return;
    }
    let state = app.state::<crate::AppState>();
    let app_lock = state.settings().app_lock;
    let signed_in = state.token.lock().unwrap_or_else(|p| p.into_inner()).is_some();
    let candidates = recent_listed(candidates, signed_in);
    let app_id = app.config().identifier.clone();
    let names = crate::assist::stop::names(app);
    let moment = moment_now(app);
    match win::set_jump_list(&app_id, candidates, app_lock, names, moment) {
        Ok(()) => *RECENT_WRITTEN.lock().unwrap_or_else(|p| p.into_inner()) = Some(recent_entries(candidates, &[], RECENT_MAX, "", app_lock)),
        Err(e) => eprintln!("[echoledger] the taskbar's Jump List was not set: {e}"),
    }
}

#[cfg(windows)]
mod win {
    use windows::Win32::Foundation::PROPERTYKEY;
    use windows::Win32::System::Com::StructuredStorage::PROPVARIANT;
    use windows::Win32::System::Com::{CLSCTX_INPROC_SERVER, COINIT_APARTMENTTHREADED, CoCreateInstance, CoInitializeEx, CoUninitialize};
    use windows::Win32::System::Registry::{HKEY_CLASSES_ROOT, HKEY_CURRENT_USER, REG_SZ, RRF_RT_REG_SZ, RegDeleteTreeW, RegGetValueW, RegSetKeyValueW};
    use windows::Win32::UI::Shell::Common::{IObjectArray, IObjectCollection};
    use windows::Win32::UI::Shell::PropertiesSystem::IPropertyStore;
    use windows::Win32::UI::Shell::{DestinationList, EnumerableObjectCollection, ICustomDestinationList, IShellLinkW, SHCNE_ASSOCCHANGED, SHCNF_IDLIST, SHChangeNotify, ShellLink};
    use windows::core::{GUID, HSTRING, Interface, PCWSTR, w};

    use super::{
        JumpMoment, RECENT_TITLE, TRANSCRIBE_WORDS, context_menu_key, context_menu_types, context_menu_values, hide_group, jump_hide, jump_recording, jump_tasks, open_recording_arg,
        open_with_values, recent_entries, recent_room,
    };

    /// PKEY_Title, the words a Jump List task shows.
    const PKEY_TITLE: PROPERTYKEY = PROPERTYKEY { fmtid: GUID::from_u128(0xf29f85e0_4ff9_1068_ab91_08002b27b3d9), pid: 2 };
    /// PKEY_AppUserModel_PreventPinning: the entry offers no "Pin to this list".
    const PKEY_PREVENT_PINNING: PROPERTYKEY = PROPERTYKEY { fmtid: GUID::from_u128(0x9f4c2855_9f79_4b39_a8d0_e1d42de1d5f3), pid: 9 };

    fn exe() -> windows::core::Result<String> {
        std::env::current_exe().map(|p| p.to_string_lossy().into_owned()).map_err(|_| windows::core::Error::from_thread())
    }

    /// A Jump List entry: EchoLedger.exe with one argument, its icon, and its words. `unpinnable`: "Pin to this list"
    /// is not offered (a recent recording: a pinned one would keep its title on the taskbar through a sign-out or the
    /// app lock).
    fn entry(exe: &str, arg: &str, title: &str, unpinnable: bool) -> windows::core::Result<IShellLinkW> {
        // SAFETY: on the caller's COM thread; the link is owned by its wrapper.
        unsafe {
            let link: IShellLinkW = CoCreateInstance(&ShellLink, None, CLSCTX_INPROC_SERVER)?;
            link.SetPath(&HSTRING::from(exe))?;
            link.SetArguments(&HSTRING::from(arg))?;
            link.SetIconLocation(&HSTRING::from(exe), 0)?;
            link.SetDescription(&HSTRING::from(title))?;
            let store: IPropertyStore = link.cast()?;
            store.SetValue(&PKEY_TITLE, &PROPVARIANT::from(title))?;
            if unpinnable {
                store.SetValue(&PKEY_PREVENT_PINNING, &PROPVARIANT::from(true))?;
            }
            store.Commit()?;
            Ok(link)
        }
    }

    /// The arguments of the entries the person removed from the list (Windows hands them over at each write; an entry
    /// added again in the same write would refuse its whole group).
    fn removed_args(removed: &IObjectArray) -> Vec<String> {
        // SAFETY: on the caller's COM thread; each entry is read and released through its owned wrapper.
        unsafe {
            let count = removed.GetCount().unwrap_or(0);
            (0..count)
                .filter_map(|at| removed.GetAt::<IShellLinkW>(at).ok())
                .filter_map(|link| {
                    let mut args = [0u16; 512];
                    link.GetArguments(&mut args).ok()?;
                    let len = args.iter().position(|&c| c == 0).unwrap_or(args.len());
                    Some(String::from_utf16_lossy(&args[..len]))
                })
                .collect()
        }
    }

    /// The recordings the person removed from the list (they stay out).
    fn removed_recordings(removed: &IObjectArray) -> Vec<String> {
        removed_args(removed).into_iter().filter_map(|arg| jump_recording(&["EchoLedger.exe".into(), arg])).collect()
    }

    pub fn set_jump_list(app_id: &str, candidates: &[crate::net::models::LibraryItem], app_lock: bool, names: bool, moment: JumpMoment) -> windows::core::Result<()> {
        // SAFETY: COM on this thread of our own, initialised here and, only when that succeeded, uninitialised at its
        // end; every interface is created and released through the windows crate's owned wrappers.
        unsafe {
            CoInitializeEx(None, COINIT_APARTMENTTHREADED).ok()?;
            let result = (|| {
                let exe = exe()?;
                let list: ICustomDestinationList = CoCreateInstance(&DestinationList, None, CLSCTX_INPROC_SERVER)?;
                // The app's id (the bundle identifier): the list goes to the pinned and Start menu EchoLedger.
                list.SetAppID(&HSTRING::from(app_id))?;
                let mut slots = 0u32;
                let removed: IObjectArray = list.BeginList(&mut slots)?;
                // The moment's Hide from screen shares entries, without the ones the person removed: right above the
                // Tasks, and first to the room Windows has.
                let hide = hide_group(&jump_hide(moment.hiding), &removed_args(&removed));
                let slots = slots.saturating_sub(hide.len() as u32);
                // The recent recordings first (a group above the Tasks), without the ones the person removed; none while
                // the app lock is on. A group that can't be added leaves the Tasks as they are.
                let recent = recent_entries(candidates, &removed_recordings(&removed), recent_room(slots), &crate::words::tr("Recording"), app_lock);
                if !recent.is_empty() {
                    let group: IObjectCollection = CoCreateInstance(&EnumerableObjectCollection, None, CLSCTX_INPROC_SERVER)?;
                    for (id, title) in &recent {
                        group.AddObject(&entry(&exe, &open_recording_arg(id), title, true)?)?;
                    }
                    let group: IObjectArray = group.cast()?;
                    if let Err(e) = list.AppendCategory(&HSTRING::from(crate::words::tr(RECENT_TITLE).as_str()), &group) {
                        eprintln!("[echoledger] the Jump List's recent recordings were not added: {e}");
                    }
                }
                if !hide.is_empty() {
                    let group: IObjectCollection = CoCreateInstance(&EnumerableObjectCollection, None, CLSCTX_INPROC_SERVER)?;
                    for (arg, title) in &hide {
                        group.AddObject(&entry(&exe, arg, &crate::words::tr(title), true)?)?;
                    }
                    let group: IObjectArray = group.cast()?;
                    let title = crate::words::tr(crate::native_menu::HIDE_FROM_SHARES_TITLE.0);
                    if let Err(e) = list.AppendCategory(&HSTRING::from(title.as_str()), &group) {
                        eprintln!("[echoledger] the Jump List's Hide from screen shares was not added: {e}");
                    }
                }
                let tasks: IObjectCollection = CoCreateInstance(&EnumerableObjectCollection, None, CLSCTX_INPROC_SERVER)?;
                for (arg, title) in jump_tasks(moment) {
                    // In the window's language (D-252, `words`), as last kept.
                    let title = crate::words::tr(super::jump_title(title, names));
                    tasks.AddObject(&entry(&exe, &format!("--action={arg}"), &title, false)?)?;
                }
                let array: IObjectArray = tasks.cast()?;
                list.AddUserTasks(&array)?;
                list.CommitList()
            })();
            CoUninitialize();
            result
        }
    }

    /// "Transcribe with EchoLedger" in Explorer's classic right-click menu (its words in the window's language now), for
    /// the types that open with something here; a verb left from before for a type that no longer does is removed.
    pub fn add_context_menu() -> windows::core::Result<()> {
        let exe = exe()?;
        let types = context_menu_types(has_handler);
        for ext in crate::files::IMPORT_EXTENSIONS.into_iter().filter(|ext| !types.contains(ext)) {
            // SAFETY: deletes only EchoLedger's own verb key under this user's hive; a key not there is no error worth
            // reporting.
            let _ = unsafe { RegDeleteTreeW(HKEY_CURRENT_USER, &HSTRING::from(context_menu_key(ext).as_str())) };
        }
        write_values(context_menu_values(&exe, &crate::words::tr(TRANSCRIBE_WORDS), &types))
    }

    /// Whether a type opens with something on this computer: a ProgID as its default (HKCR, the machine's and this
    /// user's), or the person's own choice of app.
    fn has_handler(ext: &str) -> bool {
        let default_of = |key: &str| {
            let mut size = 0u32;
            // SAFETY: asks only for the value's size (no buffer); a missing key or value is an error, read as none.
            let found = unsafe { RegGetValueW(HKEY_CLASSES_ROOT, &HSTRING::from(key), PCWSTR::null(), RRF_RT_REG_SZ, None, None, Some(&mut size)) };
            found.is_ok() && size > 2
        };
        let user_choice = format!(r"Software\Microsoft\Windows\CurrentVersion\Explorer\FileExts\.{ext}\UserChoice");
        let mut size = 0u32;
        // SAFETY: as above, under this user's hive.
        let chosen = unsafe { RegGetValueW(HKEY_CURRENT_USER, &HSTRING::from(user_choice.as_str()), w!("ProgId"), RRF_RT_REG_SZ, None, None, Some(&mut size)) };
        default_of(&format!(".{ext}")) || (chosen.is_ok() && size > 2)
    }

    pub fn add_open_with() -> windows::core::Result<()> {
        let exe = exe()?;
        write_values(open_with_values(&exe))
    }

    fn write_values(values: Vec<(String, String, String)>) -> windows::core::Result<()> {
        for (path, name, value) in values {
            let wide: Vec<u16> = value.encode_utf16().chain(std::iter::once(0)).collect();
            // SAFETY: one registry value under this user's hive (the key is made when missing); `wide` outlives the call
            // and its byte length includes the closing zero, as REG_SZ wants.
            unsafe {
                RegSetKeyValueW(HKEY_CURRENT_USER, &HSTRING::from(path.as_str()), &HSTRING::from(name.as_str()), REG_SZ.0, Some(wide.as_ptr().cast()), (wide.len() * 2) as u32).ok()?;
            }
        }
        // SAFETY: tells Explorer the associations changed, so Open with lists EchoLedger at once.
        unsafe { SHChangeNotify(SHCNE_ASSOCCHANGED, SHCNF_IDLIST, None, None) };
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn every_jump_list_write_takes_one_lock_and_reads_the_words_as_it_writes() {
        // D-252: the start's write and a language change's never interleave, and the last one writes the words now.
        let code = include_str!("taskbar.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        assert_eq!(code.matches("win::set_jump_list(").count(), 1, "only write_jump_list calls it");
        let write = &code[code.find("fn write_jump_list(app: &AppHandle, request: u64, candidates: &[crate::net::models::LibraryItem]) {").unwrap()..];
        let write = &write[..write.find("\n}\n").unwrap()];
        let lock = write.find("JUMP_LIST.lock()").expect("the lock");
        assert!(lock < write.find("still_latest(request,").unwrap() && write.find("still_latest(request,").unwrap() < write.find("win::set_jump_list(&app_id, candidates, app_lock, names, moment)").unwrap());
        // The moment is read as it writes, so the last write shows the moment now.
        assert!(write.find("let moment = moment_now(app);").unwrap() < write.find("win::set_jump_list(").unwrap());
        for caller in ["pub fn register(app: &AppHandle) {", "pub fn jump_list_again(app: &AppHandle) {", "pub fn recent_maybe_changed(app: &AppHandle", "pub fn recent_now(app: &AppHandle) {", "pub fn tasks_follow(app: &AppHandle"] {
            let body = &code[code.find(caller).unwrap()..];
            let body = &body[..body.find("\n}\n").unwrap()];
            // The number is taken when the write is asked for, before its thread runs.
            let asked = body.find("let request = jump_request();").unwrap_or_else(|| panic!("{caller}"));
            assert!(asked < body.find("write_jump_list(&app, request,").unwrap_or_else(|| panic!("{caller}")), "{caller}");
        }
        let set = &code[code.find("pub fn set_jump_list(app_id: &str,").unwrap()..];
        let lines = set.find("for (arg, title) in jump_tasks(moment) {").unwrap();
        assert!(set[lines..].find("crate::words::tr(super::jump_title(title, names))").is_some_and(|at| at < 200), "each title read as it is written");
    }

    #[test]
    fn the_jump_list_follows_the_moment_as_the_dock_s_menu_does() {
        let m = |recording, mic_note, can_record, hiding| JumpMoment { recording, mic_note, can_record, hiding };
        let tasks = |moment| jump_tasks(moment).into_iter().map(|(arg, _)| arg).collect::<Vec<_>>();
        assert_eq!(tasks(m(true, false, true, false)), ["stop-recording", "import", "live-assist"], "a recording: Stop recording");
        assert_eq!(tasks(m(true, true, true, false)), ["stop-recording", "new-voice-note", "import", "live-assist"]);
        assert_eq!(jump_tasks(m(true, true, true, false))[1].1, "Stop voice note");
        assert_eq!(tasks(m(false, false, false, false)), ["import", "live-assist"], "a viewer records nothing");
        // The same lines as the Dock's for each moment (its words a Mac's, these Windows').
        let dock_ids = |moment: JumpMoment| {
            crate::dock::dock_lines(moment.recording, moment.mic_note, moment.can_record, moment.hiding, crate::assist::stop::Assistant::Off, true)
                .into_iter()
                .filter_map(|line| match line {
                    crate::dock::DockLine::Item { id, .. } => crate::native_menu::picked_action(id).map(str::to_string),
                    _ => None,
                })
                .filter(|action| action.starts_with("file.") || action == "live.stopRecording")
                .collect::<Vec<_>>()
        };
        for moment in [JumpMoment::IDLE, m(true, false, true, false), m(true, true, true, true), m(false, false, false, true)] {
            let ours: Vec<String> = jump_tasks(moment)
                .into_iter()
                .filter_map(|(arg, _)| jump_action(&["EchoLedger.exe".into(), format!("--action={arg}")]))
                .filter(|action| *action != "file.importAudio" && *action != "live.openAssistant")
                .map(str::to_string)
                .collect();
            assert_eq!(ours, dock_ids(moment), "{moment:?}");
        }
        // Hide from screen shares: the four times, and Stop hiding while hidden, each a command of the menus.
        let hide = |hiding| jump_hide(hiding).into_iter().map(|(_, title)| title).collect::<Vec<_>>();
        assert_eq!(hide(false), ["For 15 minutes", "For 1 hour", "Until I quit", "Until I turn it off"]);
        assert_eq!(hide(true), ["For 15 minutes", "For 1 hour", "Until I quit", "Until I turn it off", "Stop hiding"]);
        for (arg, _) in jump_hide(true) {
            assert!(jump_action(&["EchoLedger.exe".into(), format!("--action={arg}")]).is_some(), "{arg}");
        }
        // An entry the person removed in this write is left out (adding it again would refuse the whole group).
        let group = hide_group(&jump_hide(false), &["--action=hide-60".to_string(), "--open-recording=x".to_string()]);
        assert_eq!(group.iter().map(|(arg, _)| arg.as_str()).collect::<Vec<_>>(), ["--action=hide-15", "--action=hide-until-quit", "--action=hide-until-off"]);
        // Each word is one the window translates.
        let known = crate::words::known();
        for word in JUMP_WORDS.iter().chain(&[crate::native_menu::HIDE_FROM_SHARES_TITLE.0]) {
            assert!(known.iter().any(|k| k == word), "{word}");
        }
        for moment in [JumpMoment::IDLE, m(true, true, true, true)] {
            for (_, title) in jump_tasks(moment) {
                assert!(JUMP_WORDS.contains(&title), "{title}");
            }
        }
        // The status tells it each time; it writes only when the moment changed, and only the installed app.
        let status = include_str!("commands.rs");
        assert!(status.contains("crate::taskbar::tasks_follow(app, crate::taskbar::JumpMoment {"));
        let code = include_str!("taskbar.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        let follow = &code[code.find("pub fn tasks_follow(app: &AppHandle").unwrap()..];
        let follow = &follow[..follow.find("\n}\n").unwrap()];
        assert!(follow.find(".replace(moment) == Some(moment)").unwrap() < follow.find("installed_release(").unwrap());
        assert!(follow.contains("std::thread::spawn(move || write_jump_list(&app, request, &recent_candidates(&app)))"));
        let set = &code[code.find("pub fn set_jump_list(").unwrap()..];
        assert!(set.find("let hide = hide_group(&jump_hide(moment.hiding), &removed_args(&removed));").unwrap() < set.find("recent_room(slots)").unwrap());
        assert!(set.contains("group.AddObject(&entry(&exe, arg, &crate::words::tr(title), true)?)?;"), "unpinnable, as the recent ones");
    }

    #[test]
    fn the_jump_list_s_tasks_run_the_menu_bar_s_commands() {
        let args = |a: &str| vec!["EchoLedger.exe".to_string(), a.to_string()];
        assert_eq!(jump_action(&args("--action=new-recording")), Some("file.newRecording"));
        assert_eq!(jump_action(&args("--action=new-voice-note")), Some("file.newVoiceNote"));
        assert_eq!(jump_action(&args("--action=import")), Some("file.importAudio"));
        assert_eq!(jump_action(&args("--action=live-assist")), Some("live.openAssistant"));
        assert_eq!(jump_action(&args("--action=format-disk")), None);
        assert_eq!(jump_action(&args("--autostart")), None);
        // Only as the start's one argument: never with anything else beside it.
        let with = |more: &[&str]| ["EchoLedger.exe"].iter().chain(more).map(|a| a.to_string()).collect::<Vec<_>>();
        assert_eq!(jump_action(&with(&["--action=import", r"C:\Users\me\Call.m4a"])), None);
        assert_eq!(jump_action(&with(&["--autostart", "--action=new-recording"])), None);
        assert_eq!(jump_action(&with(&[])), None);
        assert_eq!(jump_action(&args("--action=stop-recording")), Some("live.stopRecording"));
        assert_eq!(jump_action(&args("--action=hide-15")), Some("live.hide15"));
        assert_eq!(jump_action(&args("--action=stop-hiding")), Some("live.stopHiding"));
        let titles = |m: JumpMoment| jump_tasks(m).into_iter().map(|(_, title)| title).collect::<Vec<_>>();
        assert_eq!(titles(JumpMoment::IDLE), ["Record now", "New voice note", "Import audio files…", "Call Assistant"]);
        // One fixed item: the running session's card, or the assistant's page; "Start Live Assist" without ca_names.
        assert_eq!(jump_title(ASSISTANT_TASK, true), "Call Assistant");
        assert_eq!(jump_title(ASSISTANT_TASK, false), "Start Live Assist");
        assert_eq!(jump_title("Record now", false), "Record now");
        // The page or the card only: never a start, even during a call.
        use crate::native_menu::{AssistantDoes, CoreStep, assistant_does, core_step};
        assert_eq!(core_step("live.openAssistant"), Some(CoreStep::AssistantPage));
        assert_eq!(assistant_does(CoreStep::AssistantPage, false, true), AssistantDoes::OpenPage(None));
        assert_eq!(assistant_does(CoreStep::AssistantPage, true, false), AssistantDoes::ShowCard);
        assert_eq!(crate::native_menu::route("live.openAssistant", crate::lifecycle::Phase::Absent), crate::native_menu::Route::Core);
        // Each is a command of the action list, with the menu bar's id; recording ones run in the core.
        for (_, action) in JUMP_ACTIONS {
            assert!(crate::native_menu::item_id(&crate::native_menu::Pick::of(action)).is_some(), "{action}");
        }
        assert_eq!(crate::native_menu::route("file.newRecording", crate::lifecycle::Phase::Absent), crate::native_menu::Route::Core);
        // A second start hands its arguments over; a first start reads its own.
        let actions = include_str!("actions.rs");
        let outside = &actions[actions.find("pub fn show_main_from_outside(").unwrap()..];
        assert!(outside[..outside.find("\n}\n").unwrap()].contains("crate::taskbar::run_jump_task(app, args)"));
        assert!(include_str!("lib.rs").contains("taskbar::run_jump_task(&handle, &args)"));
    }

    #[test]
    fn open_with_adds_echoledger_for_the_audio_types_and_never_takes_a_default() {
        let values = open_with_values(r"C:\Users\me\AppData\Local\EchoLedger\EchoLedger.exe");
        assert_eq!(values[1], (r"Software\Classes\EchoLedger.Audio\shell\open\command".to_string(), String::new(), "\"C:\\Users\\me\\AppData\\Local\\EchoLedger\\EchoLedger.exe\" \"%1\"".to_string()));
        let open_with: Vec<&str> = values.iter().filter(|(path, _, _)| path.ends_with("OpenWithProgids")).map(|(path, _, _)| path.as_str()).collect();
        assert_eq!(open_with.len(), AUDIO_TYPES.len());
        assert!(open_with.contains(&r"Software\Classes\.m4a\OpenWithProgids"));
        // A type's own default value (its handler) is never written: only the ProgID's name under OpenWithProgids.
        assert!(values.iter().all(|(path, name, _)| !path.starts_with(r"Software\Classes\.") || (path.ends_with("OpenWithProgids") && name == "EchoLedger.Audio")));
        // The same types as the Mac's association.
        let mac: serde_json::Value = serde_json::from_str(include_str!("../tauri.macos.conf.json")).unwrap();
        let ext: Vec<&str> = mac["bundle"]["fileAssociations"][0]["ext"].as_array().unwrap().iter().map(|e| e.as_str().unwrap()).collect();
        assert_eq!(ext, AUDIO_TYPES);
        // A start with a file imports it through the Import button's guard.
        assert!(include_str!("actions.rs").contains("crate::dock::opened(app, crate::taskbar::opened_files(args))"));
    }

    #[test]
    fn a_start_from_open_with_hands_over_its_existing_audio_files_only() {
        // This platform's own absolute paths (Explorer hands "C:\…\Call with Bilal.M4A" as one argument).
        let dir = std::env::temp_dir().join(format!("echoledger-open-with-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let audio = dir.join("Call with Bilal.M4A");
        let notes = dir.join("notes.txt");
        std::fs::write(&audio, b"audio").unwrap();
        std::fs::write(&notes, b"text").unwrap();
        let gone = dir.join("gone.mp3");
        let arg = |p: &std::path::Path| p.to_string_lossy().into_owned();
        let args = vec!["EchoLedger.exe".to_string(), "--autostart".into(), arg(&audio), arg(&notes), arg(&gone)];
        let opened = opened_files(&args);
        let _ = std::fs::remove_dir_all(&dir);
        assert_eq!(opened, [audio], "an audio type whatever its case; never a flag, another type or a file not there");
        assert!(opened_files(&["EchoLedger.exe".to_string(), "--action=import".into()]).is_empty());
    }

    #[test]
    fn only_the_installed_release_build_registers_and_the_uninstaller_removes_what_it_wrote() {
        let dir = std::env::temp_dir().join(format!("echoledger-installed-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let exe = dir.join("EchoLedger.exe");
        std::fs::write(&exe, b"exe").unwrap();
        let before = installed_release(false, &exe);
        std::fs::write(dir.join("uninstall.exe"), b"uninstaller").unwrap();
        let installed = installed_release(false, &exe);
        let dev = installed_release(true, &exe);
        let _ = std::fs::remove_dir_all(&dir);
        assert!(!before, "a release build run from anywhere else");
        assert!(installed, "the installer's folder");
        assert!(!dev, "never a dev build");
        let code = include_str!("taskbar.rs").split("#[cfg(test)]").next().unwrap();
        let register = &code[code.find("pub fn register(app: &AppHandle)").unwrap()..];
        let register = &register[..register.find("\n}\n").unwrap()];
        let gate = register.find("installed_release(cfg!(debug_assertions), &exe)").expect("gated");
        for write in ["write_jump_list(&app, request", "win::add_open_with()", "win::add_context_menu()"] {
            assert!(gate < register.find(write).unwrap(), "{write}");
        }
        let write = &code[code.find("fn write_jump_list(app: &AppHandle").unwrap()..];
        assert!(write[..write.find("\n}\n").unwrap()].contains("app.config().identifier"), "the Jump List for the app's id");
        assert!(code.contains("list.SetAppID(&HSTRING::from(app_id))?;"));
        assert!(code.contains("CoInitializeEx(None, COINIT_APARTMENTTHREADED).ok()?;"), "uninitialised only once initialised");
        // The uninstaller (an NSIS hook) removes every value Open with wrote, and tells Explorer.
        let conf: serde_json::Value = serde_json::from_str(include_str!("../tauri.windows.conf.json")).unwrap();
        assert_eq!(conf["bundle"]["windows"]["nsis"]["installerHooks"], "./windows/hooks.nsh");
        assert_eq!(conf["bundle"]["windows"]["nsis"]["installMode"], "currentUser", "HKCU is the same person's");
        let hooks = include_str!("../windows/hooks.nsh");
        let uninstall = &hooks[hooks.find("!macro NSIS_HOOK_POSTUNINSTALL").expect("a post-uninstall hook")..];
        let uninstall = &uninstall[..uninstall.find("!macroend").unwrap()];
        for (path, name, _) in open_with_values(r"C:\EchoLedger.exe") {
            if name.is_empty() {
                if !path.contains(r"\shell\") {
                    assert!(uninstall.contains(&format!("DeleteRegKey HKCU \"{path}\"")), "{path}");
                }
            } else {
                assert!(uninstall.contains(&format!("DeleteRegValue HKCU \"{path}\" \"{name}\"")), "{path} {name}");
            }
        }
        // And the right-click menu's verb, every one of them (only EchoLedger's own key under the type's).
        for (path, name, _) in context_menu_values(r"C:\EchoLedger.exe", TRANSCRIBE_WORDS, &crate::files::IMPORT_EXTENSIONS) {
            if name.is_empty() && !path.ends_with(r"\command") {
                assert!(uninstall.contains(&format!("DeleteRegKey HKCU \"{path}\"")), "{path}");
            }
        }
        // A type's own key is never removed (other apps' entries live there): only EchoLedger's value in it.
        assert!(!uninstall.contains(r#"DeleteRegKey HKCU "Software\Classes\."#));
        assert!(!uninstall.contains("/ifempty"));
        assert!(uninstall.contains("SHChangeNotify(i 0x08000000, i 0, p 0, p 0)"), "Explorer told (SHCNE_ASSOCCHANGED)");
    }

    #[test]
    fn closing_keeps_echoledger_in_the_notification_area_or_quits_as_the_setting_says() {
        assert_eq!(on_close(false, false), OnClose::Keep { first_time: true }, "the first time it says so");
        assert_eq!(on_close(false, true), OnClose::Keep { first_time: false });
        assert_eq!(on_close(true, false), OnClose::Quit);
        assert!(STILL_RUNNING.1.contains("To quit, right-click its icon and choose Quit."));
        // With "Show EchoLedger in the notification area" off (and nothing recording) there is no icon to name.
        assert_eq!(still_running(true), STILL_RUNNING);
        assert_eq!(still_running(false), STILL_RUNNING_NO_ICON);
        assert!(!STILL_RUNNING_NO_ICON.1.contains("icon"), "no hidden icon named");
        assert!(STILL_RUNNING_NO_ICON.1.contains("start EchoLedger again") && STILL_RUNNING_NO_ICON.1.contains("Ctrl+K"));
        let close = include_str!("taskbar.rs");
        let close = &close[close.find("pub fn main_close_requested(").unwrap()..];
        assert!(close.contains("still_running(crate::tray::icon_shown(settings.menu_bar_icon, state.capture.is_recording()))"));
        // An installer closes the window of an app that ends: before anything is said or a second quit begins.
        let ends = close.find("if crate::app_life::ending() {\n        return true;").expect("asked first");
        assert!(ends < close.find("match on_close(").unwrap());
        assert!(close.contains("if settings.tray_tip_shown || !settings.menu_bar_icon {"), "the install tip waits while the icon is hidden");
        assert!(TRAY_TIP.1.contains("drag EchoLedger's icon from ^ onto the taskbar"));
        // Quit asks first while recording, as the tray's Quit does.
        let app_life = include_str!("app_life.rs");
        let quit = &app_life[app_life.find("pub async fn quit(app: &tauri::AppHandle)").unwrap()..];
        assert!(quit[..quit.find("\n}\n").unwrap()].contains("if !may_quit(app).await"));
        // Wired on Windows only: a Mac's red button always keeps EchoLedger running.
        let lib = include_str!("lib.rs");
        assert!(lib.contains("#[cfg(windows)]\n        WindowEvent::CloseRequested { api, .. } if window.label() == lifecycle::MAIN =>"));
    }

    #[test]
    fn the_taskbar_icon_counts_what_waits_as_the_dock_does_and_the_recording_dot_comes_first() {
        // PARITY 37: one overlay; recording wins, then the count (the Dock's words), then nothing.
        assert_eq!(overlay_for(true, 7), Overlay::Recording);
        assert_eq!(overlay_for(false, 7), Overlay::Count("7".into()));
        assert_eq!(overlay_for(false, 120), Overlay::Count("99+".into()));
        assert_eq!(overlay_for(false, 0), Overlay::Nothing);
        assert_eq!((count_size(1.0), count_size(1.25), count_size(1.5), count_size(2.0)), (16, 16, 32, 32));
        for size in [16u32, 32] {
            let n = size as usize;
            for label in ["1", "7", "42", "99", "99+"] {
                let rgba = count_rgba(label, size);
                assert_eq!(rgba.len(), n * n * 4);
                let pixel = |x: usize, y: usize| <[u8; 4]>::try_from(&rgba[(y * n + x) * 4..(y * n + x) * 4 + 4]).unwrap();
                assert_eq!(pixel(0, 0)[3], 0, "clear corners: {label}");
                // The digits: what the label adds to the badge alone, all white, in the middle, never on the ring.
                let badge = count_rgba("", size);
                let digits: Vec<(usize, usize)> = (0..n * n).filter(|i| rgba[i * 4..i * 4 + 4] != badge[i * 4..i * 4 + 4]).map(|i| (i % n, i / n)).collect();
                assert!(!digits.is_empty(), "{label} at {size}");
                for &(x, y) in &digits {
                    assert_eq!(pixel(x, y), [255, 255, 255, 255], "{label} {size}: ({x}, {y})");
                    assert!(x >= n / 8 && x < n - n / 8 && y >= n / 8 && y < n - n / 8, "{label} {size}: ({x}, {y})");
                    assert_eq!(badge[(y * n + x) * 4..(y * n + x) * 4 + 4], [COUNT_COLOUR[0], COUNT_COLOUR[1], COUNT_COLOUR[2], 255], "on the accent");
                }
                let accent = (0..n * n).filter(|i| rgba[i * 4..i * 4 + 3] == COUNT_COLOUR && rgba[i * 4 + 3] == 255).count();
                assert!(accent > digits.len(), "{label} at {size}: digits on the badge");
            }
            // The badge alone: a white ring (1 px at 16, 2 at 32) around the accent, its edge smooth, and round.
            let badge = count_rgba("", size);
            let pixel = |x: usize, y: usize| <[u8; 4]>::try_from(&badge[(y * n + x) * 4..(y * n + x) * 4 + 4]).unwrap();
            let ring = n / 16;
            let top = pixel(n / 2, 0);
            assert!(top[..3] == [255, 255, 255] && top[3] > 0, "white at the edge: {top:?}");
            assert_eq!(pixel(n / 2, ring + 1), [COUNT_COLOUR[0], COUNT_COLOUR[1], COUNT_COLOUR[2], 255], "the accent inside the ring");
            assert_eq!(pixel(n / 2, n / 2), [COUNT_COLOUR[0], COUNT_COLOUR[1], COUNT_COLOUR[2], 255]);
            assert!((0..n * n).any(|i| (1..255).contains(&badge[i * 4 + 3])), "edge pixels partly covered");
            for y in 0..n {
                for x in 0..n {
                    assert_eq!(pixel(x, y), pixel(n - 1 - x, y), "round: ({x}, {y})");
                    assert_eq!(pixel(x, y), pixel(x, n - 1 - y), "round: ({x}, {y})");
                }
            }
            // Each number its own picture; every digit drawn.
            let pictures: std::collections::BTreeSet<Vec<u8>> = (0..10).map(|d| count_rgba(&d.to_string(), size)).collect();
            assert_eq!(pictures.len(), 10);
        }
        // Drawn when the count changes as well as when recording starts or ends (dock.rs), and never on a Mac's taskbar.
        let tray = include_str!("tray.rs").split("#[cfg(test)]").next().unwrap().to_string();
        assert!(tray.contains("    #[cfg(any(target_os = \"macos\", windows))]\n    crate::dock::follow(app);"), "the switch redraws it at once");
        let dock = include_str!("dock.rs").split("#[cfg(test)]").next().unwrap().to_string();
        assert!(dock.contains("#[cfg(windows)]\n    if changed {\n        let handle = app.clone();\n        let _ = app.run_on_main_thread(move || crate::taskbar::overlay(&handle, handle.state::<crate::AppState>().capture.is_recording()));"), "{dock}");
    }

    #[test]
    fn the_taskbar_shows_a_still_red_dot_while_recording_and_an_import_s_progress() {
        let rgba = red_dot_rgba();
        assert_eq!(rgba.len(), 16 * 16 * 4);
        let pixel = |x: usize, y: usize| &rgba[(y * 16 + x) * 4..(y * 16 + x) * 4 + 4];
        assert_eq!(pixel(0, 0)[3], 0, "clear corners");
        assert_eq!(pixel(8, 8)[3], 255, "a solid dot");
        assert_eq!(&pixel(8, 8)[..3], &crate::tray::dot_colour(crate::tray::TrayState::Recording).unwrap()[..3], "the recording red");
        assert_eq!(progress_percent(0, 1), None, "one file: no bar");
        assert_eq!(progress_percent(1, 4), Some(25));
        assert_eq!(progress_percent(4, 4), None, "done: the bar goes");
        let actions = include_str!("actions.rs");
        assert!(actions.contains("crate::taskbar::import_progress(app, done, sources.len());"));
        assert!(include_str!("tray.rs").contains("crate::taskbar::overlay(app, recording);"));
    }

    #[test]
    fn transcribe_with_echoledger_is_in_the_classic_right_click_menu_for_every_audio_and_video_type_import_takes() {
        let exe = r"C:\Users\me\AppData\Local\EchoLedger\EchoLedger.exe";
        let values = context_menu_values(exe, "Transcribe with EchoLedger", &crate::files::IMPORT_EXTENSIONS);
        assert_eq!(values.len(), crate::files::IMPORT_EXTENSIONS.len() * 3);
        for ext in ["m4a", "mp3", "wav", "mp4", "webm", "oga"] {
            let verb = format!(r"Software\Classes\SystemFileAssociations\.{ext}\shell\EchoLedger.Transcribe");
            assert!(values.contains(&(verb.clone(), String::new(), "Transcribe with EchoLedger".into())), "{ext}: its words");
            assert!(values.contains(&(verb.clone(), "Icon".into(), format!("\"{exe}\",0"))), "{ext}: EchoLedger's icon");
            assert!(values.contains(&(format!(r"{verb}\command"), String::new(), format!("\"{exe}\" \"%1\""))), "{ext}: hands the file over");
        }
        // Only under the types' SystemFileAssociations, EchoLedger's own verb: never a type's handler or another verb.
        assert!(values.iter().all(|(path, _, _)| path.starts_with(r"Software\Classes\SystemFileAssociations\.") && path.contains(r"\shell\EchoLedger.Transcribe")));
        // In the window's language (core words), written again when it changes; the file opened that way is imported as
        // Open with's, video too.
        assert!(crate::words::known().iter().any(|k| k == TRANSCRIBE_WORDS));
        let code = include_str!("taskbar.rs").split("#[cfg(test)]").next().unwrap();
        assert!(code.contains("context_menu_values(&exe, &crate::words::tr(TRANSCRIBE_WORDS), &types)"));
        // Only for types that already open with something here: on a clean Windows a type with no app would take the
        // verb as its default, and a double-click would import the file. A verb left from before for such a type goes.
        let here = |ext: &str| ["mp3", "wav", "mp4"].contains(&ext);
        assert_eq!(context_menu_types(here), ["mp3", "wav", "mp4"]);
        assert!(context_menu_types(|_| false).is_empty());
        let add = &code[code.find("pub fn add_context_menu()").unwrap()..];
        let add = &add[..add.find("\n    }\n").unwrap()];
        assert!(add.contains("context_menu_types(has_handler)") && add.contains("RegDeleteTreeW(HKEY_CURRENT_USER, &HSTRING::from(context_menu_key(ext).as_str()))"));
        assert!(code.contains(r"FileExts\.{ext}\UserChoice"), "the person's own choice counts");
        let again = &code[code.find("pub fn jump_list_again(app: &AppHandle) {").unwrap()..];
        assert!(again[..again.find("\n}\n").unwrap()].contains("win::add_context_menu()"));
        let dir = std::env::temp_dir().join(format!("echoledger-transcribe-with-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();
        let video = dir.join("Board meeting.MP4");
        std::fs::write(&video, b"video").unwrap();
        let opened = opened_files(&["EchoLedger.exe".to_string(), video.to_string_lossy().into_owned()]);
        let _ = std::fs::remove_dir_all(&dir);
        assert_eq!(opened, [video], "a video the Import button takes");
    }

    fn item(id: &str, title: Option<&str>, more: serde_json::Value) -> crate::net::models::LibraryItem {
        let mut value = serde_json::json!({ "id": id, "updated_at": "2026-12-12T09:00:00Z", "title": title });
        value.as_object_mut().unwrap().extend(more.as_object().unwrap().clone());
        serde_json::from_value(value).unwrap()
    }

    #[test]
    fn the_jump_list_lists_the_newest_recordings_each_opening_its_own_never_with_the_app_lock_on() {
        let none = serde_json::json!({});
        let items = vec![
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z001", Some("Call with Bilal"), none.clone()),
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z002", None, none.clone()),
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z003", Some("  "), none.clone()),
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z004", Some("In Trash"), serde_json::json!({ "in_bin": true })),
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z005", Some("Deleted"), serde_json::json!({ "deleted_at": "2026-12-11T09:00:00Z" })),
            item("bad id!", Some("Odd"), none.clone()),
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z006", Some("Budget review"), none.clone()),
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z007", Some("Weekly sync"), none.clone()),
            item("01JF8ZK2Q4R5T6V7W8X9Y0Z008", Some("Sixth"), none.clone()),
        ];
        let titles = |removed: &[String], max: usize, lock: bool| recent_entries(&items, removed, max, "Recording", lock).into_iter().map(|(id, title)| format!("{id}:{title}")).collect::<Vec<_>>();
        // The newest first, as the Library; no title is "Recording"; none in Trash, deleted or with an id no argument may carry.
        assert_eq!(titles(&[], RECENT_MAX, false), ["01JF8ZK2Q4R5T6V7W8X9Y0Z001:Call with Bilal", "01JF8ZK2Q4R5T6V7W8X9Y0Z002:Recording", "01JF8ZK2Q4R5T6V7W8X9Y0Z003:Recording", "01JF8ZK2Q4R5T6V7W8X9Y0Z006:Budget review", "01JF8ZK2Q4R5T6V7W8X9Y0Z007:Weekly sync"]);
        // As many as Windows has room for: none when it has none.
        assert_eq!((recent_room(0), recent_room(3), recent_room(10)), (0, 3, RECENT_MAX));
        assert!(titles(&[], recent_room(0), false).is_empty());
        let code = include_str!("taskbar.rs").split("#[cfg(test)]").next().unwrap();
        assert!(code.contains("&removed_recordings(&removed), recent_room(slots),"));
        // A recent recording can't be pinned to the list (a pinned one would keep its title through a sign-out or the
        // app lock); the Tasks can.
        assert!(code.contains("group.AddObject(&entry(&exe, &open_recording_arg(id), title, true)?)?;"));
        assert!(code.contains("tasks.AddObject(&entry(&exe, &format!(\"--action={arg}\"), &title, false)?)?;"));
        assert!(code.contains("store.SetValue(&PKEY_PREVENT_PINNING, &PROPVARIANT::from(true))?;"));
        assert!(code.contains("GUID::from_u128(0x9f4c2855_9f79_4b39_a8d0_e1d42de1d5f3), pid: 9"), "PKEY_AppUserModel_PreventPinning");
        // One the person removed from the list stays out, the next comes in.
        assert_eq!(titles(&["01JF8ZK2Q4R5T6V7W8X9Y0Z002".into()], 3, false), ["01JF8ZK2Q4R5T6V7W8X9Y0Z001:Call with Bilal", "01JF8ZK2Q4R5T6V7W8X9Y0Z003:Recording", "01JF8ZK2Q4R5T6V7W8X9Y0Z006:Budget review"]);
        // The app lock on: no title on a locked computer's taskbar.
        assert!(titles(&[], RECENT_MAX, true).is_empty());
        assert!(crate::words::known().iter().any(|k| k == RECENT_TITLE));
    }

    #[test]
    fn a_recent_recording_s_entry_opens_it_and_nothing_else() {
        let args = |a: &str| vec!["EchoLedger.exe".to_string(), a.to_string()];
        // A recording's id is a ULID (26 characters of Crockford's base 32): either case, nothing else.
        assert_eq!(jump_recording(&args(&open_recording_arg("01JF8ZK2Q4R5T6V7W8X9Y0Z001"))).as_deref(), Some("01JF8ZK2Q4R5T6V7W8X9Y0Z001"));
        assert_eq!(jump_recording(&args("--open-recording=01jf8zk2q4r5t6v7w8x9y0z001")).as_deref(), Some("01jf8zk2q4r5t6v7w8x9y0z001"));
        for bad in ["", "../../etc", "01HZY-ab_9", "01JF8ZK2Q4R5T6V7W8X9Y0Z00", "01JF8ZK2Q4R5T6V7W8X9Y0Z0011", "01JF8ZK2Q4R5T6V7W8X9Y0Z0IL", "81JF8ZK2Q4R5T6V7W8X9Y0Z001", "01JF8ZK2Q4R5T6V7W8X9Y0Z00U"] {
            assert_eq!(jump_recording(&args(&format!("--open-recording={bad}"))), None, "{bad}");
        }
        assert_eq!(jump_recording(&["EchoLedger.exe".to_string(), open_recording_arg("01JF8ZK2Q4R5T6V7W8X9Y0Z001"), "--autostart".into()]), None, "only as the start's one argument");
        assert_eq!(jump_action(&args(&open_recording_arg("01JF8ZK2Q4R5T6V7W8X9Y0Z001"))), None, "never a task");
        // It opens the main window on the recording (a second start and a first one), and the list follows the Library:
        // each sync that changes its recordings, and a sign-out that empties it.
        let code = include_str!("taskbar.rs").split("#[cfg(test)]").next().unwrap();
        let run = &code[code.find("pub fn run_jump_task(app: &AppHandle, args: &[String]) -> bool {").unwrap()..];
        let run = &run[..run.find("\n}\n").unwrap()];
        assert!(run.contains("if let Some(id) = jump_recording(args)") && run.contains("recording_id: Some(id)"));
        let commands = include_str!("commands.rs");
        let refresh = &commands[commands.find("async fn refresh_library(app: &AppHandle, say_unchanged: bool)").unwrap()..];
        assert!(refresh[..refresh.find("\n}\n").unwrap()].contains("crate::taskbar::recent_maybe_changed(app, &cache.items);"));
        let unpair = &commands[commands.find("pub async fn unpair(app: AppHandle)").unwrap()..];
        let unpair = &unpair[..unpair.find("\n}\n").unwrap()];
        let (gone, emptied) = (unpair.find("*state.token.lock().unwrap() = None;").unwrap(), unpair.find("crate::taskbar::recent_now(&app);").unwrap());
        assert!(gone < emptied, "after the token went");
        assert!(emptied < unpair.find("state.note_sign_out()?;").unwrap(), "before a later step can stop the sign-out");
        // A Library sync that changes none of them writes nothing; the ones the person removed are honoured.
        assert!(code.contains("RECENT_WRITTEN.lock().unwrap_or_else(|p| p.into_inner()).as_ref() == Some(&now)"));
        assert!(code.contains("recent_entries(candidates, &removed_recordings(&removed)"));
    }

    #[test]
    fn the_app_lock_turned_on_empties_the_recent_group_at_once_and_off_brings_it_back() {
        let items = vec![item("01JF8ZK2Q4R5T6V7W8X9Y0Z001", Some("Call with Bilal"), serde_json::json!({}))];
        assert!(recent_entries(&items, &[], RECENT_MAX, "Recording", true).is_empty(), "lock on: empty");
        assert_eq!(recent_entries(&items, &[], RECENT_MAX, "Recording", false).len(), 1, "lock off: back");
        // A change of the setting, from Settings or an imported settings file (both go through update_settings), writes
        // the list now, whatever was written last; the lock is read as the list is written.
        let commands = include_str!("commands.rs");
        let update = &commands[commands.find("pub fn update_settings(app: AppHandle, patch: SettingsPatch)").unwrap()..];
        let update = &update[..update.find("\n}\n").unwrap()];
        assert!(update.contains("if updated.app_lock != lock_before {\n        crate::taskbar::recent_now(&app);"));
        let import = &commands[commands.find("pub fn settings_import(app: AppHandle").unwrap()..];
        assert!(import[..import.find("\n}\n").unwrap()].contains("update_settings(app.clone(), patch)?"));
        let code = include_str!("taskbar.rs").split("#[cfg(test)]").next().unwrap();
        let now = &code[code.find("pub fn recent_now(app: &AppHandle) {").unwrap()..];
        assert!(now[..now.find("\n}\n").unwrap()].contains("*RECENT_WRITTEN.lock().unwrap_or_else(|p| p.into_inner()) = None;"), "never skipped as unchanged");
        let write = &code[code.find("fn write_jump_list(app: &AppHandle").unwrap()..];
        assert!(write[..write.find("\n}\n").unwrap()].contains("let app_lock = state.settings().app_lock;"));
    }

    #[test]
    fn a_sign_out_during_a_write_of_the_library_before_it_leaves_the_recent_group_empty() {
        let items = vec![item("01JF8ZK2Q4R5T6V7W8X9Y0Z001", Some("Call with Bilal"), serde_json::json!({}))];
        // A Library sync asks for a write (its titles); a sign-out asks for one after, before the first has run.
        let synced = jump_request();
        let signed_out = jump_request();
        let latest = JUMP_REQUESTS.load(std::sync::atomic::Ordering::SeqCst);
        assert!(!still_latest(synced, latest), "the older write is left out");
        assert!(still_latest(signed_out, latest));
        // And the sign-out's own write lists nothing, whatever Library it was handed: no token, no titles.
        assert!(recent_listed(&items, false).is_empty());
        assert_eq!(recent_listed(&items, true).len(), 1);
        let code = include_str!("taskbar.rs").split("#[cfg(test)]").next().unwrap();
        let write = &code[code.find("fn write_jump_list(app: &AppHandle").unwrap()..];
        let write = &write[..write.find("\n}\n").unwrap()];
        assert!(write.contains("let signed_in = state.token.lock().unwrap_or_else(|p| p.into_inner()).is_some();"));
        assert!(write.find("recent_listed(candidates, signed_in)").unwrap() < write.find("win::set_jump_list(").unwrap());
    }
}
