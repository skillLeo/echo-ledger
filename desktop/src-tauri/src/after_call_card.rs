//! The small after-call card (interface flag `v21_aftercall_card`): the call choice's card at 320 × 72 beside the
//! recording pill, "(the app's logo) Ali · 2:38 saved" over [Transcribe] and a quiet Delete. What each choice does stays
//! the call choice's own (`after_call`, `actions`: the outcome, the Undo time, the pending decisions); this module only
//! decides where and how it shows:
//!
//! - the card in the after-call window, small, next to the pill toward the middle of the screen ([`card_spot`]);
//! - with the pill hidden, a notification with Transcribe and Delete instead; with a full-screen app or a presentation in
//!   front, no card, only the same notification without a sound ([`surface`], [`render`]);
//! - Delete shows "Deleted · Undo" on the same card for 8 s ([`DELETED_SECONDS`]) where the larger card has 5 s;
//! - the mouse over the card holds its 8 s ([`Hover`]); Esc or doing nothing saves the audio only and the card goes.
//!
//! What shows is decided once, when the window has something to show after having nothing, and kept until it is empty
//! again, so a card never turns into a notification under the person. With the flag off the decision is
//! [`Surface::Classic`]: the after-call window shows exactly what it showed before.

use std::sync::Mutex;
use std::time::Duration;

use chrono::{DateTime, Utc};
use tauri::{AppHandle, Manager};

use crate::after_call::{AfterCallState, CallChoice, CallDone};
use crate::overlay::geometry::{WorkArea, clamp_into};

/// The interface flag that turns the small card on (web/app/Services/InterfaceFlags.php).
pub const FLAG: &str = "v21_aftercall_card";
/// The card itself, logical px.
pub const CARD: (f64, f64) = (320.0, 72.0);
/// Room around the card inside its window for the card's shadow.
pub const SHADOW_ROOM: f64 = 12.0;
/// The after-call window while the small card shows (the card and its shadow's room).
pub const WINDOW: (f64, f64) = (CARD.0 + 2.0 * SHADOW_ROOM, CARD.1 + 2.0 * SHADOW_ROOM);
/// How long "Deleted · Undo" stays on the small card (and the deletion waits for it).
pub const DELETED_SECONDS: u64 = 8;
/// The longest the mouse resting on the card holds it; past this the card counts on.
pub const HOVER_HOLD: Duration = Duration::from_secs(60);
/// The least time the card has left once the mouse leaves it, so it never goes the moment the mouse does.
pub const RESUME_FLOOR: Duration = Duration::from_secs(2);
/// Rows held under the card sit in a surface of their own under it: the gap and that surface's frame.
const HELD_FRAME: f64 = 32.0;

/// What is in front of the person now.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Front {
    Normal,
    /// An app full screen (a video, a game, a full-screen window on a Mac).
    FullScreen,
    /// A presentation (Windows' presentation mode, a slideshow above every window on a Mac).
    Presenting,
}

/// Where the call choice shows.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Surface {
    /// The flag is off: the after-call window as before.
    Classic,
    /// The small card next to the pill.
    Card,
    /// The pill is hidden: a notification with Transcribe and Delete.
    Notification,
    /// A full-screen app or a presentation is in front: the same notification without a sound, nothing on screen.
    QuietNotification,
    /// In front of a full-screen app with notifications off: nothing; the card's time ends in audio only.
    Silent,
}

impl Surface {
    /// The window draws the small card (its size and look).
    pub fn compact(self) -> bool {
        self != Surface::Classic
    }
}

/// What the decision depends on.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct SurfaceInput {
    pub flag_on: bool,
    /// The person hid the recording pill during the call.
    pub pill_hidden: bool,
    pub front: Front,
    /// Notifications of the Recording kind are allowed now (Settings › Notifications, quiet hours).
    pub notifications_on: bool,
}

/// Where the call choice shows (pure).
pub fn surface(input: SurfaceInput) -> Surface {
    if !input.flag_on {
        return Surface::Classic;
    }
    if input.front != Front::Normal {
        return if input.notifications_on { Surface::QuietNotification } else { Surface::Silent };
    }
    if input.pill_hidden && input.notifications_on { Surface::Notification } else { Surface::Card }
}

/// A notification in place of the card.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Notice {
    /// The card's choice for the call `id`: Transcribe and Delete.
    Card(String),
    /// "Deleted" with Undo for the call `id`.
    Deleted(String),
}

/// What one after-call state turns into.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Render {
    /// The after-call window shows it (or goes, when it is empty).
    Window,
    /// A notification instead, and no window.
    Notice(Notice),
    /// No window and no notification.
    Nothing,
}

/// What `state` turns into on `surface` (pure). `asked`: the call whose card was shown since the window last had nothing,
/// whose audio-only confirmation (Esc, a swipe, its 8 s over) is the card going away, not one more thing to read.
///
/// A pending Delete is never out of reach: its confirmation, or a grouped card or rows held under a card with one, use
/// the window whenever no notification can carry its Undo.
pub fn render(surface: Surface, state: &AfterCallState, asked: Option<&str>) -> Render {
    if state.is_empty() || surface == Surface::Classic {
        return Render::Window;
    }
    let notifies = matches!(surface, Surface::Notification | Surface::QuietNotification);
    if let Some(ask) = &state.ask {
        if surface == Surface::Card || !state.held.is_empty() {
            return Render::Window;
        }
        return if notifies { Render::Notice(Notice::Card(ask.id.clone())) } else { Render::Nothing };
    }
    if let Some(group) = &state.group {
        let deletes = group.calls.iter().any(|c| c.kind == CallChoice::Delete);
        return if surface == Surface::Card || deletes { Render::Window } else { Render::Nothing };
    }
    let Some(done) = &state.done else { return Render::Window };
    match done.kind {
        CallChoice::Audio if asked == Some(done.id.as_str()) => Render::Nothing,
        _ if surface == Surface::Card => Render::Window,
        CallChoice::Delete if notifies => Render::Notice(Notice::Deleted(done.id.clone())),
        CallChoice::Delete => Render::Window,
        _ => Render::Nothing,
    }
}

/// How long a confirmation of `kind` stays (pure): Deleted on the small card 8 s, everything else as before (5 s).
pub fn confirm_for(compact: bool, kind: CallChoice) -> Duration {
    if compact && kind == CallChoice::Delete { Duration::from_secs(DELETED_SECONDS) } else { Duration::from_secs(crate::after_call::CONFIRM_SECONDS) }
}

/// Windows' `SHQueryUserNotificationState` as what is in front (pure): busy (a full-screen app) or a Direct3D game full
/// screen, or presentation mode. Anything else, or no answer, is normal.
pub fn front_from_quns(state: Option<i32>) -> Front {
    match state {
        Some(2 | 3) => Front::FullScreen,
        Some(4) => Front::Presenting,
        _ => Front::Normal,
    }
}

/// One window of a Mac's window list: whose (process id), its level and its frame (x, y, width, height in points, the
/// main display's top-left at 0, 0).
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct Listed {
    pub pid: i64,
    pub layer: i64,
    pub frame: (f64, f64, f64, f64),
}

/// What is in front on a Mac (pure): a window of the app in front covering a whole display, at the normal level (a
/// full-screen window) or above every window (a slideshow). EchoLedger in front, or no app known, is normal.
pub fn front_from_windows(front_pid: Option<i64>, own_pid: i64, windows: &[Listed], displays: &[(f64, f64, f64, f64)]) -> Front {
    let Some(front) = front_pid.filter(|pid| *pid != own_pid) else { return Front::Normal };
    let covers = |w: &Listed| {
        let (x, y, width, height) = w.frame;
        displays.iter().any(|&(dx, dy, dw, dh)| dw > 0.0 && dh > 0.0 && x <= dx + 1.0 && y <= dy + 1.0 && x + width >= dx + dw - 1.0 && y + height >= dy + dh - 1.0)
    };
    let mut found = Front::Normal;
    for window in windows.iter().filter(|w| w.pid == front && covers(w)) {
        if window.layer > 0 {
            return Front::Presenting;
        }
        if window.layer == 0 {
            found = Front::FullScreen;
        }
    }
    found
}

/// Where the small card's window goes (pure): next to the pill, on the side of the middle of the screen. A pill in the
/// middle third across has it under the pill (above it when the pill is in the lower half, or when there is no room
/// below); a pill in an outer third has it beside the pill toward the middle, level with the pill. Always inside `area`.
/// `pill` and `pill_size` are the pill window's frame, `pill_visible` how much of its height the pill takes.
pub fn card_spot(area: WorkArea, pill: (i32, i32), pill_size: (u32, u32), pill_visible: u32, size: (u32, u32), gap: i32) -> (i32, i32) {
    let (w, h) = (size.0 as i32, size.1 as i32);
    let visible = pill_visible.min(pill_size.1) as i32;
    let middle_x = pill.0 + pill_size.0 as i32 / 2;
    let third = area.w as i32 / 3;
    let spot = if middle_x < area.x + third {
        (pill.0 + pill_size.0 as i32 + gap, pill.1 + (visible - h) / 2)
    } else if middle_x > area.x + area.w as i32 - third {
        (pill.0 - w - gap, pill.1 + (visible - h) / 2)
    } else {
        let x = middle_x - w / 2;
        let below = pill.1 + visible + gap;
        let above = pill.1 - h - gap;
        let low = pill.1 + visible / 2 > area.y + area.h as i32 / 2;
        let fits_below = below + h <= area.y + area.h as i32;
        let fits_above = above >= area.y;
        let y = if (low && fits_above) || !fits_below { above } else { below };
        (x, y)
    };
    clamp_into(area, spot, size)
}

/// The height rows of grouped calls take (pure), as the larger window counts them.
fn rows_height(calls: &[CallDone]) -> f64 {
    let (shown, more) = crate::after_call::visible_rows(calls);
    shown.len() as f64 * crate::overlay::ROW_LOGICAL + if more > 0 { crate::overlay::MORE_LOGICAL } else { 0.0 }
}

/// The after-call window's size at 100 % text while the small card shows (pure): the card, and room for rows held under
/// it, the grouped card's rows or an offer under a confirmation; never taller than the larger window gets.
pub fn window_size(state: &AfterCallState) -> (f64, f64) {
    let height = if state.ask.is_some() {
        WINDOW.1 + if state.held.is_empty() { 0.0 } else { HELD_FRAME + rows_height(&state.held) }
    } else if let Some(group) = &state.group {
        crate::overlay::GROUP_FRAME_LOGICAL + rows_height(&group.calls)
    } else if state.done.as_ref().is_some_and(|d| d.offer_always.is_some() || d.offer_rule.is_some()) {
        WINDOW.1 + crate::overlay::ROW_LOGICAL
    } else {
        WINDOW.1
    };
    (WINDOW.0, height.clamp(WINDOW.1, crate::overlay::REVIEW_MAX_HEIGHT))
}

/// The after-call window's height at 100 % text that holds everything the small card's page drew (pure): `needed` CSS
/// px drawn (its shadow's room included) in a view `view` CSS px tall, in a window `window` logical px tall at the
/// system's text size `text_scale`. Nastaliq's taller lines and a larger text size draw more than [`window_size`]
/// counts; a web view that zooms with the text size draws fewer CSS px to a point, one that does not as many, and both
/// end with the whole card in the window. Never under the card's own window nor over the most the window ever gets.
pub fn fitted_height(needed: f64, view: f64, window: f64, text_scale: f64) -> f64 {
    let per_css = if view > 0.0 && window > 0.0 && (window / view).is_finite() { window / view } else { 1.0 };
    let scale = if text_scale.is_finite() { text_scale.clamp(1.0, crate::overlay::TEXT_SCALE_MAX) } else { 1.0 };
    let height = if needed.is_finite() { (needed * per_css / scale).ceil() } else { 0.0 };
    height.clamp(WINDOW.1, crate::overlay::REVIEW_MAX_HEIGHT)
}

/// The card's time left at `now` (pure): until `keep_at`, never below zero nor above the card's 8 s.
pub fn time_left(keep_at: DateTime<Utc>, now: DateTime<Utc>) -> Duration {
    let full = Duration::from_secs(crate::after_call::CARD_SECONDS as u64);
    (keep_at - now).to_std().unwrap_or_default().min(full)
}

/// "2:38", "1:02:33" (pure): the call's length as the window writes it (rounded to the second; "0:00" for none).
pub fn duration_text(ms: u64) -> String {
    let total = (ms + 500) / 1000;
    let (h, m, s) = (total / 3600, (total / 60) % 60, total % 60);
    if h > 0 { format!("{h}:{m:02}:{s:02}") } else { format!("{m}:{s:02}") }
}

/// The mouse over the card (pure): which card it holds and the time that card had left when the mouse came.
#[derive(Debug, Default, PartialEq, Eq)]
pub struct Hover {
    held: Option<(String, Duration)>,
}

impl Hover {
    /// The mouse comes over the card of `id` with `left` to go; false when that card is held already.
    pub fn enter(&mut self, id: &str, left: Duration) -> bool {
        if self.held.as_ref().is_some_and(|(held, _)| held == id) {
            return false;
        }
        self.held = Some((id.to_string(), left));
        true
    }

    /// The mouse leaves the card of `id`: the time it counts on from now (what it had left, at least
    /// [`RESUME_FLOOR`]); none when that card was not held.
    pub fn leave(&mut self, id: &str) -> Option<Duration> {
        match self.held.take() {
            Some((held, left)) if held == id => Some(left.max(RESUME_FLOOR)),
            other => {
                self.held = other;
                None
            }
        }
    }

    /// The card held now.
    pub fn holding(&self) -> Option<&str> {
        self.held.as_ref().map(|(id, _)| id.as_str())
    }
}

static HOVER: Mutex<Hover> = Mutex::new(Hover { held: None });

/// The mouse came over the card of `id` with `left` to go: true when this starts holding it.
pub fn hover_enter(id: &str, left: Duration) -> bool {
    HOVER.lock().unwrap_or_else(|p| p.into_inner()).enter(id, left)
}

/// The mouse left the card of `id`: the time it counts on from now, when it held it.
pub fn hover_leave(id: &str) -> Option<Duration> {
    HOVER.lock().unwrap_or_else(|p| p.into_inner()).leave(id)
}

fn hover_holding(id: &str) -> bool {
    HOVER.lock().unwrap_or_else(|p| p.into_inner()).holding() == Some(id)
}

/// While the card of `id` is held, the cursor is checked a few times a second: once it is off the window (the page's
/// own pointer-leave can be missed in a window that lets clicks through around the card), the card counts on.
pub fn watch_hover(app: &AppHandle, id: &str) {
    let (app, id) = (app.clone(), id.to_string());
    tauri::async_runtime::spawn(async move {
        let mut away = 0;
        while hover_holding(&id) {
            tokio::time::sleep(Duration::from_millis(250)).await;
            match crate::overlay::cursor_over(&app, crate::overlay::REVIEW) {
                Some(true) => away = 0,
                // Two looks in a row, so a window being moved or rebuilt is not taken for the mouse leaving.
                Some(false) | None => away += 1,
            }
            if away >= 2 && hover_holding(&id) {
                if let Err(e) = crate::actions::card_hover(&app, &id, false) {
                    eprintln!("[echoledger] the small card's hover: {e}");
                }
                return;
            }
        }
    });
}

/// What shows since the window last had nothing: decided once, kept until it is empty again.
#[derive(Clone, Debug, Default)]
struct Showing {
    surface: Option<Surface>,
    /// The call whose card showed meanwhile.
    asked: Option<String>,
}

static SHOWING: Mutex<Showing> = Mutex::new(Showing { surface: None, asked: None });

/// Where the call choice shows now: the flag, the pill, what is in front and the notification settings.
fn decide_now(app: &AppHandle) -> Surface {
    let state = app.state::<crate::AppState>();
    if !crate::ui_flags::cached(&state).is_on(FLAG) {
        return Surface::Classic;
    }
    let settings = state.settings();
    let notifications_on = crate::notifications::allowed(&settings, crate::notifications::Category::Recording, crate::notifications::local_minutes());
    let pill_hidden = state.pill_hidden.load(std::sync::atomic::Ordering::SeqCst);
    surface(SurfaceInput { flag_on: true, pill_hidden, front: front_now(), notifications_on })
}

/// The decision for a state with something in it (made now when nothing showed before), and the call whose card showed;
/// an empty state ends it.
fn latch(app: &AppHandle, state: &AfterCallState) -> (Surface, Option<String>) {
    if state.is_empty() {
        let was = std::mem::take(&mut *SHOWING.lock().unwrap_or_else(|p| p.into_inner()));
        return (was.surface.unwrap_or(Surface::Classic), None);
    }
    let known = SHOWING.lock().unwrap_or_else(|p| p.into_inner()).surface;
    let decided = match known {
        Some(surface) => surface,
        None => decide_now(app),
    };
    let mut showing = SHOWING.lock().unwrap_or_else(|p| p.into_inner());
    let surface = *showing.surface.get_or_insert(decided);
    if let Some(ask) = &state.ask {
        showing.asked = Some(ask.id.clone());
    }
    (surface, showing.asked.clone())
}

/// The small card is what shows, or what is about to show (decided now and kept, so the choice's time and what shows
/// agree): a confirmation's time follows it ([`confirm_for`]). The next state with nothing in it ends it, as any.
pub fn compact_now(app: &AppHandle) -> bool {
    let known = SHOWING.lock().unwrap_or_else(|p| p.into_inner()).surface;
    let decided = match known {
        Some(surface) => surface,
        None => decide_now(app),
    };
    SHOWING.lock().unwrap_or_else(|p| p.into_inner()).surface.get_or_insert(decided).compact()
}

/// Shows `state` where the call choice shows now: the after-call window (small or as before), a notification, or
/// nothing. Called for every change of what the after-call window would show (`actions::refresh_after_call`).
pub fn show(app: &AppHandle, mut state: AfterCallState) {
    let (surface, asked) = latch(app, &state);
    state.compact = surface.compact();
    match render(surface, &state, asked.as_deref()) {
        Render::Window => crate::overlay::show_after_call(app, &state),
        Render::Notice(notice) => {
            crate::overlay::show_after_call(app, &AfterCallState { compact: true, ..Default::default() });
            send_notice(app, surface, &state, &notice);
        }
        Render::Nothing => crate::overlay::show_after_call(app, &AfterCallState { compact: true, ..Default::default() }),
    }
}

/// The notifications' action types and the extra values that say a notification is the call choice's.
const CARD_ACTIONS: &str = "el-after-call-card";
const DELETED_ACTIONS: &str = "el-after-call-deleted";
const EXTRA_ID: &str = "elAfterCallId";
const EXTRA_NOTICE: &str = "elAfterCallNotice";
const TRANSCRIBE: &str = "transcribe";
const DELETE: &str = "delete";
const UNDO: &str = "undo";

/// The notification last sent (the call, its kind and its time), so a state sent again sends nothing.
static LAST_NOTICE: Mutex<Option<String>> = Mutex::new(None);
static ACTIONS: std::sync::Once = std::sync::Once::new();

/// The buttons each notification has (pure): the card's Transcribe and Delete, the confirmation's Undo. A Mac shows two
/// or more actions behind a menu whose name it writes itself ("Options", never translated), so there the card's
/// notification has Transcribe alone and a click on it opens the call's choice in the main window, Delete included.
pub fn notice_actions(notice: &Notice, mac: bool) -> Vec<&'static str> {
    match notice {
        Notice::Card(_) if mac => vec![TRANSCRIBE],
        Notice::Card(_) => vec![TRANSCRIBE, DELETE],
        Notice::Deleted(_) => vec![UNDO],
    }
}

/// A button's words in the window's language.
fn action_title(action: &str) -> String {
    use crate::words::tr;
    match action {
        TRANSCRIBE => tr("Transcribe"),
        DELETE => tr("Delete"),
        _ => tr("Undo"),
    }
}

/// "Ali · 2:38 saved" (pure but for the language): the card's first line.
fn saved_line(name: &str, duration_ms: u64) -> String {
    crate::words::tr_with(":name · :duration saved", &[("name", name), ("duration", &duration_text(duration_ms))])
}

/// The call's name as the card writes it: its title, else who it was with, else "Call".
fn call_name(title: Option<&str>, caller: Option<&str>) -> String {
    title.or(caller).map(str::trim).filter(|s| !s.is_empty()).map_or_else(|| crate::words::tr("Call"), str::to_string)
}

/// The app's name under the first line (Latin, as the app writes it); EchoLedger for an app the core does not name.
fn app_line(source_app: &str) -> String {
    match crate::detect::classify::SourceApp::from_wire(source_app) {
        Some(crate::detect::classify::SourceApp::Other) | None => "EchoLedger".to_string(),
        Some(app) => app.label().to_string(),
    }
}

/// Sends the notification for `notice` once (a state sent again with the same call and time sends nothing).
fn send_notice(app: &AppHandle, surface: Surface, state: &AfterCallState, notice: &Notice) {
    let (key, title, body) = match notice {
        Notice::Card(id) => {
            let Some(ask) = state.ask.as_ref().filter(|a| &a.id == id) else { return };
            let name = call_name(ask.title.as_deref(), ask.caller_name.as_deref());
            (format!("card:{id}:{}", ask.deadline_at.as_deref().unwrap_or_default()), saved_line(&name, ask.duration_ms), app_line(&ask.source_app))
        }
        Notice::Deleted(id) => {
            let Some(done) = state.done.as_ref().filter(|d| &d.id == id) else { return };
            let name = call_name(done.title.as_deref(), done.caller_name.as_deref());
            (format!("deleted:{id}:{}", done.until), crate::words::tr("Deleted"), name)
        }
    };
    {
        let mut last = LAST_NOTICE.lock().unwrap_or_else(|p| p.into_inner());
        if last.as_deref() == Some(key.as_str()) {
            return;
        }
        *last = Some(key);
    }
    use tauri_plugin_notification::{Action, ActionType, NotificationExt};
    let notifications = app.notification();
    let mac = cfg!(target_os = "macos");
    let types = [(CARD_ACTIONS, Notice::Card(String::new())), (DELETED_ACTIONS, Notice::Deleted(String::new()))]
        .into_iter()
        .map(|(type_id, of)| {
            let actions = notice_actions(&of, mac).into_iter().map(|a| Action::builder(a, action_title(a)).destructive(a == DELETE).build()).collect();
            ActionType::builder(type_id).actions(actions).build()
        })
        .collect();
    let _ = notifications.register_action_types(types);
    // Only from the first of these on: a handler makes the plugin follow every notification it shows.
    ACTIONS.call_once(|| {
        let handle = app.clone();
        let _ = app.notification().on_action(move |performed| on_action(&handle, performed.action_id(), performed.notification().map(|n| n.extra().clone())));
    });
    let (type_id, id, kind) = match notice {
        Notice::Card(id) => (CARD_ACTIONS, id, "card"),
        Notice::Deleted(id) => (DELETED_ACTIONS, id, "deleted"),
    };
    let mut builder = notifications.builder().title(title).body(body).action_type_id(type_id).extra(EXTRA_ID, id).extra(EXTRA_NOTICE, kind);
    if surface == Surface::Notification {
        let settings = app.state::<crate::AppState>().settings();
        if let Some(sound) = crate::notifications::sound_name(&settings, crate::notifications::Category::Recording, mac) {
            builder = builder.sound(sound);
        }
    }
    if let Err(e) = builder.show() {
        eprintln!("[echoledger] the call choice's notification: {e}");
    }
}

/// What a click on a notification does (pure): the call and what to do for one of ours, none for another one.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Act {
    Answer(String, CallChoice),
    Undo(String),
    Open(String),
    /// Not one of the call choice's: shown as any click on a notification is (the main window).
    Other,
}

/// What `action` on a notification with `extra` does (pure).
pub fn act_for(action: &str, extra: Option<&std::collections::HashMap<String, serde_json::Value>>) -> Act {
    let Some(id) = extra.and_then(|e| e.get(EXTRA_ID)).and_then(|v| v.as_str()).map(str::to_string) else { return Act::Other };
    match action {
        TRANSCRIBE => Act::Answer(id, CallChoice::Transcribe),
        DELETE => Act::Answer(id, CallChoice::Delete),
        UNDO => Act::Undo(id),
        _ => Act::Open(id),
    }
}

fn on_action(app: &AppHandle, action: &str, extra: Option<std::collections::HashMap<String, serde_json::Value>>) {
    let act = act_for(action, extra.as_ref());
    // Another notification's own button (none has one yet): left alone.
    if act == Act::Other && action != "tap" {
        return;
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let asking = |id: &str| app.state::<crate::AppState>().after_call.lock().unwrap_or_else(|p| p.into_inner()).card() == Some(id);
        let done = match &act {
            Act::Answer(id, choice) if asking(id) => crate::actions::card_answer(&app, id, *choice),
            // Its card already went (its 8 s were over): Transcribe on what was saved, if it still can be.
            Act::Answer(id, CallChoice::Transcribe) => crate::actions::done_transcribe(&app, id),
            // A click on the notification itself: the call's choice in the main window (Delete there too).
            Act::Open(id) if asking(id) => crate::actions::pending_open(&app, id, false),
            Act::Undo(id) => crate::actions::call_undo(&app, id),
            Act::Answer(..) | Act::Open(_) => {
                crate::actions::navigate(&app, "library", None, false);
                Ok(())
            }
            // A click on any other notification shows the main window, as it did before any notification was followed.
            Act::Other => {
                crate::actions::show_main_from_outside(&app, &[]);
                Ok(())
            }
        };
        if let Err(e) = done {
            // Too late (its time was over): the Library has it.
            eprintln!("[echoledger] the call choice's notification: {e}");
            crate::actions::navigate(&app, "library", None, false);
        }
    });
}

/// What is in front of the person now (best effort; normal when the system does not say).
pub fn front_now() -> Front {
    #[cfg(windows)]
    {
        // SAFETY: a plain query of the shell's state, no arguments.
        let state = unsafe { windows::Win32::UI::Shell::SHQueryUserNotificationState() }.ok().map(|s| s.0);
        front_from_quns(state)
    }
    #[cfg(target_os = "macos")]
    {
        mac::front()
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        Front::Normal
    }
}

#[cfg(target_os = "macos")]
mod mac {
    use super::{Front, Listed, front_from_windows};

    #[link(name = "CoreGraphics", kind = "framework")]
    unsafe extern "C" {
        fn CGGetActiveDisplayList(max: u32, displays: *mut u32, count: *mut u32) -> i32;
    }

    /// Every display's frame (points, the main display's top-left at 0, 0).
    fn displays() -> Vec<(f64, f64, f64, f64)> {
        let mut ids = [0u32; 16];
        let mut count = 0u32;
        // SAFETY: the buffer holds 16 ids and the count is written by the call.
        if unsafe { CGGetActiveDisplayList(ids.len() as u32, ids.as_mut_ptr(), &mut count) } != 0 {
            return Vec::new();
        }
        ids[..(count as usize).min(ids.len())]
            .iter()
            .map(|id| {
                let r = objc2_core_graphics::CGDisplayBounds(*id);
                (r.origin.x, r.origin.y, r.size.width, r.size.height)
            })
            .collect()
    }

    /// The on-screen windows, front to back (the desktop left out).
    fn windows() -> Option<Vec<Listed>> {
        use objc2_core_foundation::{CFDictionary, CFNumber, CFString, CFType};
        use objc2_core_graphics::{CGWindowListCopyWindowInfo, CGWindowListOption, kCGWindowBounds, kCGWindowLayer, kCGWindowOwnerPID};

        fn value<'a>(dict: &'a CFDictionary, key: &CFString) -> Option<&'a CFType> {
            // SAFETY: the key is a CFString; the value, when present, is a CF object the dictionary keeps alive.
            let value = unsafe { dict.value((key as *const CFString).cast()) } as *const CFType;
            unsafe { value.as_ref() }
        }
        fn number_of<'a>(dict: &'a CFDictionary, key: &CFString) -> Option<&'a CFNumber> {
            value(dict, key).and_then(|v| v.downcast_ref::<CFNumber>())
        }
        let list = CGWindowListCopyWindowInfo(CGWindowListOption::OptionOnScreenOnly | CGWindowListOption::ExcludeDesktopElements, 0)?;
        // SAFETY: the window-list keys are constants of CoreGraphics.
        let (pid_key, layer_key, bounds_key) = unsafe { (kCGWindowOwnerPID, kCGWindowLayer, kCGWindowBounds) };
        let mut out = Vec::new();
        for i in 0..list.count() {
            // SAFETY: the index is in range; each value of this array is a CFDictionary the array keeps alive.
            let item = unsafe { list.value_at_index(i) } as *const CFType;
            let Some(dict) = (unsafe { item.as_ref() }).and_then(|t| t.downcast_ref::<CFDictionary>()) else { continue };
            let Some(bounds) = value(dict, bounds_key).and_then(|v| v.downcast_ref::<CFDictionary>()) else { continue };
            let field = |name: &'static str| number_of(bounds, &CFString::from_static_str(name)).and_then(|n| n.as_f64());
            let (Some(x), Some(y), Some(w), Some(h)) = (field("X"), field("Y"), field("Width"), field("Height")) else { continue };
            let pid = number_of(dict, pid_key).and_then(|n| n.as_i64()).unwrap_or(-1);
            let layer = number_of(dict, layer_key).and_then(|n| n.as_i64()).unwrap_or(0);
            out.push(Listed { pid, layer, frame: (x, y, w, h) });
        }
        Some(out)
    }

    pub(super) fn front() -> Front {
        let front_pid = objc2_app_kit::NSWorkspace::sharedWorkspace().frontmostApplication().map(|app| {
            // SAFETY: `processIdentifier` takes nothing and returns the app's pid_t (an i32 on every Mac).
            let pid: i32 = unsafe { objc2::msg_send![&*app, processIdentifier] };
            i64::from(pid)
        });
        let Some(listed) = windows() else { return Front::Normal };
        front_from_windows(front_pid, i64::from(std::process::id()), &listed, &displays())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::after_call::CallGroup;
    use crate::audio::RecordingMode;

    fn input() -> SurfaceInput {
        SurfaceInput { flag_on: true, pill_hidden: false, front: Front::Normal, notifications_on: true }
    }

    fn done(id: &str, kind: CallChoice) -> CallDone {
        CallDone {
            kind,
            id: id.into(),
            title: None,
            caller_name: Some("Ali".into()),
            source_app: "whatsapp".into(),
            mode: RecordingMode::Call,
            duration_ms: 158_000,
            until: "2026-12-11T10:00:08+00:00".into(),
            offer_always: None,
            offer_rule: None,
        }
    }

    fn asking(id: &str) -> AfterCallState {
        let item = crate::pending::PendingItem {
            id: id.into(),
            source_app: "whatsapp".into(),
            auto: true,
            mode: RecordingMode::Call,
            title: None,
            client_id: None,
            client_name: None,
            started_at: "2026-12-11T09:57:22Z".into(),
            ended_at: "2026-12-11T10:00:00Z".into(),
            duration_ms: 158_000,
            first_line: None,
            deadline_at: Some("2026-12-11T10:00:08Z".into()),
            language: None,
            caller_name: Some("Ali".into()),
            screens: 0,
            restored_delete: false,
        };
        AfterCallState { ask: Some(item), ..Default::default() }
    }

    #[test]
    fn with_the_flag_off_everything_is_as_before() {
        for front in [Front::Normal, Front::FullScreen, Front::Presenting] {
            for pill_hidden in [false, true] {
                let off = SurfaceInput { flag_on: false, pill_hidden, front, notifications_on: true };
                assert_eq!(surface(off), Surface::Classic);
            }
        }
        assert!(!Surface::Classic.compact());
        // Classic always draws the window, whatever it shows.
        for state in [asking("a"), AfterCallState { done: Some(done("a", CallChoice::Audio)), ..Default::default() }, AfterCallState::default()] {
            assert_eq!(render(Surface::Classic, &state, Some("a")), Render::Window);
        }
        assert_eq!(confirm_for(false, CallChoice::Delete), Duration::from_secs(5), "Deleted keeps its 5 s");
        assert_eq!(confirm_for(false, CallChoice::Transcribe), Duration::from_secs(5));
    }

    #[test]
    fn the_card_a_notification_or_a_quiet_one() {
        assert_eq!(surface(input()), Surface::Card, "the pill on screen: the small card next to it");
        assert_eq!(surface(SurfaceInput { pill_hidden: true, ..input() }), Surface::Notification, "the pill hidden: a notification");
        assert_eq!(surface(SurfaceInput { pill_hidden: true, notifications_on: false, ..input() }), Surface::Card, "notifications off: the card all the same");
        for front in [Front::FullScreen, Front::Presenting] {
            assert_eq!(surface(SurfaceInput { front, ..input() }), Surface::QuietNotification, "{front:?}: no card, a quiet notification");
            assert_eq!(surface(SurfaceInput { front, pill_hidden: true, ..input() }), Surface::QuietNotification);
            assert_eq!(surface(SurfaceInput { front, notifications_on: false, ..input() }), Surface::Silent, "{front:?} with notifications off: nothing");
        }
        assert!(Surface::Card.compact() && Surface::Notification.compact() && Surface::QuietNotification.compact() && Surface::Silent.compact());
    }

    #[test]
    fn what_each_state_turns_into() {
        let card = asking("a");
        assert_eq!(render(Surface::Card, &card, Some("a")), Render::Window);
        assert_eq!(render(Surface::Notification, &card, Some("a")), Render::Notice(Notice::Card("a".into())));
        assert_eq!(render(Surface::QuietNotification, &card, Some("a")), Render::Notice(Notice::Card("a".into())));
        assert_eq!(render(Surface::Silent, &card, Some("a")), Render::Nothing, "its 8 s end in audio only");
        let held = AfterCallState { held: vec![done("b", CallChoice::Delete)], ..card.clone() };
        assert_eq!(render(Surface::Notification, &held, Some("a")), Render::Window, "rows held under it need the window for their Undo");

        let deleted = AfterCallState { done: Some(done("a", CallChoice::Delete)), ..Default::default() };
        assert_eq!(render(Surface::Card, &deleted, Some("a")), Render::Window, "Deleted · Undo on the same card");
        assert_eq!(render(Surface::Notification, &deleted, Some("a")), Render::Notice(Notice::Deleted("a".into())));
        assert_eq!(render(Surface::QuietNotification, &deleted, Some("a")), Render::Notice(Notice::Deleted("a".into())));
        assert_eq!(render(Surface::Silent, &deleted, Some("a")), Render::Window, "a Delete's Undo is never out of reach");

        let audio = AfterCallState { done: Some(done("a", CallChoice::Audio)), ..Default::default() };
        assert_eq!(render(Surface::Card, &audio, Some("a")), Render::Nothing, "Esc or its time over: the card goes");
        assert_eq!(render(Surface::Card, &audio, None), Render::Window, "chosen on the pill: its confirmation shows");
        assert_eq!(render(Surface::Notification, &audio, None), Render::Nothing);
        let transcribing = AfterCallState { done: Some(done("a", CallChoice::Transcribe)), ..Default::default() };
        assert_eq!(render(Surface::Card, &transcribing, Some("a")), Render::Window, "Transcribing… · Undo on the card");
        assert_eq!(render(Surface::QuietNotification, &transcribing, Some("a")), Render::Nothing);

        let group = |kind| AfterCallState { group: Some(CallGroup { count: 2, until: String::new(), calls: vec![done("a", CallChoice::Audio), done("b", kind)] }), ..Default::default() };
        assert_eq!(render(Surface::Card, &group(CallChoice::Audio), None), Render::Window);
        assert_eq!(render(Surface::Notification, &group(CallChoice::Audio), None), Render::Nothing);
        assert_eq!(render(Surface::QuietNotification, &group(CallChoice::Delete), None), Render::Window, "a Delete among them: its Undo shows");
        assert_eq!(render(Surface::Notification, &AfterCallState::default(), None), Render::Window, "nothing: the window goes");
    }

    #[test]
    fn deleted_stays_eight_seconds_on_the_small_card() {
        assert_eq!(confirm_for(true, CallChoice::Delete), Duration::from_secs(8));
        assert_eq!(confirm_for(true, CallChoice::Transcribe), Duration::from_secs(5), "Transcribing… keeps its 5 s");
        assert_eq!(confirm_for(true, CallChoice::Audio), Duration::from_secs(5));
    }

    #[test]
    fn the_mouse_over_the_card_holds_its_time_and_leaving_counts_on() {
        let now = Utc::now();
        assert_eq!(time_left(now + chrono::Duration::milliseconds(5_500), now), Duration::from_millis(5_500));
        assert_eq!(time_left(now - chrono::Duration::seconds(1), now), Duration::ZERO, "never below zero");
        assert_eq!(time_left(now + chrono::Duration::seconds(60), now), Duration::from_secs(8), "a held card has its 8 s at most");

        let mut hover = Hover::default();
        assert!(hover.enter("a", Duration::from_millis(5_500)));
        assert!(!hover.enter("a", Duration::from_millis(100)), "held already: the time it had is kept");
        assert_eq!(hover.holding(), Some("a"));
        assert_eq!(hover.leave("b"), None, "another card's leave changes nothing");
        assert_eq!(hover.leave("a"), Some(Duration::from_millis(5_500)), "it counts on from where it was");
        assert_eq!(hover.leave("a"), None, "once");
        assert!(hover.enter("a", Duration::from_millis(300)));
        assert_eq!(hover.leave("a"), Some(RESUME_FLOOR), "never gone the moment the mouse leaves");
        assert!(HOVER_HOLD >= Duration::from_secs(30), "a card held long enough to read, never for ever");
    }

    #[test]
    fn the_card_sits_next_to_the_pill_toward_the_middle_and_on_screen() {
        let area = WorkArea { x: 0, y: 25, w: 1500, h: 950 };
        let size = (344, 96);
        let pill_size = (352, 84);
        // The pill at the top centre: under it, centred.
        let (x, y) = card_spot(area, (574, 33), pill_size, 48, size, 4);
        assert_eq!((x, y), (574 + 176 - 172, 33 + 48 + 4));
        // At the bottom centre: above it.
        let (_, y) = card_spot(area, (574, 880), pill_size, 48, size, 4);
        assert_eq!(y, 880 - 96 - 4);
        // On the left edge: to its right, level with it; on the right edge: to its left.
        let (x, y) = card_spot(area, (8, 400), pill_size, 48, size, 4);
        assert_eq!((x, y), (8 + 352 + 4, 400 + (48 - 96) / 2));
        let (x, _) = card_spot(area, (1140, 400), pill_size, 48, size, 4);
        assert_eq!(x, 1140 - 344 - 4);
        // Never off screen, wherever the pill is.
        for pill in [(-200, -200), (1400, 900), (0, 25), (1148, 891), (700, 2000)] {
            let (x, y) = card_spot(area, pill, pill_size, 48, size, 4);
            assert!(x >= area.x && y >= area.y && x + size.0 as i32 <= area.x + area.w as i32 && y + size.1 as i32 <= area.y + area.h as i32, "{pill:?}");
        }
        // A second display to the right: the card stays on the pill's display.
        let right = WorkArea { x: 1500, y: 0, w: 1920, h: 1080 };
        let (x, _) = card_spot(right, (1500 + 784, 8), pill_size, 48, size, 4);
        assert!(x >= right.x);
    }

    #[test]
    fn the_window_is_the_card_and_room_for_its_shadow() {
        assert_eq!(CARD, (320.0, 72.0));
        assert_eq!(window_size(&asking("a")), WINDOW);
        assert_eq!(window_size(&AfterCallState { done: Some(done("a", CallChoice::Delete)), ..Default::default() }), WINDOW);
        let held = AfterCallState { held: vec![done("b", CallChoice::Delete), done("c", CallChoice::Audio)], ..asking("a") };
        assert!(window_size(&held).1 >= WINDOW.1 + 2.0 * crate::overlay::ROW_LOGICAL, "rows held under it fit");
        let offer = CallDone { offer_always: Some(crate::settings::AfterEachCall::AlwaysTranscribe), ..done("a", CallChoice::Transcribe) };
        assert_eq!(window_size(&AfterCallState { done: Some(offer), ..Default::default() }).1, WINDOW.1 + crate::overlay::ROW_LOGICAL);
        let many = AfterCallState { group: Some(CallGroup { count: 12, until: String::new(), calls: (0..12).map(|i| done(&i.to_string(), CallChoice::Delete)).collect() }), ..Default::default() };
        assert_eq!(window_size(&many).1, crate::overlay::REVIEW_MAX_HEIGHT);
    }

    #[test]
    fn in_urdu_and_at_the_largest_text_size_the_whole_card_is_in_its_window() {
        use crate::overlay::{REVIEW_MAX_HEIGHT, TEXT_SCALE_MAX, scaled_size};
        // What the page measures of the Urdu card (scripts/ux12Card.mjs: Nastaliq's lines and buttons, its shadow's
        // room): taller than the window counted for English.
        let urdu = 104.0;
        assert!(urdu > WINDOW.1, "the fixed window cuts the Urdu card off (its bottom corners and shadow)");
        let window = |base: f64, text: f64| scaled_size((WINDOW.0, base), text).1;
        // 100 %: the window grows to what was drawn.
        let at_100 = fitted_height(urdu, WINDOW.1, WINDOW.1, 1.0);
        assert!(window(at_100, 1.0) >= urdu, "{at_100}");
        // Windows' largest text size (225 %, the window at twice its size): a web view that zooms with the text draws
        // the card twice as big in points; the window then holds the whole card at that size.
        for text in [2.25, TEXT_SCALE_MAX] {
            let shown = window(WINDOW.1, text);
            let base = fitted_height(urdu, WINDOW.1, shown, text);
            assert!(window(base, text) >= urdu * shown / WINDOW.1, "zoomed at {text}: {base}");
            // A web view that keeps its CSS px: the Urdu card fits the larger window as it is; nothing grows.
            assert_eq!(fitted_height(urdu, shown, shown, text), WINDOW.1, "not zoomed at {text}");
            // Drawn even taller than that larger window (a long Urdu line wrapped): it grows to hold it.
            let tall = shown + 40.0;
            assert!(window(fitted_height(tall, shown, shown, text), text) >= tall);
        }
        // English fits the window it had: nothing changes.
        assert_eq!(fitted_height(84.0, WINDOW.1, WINDOW.1, 1.0), WINDOW.1);
        // Never past the most the window gets (it scrolls then, as the larger card does), nor anything from a broken
        // measure.
        assert_eq!(fitted_height(5000.0, WINDOW.1, WINDOW.1, 1.0), REVIEW_MAX_HEIGHT);
        for (needed, view, shown, text) in [(f64::NAN, 96.0, 96.0, 1.0), (128.0, 0.0, 96.0, 1.0), (128.0, 96.0, 96.0, f64::INFINITY), (-5.0, 96.0, 96.0, 1.0)] {
            let base = fitted_height(needed, view, shown, text);
            assert!((WINDOW.1..=REVIEW_MAX_HEIGHT).contains(&base), "{needed} {view} {shown} {text}: {base}");
        }
    }

    #[test]
    fn what_is_in_front_on_windows() {
        assert_eq!(front_from_quns(Some(2)), Front::FullScreen, "QUNS_BUSY");
        assert_eq!(front_from_quns(Some(3)), Front::FullScreen, "QUNS_RUNNING_D3D_FULL_SCREEN");
        assert_eq!(front_from_quns(Some(4)), Front::Presenting, "QUNS_PRESENTATION_MODE");
        for normal in [Some(1), Some(5), Some(6), Some(7), None] {
            assert_eq!(front_from_quns(normal), Front::Normal, "{normal:?}");
        }
    }

    #[test]
    fn what_is_in_front_on_a_mac() {
        let displays = [(0.0, 0.0, 1512.0, 982.0), (1512.0, 0.0, 1920.0, 1080.0)];
        let full = Listed { pid: 42, layer: 0, frame: (1512.0, 0.0, 1920.0, 1080.0) };
        let zoomed = Listed { pid: 42, layer: 0, frame: (0.0, 25.0, 1512.0, 957.0) };
        let slides = Listed { pid: 42, layer: 1000, frame: (0.0, 0.0, 1512.0, 982.0) };
        assert_eq!(front_from_windows(Some(42), 7, &[full], &displays), Front::FullScreen, "full screen on either display");
        assert_eq!(front_from_windows(Some(42), 7, &[zoomed], &displays), Front::Normal, "a window filling the screen under the menu bar is no full screen");
        assert_eq!(front_from_windows(Some(42), 7, &[zoomed, slides], &displays), Front::Presenting);
        assert_eq!(front_from_windows(Some(9), 7, &[full, slides], &displays), Front::Normal, "only the app in front counts");
        assert_eq!(front_from_windows(Some(7), 7, &[Listed { pid: 7, ..full }], &displays), Front::Normal, "EchoLedger itself in front");
        assert_eq!(front_from_windows(None, 7, &[full], &displays), Front::Normal);
        assert_eq!(front_from_windows(Some(42), 7, &[full], &[]), Front::Normal, "no display known");
    }

    #[test]
    fn its_words_and_its_buttons() {
        assert_eq!(duration_text(158_000), "2:38");
        assert_eq!(duration_text(2_000), "0:02");
        assert_eq!(duration_text(100_000), "1:40");
        assert_eq!(duration_text(3_753_400), "1:02:33");
        assert_eq!(duration_text(0), "0:00");
        assert_eq!(duration_text(1_600), "0:02", "rounded as the window rounds");
        assert_eq!(notice_actions(&Notice::Card("a".into()), false), vec!["transcribe", "delete"], "Windows: Transcribe and Delete");
        assert_eq!(notice_actions(&Notice::Card("a".into()), true), vec!["transcribe"], "a Mac: Transcribe, and a click opens the choice");
        assert_eq!(notice_actions(&Notice::Deleted("a".into()), true), vec!["undo"]);
        let ours = std::collections::HashMap::from([(EXTRA_ID.to_string(), serde_json::json!("rec-1"))]);
        assert_eq!(act_for("transcribe", Some(&ours)), Act::Answer("rec-1".into(), CallChoice::Transcribe));
        assert_eq!(act_for("delete", Some(&ours)), Act::Answer("rec-1".into(), CallChoice::Delete));
        assert_eq!(act_for("undo", Some(&ours)), Act::Undo("rec-1".into()));
        assert_eq!(act_for("tap", Some(&ours)), Act::Open("rec-1".into()));
        assert_eq!(act_for("tap", None), Act::Other, "another notification: as before");
        assert_eq!(act_for("tap", Some(&std::collections::HashMap::new())), Act::Other);
    }

    #[test]
    fn its_words_are_the_window_s_lines_in_urdu() {
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        let known = crate::words::known();
        for line in [":name · :duration saved", "Transcribe", "Delete", "Undo", "Deleted", "Call"] {
            assert!(known.iter().any(|k| k == line), "{line:?} is a core line");
            assert!(catalogue.contains_key(line), "{line:?} has Urdu");
        }
        let urdu = crate::words::Words { language: "ur".into(), lines: std::collections::HashMap::from([(":name · :duration saved".to_string(), catalogue[":name · :duration saved"].clone())]) };
        assert_eq!(crate::words::tr_with_in(&urdu, ":name · :duration saved", &[("name", "Ali"), ("duration", "2:38")]), "\u{2068}Ali\u{2069} · \u{2068}2:38\u{2069} محفوظ");
    }
}
