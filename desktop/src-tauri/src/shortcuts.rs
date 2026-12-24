//! User-configurable global shortcuts. One plugin handler dispatches to actions; (un)registration happens only
//! from async contexts (never inside the handler). docs/research/desktop-tauri.md §4.2.

use std::collections::HashMap;
use std::sync::Mutex;

use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Manager};
use tauri_plugin_global_shortcut::{GlobalShortcutExt, Shortcut, ShortcutState};

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Action {
    ToggleCaptions,
    ToggleSaving,
    CopyLast2Min,
    Dictation,
    VoiceNote,
    /// Bookmark the current recording (B3).
    Mark,
    /// Record now (Phase 1C): the meeting on screen with both sides, else the people in the room (REC-02); again to stop.
    RecordNow,
    /// "Hide all EchoLedger windows" (v1.8.1, `privacy`): every EchoLedger window off the screen, again to bring them back.
    HideAll,
    /// "Capture screen now" (v1.8 P0.1): the running recording keeps the screen at its next sample; a flash confirms it.
    CaptureScreen,
    /// Live Translate (v1.3): Edit / Lock the overlay and hide it. Registered only while Live Translate runs (never
    /// in [`Action::ALL`]): a global Ctrl+Shift+T would otherwise take "reopen closed tab" from every browser.
    TranslateLock,
    TranslateHide,
    /// Screen help's Look at screen: registered only while screen help is on in a call (never in [`Action::ALL`]).
    LookAtScreen,
    /// The Call Assistant's Help me now: registered only while a session runs (never in [`Action::ALL`]).
    HelpNow,
    /// The captions or the card small by default (RD-1) at S, M or L: registered only while one of them is on the
    /// screen (never in [`Action::ALL`]; `overlay::floating`).
    SmallWindow,
    MediumWindow,
    LargeWindow,
}

impl Action {
    pub const ALL: [Action; 9] = [
        Action::RecordNow,
        Action::ToggleCaptions,
        Action::ToggleSaving,
        Action::CopyLast2Min,
        Action::Dictation,
        Action::VoiceNote,
        Action::Mark,
        Action::HideAll,
        Action::CaptureScreen,
    ];

    /// The Call Assistant's keys: chosen in Settings like the others ("Works during calls only"), held only during a call
    /// with screen help on (`register_live_only`), never with the always-held ones.
    pub const DURING_CALLS: [Action; 2] = [Action::HelpNow, Action::LookAtScreen];

    /// The window sizes' keys (RD-1): chosen in Settings like the others, held only while the captions or the card small
    /// by default are on the screen (`overlay::floating::follow_keys`), never with the always-held ones.
    pub const WINDOW_SIZES: [Action; 3] = [Action::SmallWindow, Action::MediumWindow, Action::LargeWindow];

    /// Every action Settings keeps keys for: the always-held ones, the call's and the window sizes'.
    pub fn chosen_in_settings() -> impl Iterator<Item = Action> {
        Action::ALL.into_iter().chain(Action::DURING_CALLS).chain(Action::WINDOW_SIZES)
    }

    /// Held only while its feature runs, never by [`register_all`].
    pub fn live_only(self) -> bool {
        matches!(
            self,
            Action::TranslateLock | Action::TranslateHide | Action::LookAtScreen | Action::HelpNow | Action::SmallWindow | Action::MediumWindow | Action::LargeWindow
        )
    }

    /// Defaults (Cmd on macOS). Copying uses Alt+Shift: Ctrl+Shift+C opens DevTools in every browser (B19). Record now
    /// is Ctrl / ⌘ + Alt + R (Phase 1C, chosen by the owner over Ctrl+Shift+R, the browsers' hard reload); on a Mac Safari
    /// uses ⌘⌥R to reload from the server, which Settings says next to it; it can be changed or cleared there. Hide all
    /// is Ctrl / ⌘ + Alt + Shift + P ("private"): three modifiers like Start / stop saving and Copy, so no browser, Office
    /// or system key uses it; not ⌘⌥H (Hide Others on a Mac, one slip from hiding every other app) and not Ctrl+Shift+H
    /// (Live Translate's Hide while it runs). Capture screen now is ⌃⌥⌘M on a Mac and Ctrl + Alt + Shift + M elsewhere
    /// ([`CAPTURE_KEYS`]; Ctrl / ⌘ + Alt + S before), clear of every other default here; it can be changed or cleared
    /// in Settings.
    /// Its name, as Settings › Keyboard shortcuts says it (`settingsRegistry.ts` SHORTCUT_ACTIONS).
    pub fn title(self) -> &'static str {
        match self {
            Action::RecordNow => "Record now",
            Action::ToggleCaptions => "Show or hide captions",
            Action::ToggleSaving => "Start or stop saving",
            Action::CopyLast2Min => "Copy the last 2 minutes",
            Action::Dictation => "Dictation",
            Action::VoiceNote => "Capture a voice note",
            Action::Mark => "Bookmark this moment",
            Action::HideAll => "Hide EchoLedger windows",
            Action::CaptureScreen => "Capture screen now",
            Action::TranslateLock => "Lock or move Live Translate",
            Action::TranslateHide => "Hide Live Translate",
            Action::LookAtScreen => "Look at screen",
            Action::HelpNow => "Help me now",
            Action::SmallWindow => "Small window",
            Action::MediumWindow => "Medium window",
            Action::LargeWindow => "Large window",
        }
    }

    pub fn default_accelerator(self) -> Option<&'static str> {
        match self {
            Action::ToggleCaptions => Some("CommandOrControl+Shift+Space"),
            Action::ToggleSaving => Some(STOP_KEYS),
            Action::CopyLast2Min => Some("CommandOrControl+Alt+Shift+C"),
            Action::Dictation => Some("CommandOrControl+Shift+D"),
            Action::VoiceNote => None,
            Action::Mark => Some("CommandOrControl+Shift+B"),
            Action::RecordNow => Some("CommandOrControl+Alt+R"),
            Action::HideAll => Some("CommandOrControl+Alt+Shift+P"),
            Action::CaptureScreen => Some(CAPTURE_KEYS),
            Action::TranslateLock => Some("CommandOrControl+Shift+T"),
            Action::TranslateHide => Some("CommandOrControl+Shift+H"),
            Action::LookAtScreen => Some(LOOK_KEYS),
            Action::HelpNow => Some(HELP_KEYS),
            Action::SmallWindow => Some("CommandOrControl+Alt+Shift+1"),
            Action::MediumWindow => Some("CommandOrControl+Alt+Shift+2"),
            Action::LargeWindow => Some("CommandOrControl+Alt+Shift+3"),
        }
    }
}

/// Stop and save from anywhere: ⌃⌥⌘R on a Mac, Ctrl + Alt + Shift + R elsewhere (as before there).
pub const STOP_KEYS: &str = if cfg!(target_os = "macos") { "Control+Alt+Super+R" } else { "CommandOrControl+Alt+Shift+R" };

/// Capture screen now: ⌃⌥⌘M on a Mac, Ctrl + Alt + Shift + M elsewhere (three modifiers, like Stop and save).
pub const CAPTURE_KEYS: &str = if cfg!(target_os = "macos") { "Control+Alt+Super+M" } else { "CommandOrControl+Alt+Shift+M" };

/// Help me now: ⌃⌥H on a Mac (not ⌥⌘H, Hide Others), Ctrl + Alt + H elsewhere.
pub const HELP_KEYS: &str = "Control+Alt+H";

/// Look at screen: ⌃⌥⌘L on a Mac, Ctrl + Alt + Shift + L elsewhere (three modifiers, clear of every other default).
pub const LOOK_KEYS: &str = if cfg!(target_os = "macos") { "Control+Alt+Super+L" } else { "CommandOrControl+Alt+Shift+L" };

/// What became of a live-only shortcut.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Held {
    /// Held, with its keys as people read them.
    Keys(String),
    /// The person cleared its keys in Settings.
    Cleared,
    /// Another action, an open app or the system has its keys.
    Taken,
}

impl Held {
    pub fn label(&self) -> Option<String> {
        match self {
            Held::Keys(label) => Some(label.clone()),
            Held::Cleared | Held::Taken => None,
        }
    }
}

/// The apps running now, by name (and on a Mac by bundle id too), for the clash check: from the system's list of
/// running apps on a Mac (no Screen Recording needed), from the windows' processes elsewhere.
fn running_apps(app: &AppHandle) -> Vec<String> {
    #[cfg(target_os = "macos")]
    {
        let _ = app;
        crate::audio::platform::macos::running_app_names()
    }
    #[cfg(not(target_os = "macos"))]
    {
        app.state::<crate::AppState>().screens.system().windows(None).into_iter().map(|w| w.facts.process).collect()
    }
}

/// Registers a shortcut held only while its feature runs (Help me now and Look at screen during a call).
pub fn register_live_only(app: &AppHandle, action: Action) -> Held {
    let map = app.state::<crate::AppState>().settings().shortcuts;
    if map.get(&action).is_some_and(|own| own.trim().is_empty()) {
        return Held::Cleared;
    }
    let Some(accelerator) = live_accelerator(&map, action, &running_apps(app)) else { return Held::Taken };
    let Ok(shortcut) = parse(&accelerator) else { return Held::Taken };
    let held = Held::Keys(label(&accelerator, cfg!(target_os = "macos")));
    if app.state::<Bindings>().0.lock().unwrap_or_else(|p| p.into_inner()).get(&action) == Some(&shortcut) {
        return held;
    }
    if app.global_shortcut().register(shortcut).is_err() {
        return Held::Taken;
    }
    app.state::<Bindings>().0.lock().unwrap_or_else(|p| p.into_inner()).insert(action, shortcut);
    held
}

/// Open apps' own shortcuts a live key would take from them (the clash check): the apps (by a word of their name) and
/// the keys. A JetBrains IDE's Call Hierarchy is ⌃⌥H on a Mac and Ctrl+Alt+H elsewhere; VS Code and Office don't use
/// Help me now's or Look at screen's keys.
pub const KNOWN_APP_KEYS: [(&[&str], &str); 1] = [(
    &["idea", "intellij", "pycharm", "webstorm", "phpstorm", "rider", "goland", "clion", "rubymine", "datagrip", "android studio", "studio64", "fleet"],
    "Control+Alt+H",
)];

/// The keys a live-only action is held with (pure): the person's own from Settings (empty: cleared), else its
/// default; none when another action of theirs has the same keys, or an open app uses them ([`KNOWN_APP_KEYS`]).
pub fn live_accelerator(map: &HashMap<Action, String>, action: Action, running_apps: &[String]) -> Option<String> {
    let accelerator = match map.get(&action) {
        Some(own) => own.trim().to_string(),
        None => action.default_accelerator()?.to_string(),
    };
    if accelerator.is_empty() {
        return None;
    }
    let keys = parse(&accelerator).ok()?;
    if map.iter().any(|(other, k)| *other != action && parse(k).is_ok_and(|o| o == keys)) {
        return None;
    }
    let running: Vec<String> = running_apps.iter().map(|a| a.to_lowercase()).collect();
    let app_uses = KNOWN_APP_KEYS.iter().any(|(apps, taken)| {
        parse(taken).is_ok_and(|t| t == keys) && running.iter().any(|r| apps.iter().any(|a| r.contains(a)))
    });
    (!app_uses).then_some(accelerator)
}

/// Lets go of a shortcut [`register_live_only`] holds: out of the table first, then unregistered with no lock held.
pub fn unregister_live_only(app: &AppHandle, action: Action) {
    for shortcut in app.state::<Bindings>().take(&[action]) {
        let _ = app.global_shortcut().unregister(shortcut);
    }
}

/// The shortcuts' version this build writes (`Settings::shortcuts_version`): the default keys that moved up to it have
/// been moved, once.
pub const SHORTCUTS_VERSION: u32 = 2;

/// Default keys that moved: from which version, the action, its default before and now.
pub const MOVED_KEYS: [(u32, Action, &str, &str); 2] = [
    (1, Action::ToggleSaving, "CommandOrControl+Alt+Shift+R", STOP_KEYS),
    (2, Action::CaptureScreen, "CommandOrControl+Alt+S", CAPTURE_KEYS),
];

/// Moves the default keys that moved after version `from` (pure): an action still on its old default takes the new
/// one; a key the person chose stays, and so does one whose new keys another action already has (both would fire).
/// Keys are compared as keys, however they are written ("Ctrl" or "Control", in any order).
pub fn move_defaults(keys: &mut HashMap<Action, String>, from: u32) {
    for (version, action, before, now) in MOVED_KEYS {
        if version <= from || same_keys(before, now) || !keys.get(&action).is_some_and(|k| same_keys(k, before)) {
            continue;
        }
        if keys.iter().any(|(other, k)| *other != action && same_keys(k, now)) {
            continue;
        }
        keys.insert(action, now.to_string());
    }
}

/// Whether two accelerators are the same keys (pure): parsed, as [`duplicates`] compares them; as written when one
/// does not parse.
pub fn same_keys(a: &str, b: &str) -> bool {
    match (parse(a), parse(b)) {
        (Ok(a), Ok(b)) => a == b,
        _ => a == b,
    }
}

pub fn default_map() -> HashMap<Action, String> {
    Action::chosen_in_settings().filter_map(|a| a.default_accelerator().map(|s| (a, s.to_string()))).collect()
}

/// Shortcuts added after the first version: a settings file from before one gets its default (a cleared one is kept
/// as an empty accelerator, so it stays cleared).
pub const ADDED_LATER: [Action; 8] = [
    Action::RecordNow,
    Action::HideAll,
    Action::CaptureScreen,
    Action::HelpNow,
    Action::LookAtScreen,
    Action::SmallWindow,
    Action::MediumWindow,
    Action::LargeWindow,
];

/// Why keys chosen in Settings for `action` are refused (pure): another EchoLedger action of the person's has the same
/// keys (the always-held ones and the call's alike). None for keys that are free, or none at all (cleared).
pub fn chosen_keys_problem(map: &HashMap<Action, String>, action: Action, accelerator: &str) -> Option<String> {
    if accelerator.trim().is_empty() {
        return None;
    }
    let keys = match parse(accelerator) {
        Ok(keys) => keys,
        Err(e) => return Some(e),
    };
    map.iter()
        .any(|(other, k)| *other != action && parse(k).is_ok_and(|o| o == keys))
        .then(|| "That shortcut is already used by another EchoLedger action.".to_string())
}

/// Parses an accelerator ("Ctrl+Shift+Space"); pure wrapper around the plugin's FromStr.
pub fn parse(accelerator: &str) -> Result<Shortcut, String> {
    accelerator.parse::<Shortcut>().map_err(|e| format!("Invalid shortcut \"{accelerator}\": {e:?}"))
}

/// An accelerator as a person reads it (pure): "⌥⇧⌘R" on a Mac (its modifiers in the Mac's order, ⌃⌥⇧⌘), "Ctrl + Alt +
/// Shift + R" elsewhere (as written).
pub fn label(accelerator: &str, macos: bool) -> String {
    let mut keys: Vec<String> = accelerator
        .split('+')
        .map(str::trim)
        .filter(|key| !key.is_empty())
        .map(|key| match key.to_ascii_lowercase().as_str() {
            "commandorcontrol" | "cmdorctrl" => if macos { "⌘" } else { "Ctrl" }.to_string(),
            "command" | "cmd" | "super" | "meta" => if macos { "⌘" } else { "Win" }.to_string(),
            "control" | "ctrl" => if macos { "⌃" } else { "Ctrl" }.to_string(),
            "alt" | "option" => if macos { "⌥" } else { "Alt" }.to_string(),
            "shift" => if macos { "⇧" } else { "Shift" }.to_string(),
            "comma" => ",".to_string(),
            _ => key.strip_prefix("Key").filter(|k| !k.is_empty()).unwrap_or(key).to_string(),
        })
        .collect();
    if !macos {
        return keys.join(" + ");
    }
    let rank = |key: &String| ["⌃", "⌥", "⇧", "⌘"].iter().position(|m| m == key).unwrap_or(4);
    keys.sort_by_key(rank);
    keys.concat()
}

/// Actions whose accelerators collide with another action (pure).
pub fn duplicates(map: &HashMap<Action, String>) -> Vec<Action> {
    let mut seen: HashMap<Shortcut, Action> = HashMap::new();
    let mut dupes = Vec::new();
    for action in Action::chosen_in_settings() {
        if let Some(Ok(shortcut)) = map.get(&action).map(|s| parse(s))
            && seen.insert(shortcut, action).is_some()
        {
            dupes.push(action);
        }
    }
    dupes
}

#[derive(Default)]
pub struct Bindings(pub Mutex<HashMap<Action, Shortcut>>);

impl Bindings {
    /// Takes these actions' shortcuts out of the table. The lock is let go when this returns: unregistering each one
    /// waits for the main thread, which looks the table up for every key press (`main_thread`).
    pub fn take(&self, actions: &[Action]) -> Vec<Shortcut> {
        let mut table = self.0.lock().unwrap_or_else(|p| p.into_inner());
        actions.iter().filter_map(|action| table.remove(action)).collect()
    }

    /// Takes every shortcut out of the table, as [`Bindings::take`].
    pub fn take_all(&self) -> Vec<Shortcut> {
        std::mem::take(&mut *self.0.lock().unwrap_or_else(|p| p.into_inner())).into_values().collect()
    }
}

pub fn plugin() -> tauri::plugin::TauriPlugin<tauri::Wry> {
    tauri_plugin_global_shortcut::Builder::new()
        .with_handler(|app, shortcut, event| {
            let action = app.state::<Bindings>().0.lock().unwrap().iter().find(|(_, s)| *s == shortcut).map(|(a, _)| *a);
            let Some(action) = action else { return };
            let state = event.state();
            let handle = app.app_handle().clone();
            tauri::async_runtime::spawn(async move {
                crate::actions::on_shortcut(handle, action, state == ShortcutState::Pressed).await;
            });
        })
        .build()
}

/// Registers every configured shortcut. Returns (action, error) for shortcuts taken by other apps.
pub fn register_all(app: &AppHandle, map: &HashMap<Action, String>) -> Vec<(Action, String)> {
    let gs = app.global_shortcut();
    // Every shortcut EchoLedger holds goes first, one at a time and with no lock held: the plugin's `unregister_all`
    // keeps its own table locked while it waits for the main thread, which takes that table for every key press.
    for shortcut in app.state::<Bindings>().take_all() {
        let _ = gs.unregister(shortcut);
    }
    let mut errors = Vec::new();
    let mut bound = HashMap::new();
    for action in Action::ALL {
        let Some(accelerator) = map.get(&action) else { continue };
        if accelerator.trim().is_empty() {
            continue;
        }
        match parse(accelerator).and_then(|s| gs.register(s).map(|_| s).map_err(|e| format!("{}: {e}", label(accelerator, cfg!(target_os = "macos"))))) {
            Ok(shortcut) => {
                bound.insert(action, shortcut);
            }
            Err(e) => errors.push((action, e)),
        }
    }
    let dictation = bound.contains_key(&Action::Dictation);
    *app.state::<Bindings>().0.lock().unwrap() = bound;
    crate::lifecycle::keep_dictation_warm(app, dictation);
    errors
}

/// Rebinds one action: registers the new accelerator before dropping the old one (old survives failures).
pub fn rebind(app: &AppHandle, action: Action, accelerator: &str) -> Result<(), String> {
    if let Some(problem) = chosen_keys_problem(&app.state::<crate::AppState>().settings().shortcuts, action, accelerator) {
        return Err(problem);
    }
    // The call's keys are only kept here; held during a call, they are let go now and held again with the new keys
    // once they are saved (`commands::set_shortcut`).
    if action.live_only() {
        unregister_live_only(app, action);
        return Ok(());
    }
    let gs = app.global_shortcut();
    let old = app.state::<Bindings>().0.lock().unwrap().get(&action).copied();
    if accelerator.trim().is_empty() {
        if let Some(o) = old {
            let _ = gs.unregister(o);
        }
        app.state::<Bindings>().0.lock().unwrap().remove(&action);
        if action == Action::Dictation {
            crate::lifecycle::keep_dictation_warm(app, false);
        }
        return Ok(());
    }
    let new = parse(accelerator)?;
    if old == Some(new) {
        return Ok(());
    }
    if app.state::<Bindings>().0.lock().unwrap().iter().any(|(a, s)| *a != action && *s == new) {
        return Err("That shortcut is already used by another EchoLedger action.".into());
    }
    gs.register(new).map_err(|e| format!("Could not register {} (maybe used by another app): {e}", label(accelerator, cfg!(target_os = "macos"))))?;
    if let Some(o) = old {
        let _ = gs.unregister(o);
    }
    app.state::<Bindings>().0.lock().unwrap().insert(action, new);
    if action == Action::Dictation {
        crate::lifecycle::keep_dictation_warm(app, true);
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn record_now_is_ctrl_alt_r_and_clashes_with_no_other_action() {
        let map = default_map();
        assert_eq!(map[&Action::RecordNow], "CommandOrControl+Alt+R");
        assert!(duplicates(&map).is_empty(), "{:?}", duplicates(&map));
        let saving = parse(&map[&Action::ToggleSaving]).unwrap();
        assert_ne!(parse(&map[&Action::RecordNow]).unwrap(), saving, "Start / stop saving keeps its Alt");
        for live_only in [Action::TranslateLock, Action::TranslateHide] {
            assert_ne!(parse(live_only.default_accelerator().unwrap()).unwrap(), parse(&map[&Action::RecordNow]).unwrap());
        }
        assert_eq!(label(&map[&Action::RecordNow], true), "⌥⌘R");
        assert_eq!(label(&map[&Action::RecordNow], false), "Ctrl + Alt + R");
    }

    #[test]
    fn shortcuts_leave_the_table_before_they_are_unregistered() {
        // Unregistering waits for the main thread, and a key press there reads the table: it must be free by then.
        let bindings = Bindings::default();
        let [edit, hide, mark] = ["CommandOrControl+Shift+T", "CommandOrControl+Shift+H", "CommandOrControl+Alt+M"].map(|a| parse(a).unwrap());
        bindings.0.lock().unwrap().extend([(Action::TranslateLock, edit), (Action::TranslateHide, hide), (Action::Mark, mark)]);
        let mut taken = bindings.take(&[Action::TranslateLock, Action::TranslateHide, Action::Dictation]);
        taken.sort_by_key(|s| s.id());
        let mut wanted = vec![edit, hide];
        wanted.sort_by_key(|s| s.id());
        assert_eq!(taken, wanted, "only Live Translate's keys, and nothing for an action that has none");
        assert!(bindings.0.try_lock().is_ok(), "the table is free while they are unregistered");
        assert_eq!(bindings.0.lock().unwrap().get(&Action::Mark), Some(&mark), "the others stay");
        assert_eq!(bindings.take_all(), vec![mark]);
        assert!(bindings.0.try_lock().is_ok_and(|t| t.is_empty()));
        // Every unregister goes through `take`: never the plugin's `unregister_all` (it holds its table while it waits).
        let source = include_str!("shortcuts.rs").split("#[cfg(test)]").next().unwrap().to_string() + include_str!("translate/mod.rs");
        assert!(!source.contains(".unregister_all("));
    }

    #[test]
    fn help_now_and_look_at_screen_clash_with_no_editor_office_or_action_default() {
        assert_eq!(Action::HelpNow.default_accelerator(), Some("Control+Alt+H"));
        assert_eq!(label("Control+Alt+H", true), "⌃⌥H");
        assert_eq!(label("Control+Alt+H", false), "Ctrl + Alt + H");
        for action in [Action::HelpNow, Action::LookAtScreen] {
            let keys = parse(action.default_accelerator().unwrap()).unwrap();
            assert!(!Action::ALL.contains(&action), "live only: never in Settings' always-held list");
            let _ = keys;
            for other in Action::ALL.iter().chain(&[Action::TranslateLock, Action::TranslateHide]) {
                assert_ne!(Some(keys), other.default_accelerator().map(|k| parse(k).unwrap()), "{action:?} and {other:?}");
            }
        }
        // The person's own keys win, unless they clash with another action of theirs.
        let none: Vec<String> = Vec::new();
        let mut map = default_map();
        map.insert(Action::HelpNow, "Control+Alt+J".into());
        assert_eq!(live_accelerator(&map, Action::HelpNow, &none), Some("Control+Alt+J".to_string()));
        map.insert(Action::HelpNow, map[&Action::Mark].clone());
        assert_eq!(live_accelerator(&map, Action::HelpNow, &none), None, "the same keys as Bookmark: not held");
        map.insert(Action::HelpNow, String::new());
        assert_eq!(live_accelerator(&map, Action::HelpNow, &none), None, "cleared: not held");
        assert_eq!(live_accelerator(&default_map(), Action::LookAtScreen, &none), Some(LOOK_KEYS.to_string()));
        assert_eq!(live_accelerator(&default_map(), Action::HelpNow, &none), Some("Control+Alt+H".to_string()));
        // The clash check: an open app that uses the same keys (a JetBrains IDE's Call Hierarchy is ⌃⌥H / Ctrl+Alt+H) keeps
        // them; Help me now isn't held then (Settings can give it others). VS Code and Office don't use them.
        assert_eq!(live_accelerator(&default_map(), Action::HelpNow, &["PhpStorm".to_string()]), None);
        assert_eq!(live_accelerator(&default_map(), Action::HelpNow, &["Code".to_string(), "Microsoft Word".to_string(), "WINWORD".to_string()]), Some("Control+Alt+H".to_string()));
        assert_eq!(live_accelerator(&default_map(), Action::LookAtScreen, &["PhpStorm".to_string()]), Some(LOOK_KEYS.to_string()));
        // A Mac lists running apps by bundle id too (no Screen Recording needed).
        assert_eq!(live_accelerator(&default_map(), Action::HelpNow, &["com.jetbrains.intellij".to_string()]), None);
        assert_eq!(Held::Keys("⌃⌥H".into()).label().as_deref(), Some("⌃⌥H"));
        assert_eq!(Held::Taken.label(), None);
        assert_eq!(Held::Cleared.label(), None);
    }

    #[test]
    fn keys_chosen_in_settings_for_the_call_are_the_ones_held_during_it() {
        // Settings' rows for Help me now and Look at screen: the keys chosen there are what the call holds.
        let mut map = default_map();
        assert_eq!(map[&Action::HelpNow], HELP_KEYS);
        assert_eq!(map[&Action::LookAtScreen], LOOK_KEYS);
        for action in Action::DURING_CALLS {
            assert!(action.live_only() && !Action::ALL.contains(&action));
            assert!(ADDED_LATER.contains(&action), "a settings file from before gets its keys");
            assert_eq!(chosen_keys_problem(&map, action, "Control+Alt+J"), None);
            map.insert(action, "Control+Alt+J".into());
            assert_eq!(live_accelerator(&map, action, &[]).as_deref(), Some("Control+Alt+J"), "{action:?}");
            map.insert(action, action.default_accelerator().unwrap().into());
        }
        // The same conflict check as the other rows: another action's keys are refused, both ways.
        assert!(chosen_keys_problem(&map, Action::HelpNow, &map[&Action::Mark].clone()).is_some());
        assert!(chosen_keys_problem(&map, Action::Mark, HELP_KEYS).is_some(), "an always-held action can't take the call's keys");
        assert!(chosen_keys_problem(&map, Action::HelpNow, "").is_none(), "cleared");
        assert!(duplicates(&default_map()).is_empty());
        map.insert(Action::LookAtScreen, HELP_KEYS.into());
        assert_eq!(duplicates(&map), vec![Action::LookAtScreen]);
    }

    #[test]
    fn hide_all_has_a_default_that_clashes_with_nothing() {
        let map = default_map();
        let hide = parse(&map[&Action::HideAll]).unwrap();
        assert!(duplicates(&map).is_empty());
        // Not Hide Others on a Mac, nor Live Translate's keys, nor any other action.
        assert_ne!(hide, parse("CommandOrControl+Alt+H").unwrap());
        for live_only in [Action::TranslateLock, Action::TranslateHide] {
            assert_ne!(hide, parse(live_only.default_accelerator().unwrap()).unwrap());
        }
        assert!(ADDED_LATER.contains(&Action::HideAll), "a settings file from before gets it");
        assert_eq!(label(&map[&Action::HideAll], true), "⌥⇧⌘P");
        // The conflict check: the same keys as another action are a duplicate.
        let mut clash = map.clone();
        clash.insert(Action::HideAll, map[&Action::Mark].clone());
        assert_eq!(duplicates(&clash), vec![Action::HideAll]);
    }

    #[test]
    fn a_mac_label_gives_its_modifiers_in_the_mac_s_order_whatever_the_accelerator_s() {
        // ⌃⌥⇧⌘ then the key, as the Mac's own menus and Settings (`prettyShortcut`) write them.
        assert_eq!(label("Super+Alt+Control+M", true), "⌃⌥⌘M");
        assert_eq!(label("Super+Shift+Alt+Control+K", true), "⌃⌥⇧⌘K");
        assert_eq!(label("CommandOrControl+Shift+Space", true), "⇧⌘Space");
        assert_eq!(label("Shift+Control+K", true), "⌃⇧K");
        // Elsewhere the accelerator's own order, in words.
        assert_eq!(label("CommandOrControl+Alt+Shift+M", false), "Ctrl + Alt + Shift + M");
    }

    #[test]
    fn capture_screen_now_is_ctrl_alt_cmd_m_on_a_mac_ctrl_alt_shift_m_elsewhere_and_clashes_with_nothing() {
        // The plan's keys (PILL-04): ⌃⌥⌘M on a Mac, Ctrl + Alt + Shift + M elsewhere; three modifiers like Stop and save.
        let map = default_map();
        let capture = if cfg!(target_os = "macos") { "Control+Alt+Super+M" } else { "CommandOrControl+Alt+Shift+M" };
        assert_eq!(map[&Action::CaptureScreen], capture);
        assert!(duplicates(&map).is_empty(), "{:?}", duplicates(&map));
        assert!(ADDED_LATER.contains(&Action::CaptureScreen), "a settings file from before gets it");
        for keys in ["Control+Alt+Super+M", "CommandOrControl+Alt+Shift+M"] {
            parse(keys).unwrap();
            for live_only in [Action::TranslateLock, Action::TranslateHide] {
                assert_ne!(parse(live_only.default_accelerator().unwrap()).unwrap(), parse(keys).unwrap());
            }
        }
        assert_eq!(label("Control+Alt+Super+M", true), "⌃⌥⌘M");
        assert_eq!(label("CommandOrControl+Alt+Shift+M", false), "Ctrl + Alt + Shift + M");
        assert_eq!(serde_json::to_value(Action::CaptureScreen).unwrap(), "capture_screen");
        // Its old default moves once, from the version before this one.
        assert!(MOVED_KEYS.contains(&(2, Action::CaptureScreen, "CommandOrControl+Alt+S", capture)));
        assert_eq!(SHORTCUTS_VERSION, 2);
        let mut keys = map.clone();
        keys.insert(Action::CaptureScreen, "CommandOrControl+Alt+S".into());
        move_defaults(&mut keys, 1);
        assert_eq!(keys[&Action::CaptureScreen], capture);
        let mut moved_already = map.clone();
        moved_already.insert(Action::CaptureScreen, "CommandOrControl+Alt+S".into());
        move_defaults(&mut moved_already, 2);
        assert_eq!(moved_already[&Action::CaptureScreen], "CommandOrControl+Alt+S", "set back after the move: the person's own");
    }

    #[test]
    fn a_default_never_moves_onto_keys_another_action_has_however_they_are_written() {
        // The same keys written another way ("Ctrl" for "Control", "Cmd" for "Super", in another order) are the same keys.
        let capture = MOVED_KEYS.iter().find(|m| m.1 == Action::CaptureScreen).unwrap().3;
        let written_otherwise = if cfg!(target_os = "macos") { "Super+Ctrl+Alt+M" } else { "Shift+Alt+CmdOrCtrl+M" };
        assert_eq!(parse(written_otherwise).unwrap(), parse(capture).unwrap());
        let mut keys = default_map();
        keys.insert(Action::CaptureScreen, "CommandOrControl+Alt+S".into());
        keys.insert(Action::Mark, written_otherwise.into());
        move_defaults(&mut keys, 1);
        assert_eq!(keys[&Action::CaptureScreen], "CommandOrControl+Alt+S", "left as it was: both would fire");
        // Still on its old default written another way: it moves.
        let mut keys = default_map();
        keys.insert(Action::CaptureScreen, "Alt+CmdOrCtrl+S".into());
        move_defaults(&mut keys, 1);
        assert_eq!(keys[&Action::CaptureScreen], capture);
    }
}
