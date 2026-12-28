//! A menu of the page's own, drawn by the system (DES-02, PLAN_V2_1_POLISH 3b): on a Mac, Record's menu is a native menu,
//! as every Mac app's button menus are. The page gives its items, each with the action id it sends (UX-21,
//! v2/actions/actions.json), and where to open it; the system draws it, with its own keys, ticks and greyed items. A
//! pick reaches the menus' handler (tray.rs, Tauri hands it every menu's events), which tells the main window the action
//! id (`menu:action`); the page's registry runs it. Every item the system draws for the page (here and the menu bar,
//! app_menu.rs) has its id from [`item_id`] and is read back by [`parse_item_id`]: one form everywhere,
//! `action:<id>[@<target>][=<value>][~<n>]`. `@<target>` is what it acts on when that isn't the selection; `=<value>` a
//! sub-menu's choice; `~<n>` the number of the right-click menu it came from (UX-22, v2/actions/popup.ts), read off the
//! end first: such a pick belongs to that menu alone. A pick with no number (Record's menu, the menu bar, the tree's
//! project menu) goes to the registry.

use serde::Deserialize;
use tauri::menu::{CheckMenuItem, IsMenuItem, Menu, MenuItem, PredefinedMenuItem, Submenu};
use tauri::{AppHandle, LogicalPosition, Manager, Window, Wry};

/// What a native item's id starts with: the rest is the action id.
pub const PREFIX: &str = "action:";
/// The event the main window hears with the pick (the item's id without its prefix).
pub const EVENT: &str = "menu:action";
/// Before what an action acts on, when that isn't the selection ("action:project.rename@p1").
pub const TARGET: char = '@';
/// Before a sub-menu choice's value ("action:view.sortBy=newest").
pub const VALUE: char = '=';
/// Before the number of the context menu an item is in ("action:recording.pin~4"): its picks are that menu's only.
pub const MENU: char = '~';

/// Words for a menu the system draws (muda): its "&" written "&&". The system takes a lone "&" for a mnemonic marker
/// (a Mac drops it, Windows underlines the next letter), so "Calls & Meetings" would show "Calls  Meetings"; "&&" draws
/// one "&". The page writes its menus' words so itself (v2/actions/registry.ts nativeWords: Record's menu, right-click
/// menus, the menu bar); the core's own menus (the menu bar icon's and the tray's, the Dock's) go through this.
pub fn menu_words(words: &str) -> String {
    words.replace('&', "&&")
}

/// What the system shows for a label it is given (muda's own reading, its macOS `strip_mnemonic`; Windows hides the
/// marker the same way): "&&" one "&", a lone "&" nothing. A Mac's popup measures its lines with it (`mac::size`).
#[cfg(any(target_os = "macos", test))]
pub fn shown(label: &str) -> String {
    let mut out = String::with_capacity(label.len());
    let mut chars = label.chars().peekable();
    while let Some(c) = chars.next() {
        match c {
            '&' if chars.peek() == Some(&'&') => {
                chars.next();
                out.push('&');
            }
            '&' => {}
            c => out.push(c),
        }
    }
    out
}

/// One line of the menu, as the page sends it.
#[derive(Debug, Clone, Deserialize, PartialEq)]
#[serde(rename_all = "camelCase")]
pub struct NativeItem {
    /// The action it sends (none: a line between groups, or with a label a greyed title line, "3 recordings").
    pub action: Option<String>,
    #[serde(default)]
    pub label: String,
    /// Tauri's accelerator ("CmdOrCtrl+Shift+N"), shown at the end of the line.
    pub accelerator: Option<String>,
    #[serde(default = "yes")]
    pub enabled: bool,
    /// A tick (a check item); none: a plain item.
    pub checked: Option<bool>,
    /// What it acts on, when that isn't the selection (the project right-clicked in the panel's tree).
    #[serde(default)]
    pub target: Option<String>,
    /// A sub-menu's choice (a label, a project, a format, UX-22): sent with its action as `<action>=<value>`.
    #[serde(default)]
    pub value: Option<String>,
    /// A sub-menu's items (one level, 3b).
    #[serde(default)]
    pub items: Option<Vec<NativeItem>>,
}

fn yes() -> bool {
    true
}

/// What an item sends when picked: its action, what it acts on, the choice it was picked with, the context menu it is in.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct Pick<'a> {
    pub action: &'a str,
    pub target: Option<&'a str>,
    pub value: Option<&'a str>,
    pub menu: Option<u64>,
}

impl<'a> Pick<'a> {
    /// A plain action's pick.
    pub fn of(action: &'a str) -> Self {
        Pick { action, ..Pick::default() }
    }
}

/// A pick read back from an item's id, its target and value decoded.
#[derive(Debug, Clone, Default, PartialEq, Eq)]
pub struct Picked {
    pub action: String,
    pub target: Option<String>,
    pub value: Option<String>,
    pub menu: Option<u64>,
}

/// An action id ("view.sortBy"): words of letters and digits joined by dots, its group first.
fn is_action(action: &str) -> bool {
    action.contains('.') && action.split('.').all(|w| !w.is_empty() && w.chars().all(|c| c.is_ascii_alphanumeric()))
}

/// The form's own characters inside a target or a value, percent-encoded (pure): "%", "=", "@" and "~". Targets and
/// values are ids we build (a project's, a label's, a sort key), but one could still hold them, or end in "~12".
const ESCAPES: [(char, &str); 4] = [('%', "%25"), ('=', "%3D"), ('@', "%40"), ('~', "%7E")];

fn encode(part: &str) -> String {
    let mut out = String::with_capacity(part.len());
    for c in part.chars() {
        match ESCAPES.iter().find(|(raw, _)| *raw == c) {
            Some((_, code)) => out.push_str(code),
            None => out.push(c),
        }
    }
    out
}

/// A target or value as written in an id, decoded (pure); none when it holds a separator, an empty part or a "%" that
/// isn't one of [`ESCAPES`].
fn decode(raw: &str) -> Option<String> {
    if raw.is_empty() || raw.contains([TARGET, VALUE, MENU]) {
        return None;
    }
    let mut out = String::with_capacity(raw.len());
    let mut rest = raw;
    while let Some(at) = rest.find('%') {
        out.push_str(&rest[..at]);
        let code = rest.get(at..at + 3)?;
        out.push(ESCAPES.iter().find(|(_, c)| c.eq_ignore_ascii_case(code))?.0);
        rest = &rest[at + 3..];
    }
    out.push_str(rest);
    Some(out)
}

/// The id of one of our items (pure), the one form every menu the system draws uses (the menu bar, the page's menus):
/// `action:<id>[@<target>][=<value>][~<n>]`: a plain action, on a thing, a choice, in context menu n; the form's own
/// characters inside a target or value percent-encoded. None when the action isn't an action id or a target or value
/// is empty: that item isn't drawn.
pub fn item_id(pick: &Pick<'_>) -> Option<String> {
    let Pick { action, target, value, menu } = *pick;
    if !is_action(action) || target.is_some_and(str::is_empty) || value.is_some_and(str::is_empty) {
        return None;
    }
    let mut id = format!("{PREFIX}{action}");
    if let Some(target) = target {
        id.push(TARGET);
        id.push_str(&encode(target));
    }
    if let Some(value) = value {
        id.push(VALUE);
        id.push_str(&encode(value));
    }
    if let Some(menu) = menu {
        id.push(MENU);
        id.push_str(&menu.to_string());
    }
    Some(id)
}

/// What an item's id says (pure), the other half of [`item_id`]; none when it isn't one of ours (Settings…, Quit, the
/// tray's own) or isn't well formed. The page reads the same form (v2/actions/menuState.ts, parsePick).
pub fn parse_item_id(id: &str) -> Option<Picked> {
    let rest = id.strip_prefix(PREFIX)?;
    // The menu's number comes off first, then the value, then the target.
    let (rest, menu) = match rest.rsplit_once(MENU) {
        Some((rest, n)) if !n.is_empty() && n.bytes().all(|b| b.is_ascii_digit()) => (rest, Some(n.parse().ok()?)),
        Some(_) => return None,
        None => (rest, None),
    };
    let (head, value) = match rest.split_once(VALUE) {
        Some((head, value)) => (head, Some(value)),
        None => (rest, None),
    };
    let (action, target) = match head.split_once(TARGET) {
        Some((action, target)) => (action, Some(target)),
        None => (head, None),
    };
    if !is_action(action) {
        return None;
    }
    let target = match target {
        Some(raw) => Some(decode(raw)?),
        None => None,
    };
    let value = match value {
        Some(raw) => Some(decode(raw)?),
        None => None,
    };
    Some(Picked { action: action.to_string(), target, value, menu })
}

/// The pick a picked item sends the page (its id without the prefix: "view.sortBy=newest"), or none when the item is
/// not one of ours (pure).
pub fn picked_action(id: &str) -> Option<&str> {
    parse_item_id(id).map(|_| &id[PREFIX.len()..])
}

/// The live items that open something in the main window; every other `live.*` acts outside it (the recording, the
/// floating windows, hiding from shares), as every `window.*` does.
const LIVE_IN_MAIN: [&str; 3] = ["live.startAssist", "live.practice", "live.pastReports"];

/// A pick that acts outside the main window (pure): Hide from Screen Shares and its times, Stop Hiding, Hide Live Words
/// Now, the recording's and the captions' toggles, the floating windows (Window › Show Recording Pill…).
pub fn acts_outside_main(action: &str) -> bool {
    action.starts_with("window.") || (action.starts_with("live.") && !LIVE_IN_MAIN.contains(&action))
}

/// The menu bar's commands the core answers itself, with or without the main window's page, as the tray does: the
/// recording's, the captions', the pill's, Auto-record, hiding from screen shares (Hide from Screen Shares is its
/// times' sub-menu), and the person's Hide EchoLedger Windows and Show EchoLedger Windows. The page enables them by
/// their conditions alone (v2/actions/menuBar.ts CORE_RUNS, the same list).
pub const CORE_RUNS: [&str; 27] = [
    "file.newRecording",
    "file.newVoiceNote",
    "live.startAssist",
    "live.assistCard",
    "live.stopAssist",
    "live.openAssistant",
    "live.practice",
    "live.stopRecording",
    "live.pauseRecording",
    "live.captureScreen",
    "live.captions",
    "live.autoRecord",
    "live.hideFromShares",
    "live.hide15",
    "live.hide60",
    "live.hideUntilQuit",
    "live.hideUntilOff",
    "live.stopHiding",
    "live.hideWindowsNow",
    "live.showWindows",
    "window.pill",
    "window.assistCard",
    "live.showInShares",
    "live.shareMain",
    "live.sharePill",
    "live.shareCaptions",
    "live.shareCard",
];

/// Hide from Screen Shares ›, one set in every menu (the menu bar's from actions.json, the same words; the menu bar
/// icon's and the Dock's from here): each line's action, its item id, Windows' words and a Mac's. "Until tomorrow" and
/// "Custom…" are Settings' only.
pub const HIDE_FROM_SHARES: [(&str, &str, &str, &str); 4] = [
    ("live.hide15", "action:live.hide15", "For 15 minutes", "For 15 Minutes"),
    ("live.hide60", "action:live.hide60", "For 1 hour", "For 1 Hour"),
    ("live.hideUntilQuit", "action:live.hideUntilQuit", "Until I quit", "Until I Quit"),
    ("live.hideUntilOff", "action:live.hideUntilOff", "Until I turn it off", "Until I Turn It Off"),
];
/// Its last line, while the main window is hidden from screen shares.
pub const STOP_HIDING: (&str, &str, &str, &str) = ("live.stopHiding", "action:live.stopHiding", "Stop hiding", "Stop Hiding");
/// Its title: Windows', a Mac's.
pub const HIDE_FROM_SHARES_TITLE: (&str, &str) = ("Hide from screen shares", "Hide from Screen Shares");

/// One line of the set: an item (its id, its words), or the line before Stop Hiding.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum HideLine {
    Item { id: &'static str, label: &'static str },
    Separator,
}

/// The set for the moment (pure), in the platform's words: the four times, and while hidden a line and Stop Hiding.
pub fn hide_from_shares(hiding: bool, macos: bool) -> Vec<HideLine> {
    let words = |(_, id, win, mac): (&'static str, &'static str, &'static str, &'static str)| HideLine::Item { id, label: if macos { mac } else { win } };
    let mut lines: Vec<HideLine> = HIDE_FROM_SHARES.into_iter().map(words).collect();
    if hiding {
        lines.push(HideLine::Separator);
        lines.push(words(STOP_HIDING));
    }
    lines
}

/// What the core does for one of [`CORE_RUNS`].
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum CoreStep {
    /// Records now, as the tray's Record Now (a meeting or call on screen with both sides, else the people in the room).
    NewRecording,
    /// A voice note into the microphone, or its stop.
    NewVoiceNote,
    /// Start Call Assistant… (the Jump List's Call Assistant): the running session's card, opened up; a start on the call
    /// being recorded (Get Help on This Call); else the main window on Live, opened quietly (what keeps it off still
    /// does), as an in-window command is.
    Assistant,
    /// The Jump List's Call Assistant: the running session's card, else the window's assistant page. It never starts a
    /// session (a start from the taskbar would be one click away from a call nobody chose).
    AssistantPage,
    /// Practice an Interview…: the window's assistant page with its practice open.
    Practice,
    /// Show in Screen Shares › one of the four windows (V23-11, `ca_privacy_v2`): its own switch flipped, the same
    /// state as the window's toggle, Settings' row and the tray's.
    ToggleShare(crate::privacy::share::Pinned),
    /// Show or Hide Assistant Card (`assist::stop::toggle_card`).
    AssistantCard,
    /// Stop Call Assistant, End Practice or Stop Waiting (`assist::stop::stop`).
    StopAssistant,
    StopRecording,
    TogglePause,
    /// Live › Capture screen now: as the pill's Capture screen now and its shortcut (MOM-01).
    CaptureScreen,
    ToggleCaptions,
    ToggleAutoRecord,
    /// The main window hidden from screen shares for a time (`privacy::hide_main`, as the tray's times).
    HideFromShares(crate::privacy::share::HideFor),
    /// In screen shares again (`privacy::show_main_in_shares`, the tray's Show Now).
    StopHiding,
    /// Every EchoLedger window off the screen at once (the person's hide, as the shortcut and the tray's).
    HideWindows,
    /// The person's hide undone, and nothing else (a share's hide or a hide from shares stays).
    ShowWindows,
    TogglePill,
}

/// The core's step for a pick (pure); none for what only the page can do.
pub fn core_step(action: &str) -> Option<CoreStep> {
    use crate::privacy::share::HideFor;
    Some(match action {
        "file.newRecording" => CoreStep::NewRecording,
        "file.newVoiceNote" => CoreStep::NewVoiceNote,
        "live.startAssist" => CoreStep::Assistant,
        "live.openAssistant" => CoreStep::AssistantPage,
        "live.practice" => CoreStep::Practice,
        "live.shareMain" => CoreStep::ToggleShare(crate::privacy::share::Pinned::Main),
        "live.sharePill" => CoreStep::ToggleShare(crate::privacy::share::Pinned::Pill),
        "live.shareCaptions" => CoreStep::ToggleShare(crate::privacy::share::Pinned::Captions),
        "live.shareCard" => CoreStep::ToggleShare(crate::privacy::share::Pinned::Card),
        "live.assistCard" | "window.assistCard" => CoreStep::AssistantCard,
        "live.stopAssist" => CoreStep::StopAssistant,
        "live.stopRecording" => CoreStep::StopRecording,
        "live.pauseRecording" => CoreStep::TogglePause,
        "live.captureScreen" => CoreStep::CaptureScreen,
        "live.captions" => CoreStep::ToggleCaptions,
        "live.autoRecord" => CoreStep::ToggleAutoRecord,
        "live.hide15" => CoreStep::HideFromShares(HideFor::Minutes15),
        "live.hide60" => CoreStep::HideFromShares(HideFor::Hour1),
        "live.hideUntilQuit" => CoreStep::HideFromShares(HideFor::UntilQuit),
        "live.hideUntilOff" => CoreStep::HideFromShares(HideFor::UntilOff),
        "live.stopHiding" => CoreStep::StopHiding,
        "live.hideWindowsNow" => CoreStep::HideWindows,
        "live.showWindows" => CoreStep::ShowWindows,
        "window.pill" => CoreStep::TogglePill,
        _ => return None,
    })
}

/// Show in Screen Shares › one window's action (pure): the menu bar's, the tray's and the pill's pick, one per window.
pub fn share_action(which: crate::privacy::share::Pinned) -> &'static str {
    use crate::privacy::share::Pinned;
    match which {
        Pinned::Main => "live.shareMain",
        Pinned::Pill => "live.sharePill",
        Pinned::Captions => "live.shareCaptions",
        Pinned::Card => "live.shareCard",
        // In no menu: the window has its switch in itself alone.
        Pinned::Call => "",
    }
}

/// What an assistant command does now.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum AssistantDoes {
    /// The running session's card comes on the screen, opened up.
    ShowCard,
    /// The assistant starts on the call being recorded (Get Help on This Call).
    StartOnCall,
    /// The main window opens quietly on the assistant's page, with this part of it ("practice").
    OpenPage(Option<&'static str>),
}

/// What [`CoreStep::Assistant`], [`CoreStep::AssistantPage`] and [`CoreStep::Practice`] do (pure): `session`, one runs on
/// this computer; `call`, a call is being recorded that the assistant may help on. Only Start Call Assistant… (Get Help
/// on This Call) starts a session; Practice opens its page even while one runs.
pub fn assistant_does(step: CoreStep, session: bool, call: bool) -> AssistantDoes {
    match step {
        CoreStep::Practice => AssistantDoes::OpenPage(Some("practice")),
        _ if session => AssistantDoes::ShowCard,
        CoreStep::Assistant if call => AssistantDoes::StartOnCall,
        _ => AssistantDoes::OpenPage(None),
    }
}

/// Runs a core step, as the tray's menu does.
async fn run_core(app: &AppHandle, step: CoreStep) -> crate::error::AppResult<()> {
    let state = app.state::<crate::AppState>();
    match step {
        // One runs (the Jump List can't grey Record now): its pill comes back, hidden or not.
        CoreStep::NewRecording if state.capture.is_recording() => {
            crate::actions::set_pill_hidden(app, false);
            Ok(())
        }
        CoreStep::NewRecording => crate::actions::record_now(app).await,
        CoreStep::NewVoiceNote => crate::actions::toggle_mic_note(app).await,
        CoreStep::Assistant | CoreStep::AssistantPage | CoreStep::Practice => {
            let session = state.assist.session_id().is_some();
            let call = !session && crate::assist::stop::now(app) == crate::assist::stop::Assistant::Call;
            let done = match assistant_does(step, session, call) {
                AssistantDoes::ShowCard => {
                    crate::assist::live::show_card(app);
                    Ok(())
                }
                AssistantDoes::StartOnCall => crate::assist::live::open_for_call(app).await,
                AssistantDoes::OpenPage(section) => {
                    crate::lifecycle::show_main_quietly(app);
                    let payload = crate::commands::NavigatePayload {
                        view: "coach".into(),
                        pending_id: None,
                        rename: false,
                        recording_id: None,
                        link: None,
                        section: section.map(str::to_string),
                    };
                    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
                    Ok(())
                }
            };
            crate::assist::stop::refresh(app);
            done
        }
        CoreStep::ToggleShare(which) => {
            let shown = crate::privacy::choice_now(app).shown(which);
            crate::privacy::set_shown_in_shares(app, which, !shown)
        }
        CoreStep::AssistantCard => {
            crate::assist::stop::toggle_card(app);
            Ok(())
        }
        CoreStep::StopAssistant => {
            crate::assist::stop::stop(app);
            Ok(())
        }
        CoreStep::StopRecording => {
            // As every Stop: a start that still waits for the computer ends, whatever runs or is being finished.
            state.capture.stop_pressed();
            match crate::actions::press(&state, crate::pending::Press::Stop, None) {
                crate::actions::Pressed::Runs(_) => crate::actions::stop_recording(app, false).await,
                _ => Ok(()),
            }
        }
        CoreStep::TogglePause => crate::actions::toggle_pause(app).await,
        CoreStep::CaptureScreen => crate::actions::capture_screen_now(app),
        CoreStep::ToggleCaptions => crate::actions::toggle_captions(app).await,
        // One way for every control (the tray's): the account's After each call while its rules are kept.
        CoreStep::ToggleAutoRecord => {
            let on = crate::call_rules::records_by_themselves(&state, &state.settings());
            crate::call_rules::set_auto_record(app, !on).await
        }
        CoreStep::HideFromShares(choice) => crate::privacy::hide_main(app, choice).map(|_| ()),
        CoreStep::StopHiding => crate::privacy::show_main_in_shares(app, None),
        CoreStep::HideWindows => {
            crate::privacy::set_hidden(app, crate::privacy::HideReason::Person, true);
            Ok(())
        }
        CoreStep::ShowWindows => {
            crate::privacy::set_hidden(app, crate::privacy::HideReason::Person, false);
            Ok(())
        }
        CoreStep::TogglePill => {
            let hidden = state.pill_hidden.load(std::sync::atomic::Ordering::SeqCst);
            crate::actions::set_pill_hidden(app, !hidden);
            Ok(())
        }
    }
}

/// What a pick does.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Route {
    /// The core answers it, page or not (a [`CORE_RUNS`] command).
    Core,
    /// Its page takes it (built or being built).
    Send,
    /// No page can take it (no window, or one being closed): opened quietly, the pick kept for its page.
    OpenQuietly,
    /// It acts outside the main window, the core can't do it and no page can take it: let go (the bar greys it then,
    /// `app_menu::page_gone`).
    Drop,
}

/// Where a pick goes (pure). The core never reveals the main window for a pick: a person's Hide EchoLedger Windows,
/// Hide from Screen Shares and a whole-screen share stay as they are (`show_main` would end them, as an open by the
/// person does). The core's own commands run in the core; when no page can take another pick the window is opened
/// quietly (`show_main_quietly`: what keeps it off still does), never for a pick that acts outside it.
pub fn route(action: &str, main: crate::lifecycle::Phase) -> Route {
    use crate::lifecycle::Phase;
    if core_step(action).is_some() {
        return Route::Core;
    }
    match main {
        Phase::Creating | Phase::Ready => Route::Send,
        Phase::Absent | Phase::Closing if acts_outside_main(action) => Route::Drop,
        Phase::Absent | Phase::Closing => Route::OpenQuietly,
    }
}

/// A pick from a native menu or the menu bar, by [`route`]: the core's own command run here, else the main window's page
/// runs its action ("view.sortBy=newest" with a choice). An in-window command brings a minimised or put-away window
/// forward, quietly (every hide reason kept).
pub async fn picked(app: &AppHandle, id: &str) -> crate::error::AppResult<()> {
    let (Some(pick), Some(payload)) = (parse_item_id(id), picked_action(id)) else { return Ok(()) };
    #[cfg(target_os = "macos")]
    crate::app_menu::keep_tick(id);
    let main = crate::lifecycle::phases(app, &[crate::lifecycle::MAIN])[0].1;
    match route(&pick.action, main) {
        Route::Core => {
            return match core_step(&pick.action) {
                // The menu's, unless a Jump List task or a taskbar button runs it (start_log).
                Some(step) => crate::start_log::by_unless_named(crate::start_log::StartedBy::Menu, run_core(app, step)).await,
                None => Ok(()),
            };
        }
        Route::Drop => return Ok(()),
        // A recording's window in front: the main window's chosen recordings aren't the one in front, so a command on
        // them (a key such as ⌘⌫ too) is left alone (recording_window::works_on_the_chosen).
        Route::Send | Route::OpenQuietly if crate::recording_window::in_front() && crate::recording_window::works_on_the_chosen(&pick.action) => return Ok(()),
        Route::OpenQuietly => crate::lifecycle::show_main_quietly(app),
        Route::Send if !acts_outside_main(&pick.action) => crate::lifecycle::bring_forward_quietly(app),
        Route::Send => {}
    }
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, EVENT, payload);
    Ok(())
}

/// One line as the system draws it: a hairline, a greyed title, a sub-menu (one level), a tick or a plain item. An item
/// whose target or value has no id (empty) isn't drawn.
fn native_line(app: &AppHandle, item: &NativeItem, depth: usize, menu: Option<u64>) -> Result<Option<Box<dyn IsMenuItem<Wry>>>, String> {
    let e = |e: tauri::Error| e.to_string();
    let id = |action| item_id(&Pick { action, target: item.target.as_deref(), value: item.value.as_deref(), menu });
    Ok(Some(match (&item.action, &item.items, item.checked) {
        (None, _, _) if item.label.is_empty() => Box::new(PredefinedMenuItem::separator(app).map_err(e)?),
        (None, _, _) => Box::new(MenuItem::new(app, &item.label, false, None::<&str>).map_err(e)?),
        (Some(_), Some(items), _) if depth == 0 => {
            let sub = Submenu::new(app, &item.label, item.enabled).map_err(e)?;
            for child in items {
                if let Some(line) = native_line(app, child, depth + 1, menu)? {
                    sub.append(line.as_ref()).map_err(e)?;
                }
            }
            Box::new(sub)
        }
        (Some(action), _, checked) => {
            let Some(id) = id(action.as_str()) else { return Ok(None) };
            match checked {
                Some(checked) => Box::new(CheckMenuItem::with_id(app, id, &item.label, item.enabled, checked, item.accelerator.as_deref()).map_err(e)?),
                None => Box::new(MenuItem::with_id(app, id, &item.label, item.enabled, item.accelerator.as_deref()).map_err(e)?),
            }
        }
    }))
}

/// The page's size in CSS pixels as it asked for a menu (`innerWidth`, `innerHeight`): with the window's own size it gives
/// the page's zoom, so a point of the page can be put in the window's points.
#[derive(Debug, Clone, Copy, Deserialize, PartialEq)]
pub struct PageSize {
    pub width: f64,
    pub height: f64,
}

/// How far inside every edge of the window a menu of the page's stays (points).
pub const MENU_MARGIN: f64 = 8.0;

/// Where a menu of the page opens, in the window's own points from its content's top left (pure). `x`, `y` are CSS
/// pixels of the page; a zoomed page has more or fewer of them than the window has points (Chrome-like zoom, UX-07), so
/// they are scaled by the window's size over the page's (`page`, when the page sent it and it reads as a real size).
/// The point is kept [`MENU_MARGIN`] inside the window. With the menu's size known (`menu`, measured on a Mac; zero when
/// not) it ends at the point when `end` (a right-to-left page's menu), opens to the point's left when there is no room
/// on its right, upwards when there is none below, and is moved in to keep the margin. Never screen coordinates: the
/// system puts the window's point on the screen itself (Retina, Windows' 125 % and 150 %, a second monitor, a moved
/// window).
pub fn window_point(x: f64, y: f64, page: Option<PageSize>, window: (f64, f64), menu: (f64, f64), end: bool) -> (f64, f64) {
    let real = |v: f64| v.is_finite() && v > 0.0;
    let (win_w, win_h) = window;
    let ratio = |win: f64, css: Option<f64>| match css {
        // Zoom runs from 67 % to 200 %; a ratio far outside that is a page that measured itself wrong.
        Some(css) if real(css) && real(win) => (win / css).clamp(0.25, 4.0),
        _ => 1.0,
    };
    let (sx, sy) = (ratio(win_w, page.map(|p| p.width)), ratio(win_h, page.map(|p| p.height)));
    let (mut px, mut py) = (if x.is_finite() { x * sx } else { 0.0 }, if y.is_finite() { y * sy } else { 0.0 });
    let (menu_w, menu_h) = (if real(menu.0) { menu.0 } else { 0.0 }, if real(menu.1) { menu.1 } else { 0.0 });
    // A right-to-left menu ends at the point; any other goes left only when it would not fit to the right.
    let no_room_right = menu_w > 0.0 && real(win_w) && px + menu_w > win_w - MENU_MARGIN && px - menu_w >= MENU_MARGIN;
    if end || no_room_right {
        px -= menu_w;
    }
    if menu_h > 0.0 && real(win_h) && py + menu_h > win_h - MENU_MARGIN && py - menu_h >= MENU_MARGIN {
        py -= menu_h;
    }
    // Inside the margin: the menu's far edge when its size is known (as far as the window allows), its point else.
    let keep = |v: f64, size: f64, win: f64| {
        if !real(win) {
            return v.max(MENU_MARGIN);
        }
        let last = (win - MENU_MARGIN - size).max(MENU_MARGIN);
        v.clamp(MENU_MARGIN, last)
    };
    (keep(px, menu_w, win_w), keep(py, menu_h, win_h))
}

/// A size in the screen's pixels as points (pure): a Retina Mac has 2 pixels a point, Windows at 125 % 1.25.
pub fn points_of(pixels: (u32, u32), scale: f64) -> (f64, f64) {
    let scale = if scale.is_finite() && scale > 0.0 { scale } else { 1.0 };
    (f64::from(pixels.0) / scale, f64::from(pixels.1) / scale)
}

/// The window's content size in points (what the page fills); none when the system can't say.
fn window_points(window: &Window) -> Option<(f64, f64)> {
    let scale = window.scale_factor().ok()?;
    let size = window.inner_size().ok()?;
    Some(points_of((size.width, size.height), scale))
}

/// Opens the page's menu at `x`, `y` (CSS pixels from the page's top left), drawn by the system. Nothing of it stays
/// on the page's side: a pick comes back as `menu:action` with its id after the prefix, and with `menu` (a right-click
/// menu's number) its every pick carries `~<menu>`. With `first` it opens with its first item highlighted, as a menu
/// opened from the keyboard does, so Enter starts it (Record's menu, REC-01). With `end` it ends at `x` (its right edge
/// there), as a right-to-left page's own menu does. `page` is the page's size in CSS pixels: the point is put in the
/// window's points with it and kept inside the window ([`window_point`]).
#[allow(clippy::too_many_arguments)]
#[tauri::command]
pub async fn native_menu_popup(window: Window, items: Vec<NativeItem>, x: f64, y: f64, menu: Option<u64>, first: Option<bool>, end: Option<bool>, page: Option<PageSize>) -> Result<(), String> {
    let app = window.app_handle().clone();
    let lines = Menu::new(&app).map_err(|e| e.to_string())?;
    for item in &items {
        if let Some(line) = native_line(&app, item, 0, menu)? {
            lines.append(line.as_ref()).map_err(|e| e.to_string())?;
        }
    }
    let size = window_points(&window).unwrap_or((0.0, 0.0));
    #[cfg(target_os = "macos")]
    {
        // On the main thread, where the menu is measured and `popup_menu_at` runs at once (until the menu closes); the
        // command awaits its end without holding one of the runtime's threads.
        let (tx, rx) = tokio::sync::oneshot::channel();
        let shown = window.clone();
        app.run_on_main_thread(move || {
            let (x, y) = window_point(x, y, page, size, mac::size(&items), end == Some(true));
            // A ↓ once the menu tracks, never before (it would reach the page): the first item it can pick is highlighted.
            let _arrow = (first == Some(true)).then(mac::arrow_down_once_open);
            let _ = tx.send(shown.popup_menu_at(&lines, LogicalPosition::new(x, y)).map_err(|e| e.to_string()));
        })
        .map_err(|e| e.to_string())?;
        rx.await.map_err(|e| e.to_string())?
    }
    #[cfg(not(target_os = "macos"))]
    {
        // Windows' menu opens from the point by the system's own rules (right to left included); none is highlighted.
        // Its size is not known here, so only the point is kept inside the window.
        let _ = (first, end);
        let (x, y) = window_point(x, y, page, size, (0.0, 0.0), false);
        window.popup_menu_at(&lines, LogicalPosition::new(x, y)).map_err(|e| e.to_string())
    }
}

/// A Tauri accelerator as a Mac menu's key and modifiers (pure): "CmdOrCtrl+Shift+N" is "n" with ⌘ and ⇧; the key
/// as AppKit takes it ("." for Period, ↓ for Down), in lower case.
#[cfg(any(target_os = "macos", test))]
fn key_equivalent(accelerator: &str) -> (String, Modifiers) {
    let mut parts: Vec<&str> = accelerator.split('+').collect();
    let key = parts.pop().unwrap_or_default();
    let mut mods = Modifiers::default();
    for part in parts {
        match part.to_ascii_lowercase().as_str() {
            "cmdorctrl" | "commandorcontrol" | "cmd" | "command" | "super" | "meta" => mods.command = true,
            "ctrl" | "control" => mods.control = true,
            "alt" | "option" => mods.option = true,
            "shift" => mods.shift = true,
            _ => {}
        }
    }
    let key = match key.to_ascii_lowercase().as_str() {
        "period" => ".".into(),
        "comma" => ",".into(),
        "slash" => "/".into(),
        "backslash" => "\\".into(),
        "bracketleft" => "[".into(),
        "bracketright" => "]".into(),
        "minus" => "-".into(),
        "equal" => "=".into(),
        "space" => " ".into(),
        "enter" | "return" => "\r".into(),
        "escape" => "\u{1b}".into(),
        "backspace" => "\u{8}".into(),
        "delete" => "\u{7f}".into(),
        "up" | "arrowup" => "\u{F700}".into(),
        "down" | "arrowdown" => "\u{F701}".into(),
        "left" | "arrowleft" => "\u{F702}".into(),
        "right" | "arrowright" => "\u{F703}".into(),
        other => other.into(),
    };
    (key, mods)
}

/// The modifier keys of a Mac menu's key equivalent.
#[cfg(any(target_os = "macos", test))]
#[derive(Debug, Default, Clone, Copy, PartialEq, Eq)]
struct Modifiers {
    command: bool,
    control: bool,
    option: bool,
    shift: bool,
}

#[cfg(target_os = "macos")]
mod mac {
    use std::ptr::NonNull;
    use std::sync::Arc;
    use std::sync::atomic::{AtomicBool, Ordering};

    use objc2::rc::Retained;
    use objc2::runtime::{AnyObject, ProtocolObject};
    use objc2::{MainThreadMarker, MainThreadOnly};
    use objc2_app_kit::{NSApplication, NSEvent, NSEventModifierFlags, NSEventType, NSMenu, NSMenuDidBeginTrackingNotification, NSMenuItem};
    use objc2_foundation::{NSNotification, NSNotificationCenter, NSObjectProtocol, NSPoint, NSString};

    /// How big the system draws a menu of these lines (points: width, height), measured on a twin of it: the same
    /// words, keys, ticks, lines and sub-menu arrows. Zero off the main thread.
    pub fn size(items: &[super::NativeItem]) -> (f64, f64) {
        let Some(mtm) = MainThreadMarker::new() else { return (0.0, 0.0) };
        let twin = NSMenu::new(mtm);
        for item in items {
            if item.action.is_none() && item.label.is_empty() {
                twin.addItem(&NSMenuItem::separatorItem(mtm));
                continue;
            }
            let (key, mods) = item.accelerator.as_deref().map(super::key_equivalent).unwrap_or_default();
            // SAFETY: no action (a line that is only measured, never shown).
            let line = unsafe { NSMenuItem::initWithTitle_action_keyEquivalent(NSMenuItem::alloc(mtm), &NSString::from_str(&super::shown(&item.label)), None, &NSString::from_str(&key)) };
            let mut flags = NSEventModifierFlags::empty();
            for (on, flag) in [(mods.command, NSEventModifierFlags::Command), (mods.control, NSEventModifierFlags::Control), (mods.option, NSEventModifierFlags::Option), (mods.shift, NSEventModifierFlags::Shift)] {
                if on {
                    flags |= flag;
                }
            }
            line.setKeyEquivalentModifierMask(flags);
            if item.items.as_ref().is_some_and(|items| !items.is_empty()) {
                line.setSubmenu(Some(&NSMenu::new(mtm)));
            }
            twin.addItem(&line);
        }
        let size = twin.size();
        (size.width, size.height)
    }

    /// Posts one ↓ as the next menu begins tracking (this thread's next popup); stops watching when dropped.
    pub struct ArrowOnOpen(Option<Retained<ProtocolObject<dyn NSObjectProtocol>>>);

    pub fn arrow_down_once_open() -> ArrowOnOpen {
        let posted = Arc::new(AtomicBool::new(false));
        let block = block2::RcBlock::new(move |_: NonNull<NSNotification>| {
            if !posted.swap(true, Ordering::SeqCst) {
                post_arrow_down();
            }
        });
        // SAFETY: AppKit's own name; no object filter; no queue, so the block runs on the main thread as the menu starts
        // tracking (the popup runs there); it is removed when the guard drops, right after the menu closes.
        let observer = unsafe { NSNotificationCenter::defaultCenter().addObserverForName_object_queue_usingBlock(Some(NSMenuDidBeginTrackingNotification), None, None, &block) };
        ArrowOnOpen(Some(observer))
    }

    impl Drop for ArrowOnOpen {
        fn drop(&mut self) {
            if let Some(observer) = self.0.take() {
                let object: &AnyObject = (*observer).as_ref();
                // SAFETY: the observer addObserverForName gave.
                unsafe { NSNotificationCenter::defaultCenter().removeObserver(object) };
            }
        }
    }

    /// The key code of ↓ on every Mac keyboard, and the character AppKit gives it (NSDownArrowFunctionKey).
    const DOWN_KEY_CODE: u16 = 125;
    const DOWN_ARROW: &str = "\u{F701}";

    /// Puts a press of ↓ at the end of the application's event queue (on the main thread; nothing when not on it).
    pub fn post_arrow_down() {
        let Some(mtm) = MainThreadMarker::new() else { return };
        let ns_app = NSApplication::sharedApplication(mtm);
        let characters = NSString::from_str(DOWN_ARROW);
        let event = NSEvent::keyEventWithType_location_modifierFlags_timestamp_windowNumber_context_characters_charactersIgnoringModifiers_isARepeat_keyCode(
            NSEventType::KeyDown,
            NSPoint::new(0.0, 0.0),
            NSEventModifierFlags::NumericPad | NSEventModifierFlags::Function,
            0.0,
            0,
            None,
            &characters,
            &characters,
            false,
            DOWN_KEY_CODE,
        );
        if let Some(event) = event {
            ns_app.postEvent_atStart(&event, false);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_menu_s_keys_are_read_as_a_mac_menu_draws_them_so_it_is_measured_with_them() {
        let all = |command, control, option, shift| Modifiers { command, control, option, shift };
        assert_eq!(key_equivalent("CmdOrCtrl+N"), ("n".into(), all(true, false, false, false)));
        assert_eq!(key_equivalent("CmdOrCtrl+Shift+N"), ("n".into(), all(true, false, false, true)));
        assert_eq!(key_equivalent("Alt+CmdOrCtrl+."), (".".into(), all(true, false, true, false)));
        // Capture screen now on a Mac, ⌃⌥⌘M (MOM-01).
        assert_eq!(key_equivalent("Ctrl+Alt+CmdOrCtrl+M"), ("m".into(), all(true, true, true, false)));
        assert_eq!(key_equivalent("CmdOrCtrl+Period"), (".".into(), all(true, false, false, false)));
        assert_eq!(key_equivalent("Shift+Down"), ("\u{F701}".into(), all(false, false, false, true)));
    }

    #[test]
    fn the_pill_offers_the_menus_times_through_a_command_it_may_call() {
        let commands = include_str!("commands.rs");
        let body = &commands[commands.find("pub fn pill_hide_from_shares(").expect("the pill's own command")..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("crate::privacy::hide_main(&app, choice)"), "for one of the menus' times");
        assert!(body.contains("crate::privacy::show_main_in_shares(&app, None)"), "and Stop hiding");
        assert!(body.contains("crate::overlay::PILL"), "the pill may call it");
        assert!(include_str!("lib.rs").contains("commands::pill_hide_from_shares,"), "registered");
    }

    #[test]
    fn record_now_while_recording_brings_its_pill_back() {
        // The Jump List can't grey Record now (its tasks are fixed): while a recording runs it shows that recording's pill,
        // hidden or not, and starts nothing.
        let source = include_str!("native_menu.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        let step = &source[source.find("CoreStep::NewRecording if state.capture.is_recording() =>").unwrap()..];
        let step = &step[..step.find("CoreStep::NewRecording =>").unwrap()];
        assert!(step.contains("crate::actions::set_pill_hidden(app, false);"), "{step}");
        assert!(!step.contains("record_now"), "{step}");
    }

    const NO_MENU: (f64, f64) = (0.0, 0.0);
    const fn page(width: f64, height: f64) -> Option<PageSize> {
        Some(PageSize { width, height })
    }

    #[test]
    fn at_100_percent_the_page_s_point_is_the_window_s_point() {
        assert_eq!(window_point(300.0, 200.0, page(1440.0, 900.0), (1440.0, 900.0), NO_MENU, false), (300.0, 200.0));
        // An older page sends no size: its point is taken as it is.
        assert_eq!(window_point(300.0, 200.0, None, (1440.0, 900.0), NO_MENU, false), (300.0, 200.0));
    }

    #[test]
    fn a_zoomed_page_s_point_is_scaled_to_the_window_s_points() {
        // 80 %: the page is 1800 CSS pixels across a 1440-point window; a click at its right end is at 1400 points, not
        // 1750 (which would open the menu 310 points past the window's edge, the bug the owner saw).
        assert_eq!(window_point(1750.0, 500.0, page(1800.0, 1000.0), (1440.0, 800.0), NO_MENU, false), (1400.0, 400.0));
        // 150 %: 960 CSS pixels across the same window.
        assert_eq!(window_point(600.0, 300.0, page(960.0, 600.0), (1440.0, 900.0), NO_MENU, false), (900.0, 450.0));
        // 67 % and 200 %, the zoom's ends.
        let (x, _) = window_point(1000.0, 10.0, page(1440.0 / 0.67, 900.0 / 0.67), (1440.0, 900.0), NO_MENU, false);
        assert!((x - 670.0).abs() < 0.01, "{x}");
        assert_eq!(window_point(360.0, 225.0, page(720.0, 450.0), (1440.0, 900.0), NO_MENU, false), (720.0, 450.0));
    }

    #[test]
    fn a_size_that_cannot_be_a_page_s_is_not_used() {
        for bad in [page(0.0, 0.0), page(f64::NAN, 900.0), page(-1440.0, 900.0), page(f64::INFINITY, 900.0)] {
            assert_eq!(window_point(300.0, 200.0, bad, (1440.0, 900.0), NO_MENU, false).0, 300.0, "{bad:?}");
        }
        // A ratio far outside the zoom's range is held to it (a page that measured itself wrong).
        assert_eq!(window_point(10.0, 10.0, page(1.0, 1.0), (1440.0, 900.0), NO_MENU, false), (40.0, 40.0));
    }

    #[test]
    fn the_point_stays_eight_points_inside_every_edge_of_the_window() {
        let win = (1280.0, 800.0);
        assert_eq!(window_point(2000.0, 2000.0, page(1280.0, 800.0), win, NO_MENU, false), (1272.0, 792.0));
        assert_eq!(window_point(-50.0, -50.0, page(1280.0, 800.0), win, NO_MENU, false), (MENU_MARGIN, MENU_MARGIN));
        assert_eq!(window_point(f64::NAN, f64::INFINITY, page(1280.0, 800.0), win, NO_MENU, false), (MENU_MARGIN, MENU_MARGIN));
        // A window the system could not measure: the point is kept off the top and left only.
        assert_eq!(window_point(-5.0, 300.0, None, (0.0, 0.0), NO_MENU, false), (MENU_MARGIN, 300.0));
    }

    #[test]
    fn a_measured_menu_opens_left_or_up_when_there_is_no_room_and_never_leaves_the_window() {
        let win = (1280.0, 800.0);
        let menu = (240.0, 320.0);
        // Room on the right and below: from the point.
        assert_eq!(window_point(400.0, 200.0, page(1280.0, 800.0), win, menu, false), (400.0, 200.0));
        // The last row at the foot of the list: upwards, its bottom at the point.
        assert_eq!(window_point(400.0, 700.0, page(1280.0, 800.0), win, menu, false), (400.0, 380.0));
        // A row's end at the window's right edge: to the left, its right edge at the point.
        assert_eq!(window_point(1200.0, 200.0, page(1280.0, 800.0), win, menu, false), (960.0, 200.0));
        // Both at once (the bottom right corner).
        assert_eq!(window_point(1250.0, 790.0, page(1280.0, 800.0), win, menu, false), (1010.0, 470.0));
        // No room either way (a short window): moved in to keep the margin at the bottom, never past the top.
        assert_eq!(window_point(400.0, 150.0, page(1280.0, 300.0), (1280.0, 300.0), menu, false), (400.0, MENU_MARGIN));
        // A menu wider than the window starts at the margin.
        assert_eq!(window_point(100.0, 100.0, page(200.0, 800.0), (200.0, 800.0), menu, false).0, MENU_MARGIN);
    }

    #[test]
    fn a_right_to_left_menu_ends_at_the_point_and_is_kept_inside() {
        let win = (1440.0, 900.0);
        assert_eq!(window_point(1376.0, 48.0, page(1440.0, 900.0), win, (200.0, 160.0), true), (1176.0, 48.0));
        assert_eq!(window_point(100.0, 48.0, page(1440.0, 900.0), win, (200.0, 160.0), true), (MENU_MARGIN, 48.0));
    }

    #[test]
    fn the_window_s_size_is_read_in_points_at_every_screen_scale() {
        assert_eq!(points_of((2880, 1800), 2.0), (1440.0, 900.0)); // Retina
        assert_eq!(points_of((1920, 1080), 1.25), (1536.0, 864.0)); // Windows 125 %
        assert_eq!(points_of((1920, 1080), 1.5), (1280.0, 720.0)); // Windows 150 %
        assert_eq!(points_of((1280, 800), 0.0), (1280.0, 800.0));
        // At 125 % a page at 100 % zoom fills the window's points: its point is the window's.
        assert_eq!(window_point(1500.0, 800.0, page(1536.0, 864.0), points_of((1920, 1080), 1.25), NO_MENU, false), (1500.0, 800.0));
    }

    #[test]
    fn the_popup_is_placed_in_window_points_on_every_system_never_on_the_screen() {
        let source = include_str!("native_menu.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        let popup = &source[source.find("pub async fn native_menu_popup(").unwrap()..];
        let popup = &popup[..popup.find("\n}\n").unwrap()];
        assert_eq!(popup.matches("window_point(x, y, page, size,").count(), 2, "{popup}");
        for screen in ["outer_position", "inner_position", "cursor_position", "PhysicalPosition", "current_monitor"] {
            assert!(!popup.contains(screen), "{screen}");
        }
    }

    #[test]
    fn the_popup_waits_for_the_main_thread_without_holding_a_runtime_thread() {
        // An async command awaits the menu's end; a blocking receive would hold one of the runtime's threads meanwhile.
        let source = include_str!("native_menu.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        let popup = &source[source.find("pub async fn native_menu_popup(").unwrap()..];
        let popup = &popup[..popup.find("\n}\n").unwrap()];
        assert!(popup.contains("tokio::sync::oneshot::channel()"), "a oneshot");
        assert!(popup.contains("rx.await"), "awaited");
        assert!(!popup.contains("mpsc") && !popup.contains(".recv()"), "no blocking receive");
    }

    #[test]
    fn a_native_items_id_carries_its_action_and_only_ours_are_answered() {
        assert_eq!(item_id(&Pick::of("file.newRecording")).as_deref(), Some("action:file.newRecording"));
        assert_eq!(picked_action("action:file.newRecording"), Some("file.newRecording"));
        assert_eq!(picked_action("action:"), None);
        assert_eq!(picked_action("quit"), None);
        assert_eq!(picked_action("record"), None);
        assert_eq!(picked_action("settings"), None);
    }

    /// What a pick reads back as.
    fn picked(action: &str, target: Option<&str>, value: Option<&str>, menu: Option<u64>) -> Picked {
        Picked { action: action.into(), target: target.map(Into::into), value: value.map(Into::into), menu }
    }

    #[test]
    fn one_form_for_every_id_a_thing_after_at_a_choice_after_equals_a_menu_after_tilde() {
        let picks = [
            (Pick { value: Some("newest"), ..Pick::of("view.sortBy") }, "action:view.sortBy=newest"),
            (Pick { target: Some("p1"), ..Pick::of("project.rename") }, "action:project.rename@p1"),
            (Pick { target: Some("r1"), value: Some("clients"), ..Pick::of("recording.labels") }, "action:recording.labels@r1=clients"),
            (Pick { menu: Some(4), ..Pick::of("recording.pin") }, "action:recording.pin~4"),
            (Pick { target: Some("r1"), value: Some("clients"), menu: Some(12), ..Pick::of("recording.labels") }, "action:recording.labels@r1=clients~12"),
            (Pick::of("go.library"), "action:go.library"),
        ];
        for (pick, form) in picks {
            assert_eq!(item_id(&pick).as_deref(), Some(form));
            // Each reads back as it was built.
            assert_eq!(parse_item_id(form), Some(picked(pick.action, pick.target, pick.value, pick.menu)));
        }
        assert_eq!(picked_action("action:recording.labels@r1=clients~12"), Some("recording.labels@r1=clients~12"));
    }

    #[test]
    fn the_forms_own_characters_inside_a_target_or_value_are_percent_encoded() {
        for (raw, coded) in [("50%", "50%25"), ("a=b", "a%3Db"), ("me@home", "me%40home"), ("x~y", "x%7Ey"), ("Clients~12", "Clients%7E12")] {
            let id = item_id(&Pick { value: Some(raw), ..Pick::of("recording.labels") }).unwrap();
            assert_eq!(id, format!("action:recording.labels={coded}"));
            assert_eq!(parse_item_id(&id), Some(picked("recording.labels", None, Some(raw), None)), "{raw}");
            let on = item_id(&Pick { target: Some(raw), value: Some(raw), menu: Some(3), ..Pick::of("recording.labels") }).unwrap();
            assert_eq!(parse_item_id(&on), Some(picked("recording.labels", Some(raw), Some(raw), Some(3))), "{raw}");
        }
        // UX-22's case: a value's own "~" before the menu's number.
        let id = item_id(&Pick { value: Some("a~b"), menu: Some(12), ..Pick::of("recording.labels") }).unwrap();
        assert_eq!(id, "action:recording.labels=a%7Eb~12");
        assert_eq!(parse_item_id(&id), Some(picked("recording.labels", None, Some("a~b"), Some(12))));
        // A value ending in "~12" is a value, never menu 12.
        let id = item_id(&Pick { value: Some("Clients~12"), ..Pick::of("recording.labels") }).unwrap();
        assert_eq!(parse_item_id(&id).unwrap().menu, None);
        // Lower-case escapes read too.
        assert_eq!(parse_item_id("action:recording.labels=a%3db").unwrap().value.as_deref(), Some("a=b"));
    }

    #[test]
    fn an_empty_part_or_a_malformed_id_is_refused() {
        for (target, value) in [(Some(""), None), (None, Some(""))] {
            assert_eq!(item_id(&Pick { target, value, ..Pick::of("project.rename") }), None, "{target:?} {value:?}");
        }
        assert_eq!(item_id(&Pick::of("")), None);
        assert_eq!(item_id(&Pick::of("action:go.library")), None);
        assert_eq!(item_id(&Pick::of("library")), None);
        for id in [
            "action:view.sortBy=a=b", "action:project.rename@p@1", "action:project.rename@=x", "action:view.sortBy=", "action:=x",
            "action:go..library", "action:go.library#x", "action:recording.pin~", "action:recording.pin~x", "action:recording.pin~4~5",
            "action:recording.pin~-1", "action:recording.labels=50%", "action:recording.labels=%zz", "action:recording.labels=%4",
            "action:recording.labels=a%20b",
        ] {
            assert_eq!(parse_item_id(id), None, "{id}");
            assert_eq!(picked_action(id), None, "{id}");
        }
    }

    #[test]
    fn a_pick_never_reveals_the_main_window_and_is_kept_while_it_is_being_closed() {
        use crate::lifecycle::{Delivery, MAIN, Phase, Slots};
        use std::time::Instant;
        // The core's own commands run in the core, page or not (the tray has them too).
        for phase in [Phase::Absent, Phase::Closing, Phase::Creating, Phase::Ready] {
            for action in ["live.hide15", "live.hide60", "live.hideUntilQuit", "live.stopHiding", "live.hideWindowsNow", "live.showWindows", "live.captions", "live.autoRecord", "live.pauseRecording", "live.stopRecording", "window.pill"] {
                assert_eq!(route(action, phase), Route::Core, "{action} {phase:?}");
            }
        }
        // Its page takes any other: nothing shown (hiding stays hidden, a share stays clean).
        for action in ["go.library", "window.captions", "live.translate"] {
            assert_eq!(route(action, Phase::Ready), Route::Send, "{action}");
            assert_eq!(route(action, Phase::Creating), Route::Send, "{action}");
        }
        // No page: an in-window command opens it quietly; one that acts outside it, which the core can't do, is let go
        // (and greyed: app_menu::pageless_look).
        for phase in [Phase::Absent, Phase::Closing] {
            for action in ["go.library", "file.importAudio", "view.sidebar", "live.pastReports"] {
                assert_eq!(route(action, phase), Route::OpenQuietly, "{action} {phase:?}");
            }
            for action in ["window.captions", "live.translate", "live.dictation"] {
                assert_eq!(route(action, phase), Route::Drop, "{action} {phase:?}");
            }
        }
        // picked(): never show_main (it ends a person's hide and shows the window in a share), only the quiet open, and
        // an in-window command brings a minimised or put-away window forward quietly.
        let code = include_str!("native_menu.rs");
        let body = &code[code.find("pub async fn picked(app: &AppHandle, id: &str)").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("crate::lifecycle::show_main_quietly(app)"));
        assert!(body.contains("Route::Send if !acts_outside_main(&pick.action) => crate::lifecycle::bring_forward_quietly(app)"));
        assert!(!body.contains("show_main(app)") && !body.contains("opened_by_person"));
        let lifecycle = include_str!("lifecycle.rs");
        let forward = &lifecycle[lifecycle.find("pub fn bring_forward_quietly(").unwrap()..];
        let forward = &forward[..forward.find("\n}\n").unwrap()];
        assert!(forward.contains("reveal_main(app, true)") && forward.contains("is_minimized()") && forward.contains("is_visible()"));
        // A quiet open keeps the window off while the person hid the windows, and during a whole-screen share.
        use crate::privacy::{Choice, HideReason, Privacy};
        let choice = Choice { hiding: crate::settings::ShareHiding::All, demo: false, in_call: true, private: true, main_hidden: true, show_pill: true, show_card: false, show_captions: false, call: None, page: false };
        for reason in [HideReason::Person, HideReason::Share] {
            let privacy = Privacy::new();
            privacy.set_hidden(reason, true);
            assert!(!privacy.may_show_main(&choice, true), "{reason:?}: stays hidden");
        }
        // While the window is being closed, the quiet open asks for a new one, so the pick waits for its page.
        let now = Instant::now();
        let mut slots = Slots::default();
        assert!(slots.show(MAIN, "open", now));
        slots.ready(MAIN, now);
        slots.closing(MAIN);
        assert!(!slots.show(MAIN, "open", now));
        assert_eq!(slots.event(MAIN, EVENT, serde_json::json!("go.library")), Delivery::Kept);
        assert!(slots.destroyed(MAIN, now), "built again");
        assert_eq!(slots.ready(MAIN, now).events, vec![(EVENT.to_string(), serde_json::json!("go.library"))]);
    }

    #[test]
    fn with_the_window_closed_hide_from_screen_shares_really_hides_and_the_others_run_in_the_core() {
        use crate::lifecycle::Phase;
        use crate::privacy::share::{HideFor, hide_until, main_hidden};
        // The window closed to the menu bar: Hide from Screen Shares › For 15 Minutes is the core's.
        assert_eq!(route("live.hide15", Phase::Absent), Route::Core);
        assert_eq!(core_step("live.hide15"), Some(CoreStep::HideFromShares(HideFor::Minutes15)));
        // What the core does for it is the tray's own hide: the main window is hidden from shares until then.
        let now = chrono::Local::now();
        let hide = hide_until(HideFor::Minutes15, now, false).unwrap();
        assert!(main_hidden(Some(&hide), now.timestamp_millis()));
        assert!(!main_hidden(Some(&hide), now.timestamp_millis() + 16 * 60 * 1000));
        let code = include_str!("native_menu.rs");
        let run = &code[code.find("async fn run_core(").unwrap()..];
        let run = &run[..run.find("\n}\n").unwrap()];
        for step in [
            "CoreStep::HideFromShares(choice) => crate::privacy::hide_main(app, choice)",
            "CoreStep::StopHiding => crate::privacy::show_main_in_shares(app, None)",
            "crate::privacy::set_hidden(app, crate::privacy::HideReason::Person, true)",
            "crate::privacy::set_hidden(app, crate::privacy::HideReason::Person, false)",
            "crate::actions::stop_recording(app, false)",
            "CoreStep::TogglePause => crate::actions::toggle_pause(app)",
            "CoreStep::ToggleCaptions => crate::actions::toggle_captions(app)",
            "crate::actions::set_pill_hidden(app, !hidden)",
        ] {
            assert!(run.contains(step), "{step}");
        }
        // Every core command has its step but the two sub-menus: Hide from Screen Shares (its times) and Show in Screen
        // Shares (its windows).
        for action in CORE_RUNS {
            assert_eq!(core_step(action).is_some(), !["live.hideFromShares", "live.showInShares"].contains(&action), "{action}");
        }
        // The tray hands every pick to picked(), and a failure is said as the tray's own are.
        assert!(include_str!("tray.rs").contains("id if crate::native_menu::picked_action(id).is_some() => crate::native_menu::picked(&app, id).await,"));
    }

    #[test]
    fn the_page_sends_its_items_in_its_own_words() {
        let items: Vec<NativeItem> = serde_json::from_str(
            r#"[{"action":"file.newRecording","label":"New Recording","accelerator":"CmdOrCtrl+N","enabled":true},
                {"action":null},
                {"action":"live.autoRecord","label":"Auto-record Calls & Meetings","checked":true}]"#,
        )
        .unwrap();
        assert_eq!(items.len(), 3);
        assert_eq!(items[0].accelerator.as_deref(), Some("CmdOrCtrl+N"));
        assert_eq!(items[1].action, None);
        assert!(items[2].enabled);
        assert_eq!(items[2].checked, Some(true));
        assert_eq!(items[0].value, None);
        assert_eq!(items[0].items, None);
    }

    #[test]
    fn a_title_line_a_choice_and_a_sub_menu_of_choices() {
        let items: Vec<NativeItem> = serde_json::from_str(
            r#"[{"action":null,"label":"3 Recordings","enabled":false},
                {"action":null},
                {"action":"recording.moveToProject","label":"Move to Project","items":[
                    {"action":"recording.moveToProject","label":"No project","value":"none","checked":true},
                    {"action":"recording.moveToProject","label":"Acme","value":"c1","checked":false}]}]"#,
        )
        .unwrap();
        assert_eq!(items[0].label, "3 Recordings");
        assert!(!items[0].enabled);
        assert_eq!(items[1].label, "");
        let sub = items[2].items.as_ref().unwrap();
        assert_eq!(sub.len(), 2);
        assert_eq!(sub[1].value.as_deref(), Some("c1"));
        let pick = Pick { value: sub[1].value.as_deref(), menu: Some(3), ..Pick::of(sub[1].action.as_deref().unwrap()) };
        assert_eq!(item_id(&pick).as_deref(), Some("action:recording.moveToProject=c1~3"));
    }

    #[test]
    fn a_label_s_ampersand_is_drawn_as_written() {
        // REC-04: the system's menus take a lone "&" for a mnemonic marker (a Mac drops it, Windows underlines the next
        // letter): "Auto-record Calls & Meetings" showed "Auto-record Calls  Meetings". "&&" draws one "&".
        assert_eq!(shown("Auto-record Calls & Meetings"), "Auto-record Calls  Meetings", "muda's own reading of a lone \"&\"");
        for words in ["Auto-record calls & meetings", "Account & Plan…", "R&&D", "&", "&&&", "New Recording", ""] {
            assert_eq!(shown(&menu_words(words)), words);
        }
    }

    #[test]
    fn its_picks_reach_the_main_window_through_the_menus_handler() {
        let tray = include_str!("tray.rs");
        assert!(tray.contains("id if crate::native_menu::picked_action(id).is_some() => crate::native_menu::picked(&app, id).await,"));
        assert!(include_str!("lib.rs").contains("native_menu::native_menu_popup,"));
        // The page's size goes with every point (window_point turns it into the window's points at any zoom).
        assert!(include_str!("../../src/lib/ipc.ts").contains(r#"invoke<void>("native_menu_popup", { items, x, y, menu: menu ?? null, first: first ?? false, end: end ?? false, page: pageSize() })"#));
    }

    #[test]
    fn show_in_screen_shares_items_flip_each_window_s_own_switch_in_the_core() {
        use crate::privacy::share::Pinned;
        // The pill's More picks through the core as the menu bar does (a window's own command may only change itself).
        for which in Pinned::ALL {
            assert_eq!(core_step(share_action(which)), Some(CoreStep::ToggleShare(which)));
        }
        let commands = include_str!("commands.rs");
        let pill = &commands[commands.find("pub async fn pill_share_window(").unwrap()..];
        let pill = &pill[..pill.find("\n}\n").unwrap()];
        assert!(pill.contains("crate::native_menu::picked(&app, &id).await") && pill.contains("crate::native_menu::share_action(which)"));
        assert!(!pill.contains("set_shown_in_shares"), "never around the core's routing");
        for (action, which) in [("live.shareMain", Pinned::Main), ("live.sharePill", Pinned::Pill), ("live.shareCaptions", Pinned::Captions), ("live.shareCard", Pinned::Card)] {
            assert_eq!(core_step(action), Some(CoreStep::ToggleShare(which)));
            assert_eq!(route(action, crate::lifecycle::Phase::Absent), Route::Core, "{action}: page or not");
        }
        let code = include_str!("native_menu.rs");
        let step = &code[code.find("CoreStep::ToggleShare(which) => {").unwrap()..];
        assert!(step[..step.find('}').unwrap()].contains("crate::privacy::set_shown_in_shares(app, which, !shown)"));
        // With no page the menu bar's ticks and greying follow the core.
        let state = crate::app_menu::CoreState { share: Some([(false, true), (false, false), (true, true), (false, true)]), ..crate::app_menu::CoreState::default() };
        assert!(state.holds("privacyV2") && !state.holds("notPrivacyV2"));
        assert!(state.holds("shareShownCaptions") && !state.holds("shareShownMain"));
        assert!(state.holds("shareOpenMain") && !state.holds("shareOpenPill"));
        let before = crate::app_menu::CoreState::default();
        assert!(before.holds("notPrivacyV2") && !before.holds("shareOpenCard"));
    }

    #[test]
    fn the_assistant_s_commands_show_the_card_start_on_the_call_or_open_its_page() {
        use AssistantDoes::*;
        // Start Call Assistant… / Get Help on This Call.
        assert_eq!(assistant_does(CoreStep::Assistant, true, true), ShowCard);
        assert_eq!(assistant_does(CoreStep::Assistant, false, true), StartOnCall);
        assert_eq!(assistant_does(CoreStep::Assistant, false, false), OpenPage(None));
        // The Jump List's Call Assistant never starts one.
        for call in [true, false] {
            assert_eq!(assistant_does(CoreStep::AssistantPage, false, call), OpenPage(None));
        }
        // Practice an Interview… acts: the page opens with its practice, whatever runs.
        for (session, call) in [(false, false), (true, false), (false, true)] {
            assert_eq!(assistant_does(CoreStep::Practice, session, call), OpenPage(Some("practice")));
        }
        assert_eq!(core_step("live.practice"), Some(CoreStep::Practice));
        assert_eq!(route("live.practice", crate::lifecycle::Phase::Absent), Route::Core, "it works with the window closed");
        // Its page hears it: the coach place, its practice open (MainApp's main:navigate).
        let code = include_str!("native_menu.rs");
        let open = &code[code.find("AssistantDoes::OpenPage(section) => {").unwrap()..];
        let open = &open[..open.find("Ok(())").unwrap()];
        assert!(open.contains("view: \"coach\".into()") && open.contains("section: section.map(str::to_string)") && open.contains("show_main_quietly(app)"));
        let main = include_str!("../../src/views/main/MainApp.tsx");
        assert!(main.contains("if (reach === \"coach\" && nav.section === \"practice\") setCoachPractice((n) => n + 1);"));
        // In the classic shell (no assistant page) it goes to Home, where the start is; Live without Live Assist.
        assert!(main.contains("if (reach === \"home\") return setTab(\"record\");"));
        assert!(main.contains("assistantPlace.current = ui.flags[\"ui_v2.shell\"] && ui.flags[\"ui_v2.live\"] ? (assistOffered ? \"coach\" : \"live\") : \"home\";"));
    }

}
