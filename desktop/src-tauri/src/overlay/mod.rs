//! Overlay-type windows: caption overlay, dictation box, recording pill and the after-call window (the "Saved · Undo"
//! toast, the ask-me chip and the unknown-app chip, label `review`). Built on first use and
//! destroyed after they have been hidden for a while (lifecycle.rs, C9), visible once built (the captions and the Live
//! Assist card only once the privacy service has read their capture flag back as set: `privacy::gate`), unfocused and
//! unfocusable (never `show()` or `set_focus()` — tao ≥ 0.37.1 would steal focus; tao builds them with
//! `WS_EX_NOACTIVATE` and `SW_SHOWNOACTIVATE`, so one built mid-call never takes focus either); "hidden" = the view
//! renders nothing and reports no hit regions, so the window is fully click-through. docs/research/desktop-tauri.md §2.
//! The one exception: the Call Assistant card takes the keyboard while its Ask field is in use, and only then
//! ([`keyboard`]).

pub mod call;
pub mod compact;
pub mod drag;
pub mod floating;
pub mod follow;
pub mod geometry;
pub mod hud;
pub mod in_call;
pub mod keyboard;
pub mod pill_life;
pub mod place;
pub mod stack;
pub mod styles;
#[cfg(target_os = "macos")]
pub mod macos;
pub mod pointer;

use std::collections::HashMap;
use std::sync::Mutex;
use std::time::Duration;

use tauri::{AppHandle, Emitter, Manager, Runtime, WebviewUrl, WebviewWindow, WebviewWindowBuilder};

use crate::lifecycle;
use crate::settings::{CaptionSize, CaptionStyle, CaptionWidth, Settings};
use geometry::{Corner, PillPosition, RectPx, Spot, WorkArea, area_for, clamp_into, caption_overlay_size_for, cursor_in_regions_scaled, dock, pill_origin_scaled, rescue_scaled, scale_or_last, settled, size_at, spot_on};

pub const OVERLAY: &str = "overlay";
pub const DICTATION: &str = "dictation";
pub const PILL: &str = "pill";
pub const REVIEW: &str = "review";

/// Every overlay-type window: same builder flags, click-through unless the cursor is over a reported region.
pub const WINDOWS: [&str; 6] = [OVERLAY, DICTATION, PILL, REVIEW, ASSIST, MIC_PROMPT];
/// The windows kept on screen when a display goes away or moves (`keep_on_screen`): the overlays and Live Translate,
/// whose clicks it locks and unlocks itself, so it stays out of the click-through poll's [`WINDOWS`].
pub const RESCUED: [&str; 7] = [OVERLAY, DICTATION, PILL, REVIEW, ASSIST, MIC_PROMPT, crate::translate::WINDOW];
/// The "Record?" prompt's own window (CA-A6, its second look, `ca_mic_prompt_v2`): small, at the top right of the main
/// display, hidden from screen shares (privacy's `Floating` kind), never focused, on the screen only with the prompt drawn.
pub const MIC_PROMPT: &str = "mic-prompt";
/// Its size: the prompt (two lines and its buttons, taller in Urdu) and its menu under it, with room for their shadow.
pub const MIC_PROMPT_SIZE: (f64, f64) = (360.0, 320.0);
/// The prompt's edge is this far from the display's top and right edges.
pub const PROMPT_EDGE_LOGICAL: f64 = 16.0;
/// The window's own padding around the prompt (micPrompt's root, v2.css `.el-mic-prompt-root`).
pub const PROMPT_PADDING_LOGICAL: f64 = 10.0;

/// Where the prompt's window goes (pure): the prompt [`PROMPT_EDGE_LOGICAL`] from the top right of the work area.
pub fn prompt_spot(area: WorkArea, size: (u32, u32), scale: f64) -> (i32, i32) {
    dock(area, size, Corner::TopRight, margin_units(scale, PROMPT_EDGE_LOGICAL - PROMPT_PADDING_LOGICAL))
}

/// Puts the prompt's window at the top right of the main display, wherever the pill is.
fn place_prompt<R: Runtime>(window: &WebviewWindow<R>) {
    let (Some(desk), Some((_, size))) = (Desk::read(window), frame_of(window)) else { return };
    let (area, scale) = desk.primary();
    put(window, prompt_spot(area, size_at(size, frame_scale(window), scale), scale));
}

/// The Live Assist card (the privacy service's name for it).
pub const ASSIST: &str = crate::privacy::ASSIST;

/// The dictation capsule's window: the capsule (about 260 x 40, wider only for a refused start's settings button) and
/// the room for its shadow. Its page draws nothing else, and the rest of the window lets clicks through.
pub const DICTATION_SIZE: (f64, f64) = (320.0, 52.0);
/// The pill window: the pill, and under it the bookmark tray or (the classic look) a one-row warning or the start
/// banner's one line. It never takes more of the screen than that; only while its menu shows does it grow to
/// [`PILL_OPEN_SIZE`]. (The new look's pill, 40 px in Urdu, and its shadow take 54 of the 84: any row under it, a
/// warning or the start banner, gets [`PILL_WARNING_SIZE`].)
pub const PILL_SIZE: (f64, f64) = (352.0, 84.0);
/// The pill window while its menu (More at its longest, eight rows: the call's two choices, Show captions, Show Live
/// Assist card, Capture screen now, Capture slides automatically, Hide from screen shares ›, Stop and delete) shows. The
/// last row ends at 309 px in English and 317 in Urdu; the rest is room for its edge and shadow, so Stop and delete is
/// never cut.
pub const PILL_OPEN_SIZE: (f64, f64) = (352.0, 340.0);
/// The warning under the pill (the other side not being recorded, 2.0.6): its sentence on a line of its own and its two
/// buttons under it, kept above the open menu or banner: 70 px in an Urdu window, with the gap above it.
pub const PILL_WARNING_ROW: f64 = 80.0;
/// The pill window closed with that warning under it: the Urdu pill (40 px) over it, and the shadow under it (the new
/// look shows any warning row in this size).
pub const PILL_WARNING_SIZE: (f64, f64) = (352.0, 132.0);
/// How much of the pill window the pill itself takes (the after-call card goes right under it).
pub const PILL_VISIBLE_LOGICAL: f64 = 48.0;
/// The after-call window for a confirmation, a short grouped card or the unknown-app chip; it grows only for what it
/// shows ([`review_base`]).
pub const REVIEW_SIZE: (f64, f64) = (360.0, 168.0);
/// The after-call window while the card shows (with its first-time line at most), before any rows held under it.
pub const REVIEW_CARD_SIZE: (f64, f64) = (360.0, 240.0);
/// One call's row (what was done, its name, Transcribe and Undo) in the grouped card or under the card.
pub const ROW_LOGICAL: f64 = 44.0;
/// The "+N more" line.
pub const MORE_LOGICAL: f64 = 24.0;
/// The grouped card without its rows: its first line and the room around it.
pub const GROUP_FRAME_LOGICAL: f64 = 80.0;
/// The tallest the after-call window gets; past it the card scrolls (every Delete row is still there).
pub const REVIEW_MAX_HEIGHT: f64 = 480.0;

/// The pill's menu or the start banner is open (the pill page says so, `pill_expanded`).
static PILL_OPEN: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);
/// The pill's controls show, however they opened (a hover, a click, the menu; the page says so, `pill_controls`): Esc is
/// read from the system only while they or the menu show.
static PILL_CONTROLS: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);
/// A warning row shows under the pill as well (the page says so with the menu or banner).
static PILL_WARNING: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);
/// Where the pill is drawn in its window and which way it opens (the page is told, `pill:anchor`): set where the window
/// is placed (shown, dropped, moved to another display, put back on screen), never from a window grown for its menu.
static PILL_ANCHOR: std::sync::Mutex<Option<geometry::PillAnchor>> = std::sync::Mutex::new(None);

fn latched_anchor() -> Option<geometry::PillAnchor> {
    *PILL_ANCHOR.lock().unwrap_or_else(|p| p.into_inner())
}

/// The pill is drawn for `anchor` from now on: kept, and the page told (it draws the pill against that side of its
/// window, at its bottom when it opens upwards).
pub fn latch_anchor<R: Runtime>(app: &AppHandle<R>, anchor: geometry::PillAnchor) {
    let changed = PILL_ANCHOR.lock().unwrap_or_else(|p| p.into_inner()).replace(anchor) != Some(anchor);
    if changed {
        let _ = app.emit_to(PILL, "pill:anchor", anchor);
    }
}

/// Where the pill in its window at its place now opens towards, read from the window as a start reads it.
fn anchor_of_window<R: Runtime>(window: &WebviewWindow<R>) -> Option<geometry::PillAnchor> {
    let ((x, y), size) = frame_of(window)?;
    let desk = Desk::read(window)?;
    let (area, _) = desk.holding(centre((x, y), size));
    Some(geometry::window_anchor(area, (x, y), size))
}

/// Whether a placed window says where the pill is drawn (pure): only the pill's own. The Live Assist card is placed the
/// same way (`place_pill`), and must not turn the pill's anchor, nor the way its material keeps to an edge.
fn anchors_pill(label: &str) -> bool {
    label == PILL
}

/// The pill's window has been put at its place since it was built ([`placed_pill`]), or the person took it
/// ([`pill_taken`]). Until then it stands where the system puts a new window, and the after-call window goes beside
/// where the pill will open ([`pill_beside`]), not there. On every system: AppKit centres a new window (every Intel smoke
/// run had the after-call window in the middle of the screen, beside nothing), and Windows puts it at its default spot
/// by the top left (`CW_USEDEFAULT`), where the card would have opened as far from the pill.
static PILL_PLACED: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);

/// When the pill's window was built (none while it is being built): one not placed [`PILL_PLACE_WAIT`] after counts as
/// where it stands.
static PILL_BUILT: Mutex<Option<std::time::Instant>> = Mutex::new(None);

/// How long a pill window not placed yet counts as not where it stays: its place is asked for at once and once more
/// [`PLACE_AGAIN_AFTER`] later, each waiting up to 2 s for the displays on a busy main thread (`macos::screens`). Past
/// this, its place could not be worked out: where it stands is where it is. A guess, not a bound: a frame read has no
/// time limit, so a place can still land later; the after-call window then follows the pill ([`after_pill_placed`]).
pub const PILL_PLACE_WAIT: Duration = Duration::from_secs(6);

/// How long after its place could not be worked out the pill's place is asked for once more.
const PLACE_AGAIN_AFTER: Duration = Duration::from_secs(1);

/// How long the pill's window has stood since it was built (none while it is being built).
fn pill_standing() -> Duration {
    PILL_BUILT.lock().unwrap_or_else(|p| p.into_inner()).map_or(Duration::ZERO, |at| at.elapsed())
}

/// The person took the pill (a drag): where it goes is theirs, and no place asked for again moves it.
pub(super) fn pill_taken() {
    PILL_PLACED.store(true, std::sync::atomic::Ordering::SeqCst);
}

/// What a place asked for a window by the pill's rule ([`place_pill`]) came to.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Placing {
    /// Put at its place.
    Put,
    /// Left where it is: the pill was placed meanwhile, or the person has it.
    Left,
    /// Not worked out: the displays or the window's frame not read, or no display to put it on.
    Failed,
}

/// What a place asked for a window by the pill's rule does (pure): put it at the place `worked_out`, unless it is the
/// pill (`pill`) and it was placed meanwhile (`placed`) or the person holds it (`held`), as read right before the move.
/// Working the place out can take seconds (the displays wait up to 2 s on a busy main thread, a frame read longer), and
/// a pill taken meanwhile stays under the pointer; it needs no other place asked for then either.
pub fn placing(worked_out: bool, pill: bool, placed: bool, held: bool) -> Placing {
    if pill && (placed || held) {
        Placing::Left
    } else if worked_out {
        Placing::Put
    } else {
        Placing::Failed
    }
}

/// What follows the pill once [`place_pill`] put it (`placing`; pure), into [`follow_pill`].
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Follow {
    /// The windows attached to it are put in order around it (PILL-06).
    pub stack: bool,
    /// The after-call window is placed beside it again.
    pub card: bool,
}

/// What follows the pill to where [`place_pill`] put it (pure): the windows attached to it, and the after-call window
/// while it shows (`card_shown`). That one goes by its own rule ([`OWN_PLACE`]), never with the stack: placed while the
/// pill stood unplaced, it went beside the spot the pill was to open at, or beside the pill where it stood once
/// [`PILL_PLACE_WAIT`] was past, and a place that lands after that wait would leave it there. Nothing follows a pill
/// left alone (its drop puts the stack in order) or not put.
pub fn after_pill_placed(placing: Placing, card_shown: bool) -> Follow {
    let put = placing == Placing::Put;
    Follow { stack: put, card: put && card_shown }
}

/// A window's frame: its top-left and its size, in [`Desk`]'s units.
pub type WindowFrame = ((i32, i32), (u32, u32));

/// The pill the after-call window goes beside (pure), and whether it is the pill's window (its drawn shape counts): the
/// window's `real` frame once it was placed (`placed`), or once it has stood `standing` past [`PILL_PLACE_WAIT`] (its
/// place could not be worked out twice: where it stands is where it stays); else the `computed` spot where it opens,
/// where [`place_pill`] puts it by the same rule. The real frame when no spot could be worked out; none with neither.
pub fn pill_beside(real: Option<WindowFrame>, placed: bool, standing: Duration, computed: Option<WindowFrame>) -> Option<(WindowFrame, bool)> {
    match real {
        Some(frame) if placed || standing >= PILL_PLACE_WAIT => Some((frame, true)),
        _ => computed.map(|spot| (spot, false)).or(real.map(|frame| (frame, true))),
    }
}

/// The pill's window was placed: it is drawn for where it now is.
fn placed_pill<R: Runtime>(window: &WebviewWindow<R>) {
    if !anchors_pill(window.label()) {
        return;
    }
    PILL_PLACED.store(true, std::sync::atomic::Ordering::SeqCst);
    if let Some(anchor) = anchor_of_window(window) {
        latch_anchor(window.app_handle(), anchor);
    }
}
/// The after-call window's height now (logical px at 100 % text, as f64 bits): it grows before it draws something
/// taller and keeps that size until it has nothing left to show.
static REVIEW_HEIGHT: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(0);
/// The after-call window draws the small card (`after_call_card`, interface flag `v21_aftercall_card`).
static REVIEW_SMALL: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);
/// The unknown-app chip is in the after-call window (it needs the window's full size).
static REVIEW_ASKING: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(false);

/// The after-call window's smallest size now: the small card's window while it shows, else its old size.
fn review_floor() -> (f64, f64) {
    use std::sync::atomic::Ordering::SeqCst;
    if REVIEW_SMALL.load(SeqCst) && !REVIEW_ASKING.load(SeqCst) { crate::after_call_card::WINDOW } else { REVIEW_SIZE }
}

fn review_height() -> f64 {
    let bits = REVIEW_HEIGHT.load(std::sync::atomic::Ordering::SeqCst);
    let floor = review_floor().1;
    if bits == 0 { floor } else { f64::from_bits(bits).max(floor) }
}

fn set_review_height(height: f64) {
    REVIEW_HEIGHT.store(height.to_bits(), std::sync::atomic::Ordering::SeqCst);
}

/// The pill window's size at 100 % text (pure): its old size (the pill and one row under it: a warning, the bookmark
/// tray), room for the menu or the start banner while open, and a row more for a warning shown with them.
pub fn pill_base(open: bool, warning: bool) -> (f64, f64) {
    match (open, warning) {
        (false, false) => PILL_SIZE,
        (false, true) => PILL_WARNING_SIZE,
        (true, false) => PILL_OPEN_SIZE,
        (true, true) => (PILL_OPEN_SIZE.0, PILL_OPEN_SIZE.1 + PILL_WARNING_ROW),
    }
}

/// The height a list of rows takes (pure): the rows it shows (every Delete, `after_call::visible_rows`) and "+N more".
fn rows_height(calls: &[crate::after_call::CallDone]) -> f64 {
    let (shown, more) = crate::after_call::visible_rows(calls);
    shown.len() as f64 * ROW_LOGICAL + if more > 0 { MORE_LOGICAL } else { 0.0 }
}

/// The after-call window's size at 100 % text (pure): room for what it shows (the card and the rows held under it, or
/// the grouped card and its rows), never less than its old size and at most [`REVIEW_MAX_HEIGHT`].
pub fn review_base(state: &crate::after_call::AfterCallState) -> (f64, f64) {
    if state.compact {
        return crate::after_call_card::window_size(state);
    }
    let height = if state.ask.is_some() {
        REVIEW_CARD_SIZE.1 + rows_height(&state.held)
    } else if let Some(group) = &state.group {
        GROUP_FRAME_LOGICAL + rows_height(&group.calls)
    } else {
        REVIEW_SIZE.1
    };
    (REVIEW_SIZE.0, height.clamp(REVIEW_SIZE.1, REVIEW_MAX_HEIGHT))
}

/// The base size of `label` now.
fn base_now(label: &str) -> Option<(f64, f64)> {
    use std::sync::atomic::Ordering::SeqCst;
    match label {
        // Built under RD-1's flag, as wide as the open pill ([`floating::pill_frame`]).
        PILL => Some(floating::pill_frame(pill_base(PILL_OPEN.load(SeqCst), PILL_WARNING.load(SeqCst)))),
        REVIEW => Some((review_floor().0, review_height())),
        DICTATION => Some(DICTATION_SIZE),
        MIC_PROMPT => Some(MIC_PROMPT_SIZE),
        _ => None,
    }
}

/// The pill page opens or closes its menu or the start banner: the window grows for it (before the page draws it, so
/// nothing is clipped for a frame; call from an async command), towards the middle of the screen (upwards for a pill
/// drawn at its window's bottom, low on the screen, its bottom staying put), and gives the screen back the same way when
/// it closes; the pill itself never moves. Says where the pill opens towards, so the page draws the menu on that side.
pub fn set_pill_expanded(app: &AppHandle, open: bool, warning: bool) -> Option<geometry::PillAnchor> {
    use std::sync::atomic::Ordering::SeqCst;
    let anchor = pill_anchor_now(app);
    let was_open = PILL_OPEN.swap(open, SeqCst);
    let was_warning = PILL_WARNING.swap(warning, SeqCst);
    fit_to_text_size(app, PILL);
    // Its menu opens over the windows attached to it, including one shown after the pill was: the pill comes in front
    // of them (PILL-06).
    if open
        && !was_open
        && let Some(window) = app.get_webview_window(PILL)
    {
        bring_to_front(app, &window);
    }
    // The menu opens over the windows attached to the pill, which never move for it (PILL-06); the start banner stays
    // under the pill until it is dealt with, so they make room for it.
    if was_warning != warning {
        restack_later(app);
    }
    anchor
}

/// Brings `window` in front of the other floating windows without activating it or bringing EchoLedger forward. Not while
/// EchoLedger's windows are hidden (a screen share, or the person hid them): ordering it in would show it.
fn bring_to_front<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>) {
    if app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.concealed()) {
        return;
    }
    #[cfg(target_os = "macos")]
    macos::order(window, true);
    #[cfg(windows)]
    {
        use windows::Win32::Foundation::HWND;
        use windows::Win32::UI::WindowsAndMessaging::{HWND_TOPMOST, SWP_NOACTIVATE, SWP_NOMOVE, SWP_NOSIZE, SetWindowPos};
        if let Ok(hwnd) = window.hwnd() {
            let hwnd = hwnd.0 as isize;
            let _ = window.run_on_main_thread(move || {
                // SAFETY: the window's own handle, on the thread that owns it.
                let _ = unsafe { SetWindowPos(HWND(hwnd as *mut _), Some(HWND_TOPMOST), 0, 0, 0, 0, SWP_NOMOVE | SWP_NOSIZE | SWP_NOACTIVATE) };
            });
        }
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    let _ = window;
}

/// The pill page's controls show or hide (`pill_controls`): while they show, Esc closes them.
pub fn set_pill_controls(open: bool) {
    PILL_CONTROLS.store(open, std::sync::atomic::Ordering::SeqCst);
}

/// Where the pill is drawn and opens towards now: as kept where its window was placed, else read from the window.
pub fn pill_anchor_now<R: Runtime>(app: &AppHandle<R>) -> Option<geometry::PillAnchor> {
    if let Some(anchor) = latched_anchor() {
        return Some(anchor);
    }
    let anchor = anchor_of_window(&app.get_webview_window(PILL)?)?;
    latch_anchor(app, anchor);
    Some(anchor)
}

/// The pill and the after-call card grow with the system's text size (D-141), up to twice their size.
pub const TEXT_SCALE_MAX: f64 = 2.0;

/// A window's size for the system's text size (pure): `base` at 100 %, grown in proportion, never past
/// [`TEXT_SCALE_MAX`] times `base`; an unreadable scale is 100 %.
pub fn scaled_size(base: (f64, f64), text_scale: f64) -> (f64, f64) {
    let scale = if text_scale.is_finite() { text_scale.clamp(1.0, TEXT_SCALE_MAX) } else { 1.0 };
    ((base.0 * scale).round(), (base.1 * scale).round())
}

/// Whether a window `current` (logical) is to change to `wanted` (pure): more than a pixel apart either way.
pub fn needs_resize(current: (f64, f64), wanted: (f64, f64)) -> bool {
    (current.0 - wanted.0).abs() > 1.0 || (current.1 - wanted.1).abs() > 1.0
}

/// The pill or the after-call card at the size for the system's text size now (D-141). Read again each time one is
/// shown and at every screen check while one is built (`keep_on_screen`), so a change in Settings reaches it without a
/// restart. The pill keeps its centre; the card stays docked bottom-right.
pub fn fit_to_text_size<R: Runtime>(app: &AppHandle<R>, label: &str) {
    let Some(base) = base_now(label) else { return };
    let Some(window) = app.get_webview_window(label) else { return };
    let (Ok(scale), Ok(inner)) = (window.scale_factor(), window.inner_size()) else { return };
    let current = (f64::from(inner.width) / scale, f64::from(inner.height) / scale);
    let wanted = scaled_size(base, text_scale());
    if !needs_resize(current, wanted) {
        return;
    }
    let before = frame_of(&window);
    if label == REVIEW {
        // The size, then the frame read back for docking: in order ([`resize`]).
        if resize(&window, wanted) {
            place_beside_pill(app, &window);
            // Moved and grown (a screen check, a text size changed): the windows attached to the pill keep clear of it.
            restack_later(app);
        }
    } else if label == MIC_PROMPT {
        if resize(&window, wanted) {
            place_prompt(&window);
            // Moved and grown (a text size changed): the windows attached to the pill keep clear of it.
            restack_later(app);
        }
    } else if let Some(((x, y), (_, height))) = before {
        // The pill keeps its centre, and its bottom when it grew upwards: size and position in one step, so it is never
        // drawn at the new size in the old place. Frames are in physical pixels on Windows, in points on a Mac.
        let unit = if cfg!(target_os = "macos") { 1.0 } else { scale };
        let x = x - ((wanted.0 - current.0) / 2.0 * unit).round() as i32;
        let up = label == PILL && latched_anchor().is_some_and(|a| a.up);
        let at = geometry::grown_origin((x, y), height, (wanted.1 * unit).round() as u32, up);
        set_frame(&window, at, wanted, None);
    } else {
        resize(&window, wanted);
    }
}

/// A logical size in physical pixels at `scale` (pure): what a window's inner size takes on a Windows display.
pub fn frame_px(size: (f64, f64), scale: f64) -> (i32, i32) {
    ((size.0 * scale).round() as i32, (size.1 * scale).round() as i32)
}

/// Puts a window at `at` (in [`Desk`]'s units) with the inner `size` (logical px) in one step. `scale`: the scale of the
/// display it goes to (Windows: its size in physical pixels is taken at that scale); none, the one it is on now.
pub(crate) fn set_frame<R: Runtime>(window: &WebviewWindow<R>, at: (i32, i32), size: (f64, f64), scale: Option<f64>) {
    #[cfg(target_os = "macos")]
    {
        let _ = scale;
        macos::set_frame(window, at, size);
    }
    #[cfg(windows)]
    {
        use windows::Win32::Foundation::HWND;
        use windows::Win32::UI::WindowsAndMessaging::{SWP_NOACTIVATE, SWP_NOZORDER, SetWindowPos};
        let scale = scale.unwrap_or_else(|| scale_of(window));
        // The window's own edges, if any, on top of the inner size asked for.
        let edges = match (window.outer_size(), window.inner_size()) {
            (Ok(outer), Ok(inner)) => (outer.width.saturating_sub(inner.width) as i32, outer.height.saturating_sub(inner.height) as i32),
            _ => (0, 0),
        };
        let inner = frame_px(size, scale);
        let (w, h) = (inner.0 + edges.0, inner.1 + edges.1);
        if let Ok(hwnd) = window.hwnd() {
            let hwnd = hwnd.0 as isize;
            let _ = window.run_on_main_thread(move || {
                // SAFETY: the window's own handle, on the thread that owns it.
                let _ = unsafe { SetWindowPos(HWND(hwnd as *mut _), None, at.0, at.1, w, h, SWP_NOZORDER | SWP_NOACTIVATE) };
            });
        }
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        let _ = scale;
        let _ = window.set_size(tauri::LogicalSize::new(size.0, size.1));
        put(window, at);
    }
}

/// [`fit_to_text_size`] on a task of its own: it waits for the main thread, and a window is shown from places that
/// may hold a lock.
fn fit_to_text_size_later(app: &AppHandle, label: &'static str) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move { fit_to_text_size(&app, label) });
}

/// The system's text size as a factor: Windows' "Make text bigger" (Accessibility › Text size, 100–225 %); 1.0 on a
/// Mac, whose windows follow the display's scale instead.
pub fn text_scale() -> f64 {
    #[cfg(windows)]
    {
        use windows::Win32::System::Registry::{HKEY_CURRENT_USER, RRF_RT_REG_DWORD, RegGetValueW};
        use windows::core::{HSTRING, PCWSTR};
        let mut value: u32 = 100;
        let mut size = std::mem::size_of::<u32>() as u32;
        let status = unsafe {
            RegGetValueW(
                HKEY_CURRENT_USER,
                &HSTRING::from(r"Software\Microsoft\Accessibility"),
                PCWSTR(HSTRING::from("TextScaleFactor").as_ptr()),
                RRF_RT_REG_DWORD,
                None,
                Some((&mut value as *mut u32).cast()),
                Some(&mut size),
            )
        };
        if status.is_ok() { f64::from(value) / 100.0 } else { 1.0 }
    }
    #[cfg(not(windows))]
    {
        1.0
    }
}
/// The Live Assist card's window as it first opens: the card fills it (a long suggestion scrolls), and the person
/// resizes it from its edges (`place`); minimised to its bar, the rest lets clicks through. Card v2's window follows its
/// card ([`follow`]), this tall at most until the person drags it taller or shorter.
pub const ASSIST_SIZE: (f64, f64) = (560.0, 360.0);
const MARGIN_LOGICAL: f64 = 18.0;
const PILL_MARGIN_LOGICAL: f64 = 12.0;

/// Interactive rects per window label in CSS px, pushed from React on layout change (made physical at the window's
/// scale at each poll); the notify wakes the idle poll at once.
#[derive(Default)]
pub struct HitRegions(pub Mutex<HashMap<String, Vec<RectPx>>>, pub tokio::sync::Notify);

/// Poll period while some overlay is interactive (about 30 Hz, so the pointer is followed smoothly).
pub const ACTIVE_POLL: Duration = Duration::from_millis(33);
/// Poll period while every overlay is click-through and empty (C9: idle costs four wake-ups a second).
pub const IDLE_POLL: Duration = Duration::from_millis(250);

/// How often the built overlays are checked for being off screen (a display unplugged).
pub const SCREEN_CHECK: Duration = Duration::from_secs(5);

/// How long the click-through loop sleeps: short while a window has hit regions or still accepts clicks.
pub fn poll_period(has_regions: bool, all_ignoring: bool) -> Duration {
    if has_regions || !all_ignoring { ACTIVE_POLL } else { IDLE_POLL }
}

/// What `create_overlay` needs from the settings.
#[derive(Clone, Copy, Debug)]
pub struct OverlaySetup {
    pub corner: Corner,
    pub caption_lines: u8,
    pub caption_size: CaptionSize,
    pub caption_width: CaptionWidth,
    pub pill_position: Option<PillPosition>,
    pub assist_card_position: Option<PillPosition>,
    /// Where the person left the captions and the card, at their size (`place`).
    pub caption_place: Option<place::WindowPlace>,
    pub assist_card_place: Option<place::WindowPlace>,
    /// Where the person dragged the dictation capsule to (`place`); none: beside the pill, or top-centre.
    pub dictation_place: Option<place::WindowPlace>,
}

impl OverlaySetup {
    /// Read when a window is built, so a rebuilt one has the current corner, size and pill position (its capture flag
    /// comes from the privacy service).
    pub fn from_settings(settings: &Settings) -> Self {
        Self {
            corner: settings.overlay_corner,
            caption_lines: settings.caption_lines,
            caption_size: settings.caption_style.size,
            caption_width: settings.caption_style.width,
            pill_position: settings.pill_position,
            assist_card_position: settings.assist_card_position,
            caption_place: settings.caption_place,
            assist_card_place: settings.assist_card_place,
            dictation_place: settings.dictation_place,
        }
    }
}

/// A floating window's title (screen readers and the system's window lists say it), the card's with the assistant's
/// name as `ca_names` says when it is built (`words::named`).
fn title(label: &str) -> String {
    match label {
        OVERLAY => "EchoLedger captions".into(),
        crate::translate::WINDOW => "EchoLedger Live Translate".into(),
        DICTATION => "EchoLedger dictation".into(),
        PILL => "EchoLedger recording controls".into(),
        REVIEW => "EchoLedger after a call".into(),
        MIC_PROMPT => "EchoLedger microphone prompt".into(),
        ASSIST => crate::words::named("EchoLedger Call Assistant"),
        _ => "EchoLedger".into(),
    }
}

/// One builder for every overlay-type window. Flags verified against tauri-2.12.5
/// `src/webview/webview_window.rs` (`focusable` 927, `content_protected` 952, `skip_taskbar` 641,
/// `always_on_top` 615, `accept_first_mouse` 962). The capture flag is set by the privacy service before the window is
/// first shown and checked once it is built (`privacy::window`). On a Mac it is built on the main thread as a
/// non-activating panel from the start (`macos::build_on_main_as_panel`): once its content is in, AppKit and WebKit
/// observe the window, and its class can no longer change. There it is see-through until its page has drawn ([`drawn`]).
fn build<R: Runtime>(app: &AppHandle<R>, label: &str, size: (f64, f64)) -> tauri::Result<WebviewWindow<R>> {
    #[cfg(target_os = "macos")]
    {
        let (app, label) = (app.clone(), label.to_string());
        let on_main = app.clone();
        macos::build_on_main_as_panel(&on_main, move || {
            let window = build_window(&app, &label, size)?;
            // The windows whose page says when it drew (`window_ready`, the lifecycle's); Live Translate's page does not.
            if lifecycle::LABELS.contains(&label.as_str()) {
                macos::unseen_until_drawn(&window);
            }
            macos::note_built(&window);
            Ok(window)
        })
        .unwrap_or(Err(tauri::Error::FailedToReceiveMessage))
    }
    #[cfg(not(target_os = "macos"))]
    build_window(app, label, size)
}

fn build_window<R: Runtime>(app: &AppHandle<R>, label: &str, size: (f64, f64)) -> tauri::Result<WebviewWindow<R>> {
    let builder = crate::smoke::isolate(WebviewWindowBuilder::new(app, label, WebviewUrl::App("index.html".into())))
        .title(title(label))
        .inner_size(size.0, size.1)
        .transparent(true)
        .no_redirection_bitmap(true)
        .decorations(false)
        .shadow(false)
        .resizable(false)
        .always_on_top(true)
        .skip_taskbar(true)
        .visible_on_all_workspaces(true)
        .focused(false)
        .focusable(false)
        .accept_first_mouse(true)
        // The card and the captions are built off the screen: the privacy service brings them on once their capture
        // flag reads back as set (privacy::gate).
        .visible(!crate::privacy::reveals_itself(crate::privacy::kind_for(label)));
    crate::privacy::window(app, builder, label, crate::privacy::kind_for(label), |b| b)
}

/// How long a floating window waits for its page to say it drew before it shows anyway (a Mac: see-through until then,
/// `macos::unseen_until_drawn`). A page that never says so fails the smoke test; its window still comes on here.
pub const SHOW_FALLBACK: Duration = Duration::from_secs(10);

/// How long the floating windows of a smoke test on an Intel Mac wait for their page. A first WebKit start on an Intel
/// runner is slow: its pages, the main window's included (which waits for no fallback), drew 4 to 9 s after they were
/// asked for, and once all of them 17 s after (run 50910334407), past [`SHOW_FALLBACK`] with nothing else wrong. A page
/// that draws later than this still fails the test (`smoke::mac_app_problem`); a person's Mac keeps [`SHOW_FALLBACK`].
pub const SMOKE_INTEL_SHOW_FALLBACK: Duration = Duration::from_secs(40);

/// How long a floating window waits for its page before it shows anyway (pure): [`SHOW_FALLBACK`], or
/// [`SMOKE_INTEL_SHOW_FALLBACK`] in a smoke test on an Intel Mac.
pub fn show_fallback(smoke: bool, intel: bool) -> Duration {
    if smoke && intel { SMOKE_INTEL_SHOW_FALLBACK } else { SHOW_FALLBACK }
}

/// The page of the floating window `label` has drawn (`lifecycle::ready`): it shows (a Mac; [`create_overlay`] shows it
/// after [`SHOW_FALLBACK`] at the latest).
pub fn drawn<R: Runtime>(app: &AppHandle<R>, label: &str) {
    if !seen_now(label, lifecycle::on_screen(app, label)) {
        return;
    }
    #[cfg(target_os = "macos")]
    if let Some(window) = app.get_webview_window(label) {
        macos::show_drawn(&window, false);
    }
    #[cfg(not(target_os = "macos"))]
    let _ = (app, label);
}

/// Whether the floating window `label` comes on once its page has drawn ([`drawn`], its page listening) or after
/// [`SHOW_FALLBACK`] (pure). The after-call window does not: it comes on only with a card drawn in it
/// ([`regions_drawn`]), so a frame with nothing in it is never on the screen (after Stop and delete one stood there for
/// about 4 s, at its old size in the middle of the screen, before its card was placed or drawn).
pub fn comes_on_when_ready(label: &str) -> bool {
    label != REVIEW && label != MIC_PROMPT
}

/// Whether the floating window `label`, its page drawn, is seen now (pure). `asked` is whether something asks for it on
/// the screen ([`lifecycle::on_screen`]). The dictation capsule is kept built while a dictation shortcut is bound
/// (`lifecycle::WARM`) but seen only while a dictation asks for it: never at launch, never once it ended.
pub fn seen_now(label: &str, asked: bool) -> bool {
    // The Live Assist card is kept built for its whole session too (V23-25, `lifecycle::keep_card_warm`): seen only
    // while something asks for it, never because its hidden page drew.
    comes_on_when_ready(label) && ((label != DICTATION && label != ASSIST) || asked)
}

/// What the after-call window and the Record? prompt's do with what their page draws now (pure): on the screen with a
/// card or a prompt (a hit region), off it with nothing (a Mac: `macos::see_through`; elsewhere clear, its clicks going
/// through: no region for the click-through poll, until it is closed: `lifecycle::grace`). None for the other windows,
/// which keep their own way.
pub fn shown_for_regions(label: &str, regions: &[RectPx]) -> Option<bool> {
    (label == REVIEW || label == MIC_PROMPT).then_some(!regions.is_empty())
}

/// The page of `window` said what it draws (`overlay_set_hit_regions`): the after-call window comes on with a card in
/// it, the prompt's with a prompt, and each leaves the screen as soon as it has none (a Mac: see-through at once, then
/// ordered out, so it never takes a click meant for a window under it; elsewhere it is clear and lets clicks through).
pub fn regions_drawn<R: Runtime>(window: &WebviewWindow<R>, regions: &[RectPx]) {
    let Some(shown) = shown_for_regions(window.label(), regions) else { return };
    #[cfg(target_os = "macos")]
    if shown { macos::show_drawn(window, false) } else { macos::see_through(window) }
    #[cfg(not(target_os = "macos"))]
    let _ = shown;
}

/// Builds one overlay-type window when it does not exist yet, click-through and docked or placed from the settings
/// (call from an async task — never from a sync command or an event handler).
pub fn create_overlay<R: Runtime>(app: &AppHandle<R>, label: &str, setup: OverlaySetup) -> tauri::Result<()> {
    if app.get_webview_window(label).is_some() {
        return Ok(());
    }
    if label == PILL {
        // Built where the system puts a new window, until `place_pill` below puts it at its place.
        PILL_PLACED.store(false, std::sync::atomic::Ordering::SeqCst);
        *PILL_BUILT.lock().unwrap_or_else(|p| p.into_inner()) = None;
    }
    // RD-1: the captions and the card small by default while the flag is on as they are built (`floating`).
    let compact = floating::latch(app, label);
    // RD-1: the pill's window as wide as the open pill while the flag is on as it is built ([`floating::pill_frame`]).
    if label == PILL {
        floating::latch_pill(app);
    }
    // Where the person left the captions or the card, at the size they gave it (`place`); small by default, where they
    // were left on the display instead ([`floating::open`]).
    let kept = match label {
        OVERLAY if !compact => setup.caption_place,
        ASSIST if !compact => setup.assist_card_place,
        _ => None,
    };
    let size = match (label, kept) {
        (OVERLAY | ASSIST, _) if compact => floating::build_size(label).unwrap_or(ASSIST_SIZE),
        (_, Some(kept)) => (kept.w.max(place::min_size(label).0), kept.h.max(place::min_size(label).1)),
        (OVERLAY, _) => {
            let (w, h) = caption_overlay_size_for(setup.caption_lines, setup.caption_size, setup.caption_width);
            (w, h + crate::privacy::caption_line_px(app))
        }
        (DICTATION, _) => scaled_size(DICTATION_SIZE, text_scale()),
        (PILL, _) => scaled_size(base_now(PILL).unwrap_or(PILL_SIZE), text_scale()),
        (ASSIST, _) => ASSIST_SIZE,
        (MIC_PROMPT, _) => scaled_size(MIC_PROMPT_SIZE, text_scale()),
        _ => scaled_size(base_now(REVIEW).unwrap_or(REVIEW_SIZE), text_scale()),
    };
    let window = build(app, label, size)?;
    if label == PILL {
        *PILL_BUILT.lock().unwrap_or_else(|p| p.into_inner()) = Some(std::time::Instant::now());
    }
    #[cfg(target_os = "macos")]
    {
        macos::keep_above_everything(&window);
        // This window, not one built again under its label meanwhile (that one waits for its own page). Never the
        // after-call window: with no card drawn in it, it stays see-through (`regions_drawn`).
        if comes_on_when_ready(label) {
            let built = window.clone();
            let wait = show_fallback(crate::smoke::active(), cfg!(target_arch = "x86_64"));
            tauri::async_runtime::spawn(async move {
                tokio::time::sleep(wait).await;
                if seen_now(built.label(), lifecycle::on_screen(built.app_handle(), built.label())) {
                    macos::show_drawn(&built, true);
                }
            });
        }
    }
    let _ = styles::click_through(&window, true);
    match label {
        // Small by default: where it was left on this display, else its default place.
        OVERLAY | ASSIST if floating::open(&window) => {}
        // Back where the person left it while that display is connected; else by its own rule.
        OVERLAY | ASSIST if place::restore(&window, kept) => {}
        OVERLAY => redock(&window, setup.corner),
        DICTATION => place_dictation_at(&window, setup.dictation_place, setup.corner),
        PILL => place_pill(&window, setup.pill_position),
        // Top-centre, under the webcam, until the person drags it elsewhere (L4).
        ASSIST => place_pill(&window, setup.assist_card_position),
        MIC_PROMPT => place_prompt(&window),
        _ => place_beside_pill(app, &window),
    }
    // In order around the pill (PILL-06): the window just built, and the rest around it.
    restack_later(app);
    // RD-1: the window sizes' keys while the captions or the card small by default show.
    floating::follow_keys(app, label);
    Ok(())
}

/// The dictation capsule where the person dropped it, at its own size and kept on a connected display ([`place_pill`]
/// clamps it), else top-centre on the captions corner's side (the pill's stack takes it while the pill is on the screen).
pub(super) fn place_dictation_at<R: Runtime>(window: &WebviewWindow<R>, kept: Option<place::WindowPlace>, corner: Corner) {
    match kept {
        Some(kept) => place_pill(window, Some(PillPosition { x: kept.x, y: kept.y })),
        None => redock(window, top_center_corner(corner)),
    }
}

/// [`place_dictation_at`] from the settings now; one never dropped is left to the pill's stack while the pill shows.
fn place_dictation<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>) {
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    let settings = state.settings();
    if settings.dictation_place.is_none() && lifecycle::on_screen(app, PILL) {
        return;
    }
    place_dictation_at(window, settings.dictation_place, settings.overlay_corner);
}

/// Puts the after-call window next to the recording pill (the call choice): under the pill where it is now, else
/// where it would open (its saved position or top-centre), above it when there is no room below. Once the person dragged
/// it somewhere it goes there instead, while that display is connected ([`place::card_spot`]); never while it is dragged.
pub fn place_beside_pill<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>) {
    if window.label() == REVIEW && drag::holds(REVIEW) {
        return;
    }
    let (Some(desk), Some((_, size))) = (Desk::read(window), frame_of(window)) else { return };
    let left = app.try_state::<crate::AppState>().and_then(|s| place::saved(&s.settings(), window.label()));
    if let Some(at) = place::card_spot(left, &desk.areas, size, frame_scale(window)) {
        put(window, at);
        return;
    }
    let logical = scaled_size(floating::pill_frame(PILL_SIZE), text_scale());
    let logical = (logical.0 as u32, logical.1 as u32);
    // A pill window built but not placed yet (the windows are built at once on threads of their own, as at a start)
    // stands where the system built it: the card goes beside where it will open ([`pill_beside`]). Whether it was placed
    // is read before its frame: placed, its move was asked for before, and the frame read after it sees it.
    let (placed, standing) = (PILL_PLACED.load(std::sync::atomic::Ordering::SeqCst), pill_standing());
    let real = app.get_webview_window(PILL).and_then(|p| frame_of(&p));
    let saved = app.try_state::<crate::AppState>().and_then(|s| s.settings().pill_position);
    let computed = pill_origin_scaled(saved, &desk.areas, desk.primary, logical, 1.0, PILL_MARGIN_LOGICAL).map(|at| (at, size_at(logical, 1.0, desk.holding(at).1)));
    let Some((pill, built)) = pill_beside(real, placed, standing, computed) else { return };
    let (area, scale) = desk.holding(centre(pill.0, pill.1));
    let visible = (PILL_VISIBLE_LOGICAL * text_scale().clamp(1.0, TEXT_SCALE_MAX) * scale).round() as u32;
    let size = size_at(size, frame_scale(window), scale);
    let gap = margin_units(scale, 4.0);
    // The small card: next to the pill as it was last drawn in its window (its own shape, not its wider window, kept by
    // the click-through poll: by now the pill has usually closed with its recording), on the side of the middle of the
    // screen.
    let small = review_floor() != REVIEW_SIZE;
    let spot = if small {
        let shape = if built { crate::after_call_card::last_pill() } else { None };
        // The shape is CSS px: points on a Mac, physical pixels once scaled on Windows (as the click-through poll reads them).
        let unit = if cfg!(target_os = "macos") { 1.0 } else { scale };
        let drawn = crate::after_call_card::drawn_pill(pill.0, pill.1, shape, unit, visible);
        crate::after_call_card::card_spot(area, drawn, size, gap, margin_units(scale, crate::after_call_card::SHADOW_ROOM))
    } else {
        geometry::beside_pill(area, pill.0, pill.1, visible, size, gap)
    };
    put(window, spot);
}

/// [`fit_to_text_size`] and [`place_beside_pill`] for the after-call window, on a task of its own (they wait for the
/// main thread): each time it shows something, so it follows the pill wherever it was dragged, or stays where the
/// person put it.
fn place_review_later<R: Runtime>(app: &AppHandle<R>) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        fit_to_text_size(&app, REVIEW);
        if let Some(window) = app.get_webview_window(REVIEW) {
            place_beside_pill(&app, &window);
        }
        // The windows attached to the pill keep clear of the card (PILL-06).
        restack_later(&app);
    });
}

fn top_center_corner(corner: Corner) -> Corner {
    match corner {
        Corner::BottomRight | Corner::TopRight => Corner::TopRight,
        Corner::BottomLeft | Corner::TopLeft => Corner::TopLeft,
    }
}

/// The displays' usable areas, in the units windows are placed in: physical pixels on Windows, points on a Mac (see
/// `geometry`). Each with its scale, for the margins.
struct Desk {
    areas: Vec<(WorkArea, f64)>,
    primary: usize,
}

impl Desk {
    #[cfg(target_os = "macos")]
    fn read<R: Runtime>(window: &WebviewWindow<R>) -> Option<Self> {
        let screens = macos::screens(window.app_handle());
        let primary_height = screens.first()?.frame.h;
        Some(Self { areas: screens.iter().map(|s| (geometry::mac_area(s, primary_height), 1.0)).collect(), primary: 0 })
    }

    #[cfg(not(target_os = "macos"))]
    fn read<R: Runtime>(window: &WebviewWindow<R>) -> Option<Self> {
        let area = |monitor: &tauri::Monitor| {
            let wa = monitor.work_area();
            (WorkArea { x: wa.position.x, y: wa.position.y, w: wa.size.width, h: wa.size.height }, monitor.scale_factor())
        };
        let primary = window.primary_monitor().ok().flatten();
        let mut areas: Vec<(WorkArea, f64)> = window.available_monitors().unwrap_or_default().iter().map(area).collect();
        if areas.is_empty() {
            areas.push(area(primary.as_ref()?));
        }
        let at = primary.as_ref().and_then(|m| {
            let wanted = area(m).0;
            areas.iter().position(|(a, _)| *a == wanted)
        });
        Some(Self { areas, primary: at.unwrap_or(0) })
    }

    fn rects(&self) -> Vec<WorkArea> {
        self.areas.iter().map(|(a, _)| *a).collect()
    }

    fn primary(&self) -> (WorkArea, f64) {
        self.areas[self.primary]
    }

    /// The display a window at this position is on.
    fn holding(&self, point: (i32, i32)) -> (WorkArea, f64) {
        area_for(&self.rects(), point).map_or_else(|| self.primary(), |at| self.areas[at])
    }
}

/// The scale of a window's frame in [`Desk`]'s units: the scale of the monitor it is on (Windows, per-monitor DPI v2:
/// physical px), 1 on a Mac (points everywhere).
fn frame_scale<R: Runtime>(window: &WebviewWindow<R>) -> f64 {
    if cfg!(target_os = "macos") { 1.0 } else { scale_of(window) }
}

/// Where each window was at the last screen check: one that moved since is not rescued that round (`settled`).
static LAST_FRAME: Mutex<Option<HashMap<String, (i32, i32)>>> = Mutex::new(None);

/// The last scale read for each window, for when a read fails (the window is being moved or rebuilt).
static LAST_SCALE: Mutex<Option<HashMap<String, f64>>> = Mutex::new(None);

/// A window's scale now (its monitor's), else the last one read for it, else 1.
fn scale_of<R: Runtime>(window: &WebviewWindow<R>) -> f64 {
    let read = window.scale_factor().ok();
    let mut last = LAST_SCALE.lock().unwrap_or_else(|p| p.into_inner());
    let map = last.get_or_insert_with(HashMap::new);
    let scale = scale_or_last(read, map.get(window.label()).copied());
    map.insert(window.label().to_string(), scale);
    scale
}

fn margin_units(scale: f64, logical: f64) -> i32 {
    (logical * scale).round() as i32
}

/// A window's outer position and size in the units of [`Desk`].
#[cfg(target_os = "macos")]
fn frame_of<R: Runtime>(window: &WebviewWindow<R>) -> Option<((i32, i32), (u32, u32))> {
    let scale = window.scale_factor().ok()?;
    let (position, size) = (window.outer_position().ok()?, window.outer_size().ok()?);
    let at = points_of((position.x, position.y), scale);
    let (w, h) = points_of((size.width as i32, size.height as i32), scale);
    Some((at, (w as u32, h as u32)))
}

/// A Mac window's position or size as tao gives it (its points times the window's own scale) back in points (pure): the
/// units the pointer (`pointer::location`) and the displays are in, on every display whatever its scale.
#[cfg_attr(not(target_os = "macos"), allow(dead_code))]
pub(crate) fn points_of(physical: (i32, i32), scale: f64) -> (i32, i32) {
    let scale = if scale.is_finite() && scale > 0.0 { scale } else { 1.0 };
    ((f64::from(physical.0) / scale).round() as i32, (f64::from(physical.1) / scale).round() as i32)
}

#[cfg(not(target_os = "macos"))]
fn frame_of<R: Runtime>(window: &WebviewWindow<R>) -> Option<((i32, i32), (u32, u32))> {
    let (position, size) = (window.outer_position().ok()?, window.outer_size().ok()?);
    Some(((position.x, position.y), (size.width, size.height)))
}

/// Moves a window to `at` (in [`Desk`]'s units). A frame read asked for after it reads where it went, as every place
/// worked out after it reads the frames (a Mac: [`macos::set_top_left`], never tao's move, which lands later).
fn put<R: Runtime>(window: &WebviewWindow<R>, at: (i32, i32)) {
    #[cfg(target_os = "macos")]
    macos::set_top_left(window, at);
    #[cfg(not(target_os = "macos"))]
    let _ = window.set_position(tauri::PhysicalPosition::new(at.0, at.1));
}

/// Gives a floating window the inner `size` (logical px), its top-left staying where it is; false when the system said
/// no. A frame read asked for after it reads the new size, as [`put`] (a Mac: [`macos::set_inner_size`], never tao's
/// resize, which lands later and keeps the bottom-left).
pub(crate) fn resize<R: Runtime>(window: &WebviewWindow<R>, size: (f64, f64)) -> bool {
    #[cfg(target_os = "macos")]
    {
        macos::set_inner_size(window, size);
        true
    }
    #[cfg(not(target_os = "macos"))]
    window.set_size(tauri::LogicalSize::new(size.0, size.1)).is_ok()
}

fn centre(position: (i32, i32), size: (u32, u32)) -> (i32, i32) {
    (position.0 + size.0 as i32 / 2, position.1 + size.1 as i32 / 2)
}

/// Docks a window into `corner` of its current monitor's work area (not the full monitor: taskbar-safe; on a Mac clear of
/// the menu bar, the notch and the Dock).
pub fn redock<R: Runtime>(window: &WebviewWindow<R>, corner: Corner) {
    let (Some(desk), Some((position, size))) = (Desk::read(window), frame_of(window)) else { return };
    let (area, scale) = desk.holding(centre(position, size));
    put(window, dock(area, size, corner, margin_units(scale, MARGIN_LOGICAL)));
}

/// The Live Translate window (v1.3; hidden from screen sharing like the other floating windows since v1.8.1): top-centre for a game's voice chat, bottom-centre for a video's subtitles, on
/// the primary monitor's work area; click-through until the person unlocks it (Ctrl+Shift+T). Never focused.
pub fn create_translate_window<R: Runtime>(app: &AppHandle<R>, subtitles: bool) -> tauri::Result<()> {
    if app.get_webview_window(crate::translate::WINDOW).is_some() {
        return Ok(());
    }
    let size = if subtitles { (900.0, 140.0) } else { (560.0, 132.0) };
    let window = build(app, crate::translate::WINDOW, size)?;
    // A new window, a new number: the session started now belongs to it.
    crate::translate::window_built();
    #[cfg(target_os = "macos")]
    macos::keep_above_everything(&window);
    let _ = styles::click_through(&window, true);
    if let (Some(desk), Some((_, outer))) = (Desk::read(&window), frame_of(&window)) {
        let (area, scale) = desk.primary();
        // At its size on the primary display, which may have another scale than the one it was built on.
        let (spot, margin) = if subtitles { (Spot::BottomCentre, 96.0) } else { (Spot::TopCentre, 16.0) };
        put(&window, spot_on(area, scale, outer, frame_scale(&window), spot, margin));
    }
    Ok(())
}

/// The floating windows "Move to the other display" moves (the dictation box, kept built while idle, goes along when the
/// others do, but alone it is nothing to move).
const MOVABLE: [&str; 4] = [OVERLAY, PILL, REVIEW, crate::translate::WINDOW];

/// Whether one of the floating windows is open (Settings offers the move only then).
pub fn floating_open<R: Runtime>(app: &AppHandle<R>) -> bool {
    MOVABLE.iter().any(|l| app.get_webview_window(l).is_some())
}

/// The display to move to (pure): the first that is not the main one, whatever order the system lists them in.
pub fn other_display(displays: usize, primary: usize) -> Option<usize> {
    (0..displays).find(|i| *i != primary)
}

/// Moves every floating window to the first display that is not the main one (Screen-share privacy: share the main
/// display, keep EchoLedger on the other): the captions to their corner, the recording controls to the top centre, the
/// others to the bottom right. The error says why nothing moved.
pub fn move_to_other_display<R: Runtime>(app: &AppHandle<R>) -> Result<(), String> {
    let labels = [OVERLAY, DICTATION, PILL, REVIEW, crate::translate::WINDOW];
    if !floating_open(app) {
        return Err("Nothing to move yet: the recording controls, captions and Live Translate move once they are open.".into());
    }
    let Some(first) = labels.iter().find_map(|l| app.get_webview_window(l)) else { return Err("Nothing to move yet.".into()) };
    let desk = Desk::read(&first).ok_or("The displays could not be read.")?;
    let index = other_display(desk.areas.len(), desk.primary).ok_or("Only one display is connected now.")?;
    let (area, scale) = desk.areas[index];
    let corner = app.try_state::<crate::AppState>().map_or(Corner::BottomRight, |s| s.settings().overlay_corner);
    let remembered = app.try_state::<crate::AppState>().and_then(|s| geometry::spot_on_display(&s.settings().pill_displays, area));
    for label in labels {
        let Some(window) = app.get_webview_window(label) else { continue };
        let Some((_, size)) = frame_of(&window) else { continue };
        // Small by default, the captions go where they were left on that display, else to their default place there.
        if floating::open_on_display(&window, area, scale) {
            continue;
        }
        // The pill goes back where it was last left on that display.
        if label == PILL
            && let Some(at) = remembered
        {
            put(&window, clamp_into(area, (at.x, at.y), geometry::size_at(size, frame_scale(&window), scale)));
            placed_pill(&window);
            continue;
        }
        let (spot, margin) = match label {
            PILL => (Spot::TopCentre, PILL_MARGIN_LOGICAL),
            OVERLAY => (Spot::Corner(corner), MARGIN_LOGICAL),
            DICTATION => (Spot::Corner(top_center_corner(corner)), MARGIN_LOGICAL),
            _ => (Spot::Corner(Corner::BottomRight), MARGIN_LOGICAL),
        };
        // At the size it will have on that display, which may have another scale than the one it leaves.
        put(&window, spot_on(area, scale, size, frame_scale(&window), spot, margin));
        if label == PILL {
            placed_pill(&window);
        }
        // Captions the person placed keep their new place there (with their size), not the one on the display they left.
        // So does the card after a call.
        if [OVERLAY, REVIEW].contains(&label) && app.try_state::<crate::AppState>().is_some_and(|s| place::saved(&s.settings(), label).is_some()) {
            place::keep(app, label, None);
        }
    }
    Ok(())
}

/// Puts the pill at its saved position when that is on a connected monitor, else top-centre of the primary work
/// area with a 12 px margin (the Live Assist card and a dropped dictation capsule go by the same rule).
///
/// The pill's place not worked out (the displays not read within their 2 s on a busy main thread at a start, or its
/// frame not read): asked for once more [`PLACE_AGAIN_AFTER`] later; past [`PILL_PLACE_WAIT`], where it stands counts as
/// its place. Each time, a pill placed meanwhile or taken by the person is left where it is ([`placing`]); once it is
/// put, what follows it does ([`follow_pill`]).
pub fn place_pill<R: Runtime>(window: &WebviewWindow<R>, saved: Option<PillPosition>) {
    let placed = place_pill_now(window, saved);
    if !anchors_pill(window.label()) {
        return;
    }
    if placed != Placing::Failed {
        follow_pill(window.app_handle(), placed);
        return;
    }
    eprintln!("[echoledger] the pill could not be placed yet: trying again");
    let window = window.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(PLACE_AGAIN_AFTER).await;
        // On a blocking thread, as it waits for the main thread.
        tauri::async_runtime::spawn_blocking(move || {
            let placed = place_pill_now(&window, saved);
            if placed == Placing::Failed {
                eprintln!("[echoledger] the pill could not be placed: it stays where it was built");
            }
            follow_pill(window.app_handle(), placed);
        });
    });
}

/// [`place_pill`] once: the window put at its place unless [`placing`] says otherwise.
fn place_pill_now<R: Runtime>(window: &WebviewWindow<R>, saved: Option<PillPosition>) -> Placing {
    let window_scale = frame_scale(window);
    let spot = match (Desk::read(window), frame_of(window)) {
        (Some(desk), Some((_, size))) => pill_origin_scaled(saved, &desk.areas, desk.primary, size, window_scale, PILL_MARGIN_LOGICAL).map(|at| (at, desk.areas.len())),
        _ => None,
    };
    // Read last, right before the move (working the place out can take seconds): a pill the person took meanwhile stays
    // under the pointer, at the first place asked for as at the next.
    let placed = placing(spot.is_some(), anchors_pill(window.label()), PILL_PLACED.load(std::sync::atomic::Ordering::SeqCst), drag::holds(PILL));
    if let (Placing::Put, Some((at, displays))) = (placed, spot) {
        eprintln!("[echoledger] placing {} at {at:?} ({displays} display(s); built at scale {window_scale})", window.label());
        put(window, at);
        placed_pill(window);
    }
    placed
}

/// What follows the pill to where [`place_pill`] put it ([`after_pill_placed`]): the windows attached to it, and the
/// after-call window while it shows.
fn follow_pill<R: Runtime>(app: &AppHandle<R>, placed: Placing) {
    let follow = after_pill_placed(placed, lifecycle::on_screen(app, REVIEW));
    if follow.stack {
        restack_later(app);
    }
    if follow.card {
        place_review_later(app);
    }
}

/// The pill's current top-left corner, for saving after the user dragged it.
pub fn pill_position<R: Runtime>(window: &WebviewWindow<R>) -> Option<PillPosition> {
    frame_of(window).map(|((x, y), _)| PillPosition { x, y })
}

/// The windows that attach to the pill while it is on the screen, nearest it first (PILL-06, [`stack`]). The after-call
/// card goes beside the pill by its own rule (`after_call_card::card_spot`), and the captions or the card once the person
/// placed them (`place`); the stack keeps clear of them.
pub const ATTACHED: [&str; 3] = [DICTATION, OVERLAY, ASSIST];

/// The floating windows placed by their own rule, which the stack keeps clear of (PILL-06): the after-call card beside
/// the pill (`after_call_card::card_spot`) and the Record? prompt at the top right of the main display ([`prompt_spot`]).
/// A card that went beside the pill on a display about 1920 wide once opened under the prompt (smoke run 50908488755).
pub const OWN_PLACE: [&str; 2] = [REVIEW, MIC_PROMPT];

/// The room between two windows of the stack (logical px).
const STACK_GAP_LOGICAL: f64 = 8.0;

/// How long the stack waits for a burst of shows, hides and moves to end before it puts the windows in order once.
const RESTACK_AFTER: Duration = Duration::from_millis(80);

/// The asks to put the stack in order: only the last of a burst does it, one at a time ([`stack::Restacks`]).
static RESTACKS: stack::Restacks = stack::Restacks::new();

/// The stack found a free place for every window it last put in order (not on a display too small for them all).
static STACK_FITS: std::sync::atomic::AtomicBool = std::sync::atomic::AtomicBool::new(true);

/// Whether the last stack had room for every window (the smoke test checks the order only then).
pub fn stack_fits() -> bool {
    STACK_FITS.load(std::sync::atomic::Ordering::SeqCst)
}

/// Whether every ask to put the stack in order has been done: the windows stand where the last one put them (the smoke
/// test reads their frames only then).
pub fn stack_settled() -> bool {
    RESTACKS.settled()
}

/// The floating windows on the screen now, with their frames (the smoke test's check that none covers another).
pub fn floating_frames<R: Runtime>(app: &AppHandle<R>) -> Vec<(&'static str, stack::Frame)> {
    WINDOWS
        .iter()
        .filter(|l| lifecycle::on_screen(app, l))
        .filter_map(|l| app.get_webview_window(l).and_then(|w| frame_of(&w)).map(|(at, size)| (*l, stack::Frame::new(at, size))))
        .collect()
}

/// Puts the windows attached to the pill in order, once a burst of shows, hides and moves is over, on a task of its own
/// (it waits for the main thread): a window built, shown or hidden; the pill dropped somewhere, or its start banner shown
/// or gone (never its menu, which opens over the stack); the after-call card placed or grown; the captions resized or
/// given a corner in Settings; a window moved back onto a display; the pill or an attached window given another scale; a
/// window the person dragged beside the pill.
pub fn restack_later<R: Runtime>(app: &AppHandle<R>) {
    let ask = RESTACKS.ask();
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(RESTACK_AFTER).await;
        if RESTACKS.latest(ask) {
            // One runner at a time, no lock held while it waits: a restack still moving windows does this ask after it,
            // reading the frames it left. On a blocking thread, as it waits for the main thread.
            tauri::async_runtime::spawn_blocking(move || RESTACKS.drain(|| restack(&app)));
        }
    });
}

/// The pill as the stack sees it, on its display: none while it is not on the screen.
fn hub_now<R: Runtime>(app: &AppHandle<R>) -> Option<(stack::Hub, WorkArea, f64)> {
    if !lifecycle::on_screen(app, PILL) {
        return None;
    }
    let window = app.get_webview_window(PILL)?;
    let (at, size) = frame_of(&window)?;
    let desk = Desk::read(&window)?;
    let (area, scale) = desk.holding(centre(at, size));
    let anchor = pill_anchor_now(app).unwrap_or(geometry::PillAnchor { up: false, side: geometry::PillSide::Centre });
    // Its window closed (the pill, a row under it, and the start banner while it shows): grown for the menu it is
    // taller, upwards from a pill low on its display (its bottom staying put), and the menu opens over the stack.
    let closed = scaled_size(pill_base(false, PILL_WARNING.load(std::sync::atomic::Ordering::SeqCst)), text_scale());
    let closed = (closed.1 * frame_scale(&window)).round() as u32;
    let pill = stack::closed_pill(stack::Frame::new(at, size), closed, anchor.up);
    Some((stack::Hub { pill, side: anchor.side, up: anchor.up }, area, scale))
}

/// Where the person left `label` relative to the pill (logical px), if they moved it there.
fn offset_setting(settings: &Settings, label: &str) -> Option<PillPosition> {
    match label {
        OVERLAY => settings.caption_offset,
        ASSIST => settings.assist_card_offset,
        _ => None,
    }
}

/// An attached window on the screen: its label, the window, where it is now, and what the stack needs of it.
type Attached<R> = (&'static str, WebviewWindow<R>, (i32, i32), stack::Item);

/// The windows attached to the pill that are on the screen, put in order around it ([`stack::stack`]). With no pill on
/// the screen they stay where their own rule put them (a corner for the captions, top-centre for the card).
fn restack<R: Runtime>(app: &AppHandle<R>) {
    let Some((hub, area, scale)) = hub_now(app) else { return };
    let unit = if cfg!(target_os = "macos") { 1.0 } else { scale };
    let settings = app.try_state::<crate::AppState>().map(|s| s.settings()).unwrap_or_default();
    let placed_by_person = |label: &str| place::saved(&settings, label).is_some();
    // Small by default (RD-1), the captions and the card are placed on their own: never in the stack, always kept clear of.
    let own_place = |label: &str| OWN_PLACE.contains(&label) || floating::on(label);
    // A window being dragged or resized is left alone until it is let go (its drop or resize keeps its place and puts
    // the stack in order then). The windows placed by their own rule ([`OWN_PLACE`]) are kept clear of, and so is one
    // the person placed, as around the after-call card, while its place covers neither the pill nor a window kept
    // before it ([`stack::keeps_place`]); one that would gives way and joins the stack (BA-06), its place still saved.
    let fixed: Vec<(&str, stack::Frame)> = [REVIEW, MIC_PROMPT, OVERLAY, ASSIST, DICTATION]
        .iter()
        .filter(|l| !drag::holds(l))
        .filter(|l| own_place(l) || placed_by_person(l))
        .filter(|l| lifecycle::on_screen(app, l))
        .filter_map(|l| app.get_webview_window(l).and_then(|w| frame_of(&w)).map(|(at, size)| (*l, stack::Frame::new(at, size))))
        .collect();
    let keeps = stack::keeps_place(hub.pill, &fixed.iter().map(|(l, frame)| (own_place(l), *frame)).collect::<Vec<_>>());
    let gives_way: Vec<&str> = fixed.iter().zip(&keeps).filter(|(_, keeps)| !**keeps).map(|((l, _), _)| *l).collect();
    let others: Vec<stack::Frame> = fixed.iter().zip(&keeps).filter(|(_, keeps)| **keeps).map(|((_, frame), _)| *frame).collect();
    let windows: Vec<Attached<R>> = ATTACHED
        .iter()
        .filter(|l| !drag::holds(l))
        .filter(|l| !placed_by_person(l) || gives_way.contains(l))
        .filter(|l| !own_place(l))
        .filter(|l| lifecycle::on_screen(app, l))
        .filter_map(|l| app.get_webview_window(l).map(|w| (*l, w)))
        .filter_map(|(label, window)| {
            let (at, size) = frame_of(&window)?;
            // On a display with another scale than the pill's (Windows), the size it will have once it is there.
            let size = size_at(size, frame_scale(&window), scale);
            // One giving way goes where the stack has room, not back over what it covered.
            let offset = offset_setting(&settings, label)
                .filter(|_| !gives_way.contains(&label))
                .map(|o| ((f64::from(o.x) * unit).round() as i32, (f64::from(o.y) * unit).round() as i32));
            Some((label, window, at, stack::Item { size, offset }))
        })
        .collect();
    if windows.is_empty() {
        return;
    }
    let items: Vec<stack::Item> = windows.iter().map(|(_, _, _, item)| *item).collect();
    let placed = stack::stack(area, hub, &others, &items, margin_units(scale, STACK_GAP_LOGICAL), crate::words::reads_right_to_left());
    STACK_FITS.store(placed.iter().all(|p| p.free), std::sync::atomic::Ordering::SeqCst);
    for ((label, window, at, _), spot) in windows.iter().zip(&placed) {
        if !spot.free {
            eprintln!("[echoledger] no free place for the {label} window beside the pill on this display");
        }
        if *at != spot.at {
            put(window, spot.at);
        }
    }
}

/// Moves `label` onto a connected display now if less than half of it shows on any (the screen check does it only every
/// few seconds, and only while something of ours takes the pointer): a window the person asked for (the Live Assist card
/// from the pill) never comes back where no display is. One being dragged is left to the person. On a blocking thread,
/// as it waits for the main thread.
pub fn bring_on_screen_later<R: Runtime>(app: &AppHandle<R>, label: &'static str) {
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(RESTACK_AFTER).await;
        tauri::async_runtime::spawn_blocking(move || {
            if drag::holds(label) {
                return;
            }
            let Some(window) = app.get_webview_window(label) else { return };
            let (Some(desk), Some((position, size))) = (Desk::read(&window), frame_of(&window)) else { return };
            if let Some(at) = rescue_scaled(&desk.areas, position, size, frame_scale(&window)) {
                eprintln!("[echoledger] the {label} window was asked for off screen at {position:?}: moved back to {at:?}");
                put(&window, at);
                restack_later(&app);
            }
        });
    });
}

/// Moves overlays back on screen after a display went away or moved. Asked about every few seconds while one is built.
fn keep_on_screen<R: Runtime>(app: &AppHandle<R>) {
    let Some(first) = RESCUED.iter().find_map(|label| app.get_webview_window(label)) else { return };
    let Some(desk) = Desk::read(&first) else { return };
    for label in RESCUED {
        // One being dragged is the person's: neither resized nor moved until it is let go.
        if drag::holds(label) {
            continue;
        }
        fit_to_text_size(app, label);
        let Some(window) = app.get_webview_window(label) else { continue };
        let Some((position, size)) = frame_of(&window) else { continue };
        // Read before the lock is taken: nothing waits for the main thread while it is held.
        let still = {
            let mut seen = LAST_FRAME.lock().unwrap_or_else(|p| p.into_inner());
            settled(seen.get_or_insert_with(HashMap::new).insert(label.to_string(), position), position)
        };
        if still
            && !drag::holds(label)
            && let Some(at) = rescue_scaled(&desk.areas, position, size, frame_scale(&window))
        {
            eprintln!("[echoledger] the {label} window was off screen at {position:?}: moved back to {at:?}");
            put(&window, at);
            if label == PILL {
                placed_pill(&window);
            }
            // Back on a display: the windows attached to the pill are put in order there (PILL-06).
            restack_later(app);
        }
    }
}

/// Resizes the caption overlay for the line count, text size and width settings and re-docks it (never `show()`).
/// Captions the person placed stay where they are: only a change of their lines, text size or width (`shape_changed`)
/// sizes them again, from where they are, and that size is kept (`place`); their opacity or colours move nothing.
pub fn resize_captions<R: Runtime>(app: &AppHandle<R>, caption_lines: u8, style: &CaptionStyle, corner: Corner, shape_changed: bool) {
    // Small by default (RD-1), the captions have S, M and L instead.
    if floating::on(OVERLAY) {
        return;
    }
    let Some(window) = app.get_webview_window(OVERLAY) else { return };
    let (w, h) = caption_overlay_size_for(caption_lines, style.size, style.width);
    let h = h + crate::privacy::caption_line_px(app);
    let placed = app.try_state::<crate::AppState>().is_some_and(|s| place::saved(&s.settings(), OVERLAY).is_some());
    if placed {
        if shape_changed && let Some((at, _)) = frame_of(&window) {
            set_frame(&window, at, (w, h), None);
            place::keep(app, OVERLAY, None);
        }
        return;
    }
    // The size, then the size read back by `redock`: in order ([`resize`]).
    if resize(&window, (w, h)) {
        // With the pill on the screen the captions are in its stack (PILL-06), else in their corner.
        if lifecycle::on_screen(app, PILL) {
            restack_later(app);
        } else {
            redock(&window, corner);
        }
    }
}

/// ~30 Hz cursor poll: a window is clickable only while the cursor is over one of its interactive regions; the
/// OS flag is changed on transitions only, plus a resync about once a second.
pub fn spawn_clickthrough_poll<R: Runtime>(app: AppHandle<R>) {
    tauri::async_runtime::spawn(async move {
        let mut ignoring: HashMap<&'static str, bool> = HashMap::new();
        let mut period = ACTIVE_POLL;
        let mut last_resync = std::time::Instant::now();
        let mut last_screen_check = std::time::Instant::now();
        // On a Mac the cursor comes scaled by the primary display, a window by its own (`cursor_in_regions_scaled`).
        let mut cursor_scale = 1.0;
        // Whether the pointer was over the pill, the button held and Esc held, at the last round.
        let (mut pill_inside, mut pill_held, mut pill_escape) = (false, false, false);
        let mut dictation_inside = false;
        // The resize arrows the poll last set over an edge of the captions or the card (a Mac).
        let mut cursor_shown: Option<place::Edge> = None;
        // For a corner on a Mac before macOS 15: its nearer side's arrows (kept while it is pulled).
        let mut rows = false;
        // Whether the button was held at the last round (a Mac): a press that begins over an edge resizes from there.
        // What the poll saw at the round before (a Mac); none when that round was not looked at.
        let mut look_before: Option<place::Look> = None;
        // The pill's regions when its drawn shape was last kept for the small card (after_call_card::pill_drawn).
        let mut pill_kept: Option<Vec<RectPx>> = None;
        // Whether Esc was held over each of the other floating windows at the last round.
        let mut escape_over: HashMap<&'static str, bool> = HashMap::new();
        // The "Record?" prompt's keys and the pointer over it (CA-A6).
        let mut prompt_keys = PromptKeys::default();
        let mut prompt_over = false;
        let mut prompt_turn = 0;
        loop {
            let regions_changed = app.state::<HitRegions>();
            tokio::select! {
                _ = tokio::time::sleep(period) => {}
                _ = regions_changed.1.notified() => {}
            }
            // Re-apply the desired state about once a second even when unchanged: the window can be put back to
            // click-through elsewhere (e.g. when hiding), and a stale cache would otherwise leave it stuck.
            let resync = last_resync.elapsed() >= Duration::from_secs(1);
            if resync {
                last_resync = std::time::Instant::now();
            }
            let regions: HashMap<&'static str, Vec<RectPx>> = match app.state::<HitRegions>().0.lock() {
                Ok(map) => WINDOWS.iter().filter_map(|l| map.get(*l).filter(|r| !r.is_empty()).map(|r| (*l, r.clone()))).collect(),
                Err(_) => HashMap::new(),
            };
            let all_ignoring = WINDOWS.iter().all(|l| ignoring.get(l) == Some(&true));
            period = poll_period(!regions.is_empty(), all_ignoring);
            // Nothing interactive and every window already click-through (or no overlay built): no cursor query, no
            // window calls.
            // Live Translate open alone still needs the screen check, so it counts here (never in the click-through below).
            if (!resync && regions.is_empty() && all_ignoring) || RESCUED.iter().all(|l| app.get_webview_window(l).is_none()) {
                look_before = None;
                continue;
            }
            if resync && cfg!(target_os = "macos") {
                cursor_scale = app.primary_monitor().ok().flatten().map_or(cursor_scale, |m| m.scale_factor());
            }
            if last_screen_check.elapsed() >= SCREEN_CHECK {
                last_screen_check = std::time::Instant::now();
                keep_on_screen(&app);
            }
            let Ok(cursor) = app.cursor_position() else {
                look_before = None;
                continue;
            };
            let mut edge_now = None;
            let mut edge_of: Option<&'static str> = None;
            for label in WINDOWS {
                let Some(window) = app.get_webview_window(label) else {
                    ignoring.insert(label, true); // a rebuilt window starts click-through
                    continue;
                };
                // A pill being dragged stays clickable until it is dropped: a flip mid-drag ends or sticks the drag.
                let want_ignore = if drag::holds(label) { false } else { match regions.get(label) {
                    None => true,
                    Some(rects) => match window.inner_position() {
                        Ok(origin) => {
                            // The window's scale now: dragged onto a monitor with another one (per-monitor DPI on
                            // Windows), its regions follow at once, before the page measures them again.
                            let scale = scale_of(&window);
                            let physical = geometry::scale_regions(rects, scale);
                            // A Mac's cursor and window are brought back to points; Windows' are physical already.
                            let window_scale = if cfg!(target_os = "macos") { scale } else { 1.0 };
                            !cursor_in_regions_scaled((cursor.x, cursor.y), cursor_scale, (origin.x, origin.y), window_scale, &physical)
                        }
                        Err(_) => true,
                    },
                } };
                if (resync || ignoring.get(label) != Some(&want_ignore)) && styles::click_through(&window, want_ignore).is_ok() {
                    ignoring.insert(label, want_ignore);
                }
                // Small by default (RD-1), the captions and the card show their tab while the pointer is over the body or
                // the tab, which shows only then: the tab's place counts too, sent by the page ([`floating::tab_region`]).
                if floating::on(label) {
                    let over_tab = floating::tab_region(label).is_some_and(|band| {
                        window.inner_position().is_ok_and(|origin| {
                            let scale = scale_of(&window);
                            let window_scale = if cfg!(target_os = "macos") { scale } else { 1.0 };
                            cursor_in_regions_scaled((cursor.x, cursor.y), cursor_scale, (origin.x, origin.y), window_scale, &geometry::scale_regions(&[band], scale))
                        })
                    });
                    floating::pointer(&app, label, (regions.contains_key(label) && !want_ignore) || over_tab);
                }
                // A Mac's panel never hears the mouse, so the page's resize cursors never show there: which edge or
                // corner of the captions or the card the pointer is over is read here, from the handles' regions.
                if cfg!(target_os = "macos") && place::is_free(label) && !want_ignore && edge_now.is_none()
                    && let (Some(rects), Ok(origin)) = (regions.get(label), window.inner_position())
                {
                    edge_now = edge_over(label, want_ignore, rects, (cursor.x, cursor.y), cursor_scale, (origin.x, origin.y), scale_of(&window));
                    edge_of = edge_now.map(|_| label);
                }
                // Esc closes the captions, the Live Assist card or the dictation box while the pointer is over it
                // (PILL-06), as its × does: the window never takes the keyboard, so the key is read from the system
                // (it still reaches the app in front), only while the window shows something. Over the captions and
                // the card: over what takes clicks; over a running dictation: anywhere on its box, whose only click is
                // its small ×, its frame asked of the system only while Esc is held.
                // While the card's Ask field has the keyboard, Esc is the field's (it gives the keyboard back): seen,
                // never the card's ×, and still down after that it is no new press, read before or after the field
                // gave the keyboard back ([`keyboard::quiet`]).
                if CLOSE_ON_ESCAPE.contains(&label) {
                    let held = regions.contains_key(label) && pointer::escape_held();
                    let escape = held && (!want_ignore || (label == DICTATION && over_window(&window, (cursor.x, cursor.y), cursor_scale).unwrap_or(false)));
                    if !keyboard::quiet(label, pointer::escape_held()) && escape_news(escape_over.get(label).copied().unwrap_or(false), escape, held) {
                        let _ = app.emit_to(label, "window:escape", ());
                    }
                    escape_over.insert(label, escape);
                }
                // The "Record?" prompt: the pointer over it holds its time (the core's and its page's), and Enter (its main
                // button) and Esc (Not now) are read from the system, never while the pointer was only there as it
                // appeared, nor in its first moment ([`PromptKeys`]); the keys still reach the app in front.
                if label == MIC_PROMPT {
                    // Another prompt in the place of the one that showed appeared now: neither a pointer already there
                    // nor a key meant for the one before answers it.
                    let turn = whose(&PROMPT_OF).turn();
                    if std::mem::replace(&mut prompt_turn, turn) != turn {
                        prompt_keys = PromptKeys::default();
                    }
                    let shown = regions.contains_key(MIC_PROMPT);
                    let over = shown && !want_ignore;
                    let (esc, enter) = if shown { (pointer::escape_held(), pointer::return_held()) } else { (false, false) };
                    let key = prompt_keys.tick(std::time::Instant::now(), shown, over, esc, enter);
                    // Held only once the pointer really came onto it (as its keys): not by one resting where it appeared.
                    let hovering = prompt_keys.arrived();
                    if hovering != prompt_over {
                        prompt_over = hovering;
                        crate::detect::pointer_over_prompt(&app, hovering);
                    }
                    match key {
                        Some(PromptKey::Escape) => {
                            let _ = app.emit_to(MIC_PROMPT, "window:escape", ());
                        }
                        Some(PromptKey::Enter) => {
                            let _ = app.emit_to(MIC_PROMPT, "window:enter", ());
                        }
                        None => {}
                    }
                }
                // The capsule's page hears when the pointer comes onto the capsule and leaves it (its right-click menu
                // waits under the pointer): a Mac's floating window never hears the mouse itself.
                if label == DICTATION {
                    let inside = regions.contains_key(DICTATION) && !want_ignore;
                    if dictation_inside != inside {
                        let _ = app.emit_to(DICTATION, "dictation:pointer", inside);
                    }
                    dictation_inside = inside;
                }
                // The pill's page sees the pointer only while its window takes it: it hears here when the pointer comes
                // onto the pill and leaves it, and when a press begins anywhere else (it never takes focus).
                if label == PILL {
                    let shown = regions.contains_key(PILL);
                    // The small card goes beside the pill as it was last drawn: its shape is kept whenever it changes
                    // (its window's height read then, and which way it opens), and stays once the pill has closed.
                    if let Some(rects) = regions.get(PILL).filter(|r| pill_kept.as_ref() != Some(*r))
                        && let Ok(inner) = window.inner_size()
                    {
                        let height = f64::from(inner.height) / scale_of(&window);
                        crate::after_call_card::pill_drawn(rects, height, latched_anchor().is_some_and(|a| a.up));
                        pill_kept = Some(rects.clone());
                    }
                    let inside = shown && !want_ignore;
                    let held = shown && pointer::button_held();
                    let (moved, outside) = pointer_news(pill_inside, inside, pill_held, held, shown);
                    (pill_inside, pill_held) = (inside, held);
                    if let Some(now) = moved {
                        let _ = app.emit_to(PILL, "pill:pointer", now);
                    }
                    if outside {
                        let _ = app.emit_to(PILL, "pill:outside", ());
                    }
                    // Esc closes an open pill: its window never takes the keyboard, so the key is read from the system
                    // (and still reaches the app in front, as a press outside does), only while its controls or its
                    // menu show.
                    use std::sync::atomic::Ordering::SeqCst;
                    let watching = shown && escape_watched(PILL_OPEN.load(SeqCst), PILL_CONTROLS.load(SeqCst));
                    let escape = watching && pointer::escape_held();
                    if escape_news(pill_escape, escape, watching) {
                        let _ = app.emit_to(PILL, "pill:escape", ());
                    }
                    pill_escape = escape;
                }
            }
            // A Mac's panel that never takes focus may not pass a press on an edge to its page (the card's edges, the
            // captions' bottom ones): the button going down over one starts the resize here, as the page's press would.
            if cfg!(target_os = "macos") {
                let under = edge_of.zip(edge_now.map(|g| g.edge));
                place::set_under(under);
                let held = pointer::button_held();
                if let Some((label, edge)) = place::press_resizes(look_before, held, under)
                    && let Some(window) = app.get_webview_window(label)
                {
                    place::start_resize(&app, &window, edge, "press");
                }
                look_before = Some(place::Look { held, over: under });
            }
            // The system's resize arrows over an edge or a corner, and while one is pulled wherever the pointer goes.
            if cfg!(target_os = "macos") {
                rows = edge_now.map_or(rows, |g: place::Grip| g.rows);
                let wanted = place::resizing().or(edge_now.map(|g| g.edge));
                // Off an edge: still over the captions or the card that show now (never asked otherwise).
                let over_ours = || {
                    place::FREE.iter().any(|l| {
                        regions.contains_key(l) && app.get_webview_window(l).and_then(|w| over_window(&w, (cursor.x, cursor.y), cursor_scale)).unwrap_or(false)
                    })
                };
                if let Some(set) = cursor_news(cursor_shown, wanted, over_ours) {
                    show_resize_cursor(&app, set, rows);
                }
                cursor_shown = wanted;
            }
            // The small card's page sees the pointer only while its window takes it, and a Mac never makes that window
            // key: the card's hold follows the pointer over its hit region from here (the page's own events as well).
            if REVIEW_SMALL.load(std::sync::atomic::Ordering::SeqCst) {
                crate::after_call_card::pointer(regions.contains_key(REVIEW) && ignoring.get(REVIEW) == Some(&false));
            }
        }
    });
}

/// What the poll does with the system's cursor this round (pure): `Some(Some(edge))` shows that edge's resize arrows,
/// `Some(None)` the usual arrow, `None` leaves the cursor alone. Only when the edge changes (no flicker); off an edge only
/// while the pointer is still over the captions or the card (`over_ours`, asked then alone): over the call app its own
/// cursor stays.
pub fn cursor_news(shown: Option<place::Edge>, wanted: Option<place::Edge>, over_ours: impl FnOnce() -> bool) -> Option<Option<place::Edge>> {
    if shown == wanted {
        return None;
    }
    match wanted {
        Some(edge) => Some(Some(edge)),
        None => over_ours().then_some(None),
    }
}

/// The edge or corner of `label` under the pointer (pure): only the captions and the card, only while the window takes
/// the pointer, from the handles' regions (`rects`, CSS px, made physical at the window's `scale`).
pub fn edge_over(label: &str, ignoring: bool, rects: &[RectPx], cursor: (f64, f64), cursor_scale: f64, origin: (i32, i32), scale: f64) -> Option<place::Grip> {
    if !place::is_free(label) || ignoring {
        return None;
    }
    geometry::grip_at(cursor, cursor_scale, origin, scale, &geometry::scale_regions(rects, scale))
}

/// The system's resize arrows for `edge`, or the usual arrow (a Mac; Windows shows the page's own cursors).
fn show_resize_cursor<R: Runtime>(app: &AppHandle<R>, edge: Option<place::Edge>, rows: bool) {
    #[cfg(target_os = "macos")]
    macos::show_resize_cursor(app, edge, rows);
    #[cfg(not(target_os = "macos"))]
    let _ = (app, edge, rows);
}

/// What the pill's page hears of the pointer this round (pure): that it came onto the pill or left it, and that a press
/// began outside the pill while it showed (said once per press).
pub fn pointer_news(was_inside: bool, inside: bool, was_held: bool, held: bool, shown: bool) -> (Option<bool>, bool) {
    ((was_inside != inside).then_some(inside), shown && held && !was_held && !inside)
}

/// The floating windows Esc closes while the pointer is over them (each page does what its × does, `useEscape`). Not
/// the after-call card: the key also reaches the app in front, and an Esc meant for it must not pick for the call.
pub const CLOSE_ON_ESCAPE: [&str; 3] = [OVERLAY, ASSIST, DICTATION];

/// Whether Esc is read for the pill (pure): while its menu (`menu`) or its controls (`controls`, however they opened)
/// show; a closed pill never reads the keyboard.
pub fn escape_watched(menu: bool, controls: bool) -> bool {
    menu || controls
}

/// A key the "Record?" prompt hears from the system.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum PromptKey {
    Enter,
    Escape,
}

/// How long after the prompt appears no key is read: a key already on its way (typing in the app in front) never answers.
pub const PROMPT_KEYS_AFTER: Duration = Duration::from_millis(500);

/// When the "Record?" prompt reads Enter and Esc (pure, one look of the click-through poll at a time): only once the
/// pointer has moved onto it after it appeared (a pointer already there as it appeared doesn't count until it has left
/// and come back), never in its first [`PROMPT_KEYS_AFTER`], and once per press, a key pressed before any of that never.
#[derive(Clone, Copy, Debug, Default)]
pub struct PromptKeys {
    since: Option<std::time::Instant>,
    arrived: bool,
    was_over: bool,
    held: (bool, bool),
}

impl PromptKeys {
    /// Whether the pointer moved onto the prompt after it appeared and is still over it: what holds its time.
    pub fn arrived(&self) -> bool {
        self.arrived
    }

    pub fn tick(&mut self, now: std::time::Instant, shown: bool, over: bool, esc: bool, enter: bool) -> Option<PromptKey> {
        if !shown {
            *self = Self { held: (esc, enter), ..Self::default() };
            return None;
        }
        if self.since.is_none() {
            // Appeared now: a pointer already over it has not moved onto it.
            self.since = Some(now);
            self.was_over = over;
        }
        if over && !self.was_over {
            self.arrived = true;
        }
        if !over {
            self.arrived = false;
        }
        self.was_over = over;
        let reading = self.arrived && self.since.is_some_and(|s| now.duration_since(s) >= PROMPT_KEYS_AFTER);
        let key = if !reading {
            None
        } else if esc && !self.held.0 {
            Some(PromptKey::Escape)
        } else if enter && !self.held.1 {
            Some(PromptKey::Enter)
        } else {
            None
        };
        self.held = (esc, enter);
        key
    }
}

/// Whether the pill hears Esc this round (pure): pressed now, while it is open; once per press.
pub fn escape_news(was_held: bool, held: bool, open: bool) -> bool {
    open && held && !was_held
}

/// Shows the caption overlay or the dictation box (built first when needed), or hides its content; a hidden one is
/// destroyed after the grace (lifecycle.rs).
pub fn set_overlay_visible(app: &AppHandle, label: &'static str, visible: bool) {
    if visible {
        lifecycle::show(app, label, label);
        // The capsule goes where it was dropped (kept on a connected display); never dropped, the pill's stack places it,
        // or top-centre with no pill. Kept built between presses, it is placed again each time it shows.
        if label == DICTATION
            && let Some(window) = app.get_webview_window(label)
        {
            place_dictation(app, &window);
        }
        // The capsule kept built while idle is see-through: a dictation brings it on once its page has drawn (`drawn`).
        if label == DICTATION && lifecycle::phases(app, &[label]).first().is_some_and(|(_, phase)| *phase == lifecycle::Phase::Ready) {
            drawn(app, label);
        }
    }
    lifecycle::emit(app, label, "overlay:visibility", visible);
    if !visible {
        make_click_through(app, label);
        lifecycle::hide(app, label, label);
        // Kept built for the next press, but never left on the screen (it stood there for hours after a launch).
        #[cfg(target_os = "macos")]
        if label == DICTATION
            && let Some(window) = app.get_webview_window(label)
        {
            macos::see_through(&window);
        }
    }
}

pub(crate) fn make_click_through(app: &AppHandle, label: &str) {
    if let Ok(mut map) = app.state::<HitRegions>().0.lock() {
        map.remove(label);
    }
    if let Some(w) = app.get_webview_window(label) {
        let _ = styles::click_through(&w, true);
    }
}

/// The recording pill on or off.
pub fn set_pill_visible(app: &AppHandle, visible: bool) {
    // A recording's pill ends closed, and the next starts closed (its one-line start banner fits the closed window).
    if !visible {
        PILL_OPEN.store(false, std::sync::atomic::Ordering::SeqCst);
        PILL_CONTROLS.store(false, std::sync::atomic::Ordering::SeqCst);
        PILL_WARNING.store(false, std::sync::atomic::Ordering::SeqCst);
    }
    if visible {
        lifecycle::show(app, PILL, "pill");
        fit_to_text_size_later(app, PILL);
    }
    lifecycle::emit(app, PILL, "pill:visibility", visible);
    if !visible {
        // Its window stays up, see-through, until it expires: no material may stay in it meanwhile.
        hud::clear(app);
        lifecycle::hide(app, PILL, "pill");
    }
}

/// How long the after-call window stays once it has nothing left to show (v1.5): long enough for the toast or chip
/// to leave (150 ms) and for a kept chip's check (0.9 s) before the window goes.
const AFTER_CALL_GRACE: Duration = Duration::from_millis(1200);
/// Counts what the after-call window was asked to show, so only the last empty state hides it.
static AFTER_CALL_SHOWN: std::sync::atomic::AtomicU64 = std::sync::atomic::AtomicU64::new(0);

/// Whether the empty state numbered `asked` is still the last one shown when its grace is over.
fn still_empty(asked: u64) -> bool {
    AFTER_CALL_SHOWN.load(std::sync::atomic::Ordering::SeqCst) == asked
}

/// The after-call toast and chip (v1.5): the window shows `state`; with nothing in it the window goes after
/// [AFTER_CALL_GRACE], unless something new is shown first.
pub fn show_after_call(app: &AppHandle, state: &crate::after_call::AfterCallState) {
    // RD-1: in a call with the small windows' flag on, it waits while the "Record?" prompt shows ([`in_call`]), with the
    // newest state; once there is nothing to show, nothing waits.
    if state.is_empty() {
        in_call::forget(REVIEW, "after_call");
    } else {
        let (later, newest) = (app.clone(), state.clone());
        if in_call::waits(app, REVIEW, "after_call", move || show_after_call(&later, &newest)) {
            return;
        }
    }
    let asked = AFTER_CALL_SHOWN.fetch_add(1, std::sync::atomic::Ordering::SeqCst) + 1;
    if state.is_empty() {
        lifecycle::emit(app, REVIEW, "aftercall:state", state);
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            tokio::time::sleep(AFTER_CALL_GRACE).await;
            if still_empty(asked) {
                lifecycle::hide(&app, REVIEW, "after_call");
                // Nothing left to show: the next time starts at the old size again (its floor: `review_floor`).
                set_review_height(0.0);
                REVIEW_SMALL.store(false, std::sync::atomic::Ordering::SeqCst);
            }
        });
        return;
    }
    // The small card or the larger one (decided while the window had nothing, `after_call_card`): a change starts from
    // the new look's own size, grown before it is drawn.
    let switched = REVIEW_SMALL.swap(state.compact, std::sync::atomic::Ordering::SeqCst) != state.compact;
    if switched {
        set_review_height(0.0);
    }
    // It keeps its larger size while it shows something (a confirmation, then the card again after Undo) and grows
    // before it draws anything taller, so nothing is clipped for a frame.
    let wanted = review_base(state).1;
    let grow = wanted > review_height() + 0.5 || switched;
    if grow {
        set_review_height(wanted);
    }
    lifecycle::show(app, REVIEW, "after_call");
    if grow {
        let (app, state) = (app.clone(), state.clone());
        tauri::async_runtime::spawn(async move {
            fit_to_text_size(&app, REVIEW);
            if let Some(window) = app.get_webview_window(REVIEW) {
                place_beside_pill(&app, &window);
            }
            // Grown: the windows attached to the pill keep clear of it (PILL-06).
            restack_later(&app);
            // Only the newest state is drawn: one shown meanwhile is newer.
            if still_empty(asked) {
                lifecycle::emit(&app, REVIEW, "aftercall:state", &state);
            }
        });
    } else {
        place_review_later(app);
        lifecycle::emit(app, REVIEW, "aftercall:state", state);
    }
}

/// Which "Record?" prompt a window shows, or waits its turn to show, by its id (pure): the newest one asked for. A
/// prompt's end (its answer, its time, its Undo) and a show that waited its turn name their own prompt and do nothing
/// once another has the window: the 12 s of a prompt another had replaced used to take the new one away.
#[derive(Debug, Default)]
pub struct AskedFor {
    id: Option<String>,
    turn: u64,
}

impl AskedFor {
    pub const fn nobody() -> Self {
        Self { id: None, turn: 0 }
    }

    /// `id` is asked for: the window is its own from now on, whatever shows there.
    pub fn take(&mut self, id: &str) {
        if !self.is(id) {
            self.id = Some(id.to_string());
            self.turn += 1;
        }
    }

    /// Whether the window is `id`'s.
    pub fn is(&self, id: &str) -> bool {
        self.id.as_deref() == Some(id)
    }

    /// `id` is over: true when the window was its own (it goes with it).
    pub fn end(&mut self, id: &str) -> bool {
        let own = self.is(id);
        if own {
            self.id = None;
        }
        own
    }

    /// Counts the prompts that had the window: another number is another prompt.
    pub fn turn(&self) -> u64 {
        self.turn
    }
}

/// Whose the prompt's own window is (its second look), and the after-call window's chip (its first look). Held while the
/// window is shown or let go, so the end of one prompt and the start of the next never cross; nothing under it waits for
/// the main thread.
static PROMPT_OF: Mutex<AskedFor> = Mutex::new(AskedFor::nobody());
static CHIP_OF: Mutex<AskedFor> = Mutex::new(AskedFor::nobody());

fn whose(window: &'static Mutex<AskedFor>) -> std::sync::MutexGuard<'static, AskedFor> {
    window.lock().unwrap_or_else(|p| p.into_inner())
}

/// The "Record?" prompt's second look, in its own window (built when needed; on the screen once it is drawn), in the place
/// of any prompt it shows.
pub fn show_prompt(app: &AppHandle, payload: crate::commands::AskPayload) {
    whose(&PROMPT_OF).take(&payload.id);
    put_prompt(app, payload);
}

/// The prompt as it is now, if the window is still its own: just asked for, its site named (the Automation permission
/// was given), or its turn come.
pub fn put_prompt(app: &AppHandle, payload: crate::commands::AskPayload) {
    let window = whose(&PROMPT_OF);
    if !window.is(&payload.id) {
        return;
    }
    // RD-1: in a call with the small windows' flag on, it waits while the after-call window shows ([`in_call`]).
    let (later, kept) = (app.clone(), payload.clone());
    if in_call::waits(app, MIC_PROMPT, "ask", move || put_prompt(&later, kept)) {
        return;
    }
    lifecycle::show(app, MIC_PROMPT, "ask");
    lifecycle::emit(app, MIC_PROMPT, "ask:show", payload);
}

/// The prompt `id` is over: its window goes with it, or stays when another prompt has it by now.
pub fn hide_prompt(app: &AppHandle, id: &str) {
    let mut window = whose(&PROMPT_OF);
    if !window.end(id) {
        return;
    }
    lifecycle::emit(app, MIC_PROMPT, "ask:hide", id);
    lifecycle::hide(app, MIC_PROMPT, "ask");
}

/// The "ask" chip for an unrecognised call app (the prompt's first look) shares the after-call window, in the place of any
/// chip it shows.
pub fn show_ask(app: &AppHandle, payload: crate::commands::AskPayload) {
    whose(&CHIP_OF).take(&payload.id);
    put_ask(app, payload);
}

/// The chip, if the after-call window's is still its own ([`put_prompt`]).
fn put_ask(app: &AppHandle, payload: crate::commands::AskPayload) {
    let window = whose(&CHIP_OF);
    if !window.is(&payload.id) {
        return;
    }
    // RD-1: in a call with the small windows' flag on, it waits while the "Record?" prompt shows ([`in_call`]).
    let (later, kept) = (app.clone(), payload.clone());
    if in_call::waits(app, REVIEW, "ask", move || put_ask(&later, kept)) {
        return;
    }
    let small = review_floor() != REVIEW_SIZE;
    REVIEW_ASKING.store(true, std::sync::atomic::Ordering::SeqCst);
    lifecycle::show(app, REVIEW, "ask");
    if small {
        // The chip needs the window's full size while the small card had it.
        fit_to_text_size_later(app, REVIEW);
    }
    lifecycle::emit(app, REVIEW, "ask:show", payload);
}

/// The chip `id` is over: it goes, or stays when another has its place by now ([`hide_prompt`]).
pub fn hide_ask(app: &AppHandle, id: &str) {
    let mut window = whose(&CHIP_OF);
    if !window.end(id) {
        return;
    }
    let small = REVIEW_ASKING.swap(false, std::sync::atomic::Ordering::SeqCst) && review_floor() != REVIEW_SIZE;
    lifecycle::emit(app, REVIEW, "ask:hide", id);
    lifecycle::hide(app, REVIEW, "ask");
    if small {
        fit_to_text_size_later(app, REVIEW);
    }
}

/// The small card's page drew more than its window shows (`needed` of a `view` CSS px tall: Nastaliq's taller lines, a
/// larger text size): the window grows to hold it all, up to [`REVIEW_MAX_HEIGHT`] as always, and keeps that size until
/// it has nothing to show. Only while the small card shows. Call from an async command (it waits for the main thread).
pub fn fit_review_to(app: &AppHandle, needed: f64, view: f64) {
    use std::sync::atomic::Ordering::SeqCst;
    if !REVIEW_SMALL.load(SeqCst) || REVIEW_ASKING.load(SeqCst) {
        return;
    }
    let Some(window) = app.get_webview_window(REVIEW) else { return };
    let (Ok(scale), Ok(inner)) = (window.scale_factor(), window.inner_size()) else { return };
    let height = crate::after_call_card::fitted_height(needed, view, f64::from(inner.height) / scale, text_scale());
    if height > review_height() + 0.5 {
        set_review_height(height);
        fit_to_text_size(app, REVIEW);
        // Taller: the windows attached to the pill keep clear of it (PILL-06).
        restack_later(app);
    }
}

/// Whether the cursor is over the window `label` now (its whole frame); none when it is not built or the system did
/// not say. As the click-through poll reads it: a Mac's cursor scaled by the main display, a window by its own.
pub fn cursor_over(app: &AppHandle, label: &str) -> Option<bool> {
    let window = app.get_webview_window(label)?;
    let cursor = app.cursor_position().ok()?;
    let cursor_scale = if cfg!(target_os = "macos") { app.primary_monitor().ok().flatten().map_or(1.0, |m| m.scale_factor()) } else { 1.0 };
    over_window(&window, (cursor.x, cursor.y), cursor_scale)
}

/// Whether the system's `cursor` (scaled by `cursor_scale` on a Mac) is over `window`'s whole frame; none when the
/// system did not say where the window is.
fn over_window<R: Runtime>(window: &WebviewWindow<R>, cursor: (f64, f64), cursor_scale: f64) -> Option<bool> {
    let origin = window.inner_position().ok()?;
    let size = window.inner_size().ok()?;
    let window_scale = if cfg!(target_os = "macos") { scale_of(window) } else { 1.0 };
    let whole = [RectPx { x: 0.0, y: 0.0, w: f64::from(size.width), h: f64::from(size.height), edge: None }];
    Some(cursor_in_regions_scaled(cursor, cursor_scale, (origin.x, origin.y), window_scale, &whole))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_stack_is_put_in_order_only_through_the_one_runner() {
        let code = include_str!("mod.rs");
        let run = &code[..code.find("\n#[cfg(test)]\nmod tests").unwrap()];
        let later = &run[run.find("pub fn restack_later<").unwrap()..];
        let later = &later[..later.find("\n}\n").unwrap()];
        assert!(later.contains("spawn_blocking(move || RESTACKS.drain(|| restack(&app)));"), "{later}");
        // Nowhere else: every restack goes through the runner, so none runs beside another.
        let calls: Vec<usize> = run.match_indices("restack(&").map(|(i, _)| i).filter(|i| !run[..*i].ends_with('_')).collect();
        assert_eq!(calls.len(), 1, "one call of restack(");
        assert!(run[..calls[0]].ends_with("RESTACKS.drain(|| "));
        assert!(!run.contains(".run(ask"), "the old gate's lock is gone");
        // The after-call window moved and grown by a screen check: the stack keeps clear of it.
        let fit = &run[run.find("pub fn fit_to_text_size<").unwrap()..];
        assert!(fit.contains("place_beside_pill(app, &window);\n            // Moved and grown (a screen check, a text size changed): the windows attached to the pill keep clear of it.\n            restack_later(app);"));
    }

    #[test]
    fn the_floating_windows_are_put_in_order_whenever_one_shows_hides_or_the_pill_moves() {
        // PILL-06: shown or hidden (lifecycle), built, the pill dropped, its start banner shown or gone, the after-call
        // card placed or grown, the captions resized, a window moved back onto a display, and a corner chosen in
        // Settings with the pill on the screen.
        let code = include_str!("mod.rs");
        let body = |start: &str| {
            let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        for at in ["pub fn create_overlay<", "fn place_review_later<", "pub fn resize_captions<", "pub fn show_after_call(", "pub fn fit_review_to(", "fn keep_on_screen<"] {
            assert!(body(at).contains("restack_later("), "{at}");
        }
        // The pill's menu opens over the stack: only its start banner coming or going moves the windows under it.
        let expand = body("pub fn set_pill_expanded(");
        assert!(expand.contains("if was_warning != warning {\n        restack_later(app);\n    }"), "{expand}");
        // Over the stack means in front of it: the pill comes in front when its menu opens, without taking focus, and
        // not while EchoLedger's windows are hidden.
        assert!(expand.contains("if open\n        && !was_open\n        && let Some(window) = app.get_webview_window(PILL)\n    {\n        bring_to_front(app, &window);"), "{expand}");
        let front = body("fn bring_to_front<");
        assert!(front.starts_with("fn bring_to_front<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>) {\n    if app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.concealed()) {\n        return;\n    }"), "{front}");
        assert!(front.contains("macos::order(window, true);"), "orderFrontRegardless: never key, EchoLedger not activated");
        assert!(front.contains("SetWindowPos(HWND(hwnd as *mut _), Some(HWND_TOPMOST), 0, 0, 0, 0, SWP_NOMOVE | SWP_NOSIZE | SWP_NOACTIVATE)"));
        assert!(body("fn hub_now<").contains("stack::closed_pill(stack::Frame::new(at, size), closed, anchor.up)"), "the pill closed, its menu not counted");
        let lifecycle = include_str!("../lifecycle.rs");
        for at in ["pub fn show(app: &AppHandle", "pub fn hide(app: &AppHandle"] {
            let from = &lifecycle[lifecycle.find(at).unwrap()..];
            assert!(from[..from.find("\n}\n").unwrap()].contains("overlay::restack_later(app);"), "{at}");
        }
        let drag = include_str!("drag.rs");
        let dropped = &drag[drag.find("async fn dropped<").unwrap()..];
        assert!(dropped[..dropped.find("\n}\n").unwrap()].contains("super::restack_later(app);"), "the stack follows the pill");
        // The captions or the card dropped or resized by the person stay where they were left, and the stack goes around
        // them (`place::keep`); no corner snap and no place relative to the pill any more.
        let place = include_str!("place.rs");
        let keep = &place[place.find("pub fn keep<").unwrap()..];
        assert!(keep[..keep.find("\n}\n").unwrap()].contains("super::restack_later(app);"), "the stack keeps clear of a window the person placed");
        assert!(!include_str!("../commands.rs").contains("pub fn overlay_snap("), "a dropped caption box is never snapped to a corner");
        assert!(!include_str!("../assist/live.rs").contains("fn rest_later("));
        let restack = body("fn restack<");
        assert!(restack.contains(".filter(|l| !placed_by_person(l) || gives_way.contains(l))") && restack.contains(".filter(|l| own_place(l) || placed_by_person(l))"), "{restack}");
        // The windows placed by their own rule, and the captions and the card small by default (RD-1, `floating`).
        assert!(restack.contains("let own_place = |label: &str| OWN_PLACE.contains(&label) || floating::on(label);"), "{restack}");
        // The windows placed by their own rule are among those it reads (the after-call card and the Record? prompt).
        assert!(restack.contains("let fixed: Vec<(&str, stack::Frame)> = [REVIEW, MIC_PROMPT, OVERLAY, ASSIST, DICTATION]"), "{restack}");
        // BA-06: a place the person saved that covers the pill or a window kept before it gives way (stack.rs tests it),
        // into the stack without its offset; only the others are kept clear of.
        assert!(restack.contains("let keeps = stack::keeps_place(hub.pill, &fixed.iter().map(|(l, frame)| (own_place(l), *frame)).collect::<Vec<_>>());"), "{restack}");
        assert!(restack.contains(".filter(|_| !gives_way.contains(&label))"), "{restack}");
        assert!(restack.contains("fixed.iter().zip(&keeps).filter(|(_, keeps)| **keeps).map(|((_, frame), _)| *frame).collect();"), "{restack}");
        assert_eq!(OWN_PLACE, [REVIEW, MIC_PROMPT]);
        // The prompt moved and grown for the system's text size: the stack keeps clear of it where it went.
        assert!(body("pub fn fit_to_text_size<").contains("place_prompt(&window);\n            // Moved and grown (a text size changed): the windows attached to the pill keep clear of it.\n            restack_later(app);"));
        // A window being dragged or resized is the person's until they let go: a restack meanwhile (a rescale on the way
        // to another display, a show or hide elsewhere) never puts it back, and it is not an obstacle at its old place.
        assert!(restack.contains(".filter(|l| !drag::holds(l))"), "{restack}");
        let lib = include_str!("../lib.rs");
        assert!(lib.contains("overlay::restack_later(window.app_handle())"), "a rescale restacks; the filter keeps a held window out of it");
        // Only what is on the screen counts (the dictation box kept built while idle does not), and only with the pill.
        let restack = body("fn restack<");
        assert!(restack.contains("let Some((hub, area, scale)) = hub_now(app) else { return };"));
        assert!(restack.contains(".filter(|l| lifecycle::on_screen(app, l))"));
        // A window on a display with another scale than the pill's is measured as it will be once there.
        assert!(restack.contains("let size = size_at(size, frame_scale(&window), scale);"));
        assert!(include_str!("../lib.rs").contains("WindowEvent::ScaleFactorChanged { .. } if window.label() == overlay::PILL || overlay::ATTACHED.contains(&window.label()) => overlay::restack_later(window.app_handle()),"), "and again once it got another scale");
        assert!(body("fn hub_now<").contains("if !lifecycle::on_screen(app, PILL) {"));
        assert_eq!(ATTACHED, [DICTATION, OVERLAY, ASSIST], "nearest the pill first");
    }

    #[test]
    fn esc_closes_the_floating_window_under_the_pointer_as_its_close_button_does() {
        // PILL-06: never focused, so Esc is read from the system, and only while the pointer is over the window.
        assert_eq!(CLOSE_ON_ESCAPE, [OVERLAY, ASSIST, DICTATION], "not the after-call card: an Esc meant for the app in front never picks for the call");
        let code = include_str!("mod.rs");
        let poll = &code[code.find("pub fn spawn_clickthrough_poll<").unwrap()..];
        let poll = &poll[..poll.find("\n}\n").unwrap()];
        assert!(poll.contains("let held = regions.contains_key(label) && pointer::escape_held();"), "the key read only while the window shows something");
        assert!(
            poll.contains("let escape = held && (!want_ignore || (label == DICTATION && over_window(&window, (cursor.x, cursor.y), cursor_scale).unwrap_or(false)));"),
            "over one of its regions, or anywhere on a running dictation's box, asked only while Esc is held"
        );
        assert!(poll.contains("app.emit_to(label, \"window:escape\", ())"), "to that window alone");
        assert!(escape_news(false, true, true) && !escape_news(true, true, true), "once per press");
        // The pages: Esc does what the × does (useEscape hears the core).
        let use_escape = include_str!("../../../src/lib/callChoice.ts");
        assert!(use_escape.contains("listen(\"window:escape\", () => latest.current())"));
        for (page, call) in [
            ("src/views/overlay/OverlayApp.tsx", "useEscape(visible, () => void api.hideCaptions()"),
            // Card v2's ⋯, when open, takes the Esc first; then the card hides.
            ("src/v2/assist/AssistApp.tsx", "if (escapeFirst.current?.()) return;\n    onHide();"),
            // Its right-click menu, when open, takes the Esc first.
            ("src/views/dictation/DictationApp.tsx", "useEscape(escape, cancel);"),
        ] {
            let text = std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("..").join(page)).unwrap();
            assert!(text.contains(call), "{page}");
        }
    }

    #[test]
    fn the_dictation_capsule_is_seen_only_while_a_dictation_asks_for_it() {
        // After a fresh launch the dictation window (kept built while a shortcut is bound) stood on the screen for hours
        // with dictation off: its page drawing brought it on.
        assert!(!seen_now(DICTATION, false), "kept built while idle: see-through, never on the screen at launch");
        assert!(seen_now(DICTATION, true), "a dictation asks for it");
        for label in [OVERLAY, PILL] {
            assert!(seen_now(label, false) && seen_now(label, true), "{label}: as before, once its page drew");
        }
        // The card, kept built for its session (V23-25), only while something asks for it.
        assert!(!seen_now(ASSIST, false) && seen_now(ASSIST, true));
        assert!(!seen_now(REVIEW, true), "the after-call window keeps its own way");
        let code = include_str!("mod.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        // The 10 s fallback asks the same.
        assert!(body("pub fn create_overlay<").contains("if seen_now(built.label(), lifecycle::on_screen(built.app_handle(), built.label())) {"));
        // A dictation brings the built capsule on; its end makes it see-through again, still built for the next press.
        let set = body("pub fn set_overlay_visible(");
        assert!(set.contains("if label == DICTATION && lifecycle::phases(app, &[label]).first().is_some_and(|(_, phase)| *phase == lifecycle::Phase::Ready) {\n            drawn(app, label);"), "{set}");
        assert!(set.contains("macos::see_through(&window);"), "{set}");
        assert!(DICTATION_SIZE.0 <= 320.0 && DICTATION_SIZE.1 <= 56.0, "a capsule, not the old 420 x 110 box");
    }

    #[test]
    fn a_dragged_dictation_capsule_keeps_its_place() {
        let kept = place::WindowPlace { x: 600, y: 32, w: 320.0, h: 52.0 };
        let setup = OverlaySetup::from_settings(&Settings { dictation_place: Some(kept), ..Settings::default() });
        assert_eq!(setup.dictation_place, Some(kept));
        assert_eq!(offset_setting(&Settings::default(), DICTATION), None, "never kept relative to the pill");
        let code = include_str!("mod.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        let create = body("pub fn create_overlay<");
        assert!(create.contains("DICTATION => place_dictation_at(&window, setup.dictation_place, setup.corner),"), "{create}");
        // Where it was dropped, kept on a connected display at its own size (moved only, never resized).
        let at = body("fn place_dictation_at<");
        assert!(at.contains("Some(kept) => place_pill(window, Some(PillPosition { x: kept.x, y: kept.y })),"), "{at}");
        // Kept built between presses: placed again each time it shows, unless it is in the pill's stack.
        let set = body("pub fn set_overlay_visible(");
        assert!(set.contains("if label == DICTATION\n            && let Some(window) = app.get_webview_window(label)\n        {\n            place_dictation(app, &window);"), "{set}");
        let place_now = body("fn place_dictation<");
        assert!(place_now.contains("if settings.dictation_place.is_none() && lifecycle::on_screen(app, PILL) {\n        return;"), "{place_now}");
        // Once dropped, the stack goes around it as around the captions and the card; nothing moves it while dragged.
        let restack = body("fn restack<");
        assert!(restack.contains("[REVIEW, MIC_PROMPT, OVERLAY, ASSIST, DICTATION]"), "{restack}");
        assert!(restack.contains(".filter(|l| !drag::holds(l))"));
        assert!(body("fn keep_on_screen<").contains("if drag::holds(label) {\n            continue;"));
        // It follows the system's text size, like the pill.
        assert_eq!(base_now(DICTATION), Some(DICTATION_SIZE));
        assert!(create.contains("(DICTATION, _) => scaled_size(DICTATION_SIZE, text_scale()),"), "{create}");
        assert!(!code.contains(&["dictation", "_offset"].concat()) && !code.contains(&["dictation", "_position"].concat()));
    }

    #[test]
    fn the_after_call_window_comes_on_only_with_a_card_drawn_in_it() {
        // After "…" › Stop and delete the window stood on the screen for about 4 s at its old size, in the middle of the
        // screen, with nothing drawn in it: it came on when its page listened, before the card was placed or drawn.
        assert!(!comes_on_when_ready(REVIEW), "its page listening is not a card");
        for label in [OVERLAY, DICTATION, PILL, ASSIST] {
            assert!(comes_on_when_ready(label), "{label}: as before, once its page drew");
        }
        let card = [RectPx { x: 188.0, y: 232.0, w: 524.0, h: 96.0, edge: None }];
        assert_eq!(shown_for_regions(REVIEW, &card), Some(true), "a card drawn: on the screen");
        assert_eq!(shown_for_regions(REVIEW, &[]), Some(false), "nothing drawn: see-through, and its clicks go through");
        assert_eq!(shown_for_regions(PILL, &[]), None, "the other windows keep their own way");
        let code = include_str!("mod.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        // Neither the page listening nor the 10 s fallback brings it on.
        assert!(body("pub fn drawn<").contains("if !seen_now(label, lifecycle::on_screen(app, label)) {\n        return;\n    }"), "{}", body("pub fn drawn<"));
        assert!(body("pub fn create_overlay<").contains("if comes_on_when_ready(label) {\n            let built = window.clone();"), "{}", body("pub fn create_overlay<"));
        // What its page draws does, each time it reports it: on with a card, see-through without one.
        let drew = body("pub fn regions_drawn<");
        assert!(drew.contains("if shown { macos::show_drawn(window, false) } else { macos::see_through(window) }"), "{drew}");
        let commands = include_str!("../commands.rs");
        let set = &commands[commands.find("pub fn overlay_set_hit_regions(").unwrap()..];
        assert!(set[..set.find("\n}\n").unwrap()].contains("crate::overlay::regions_drawn(&window, &regions);"));
        let mac = include_str!("macos.rs");
        let away = &mac[mac.find("pub fn see_through<").expect("macos::see_through")..];
        assert!(away[..away.find("\n}\n").unwrap()].contains("ns_window.setAlphaValue(0.0);"));
    }

    #[test]
    fn a_floating_window_is_see_through_until_its_page_drew() {
        // A busy Mac's smoke run showed the pill as a flat grey box for 4 to 6 s before its page drew: the window was
        // built on the screen and fully shown at once.
        let code = include_str!("mod.rs");
        let build = &code[code.find("fn build<R: Runtime>(").unwrap()..code.find("fn build_window<").unwrap()];
        let built = build.find("let window = build_window(&app, &label, size)?;").expect("built on the main thread");
        let unseen = build.find("macos::unseen_until_drawn(&window);").expect("see-through");
        let noted = build.find("macos::note_built(&window);").expect("read for the smoke test, whatever came before");
        assert!(built < unseen && unseen < noted && noted < build.find("Ok(window)").unwrap(), "in the build's own turn on the main thread: {build}");
        assert!(build.contains("if lifecycle::LABELS.contains(&label.as_str()) {"), "only a window whose page says it drew");
        let mac = include_str!("macos.rs");
        let unseen = &mac[mac.find("pub fn unseen_until_drawn<").unwrap()..];
        let unseen = &unseen[..unseen.find("\n}\n").unwrap()];
        assert!(unseen.contains("setAlphaValue(0.0)"), "{unseen}");
        let noted = &mac[mac.find("pub fn note_built<").unwrap()..];
        assert!(noted[..noted.find("\n}\n").unwrap()].contains("let seen = ns_window.isVisible() && ns_window.alphaValue() > 0.0;"));
        let shown = &mac[mac.find("pub fn show_drawn<").unwrap()..];
        let shown = &shown[..shown.find("\n}\n").unwrap()];
        // Once, the first way it came on: its page, or the fallback (which the smoke test fails on).
        let once = shown.find("if ns_window.alphaValue() < 1.0 {").expect("only while still see-through");
        assert!(once < shown.find("setAlphaValue(1.0)").unwrap() && once < shown.find(".insert(target.label().to_string(), by_fallback);").unwrap(), "{shown}");
        // Shown once its page says it is ready, and after SHOW_FALLBACK at the latest.
        let lifecycle = include_str!("../lifecycle.rs");
        let ready = &lifecycle[lifecycle.find("pub fn ready(app: &AppHandle, label: &str)").unwrap()..];
        assert!(ready[..ready.find("\n}\n").unwrap()].contains("if label != MAIN && phase == Phase::Ready {\n        overlay::drawn(app, label);"));
        assert!(code[code.find("pub fn drawn<").unwrap()..].contains("macos::show_drawn(&window, false);"), "its page drew");
        let create = &code[code.find("pub fn create_overlay<").unwrap()..];
        let create = &create[..create.find("\n}\n").unwrap()];
        assert!(create.contains("let wait = show_fallback(crate::smoke::active(), cfg!(target_arch = \"x86_64\"));"), "{create}");
        assert!(create.contains("tokio::time::sleep(wait).await;\n                if seen_now(built.label(), lifecycle::on_screen(built.app_handle(), built.label())) {\n                    macos::show_drawn(&built, true);"), "{create}");
        assert!(SHOW_FALLBACK >= Duration::from_secs(5) && SHOW_FALLBACK <= Duration::from_secs(15), "longer than a busy Mac's first paint");
        // The smoke test reads it on a real Mac: clear, see-through when built, shown once drawn.
        let facts = &mac[mac.find("pub fn window_facts<").unwrap()..];
        for fact in ["clear: !ns_window.isOpaque() && ns_window.backgroundColor().alphaComponent() == 0.0", "shown: ns_window.alphaValue() >= 1.0", "seen_before_drawn: SEEN_AT_BUILD", "shown_by_fallback: SHOWN_BY_FALLBACK"] {
            assert!(facts.contains(fact), "{fact}");
        }
    }

    #[test]
    fn only_a_smoke_test_on_an_intel_mac_waits_longer_for_a_floating_window_s_page() {
        assert_eq!(show_fallback(false, false), SHOW_FALLBACK);
        assert_eq!(show_fallback(false, true), SHOW_FALLBACK, "a person's Intel Mac");
        assert_eq!(show_fallback(true, false), SHOW_FALLBACK, "Apple Silicon's smoke test keeps the tighter check");
        assert_eq!(show_fallback(true, true), SMOKE_INTEL_SHOW_FALLBACK);
        // Past the slowest Intel runner seen (every page about 17 s after it was asked for), with the smoke test's own
        // limit still well after it: a page later than the wait fails on the fallback, not on the hang guard.
        assert!(SMOKE_INTEL_SHOW_FALLBACK >= Duration::from_secs(30), "{SMOKE_INTEL_SHOW_FALLBACK:?}");
        assert!(SMOKE_INTEL_SHOW_FALLBACK + crate::smoke::SETTLE + crate::smoke::STACK_SETTLE_WITHIN < crate::smoke::TIMEOUT);
    }

    #[test]
    fn only_the_pills_own_window_sets_where_the_pill_opens() {
        // The Live Assist card is placed the same way, but must not turn the pill's anchor (nor its material's edge).
        assert!(anchors_pill(PILL));
        assert!(!anchors_pill(ASSIST));
        assert!(!anchors_pill(REVIEW));
    }

    #[test]
    fn live_translate_is_kept_on_screen_but_left_out_of_the_click_through_poll() {
        assert!(RESCUED.contains(&crate::translate::WINDOW), "moved back after a display went away");
        assert!(!WINDOWS.contains(&crate::translate::WINDOW), "its clicks stay locked and unlocked by Live Translate alone");
        assert!(WINDOWS.iter().all(|w| RESCUED.contains(w)), "every overlay is still rescued");
    }

    #[test]
    fn the_pill_and_the_after_call_card_grow_with_the_text_size_up_to_twice() {
        assert_eq!(scaled_size(PILL_SIZE, 1.0), PILL_SIZE, "100 %");
        assert_eq!(scaled_size(REVIEW_SIZE, 1.0), REVIEW_SIZE);
        assert_eq!(scaled_size(PILL_SIZE, 2.0), (704.0, 168.0), "200 %");
        assert_eq!(scaled_size(REVIEW_SIZE, 2.0), (720.0, 336.0));
        assert_eq!(scaled_size(REVIEW_SIZE, 1.5), (540.0, 252.0));
        assert_eq!(scaled_size(REVIEW_SIZE, 2.25), (720.0, 336.0), "Windows goes to 225 %: the card stops at twice");
        assert_eq!(scaled_size(PILL_SIZE, 0.5), PILL_SIZE, "never smaller than at 100 %");
        assert_eq!(scaled_size(PILL_SIZE, f64::NAN), PILL_SIZE);
    }

    #[test]
    fn the_pill_and_the_card_window_take_no_more_screen_than_they_show() {
        use crate::after_call::{AfterCallState, CallChoice, CallDone, CallGroup};
        // The pill: its old size while the menu is closed, room for the menu only while it is open.
        assert_eq!(pill_base(false, false), (352.0, 84.0));
        assert_eq!(pill_base(false, true), (352.0, 132.0), "the warning's sentence and its buttons under the pill");
        assert_eq!(pill_base(true, false), (352.0, 340.0), "More's eight rows under the pill");
        assert_eq!(pill_base(true, true), (352.0, 420.0), "the menu and the warning both, neither clipped");
        assert_eq!(scaled_size(pill_base(true, false), 2.0), (704.0, 680.0), "at 200 % text too");
        assert_eq!(scaled_size(pill_base(true, true), 2.0), (704.0, 840.0), "both at 200 % text: twice in each direction");
        assert_eq!(scaled_size(pill_base(false, true), 2.0), (704.0, 264.0));
        // The after-call window: its old size for a confirmation, the grouped card or nothing; taller only for the card.
        let done = CallDone {
            kind: CallChoice::Audio, id: "a".into(), title: None, caller_name: None, source_app: "whatsapp".into(),
            mode: crate::audio::RecordingMode::Call, duration_ms: 1_000, until: String::new(), offer_always: None, offer_rule: None,
        };
        let group = CallGroup { count: 2, until: String::new(), calls: vec![done.clone(), CallDone { id: "b".into(), ..done.clone() }] };
        let three = CallGroup { count: 3, until: String::new(), calls: vec![done.clone(); 3] };
        assert_eq!(review_base(&AfterCallState { group: Some(three), ..Default::default() }), (360.0, 80.0 + 3.0 * 44.0), "three rows need the room");
        // Every Delete row shows, so the window makes room for each, and scrolls only past its tallest.
        let deletes = |n: usize| CallGroup { count: n, until: String::new(), calls: vec![CallDone { kind: CallChoice::Delete, ..done.clone() }; n] };
        assert_eq!(review_base(&AfterCallState { group: Some(deletes(5)), ..Default::default() }).1, 80.0 + 5.0 * 44.0);
        assert_eq!(review_base(&AfterCallState { group: Some(deletes(12)), ..Default::default() }).1, REVIEW_MAX_HEIGHT);
        let mut five = vec![CallDone { kind: CallChoice::Delete, ..done.clone() }];
        five.extend(vec![done.clone(); 4]);
        assert_eq!(review_base(&AfterCallState { group: Some(CallGroup { count: 5, until: String::new(), calls: five }), ..Default::default() }).1,
            80.0 + 3.0 * 44.0 + 24.0, "the oldest Delete, the two newest others, and +2 more");
        assert_eq!(review_base(&AfterCallState::default()), (360.0, 168.0));
        assert_eq!(review_base(&AfterCallState { done: Some(done.clone()), ..Default::default() }), (360.0, 168.0));
        assert_eq!(review_base(&AfterCallState { done: Some(done.clone()), compact: true, ..Default::default() }), crate::after_call_card::WINDOW, "the small card's window");
        assert_eq!(review_base(&AfterCallState { group: Some(group), ..Default::default() }), (360.0, 168.0));
        let card = crate::pending::PendingItem {
            id: "a".into(), source_app: "whatsapp".into(), auto: true, mode: crate::audio::RecordingMode::Call, title: None, client_id: None,
            client_name: None, started_at: String::new(), ended_at: String::new(), duration_ms: 44_000, first_line: None,
            deadline_at: None, language: None, caller_name: None, screens: 0, restored_delete: false, recovered: false,
        };
        assert_eq!(review_base(&AfterCallState { ask: Some(card.clone()), hint: true, ..Default::default() }), (360.0, 240.0), "room for the card and its first-time line");
        let held = vec![CallDone { kind: CallChoice::Delete, ..done.clone() }, done.clone()];
        assert_eq!(review_base(&AfterCallState { ask: Some(card), held, ..Default::default() }).1, 240.0 + 2.0 * 44.0, "and for the rows held under it");
        let code = std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("src/overlay/mod.rs")).unwrap();
        let fit = &code[code.find("pub fn fit_to_text_size<").unwrap()..];
        assert!(fit[..fit.find("\n}\n").unwrap()].contains("base_now(label)"), "every resize follows what is shown now");
        let show = &code[code.find("pub fn show_after_call(").unwrap()..];
        let show = &show[..show.find("\n}\n").unwrap()];
        assert!(show.contains("review_base(state)"), "the card window grows only for what it shows");
        // Grown first, then drawn: in the growing branch the resize comes before the state is sent.
        let growing = &show[show.find("if grow {\n        let (app, state)").unwrap()..];
        assert!(growing.find("fit_to_text_size(&app, REVIEW)").unwrap() < growing.find("lifecycle::emit(&app, REVIEW").unwrap());
        assert!(show.contains("set_review_height(0.0)"), "it gives the screen back once it has nothing to show");
        let pill = &code[code.find("pub fn set_pill_visible(").unwrap()..];
        assert!(pill[..pill.find("\n}\n").unwrap()].contains("PILL_OPEN.store(false"), "a pill ends closed");
        let expand = &code[code.find("pub fn set_pill_expanded(").unwrap()..];
        assert!(expand[..expand.find("\n}\n").unwrap()].contains("fit_to_text_size(app, PILL)"), "the pill grows before its menu is drawn");
    }

    #[test]
    fn the_prompt_has_its_own_window_at_the_top_right_on_the_screen_only_when_drawn() {
        // A Mac's main display, in points, under its menu bar: the window keeps 10 of the 16 as its own padding.
        let area = WorkArea { x: 0, y: 25, w: 1512, h: 920 };
        assert_eq!(prompt_spot(area, (360, 320), 1.0), (1512 - 360 - 6, 25 + 6));
        // Windows at 150 %: physical pixels.
        let area = WorkArea { x: 0, y: 0, w: 2880, h: 1752 };
        assert_eq!(prompt_spot(area, (540, 480), 1.5), (2880 - 540 - 9, 9));
        assert!(WINDOWS.contains(&MIC_PROMPT), "click-through but over the prompt");
        assert!(crate::lifecycle::LABELS.contains(&MIC_PROMPT));
        assert_eq!(crate::privacy::kind_for(MIC_PROMPT), crate::privacy::Kind::Floating, "hidden from screen shares");
        assert!(!comes_on_when_ready(MIC_PROMPT), "an empty frame is never on the screen");
        assert_eq!(shown_for_regions(MIC_PROMPT, &[]), Some(false));
        assert_eq!(base_now(MIC_PROMPT), Some(MIC_PROMPT_SIZE));
        assert_ne!(MIC_PROMPT, REVIEW, "never the after-call card's window");
    }

    #[test]
    fn a_prompt_that_is_over_never_takes_the_next_one_away() {
        // Two apps take the microphone a few seconds apart: the second prompt takes the window from the first, whose 12 s
        // go on without it.
        let mut window = AskedFor::default();
        window.take("first");
        let turn = window.turn();
        window.take("first");
        assert_eq!(window.turn(), turn, "the same prompt with its site named");
        window.take("second");
        assert_ne!(window.turn(), turn, "another prompt: the keys and the pointer start over");
        assert!(!window.end("first"), "the first one's time is over: the second stays");
        assert!(window.is("second") && !window.is("first"), "and an answer or a site that comes late for the first changes nothing");
        assert!(window.end("second"), "its own end takes the window away");
        assert!(!window.end("second") && !window.is("second"), "once");
        let code = include_str!("mod.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            &from[..from.find("\n}\n").unwrap()]
        };
        for (hide, whose, label) in [("pub fn hide_prompt(", "PROMPT_OF", "MIC_PROMPT"), ("pub fn hide_ask(", "CHIP_OF", "REVIEW")] {
            let hide = body(hide);
            // Asked first, and held to the end: a prompt that starts meanwhile never loses its window to this one.
            let own = hide.find(&format!("let mut window = whose(&{whose});\n    if !window.end(id) {{\n        return;\n    }}")).expect("whose window it is");
            let told = hide.find(&format!("lifecycle::emit(app, {label}, \"ask:hide\", id);")).expect("the page is told which prompt");
            assert!(own < told && told < hide.find(&format!("lifecycle::hide(app, {label}, \"ask\");")).unwrap(), "{hide}");
        }
        for (show, take) in [("pub fn show_prompt(", "whose(&PROMPT_OF).take(&payload.id);"), ("pub fn show_ask(", "whose(&CHIP_OF).take(&payload.id);")] {
            assert!(body(show).contains(take), "{show}");
        }
        // A key or a pointer meant for the prompt before is not read for the one in its place.
        let poll = body("pub fn spawn_clickthrough_poll<");
        let turned = poll.find("if std::mem::replace(&mut prompt_turn, turn) != turn {\n                        prompt_keys = PromptKeys::default();").expect("starts over");
        assert!(turned < poll.find("prompt_keys.tick(").unwrap());
    }

    #[test]
    fn the_prompt_reads_enter_and_esc_only_once_the_pointer_moved_onto_it_after_half_a_second() {
        let t0 = std::time::Instant::now();
        let at = |ms: u64| t0 + Duration::from_millis(ms);
        // Appearing under a resting pointer, Enter typed in the app in front: nothing.
        let mut keys = PromptKeys::default();
        assert_eq!(keys.tick(at(0), true, true, false, false), None);
        assert_eq!(keys.tick(at(600), true, true, false, true), None, "the pointer was there as it appeared");
        assert!(!keys.arrived(), "nor does it hold the prompt's time");
        // It leaves and comes back: now it reads, once per press.
        assert_eq!(keys.tick(at(700), true, false, false, false), None);
        assert_eq!(keys.tick(at(800), true, true, false, false), None);
        assert!(keys.arrived());
        assert_eq!(keys.tick(at(900), true, true, false, true), Some(PromptKey::Enter));
        assert_eq!(keys.tick(at(950), true, true, false, true), None, "held: once");
        assert_eq!(keys.tick(at(1000), true, true, true, false), Some(PromptKey::Escape));
        // Moved onto it at once, a key in its first half second: nothing; after it, read.
        let mut early = PromptKeys::default();
        assert_eq!(early.tick(at(0), true, false, false, false), None);
        assert_eq!(early.tick(at(100), true, true, false, false), None);
        assert_eq!(early.tick(at(200), true, true, true, false), None, "its first half second");
        assert_eq!(early.tick(at(600), true, true, true, false), None, "still the same press");
        assert_eq!(early.tick(at(650), true, true, false, false), None);
        assert_eq!(early.tick(at(700), true, true, true, false), Some(PromptKey::Escape));
        // The pointer away: nothing, whatever is pressed; gone and shown again starts over.
        assert_eq!(early.tick(at(800), true, false, false, true), None);
        assert_eq!(early.tick(at(900), false, false, false, false), None);
        assert_eq!(early.tick(at(1000), true, true, false, true), None);
    }

    #[test]
    fn a_text_size_changed_in_settings_resizes_a_shown_window_once() {
        let at_100 = scaled_size(PILL_SIZE, 1.0);
        assert!(needs_resize(at_100, scaled_size(PILL_SIZE, 1.5)), "the text grew while it was shown");
        assert!(!needs_resize(scaled_size(PILL_SIZE, 1.5), scaled_size(PILL_SIZE, 1.5)), "then left alone at each check");
        assert!(!needs_resize((352.4, 83.6), at_100), "a scale's rounding is no change");
        assert!(needs_resize(scaled_size(REVIEW_SIZE, 2.0), scaled_size(REVIEW_SIZE, 1.0)), "and back when it shrank");
    }

    #[test]
    fn the_other_display_is_the_first_that_is_not_the_main_one() {
        assert_eq!(other_display(2, 0), Some(1));
        assert_eq!(other_display(2, 1), Some(0), "Windows may list the main display second: never move onto it");
        assert_eq!(other_display(3, 1), Some(0));
        assert_eq!(other_display(1, 0), None, "one display: nowhere to move");
    }

    #[test]
    fn only_the_last_empty_after_call_state_hides_the_window() {
        let first = AFTER_CALL_SHOWN.fetch_add(1, std::sync::atomic::Ordering::SeqCst) + 1;
        assert!(still_empty(first));
        // Something new was shown during the grace: the old empty state no longer hides the window.
        let second = AFTER_CALL_SHOWN.fetch_add(1, std::sync::atomic::Ordering::SeqCst) + 1;
        assert!(!still_empty(first));
        assert!(still_empty(second));
        assert!(AFTER_CALL_GRACE >= Duration::from_millis(900 + 150), "room for the kept check and the exit");
    }

    #[test]
    fn the_open_pill_hears_esc_once_per_press_and_never_while_closed() {
        assert!(escape_news(false, true, true), "pressed while it is open");
        assert!(!escape_news(true, true, true), "held: said once");
        assert!(!escape_news(false, true, false), "closed: the key is the app's alone");
        assert!(!escape_news(true, false, true) && !escape_news(false, false, true));
    }

    #[test]
    fn esc_is_watched_while_the_controls_show_however_they_opened_and_never_while_closed() {
        // Controls a hover or a click opened hear Esc as the menu does; a closed pill never reads the keyboard.
        assert!(escape_watched(false, true), "controls opened by a hover or a click");
        assert!(escape_watched(true, false), "the menu (or the classic menu)");
        assert!(escape_watched(true, true));
        assert!(!escape_watched(false, false), "closed");
        // Through the gate: controls open, Esc pressed, said once.
        let watching = escape_watched(false, true);
        assert!(escape_news(false, watching && true, watching));
    }

    #[test]
    fn the_click_through_poll_slows_down_when_every_overlay_is_idle() {
        assert_eq!(poll_period(false, true), IDLE_POLL);
        assert_eq!(poll_period(true, true), ACTIVE_POLL);
        assert_eq!(poll_period(false, false), ACTIVE_POLL, "a window still accepting clicks is followed closely");
        assert!(IDLE_POLL.as_millis() >= 250 && ACTIVE_POLL.as_millis() <= 40);
    }

    #[test]
    fn the_resize_arrows_change_only_with_the_edge_and_never_over_the_call_app() {
        use place::Edge;
        let asked = std::cell::Cell::new(0);
        let over = |answer: bool| {
            let asked = &asked;
            move || {
                asked.set(asked.get() + 1);
                answer
            }
        };
        assert_eq!(cursor_news(None, None, over(true)), None, "nowhere near an edge: the cursor is left alone");
        assert_eq!(cursor_news(None, Some(Edge::N), over(true)), Some(Some(Edge::N)), "onto an edge: its arrows");
        assert_eq!(cursor_news(Some(Edge::N), Some(Edge::N), over(true)), None, "still on it: set once, not every round");
        assert_eq!(cursor_news(Some(Edge::N), Some(Edge::Ne), over(true)), Some(Some(Edge::Ne)), "onto a corner");
        assert_eq!(asked.get(), 0, "where the pointer is is asked only when it leaves an edge");
        assert_eq!(cursor_news(Some(Edge::Se), None, over(true)), Some(None), "off it onto the card: the usual arrow");
        assert_eq!(cursor_news(Some(Edge::Se), None, over(false)), None, "off it onto the call app: its cursor is left as it is");
        assert_eq!(asked.get(), 2);
    }

    #[test]
    fn only_the_captions_and_the_card_have_edges_under_the_pointer() {
        use place::Edge;
        // CSS px: the card's padded region and its top edge's handle; the window at (100, 50).
        let rects = [RectPx { x: 0.0, y: 0.0, w: 412.0, h: 212.0, edge: None }, RectPx { x: 22.0, y: 6.0, w: 368.0, h: 8.0, edge: Some(Edge::N) }];
        for label in [OVERLAY, ASSIST] {
            assert_eq!(edge_over(label, false, &rects, (130.0, 58.0), 1.0, (100, 50), 1.0).map(|g| g.edge), Some(Edge::N), "{label}");
            assert_eq!(edge_over(label, true, &rects, (130.0, 58.0), 1.0, (100, 50), 1.0), None, "{label}: clicks go through it there");
            assert_eq!(edge_over(label, false, &rects, (300.0, 150.0), 1.0, (100, 50), 1.0), None, "{label}: inside the card");
        }
        for label in [PILL, DICTATION, REVIEW] {
            assert_eq!(edge_over(label, false, &rects, (130.0, 58.0), 1.0, (100, 50), 1.0), None, "{label} is never resized");
        }
        // A Mac at 2x: the window's origin physical at its scale, the cursor at the primary display's.
        assert_eq!(edge_over(OVERLAY, false, &rects, (260.0, 116.0), 2.0, (200, 100), 2.0).map(|g| g.edge), Some(Edge::N));
        // A corner (12 x 12 at the window's top-left, at 6,6): which of its sides the pointer is nearer.
        let corner = [RectPx { x: 6.0, y: 6.0, w: 12.0, h: 12.0, edge: Some(Edge::Nw) }];
        let grip = |at: (f64, f64)| edge_over(ASSIST, false, &corner, at, 1.0, (0, 0), 1.0);
        assert_eq!(grip((14.0, 7.0)), Some(place::Grip { edge: Edge::Nw, rows: true }), "just under the top, well in from the side");
        assert_eq!(grip((7.0, 14.0)), Some(place::Grip { edge: Edge::Nw, rows: false }), "just in from the side, well under the top");
        let corner = [RectPx { x: 400.0, y: 200.0, w: 12.0, h: 12.0, edge: Some(Edge::Se) }];
        let grip = |at: (f64, f64)| edge_over(OVERLAY, false, &corner, at, 1.0, (0, 0), 1.0);
        assert_eq!(grip((402.0, 211.0)), Some(place::Grip { edge: Edge::Se, rows: true }), "by the bottom");
        assert_eq!(grip((411.0, 202.0)), Some(place::Grip { edge: Edge::Se, rows: false }), "by the right side");
    }

    #[test]
    fn the_pill_opens_towards_the_middle_in_one_move_and_the_poll_tells_its_page_of_the_pointer() {
        let code = include_str!("mod.rs");
        let expand = &code[code.find("pub fn set_pill_expanded(").unwrap()..];
        let expand = &expand[..expand.find("\n}\n").unwrap()];
        assert!(expand.contains("-> Option<geometry::PillAnchor>"), "the page learns where it opens: {expand}");
        let fit = &code[code.find("pub fn fit_to_text_size<").unwrap()..];
        let fit = &fit[..fit.find("\n}\n").unwrap()];
        let pill = &fit[fit.find("} else if let Some(((x, y), (_, height))) = before {").expect("the pill's own branch")..];
        let pill = &pill[..pill.find("\n    } else {").unwrap()];
        assert!(pill.contains("set_frame(&window, at, wanted, None);"), "size and position together: {pill}");
        assert!(!pill.contains("set_size(") && !pill.contains("put("), "never a size and then a position: {pill}");
        let poll = &code[code.find("pub fn spawn_clickthrough_poll<").unwrap()..];
        let poll = &poll[..poll.find("\n}\n").unwrap()];
        assert!(poll.contains("pointer_news(") && poll.contains("\"pill:pointer\"") && poll.contains("\"pill:outside\""));
        // The capsule's page hears the same of its capsule (its right-click menu waits under the pointer), as a Mac's
        // floating window never hears the mouse.
        assert!(poll.contains("let inside = regions.contains_key(DICTATION) && !want_ignore;\n                    if dictation_inside != inside {\n                        let _ = app.emit_to(DICTATION, \"dictation:pointer\", inside);"), "{poll}");
        // Esc while its controls or its menu show, read from the system (its window never takes the keyboard, so the key
        // stays the app's), and only then.
        assert!(poll.contains("let watching = shown && escape_watched(PILL_OPEN.load(SeqCst), PILL_CONTROLS.load(SeqCst));"), "{poll}");
        assert!(poll.contains("let escape = watching && pointer::escape_held();"), "no keyboard read while closed");
        assert!(poll.contains("escape_news(pill_escape, escape, watching)") && poll.contains("\"pill:escape\""));
        // The page says when its controls show; a pill ends closed.
        // A plain command: it only stores a flag, nothing to wait for (an async one would run on another thread for
        // nothing).
        assert!(include_str!("../commands.rs").contains("#[tauri::command]\npub fn pill_controls(open: bool) {"));
        assert!(include_str!("../lib.rs").contains("commands::pill_controls,"));
        let pill = &code[code.find("pub fn set_pill_visible(").unwrap()..];
        assert!(pill[..pill.find("\n}\n").unwrap()].contains("PILL_CONTROLS.store(false"), "a pill ends closed");
        let commands = include_str!("../commands.rs");
        assert!(commands.contains("pub async fn pill_anchor("));
        assert!(include_str!("../lib.rs").contains("commands::pill_anchor,"));
    }

    #[tokio::test]
    async fn a_new_hit_region_wakes_the_poll_at_once() {
        let regions = HitRegions::default();
        regions.1.notify_one();
        tokio::time::timeout(Duration::from_millis(50), regions.1.notified()).await.expect("woken without waiting for the idle period");
    }

    /// The smoke test's floating windows on the macOS Intel runner's display, each where its own rule puts it from the
    /// real sizes (pure): the pill top-centre, the after-call window under the pill (`review` at), the Record? prompt at
    /// the top right, and the dictation box, the captions and the Live Assist card stacked around them.
    fn intel_runner_scene(review_at: Option<(i32, i32)>, rtl: bool) -> (Vec<(&'static str, stack::Frame)>, bool) {
        // One 1920×1080 display at scale 1 less the 25 pt menu bar; the captions at the size the runs built them.
        let area = WorkArea { x: 0, y: 25, w: 1920, h: 1055 };
        let px = |s: (f64, f64)| (s.0 as u32, s.1 as u32);
        let (pill_size, review_size, prompt_size) = (px(PILL_SIZE), px(REVIEW_SIZE), px(MIC_PROMPT_SIZE));
        let pill = pill_origin_scaled(None, &[(area, 1.0)], 0, pill_size, 1.0, PILL_MARGIN_LOGICAL).unwrap();
        let review = review_at.unwrap_or_else(|| geometry::beside_pill(area, pill, pill_size, PILL_VISIBLE_LOGICAL as u32, review_size, margin_units(1.0, 4.0)));
        let prompt = prompt_spot(area, prompt_size, 1.0);
        let anchor = geometry::window_anchor(area, pill, pill_size);
        let hub = stack::Hub { pill: stack::closed_pill(stack::Frame::new(pill, pill_size), pill_size.1, anchor.up), side: anchor.side, up: anchor.up };
        let own = [(REVIEW, stack::Frame::new(review, review_size)), (MIC_PROMPT, stack::Frame::new(prompt, prompt_size))];
        let attached = [(DICTATION, px(DICTATION_SIZE)), (OVERLAY, (460, 146)), (ASSIST, px(ASSIST_SIZE))];
        let items: Vec<stack::Item> = attached.iter().map(|(_, size)| stack::Item { size: *size, offset: None }).collect();
        let others: Vec<stack::Frame> = own.iter().map(|(_, f)| *f).collect();
        let placed = stack::stack(area, hub, &others, &items, margin_units(1.0, STACK_GAP_LOGICAL), rtl);
        let mut frames = vec![(PILL, stack::Frame::new(pill, pill_size))];
        frames.extend(own);
        frames.extend(attached.iter().zip(&placed).map(|((label, size), p)| (*label, stack::Frame::new(p.at, *size))));
        (frames, placed.iter().all(|p| p.free))
    }

    #[test]
    fn on_the_intel_runners_display_every_floating_window_has_a_place_of_its_own_worked_out_from_the_real_sizes() {
        // Smoke runs 51068797593 and 51036953231: the windows covered each other on the Intel runner. Each is placed by
        // its rule from where the others really are, so the smoke test's check passes in English and in Urdu.
        for rtl in [false, true] {
            let (frames, fits) = intel_runner_scene(None, rtl);
            assert!(fits, "room for every window on a 1920×1080 display");
            assert_eq!(crate::smoke::stack_problem(true, &frames), None, "{}", crate::smoke::frames_words(&frames));
            let at = |label: &str| frames.iter().find(|(l, _)| *l == label).unwrap().1;
            assert_eq!((at(PILL).x, at(PILL).y), (784, 37), "where the runs placed the pill");
            assert_eq!((at(MIC_PROMPT).x, at(MIC_PROMPT).y), (1554, 31), "where the runs placed the prompt");
            assert_eq!((at(REVIEW).x, at(REVIEW).y), (780, 89), "under the pill where it stands");
        }
        let (frames, _) = intel_runner_scene(None, false);
        assert_eq!(
            crate::smoke::frames_words(&frames),
            "pill 352x84 at (784, 37), review 360x168 at (780, 89), mic-prompt 360x320 at (1554, 31), dictation 320x52 at (800, 265), overlay 460x146 at (730, 325), assist 560x360 at (680, 479)"
        );
        // The runs that passed had the after-call window beside the pill where it was built, (780, 299): read where it
        // really stood, the stack went around it then too (run 51014039527's frames).
        let (frames, fits) = intel_runner_scene(Some((780, 299)), false);
        assert!(fits);
        assert_eq!(crate::smoke::stack_problem(true, &frames), None);
        assert_eq!(
            crate::smoke::frames_words(&frames),
            "pill 352x84 at (784, 37), review 360x168 at (780, 299), mic-prompt 360x320 at (1554, 31), dictation 320x52 at (800, 129), overlay 460x146 at (730, 475), assist 560x360 at (680, 629)"
        );
    }

    #[test]
    fn a_mac_moves_and_sizes_the_floating_windows_in_order_with_the_frame_reads() {
        // tao moves and sizes a Mac window later, on the main dispatch queue (`set_frame_top_left_point_async`,
        // `set_content_size_async`), after the frame reads already asked for: a place worked out from those frames was
        // worked out from where the windows were before. Every move and size of a floating window here is a main-thread
        // task in the queue the reads go through.
        let code = include_str!("mod.rs");
        let run = &code[..code.find("\n#[cfg(test)]\nmod tests").unwrap()];
        let body = |start: &str| {
            let from = &run[run.find(start).unwrap_or_else(|| panic!("{start}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        assert!(body("fn put<").contains("#[cfg(target_os = \"macos\")]\n    macos::set_top_left(window, at);"));
        assert!(body("pub(crate) fn resize<").contains("#[cfg(target_os = \"macos\")]\n    {\n        macos::set_inner_size(window, size);"));
        // tao's move and size only where the window is not a Mac's: `put`, `resize` and `set_frame`.
        let enclosing = |at: usize| {
            let line = run[..at].rfind("\nfn ").into_iter().chain(run[..at].rfind("\npub fn ")).chain(run[..at].rfind("\npub(crate) fn ")).max().unwrap();
            run[line + 1..].split('<').next().unwrap().to_string()
        };
        let mut tao = Vec::new();
        for call in [".set_size(", ".set_position("] {
            tao.extend(run.match_indices(call).map(|(at, _)| enclosing(at)));
        }
        tao.sort();
        assert_eq!(tao, ["fn put", "pub(crate) fn resize", "pub(crate) fn set_frame"]);
        for (file, code) in [("overlay/place.rs", include_str!("place.rs")), ("overlay/drag.rs", include_str!("drag.rs")), ("privacy/mod.rs", include_str!("../privacy/mod.rs")), ("overlay/follow.rs", include_str!("follow.rs")), ("after_call_card.rs", include_str!("../after_call_card.rs"))] {
            let run = &code[..code.find("\n#[cfg(test)]\nmod tests").unwrap_or(code.len())];
            assert!(!run.contains(".set_size(") && !run.contains(".set_position("), "{file} moves or sizes a floating window through `overlay::put`, `resize` or `set_frame`");
        }
        let mac = include_str!("macos.rs");
        for start in ["pub fn set_top_left<", "pub fn set_inner_size<", "pub fn set_frame<"] {
            let from = &mac[mac.find(start).unwrap_or_else(|| panic!("{start}"))..];
            let task = &from[..from.find("\n}\n").unwrap()];
            assert!(task.contains("let _ = window.run_on_main_thread(move || {") && !task.contains("DispatchQueue") && !task.contains("_async"), "{task}");
        }
        // Sized with its top-left kept, as on Windows: never AppKit's `setContentSize:`, which keeps the bottom-left.
        assert!(!mac.contains(".setContentSize("));
    }

    #[test]
    fn the_after_call_window_goes_beside_where_the_pill_opens_until_the_pill_was_placed_or_stood_past_the_wait() {
        // The macOS Intel runner's display: the pill opens top-centre at (784, 37).
        let area = WorkArea { x: 0, y: 25, w: 1920, h: 1055 };
        let pill_size = (PILL_SIZE.0 as u32, PILL_SIZE.1 as u32);
        let computed = pill_origin_scaled(None, &[(area, 1.0)], 0, pill_size, 1.0, PILL_MARGIN_LOGICAL).map(|at| (at, size_at(pill_size, 1.0, 1.0)));
        assert_eq!(computed, Some(((784, 37), pill_size)));
        let card = |pill: WindowFrame| geometry::beside_pill(area, pill.0, pill.1, PILL_VISIBLE_LOGICAL as u32, (REVIEW_SIZE.0 as u32, REVIEW_SIZE.1 as u32), 4);
        // Built and not placed yet, where the system built it: the card goes under the spot the pill opens at.
        let built = Some(((780, 299), pill_size));
        let (pill, real) = pill_beside(built, false, Duration::ZERO, computed).unwrap();
        assert_eq!((pill, real), (((784, 37), pill_size), false));
        assert_eq!(card(pill), (780, 89));
        assert_eq!(pill_beside(built, false, PILL_PLACE_WAIT - Duration::from_millis(1), computed), Some((((784, 37), pill_size), false)), "not yet past the wait");
        // Placed: its real frame, wherever it went (the person's place, another display).
        let moved = Some(((200, 600), pill_size));
        assert_eq!(pill_beside(moved, true, Duration::ZERO, computed), Some((((200, 600), pill_size), true)));
        assert_eq!(card(pill_beside(moved, true, Duration::ZERO, computed).unwrap().0), (196, 652));
        // Its place could not be worked out twice: past the wait, where it stands is where it is.
        assert_eq!(pill_beside(built, false, PILL_PLACE_WAIT, computed), Some((((780, 299), pill_size), true)));
        // The wait is a guess, not a bound: it covers the place asked for twice, each waiting its 2 s for the displays,
        // but a frame read has no time limit, so a place can land later; the after-call window then follows the pill
        // (`a_place_that_lands_late_takes_the_after_call_window_along`).
        assert!(PLACE_AGAIN_AFTER * 2 + Duration::from_secs(2) * 2 <= PILL_PLACE_WAIT, "the wait covers the place asked for twice, each waiting for the displays");
        // No pill window: where it will open. No spot either way: its window; neither: nowhere.
        assert_eq!(pill_beside(None, true, PILL_PLACE_WAIT, computed), Some((((784, 37), pill_size), false)));
        assert_eq!(pill_beside(built, false, Duration::ZERO, None), Some((((780, 299), pill_size), true)));
        assert_eq!(pill_beside(None, false, Duration::ZERO, None), None);
        // Windows, the same (physical pixels): a window built without a place stands at the system's default spot by the
        // top left (`CW_USEDEFAULT`); at 150 % the pill opens top-centre of the work area at its size there.
        let windows = WorkArea { x: 0, y: 0, w: 2560, h: 1392 };
        let computed = pill_origin_scaled(None, &[(windows, 1.5)], 0, pill_size, 1.0, PILL_MARGIN_LOGICAL).map(|at| (at, size_at(pill_size, 1.0, 1.5)));
        assert_eq!(computed, Some(((1016, 18), (528, 126))));
        let default_spot = Some(((26, 26), (528, 126)));
        assert_eq!(pill_beside(default_spot, false, Duration::ZERO, computed), Some((((1016, 18), (528, 126)), false)));
        assert_eq!(pill_beside(default_spot, true, Duration::ZERO, computed), Some((((26, 26), (528, 126)), true)), "placed there");
    }

    #[test]
    fn the_after_call_window_goes_beside_the_pill_where_it_was_placed_never_where_it_was_built() {
        // The windows are built at once on threads of their own (`lifecycle::spawn_build`): the after-call window can be
        // placed while the pill's window stands where the system built it (AppKit: the middle of the screen), and it
        // stayed there beside nothing at (780, 299) in every Intel smoke run.
        let code = include_str!("mod.rs");
        let body = |start: &str| {
            let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        let create = body("pub fn create_overlay<");
        let cleared = create.find("if label == PILL {\n        // Built where the system puts a new window, until `place_pill` below puts it at its place.\n        PILL_PLACED.store(false, std::sync::atomic::Ordering::SeqCst);\n        *PILL_BUILT.lock().unwrap_or_else(|p| p.into_inner()) = None;\n    }").expect("not placed while being built");
        let built = create.find("let window = build(app, label, size)?;\n    if label == PILL {\n        *PILL_BUILT.lock().unwrap_or_else(|p| p.into_inner()) = Some(std::time::Instant::now());\n    }").expect("its time standing from when it was built");
        assert!(cleared < built);
        let placed = body("fn placed_pill<");
        assert!(placed.find("if !anchors_pill(window.label()) {").unwrap() < placed.find("PILL_PLACED.store(true, std::sync::atomic::Ordering::SeqCst);").expect("placed"));
        let now = body("fn place_pill_now<");
        assert!(now.contains("put(window, at);\n        placed_pill(window);"), "set once it was put there: {now}");
        // Not placed: once more a moment later, and what follows the pill follows it either time.
        let place = body("pub fn place_pill<");
        assert!(place.contains("let placed = place_pill_now(window, saved);\n    if !anchors_pill(window.label()) {\n        return;\n    }\n    if placed != Placing::Failed {\n        follow_pill(window.app_handle(), placed);\n        return;\n    }"), "{place}");
        let again = &place[place.find("tokio::time::sleep(PLACE_AGAIN_AFTER).await;").expect("asked again")..];
        assert!(again.contains("let placed = place_pill_now(&window, saved);") && again.contains("follow_pill(window.app_handle(), placed);"), "{again}");
        assert!(!again.contains("place_pill(") && !again.contains("PILL_PLACED") && !again.contains("drag::holds"), "once more, never again after that; checked in `place_pill_now` only: {again}");
        let drag = include_str!("drag.rs");
        assert!(drag.contains("if !begin(label, super::pointer::button_held()) {\n        return;\n    }\n    if label == PILL {\n        // Where the person takes the pill is its place: never moved by a place asked for again (`place_pill`).\n        super::pill_taken();\n    }"));
        // Whether it was placed read before its frame; then the choice (`pill_beside`).
        let beside = body("pub fn place_beside_pill<");
        let read = beside.find("let (placed, standing) = (PILL_PLACED.load(std::sync::atomic::Ordering::SeqCst), pill_standing());").unwrap_or_else(|| panic!("{beside}"));
        assert!(read < beside.find("let real = app.get_webview_window(PILL).and_then(|p| frame_of(&p));").unwrap(), "{beside}");
        assert!(beside.contains("let Some((pill, built)) = pill_beside(real, placed, standing, computed) else { return };"), "{beside}");
        // Not placed yet: beside where `place_pill_now` puts it, the same rule from the same setting.
        assert!(beside.contains("let computed = pill_origin_scaled(saved, &desk.areas, desk.primary, logical, 1.0, PILL_MARGIN_LOGICAL)"), "{beside}");
        assert!(now.contains("pill_origin_scaled(saved, &desk.areas, desk.primary, size, window_scale, PILL_MARGIN_LOGICAL)"));
    }

    #[test]
    fn a_pill_the_person_took_while_its_place_was_worked_out_stays_under_the_pointer() {
        // Its place worked out: put there, unless it is the pill and it was placed meanwhile or the person has it.
        assert_eq!(placing(true, true, false, false), Placing::Put);
        assert_eq!(placing(true, true, true, false), Placing::Left, "placed meanwhile (another display, back on screen)");
        assert_eq!(placing(true, true, false, true), Placing::Left, "held: a drag begun while the displays were read");
        assert_eq!(placing(true, true, true, true), Placing::Left);
        // Not worked out: asked for again, unless the person has the pill by then (it needs no place then either).
        assert_eq!(placing(false, true, false, false), Placing::Failed);
        assert_eq!(placing(false, true, false, true), Placing::Left);
        // The Live Assist card and a dropped dictation capsule, placed by the same rule: the pill's flags are not theirs.
        assert_eq!(placing(true, false, true, true), Placing::Put);
        assert_eq!(placing(false, false, true, true), Placing::Failed);
        // Read after the place was worked out (the displays and the frame can take seconds), right before the move, in
        // `place_pill_now`: one check for the first place asked for and the next.
        let code = include_str!("mod.rs");
        let now = &code[code.find("fn place_pill_now<").unwrap()..];
        let now = &now[..now.find("\n}\n").unwrap()];
        let read = now.find("let placed = placing(spot.is_some(), anchors_pill(window.label()), PILL_PLACED.load(std::sync::atomic::Ordering::SeqCst), drag::holds(PILL));").expect("checked here");
        assert!(now.find("Desk::read(window)").unwrap() < read && now.find("frame_of(window)").unwrap() < read && now.find("pill_origin_scaled(").unwrap() < read, "{now}");
        assert!(now[read..].contains("if let (Placing::Put, Some((at, displays))) = (placed, spot) {"), "{now}");
        assert_eq!(now.matches("put(window, at);").count(), 1, "the one move, after the check: {now}");
        assert!(read < now.find("put(window, at);").unwrap());
    }

    #[test]
    fn a_place_that_lands_late_takes_the_after_call_window_along() {
        // The after-call window goes by its own rule (OWN_PLACE), never with the stack: placed while the pill stood
        // unplaced, beside the spot it was to open at or, past PILL_PLACE_WAIT (a guess, not a bound), beside it where
        // it stood. Once the pill is put, the card follows it while it shows, and the stack puts itself in order.
        assert_eq!(after_pill_placed(Placing::Put, true), Follow { stack: true, card: true });
        assert_eq!(after_pill_placed(Placing::Put, false), Follow { stack: true, card: false }, "no card on the screen: it is placed when it shows");
        // Left to the person (their drop puts the stack in order) or not put: nothing moves.
        for shown in [false, true] {
            assert_eq!(after_pill_placed(Placing::Left, shown), Follow { stack: false, card: false });
            assert_eq!(after_pill_placed(Placing::Failed, shown), Follow { stack: false, card: false });
        }
        // On the Intel runner's display: a card placed past the wait beside the pill where it was built, (780, 299), is
        // beside the pill where it went, (784, 37), once it follows.
        let area = WorkArea { x: 0, y: 25, w: 1920, h: 1055 };
        let pill_size = (PILL_SIZE.0 as u32, PILL_SIZE.1 as u32);
        let review = (REVIEW_SIZE.0 as u32, REVIEW_SIZE.1 as u32);
        let card = |pill: WindowFrame| geometry::beside_pill(area, pill.0, pill.1, PILL_VISIBLE_LOGICAL as u32, review, 4);
        let computed = Some(((784, 37), pill_size));
        let stood = pill_beside(Some(((780, 299), pill_size)), false, PILL_PLACE_WAIT, computed).unwrap().0;
        assert_eq!(card(stood), (776, 351));
        let went = pill_beside(Some(((784, 37), pill_size)), true, PILL_PLACE_WAIT, computed).unwrap().0;
        assert_eq!(card(went), (780, 89));
        // Wired up: both places asked for go through `follow_pill`, which places the card again while it shows.
        let code = include_str!("mod.rs");
        let body = |start: &str| {
            let from = &code[code.find(start).unwrap_or_else(|| panic!("{start}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        let follow = body("fn follow_pill<");
        assert!(follow.contains("let follow = after_pill_placed(placed, lifecycle::on_screen(app, REVIEW));"), "{follow}");
        assert!(follow.contains("if follow.stack {\n        restack_later(app);\n    }\n    if follow.card {\n        place_review_later(app);\n    }"), "{follow}");
        assert_eq!(body("pub fn place_pill<").matches("follow_pill(window.app_handle(), placed);").count(), 2, "the first place asked for and the next");
        // The card's own way: fitted, beside the pill, and the stack clear of it.
        let later = body("fn place_review_later<");
        assert!(later.contains("place_beside_pill(&app, &window);") && later.contains("restack_later(&app);"), "{later}");
    }
}
