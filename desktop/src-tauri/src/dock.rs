//! FIX-11 (PLAN_V2_1_POLISH): EchoLedger's icon in the Dock.
//!
//! - Its menu (a right click on the Dock icon): Record Now or Stop Recording, New Voice Note, Start Live Assist…,
//!   Hide from Screen Shares › (15 Minutes, 1 Hour, Until I Quit, or Stop Hiding while hidden). Tauri has no Dock menu,
//!   so the application delegate is taught `applicationDockMenu:` (as `app_life` teaches it `applicationShouldTerminate:`),
//!   which builds the menu afresh each time it opens. Its items carry the menu bar's ids (`native_menu::item_id`), so a
//!   pick goes through the same routing as the menu bar's (`native_menu::picked`: the core runs these, page or not).
//! - Its number: the Activity number the rail shows (the server's badge, from the page, plus the calls waiting that only
//!   this computer knows, from the core), unless "Show count on the app icon" is off.
//! - Audio files opened with EchoLedger (Finder's Open With, or dropped on the Dock icon) are imported (`opened`).

use std::sync::atomic::{AtomicU32, AtomicU64, Ordering};

use tauri::{AppHandle, Manager};

/// The page's part of the number: the server's Activity badge (lib/badge.ts railBadge without this computer's calls).
static ACTIVITY: AtomicU32 = AtomicU32::new(0);
/// What the Dock shows now (u64::MAX: not drawn yet), so the same number is never drawn twice.
static SHOWN: AtomicU64 = AtomicU64::new(u64::MAX);

/// The Dock's words for a number (pure), as the rail's badge (lib/badge.ts railBadgeLabel): nothing at 0, then the
/// number, "99+" above 99.
pub fn badge_label(count: u32) -> Option<String> {
    match count {
        0 => None,
        1..=99 => Some(count.to_string()),
        _ => Some("99+".into()),
    }
}

/// The number on the Dock icon (pure): the page's Activity part and the calls waiting here, or none with the setting off.
pub fn badge_count(activity: u32, waiting_calls: usize, shown: bool) -> u32 {
    if shown { activity.saturating_add(u32::try_from(waiting_calls).unwrap_or(u32::MAX)) } else { 0 }
}

/// The page tells its part (MainApp, whenever its Activity changes).
#[tauri::command]
pub fn dock_activity_set(app: AppHandle, count: u32) {
    ACTIVITY.store(count, Ordering::SeqCst);
    follow(&app);
}

/// The number now, drawn when it changed.
pub fn follow(app: &AppHandle) {
    let state = app.state::<crate::AppState>();
    let waiting = crate::pending::DecisionFiles::in_dir(&state.data_dir).load().seen_by(state.owner().as_ref()).waiting_here();
    follow_with(app, waiting);
}

/// The number with the calls waiting here the status has just counted (posted to the main thread, never waited for).
pub fn follow_with(app: &AppHandle, waiting: usize) {
    let count = badge_count(ACTIVITY.load(Ordering::SeqCst), waiting, app.state::<crate::AppState>().settings().dock_badge);
    let changed = SHOWN.swap(u64::from(count), Ordering::SeqCst) != u64::from(count);
    #[cfg(target_os = "macos")]
    if changed {
        let _ = app.run_on_main_thread(move || mac::draw_badge(badge_label(count)));
    }
    // Windows: the taskbar icon's overlay (PARITY 37), the recording dot first.
    #[cfg(windows)]
    if changed {
        let handle = app.clone();
        let _ = app.run_on_main_thread(move || crate::taskbar::overlay(&handle, handle.state::<crate::AppState>().capture.is_recording()));
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    let _ = changed;
}

/// The number shown now (0 before the first), for the taskbar's overlay (Windows).
pub fn shown() -> u32 {
    u32::try_from(SHOWN.load(Ordering::SeqCst)).unwrap_or(0)
}

/// Paths of audio files opened with EchoLedger (pure): file URLs only, whatever their case.
pub fn opened_files(urls: &[tauri::Url]) -> Vec<std::path::PathBuf> {
    urls.iter().filter(|u| u.scheme() == "file").filter_map(|u| u.to_file_path().ok()).collect()
}

/// Audio files opened with EchoLedger (Open With, a drop on the Dock icon): imported as the Import button's files are,
/// and said in the main window.
pub fn opened(app: &AppHandle, files: Vec<std::path::PathBuf>) {
    if files.is_empty() {
        return;
    }
    // The Import button's guard: locked, or a viewer's computer, nothing is imported, and the person is told why.
    if let Err(refusal) = crate::commands::may_import(&app.state::<crate::AppState>()) {
        crate::refusal::say(app, &refusal.to_string(), crate::refusal::Asked::Other);
        return;
    }
    let app = app.clone();
    tauri::async_runtime::spawn_blocking(move || {
        let summary = crate::actions::import_files(&app, &files, None, None);
        crate::actions::toast_to(&app, &import_words(summary.queued, summary.duplicates, summary.unsupported + summary.failed), crate::actions::Target::Page("library"));
        crate::actions::emit_status(&app);
    });
}

/// What an Open With says (pure).
/// In the window's language (D-252, `words`).
pub fn import_words(queued: usize, duplicates: usize, not_imported: usize) -> String {
    use crate::words::{tr, tr_with};
    let mut parts = Vec::new();
    match queued {
        0 => {}
        1 => parts.push(tr("1 recording imported")),
        n => parts.push(tr_with(":count recordings imported", &[("count", &n.to_string())])),
    }
    if duplicates > 0 {
        parts.push(tr_with(":count already in the Library", &[("count", &duplicates.to_string())]));
    }
    if not_imported > 0 {
        parts.push(tr_with(":count couldn't be imported", &[("count", &not_imported.to_string())]));
    }
    if parts.is_empty() { tr("Nothing was imported") } else { parts.join(" · ") }
}

/// One line of the Dock's menu (pure): an item (its menu bar id, its words), a line, or a sub-menu.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum DockLine {
    Item { id: &'static str, label: String },
    /// Greyed: what the assistant is doing ("Call Assistant is listening").
    Line { label: String },
    Separator,
    Submenu { label: String, items: Vec<DockLine> },
}

/// The Dock's menu for the moment (pure): Record Now or Stop Recording, New Voice Note (Stop Voice Note while one
/// runs), the assistant's items for what it is doing (`assist::stop::items`: Start Call Assistant…, or its line with
/// Hide Assistant Card and Stop Call Assistant…; "Live Assist" without `names`), Hide from Screen Shares › (the set
/// every menu has, native_menu::hide_from_shares). A viewer's computer has only the last two.
pub fn dock_lines(recording: bool, mic_note: bool, can_record: bool, hiding: bool, assistant: crate::assist::stop::Assistant, names: bool) -> Vec<DockLine> {
    // Each line in the window's language (D-252, `words`).
    use crate::words::tr;
    let mut lines = Vec::new();
    if can_record || recording {
        lines.push(if recording {
            DockLine::Item { id: "action:live.stopRecording", label: tr("Stop Recording") }
        } else {
            DockLine::Item { id: "action:file.newRecording", label: tr("Record Now") }
        });
        if !recording || mic_note {
            lines.push(DockLine::Item { id: "action:file.newVoiceNote", label: if mic_note { tr("Stop Voice Note") } else { tr("New Voice Note") } });
        }
    }
    for line in crate::assist::stop::items(assistant, true) {
        let label = tr(&crate::assist::stop::named(line.words, names));
        lines.push(if line.enabled { DockLine::Item { id: line.id, label } } else { DockLine::Line { label } });
    }
    lines.push(DockLine::Submenu {
        label: tr(crate::native_menu::HIDE_FROM_SHARES_TITLE.1),
        items: crate::native_menu::hide_from_shares(hiding, true)
            .into_iter()
            .map(|line| match line {
                crate::native_menu::HideLine::Item { id, label } => DockLine::Item { id, label: tr(label) },
                crate::native_menu::HideLine::Separator => DockLine::Separator,
            })
            .collect(),
    });
    lines
}

/// The lines as the system is given them (pure): every label's "&" written "&&" (`native_menu::menu_words`).
pub fn drawn(lines: &[DockLine]) -> Vec<DockLine> {
    lines
        .iter()
        .map(|line| match line {
            DockLine::Item { id, label } => DockLine::Item { id, label: crate::native_menu::menu_words(label) },
            DockLine::Line { label } => DockLine::Line { label: crate::native_menu::menu_words(label) },
            DockLine::Submenu { label, items } => DockLine::Submenu { label: crate::native_menu::menu_words(label), items: drawn(items) },
            DockLine::Separator => DockLine::Separator,
        })
        .collect()
}

#[cfg(target_os = "macos")]
pub mod mac {
    use std::sync::OnceLock;

    use muda::ContextMenu;
    use objc2::MainThreadMarker;
    use objc2::runtime::{AnyClass, AnyObject, Imp, NSObjectProtocol, Sel};
    use objc2_app_kit::NSApplication;
    use objc2_foundation::NSString;
    use tauri::{AppHandle, Manager};

    use super::{DockLine, dock_lines};

    static APP: OnceLock<AppHandle> = OnceLock::new();
    thread_local! {
        /// The menu last given to the Dock, kept alive while the Dock shows it (on the main thread, where AppKit asks).
        static SHOWN: std::cell::RefCell<Option<muda::Menu>> = const { std::cell::RefCell::new(None) };
    }

    /// Teaches the application delegate to answer `applicationDockMenu:`. On the main thread, after the app is built and
    /// before it runs. True when the answer is in (false when the delegate already has one: an update of tao or Tauri).
    pub fn install(app: &AppHandle) -> bool {
        let _ = APP.set(app.clone());
        let Some(mtm) = MainThreadMarker::new() else { return false };
        let ns_app = NSApplication::sharedApplication(mtm);
        let Some(delegate) = ns_app.delegate() else { return false };
        let object: &AnyObject = AsRef::<AnyObject>::as_ref(&*delegate);
        let class: *const AnyClass = object.class();
        let answer: extern "C-unwind" fn(&AnyObject, Sel, *mut AnyObject) -> *mut AnyObject = dock_menu;
        // SAFETY: `answer` has the signature of `applicationDockMenu:` ("@@:@": an NSMenu from self, _cmd and the sender);
        // a method the class already has is left as it is (class_addMethod refuses to replace one).
        let added = unsafe {
            objc2::ffi::class_addMethod(
                class.cast_mut(),
                objc2::sel!(applicationDockMenu:),
                std::mem::transmute::<extern "C-unwind" fn(&AnyObject, Sel, *mut AnyObject) -> *mut AnyObject, Imp>(answer),
                c"@@:@".as_ptr(),
            )
        };
        if !added.as_bool() {
            eprintln!("[echoledger] the application delegate already answers applicationDockMenu:");
            return false;
        }
        ns_app.setDelegate(Some(&delegate));
        delegate.respondsToSelector(objc2::sel!(applicationDockMenu:))
    }

    /// The Dock's menu, built afresh as it opens.
    extern "C-unwind" fn dock_menu(_delegate: &AnyObject, _cmd: Sel, _sender: *mut AnyObject) -> *mut AnyObject {
        let Some(app) = APP.get() else { return std::ptr::null_mut() };
        let state = app.state::<crate::AppState>();
        let recording = state.capture.info();
        let mic_note = recording.as_ref().is_some_and(|r| crate::call_guard::is_mic_note(r.mode, &r.source_app));
        let settings = state.settings();
        let hiding = crate::privacy::share::main_hidden(settings.main_share_hide.as_ref(), crate::privacy::now_ms());
        // The assistant as the menus were last told (assist::stop::said): worked out off the main thread.
        let lines = dock_lines(recording.is_some(), mic_note, state.viewer_refusal().is_none(), hiding, crate::assist::stop::said(), crate::assist::stop::names(app));
        let Ok(menu) = build(&super::drawn(&lines)) else { return std::ptr::null_mut() };
        let ns_menu = menu.ns_menu().cast::<AnyObject>();
        SHOWN.with(|shown| *shown.borrow_mut() = Some(menu));
        ns_menu
    }

    /// The lines as a menu: each item's id is the menu bar's for its action, so its pick goes through `picked`.
    fn build(lines: &[DockLine]) -> Result<muda::Menu, muda::Error> {
        let item = |id: &str, label: &str| muda::MenuItem::with_id(id, label, true, None);
        let menu = muda::Menu::new();
        for line in lines {
            match line {
                DockLine::Item { id, label } => menu.append(&item(id, label))?,
                DockLine::Line { label } => menu.append(&muda::MenuItem::new(label, false, None))?,
                DockLine::Separator => menu.append(&muda::PredefinedMenuItem::separator())?,
                DockLine::Submenu { label, items } => {
                    let sub = muda::Submenu::new(label, true);
                    for line in items {
                        match line {
                            DockLine::Item { id, label } => sub.append(&item(id, label))?,
                            DockLine::Separator => sub.append(&muda::PredefinedMenuItem::separator())?,
                            DockLine::Line { .. } | DockLine::Submenu { .. } => {}
                        }
                    }
                    menu.append(&sub)?;
                }
            }
        }
        Ok(menu)
    }

    /// The Dock icon's number, or none.
    pub fn draw_badge(label: Option<String>) {
        let Some(mtm) = MainThreadMarker::new() else { return };
        let tile = NSApplication::sharedApplication(mtm).dockTile();
        tile.setBadgeLabel(label.map(|l| NSString::from_str(&l)).as_deref());
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::assist::stop::Assistant::{self, Off};

    #[test]
    fn the_dock_s_number_is_the_rail_s_capped_at_9_plus_and_off_with_its_setting() {
        assert_eq!(badge_label(0), None);
        assert_eq!(badge_label(3).as_deref(), Some("3"));
        assert_eq!(badge_label(9).as_deref(), Some("9"));
        // UX-08: the same as the rail's, 99+ above 99 (it stopped at 9+ before).
        assert_eq!(badge_label(10).as_deref(), Some("10"));
        assert_eq!(badge_label(99).as_deref(), Some("99"));
        assert_eq!(badge_label(100).as_deref(), Some("99+"));
        assert_eq!(badge_count(2, 1, true), 3, "Activity's problems and the calls waiting");
        assert_eq!(badge_count(2, 1, false), 0, "Show count on the app icon off");
        // The same rule as the page's badge.
        let page = include_str!("../../src/lib/badge.ts");
        assert!(page.contains(r#"return count > 9 ? "9+" : String(Math.floor(count));"#));
    }

    fn words(lines: &[DockLine]) -> Vec<&str> {
        lines
            .iter()
            .map(|l| match l {
                DockLine::Item { label, .. } | DockLine::Line { label } | DockLine::Submenu { label, .. } => label.as_str(),
                DockLine::Separator => "---",
            })
            .collect()
    }

    #[test]
    fn every_line_of_the_dock_and_open_with_is_one_the_window_translates() {
        // D-252: the Dock's words come through words::tr, from lines the window sends in its language.
        let known = crate::words::known();
        let all = |lines: &[DockLine]| -> Vec<String> {
            lines
                .iter()
                .flat_map(|l| match l {
                    DockLine::Item { label, .. } | DockLine::Line { label } => vec![label.clone()],
                    DockLine::Submenu { label, items } => std::iter::once(label.clone()).chain(items.iter().filter_map(|i| match i { DockLine::Item { label, .. } => Some(label.clone()), _ => None })).collect(),
                    DockLine::Separator => vec![],
                })
                .collect()
        };
        for (recording, mic_note, can_record, hiding) in [(false, false, true, false), (true, true, true, true), (true, false, true, false), (false, false, false, true)] {
            for line in all(&dock_lines(recording, mic_note, can_record, hiding, Off, false)) {
                assert!(known.contains(&line), "{line:?}");
            }
        }
        for assistant in ASSISTANT_STATES {
            for names in [true, false] {
                for line in all(&dock_lines(true, false, true, false, assistant, names)) {
                    assert!(known.contains(&line), "{assistant:?}: {line:?}");
                }
            }
        }
        for line in ["1 recording imported", ":count recordings imported", ":count already in the Library", ":count couldn't be imported", "Nothing was imported"] {
            assert!(known.contains(&line.to_string()), "{line:?}");
        }
    }

    #[test]
    fn the_dock_menu_shows_its_words_as_written_ampersands_too() {
        // REC-04: the system takes a lone "&" for a mnemonic marker; the Dock's menu is given "&&" (`drawn`).
        let shows = |lines: &[DockLine]| -> Vec<String> {
            drawn(lines)
                .iter()
                .flat_map(|l| match l {
                    DockLine::Item { label, .. } | DockLine::Line { label } => vec![crate::native_menu::shown(label)],
                    DockLine::Submenu { label, items } => std::iter::once(crate::native_menu::shown(label))
                        .chain(items.iter().filter_map(|i| match i { DockLine::Item { label, .. } => Some(crate::native_menu::shown(label)), _ => None }))
                        .collect(),
                    DockLine::Separator => vec![],
                })
                .collect()
        };
        let lines = vec![
            DockLine::Item { id: "action:live.autoRecord", label: "Auto-record Calls & Meetings".into() },
            DockLine::Separator,
            DockLine::Submenu { label: "Q&A".into(), items: vec![DockLine::Item { id: "action:live.hide15", label: "Now & Later".into() }] },
        ];
        assert_eq!(shows(&lines), ["Auto-record Calls & Meetings", "Q&A", "Now & Later"]);
        let menu = dock_lines(false, false, true, true, Off, false);
        assert_eq!(shows(&menu), ["Record Now", "New Voice Note", "Start Live Assist…", "Hide from Screen Shares", "For 15 Minutes", "For 1 Hour", "Until I Quit", "Until I Turn It Off", "Stop Hiding"]);
        assert!(include_str!("dock.rs").contains("let Ok(menu) = build(&super::drawn(&lines))"));
    }

    const ASSISTANT_STATES: [Assistant; 8] = [
        Assistant::Off,
        Assistant::Call,
        Assistant::Armed,
        Assistant::Listening,
        Assistant::CardHidden,
        Assistant::Practice,
        Assistant::Reconnecting,
        Assistant::NoMinutes,
    ];

    #[test]
    fn the_dock_s_assistant_items_follow_what_it_is_doing_with_its_name_as_the_flag_says() {
        let menu = |assistant, names| {
            let lines = dock_lines(false, false, true, false, assistant, names);
            words(&lines[2..lines.len() - 1]).into_iter().map(str::to_string).collect::<Vec<_>>()
        };
        assert_eq!(menu(Assistant::Off, true), ["Start Call Assistant…"]);
        assert_eq!(menu(Assistant::Off, false), ["Start Live Assist…"]);
        assert_eq!(menu(Assistant::Listening, true), ["Call Assistant is listening", "Hide Assistant Card", "Stop Call Assistant"]);
        assert_eq!(menu(Assistant::CardHidden, true), ["Show Assistant Card", "Stop Call Assistant"]);
        assert_eq!(menu(Assistant::CardHidden, false), ["Show Live Assist Card", "Stop Live Assist"]);
        // The line is greyed; Stop goes through the core (assist::stop::stop), page or not.
        let lines = dock_lines(false, false, true, false, Assistant::Listening, true);
        assert!(matches!(&lines[2], DockLine::Line { .. }));
        assert!(matches!(&lines[4], DockLine::Item { id: "action:live.stopAssist", .. }));
        assert_eq!(crate::native_menu::route("live.stopAssist", crate::lifecycle::Phase::Absent), crate::native_menu::Route::Core);
        assert_eq!(crate::native_menu::route("live.assistCard", crate::lifecycle::Phase::Absent), crate::native_menu::Route::Core);
        for assistant in ASSISTANT_STATES {
            let said = menu(assistant, true);
            assert!(!said.is_empty(), "{assistant:?}");
            if !matches!(assistant, Assistant::Off | Assistant::Call | Assistant::NoMinutes) {
                assert!(said.iter().all(|w| !w.starts_with("Start")), "{assistant:?}: no Start while it runs");
            }
        }
    }

    #[test]
    fn the_dock_menu_is_the_plan_s_and_its_picks_go_through_the_menu_bar_s_routing() {
        assert_eq!(words(&dock_lines(false, false, true, false, Off, false)), ["Record Now", "New Voice Note", "Start Live Assist…", "Hide from Screen Shares"]);
        assert_eq!(words(&dock_lines(true, false, true, false, Off, false)), ["Stop Recording", "Start Live Assist…", "Hide from Screen Shares"]);
        assert_eq!(words(&dock_lines(true, true, true, false, Off, false)), ["Stop Recording", "Stop Voice Note", "Start Live Assist…", "Hide from Screen Shares"]);
        assert_eq!(words(&dock_lines(false, false, false, false, Off, false)), ["Start Live Assist…", "Hide from Screen Shares"], "a viewer records nothing");
        // The one set every menu has.
        let DockLine::Submenu { items, .. } = &dock_lines(false, false, true, false, Off, false)[3] else { panic!() };
        assert_eq!(words(items), ["For 15 Minutes", "For 1 Hour", "Until I Quit", "Until I Turn It Off"]);
        let DockLine::Submenu { items, .. } = &dock_lines(false, false, true, true, Off, false)[3] else { panic!() };
        assert_eq!(words(items), ["For 15 Minutes", "For 1 Hour", "Until I Quit", "Until I Turn It Off", "---", "Stop Hiding"]);
        // Every item is the menu bar's id for an action the core runs (picked → Route::Core): the Dock's menu works
        // with the window closed.
        let mut ids = Vec::new();
        fn collect(lines: &[DockLine], into: &mut Vec<&'static str>) {
            for line in lines {
                match line {
                    DockLine::Item { id, .. } => into.push(id),
                    DockLine::Submenu { items, .. } => collect(items, into),
                    DockLine::Line { .. } | DockLine::Separator => {}
                }
            }
        }
        collect(&dock_lines(false, false, true, true, Off, false), &mut ids);
        collect(&dock_lines(true, true, true, false, Off, false), &mut ids);
        for id in ids {
            let pick = crate::native_menu::parse_item_id(id).unwrap_or_else(|| panic!("{id}"));
            assert_eq!(crate::native_menu::item_id(&crate::native_menu::Pick::of(&pick.action)).as_deref(), Some(id));
            assert_eq!(crate::native_menu::route(&pick.action, crate::lifecycle::Phase::Absent), crate::native_menu::Route::Core, "{id}");
        }
        // Installed before the app runs, as the quit answer is.
        assert!(include_str!("lib.rs").contains("dock::mac::install(app.handle())"));
    }

    #[test]
    fn open_with_and_the_dock_import_nothing_while_locked_or_on_a_viewer_s_computer() {
        use crate::commands::import_refusal;
        assert_eq!(import_refusal(true, None).as_deref(), Some("EchoLedger is locked."));
        assert_eq!(import_refusal(true, Some("You are a viewer.".into())).as_deref(), Some("EchoLedger is locked."), "locked first");
        assert_eq!(import_refusal(false, Some("You are a viewer.".into())).as_deref(), Some("You are a viewer."));
        assert_eq!(import_refusal(false, None), None);
        // One guard for every import: the Import button's command and Open With / a drop on the Dock icon.
        let commands = include_str!("commands.rs");
        let import = &commands[commands.find("pub async fn import_voice_notes(").unwrap()..];
        assert!(import[..import.find("\n}\n").unwrap()].contains("may_import(&app.state::<AppState>())?;"));
        let code = include_str!("dock.rs").split("#[cfg(test)]").next().unwrap();
        let opened = &code[code.find("pub fn opened(app: &AppHandle").unwrap()..];
        let opened = &opened[..opened.find("\n}\n").unwrap()];
        let guard = opened.find("crate::commands::may_import(").expect("guarded");
        assert!(guard < opened.find("import_files(").unwrap(), "before anything is imported");
        assert!(opened.contains("crate::refusal::say(app, &refusal.to_string()"), "and said");
    }

    #[test]
    fn muda_is_the_one_tauri_uses() {
        let lock = include_str!("../Cargo.lock");
        assert_eq!(lock.matches("\nname = \"muda\"\n").count(), 1, "Cargo.lock lists muda once: the Dock's menu and Tauri share it");
    }

    #[test]
    fn audio_files_opened_with_echoledger_are_imported_and_said() {
        // A file URL as the system hands it: this platform's absolute path, its space escaped.
        let file = std::env::temp_dir().join("Call with Bilal.m4a");
        let url = tauri::Url::from_file_path(&file).unwrap();
        assert!(url.as_str().ends_with("/Call%20with%20Bilal.m4a"), "{url}");
        let urls = [url, tauri::Url::parse("echoledger://open").unwrap(), tauri::Url::parse("https://example.com/a.mp3").unwrap()];
        assert_eq!(opened_files(&urls), [file]);
        assert_eq!(import_words(2, 0, 0), "2 recordings imported");
        assert_eq!(import_words(1, 1, 1), "1 recording imported · 1 already in the Library · 1 couldn't be imported");
        assert_eq!(import_words(0, 0, 0), "Nothing was imported");
        // Registered as an alternate handler only, never the default player, for the plan's types: on the Mac only
        // (tauri.macos.conf.json). Windows' installer would make a type's default its own; Windows adds EchoLedger to
        // Open with by itself instead (FIX-12).
        let base: serde_json::Value = serde_json::from_str(include_str!("../tauri.conf.json")).unwrap();
        assert!(base["bundle"].get("fileAssociations").is_none(), "never for every platform's installer");
        let conf: serde_json::Value = serde_json::from_str(include_str!("../tauri.macos.conf.json")).unwrap();
        let associations = conf["bundle"]["fileAssociations"].as_array().expect("file associations");
        let audio = &associations[0];
        assert_eq!(audio["rank"], "Alternate");
        assert_eq!(audio["role"], "Viewer");
        let ext: Vec<&str> = audio["ext"].as_array().unwrap().iter().map(|e| e.as_str().unwrap()).collect();
        assert_eq!(ext, ["m4a", "mp3", "wav", "aac", "ogg", "opus", "amr", "flac", "webm"]);
        let lib = include_str!("lib.rs");
        assert!(lib.contains("dock::opened(handle, dock::opened_files(urls));"));
    }

    #[test]
    fn every_dock_line_says_its_action_s_words_in_title_case() {
        // REC-04: each line runs an action (its id) and reads as the menu bar's, ⌘K's and Record's menu, in Title Case.
        // Stop Voice Note is New voice note's stop, which has no words of its own in actions.json.
        let words = |id: &str, on: bool| crate::tray::tests::mac_title(&crate::tray::tests::action_words(id, on));
        let mut compared = std::collections::BTreeSet::new();
        for (recording, mic_note, can_record, hiding) in [(false, false, true, true), (true, true, true, false)] {
            for line in dock_lines(recording, mic_note, can_record, hiding, Off, false) {
                let lines = match line {
                    DockLine::Submenu { label, items } => {
                        assert_eq!(label, words("live.hideFromShares", false));
                        items
                    }
                    item => vec![item],
                };
                for line in lines {
                    let DockLine::Item { id, label } = line else { continue };
                    let action = id.strip_prefix("action:").expect("a Dock line runs an action");
                    if mic_note && action == "file.newVoiceNote" {
                        assert_eq!(label, "Stop Voice Note");
                        continue;
                    }
                    assert_eq!(label, words(action, false), "{id}");
                    compared.insert(action);
                }
            }
        }
        assert_eq!(
            compared.into_iter().collect::<Vec<_>>(),
            [
                "file.newRecording", "file.newVoiceNote", "live.hide15", "live.hide60", "live.hideUntilOff", "live.hideUntilQuit",
                "live.startAssist", "live.stopHiding", "live.stopRecording",
            ]
        );
    }
}
