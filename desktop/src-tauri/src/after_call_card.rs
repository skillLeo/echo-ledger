//! The small after-call card (interface flag `v21_aftercall_card`): the call choice's card at 320 × 72 beside the
//! recording pill, "(the app's logo) Ali · 2:38 saved" over [Transcribe] and a quiet Delete. What each choice does stays
//! the call choice's own (`after_call`, `actions`: the outcome, the Undo time, the pending decisions); this module only
//! decides where and how it shows:
//!
//! - the card in the after-call window, small, next to the drawn pill toward the middle of the screen ([`card_spot`]);
//! - with the pill hidden, a notification with Transcribe and Delete instead (a Mac's has Transcribe, and a click on
//!   it opens the choice: [`MAC_MENU`]); with a full-screen app in front, no card, only the same notification without
//!   a sound ([`surface`], [`render`]); never the window then;
//! - with EchoLedger's windows hidden (Hide EchoLedger windows, a screen share) or a presentation in front, nothing at
//!   all: no card and no notification, since either would put the call's name on the shared screen (asked again right
//!   before a notification shows: [`Center::hidden`]);
//! - Delete shows "Deleted · Undo" on the same card for 8 s ([`DELETED_SECONDS`]), as every confirmation now lasts;
//! - the mouse over the card holds its 8 s ([`Hover`], followed by the click-through poll: [`pointer`]); doing nothing
//!   saves the audio only and the card goes;
//! - its ×, Esc or two fingers sideways on a trackpad close it, in every state it has: the card is off the screen and
//!   nothing else happens ([`Showing::close`]). The call goes on as if nobody had touched the card: its time runs on, a
//!   choice made stays made, and nothing is stopped, undone, confirmed or deleted by closing.
//!
//! What shows is decided once, when the window has something to show after having nothing, and kept until it is empty
//! again, so a card never turns into a notification under the person ([`Showing`]). With the flag off the decision is
//! [`Surface::Classic`]: the after-call window shows exactly what it showed before.
//!
//! The notifications go through their own path ([`post`]): only they are followed for a click, at most [`MAX_WAITING`]
//! at a time, a newer one taking the oldest back. A Mac's waits on a thread that ends when it is clicked or leaves the
//! Notification Centre; a Windows toast answers through its own events, with no thread, and is taken back by its tag
//! (once its time on screen is over too: [`ACTION_CENTRE_ANSWERS`]). Both go once EchoLedger's windows go off the
//! screen ([`withdraw_waiting`]); an earlier run's toasts go at the start ([`clear_left_over`]). The notification plugin gets no action
//! handler, so every other notification of the app is shown and forgotten as before.

use std::collections::VecDeque;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, OnceLock};
use std::time::Duration;

use chrono::{DateTime, Utc};
use tauri::{AppHandle, Manager};

use crate::after_call::{AfterCallState, CallChoice, CallDone};
use crate::audio::RecordingMode;
use crate::overlay::geometry::{RectPx, WorkArea, clamp_into};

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
/// The most call-choice notifications waiting for a click at once; a newer one takes the oldest back.
pub const MAX_WAITING: usize = 3;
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
    /// The pill is hidden: a notification with Transcribe and Delete, nothing on screen.
    Notification,
    /// A full-screen app is in front: the same notification without a sound, nothing on screen.
    QuietNotification,
    /// A full-screen app is in front and notifications are off: nothing on screen and no notification, but for a
    /// Delete's Undo, quietly.
    Muted,
    /// EchoLedger's windows are hidden (the person's Hide EchoLedger windows, a screen share) or a presentation is in
    /// front: nothing at all, no window and no notification; the card's time ends in audio only.
    Silent,
}

impl Surface {
    /// The window draws the small card (its size and look).
    pub fn compact(self) -> bool {
        self != Surface::Classic
    }

    /// The call choice goes in notifications.
    pub fn notifies(self) -> bool {
        matches!(self, Surface::Notification | Surface::QuietNotification)
    }

    /// Its notifications make no sound.
    pub fn quiet(self) -> bool {
        matches!(self, Surface::QuietNotification | Surface::Muted)
    }
}

/// What the decision depends on.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct SurfaceInput {
    pub flag_on: bool,
    /// EchoLedger's windows are off the screen now (`privacy::Privacy::concealed`: the person hid them, or a screen
    /// share was detected).
    pub concealed: bool,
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
    // Hidden or presenting: the call's name never goes on a shared screen, not even in a notification.
    if input.concealed || input.front == Front::Presenting {
        return Surface::Silent;
    }
    if input.front == Front::FullScreen {
        return if input.notifications_on { Surface::QuietNotification } else { Surface::Muted };
    }
    if input.pill_hidden && input.notifications_on { Surface::Notification } else { Surface::Card }
}

/// The surface kept for what shows now, at the moment it is drawn or sent (pure): EchoLedger hidden or a presentation
/// in front since it was decided (`private`: a share began) silences its notifications as well. The card itself stays:
/// its window follows the privacy rules as every window does.
pub fn kept_private(kept: Surface, private: bool) -> Surface {
    if private && !matches!(kept, Surface::Classic | Surface::Card) { Surface::Silent } else { kept }
}

/// A notification in place of the card.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Notice {
    /// The card's choice for the call `id`: Transcribe and Delete.
    Card(String),
    /// "Deleted" with Undo for the call `id`.
    Deleted(String),
    /// Back-to-back calls ("2 calls saved as audio", "2 calls"), `newest` the last of them: Review.
    Group { newest: String, count: usize },
}

/// What one after-call state turns into.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Render {
    /// The after-call window shows it (or goes, when it is empty).
    Window,
    /// Notifications instead (sent once each), and no window.
    Notices(Vec<Notice>),
    /// No window and no notification.
    Nothing,
}

/// What `state` turns into on `surface` (pure). `asked`: the call whose card was shown since the window last had nothing,
/// whose audio-only confirmation (its 8 s over) is the card going away, not one more thing to read.
///
/// Away from the card, the window never opens: a pending Delete's Undo goes in a notification of its own (with
/// notifications off too, quietly), whether it is a confirmation, a row held under a card or a row of the grouped card;
/// back-to-back calls are one notification. Silent sends nothing at all.
pub fn render(surface: Surface, state: &AfterCallState, asked: Option<&str>) -> Render {
    if state.is_empty() || surface == Surface::Classic {
        return Render::Window;
    }
    if surface == Surface::Card {
        return match &state.done {
            Some(done) if state.ask.is_none() && state.group.is_none() && done.kind == CallChoice::Audio && asked == Some(done.id.as_str()) => Render::Nothing,
            _ => Render::Window,
        };
    }
    if surface == Surface::Silent {
        return Render::Nothing;
    }
    let deletes = |calls: &[CallDone]| calls.iter().filter(|c| c.kind == CallChoice::Delete).map(|c| Notice::Deleted(c.id.clone())).collect::<Vec<_>>();
    let mut notices = Vec::new();
    if let Some(ask) = &state.ask {
        notices.extend(deletes(&state.held));
        if surface.notifies() {
            notices.push(Notice::Card(ask.id.clone()));
        }
    } else if let Some(group) = &state.group {
        notices.extend(deletes(&group.calls));
        if let Some(newest) = group.calls.last().filter(|_| surface.notifies()) {
            notices.push(Notice::Group { newest: newest.id.clone(), count: group.count.max(group.calls.len()) });
        }
    } else if let Some(done) = state.done.as_ref().filter(|d| d.kind == CallChoice::Delete) {
        notices.push(Notice::Deleted(done.id.clone()));
    }
    if notices.is_empty() { Render::Nothing } else { Render::Notices(notices) }
}

/// How long a confirmation of `kind` stays (pure): Deleted on the small card 8 s, everything else
/// [`crate::after_call::CONFIRM_SECONDS`] (8 s too since every call's Undo lasts 8 s).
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

/// The recording pill's own shape as it was last drawn (PILL-01…04: one pill, drawn against one edge of its window, the
/// top, or the bottom when it opens upwards): CSS px across from the window's left and in from that edge. Kept while the
/// pill shows, so the card still finds it once the pill has closed with its recording (its page then marks nothing).
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct PillShape {
    pub x: f64,
    pub from_edge: f64,
    pub w: f64,
    pub h: f64,
    pub up: bool,
}

static PILL_SHAPE: Mutex<Option<PillShape>> = Mutex::new(None);

/// The pill among what its page marks interactive (pure): the region against the edge it is drawn at, the window's
/// top, or its bottom (`height` CSS px down) when it opens upwards (`up`); its menu, notices and warnings lie beyond it.
pub fn pill_shape(regions: &[RectPx], height: f64, up: bool) -> Option<PillShape> {
    let drawn = regions.iter().filter(|r| r.w > 0.0 && r.h > 0.0 && r.x.is_finite() && r.y.is_finite());
    let pill = if up { drawn.max_by(|a, b| (a.y + a.h).total_cmp(&(b.y + b.h))) } else { drawn.min_by(|a, b| a.y.total_cmp(&b.y)) }?;
    let from_edge = if up { height - (pill.y + pill.h) } else { pill.y };
    from_edge.is_finite().then_some(PillShape { x: pill.x, from_edge, w: pill.w, h: pill.h, up })
}

/// What the click-through poll saw the pill drawn as: its page's regions, its window's height in CSS px, which way it
/// opens.
pub fn pill_drawn(regions: &[RectPx], height: f64, up: bool) {
    if let Some(shape) = pill_shape(regions, height, up) {
        *PILL_SHAPE.lock().unwrap_or_else(|p| p.into_inner()) = Some(shape);
    }
}

/// The pill as it was last drawn, if it was.
pub fn last_pill() -> Option<PillShape> {
    *PILL_SHAPE.lock().unwrap_or_else(|p| p.into_inner())
}

/// The pill as it is drawn (pure): the frame `(x, y, width, height)` of its `shape` (see [`PillShape`]; `unit` window
/// units for each CSS px: 1 on a Mac, the scale on Windows) in the pill window at `origin` of `size` now; without one,
/// the top `visible` of the window.
pub fn drawn_pill(origin: (i32, i32), size: (u32, u32), shape: Option<PillShape>, unit: f64, visible: u32) -> (i32, i32, u32, u32) {
    let unit = if unit.is_finite() && unit > 0.0 { unit } else { 1.0 };
    let Some(s) = shape.filter(|s| s.w > 0.0 && s.h > 0.0 && s.x.is_finite() && s.from_edge.is_finite()) else {
        return (origin.0, origin.1, size.0, visible.min(size.1));
    };
    let at = |v: f64| (v * unit).round() as i32;
    let top = if s.up { origin.1 + size.1 as i32 - at(s.from_edge + s.h) } else { origin.1 + at(s.from_edge) };
    (origin.0 + at(s.x), top, at(s.w).max(1) as u32, at(s.h).max(1) as u32)
}

/// Where the small card's window goes (pure): next to the drawn pill (`pill`: x, y, width, height, see [`drawn_pill`]),
/// on the side of the middle of the screen, the card itself `gap` from it (its window has `room` for the shadow around
/// it, which may lie over the pill's edge: it lets clicks through). A pill in the middle third across has it under the
/// pill (above it when the pill is in the lower half, or when there is no room below); a pill in an outer third has it
/// beside the pill toward the middle, level with the pill. Always inside `area`.
pub fn card_spot(area: WorkArea, pill: (i32, i32, u32, u32), size: (u32, u32), gap: i32, room: i32) -> (i32, i32) {
    let (w, h) = (size.0 as i32, size.1 as i32);
    let (x, y, width, height) = (pill.0, pill.1, pill.2 as i32, pill.3 as i32);
    let gap = gap - room;
    let middle_x = x + width / 2;
    let third = area.w as i32 / 3;
    let spot = if middle_x < area.x + third {
        (x + width + gap, y + (height - h) / 2)
    } else if middle_x > area.x + area.w as i32 - third {
        (x - w - gap, y + (height - h) / 2)
    } else {
        let below = y + height + gap;
        let above = y - h - gap;
        let low = y + height / 2 > area.y + area.h as i32 / 2;
        let fits_below = below + h <= area.y + area.h as i32;
        let fits_above = above >= area.y;
        let y = if (low && fits_above) || !fits_below { above } else { below };
        (middle_x - w / 2, y)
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

    /// The card's new deadline as the mouse comes over it (`over`) or leaves it at `now`: over it, [`HOVER_HOLD`] from
    /// now (the time it had, from its deadline `keep_at`, kept for later); off it, that time from now. None when nothing
    /// changes: held already, not held, or nothing to hold.
    pub fn deadline(&mut self, id: &str, over: bool, keep_at: Option<DateTime<Utc>>, now: DateTime<Utc>) -> Option<DateTime<Utc>> {
        let after = |wait: Duration| now + chrono::Duration::from_std(wait).unwrap_or_default();
        if over {
            let keep_at = keep_at?;
            self.enter(id, time_left(keep_at, now)).then(|| after(HOVER_HOLD))
        } else {
            self.leave(id).map(after)
        }
    }
}

static HOVER: Mutex<Hover> = Mutex::new(Hover { held: None });

fn lock<T>(mutex: &Mutex<T>) -> std::sync::MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(|p| p.into_inner())
}

/// [`Hover::deadline`] for the card on screen.
pub fn hover_deadline(id: &str, over: bool, keep_at: Option<DateTime<Utc>>, now: DateTime<Utc>) -> Option<DateTime<Utc>> {
    lock(&HOVER).deadline(id, over, keep_at, now)
}

/// The mouse left the card of `id`: the time it counts on from now, when it held it.
pub fn hover_leave(id: &str) -> Option<Duration> {
    lock(&HOVER).leave(id)
}

fn hover_holding(id: &str) -> bool {
    lock(&HOVER).holding() == Some(id)
}

/// The mouse over the Undo confirmation or the grouped card (named by its calls' ids), as [`HOVER`] for the card asking.
static UNDO_HOVER: Mutex<Hover> = Mutex::new(Hover { held: None });

/// How long the confirmation or grouped card named `key`, with `left` to go, stays from now as the mouse comes over it
/// (`over`: [`HOVER_HOLD`]) or leaves it (what the held card had left, at least [`RESUME_FLOOR`]; a grouped card that
/// card joined meanwhile, the longer of that and its own `left`); none when nothing changes.
pub fn undo_hover_wait(key: &str, over: bool, left: Duration) -> Option<Duration> {
    let mut hover = lock(&UNDO_HOVER);
    if over {
        return hover.enter(key, left).then_some(HOVER_HOLD);
    }
    // Leaving the card shown now lets go of the one held, also when that one's calls were grouped into it meanwhile; then
    // the grouped card keeps its own time when that is longer, so a call that joined it never loses any.
    let held = hover.holding().filter(|held| ids_within(held, key)).map(str::to_string)?;
    let held_left = hover.leave(&held)?;
    Some(if held == key { held_left } else { held_left.max(left) })
}

/// Whether every call of the card named `held` is on the card named `shown` (pure; both name their calls' ids, joined
/// by commas): a confirmation held under the mouse and then grouped with another call is still the card it leaves.
pub fn ids_within(held: &str, shown: &str) -> bool {
    let shown: Vec<&str> = shown.split(',').collect();
    held.split(',').all(|id| shown.contains(&id))
}

/// Nothing to hold any more (the confirmation or grouped card went while the mouse was over it).
pub fn undo_hover_forget() {
    lock(&UNDO_HOVER).held = None;
}

fn undo_holding() -> bool {
    lock(&UNDO_HOVER).holding().is_some()
}

/// The card's own menu (Reset position) is open: the card's time waits, wherever the mouse goes meanwhile.
static MENU: AtomicBool = AtomicBool::new(false);
/// What the mouse was last said to do, by the page, the poll or the cursor's check: over the card, or off it.
static OVER: AtomicBool = AtomicBool::new(false);

/// The card's menu opened or closed (or its card went): what the mouse was last said to do, for the card's time from now.
pub fn menu(open: bool) -> bool {
    MENU.store(open, Ordering::SeqCst);
    OVER.load(Ordering::SeqCst)
}

/// Whether the card's time waits now that the mouse is said to be `over` it or off it: also off it while its menu is open.
pub fn waits(over: bool) -> bool {
    OVER.store(over, Ordering::SeqCst);
    over || menu_open()
}

fn menu_open() -> bool {
    MENU.load(Ordering::SeqCst)
}

/// While the Undo confirmation or grouped card is held, the cursor is checked a few times a second, as for the card
/// asking ([`watch_hover`]): once it is off the window and the card's menu is closed, it counts on.
pub fn watch_undo_hover(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let mut away = 0;
        while undo_holding() {
            tokio::time::sleep(Duration::from_millis(250)).await;
            match crate::overlay::cursor_over(&app, crate::overlay::REVIEW) {
                _ if menu_open() => away = 0,
                Some(true) => away = 0,
                Some(false) | None => away += 1,
            }
            if away >= 2 && undo_holding() {
                if let Err(e) = crate::actions::undo_hover(&app, false) {
                    eprintln!("[echoledger] the Undo card's hover: {e}");
                }
                return;
            }
        }
    });
}

/// While the card of `id` is held, the cursor is checked a few times a second: once it is off the window (the page's
/// own pointer-leave can be missed in a window that lets clicks through around the card) and the card's menu is closed,
/// the card counts on.
pub fn watch_hover(app: &AppHandle, id: &str) {
    let (app, id) = (app.clone(), id.to_string());
    tauri::async_runtime::spawn(async move {
        let mut away = 0;
        while hover_holding(&id) {
            tokio::time::sleep(Duration::from_millis(250)).await;
            match crate::overlay::cursor_over(&app, crate::overlay::REVIEW) {
                _ if menu_open() => away = 0,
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

/// The pointer was over the small card's hit region at the click-through poll's last look.
static POINTER: AtomicBool = AtomicBool::new(false);
/// What the poll's news of the pointer does (the card's hold), set when the small card first shows.
static ON_POINTER: OnceLock<Box<dyn Fn(bool) + Send + Sync>> = OnceLock::new();

/// Whether `inside` is news after the last look (`last`, which keeps it).
fn pointer_moved(last: &AtomicBool, inside: bool) -> bool {
    last.swap(inside, Ordering::SeqCst) != inside
}

/// The click-through poll's look at the pointer over the small card's hit region (`overlay::spawn_clickthrough_poll`,
/// about 30 times a second): coming onto it holds the card's time and leaving it counts on, as the page's own pointer
/// events do where the window gets them (never on a Mac, where it is never the key window).
pub fn pointer(inside: bool) {
    if pointer_moved(&POINTER, inside)
        && let Some(follow) = ON_POINTER.get()
    {
        follow(inside);
    }
}

/// The card's hold follows the poll's news of the pointer from now on (once, with the app).
fn follow_pointer(app: &AppHandle) {
    ON_POINTER.get_or_init(|| {
        let app = app.clone();
        Box::new(move |inside: bool| {
            let card = app.state::<crate::AppState>().after_call.lock().unwrap_or_else(|p| p.into_inner()).card().map(str::to_string);
            // Leaving a card answered or gone meanwhile still lets go of it.
            let Some(id) = card.or_else(|| lock(&HOVER).holding().map(str::to_string)) else {
                // No card asking: the Undo confirmation or the grouped card holds its time the same way.
                if let Err(e) = crate::actions::undo_hover(&app, inside) {
                    eprintln!("[echoledger] the Undo card's hover: {e}");
                }
                return;
            };
            if let Err(e) = crate::actions::card_hover(&app, &id, inside) {
                eprintln!("[echoledger] the small card's hover: {e}");
            }
        })
    });
}

/// What shows since the window last had nothing (pure): decided once, kept until it is empty again.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Showing {
    surface: Option<Surface>,
    /// The call whose card showed meanwhile.
    asked: Option<String>,
    /// The calls whose card the person closed: off the screen until the window has nothing to show or another call
    /// comes to the card.
    closed: Vec<String>,
}

impl Showing {
    /// The surface for `state` (`decide` asked only when nothing showed before) and the call whose card showed; an
    /// empty state ends it and says what it was.
    pub fn latch(&mut self, state: &AfterCallState, decide: impl FnOnce() -> Surface) -> (Surface, Option<String>) {
        if state.is_empty() {
            let was = std::mem::take(self);
            return (was.surface.unwrap_or(Surface::Classic), None);
        }
        let surface = *self.surface.get_or_insert_with(decide);
        if let Some(ask) = &state.ask {
            self.asked = Some(ask.id.clone());
        }
        (surface, self.asked.clone())
    }

    /// The person closed the card with these calls on it. Only the calls the page drew: one that ended meanwhile, never
    /// seen, still shows.
    pub fn close(&mut self, ids: &[String]) {
        for id in ids {
            if !self.closed.contains(id) {
                self.closed.push(id.clone());
            }
        }
    }

    /// Undo pressed somewhere else (the Library): that call's card is asked for again.
    pub fn reopen(&mut self, id: &str) {
        self.closed.retain(|c| c != id);
    }

    /// `state` is a card the person closed: every call on it is one of those. A call not recorded has no recording to
    /// keep a card for; its Not now takes it away.
    pub fn closed(&self, state: &AfterCallState) -> bool {
        let group = state.group.iter().flat_map(|g| &g.calls);
        let mut calls = state.ask.iter().map(|a| &a.id).chain(state.held.iter().chain(&state.done).chain(group).map(|c| &c.id)).peekable();
        state.refused.is_none() && calls.peek().is_some() && calls.all(|id| self.closed.contains(id))
    }

    /// The small card is what shows, or what is about to show (decided now when nothing showed, and kept).
    pub fn compact_now(&mut self, decide: impl FnOnce() -> Surface) -> bool {
        self.surface.get_or_insert_with(decide).compact()
    }

    /// The surface kept now, if any.
    pub fn kept(&self) -> Option<Surface> {
        self.surface
    }
}

static SHOWING: Mutex<Showing> = Mutex::new(Showing { surface: None, asked: None, closed: Vec::new() });

/// The person closed the card with these calls on it (`actions::card_hide`).
pub fn close(ids: &[String]) {
    lock(&SHOWING).close(ids);
}

/// The card of `id` may show again (`actions::call_undo`).
pub fn reopen(id: &str) {
    lock(&SHOWING).reopen(id);
}

/// EchoLedger's windows are off the screen now: the person hid them, or a screen share was detected.
fn concealed_now(app: &AppHandle) -> bool {
    app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.concealed())
}

/// Nothing of the call may go out now on `kept`, decided earlier: EchoLedger's windows are hidden, or (only asked of
/// a surface that sends notifications) a presentation came to the front since.
fn private_now(app: &AppHandle, kept: Surface) -> bool {
    concealed_now(app) || (matches!(kept, Surface::Notification | Surface::QuietNotification | Surface::Muted) && front_now() == Front::Presenting)
}

/// Where the call choice shows now: the flag, the privacy state, the pill, what is in front and the notification
/// settings.
fn decide_now(app: &AppHandle) -> Surface {
    let state = app.state::<crate::AppState>();
    if !crate::ui_flags::cached(&state).is_on(FLAG) {
        return Surface::Classic;
    }
    let settings = state.settings();
    let notifications_on = crate::notifications::allowed(&settings, crate::notifications::Category::Recording, crate::notifications::local_minutes());
    let pill_hidden = state.pill_hidden.load(Ordering::SeqCst);
    let concealed = concealed_now(app);
    surface(SurfaceInput { flag_on: true, concealed, pill_hidden, front: front_now(), notifications_on })
}

/// The decision for a state with something in it (made now when nothing showed before), and the call whose card showed;
/// an empty state ends it, and with it what was sent meanwhile.
fn latch(app: &AppHandle, state: &AfterCallState) -> (Surface, Option<String>) {
    if state.is_empty() {
        lock(&SENT).clear();
    }
    lock(&SHOWING).latch(state, || decide_now(app))
}

/// The small card is what shows, or what is about to show (decided now and kept, so the choice's time and what shows
/// agree): a confirmation's time follows it ([`confirm_for`]). The next state with nothing in it ends it, as any.
pub fn compact_now(app: &AppHandle) -> bool {
    lock(&SHOWING).compact_now(|| decide_now(app))
}

/// What is left on the screen of a card the person closed (pure): nothing, in the look it had.
fn off_screen(surface: Surface) -> AfterCallState {
    AfterCallState { compact: surface.compact(), ..Default::default() }
}

/// What the after-call window draws of `state` on `surface`, and the notifications that go instead (pure).
pub fn drawn(surface: Surface, mut state: AfterCallState, asked: Option<&str>) -> (AfterCallState, Vec<Notice>) {
    state.compact = surface.compact();
    let nothing = AfterCallState { compact: state.compact, ..Default::default() };
    match render(surface, &state, asked) {
        Render::Window => (state, Vec::new()),
        Render::Notices(notices) => (nothing, notices),
        Render::Nothing => (nothing, Vec::new()),
    }
}

/// Shows `state` where the call choice shows now: the after-call window (small or as before), notifications, or
/// nothing. Called for every change of what the after-call window would show (`actions::refresh_after_call`).
pub fn show(app: &AppHandle, state: AfterCallState) {
    let (kept, asked) = latch(app, &state);
    let surface = kept_private(kept, private_now(app, kept));
    let closed = lock(&SHOWING).closed(&state);
    let (window, notices) = if closed { (off_screen(surface), Vec::new()) } else { drawn(surface, state.clone(), asked.as_deref()) };
    // The card asking, and the Undo confirmation or grouped card after it, hold their time while the mouse is over them.
    if !window.is_empty() {
        follow_pointer(app);
    } else {
        // Its window goes, and an open menu with it: the next card starts without one.
        menu(false);
    }
    crate::overlay::show_after_call(app, &window);
    for notice in &notices {
        send_notice(app, surface, &state, notice);
    }
}

/// What the after-call window's page reads when it starts (`commands::after_call_state`): what [`show`] draws of the
/// same state, the small card's look and nothing that went in a notification instead.
pub fn window_state(app: &AppHandle, state: AfterCallState) -> AfterCallState {
    if state.is_empty() {
        let compact = lock(&SHOWING).kept().is_some_and(Surface::compact);
        return AfterCallState { compact, ..state };
    }
    let (kept, asked) = latch(app, &state);
    let surface = kept_private(kept, private_now(app, kept));
    if lock(&SHOWING).closed(&state) {
        return off_screen(surface);
    }
    drawn(surface, state, asked.as_deref()).0
}

/// The notifications' actions.
const TRANSCRIBE: &str = "transcribe";
const DELETE: &str = "delete";
const UNDO: &str = "undo";
const REVIEW: &str = "review";

impl Notice {
    /// What it is about, for one newer about the same to take its place: the call, or the back-to-back calls.
    pub fn subject(&self) -> &str {
        match self {
            Notice::Card(id) | Notice::Deleted(id) => id,
            Notice::Group { .. } => "calls",
        }
    }
}

/// The buttons each notification has (pure): the card's Transcribe and Delete, the confirmation's Undo, back-to-back
/// calls' Review. With `one_button` (a Mac, while [`MAC_MENU`] is off) the card's has Transcribe alone, and a click on
/// the notification itself opens the call's choice in the main window, Delete included.
pub fn notice_actions(notice: &Notice, one_button: bool) -> Vec<&'static str> {
    match notice {
        Notice::Card(_) if one_button => vec![TRANSCRIBE],
        Notice::Card(_) => vec![TRANSCRIBE, DELETE],
        Notice::Deleted(_) => vec![UNDO],
        Notice::Group { .. } => vec![REVIEW],
    }
}

/// Whether a Mac shows two or more actions as one button with a menu (mac-notification-sys's DropdownActions, under
/// [`MENU_TITLE`]). Off until it has run on a real Mac: that path sets private NSUserNotification keys, and an unknown
/// one would throw an Objective-C exception nothing catches. Off, a Mac's notifications keep one button, the path that
/// has run.
pub const MAC_MENU: bool = false;

/// Whether this platform's notifications have one button only: a Mac's, while [`MAC_MENU`] is off.
pub const ONE_BUTTON: bool = cfg!(target_os = "macos") && !MAC_MENU;

/// The title of a Mac's button that holds two or more actions in its menu (with [`MAC_MENU`]: the card's Transcribe
/// and Delete), in the window's language; the Mac's own would say "Options" in English whatever the language.
pub const MENU_TITLE: &str = "Options";

/// A button's words in the window's language.
fn action_title(action: &str) -> String {
    use crate::words::tr;
    match action {
        TRANSCRIBE => tr("Transcribe"),
        DELETE => tr("Delete"),
        REVIEW => tr("Review"),
        _ => tr("Undo"),
    }
}

/// "Ali · 2:38 saved" (pure but for the language): the card's first line.
fn saved_line(name: &str, duration_ms: u64) -> String {
    crate::words::tr_with(":name · :duration saved", &[("name", name), ("duration", &duration_text(duration_ms))])
}

/// The call's name as the card writes it: its title, else who it was with, else "Call"; Record now's recording in the
/// room is a "Recording" (REC-02, `call_guard::recording_mode`).
fn call_name(title: Option<&str>, caller: Option<&str>, mode: RecordingMode, source_app: &str) -> String {
    let in_room = crate::call_guard::recording_mode(mode, source_app).is_some();
    let unnamed = || if in_room { crate::words::tr("Recording") } else { crate::words::tr("Call") };
    title.or(caller).map(str::trim).filter(|s| !s.is_empty()).map_or_else(unnamed, str::to_string)
}

/// The grouped notification's headline, the grouped card's own (callChoice.ts groupHeadline), its number's form as the
/// window's tc() picks it: "3 calls saved as audio" when every call in it is kept as audio, else "3 calls" (never
/// "saved" with a Delete among them).
fn group_headline(calls: &[CallDone]) -> String {
    if !calls.is_empty() && calls.iter().all(|c| c.kind == CallChoice::Audio) {
        crate::words::tr_count(":count calls saved as audio", calls.len())
    } else {
        crate::words::tr_count(":count calls", calls.len())
    }
}

/// The app's name under the first line (Latin, as the app writes it); EchoLedger for an app the core does not name.
fn app_line(source_app: &str) -> String {
    match crate::detect::classify::SourceApp::from_wire(source_app) {
        Some(crate::detect::classify::SourceApp::Other) | None => "EchoLedger".to_string(),
        Some(app) => app.label().to_string(),
    }
}

/// A notification ready to go: what it is about, says and offers.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Outgoing {
    pub notice: Notice,
    /// What makes it new for its subject: the same again is not sent twice.
    pub stamp: String,
    pub title: String,
    pub body: String,
    /// Its buttons: each action and its words.
    pub actions: Vec<(&'static str, String)>,
    /// The sound's name; none for a quiet one.
    pub sound: Option<String>,
}

/// The notification for `notice` out of `state` (pure but for the language), without a sound; none when `state` no
/// longer has what it is about.
pub fn outgoing(notice: &Notice, state: &AfterCallState, one_button: bool) -> Option<Outgoing> {
    let (stamp, title, body) = match notice {
        Notice::Card(id) => {
            let ask = state.ask.as_ref().filter(|a| &a.id == id)?;
            let name = call_name(ask.title.as_deref(), ask.caller_name.as_deref(), ask.mode, &ask.source_app);
            (format!("card:{}", ask.deadline_at.as_deref().unwrap_or_default()), saved_line(&name, ask.duration_ms), app_line(&ask.source_app))
        }
        Notice::Deleted(id) => {
            let grouped = state.group.iter().flat_map(|g| g.calls.iter());
            let done = state.done.iter().chain(state.held.iter()).chain(grouped).find(|d| &d.id == id && d.kind == CallChoice::Delete)?;
            ("deleted".to_string(), crate::words::tr("Deleted"), call_name(done.title.as_deref(), done.caller_name.as_deref(), done.mode, &done.source_app))
        }
        Notice::Group { newest, count } => {
            let calls = state.group.as_ref().map(|g| g.calls.as_slice()).unwrap_or_default();
            let names: Vec<String> = calls.iter().rev().take(3).map(|c| call_name(c.title.as_deref(), c.caller_name.as_deref(), c.mode, &c.source_app)).collect();
            (format!("group:{newest}:{count}"), group_headline(calls), names.join(" · "))
        }
    };
    let actions = notice_actions(notice, one_button).into_iter().map(|a| (a, action_title(a))).collect();
    Some(Outgoing { notice: notice.clone(), stamp, title, body, actions, sound: None })
}

/// Whether a notification stamped `stamp` about `subject` is new (pure; `sent` keeps the last stamp of each subject).
pub fn fresh(sent: &mut Vec<(String, String)>, subject: &str, stamp: &str) -> bool {
    match sent.iter_mut().find(|(s, _)| s == subject) {
        Some((_, last)) if last == stamp => false,
        Some((_, last)) => {
            *last = stamp.to_string();
            true
        }
        None => {
            sent.push((subject.to_string(), stamp.to_string()));
            true
        }
    }
}

/// What was sent since the window last had nothing.
static SENT: Mutex<Vec<(String, String)>> = Mutex::new(Vec::new());

/// The call choice's notifications waiting for a click, oldest first (pure).
#[derive(Debug, Default)]
pub struct Waiting {
    shown: VecDeque<(u64, Outgoing)>,
    next: u64,
}

impl Waiting {
    pub const fn new() -> Self {
        Self { shown: VecDeque::new(), next: 0 }
    }

    /// One more goes out: its number, and the ones it takes back with theirs (an older one about the same subject, and
    /// the oldest past [`MAX_WAITING`]).
    pub fn add(&mut self, notification: Outgoing) -> (u64, Vec<(u64, Outgoing)>) {
        let mut gone = Vec::new();
        let subject = notification.notice.subject().to_string();
        self.shown.retain(|(number, n)| {
            let same = n.notice.subject() == subject;
            if same {
                gone.push((*number, n.clone()));
            }
            !same
        });
        while self.shown.len() >= MAX_WAITING {
            let Some(oldest) = self.shown.pop_front() else { break };
            gone.push(oldest);
        }
        self.next += 1;
        self.shown.push_back((self.next, notification));
        (self.next, gone)
    }

    /// The wait of notification `number` ended (a click, or it left the notification centre).
    pub fn ended(&mut self, number: u64) {
        self.shown.retain(|(n, _)| *n != number);
    }

    /// Every one still waiting, to be taken back: none waits after this.
    pub fn take_all(&mut self) -> Vec<(u64, Outgoing)> {
        self.shown.drain(..).collect()
    }

    pub fn len(&self) -> usize {
        self.shown.len()
    }

    pub fn is_empty(&self) -> bool {
        self.shown.is_empty()
    }
}

static WAITING: Mutex<Waiting> = Mutex::new(Waiting::new());

/// How a notification's wait ends: with the click on it ("tap") or on one of its buttons (that action), or with none
/// once it went without one.
pub type Answered = Box<dyn FnOnce(Option<String>) + Send>;

/// Where the call choice's notifications go.
pub trait Center: Send + Sync + 'static {
    /// Whether [`Center::show`] waits for the answer on the calling thread (a Mac: mac-notification-sys watches the
    /// Notification Centre until it is clicked or gone); otherwise the system calls back and `show` returns at once
    /// (Windows: the toast's Activated and Dismissed events).
    fn waits(&self) -> bool;
    /// Shows `notification`, number `number` among those waiting, and calls `answered` once with how it ended.
    fn show(&self, number: u64, notification: &Outgoing, answered: Answered);
    /// Takes these back from the notification centre (each with its number), which ends their waits.
    fn withdraw(&self, gone: &[(u64, Outgoing)]);
    /// Whether EchoLedger's windows are off the screen now (a screen share, Hide EchoLedger windows): asked right
    /// before a notification shows, which then never does.
    fn hidden(&self) -> bool {
        false
    }
    /// CA-A5: a whole-screen share EchoLedger can't exclude its windows from holds everything off now (with
    /// `ca_privacy_v2`): the notification waits for its end ([`Center::after_share`]) rather than being dropped.
    fn held(&self) -> bool {
        false
    }
    /// Runs `then` once nothing holds EchoLedger off for a share any more (at once when nothing does).
    fn after_share(&self, then: Box<dyn FnOnce() + Send>) {
        then();
    }
}

/// Sends `notification` through `center` and hands `clicked` the action of a click on it. An older one about the same
/// subject, and the oldest past [`MAX_WAITING`], are taken back first, so their waits end too: however many go out in a
/// day, no more than that many wait. A centre that waits does it on a thread of its own, which ends with the click or
/// once the notification leaves the centre; one that calls back has no thread at all. With EchoLedger's windows off the
/// screen by then ([`Center::hidden`]) nothing shows and it ends unanswered.
pub fn post(center: Arc<dyn Center>, waiting: &'static Mutex<Waiting>, notification: Outgoing, clicked: impl FnOnce(String) + Send + 'static) -> std::io::Result<()> {
    let (number, gone) = lock(waiting).add(notification.clone());
    if !gone.is_empty() {
        center.withdraw(&gone);
    }
    let answered: Answered = Box::new(move |action| {
        lock(waiting).ended(number);
        if let Some(action) = action {
            clicked(action);
        }
    });
    // Right before it shows: the windows may have gone off the screen since it was decided.
    let show = move |center: &dyn Center| {
        if center.hidden() {
            answered(None);
        } else {
            center.show(number, &notification, answered);
        }
    };
    let deliver = move |center: Arc<dyn Center>| -> std::io::Result<()> {
        if !center.waits() {
            show(center.as_ref());
            return Ok(());
        }
        std::thread::Builder::new().name("call-choice-notification".into()).spawn(move || show(center.as_ref()))?;
        Ok(())
    };
    // CA-A5: during a whole-screen share that holds EchoLedger off, it waits for the share's end, then shows.
    if center.held() {
        let later = center.clone();
        center.after_share(Box::new(move || {
            if let Err(e) = deliver(later) {
                eprintln!("[echoledger] the call choice's notification after a share: {e}");
            }
        }));
        return Ok(());
    }
    deliver(center)
}

/// Takes back every notification still waiting in `waiting` from `center`: none waits after this.
pub fn withdraw_all(center: &dyn Center, waiting: &Mutex<Waiting>) {
    let gone = lock(waiting).take_all();
    if !gone.is_empty() {
        center.withdraw(&gone);
    }
}

/// EchoLedger's windows just went off the screen (a screen share, Hide EchoLedger windows): the call choice's
/// notifications still waiting are taken back (best effort), since they would put the call's name on the shared screen.
/// Nothing new goes out meanwhile ([`Surface::Silent`]).
pub fn withdraw_waiting(app: &AppHandle) {
    withdraw_all(&System { app: app.clone() }, &WAITING);
    // Windows: the whole group, any left by an earlier run too.
    #[cfg(windows)]
    win::clear(&win::app_id(app));
}

/// At the start: the call choice's toasts an earlier run left in the Action Centre go (Windows). Nothing answers them
/// now, and this run's numbers, which start again, would reuse their tags.
pub fn clear_left_over(app: &AppHandle) {
    #[cfg(windows)]
    win::clear(&win::app_id(app));
    #[cfg(not(windows))]
    let _ = app;
}

/// The toast Windows shows for `n` (pure): its title and line, its buttons (each answers with its action as the toast's
/// arguments; a click on the toast itself has none), and its sound, the system's default or none.
pub fn toast_xml(n: &Outgoing) -> String {
    let mut xml = format!("<toast><visual><binding template=\"ToastGeneric\"><text>{}</text><text>{}</text></binding></visual>", xml_text(&n.title), xml_text(&n.body));
    match n.sound.as_deref() {
        None => xml.push_str("<audio silent=\"true\"/>"),
        Some("Default") => {}
        Some(name) => xml.push_str(&format!("<audio src=\"ms-winsoundevent:Notification.{}\"/>", xml_text(name))),
    }
    if !n.actions.is_empty() {
        xml.push_str("<actions>");
        for (action, title) in &n.actions {
            xml.push_str(&format!("<action content=\"{}\" arguments=\"{}\"/>", xml_text(title), xml_text(action)));
        }
        xml.push_str("</actions>");
    }
    xml.push_str("</toast>");
    xml
}

/// `text` as XML text or an attribute's value (pure).
fn xml_text(text: &str) -> String {
    let mut out = String::with_capacity(text.len());
    for c in text.chars() {
        match c {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&apos;"),
            c => out.push(c),
        }
    }
    out
}

/// The tag of toast `number` (pure), in [`TOAST_GROUP`]: what takes it back from the Action Centre. Short, as older
/// Windows 10 limits a tag to 16 characters.
pub fn toast_tag(number: u64) -> String {
    format!("call-{number}")
}

/// The group of the call choice's toasts.
pub const TOAST_GROUP: &str = "call-choice";

/// Whether a toast's buttons still answer once it moved to the Action Centre. Off until a real Windows machine shows the
/// click arrives there: the app has no COM activator, and only the toast's own Activated event tells it of a click, so a
/// toast whose time on screen is over counts as over and is taken out of the Action Centre.
pub const ACTION_CENTRE_ANSWERS: bool = false;

/// How a toast left the screen (Windows' ToastDismissalReason).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum ToastGone {
    /// The person closed it.
    Closed,
    /// It was taken back.
    TakenBack,
    /// Its time on screen was over (or it never showed, under Do not disturb): it moved to the Action Centre.
    TimedOut,
    Unknown,
}

impl ToastGone {
    /// Windows' ToastDismissalReason value (pure): 0 the person, 1 the app, 2 its time.
    pub fn from_reason(reason: Option<i32>) -> Self {
        match reason {
            Some(0) => ToastGone::Closed,
            Some(1) => ToastGone::TakenBack,
            Some(2) => ToastGone::TimedOut,
            _ => ToastGone::Unknown,
        }
    }

    /// Whether its wait ends (pure): with [`ACTION_CENTRE_ANSWERS`] one whose time was over waits on in the Action
    /// Centre, its buttons still answering (until a newer one takes it back past [`MAX_WAITING`]); every other is over,
    /// and is taken back so nothing that no longer answers stays there.
    pub fn ends(self) -> bool {
        self != ToastGone::TimedOut || !ACTION_CENTRE_ANSWERS
    }
}

/// What a click on a Mac's notification answers (pure): `button`, the title of the button or of the menu's item that
/// was chosen, back to its action; the menu's own title ([`MENU_TITLE`]) or none, a click on the notification itself.
pub fn mac_action(button: Option<&str>, actions: &[(&'static str, String)]) -> String {
    button.and_then(|b| actions.iter().find(|(_, title)| title == b)).map_or_else(|| "tap".to_string(), |(action, _)| (*action).to_string())
}

/// The system's notification centre: mac-notification-sys on a Mac (the library under the notification plugin's
/// notify-rust, at its version), Windows' toasts through WinRT (the calls tauri-winrt-notification makes, with a tag
/// and the toast kept, which it has no way to set or hand back): a notification shown here is followed, and only these.
struct System {
    app: AppHandle,
}

impl Center for System {
    fn waits(&self) -> bool {
        cfg!(target_os = "macos")
    }

    fn hidden(&self) -> bool {
        concealed_now(&self.app)
    }

    fn held(&self) -> bool {
        crate::privacy::notifications_held(&self.app)
    }

    fn after_share(&self, then: Box<dyn FnOnce() + Send>) {
        crate::privacy::after_share(&self.app, then);
    }

    #[cfg(target_os = "macos")]
    fn show(&self, _number: u64, n: &Outgoing, answered: Answered) {
        answered(mac::show(&self.app, n));
    }

    #[cfg(windows)]
    fn show(&self, number: u64, n: &Outgoing, answered: Answered) {
        win::show(&win::app_id(&self.app), number, n, answered);
    }

    /// Elsewhere: the plugin's plain notification, without buttons and not followed.
    #[cfg(not(any(windows, target_os = "macos")))]
    fn show(&self, _number: u64, n: &Outgoing, answered: Answered) {
        use tauri_plugin_notification::NotificationExt;
        let mut builder = self.app.notification().builder().title(&n.title).body(&n.body);
        if let Some(sound) = &n.sound {
            builder = builder.sound(sound);
        }
        if let Err(e) = builder.show() {
            eprintln!("[echoledger] the call choice's notification: {e}");
        }
        answered(None);
    }

    fn withdraw(&self, gone: &[(u64, Outgoing)]) {
        #[cfg(target_os = "macos")]
        mac::withdraw(&self.app, gone.iter().map(|(_, n)| (n.title.clone(), n.body.clone())).collect());
        #[cfg(windows)]
        win::withdraw(&win::app_id(&self.app), gone.iter().map(|(number, _)| *number));
        #[cfg(not(any(windows, target_os = "macos")))]
        let _ = gone;
    }
}

/// Sends the notification for `notice` once (the same again, for the same call, sends nothing).
fn send_notice(app: &AppHandle, surface: Surface, state: &AfterCallState, notice: &Notice) {
    let mac = cfg!(target_os = "macos");
    let Some(mut notification) = outgoing(notice, state, ONE_BUTTON) else { return };
    if !fresh(&mut lock(&SENT), notice.subject(), &notification.stamp) {
        return;
    }
    if !surface.quiet() {
        let settings = app.state::<crate::AppState>().settings();
        notification.sound = crate::notifications::sound_name(&settings, crate::notifications::Category::Recording, mac).map(str::to_string);
    }
    let (handle, about) = (app.clone(), notice.clone());
    let center: Arc<dyn Center> = Arc::new(System { app: app.clone() });
    if let Err(e) = post(center, &WAITING, notification, move |action| on_action(&handle, act_for(&action, &about))) {
        eprintln!("[echoledger] the call choice's notification: {e}");
    }
}

/// What a click on one of these notifications does (pure).
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Act {
    Answer(String, CallChoice),
    Undo(String),
    /// The call's choice in the main window.
    Open(String),
    /// Back-to-back calls: the Library, as the grouped card's Review.
    Review,
}

/// What `action` ("tap" for a click on the notification itself) on the notification for `notice` does (pure).
pub fn act_for(action: &str, notice: &Notice) -> Act {
    match notice {
        Notice::Card(id) => match action {
            TRANSCRIBE => Act::Answer(id.clone(), CallChoice::Transcribe),
            DELETE => Act::Answer(id.clone(), CallChoice::Delete),
            _ => Act::Open(id.clone()),
        },
        Notice::Deleted(id) if action == UNDO => Act::Undo(id.clone()),
        Notice::Deleted(id) => Act::Open(id.clone()),
        Notice::Group { .. } => Act::Review,
    }
}

fn on_action(app: &AppHandle, act: Act) {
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
            Act::Review => {
                crate::actions::group_review(&app);
                Ok(())
            }
            Act::Answer(..) | Act::Open(_) => {
                crate::actions::navigate(&app, "library", None, false);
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

/// Which delivered notifications a withdraw takes back (pure): for each one gone (its title and text), the oldest
/// delivered with the same words that is not taken already (`delivered`: title, text, when it was delivered in seconds;
/// an unknown time counts as the newest), never a newer one that says the same (another call's "Deleted · Ali").
pub fn oldest_matches(delivered: &[(String, String, f64)], gone: &[(String, String)]) -> Vec<usize> {
    let mut taken = Vec::new();
    for (title, text) in gone {
        let oldest = delivered
            .iter()
            .enumerate()
            .filter(|(i, (t, b, _))| t == title && b == text && !taken.contains(i))
            .min_by(|a, b| a.1.2.total_cmp(&b.1.2));
        if let Some((i, _)) = oldest {
            taken.push(i);
        }
    }
    taken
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

    /// Shows `n` and waits for a click on it (mac-notification-sys follows it in the Notification Centre until it is
    /// clicked or gone): the action it answers, or none. One action is a plain button; two or more, with
    /// [`super::MAC_MENU`] on, one button with a menu under our own title in the window's language, and otherwise the
    /// first alone.
    pub(super) fn show(app: &tauri::AppHandle, n: &super::Outgoing) -> Option<String> {
        use mac_notification_sys::{MainButton, Notification, NotificationResponse};
        let identifier = app.config().identifier.clone();
        // A build run from the terminal has no bundle of its own: its notifications are the terminal's.
        let _ = mac_notification_sys::set_application(if tauri::is_dev() { "com.apple.Terminal" } else { &identifier });
        let titles: Vec<&str> = n.actions.iter().map(|(_, title)| title.as_str()).collect();
        let menu = if super::MAC_MENU { crate::words::tr(super::MENU_TITLE) } else { String::new() };
        let mut note = Notification::new();
        note.title(&n.title).message(&n.body).maybe_sound(n.sound.as_deref()).asynchronous(false);
        match titles.as_slice() {
            [] => {}
            all @ [_, _, ..] if super::MAC_MENU => {
                note.main_button(MainButton::DropdownActions(&menu, all));
            }
            [first, ..] => {
                note.main_button(MainButton::SingleAction(first));
            }
        }
        match note.send() {
            Ok(NotificationResponse::ActionButton(title)) => Some(super::mac_action(Some(&title), &n.actions)),
            Ok(NotificationResponse::Click | NotificationResponse::Reply(_)) => Some(super::mac_action(None, &n.actions)),
            Ok(NotificationResponse::CloseButton(_) | NotificationResponse::None) => None,
            Err(e) => {
                eprintln!("[echoledger] the call choice's notification: {e}");
                None
            }
        }
    }

    /// Takes the delivered notifications with these title and text back from the Notification Centre (on the main
    /// thread), which ends mac-notification-sys's wait for each: it watches the centre for them.
    pub(super) fn withdraw(app: &tauri::AppHandle, gone: Vec<(String, String)>) {
        let _ = app.run_on_main_thread(move || {
            use objc2::msg_send;
            use objc2::rc::Retained;
            use objc2::runtime::{AnyClass, AnyObject};
            use objc2_foundation::{NSArray, NSString};
            let Some(class) = AnyClass::get(c"NSUserNotificationCenter") else { return };
            // SAFETY: NSUserNotificationCenter's shared centre and its list of delivered notifications, as
            // mac-notification-sys delivers them; each is an NSUserNotification.
            let center: Option<Retained<AnyObject>> = unsafe { msg_send![class, defaultUserNotificationCenter] };
            let Some(center) = center else { return };
            let delivered: Option<Retained<NSArray<AnyObject>>> = unsafe { msg_send![&*center, deliveredNotifications] };
            let Some(delivered) = delivered else { return };
            let items: Vec<Retained<AnyObject>> = (0..delivered.count()).map(|i| delivered.objectAtIndex(i)).collect();
            let words: Vec<(String, String, f64)> = items
                .iter()
                .map(|item| {
                    // SAFETY: an NSUserNotification's title and informativeText, both NSString or nil, and when it was
                    // delivered, an NSDate or nil.
                    let title: Option<Retained<NSString>> = unsafe { msg_send![&**item, title] };
                    let text: Option<Retained<NSString>> = unsafe { msg_send![&**item, informativeText] };
                    let date: Option<Retained<AnyObject>> = unsafe { msg_send![&**item, actualDeliveryDate] };
                    // SAFETY: NSDate's seconds since 1970, a double.
                    let at = date.map_or(f64::MAX, |d| unsafe { msg_send![&*d, timeIntervalSince1970] });
                    (title.map(|t| t.to_string()).unwrap_or_default(), text.map(|t| t.to_string()).unwrap_or_default(), at)
                })
                .collect();
            for i in super::oldest_matches(&words, &gone) {
                // SAFETY: removes one of this app's delivered notifications from the centre.
                let _: () = unsafe { msg_send![&*center, removeDeliveredNotification: &*items[i]] };
            }
        });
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


/// Windows' toasts for the call choice, through WinRT: each with a tag in [`TOAST_GROUP`] so it can be taken back from
/// the Action Centre, its click answered by its own Activated event (no thread waits), and kept while it waits so its
/// events still come.
#[cfg(windows)]
mod win {
    use std::sync::{Arc, Mutex};

    use windows::Data::Xml::Dom::XmlDocument;
    use windows::Foundation::TypedEventHandler;
    use windows::UI::Notifications::{ToastActivatedEventArgs, ToastDismissedEventArgs, ToastNotification, ToastNotificationManager};
    use windows::core::{HSTRING, IInspectable, Interface};

    use super::{Answered, Outgoing, ToastGone, lock, toast_tag, toast_xml, TOAST_GROUP};

    /// Windows PowerShell's app id: a build run from target/ has no identity of its own, so its toasts are PowerShell's
    /// (as notify-rust and the notification plugin do).
    const POWERSHELL_APP_ID: &str = r"{1AC14E77-02E7-4E5D-B744-2EB1AE5198B7}\WindowsPowerShell\v1.0\powershell.exe";

    /// The toasts waiting for a click, by number.
    static SHOWN: Mutex<Vec<(u64, ToastNotification)>> = Mutex::new(Vec::new());

    /// The app's own identity once installed, as the notification plugin uses it.
    pub(super) fn app_id(app: &tauri::AppHandle) -> String {
        let dir = tauri::utils::platform::current_exe().ok().and_then(|exe| exe.parent().map(|d| d.display().to_string()));
        if dir.is_some_and(|dir| !(dir.ends_with(r"\target\debug") || dir.ends_with(r"\target\release"))) {
            app.config().identifier.clone()
        } else {
            POWERSHELL_APP_ID.to_string()
        }
    }

    /// The action a click on the toast answers: its button's arguments, or "tap" for the toast itself.
    fn action_of(args: Option<&IInspectable>) -> String {
        args.and_then(|a| a.cast::<ToastActivatedEventArgs>().ok())
            .and_then(|a| a.Arguments().ok())
            .map(|a| a.to_string())
            .filter(|a| !a.is_empty())
            .unwrap_or_else(|| "tap".to_string())
    }

    /// Shows toast `number`; `answered` is called once, from its events.
    pub(super) fn show(app_id: &str, number: u64, n: &Outgoing, answered: Answered) {
        let once = Arc::new(Mutex::new(Some(answered)));
        let end = {
            let once = once.clone();
            move |action: Option<String>| {
                lock(&SHOWN).retain(|(shown, _)| *shown != number);
                if let Some(answered) = lock(&once).take() {
                    answered(action);
                }
            }
        };
        if let Err(e) = toast(app_id, number, n, end.clone()) {
            eprintln!("[echoledger] the call choice's notification: {e}");
            end(None);
        }
    }

    fn toast(app_id: &str, number: u64, n: &Outgoing, end: impl Fn(Option<String>) + Clone + Send + 'static) -> windows::core::Result<()> {
        let xml = XmlDocument::new()?;
        xml.LoadXml(&HSTRING::from(toast_xml(n)))?;
        let toast = ToastNotification::CreateToastNotification(&xml)?;
        toast.SetTag(&HSTRING::from(toast_tag(number)))?;
        toast.SetGroup(&HSTRING::from(TOAST_GROUP))?;
        let clicked = end.clone();
        toast.Activated(&TypedEventHandler::<ToastNotification, IInspectable>::new(move |_, args| {
            clicked(Some(action_of(args.as_ref())));
            Ok(())
        }))?;
        let owner = app_id.to_string();
        toast.Dismissed(&TypedEventHandler::<ToastNotification, ToastDismissedEventArgs>::new(move |_, args| {
            let reason = args.as_ref().and_then(|a| a.Reason().ok()).map(|r| r.0);
            if ToastGone::from_reason(reason).ends() {
                // Closed by the person, its time over (see ACTION_CENTRE_ANSWERS) or for no known reason: nothing that
                // no longer answers stays behind.
                remove(&owner, number);
                end(None);
            }
            Ok(())
        }))?;
        lock(&SHOWN).push((number, toast.clone()));
        ToastNotificationManager::CreateToastNotifierWithId(&HSTRING::from(app_id))?.Show(&toast)
    }

    /// Takes every toast of the call choice out of the Action Centre, an earlier run's too.
    pub(super) fn clear(app_id: &str) {
        if let Ok(history) = ToastNotificationManager::History() {
            let _ = history.RemoveGroupWithId(&HSTRING::from(TOAST_GROUP), &HSTRING::from(app_id));
        }
    }

    /// Takes toast `number` out of the Action Centre.
    fn remove(app_id: &str, number: u64) {
        if let Ok(history) = ToastNotificationManager::History() {
            let _ = history.RemoveGroupedTagWithId(&HSTRING::from(toast_tag(number)), &HSTRING::from(TOAST_GROUP), &HSTRING::from(app_id));
        }
    }

    /// Takes these toasts back: off the screen and out of the Action Centre, which ends their waits.
    pub(super) fn withdraw(app_id: &str, gone: impl Iterator<Item = u64>) {
        for number in gone {
            let toast = {
                let mut shown = lock(&SHOWN);
                let at = shown.iter().position(|(shown, _)| *shown == number);
                at.map(|i| shown.remove(i).1)
            };
            if let Some(toast) = toast
                && let Ok(notifier) = ToastNotificationManager::CreateToastNotifierWithId(&HSTRING::from(app_id))
            {
                let _ = notifier.Hide(&toast);
            }
            remove(app_id, number);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::after_call::CallGroup;
    use crate::audio::RecordingMode;

    fn input() -> SurfaceInput {
        SurfaceInput { flag_on: true, concealed: false, pill_hidden: false, front: Front::Normal, notifications_on: true }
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
            recovered: false,
        };
        AfterCallState { ask: Some(item), ..Default::default() }
    }

    fn group(calls: Vec<CallDone>) -> AfterCallState {
        AfterCallState { group: Some(CallGroup { count: calls.len(), until: String::new(), calls }), ..Default::default() }
    }

    const NOTIFYING: [Surface; 3] = [Surface::Notification, Surface::QuietNotification, Surface::Muted];

    #[test]
    fn with_the_flag_off_everything_is_as_before() {
        for front in [Front::Normal, Front::FullScreen, Front::Presenting] {
            for (pill_hidden, concealed) in [(false, false), (true, false), (false, true)] {
                let off = SurfaceInput { flag_on: false, concealed, pill_hidden, front, notifications_on: true };
                assert_eq!(surface(off), Surface::Classic);
            }
        }
        assert!(!Surface::Classic.compact());
        assert_eq!(kept_private(Surface::Classic, true), Surface::Classic, "hidden windows follow the privacy rules as before");
        // Classic always draws the window, whatever it shows.
        for state in [asking("a"), AfterCallState { done: Some(done("a", CallChoice::Audio)), ..Default::default() }, AfterCallState::default()] {
            assert_eq!(render(Surface::Classic, &state, Some("a")), Render::Window);
        }
        let confirm = Duration::from_secs(crate::after_call::CONFIRM_SECONDS);
        assert_eq!(confirm_for(false, CallChoice::Delete), confirm, "the larger card's Deleted keeps its own time");
        assert_eq!(confirm_for(false, CallChoice::Transcribe), confirm);
    }

    #[test]
    fn the_card_a_notification_or_a_quiet_one() {
        assert_eq!(surface(input()), Surface::Card, "the pill on screen: the small card next to it");
        assert_eq!(surface(SurfaceInput { pill_hidden: true, ..input() }), Surface::Notification, "the pill hidden: a notification");
        assert_eq!(surface(SurfaceInput { pill_hidden: true, notifications_on: false, ..input() }), Surface::Card, "notifications off: the card all the same");
        assert_eq!(surface(SurfaceInput { front: Front::FullScreen, ..input() }), Surface::QuietNotification, "full screen: no card, a quiet notification");
        assert_eq!(surface(SurfaceInput { front: Front::FullScreen, pill_hidden: true, ..input() }), Surface::QuietNotification);
        assert_eq!(surface(SurfaceInput { front: Front::FullScreen, notifications_on: false, ..input() }), Surface::Muted, "full screen with notifications off");
        for surface in [Surface::Card, Surface::Notification, Surface::QuietNotification, Surface::Muted, Surface::Silent] {
            assert!(surface.compact(), "{surface:?}");
        }
        assert!(Surface::Notification.notifies() && Surface::QuietNotification.notifies() && !Surface::Muted.notifies() && !Surface::Card.notifies());
        assert!(!Surface::Notification.quiet() && Surface::QuietNotification.quiet() && Surface::Muted.quiet());
    }

    #[test]
    fn hidden_windows_a_screen_share_or_a_presentation_say_nothing_at_all() {
        // EchoLedger's windows hidden (the person's Hide EchoLedger windows, or a screen share detected): silent,
        // whatever else is true; never a notification with the call's name on the shared screen.
        for front in [Front::Normal, Front::FullScreen, Front::Presenting] {
            for pill_hidden in [false, true] {
                for notifications_on in [false, true] {
                    let concealed = SurfaceInput { concealed: true, front, pill_hidden, notifications_on, ..input() };
                    assert_eq!(surface(concealed), Surface::Silent, "{concealed:?}");
                }
            }
        }
        // A presentation in front: silent as well.
        for pill_hidden in [false, true] {
            for notifications_on in [false, true] {
                assert_eq!(surface(SurfaceInput { front: Front::Presenting, pill_hidden, notifications_on, ..input() }), Surface::Silent);
            }
        }
        // Silent sends nothing and opens nothing: the card, "Deleted · Ali", rows held under a card, grouped calls.
        let states = [
            asking("a"),
            AfterCallState { done: Some(done("a", CallChoice::Delete)), ..Default::default() },
            AfterCallState { held: vec![done("b", CallChoice::Delete)], ..asking("a") },
            group(vec![done("a", CallChoice::Audio), done("b", CallChoice::Delete)]),
        ];
        for state in &states {
            assert_eq!(render(Surface::Silent, state, Some("a")), Render::Nothing, "{state:?}");
            assert_eq!(drawn(Surface::Silent, state.clone(), Some("a")), (AfterCallState { compact: true, ..Default::default() }, Vec::new()));
        }
        // Hidden, or a presentation in front, after a notification surface was decided (a share began): its
        // notifications stop too.
        for kept in NOTIFYING {
            assert_eq!(kept_private(kept, true), Surface::Silent, "{kept:?}");
            assert_eq!(kept_private(kept, false), kept);
        }
        assert_eq!(kept_private(Surface::Card, true), Surface::Card, "the card's window follows the privacy rules");
        let code = include_str!("after_call_card.rs");
        let show = &code[code.find("pub fn show(app: &AppHandle").unwrap()..];
        let show = &show[..show.find("\n}\n").unwrap()];
        assert!(show.contains("let surface = kept_private(kept, private_now(app, kept));") && show.find("kept_private").unwrap() < show.find("send_notice(").unwrap(), "{show}");
        let decide = &code[code.find("fn decide_now(").unwrap()..];
        assert!(decide[..decide.find("\n}\n").unwrap()].contains("let concealed = concealed_now(app);"));
    }

    #[test]
    fn what_each_state_turns_into() {
        let card = asking("a");
        assert_eq!(render(Surface::Card, &card, Some("a")), Render::Window);
        assert_eq!(render(Surface::Notification, &card, Some("a")), Render::Notices(vec![Notice::Card("a".into())]));
        assert_eq!(render(Surface::QuietNotification, &card, Some("a")), Render::Notices(vec![Notice::Card("a".into())]));
        assert_eq!(render(Surface::Muted, &card, Some("a")), Render::Nothing, "its 8 s end in audio only");

        let deleted = AfterCallState { done: Some(done("a", CallChoice::Delete)), ..Default::default() };
        assert_eq!(render(Surface::Card, &deleted, Some("a")), Render::Window, "Deleted · Undo on the same card");
        for surface in NOTIFYING {
            assert_eq!(render(surface, &deleted, Some("a")), Render::Notices(vec![Notice::Deleted("a".into())]), "{surface:?}: a Delete's Undo is never out of reach");
        }

        let audio = AfterCallState { done: Some(done("a", CallChoice::Audio)), ..Default::default() };
        assert_eq!(render(Surface::Card, &audio, Some("a")), Render::Nothing, "Esc or its time over: the card goes");
        assert_eq!(render(Surface::Card, &audio, None), Render::Window, "chosen on the pill: its confirmation shows");
        assert_eq!(render(Surface::Notification, &audio, None), Render::Nothing);
        let transcribing = AfterCallState { done: Some(done("a", CallChoice::Transcribe)), ..Default::default() };
        assert_eq!(render(Surface::Card, &transcribing, Some("a")), Render::Window, "Transcribing… · Undo on the card");
        assert_eq!(render(Surface::QuietNotification, &transcribing, Some("a")), Render::Nothing);
        assert_eq!(render(Surface::Notification, &AfterCallState::default(), None), Render::Window, "nothing: the window goes");
    }

    #[test]
    fn away_from_the_card_the_window_never_opens() {
        // Rows held under a card with a Delete, a grouped card with a Delete, a Delete with notifications off: each
        // Delete's Undo in a notification of its own, the card's own after it, and never the window.
        let held = AfterCallState { held: vec![done("b", CallChoice::Delete), done("c", CallChoice::Audio)], ..asking("a") };
        assert_eq!(render(Surface::Notification, &held, Some("a")), Render::Notices(vec![Notice::Deleted("b".into()), Notice::Card("a".into())]));
        assert_eq!(render(Surface::Muted, &held, Some("a")), Render::Notices(vec![Notice::Deleted("b".into())]), "notifications off: only the Undo");
        let mixed = group(vec![done("a", CallChoice::Delete), done("b", CallChoice::Audio)]);
        assert_eq!(render(Surface::QuietNotification, &mixed, None), Render::Notices(vec![Notice::Deleted("a".into()), Notice::Group { newest: "b".into(), count: 2 }]));
        assert_eq!(render(Surface::Muted, &mixed, None), Render::Notices(vec![Notice::Deleted("a".into())]));
        for surface in NOTIFYING {
            for state in [&held, &mixed] {
                let (window, _) = drawn(surface, state.clone(), Some("a"));
                assert!(window.is_empty() && window.compact, "{surface:?}: no window");
            }
        }
        // Back-to-back calls with no Delete, the pill hidden or full screen: one notification for them ("2 calls").
        let calls = group(vec![done("a", CallChoice::Audio), done("b", CallChoice::Transcribe)]);
        assert_eq!(render(Surface::Notification, &calls, None), Render::Notices(vec![Notice::Group { newest: "b".into(), count: 2 }]));
        assert_eq!(render(Surface::QuietNotification, &calls, None), Render::Notices(vec![Notice::Group { newest: "b".into(), count: 2 }]));
        assert_eq!(render(Surface::Muted, &calls, None), Render::Nothing);
        assert_eq!(render(Surface::Card, &calls, None), Render::Window, "the card's own grouped card");
    }

    #[test]
    fn one_delete_never_shows_two_undos() {
        // A Delete's Undo is on the card or in one notification, never both (the pill has none of its own: it closes
        // with its recording): the pill's Stop and delete (nothing was asked), the card's own Delete, a Delete held
        // under the next call's card, and one among back-to-back calls. Nothing at all while the windows are hidden.
        let undos = |surface: Surface, state: &AfterCallState, asked: Option<&str>| {
            let (window, notices) = drawn(surface, state.clone(), asked);
            let mine = |c: &CallDone| c.id == "b" && c.kind == CallChoice::Delete;
            let on_card = if window.ask.is_some() {
                window.held.iter().filter(|c| mine(c)).count()
            } else if let Some(group) = &window.group {
                group.calls.iter().filter(|c| mine(c)).count()
            } else {
                window.done.iter().filter(|c| mine(c)).count()
            };
            on_card + notices.iter().filter(|n| **n == Notice::Deleted("b".into())).count()
        };
        let deleted = AfterCallState { done: Some(done("b", CallChoice::Delete)), ..Default::default() };
        let held = AfterCallState { held: vec![done("b", CallChoice::Delete)], ..asking("a") };
        let grouped = group(vec![done("c", CallChoice::Audio), done("b", CallChoice::Delete)]);
        for (state, asked) in [(&deleted, None), (&deleted, Some("b")), (&held, Some("a")), (&grouped, None)] {
            for surface in [Surface::Classic, Surface::Card, Surface::Notification, Surface::QuietNotification, Surface::Muted] {
                assert_eq!(undos(surface, state, asked), 1, "{surface:?}, {state:?}");
            }
            assert_eq!(undos(Surface::Silent, state, asked), 0);
        }
        // Sent again as the state changes (the next call's card comes, then the grouped card): the same notification,
        // so it is not sent twice.
        let mut sent = Vec::new();
        for state in [&deleted, &held, &grouped] {
            let n = outgoing(&Notice::Deleted("b".into()), state, false).unwrap();
            assert_eq!(fresh(&mut sent, "b", &n.stamp), std::ptr::eq(state, &deleted), "{state:?}");
        }
    }

    #[test]
    fn the_notifications_say_the_card_s_words_and_offer_its_buttons() {
        let card = outgoing(&Notice::Card("a".into()), &asking("a"), false).unwrap();
        assert_eq!((card.title.as_str(), card.body.as_str()), ("Ali · 2:38 saved", "WhatsApp"));
        assert_eq!(card.actions, vec![("transcribe", "Transcribe".to_string()), ("delete", "Delete".to_string())]);
        assert_eq!(card.sound, None, "the sound is the sender's, by surface");
        assert_eq!(outgoing(&Notice::Card("a".into()), &asking("a"), true).unwrap().actions, vec![("transcribe", "Transcribe".to_string())], "one button: Transcribe");
        assert_eq!(outgoing(&Notice::Card("b".into()), &asking("a"), false), None, "not what shows");
        let held = AfterCallState { held: vec![done("b", CallChoice::Delete)], ..asking("a") };
        let deleted = outgoing(&Notice::Deleted("b".into()), &held, false).unwrap();
        assert_eq!((deleted.title.as_str(), deleted.body.as_str()), ("Deleted", "Ali"));
        assert_eq!(deleted.actions, vec![("undo", "Undo".to_string())]);
        let calls = group(vec![CallDone { caller_name: Some("Sara".into()), ..done("a", CallChoice::Audio) }, done("b", CallChoice::Transcribe)]);
        let both = outgoing(&Notice::Group { newest: "b".into(), count: 2 }, &calls, false).unwrap();
        assert_eq!((both.title.as_str(), both.body.as_str()), ("2 calls", "Ali · Sara"), "the grouped card's headline: different choices");
        let audio = group(vec![done("a", CallChoice::Audio), done("b", CallChoice::Audio)]);
        assert_eq!(outgoing(&Notice::Group { newest: "b".into(), count: 2 }, &audio, false).unwrap().title, "2 calls saved as audio");
        let with_delete = group(vec![done("a", CallChoice::Audio), done("b", CallChoice::Delete)]);
        assert_eq!(outgoing(&Notice::Group { newest: "b".into(), count: 2 }, &with_delete, false).unwrap().title, "2 calls", "never \"saved\" with a Delete");
        assert_eq!(both.actions, vec![("review", "Review".to_string())]);
        // Record now's recording in the room (REC-02) is a "Recording", never a "Call"; a voice note keeps its "Call".
        let room = |c: CallDone| CallDone { caller_name: None, mode: RecordingMode::MicNote, source_app: crate::call_guard::IN_PERSON_SOURCE.into(), ..c };
        let in_room = AfterCallState { held: vec![room(done("b", CallChoice::Delete))], ..asking("a") };
        assert_eq!(outgoing(&Notice::Deleted("b".into()), &in_room, false).unwrap().body, "Recording");
        let unnamed = AfterCallState { held: vec![CallDone { caller_name: None, ..done("b", CallChoice::Delete) }], ..asking("a") };
        assert_eq!(outgoing(&Notice::Deleted("b".into()), &unnamed, false).unwrap().body, "Call");
        let asked = asking("a");
        let asked = AfterCallState { ask: asked.ask.map(|a| crate::pending::PendingItem { caller_name: None, mode: RecordingMode::MicNote, source_app: crate::call_guard::IN_PERSON_SOURCE.into(), ..a }), ..asked };
        assert_eq!(outgoing(&Notice::Card("a".into()), &asked, false).unwrap().title, "Recording · 2:38 saved");
        let grouped = group(vec![room(done("a", CallChoice::Audio)), done("b", CallChoice::Transcribe)]);
        assert_eq!(outgoing(&Notice::Group { newest: "b".into(), count: 2 }, &grouped, false).unwrap().body, "Ali · Recording");
        // Sent once each: the same again sends nothing, a new card for the same call (after Undo) does.
        let mut sent = Vec::new();
        assert!(fresh(&mut sent, "a", &card.stamp));
        assert!(!fresh(&mut sent, "a", &card.stamp));
        assert!(fresh(&mut sent, "a", "deleted"), "deleted after its card");
        assert!(fresh(&mut sent, "a", &card.stamp), "asked again after Undo");
        assert!(fresh(&mut sent, "b", "deleted"));
        assert!(!fresh(&mut sent, "b", "deleted"), "a Delete grouped later is not sent again");
    }

    #[test]
    fn deleted_stays_eight_seconds_on_the_small_card() {
        assert_eq!(confirm_for(true, CallChoice::Delete), Duration::from_secs(8));
        let confirm = Duration::from_secs(crate::after_call::CONFIRM_SECONDS);
        assert_eq!(confirm_for(true, CallChoice::Transcribe), confirm, "Transcribing… keeps every confirmation's time");
        assert_eq!(confirm_for(true, CallChoice::Audio), confirm);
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
    }

    #[test]
    fn a_held_card_waits_sixty_seconds_at_most_and_counts_on_from_where_it_was() {
        assert_eq!(HOVER_HOLD, Duration::from_secs(60));
        assert_eq!(RESUME_FLOOR, Duration::from_secs(2));
        let now = Utc::now();
        let s = |n: i64| chrono::Duration::seconds(n);
        let mut hover = Hover::default();
        // The mouse comes with 5 s left: the card waits 60 s from now, no longer, whatever happens.
        assert_eq!(hover.deadline("a", true, Some(now + s(5)), now), Some(now + s(60)));
        assert_eq!(hover.deadline("a", true, Some(now + s(60)), now + s(30)), None, "held already: its 60 s are not renewed");
        // It leaves 30 s later: the 5 s it had, from then.
        assert_eq!(hover.deadline("a", false, None, now + s(30)), Some(now + s(35)));
        assert_eq!(hover.deadline("a", false, None, now + s(31)), None, "not held any more");
        // Nothing to hold (answered, or no deadline): nothing held.
        assert_eq!(hover.deadline("b", true, None, now), None);
        assert_eq!(hover.holding(), None);
        // Held with under 2 s left: it counts 2 s after the mouse leaves.
        assert_eq!(hover.deadline("c", true, Some(now + chrono::Duration::milliseconds(400)), now), Some(now + s(60)));
        assert_eq!(hover.deadline("c", false, None, now + s(10)), Some(now + s(12)));
        // The poll's news of the pointer: only a change counts.
        let last = AtomicBool::new(false);
        assert!(!pointer_moved(&last, false));
        assert!(pointer_moved(&last, true), "came onto the card");
        assert!(!pointer_moved(&last, true), "still over it");
        assert!(pointer_moved(&last, false), "left it");
    }

    #[test]
    fn the_hold_follows_the_click_through_poll_as_well_as_the_page() {
        // A Mac never makes the card's window key, so the page's pointer events may never come: the poll that makes the
        // window take clicks over the card tells the card's hold too.
        let poll = include_str!("overlay/mod.rs");
        let poll = &poll[poll.find("pub fn spawn_clickthrough_poll<").unwrap()..];
        let poll = &poll[..poll.find("\n}\n").unwrap()];
        assert!(poll.contains("crate::after_call_card::pointer(regions.contains_key(REVIEW) && ignoring.get(REVIEW) == Some(&false));"), "{poll}");
        let code = include_str!("after_call_card.rs");
        let follow = &code[code.find("fn follow_pointer(").unwrap()..];
        assert!(follow[..follow.find("\n}\n").unwrap()].contains("crate::actions::card_hover(&app, &id, inside)"));
        let show = &code[code.find("pub fn show(app: &AppHandle").unwrap()..];
        assert!(show[..show.find("\n}\n").unwrap()].contains("follow_pointer(app);"));
    }

    #[test]
    fn the_cards_time_waits_while_its_menu_is_open_and_counts_on_once_it_closes() {
        // Onto the menu is off the card for the page: the time waits all the same, and the close says the mouse is off.
        assert!(waits(true), "the mouse over the card");
        assert!(menu(true), "opened: still over it");
        assert!(waits(false), "off the card, its menu open");
        assert!(!menu(false), "closed with the mouse off the card: it counts on");
        assert!(!waits(false));
        // Closed with the mouse still over the card: held as before the menu.
        assert!(waits(true) && menu(true) && menu(false) && waits(true));
        // Opened by the keyboard, the mouse elsewhere: held by the menu alone.
        assert!(!waits(false));
        assert!(!menu(true) && waits(false) && !menu(false) && !waits(false));
        let body = |code: &str, at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        let actions = include_str!("actions.rs");
        // Every word about the mouse (the page's, the poll's, the check's) goes through it, before anything is held or let go.
        for (at, then) in [("pub fn card_hover(", "hover_deadline(id, over, keep_at, now)"), ("pub fn undo_hover(", "undo_hover_wait(&key, over, left)")] {
            let hover = body(actions, at);
            let asked = hover.find("let over = crate::after_call_card::waits(over);").unwrap_or_else(|| panic!("{hover}"));
            assert!(asked < hover.find(then).unwrap(), "{hover}");
        }
        let menu = body(actions, "pub fn card_menu(");
        assert!(menu.contains("let over = crate::after_call_card::menu(open);") && menu.contains("card_hover(app, &id, over)") && menu.contains("undo_hover(app, over)"), "{menu}");
        // A closed card and an empty window keep no menu, so it can never hold the next card.
        let hide = body(actions, "pub fn card_hide(");
        assert!(hide.find("crate::after_call_card::menu(false);").unwrap() < hide.find("card_hover(app, &id, false)").unwrap(), "{hide}");
        let code = include_str!("after_call_card.rs");
        let show = body(code, "pub fn show(app: &AppHandle");
        assert!(show.contains("} else {") && show.contains("        menu(false);\n    }"), "{show}");
        for at in ["pub fn watch_hover(", "pub fn watch_undo_hover("] {
            assert!(body(code, at).contains("_ if menu_open() => away = 0,"), "{at}");
        }
    }

    #[test]
    fn the_rows_under_a_held_card_are_held_and_let_go_with_it() {
        let actions = include_str!("actions.rs");
        let hover = &actions[actions.find("pub fn card_hover(").unwrap()..];
        let hover = &hover[..hover.find("\n}\n").unwrap()];
        // One way for the hold and the release: the rows are read before the queue lock (never both locks at once), moved
        // in the card's own step, then shown with their new time, and their timers set.
        let steps = [
            "surfaces(&state).held().iter()",
            "state.queue_lock.lock()",
            "files.hold_card_and_rows(id, at, &rows, over)",
            "crate::after_call_card::hover_leave(id);\n            return other.map(|_| ());",
            "surfaces(&state).move_held(id, &held);",
            "schedule_keep(app, at);",
            "schedule_keep(app, rows_at);",
            "schedule_discard(app, rows_at + discard_slack());",
            "refresh_after_call(app);",
        ];
        let mut from = 0;
        for step in steps {
            from += hover[from..].find(step).unwrap_or_else(|| panic!("{step} in its place: {hover}"));
        }
        assert!(!hover.contains("files.hold_card(id"), "never the card alone");
        assert!(actions.contains("let paused = at + crate::after_call::rows_after();"), "the same time as after Undo");
    }

    #[test]
    fn the_undo_card_holds_its_time_under_the_mouse_as_the_card_asking_does() {
        // Over it: held for HOVER_HOLD, what it had left kept; off it: that time again, at least RESUME_FLOOR.
        let left = Duration::from_secs(5);
        assert_eq!(undo_hover_wait("a", true, left), Some(HOVER_HOLD));
        assert_eq!(undo_hover_wait("a", true, left), None, "held already");
        assert_eq!(undo_hover_wait("b", false, left), None, "another card was never held");
        assert_eq!(undo_hover_wait("a", false, Duration::ZERO), Some(left), "counts on from where it stopped");
        assert_eq!(undo_hover_wait("a", false, left), None, "let go already");
        undo_hover_forget();
        // Held as "a", then grouped with "b" under the mouse: leaving the grouped card lets "a" go too.
        assert_eq!(undo_hover_wait("a", true, left), Some(HOVER_HOLD));
        assert_eq!(undo_hover_wait("a,b", false, Duration::ZERO), Some(left), "its calls are all on the card now shown");
        // b joined with more time than a had left: nobody's time is cut short (a Delete's files never go sooner).
        assert_eq!(undo_hover_wait("a", true, Duration::from_secs(2)), Some(HOVER_HOLD));
        assert_eq!(undo_hover_wait("a,b", false, Duration::from_secs(8)), Some(Duration::from_secs(8)));
        // Leaving the same card it held: what it had left, not the hold the card shows now.
        assert_eq!(undo_hover_wait("a", true, Duration::from_secs(3)), Some(HOVER_HOLD));
        assert_eq!(undo_hover_wait("a", false, HOVER_HOLD - Duration::from_secs(1)), Some(Duration::from_secs(3)));
        assert!(!undo_holding());
        assert_eq!(undo_hover_wait("a,c", true, left), Some(HOVER_HOLD));
        assert_eq!(undo_hover_wait("a", false, Duration::ZERO), None, "a call of it is no longer shown: not this card");
        undo_hover_forget();
        assert!(ids_within("a", "a,b") && ids_within("b,a", "a,b,c") && !ids_within("a,d", "a,b") && !ids_within("a", "ab"));
        let code = include_str!("after_call_card.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap()..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        // The poll's news of the pointer goes to the Undo card when no card asks (a Mac's pages never hear the mouse).
        assert!(body("fn follow_pointer(").contains("crate::actions::undo_hover(&app, inside)"));
        assert!(body("pub fn show(app: &AppHandle").contains("if !window.is_empty() {\n        follow_pointer(app);"), "a confirmation shown without a card first");
        let actions = include_str!("actions.rs");
        let hover = &actions[actions.find("pub fn undo_hover(").unwrap()..];
        let hover = &hover[..hover.find("\n}\n").unwrap()];
        for step in ["surfaces(&state).undo_shown(now)", "files.discard_later(&call.id, at + discard_slack())", "files.choose(&call.id, call.kind, at)", "surfaces(&state).hold_undo(now + wait, &at.to_rfc3339());", "schedule_keep(app, at);", "schedule_discard(app, at + discard_slack());", "refresh_after(app, wait);", "crate::after_call_card::watch_undo_hover(app);"] {
            assert!(hover.contains(step), "{step}");
        }
        assert!(!hover.contains("set_apply_time("), "its offers stay on it");
        let offer = &actions[actions.find("fn wait_for_rule_offer(").unwrap()..];
        assert!(offer[..offer.find("\n}\n").unwrap()].contains("while shown_done(&app.state::<crate::AppState>()).is_some_and(|d| d.id == id) {"), "an offer held on screen is not ignored");
        assert!(include_str!("lib.rs").contains("commands::call_undo_hover,"));
    }

    #[test]
    fn what_shows_is_decided_once_until_the_window_is_empty_again() {
        let mut showing = Showing::default();
        let asked = std::cell::Cell::new(0);
        let decide = |surface: Surface| {
            let asked = &asked;
            move || {
                asked.set(asked.get() + 1);
                surface
            }
        };
        assert_eq!(showing.latch(&asking("a"), decide(Surface::Card)), (Surface::Card, Some("a".into())));
        // Kept while something shows: the pill hidden meanwhile changes nothing under the person.
        assert_eq!(showing.latch(&AfterCallState { done: Some(done("a", CallChoice::Delete)), ..Default::default() }, || unreachable!()), (Surface::Card, Some("a".into())));
        assert!(showing.compact_now(|| unreachable!()));
        assert_eq!(showing.kept(), Some(Surface::Card));
        // Empty: it ends, saying what it was; the next is decided anew.
        assert_eq!(showing.latch(&AfterCallState::default(), || unreachable!()), (Surface::Card, None));
        assert_eq!(showing, Showing::default());
        assert_eq!(showing.latch(&AfterCallState::default(), || unreachable!()), (Surface::Classic, None));
        // A Delete chosen on the pill decides before it shows (its 8 s follow), and that decision is kept for it.
        assert!(!showing.compact_now(decide(Surface::Classic)));
        assert_eq!(showing.latch(&AfterCallState { done: Some(done("b", CallChoice::Delete)), ..Default::default() }, || unreachable!()), (Surface::Classic, None));
        assert_eq!(showing.latch(&AfterCallState::default(), || unreachable!()), (Surface::Classic, None));
        assert!(showing.compact_now(decide(Surface::Notification)));
        assert_eq!(asked.get(), 3, "decided three times, each when nothing showed");
    }

    #[test]
    fn a_closed_card_stays_away_with_its_calls_and_another_call_brings_one_back() {
        let mut showing = Showing::default();
        let card = || Surface::Card;
        let answered = |id: &str| AfterCallState { done: Some(done(id, CallChoice::Transcribe)), ..Default::default() };
        let grouped = |ids: &[&str]| AfterCallState {
            group: Some(crate::after_call::CallGroup { count: ids.len(), until: "2026-12-11T10:00:08+00:00".into(), calls: ids.iter().map(|id| done(id, CallChoice::Audio)).collect() }),
            ..Default::default()
        };
        showing.latch(&asking("a"), card);
        assert!(!showing.closed(&asking("a")), "nobody closed it");
        showing.close(&["a".into()]);
        // Whatever becomes of that call (asked, Transcribing…, Saved as audio): off the screen.
        for state in [asking("a"), answered("a"), grouped(&["a"])] {
            showing.latch(&state, card);
            assert!(showing.closed(&state), "{state:?}");
        }
        // Another call ends: a card nobody closed, the closed call in it with its Undo.
        assert!(!showing.closed(&asking("b")));
        assert!(!showing.closed(&grouped(&["a", "b"])));
        // Under a card asking, a call never closed keeps the card.
        assert!(!showing.closed(&AfterCallState { held: vec![done("b", CallChoice::Delete)], ..asking("a") }));
        showing.close(&["a".into(), "b".into()]);
        assert!(showing.closed(&grouped(&["a", "b"])));
        assert!(showing.closed(&AfterCallState { held: vec![done("b", CallChoice::Delete)], ..asking("a") }));
        // Undo from the Library asks about that call again: its card is back.
        showing.reopen("a");
        assert!(!showing.closed(&asking("a")) && showing.closed(&answered("b")));
        // Nothing left to show: the next time starts anew; an empty state was never closed.
        showing.latch(&AfterCallState::default(), || unreachable!());
        assert_eq!(showing, Showing::default());
        assert!(!showing.closed(&asking("b")) && !showing.closed(&AfterCallState::default()));
        assert_eq!(off_screen(Surface::Card), AfterCallState { compact: true, ..Default::default() });
        assert!(off_screen(Surface::Classic).is_empty() && !off_screen(Surface::Classic).compact);
    }

    #[test]
    fn closing_the_card_never_touches_the_recording() {
        let actions = include_str!("actions.rs");
        let hide = &actions[actions.find("pub fn card_hide(").unwrap()..];
        let hide = &hide[..hide.find("\n}\n").unwrap()];
        for step in ["crate::after_call_card::close(ids);", "card_hover(app, &id, false)", "undo_hover(app, false)", "refresh_after_call(app);"] {
            assert!(hide.contains(step), "{step}: {hide}");
        }
        for never in ["card_answer(", "call_undo(", "group_close(", "take_group(", "apply_now(", "discard", "keep_", "choose(", "delete", "stop", "DecisionFiles"] {
            assert!(!hide.contains(never), "{never}: {hide}");
        }
        let undo = &actions[actions.find("pub fn call_undo(").unwrap()..];
        assert!(undo[..undo.find("\n}\n").unwrap()].contains("crate::after_call_card::reopen(id);"), "Undo brings its card back, closed or not");
        // Neither the window nor a notification takes a closed card's place, and its page reads nothing at its start.
        let code = include_str!("after_call_card.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap()..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        assert!(body("pub fn show(app: &AppHandle").contains("if closed { (off_screen(surface), Vec::new()) }"));
        assert!(body("pub fn window_state(").contains("if lock(&SHOWING).closed(&state) {\n        return off_screen(surface);"));
    }

    /// A notification centre whose notifications wait until they are taken back, like a Mac's (a click never comes).
    #[derive(Default)]
    struct Held {
        live: std::sync::atomic::AtomicUsize,
        taken: Mutex<Vec<String>>,
        changed: std::sync::Condvar,
        /// How many shows have ended, each told through `ends` once its answer is in.
        ended: Mutex<usize>,
        ends: std::sync::Condvar,
    }

    impl Held {
        /// Waits for `count` shows to have ended, told as each one ends (`within` only bounds a wait that never ends):
        /// how many have. Counting the threads seen waiting misses one that starts late, after a look found none.
        fn ended_by(&self, count: usize, within: Duration) -> usize {
            let ended = lock(&self.ended);
            let (ended, _) = self.ends.wait_timeout_while(ended, within, |ended| *ended < count).unwrap_or_else(std::sync::PoisonError::into_inner);
            *ended
        }
    }

    impl Center for Held {
        fn waits(&self) -> bool {
            true
        }

        fn show(&self, _number: u64, n: &Outgoing, answered: Answered) {
            self.live.fetch_add(1, Ordering::SeqCst);
            let mut taken = lock(&self.taken);
            while !taken.contains(&n.stamp) {
                taken = self.changed.wait(taken).unwrap();
            }
            drop(taken);
            self.live.fetch_sub(1, Ordering::SeqCst);
            answered(None);
            *lock(&self.ended) += 1;
            self.ends.notify_all();
        }

        fn withdraw(&self, gone: &[(u64, Outgoing)]) {
            lock(&self.taken).extend(gone.iter().map(|(_, n)| n.stamp.clone()));
            self.changed.notify_all();
        }
    }

    /// A notification centre that calls back, like Windows' toasts: `show` returns at once and keeps the answer for a
    /// click, a toast leaving the screen, or a withdraw.
    #[derive(Default)]
    struct Toasts {
        shown: Mutex<Vec<(u64, std::thread::ThreadId, Answered)>>,
        taken: Mutex<Vec<u64>>,
    }

    impl Toasts {
        /// Toast `number` answers (`gone`: it left the screen that way, see [`ToastGone::ends`]).
        fn answer(&self, number: u64, action: Option<&str>, gone: Option<ToastGone>) {
            if gone.is_some_and(|g| !g.ends()) {
                return;
            }
            let at = lock(&self.shown).iter().position(|(n, _, _)| *n == number);
            if let Some(i) = at {
                let (_, _, answered) = lock(&self.shown).remove(i);
                answered(action.map(str::to_string));
            }
        }
    }

    impl Center for Toasts {
        fn waits(&self) -> bool {
            false
        }

        fn show(&self, number: u64, _n: &Outgoing, answered: Answered) {
            lock(&self.shown).push((number, std::thread::current().id(), answered));
        }

        fn withdraw(&self, gone: &[(u64, Outgoing)]) {
            for (number, _) in gone {
                lock(&self.taken).push(*number);
                // Taken back: its toast leaves the screen and says so.
                self.answer(*number, None, Some(ToastGone::TakenBack));
            }
        }
    }

    #[test]
    fn fifty_notifications_leave_no_more_than_three_waiting() {
        let center = Arc::new(Held::default());
        let waiting: &'static Mutex<Waiting> = Box::leak(Box::new(Mutex::new(Waiting::new())));
        let threads = |center: &Held| center.live.load(Ordering::SeqCst);
        for i in 0..50 {
            let n = outgoing(&Notice::Card(format!("call-{i}")), &AfterCallState { ask: asking(&format!("call-{i}")).ask.map(|a| crate::pending::PendingItem { deadline_at: Some(format!("t{i}")), ..a }), ..Default::default() }, false).unwrap();
            let n = Outgoing { stamp: format!("call-{i}"), ..n };
            post(center.clone(), waiting, n, |_| {}).unwrap();
        }
        // The 47 oldest were taken back as newer ones went out: their waits end, so no more than three wait.
        assert_eq!(center.ended_by(47, Duration::from_secs(5)), 47, "the 47 older ones taken back end their waits");
        assert!(threads(&center) <= MAX_WAITING, "{} threads still wait after 50 notifications", threads(&center));
        assert_eq!(lock(waiting).len(), MAX_WAITING, "the newest three");
        // A newer one about the same call takes its place: still three.
        let again = Outgoing { stamp: "call-49-deleted".into(), notice: Notice::Deleted("call-49".into()), ..outgoing(&Notice::Card("call-49".into()), &asking("call-49"), false).unwrap() };
        post(center.clone(), waiting, again, |_| {}).unwrap();
        assert_eq!(lock(waiting).len(), MAX_WAITING);
        lock(waiting).shown.iter().for_each(|(_, n)| assert!(n.stamp != "call-49"));
        // Every wait ends once its notification is taken back (EchoLedger's windows went off the screen): none left.
        withdraw_all(center.as_ref(), waiting);
        assert_eq!(center.ended_by(51, Duration::from_secs(5)), 51, "every one of the 51 waits ends");
        assert_eq!(threads(&center), 0);
        assert!(lock(waiting).is_empty());
    }

    #[test]
    fn toasts_answer_by_their_events_with_no_thread_and_no_more_than_three_wait() {
        let center = Arc::new(Toasts::default());
        let waiting: &'static Mutex<Waiting> = Box::leak(Box::new(Mutex::new(Waiting::new())));
        let clicks: Arc<Mutex<Vec<String>>> = Arc::default();
        let card = |i: usize| Outgoing { stamp: format!("call-{i}"), ..outgoing(&Notice::Card(format!("call-{i}")), &asking(&format!("call-{i}")), false).unwrap() };
        for i in 0..50 {
            let clicks = clicks.clone();
            post(center.clone(), waiting, card(i), move |action| lock(&clicks).push(action)).unwrap();
        }
        // Shown from the caller's own thread, nothing started for it; the 47 older ones taken back as newer came.
        assert!(lock(&center.shown).iter().all(|(_, thread, _)| *thread == std::thread::current().id()));
        assert_eq!(lock(&center.shown).len(), MAX_WAITING);
        assert_eq!(lock(&center.taken).len(), 47);
        assert_eq!(lock(waiting).len(), MAX_WAITING);
        let numbers: Vec<u64> = lock(waiting).shown.iter().map(|(n, _)| *n).collect();
        assert_eq!(numbers, vec![48, 49, 50]);
        // Its time on screen over (or never shown, under Do not disturb): until a click from the Action Centre is
        // proven to arrive, it is over, unanswered, and taken out of the Action Centre.
        const { assert!(!ACTION_CENTRE_ANSWERS) };
        center.answer(48, None, Some(ToastGone::TimedOut));
        assert_eq!(lock(waiting).len(), 2);
        assert!(lock(&clicks).is_empty());
        // Answered once: a click on it that came after all does nothing.
        center.answer(48, Some("delete"), None);
        assert!(lock(&clicks).is_empty());
        // A click on the next one's Delete while it is on screen answers.
        center.answer(49, Some("delete"), None);
        assert_eq!(*lock(&clicks), vec!["delete".to_string()]);
        assert_eq!(lock(waiting).len(), 1);
        // Closed by the person: over, nothing clicked.
        center.answer(50, None, Some(ToastGone::Closed));
        assert!(lock(waiting).is_empty());
        assert_eq!(lock(&clicks).len(), 1);
        // Windows' reasons: 0 the person, 1 the app, 2 its time; each ends its wait while the Action Centre's clicks
        // are not proven.
        assert_eq!([0, 1, 2, 7].map(|r| ToastGone::from_reason(Some(r))), [ToastGone::Closed, ToastGone::TakenBack, ToastGone::TimedOut, ToastGone::Unknown]);
        assert_eq!(ToastGone::from_reason(None), ToastGone::Unknown);
        assert!([ToastGone::Closed, ToastGone::TakenBack, ToastGone::TimedOut, ToastGone::Unknown].iter().all(|g| g.ends()));
        // The real handler: whatever ends its wait also takes it out of the Action Centre, then answers once.
        let win = include_str!("after_call_card.rs");
        let win = &win[win.find("mod win {").unwrap()..];
        let win = &win[..win.find("\n}\n").unwrap()];
        assert!(win.contains("if ToastGone::from_reason(reason).ends() {"), "{win}");
        let ended = &win[win.find("if ToastGone::from_reason(reason).ends() {").unwrap()..];
        assert!(ended.find("remove(&owner, number);").unwrap() < ended.find("end(None);").unwrap());
        assert!(win.contains("if let Some(answered) = lock(&once).take() {"), "answered once");
        // Nothing left waiting: going off the screen asks nothing of the centre.
        withdraw_all(center.as_ref(), waiting);
        assert!(lock(&center.shown).is_empty());
        assert_eq!(lock(&center.taken).len(), 47);
    }

    #[test]
    fn going_off_the_screen_takes_back_every_notification_still_waiting() {
        // A Mac's: two wait on their threads; once EchoLedger's windows go off the screen both are taken back and both
        // waits end, and the next call's notification goes out as before.
        let center = Arc::new(Held::default());
        let waiting: &'static Mutex<Waiting> = Box::leak(Box::new(Mutex::new(Waiting::new())));
        let n = |id: &str| Outgoing { stamp: id.to_string(), ..outgoing(&Notice::Card(id.into()), &asking(id), false).unwrap() };
        post(center.clone(), waiting, n("a"), |_| {}).unwrap();
        post(center.clone(), waiting, Outgoing { notice: Notice::Deleted("b".into()), ..n("b") }, |_| {}).unwrap();
        let live = |center: &Held| center.live.load(Ordering::SeqCst);
        let until = std::time::Instant::now() + Duration::from_secs(5);
        while live(&center) < 2 && std::time::Instant::now() < until {
            std::thread::sleep(Duration::from_millis(10));
        }
        assert_eq!(lock(waiting).len(), 2);
        withdraw_all(center.as_ref(), waiting);
        assert!(lock(waiting).is_empty());
        let until = std::time::Instant::now() + Duration::from_secs(5);
        while live(&center) > 0 && std::time::Instant::now() < until {
            std::thread::sleep(Duration::from_millis(10));
        }
        assert_eq!(live(&center), 0, "no wait left");
        assert_eq!(*lock(&center.taken), vec!["a".to_string(), "b".to_string()]);
        withdraw_all(center.as_ref(), waiting);
        assert_eq!(lock(&center.taken).len(), 2, "nothing to take back: nothing asked of the centre");
        // Every change of a hide reason comes through privacy::set_hidden: going off the screen takes them back.
        let privacy = include_str!("privacy/mod.rs");
        let hide = &privacy[privacy.find("pub fn set_hidden(app: &AppHandle").unwrap()..];
        let hide = &hide[..hide.find("\n}\n").unwrap()];
        assert!(hide.contains("if privacy.concealed() {\n            crate::after_call_card::withdraw_waiting(app);"), "{hide}");
        assert!(include_str!("after_call_card.rs").contains("withdraw_all(&System { app: app.clone() }, &WAITING);"));
    }

    /// A centre whose windows went off the screen after the notification was decided.
    struct Hidden {
        shown: std::sync::atomic::AtomicUsize,
        waits: bool,
    }

    impl Center for Hidden {
        fn waits(&self) -> bool {
            self.waits
        }

        fn show(&self, _number: u64, _n: &Outgoing, answered: Answered) {
            self.shown.fetch_add(1, Ordering::SeqCst);
            answered(Some("transcribe".into()));
        }

        fn withdraw(&self, _gone: &[(u64, Outgoing)]) {}

        fn hidden(&self) -> bool {
            true
        }
    }

    /// A centre during a whole-screen share that holds EchoLedger off: what waits for the share's end is kept here.
    struct Sharing {
        shown: std::sync::atomic::AtomicUsize,
        held: AtomicBool,
        later: Mutex<Vec<Box<dyn FnOnce() + Send>>>,
    }

    impl Center for Sharing {
        fn waits(&self) -> bool {
            false
        }

        fn show(&self, _number: u64, _n: &Outgoing, answered: Answered) {
            self.shown.fetch_add(1, Ordering::SeqCst);
            answered(None);
        }

        fn withdraw(&self, _gone: &[(u64, Outgoing)]) {}

        fn held(&self) -> bool {
            self.held.load(Ordering::SeqCst)
        }

        fn after_share(&self, then: Box<dyn FnOnce() + Send>) {
            lock(&self.later).push(then);
        }
    }

    #[test]
    fn during_a_whole_screen_share_the_notification_waits_and_shows_once_it_ends() {
        let center = Arc::new(Sharing { shown: Default::default(), held: AtomicBool::new(true), later: Mutex::new(Vec::new()) });
        let waiting: &'static Mutex<Waiting> = Box::leak(Box::new(Mutex::new(Waiting::new())));
        let n = outgoing(&Notice::Card("a".into()), &asking("a"), false).unwrap();
        post(center.clone(), waiting, n, |_| {}).unwrap();
        assert_eq!(center.shown.load(Ordering::SeqCst), 0, "nothing of EchoLedger during the share");
        assert_eq!(lock(&center.later).len(), 1, "it waits for the share's end");
        // The share ends: it shows then.
        center.held.store(false, Ordering::SeqCst);
        let then = lock(&center.later).pop().unwrap();
        then();
        assert_eq!(center.shown.load(Ordering::SeqCst), 1);
        // The system's centre asks the privacy service, and waits through it.
        let code = include_str!("after_call_card.rs");
        let system = &code[code.find("impl Center for System {").unwrap()..];
        let system = &system[..system.find("\n}\n").unwrap()];
        assert!(system.contains("crate::privacy::notifications_held(&self.app)") && system.contains("crate::privacy::after_share(&self.app, then);"));
    }

    #[test]
    fn hidden_right_before_it_shows_nothing_shows_and_it_ends_unanswered() {
        for waits in [false, true] {
            let center = Arc::new(Hidden { shown: Default::default(), waits });
            let waiting: &'static Mutex<Waiting> = Box::leak(Box::new(Mutex::new(Waiting::new())));
            let clicked = Arc::new(AtomicBool::new(false));
            let was = clicked.clone();
            let n = outgoing(&Notice::Card("a".into()), &asking("a"), false).unwrap();
            post(center.clone(), waiting, n, move |_| was.store(true, Ordering::SeqCst)).unwrap();
            let until = std::time::Instant::now() + Duration::from_secs(5);
            while !lock(waiting).is_empty() && std::time::Instant::now() < until {
                std::thread::sleep(Duration::from_millis(10));
            }
            assert!(lock(waiting).is_empty(), "waits: {waits}");
            assert_eq!(center.shown.load(Ordering::SeqCst), 0, "never shown");
            assert!(!clicked.load(Ordering::SeqCst));
        }
        // The system's centre asks the privacy state itself, right then.
        let code = include_str!("after_call_card.rs");
        let system = &code[code.find("impl Center for System {").unwrap()..];
        assert!(system[..system.find("\n}\n").unwrap()].contains("fn hidden(&self) -> bool {\n        concealed_now(&self.app)"));
    }

    #[test]
    fn an_earlier_run_s_toasts_go_at_the_start_and_with_the_windows() {
        // Toast numbers start again each run: the whole group goes at the start, and when the windows go off the screen.
        let code = include_str!("after_call_card.rs");
        let body = |name: &str| {
            let at = &code[code.find(name).unwrap()..];
            at[..at.find("\n}\n").unwrap()].to_string()
        };
        assert!(body("pub fn clear_left_over(").contains("win::clear(&win::app_id(app));"));
        assert!(body("pub fn withdraw_waiting(").contains("win::clear(&win::app_id(app));"));
        assert!(body("mod win {").contains("history.RemoveGroupWithId(&HSTRING::from(TOAST_GROUP), &HSTRING::from(app_id))"));
        let lib = include_str!("lib.rs");
        let start = &lib[lib.find("actions::close_orphan_pill(&handle);").unwrap()..];
        assert!(start.starts_with("actions::close_orphan_pill(&handle);\n            // Nor a call's toast in the Action Centre that nothing answers now (Windows).\n            after_call_card::clear_left_over(&handle);"));
    }

    #[test]
    fn a_toast_is_its_words_its_buttons_and_its_tag() {
        let card = outgoing(&Notice::Card("a".into()), &asking("a"), false).unwrap();
        assert_eq!(
            toast_xml(&card),
            "<toast><visual><binding template=\"ToastGeneric\"><text>Ali · 2:38 saved</text><text>WhatsApp</text></binding></visual>\
             <audio silent=\"true\"/><actions><action content=\"Transcribe\" arguments=\"transcribe\"/>\
             <action content=\"Delete\" arguments=\"delete\"/></actions></toast>"
        );
        // The sound the settings ask for: the system's default; any other by its name.
        let loud = Outgoing { sound: Some("Default".into()), ..card.clone() };
        assert!(!toast_xml(&loud).contains("<audio"));
        assert!(toast_xml(&Outgoing { sound: Some("IM".into()), ..card.clone() }).contains("<audio src=\"ms-winsoundevent:Notification.IM\"/>"));
        // A name is text, never markup.
        let odd = Outgoing { title: "<b>Tom & \"Jerry\"</b> · 0:44 saved".into(), body: "it's".into(), ..card };
        let xml = toast_xml(&odd);
        assert!(xml.contains("<text>&lt;b&gt;Tom &amp; &quot;Jerry&quot;&lt;/b&gt; · 0:44 saved</text><text>it&apos;s</text>"), "{xml}");
        assert_eq!(toast_tag(7), "call-7");
        assert!(toast_tag(u64::MAX).len() <= 64 && toast_tag(999_999_999).len() <= 16, "Windows' limits for a tag");
        let win = include_str!("after_call_card.rs");
        let win = &win[win.find("mod win {").unwrap()..];
        let win = &win[..win.find("\n}\n").unwrap()];
        for step in ["toast.SetTag(&HSTRING::from(toast_tag(number)))?", "toast.SetGroup(&HSTRING::from(TOAST_GROUP))?", "lock(&SHOWN).push((number, toast.clone()))", "history.RemoveGroupedTagWithId(", "notifier.Hide(&toast)"] {
            assert!(win.contains(step), "{step}");
        }
        assert!(!win.contains("thread::spawn") && !win.contains("wait_for"), "nothing waits");
    }

    #[test]
    fn a_mac_keeps_one_button_until_its_menu_has_run_on_a_mac() {
        // The menu (two or more actions behind one button) sets private NSUserNotification keys: off until a real Mac
        // run, so a Mac's notification has Transcribe alone and its own click opens the choice, Delete included.
        const { assert!(!MAC_MENU) };
        assert_eq!(ONE_BUTTON, cfg!(target_os = "macos"));
        let mac = include_str!("after_call_card.rs");
        let mac = &mac[mac.find("pub(super) fn show(app: &tauri::AppHandle").unwrap()..];
        let mac = &mac[..mac.find("\n    }\n").unwrap()];
        assert!(mac.contains("all @ [_, _, ..] if super::MAC_MENU => {\n                note.main_button(MainButton::DropdownActions(&menu, all));"), "{mac}");
        assert!(mac.contains("[first, ..] => {\n                note.main_button(MainButton::SingleAction(first));"), "otherwise the first alone");
        assert!(include_str!("after_call_card.rs").contains("outgoing(notice, state, ONE_BUTTON)"), "what is sent follows it");
        // With the menu on (once a Mac run passes), its items and its own title answer as below.
        let card = outgoing(&Notice::Card("a".into()), &asking("a"), false).unwrap();
        assert_eq!(mac_action(Some("Transcribe"), &card.actions), "transcribe");
        assert_eq!(mac_action(Some("Delete"), &card.actions), "delete");
        assert_eq!(mac_action(Some(MENU_TITLE), &card.actions), "tap", "the menu's own title: the choice in the main window");
        assert_eq!(mac_action(None, &card.actions), "tap");
        let deleted = outgoing(&Notice::Deleted("b".into()), &AfterCallState { done: Some(done("b", CallChoice::Delete)), ..Default::default() }, false).unwrap();
        assert_eq!(mac_action(Some("Undo"), &deleted.actions), "undo");
        // mac-notification-sys hands the menu's items over joined by commas: none of their words may hold one.
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        let words = ["Transcribe", "Delete", "Undo", "Review", MENU_TITLE];
        let ur = crate::words::accept("ur", words.into_iter().map(|k| (k.to_string(), catalogue[k].clone())).collect());
        for word in words {
            assert!(!word.contains(',') && !crate::words::tr_in(&ur, word).contains(','), "{word}");
        }
        assert_eq!(crate::words::tr_in(&ur, MENU_TITLE), "اختیارات", "the menu's title in Urdu");
    }

    #[test]
    fn a_withdraw_takes_back_only_the_oldest_that_says_the_same() {
        let w = |t: &str, b: &str, at: f64| (t.to_string(), t.to_string() + b, at);
        // Two calls with Ali both deleted: the older notification goes, the newer one stays with its Undo.
        let delivered = [w("Deleted", "", 200.0), w("Ali · 2:38 saved", "", 50.0), w("Deleted", "", 100.0)];
        let gone = |t: &str| (t.to_string(), t.to_string());
        assert_eq!(oldest_matches(&delivered, &[gone("Deleted")]), vec![2]);
        assert_eq!(oldest_matches(&delivered, &[gone("Deleted"), gone("Deleted")]), vec![2, 0], "two gone: two taken, oldest first");
        assert_eq!(oldest_matches(&delivered, &[gone("Deleted"), gone("Deleted"), gone("Deleted")]), vec![2, 0], "never more than there are");
        assert_eq!(oldest_matches(&delivered, &[gone("Saved")]), Vec::<usize>::new(), "nothing that says it");
        // An unknown delivery time counts as the newest.
        let unknown = [w("Deleted", "", f64::MAX), w("Deleted", "", 300.0)];
        assert_eq!(oldest_matches(&unknown, &[gone("Deleted")]), vec![1]);
        let mac = include_str!("after_call_card.rs");
        let mac = &mac[mac.find("pub(super) fn withdraw(").unwrap()..];
        assert!(mac[..mac.find("\n    }\n").unwrap()].contains("for i in super::oldest_matches(&words, &gone)"), "the Mac takes back only those");
    }

    #[test]
    fn only_the_call_choice_s_notifications_are_followed() {
        // The notification plugin follows every notification once anything listens for actions (an `on_action` handler
        // or a page's `onAction`): nothing here does, so the app's other notifications are shown and forgotten.
        fn scan(dir: &std::path::Path, found: &mut Vec<String>) {
            for entry in std::fs::read_dir(dir).unwrap().flatten() {
                let path = entry.path();
                if path.is_dir() {
                    if !path.ends_with("node_modules") {
                        scan(&path, found);
                    }
                } else if path.extension().is_some_and(|e| e == "rs" || e == "ts" || e == "tsx") {
                    let code = std::fs::read_to_string(&path).unwrap_or_default();
                    let code = code.split("\n#[cfg(test)]").next().unwrap_or_default();
                    if code.contains(".on_action(") || (code.contains("onAction(") && code.contains("plugin-notification")) {
                        found.push(path.display().to_string());
                    }
                }
            }
        }
        let root = std::path::Path::new(env!("CARGO_MANIFEST_DIR"));
        let mut found = Vec::new();
        scan(&root.join("src"), &mut found);
        scan(&root.join("../src"), &mut found);
        assert!(found.is_empty(), "notification actions followed in {found:?}");
        let code = include_str!("after_call_card.rs");
        let code = code.split("\n#[cfg(test)]").next().unwrap();
        assert!(!code.contains("register_action_types") && !code.contains("notify_rust"), "its own path");
        assert!(code.contains("mac_notification_sys::{MainButton, Notification, NotificationResponse}") && code.contains("ToastNotification::CreateToastNotification(&xml)"));
    }

    #[test]
    fn a_click_does_what_its_button_says() {
        let card = Notice::Card("rec-1".into());
        assert_eq!(act_for("transcribe", &card), Act::Answer("rec-1".into(), CallChoice::Transcribe));
        assert_eq!(act_for("delete", &card), Act::Answer("rec-1".into(), CallChoice::Delete));
        assert_eq!(act_for("tap", &card), Act::Open("rec-1".into()), "the notification itself: the choice in the main window");
        let deleted = Notice::Deleted("rec-1".into());
        assert_eq!(act_for("undo", &deleted), Act::Undo("rec-1".into()));
        assert_eq!(act_for("tap", &deleted), Act::Open("rec-1".into()));
        let calls = Notice::Group { newest: "rec-2".into(), count: 2 };
        assert_eq!(act_for("review", &calls), Act::Review);
        assert_eq!(act_for("tap", &calls), Act::Review);
        assert_eq!(notice_actions(&card, false), vec!["transcribe", "delete"], "Windows: Transcribe and Delete");
        assert_eq!(notice_actions(&card, true), vec!["transcribe"], "a Mac: Transcribe, and a click opens the choice");
        assert_eq!(notice_actions(&deleted, true), vec!["undo"]);
        assert_eq!(notice_actions(&calls, false), vec!["review"]);
    }

    #[test]
    fn the_card_sits_next_to_the_drawn_pill_toward_the_middle_and_on_screen() {
        let area = WorkArea { x: 0, y: 25, w: 1500, h: 950 };
        let size = (344, 96);
        // The pill window is 352 wide; the pill drawn in it, 148 wide, centred, 40 tall under 4 px at its top.
        let regions = [RectPx { x: 102.0, y: 4.0, w: 148.0, h: 40.0, edge: None }];
        let shape = pill_shape(&regions, 84.0, false);
        let drawn = |at: (i32, i32)| drawn_pill(at, (352, 84), shape, 1.0, 48);
        assert_eq!(drawn((8, 400)), (110, 404, 148, 40));
        // Its shape at twice the scale (Windows at 200 %): physical pixels.
        assert_eq!(drawn_pill((16, 800), (704, 168), shape, 2.0, 96), (220, 808, 296, 80));
        // Never drawn (no shape kept): the window's top, as before.
        assert_eq!(drawn_pill((8, 400), (352, 84), None, 1.0, 48), (8, 400, 352, 48));
        assert_eq!(pill_shape(&[RectPx { x: 5.0, y: 5.0, w: 0.0, h: 9.0, edge: None }], 84.0, false), None, "nothing drawn");
        // The card (12 px inside its window) 4 px from the drawn pill.
        let (gap, room) = (4, 12);
        // The pill at the top centre: under it, centred.
        let pill = drawn((574, 33));
        assert_eq!(card_spot(area, pill, size, gap, room), (574 + 176 - 172, 33 + 4 + 40 + 4 - 12));
        // At the bottom centre: above it.
        let pill = drawn((574, 880));
        assert_eq!(card_spot(area, pill, size, gap, room).1, 880 + 4 - 4 + 12 - 96);
        // On the left edge: right of the drawn pill, the card 4 px from it (not 4 px from its wider window and a
        // shadow's room further, 114 px on), level with it.
        let pill = drawn((8, 400));
        let (x, y) = card_spot(area, pill, size, gap, room);
        assert_eq!((x, y), (8 + 102 + 148 + 4 - 12, 404 + (40 - 96) / 2));
        assert_eq!(x + 12 - (8 + 102 + 148), 4, "the card's own edge");
        // On the right edge: left of the drawn pill, as close.
        let pill = drawn((1140, 400));
        let (x, _) = card_spot(area, pill, size, gap, room);
        assert_eq!(x, 1140 + 102 - 4 + 12 - 344);
        assert_eq!((1140 + 102) - (x + 344 - 12), 4);
        // Never off screen, wherever the pill is.
        for at in [(-200, -200), (1400, 900), (0, 25), (1148, 891), (700, 2000)] {
            let (x, y) = card_spot(area, drawn(at), size, gap, room);
            assert!(x >= area.x && y >= area.y && x + size.0 as i32 <= area.x + area.w as i32 && y + size.1 as i32 <= area.y + area.h as i32, "{at:?}");
        }
        // A second display to the right: the card stays on the pill's display.
        let right = WorkArea { x: 1500, y: 0, w: 1920, h: 1080 };
        let (x, _) = card_spot(right, drawn((1500 + 784, 8)), size, gap, room);
        assert!(x >= right.x);
        // The window's place takes the pill's shape as the click-through poll last saw it drawn.
        let place = include_str!("overlay/mod.rs");
        let place = &place[place.find("pub fn place_beside_pill<").unwrap()..];
        let place = &place[..place.find("\n}\n").unwrap()];
        assert!(place.contains("crate::after_call_card::last_pill()") && place.contains("crate::after_call_card::drawn_pill(pill.0, pill.1, shape, unit, visible)"), "{place}");
    }

    #[test]
    fn the_pill_is_the_shape_against_its_edge_and_is_kept_once_it_closes() {
        // PILL-01…04: one pill, drawn against the top of its window, or its bottom when it opens upwards; its menu,
        // notices and warnings lie beyond it, in the same window.
        let pill = RectPx { x: 96.0, y: 6.0, w: 160.0, h: 44.0, edge: None };
        let menu = RectPx { x: 60.0, y: 52.0, w: 232.0, h: 240.0, edge: None };
        let banner = RectPx { x: 20.0, y: 52.0, w: 312.0, h: 36.0, edge: None };
        assert_eq!(pill_shape(&[menu, pill, banner], 300.0, false), Some(PillShape { x: 96.0, from_edge: 6.0, w: 160.0, h: 44.0, up: false }));
        // Opening upwards (a pill low on the screen): the pill at the window's bottom, its menu above it.
        let pill_up = RectPx { x: 96.0, y: 250.0, w: 160.0, h: 44.0, edge: None };
        let menu_up = RectPx { x: 60.0, y: 8.0, w: 232.0, h: 240.0, edge: None };
        let up = pill_shape(&[menu_up, pill_up], 300.0, true).unwrap();
        assert_eq!(up, PillShape { x: 96.0, from_edge: 6.0, w: 160.0, h: 44.0, up: true });
        // Kept from the window's bottom: the window that grew for the menu has shrunk back (84) by the time the card
        // shows, and keeps its bottom, so the pill is where it was drawn.
        let grown = drawn_pill((8, 600), (352, 300), Some(up), 1.0, 48);
        let shrunk = drawn_pill((8, 600 + 300 - 84), (352, 84), Some(up), 1.0, 48);
        assert_eq!(grown, (104, 850, 160, 44));
        assert_eq!(shrunk, grown);
        // The poll keeps it whenever the pill's regions change, while the pill shows; a closed pill marks nothing, so
        // what was kept stays for the card.
        pill_drawn(&[pill], 84.0, false);
        pill_drawn(&[], 84.0, false);
        assert_eq!(last_pill(), Some(PillShape { x: 96.0, from_edge: 6.0, w: 160.0, h: 44.0, up: false }));
        let poll = include_str!("overlay/mod.rs");
        let poll = &poll[poll.find("pub fn spawn_clickthrough_poll<").unwrap()..];
        let poll = &poll[..poll.find("\n}\n").unwrap()];
        assert!(poll.contains("crate::after_call_card::pill_drawn(rects, height, latched_anchor().is_some_and(|a| a.up))"), "{poll}");
        assert!(poll.contains("regions.get(PILL).filter(|r| pill_kept.as_ref() != Some(*r))"), "read only when they change");
        // Stop and delete closes the pill with its recording; a pill the person hid reports no regions either, and its
        // calls go in notifications, but with notifications off the card shows: both beside the pill as last drawn.
        assert_eq!(surface(SurfaceInput { pill_hidden: true, ..input() }), Surface::Notification);
        assert_eq!(surface(SurfaceInput { pill_hidden: true, notifications_on: false, ..input() }), Surface::Card);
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
    fn its_lengths() {
        assert_eq!(duration_text(158_000), "2:38");
        assert_eq!(duration_text(2_000), "0:02");
        assert_eq!(duration_text(100_000), "1:40");
        assert_eq!(duration_text(3_753_400), "1:02:33");
        assert_eq!(duration_text(0), "0:00");
        assert_eq!(duration_text(1_600), "0:02", "rounded as the window rounds");
    }

    #[test]
    fn its_words_are_the_window_s_lines_in_urdu() {
        let catalogue: std::collections::HashMap<String, String> = serde_json::from_str(include_str!("../../src/i18n/ur.json")).unwrap();
        let known = crate::words::known();
        for line in [":name · :duration saved", ":count calls saved as audio", ":count calls", "Transcribe", "Delete", "Undo", "Deleted", "Call", "Recording", "Review", MENU_TITLE] {
            assert!(known.iter().any(|k| k == line), "{line:?} is a core line");
            assert!(catalogue.contains_key(line), "{line:?} has Urdu");
        }
        // Undo is the app's واپس کریں; واپس لیں is Revoke in the approved terms.
        assert_eq!(catalogue["Undo"], "واپس کریں");
        assert!(!catalogue.contains_key("call_choice_context.undo"));
        let urdu = crate::words::Words { language: "ur".into(), lines: std::collections::HashMap::from([(":name · :duration saved".to_string(), catalogue[":name · :duration saved"].clone())]) };
        assert_eq!(crate::words::tr_with_in(&urdu, ":name · :duration saved", &[("name", "Ali"), ("duration", "2:38")]), "\u{2068}Ali\u{2069} · \u{2068}2:38\u{2069} محفوظ");
        // The grouped headline in Urdu: the plural form, as the card's tc() picks it.
        let urdu = crate::words::accept("ur", [":count calls", ":count calls saved as audio"].into_iter().map(|k| (k.to_string(), catalogue[k].clone())).collect());
        assert_eq!(crate::words::tr_count_in(&urdu, ":count calls", 2), "\u{2068}2\u{2069} کالز");
        assert_eq!(crate::words::tr_count_in(&urdu, ":count calls saved as audio", 3), "\u{2068}3\u{2069} کالز کی آڈیو محفوظ ہو گئی");
    }

    #[test]
    fn a_call_not_recorded_shows_on_the_card_and_never_as_one_more_notification() {
        let state = AfterCallState { refused: Some(crate::after_call::CallRefused::storage_full("whatsapp", chrono::Utc::now())), ..Default::default() };
        assert_eq!(render(Surface::Classic, &state, None), Render::Window);
        assert_eq!(render(Surface::Card, &state, None), Render::Window);
        // Away from the card the storage notification (refusal::say) has said it already.
        for surface in [Surface::Notification, Surface::QuietNotification, Surface::Muted, Surface::Silent] {
            assert_eq!(render(surface, &state, None), Render::Nothing, "{surface:?}");
        }
    }
}
