//! The captions and the Live Assist card go where the person puts them, at the size they give them. A press on the
//! card's bar or the captions' header moves the window with the system's own drag (as the pill's, [`super::drag`]); a
//! press on an edge or a corner resizes it, the core following the pointer while the button is held (a Mac's
//! borderless panel has no edges the system resizes from, and outside the card the window lets clicks through). Where
//! it was left and its size are kept for that window ([`WindowPlace`] in Settings) and used each time it opens. Nothing
//! moves it back afterwards: not the pill's stack (which keeps clear of it instead), not a corner, not a timer. Only a
//! display that went away brings it back onto one, a corner chosen in Settings puts the captions there, and "Reset
//! position" gives the window back its own place and size. The dictation capsule is dragged and kept the same way, at
//! its own size (it is never resized).

use serde::{Deserialize, Serialize};
use std::time::Duration;
use tauri::{AppHandle, Emitter, Manager, Runtime, WebviewWindow};

use super::geometry::{WorkArea, clamp_into, contains};
use super::stack::Frame;
use super::{ASSIST, DICTATION, OVERLAY};

/// Where the person left a window, and its size: its top-left in the units windows are placed in (points on a Mac,
/// physical pixels on Windows, as the pill's position), its inner size in logical px.
#[derive(Clone, Copy, Debug, PartialEq, Serialize, Deserialize)]
pub struct WindowPlace {
    pub x: i32,
    pub y: i32,
    pub w: f64,
    pub h: f64,
}

/// The edge or corner a resize is pulled from (the page's handles), on the screen's sides whatever the language.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Edge {
    N,
    S,
    E,
    W,
    Ne,
    Nw,
    Se,
    Sw,
}

impl Edge {
    /// Every edge and corner, in the order of the page's handles.
    pub const ALL: [Self; 8] = [Self::N, Self::S, Self::E, Self::W, Self::Ne, Self::Nw, Self::Se, Self::Sw];

    /// Which sides it moves (pure): horizontally -1 the left, 1 the right, 0 neither; vertically -1 the top, 1 the bottom.
    pub fn sides(self) -> (i8, i8) {
        match self {
            Self::N => (0, -1),
            Self::S => (0, 1),
            Self::E => (1, 0),
            Self::W => (-1, 0),
            Self::Ne => (1, -1),
            Self::Nw => (-1, -1),
            Self::Se => (1, 1),
            Self::Sw => (-1, 1),
        }
    }
}

/// The edge or corner under the pointer, and for a corner whether the pointer is nearer its top or bottom side than its
/// left or right one (`rows`): a Mac before macOS 15 has no diagonal arrows, so a corner shows the nearer side's.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Grip {
    pub edge: Edge,
    pub rows: bool,
}

/// The windows the person places and sizes freely.
pub const FREE: [&str; 2] = [OVERLAY, ASSIST];

/// The captions at their smallest: the header and about one line.
pub const CAPTIONS_MIN: (f64, f64) = (200.0, 64.0);
/// The card at its smallest: its bar, the question's line and the answer's first, the actions and the Thinking row, at
/// 320 px in Urdu (the widest words; the rest of the card scrolls under its bar). Measured by scripts/urduD264.mjs --scenes=assist-card-min.
pub const CARD_MIN: (f64, f64) = (320.0, 344.0);

/// How often a resize follows the pointer (about 60 Hz).
const RESIZE_POLL: Duration = Duration::from_millis(16);
/// A press held longer than this is no longer a resize.
const RESIZE_GIVE_UP: Duration = Duration::from_secs(120);

/// The edge or corner being pulled now (its place in [`Edge::ALL`] plus one; 0: none): the system's resize arrows stay
/// on while the button is held, wherever the pointer goes.
static RESIZING: std::sync::atomic::AtomicU8 = std::sync::atomic::AtomicU8::new(0);

/// An edge as kept in [`RESIZING`] (pure).
pub fn edge_slot(edge: Option<Edge>) -> u8 {
    edge.and_then(|e| Edge::ALL.iter().position(|a| *a == e)).map_or(0, |i| i as u8 + 1)
}

/// The edge kept in [`RESIZING`] as `slot` (pure).
pub fn slot_edge(slot: u8) -> Option<Edge> {
    Edge::ALL.get(usize::from(slot).checked_sub(1)?).copied()
}

/// A resize held from an edge: while it lives that edge is [`resizing`]; let go (dropped), none is.
pub struct Pulling(());

impl Pulling {
    pub fn begin(edge: Edge) -> Self {
        RESIZING.store(edge_slot(Some(edge)), std::sync::atomic::Ordering::SeqCst);
        Self(())
    }
}

impl Drop for Pulling {
    fn drop(&mut self) {
        RESIZING.store(0, std::sync::atomic::Ordering::SeqCst);
    }
}

/// The edge or corner being pulled now, if a resize is held.
pub fn resizing() -> Option<Edge> {
    slot_edge(RESIZING.load(std::sync::atomic::Ordering::SeqCst))
}

/// Whether `label` is placed and sized by the person (pure).
pub fn is_free(label: &str) -> bool {
    FREE.contains(&label)
}

/// The smallest size of a free window, logical px (pure).
pub fn min_size(label: &str) -> (f64, f64) {
    if label == ASSIST { CARD_MIN } else { CAPTIONS_MIN }
}

/// Where the person left `label`, if they moved or sized it (pure).
pub fn saved(settings: &crate::settings::Settings, label: &str) -> Option<WindowPlace> {
    match label {
        OVERLAY => settings.caption_place,
        ASSIST => settings.assist_card_place,
        DICTATION => settings.dictation_place,
        _ => None,
    }
}

/// The frame a resize from `start` gives once the pointer moved by `delta` from where it was pressed (pure, in the
/// units windows are placed in): the pulled sides follow the pointer, the others stay; never smaller than `min`, never
/// past the edges of `area` (the display it is on) on the sides that move, so it goes from small to the whole display.
pub fn resized(start: Frame, edge: Edge, delta: (i32, i32), min: (u32, u32), area: WorkArea) -> Frame {
    let (sx, sy) = edge.sides();
    let (x, w) = side(start.x, start.w, sx, delta.0, min.0, (area.x, area.x + area.w as i32));
    let (y, h) = side(start.y, start.h, sy, delta.1, min.1, (area.y, area.y + area.h as i32));
    Frame { x, y, w, h }
}

/// One axis of [`resized`]: the start and length after the side `which` (-1 the start, 1 the end, 0 none) moved by
/// `by`, within `bounds` (widened to where the window already is, so a window partly past them never jumps).
fn side(at: i32, len: u32, which: i8, by: i32, min: u32, bounds: (i32, i32)) -> (i32, u32) {
    let end = at + len as i32;
    let min = min as i32;
    match which {
        1 => {
            let limit = bounds.1.max(end);
            let new_end = (end + by).min(limit).max(at + min);
            (at, (new_end - at) as u32)
        }
        -1 => {
            let limit = bounds.0.min(at);
            let new_at = (at + by).max(limit).min(end - min);
            (new_at, (end - new_at) as u32)
        }
        _ => (at, len),
    }
}

/// Where a kept window opens: its top-left, its inner size (logical px) and the scale of the display it opens on.
pub type Restored = ((i32, i32), (f64, f64), f64);

/// Where a window kept at `place` opens (pure): there, at its size, when its top-left is on a display connected now,
/// kept wholly on that display and no smaller than `min`; none when that display is gone (it opens by its own rule).
/// `points`: sizes on the screen are logical (a Mac); else they are the display's scale times the logical size.
/// Also the scale of that display, which the window's size there is taken at.
pub fn restored(place: WindowPlace, areas: &[(WorkArea, f64)], points: bool, min: (f64, f64)) -> Option<Restored> {
    let (area, scale) = *areas.iter().find(|(a, _)| contains(*a, (place.x, place.y)))?;
    let unit = if points { 1.0 } else { scale };
    let fit = |want: f64, least: f64, room: u32| {
        let want = if want.is_finite() { want } else { least };
        want.max(least).min((f64::from(room) / unit).max(least))
    };
    let size = (fit(place.w, min.0, area.w), fit(place.h, min.1, area.h));
    let on_screen = ((size.0 * unit).round() as u32, (size.1 * unit).round() as u32);
    Some((clamp_into(area, (place.x, place.y), on_screen), size, scale))
}

/// Where a window the person let go of stays (pure): where it was dropped, moved only as far as it takes to be wholly
/// on the display its middle is on.
pub fn dropped_at(areas: &[WorkArea], at: (i32, i32), size: (u32, u32)) -> (i32, i32) {
    let centre = (at.0 + size.0 as i32 / 2, at.1 + size.1 as i32 / 2);
    match super::geometry::area_for(areas, centre) {
        Some(i) => clamp_into(areas[i], at, size),
        None => at,
    }
}

/// The pointer in the units windows are placed in: points on a Mac (the system gives it scaled by the main display, as
/// the click-through poll reads it), physical pixels on Windows.
fn pointer_now<R: Runtime>(app: &AppHandle<R>) -> Option<(i32, i32)> {
    let cursor = app.cursor_position().ok()?;
    let scale = if cfg!(target_os = "macos") { app.primary_monitor().ok().flatten().map_or(1.0, |m| m.scale_factor()) } else { 1.0 };
    Some(((cursor.x / scale).round() as i32, (cursor.y / scale).round() as i32))
}

/// Builds `window` at the place the person left it, if that display is connected: true when it was put there.
pub fn restore<R: Runtime>(window: &WebviewWindow<R>, place: Option<WindowPlace>) -> bool {
    let Some(place) = place else { return false };
    let Some(desk) = super::Desk::read(window) else { return false };
    let Some((at, size, scale)) = restored(place, &desk.areas, cfg!(target_os = "macos"), min_size(window.label())) else { return false };
    super::set_frame(window, at, size, Some(scale));
    true
}

/// Keeps where `label` is now and its size, for the next time it opens; the windows around the pill keep clear of it.
pub fn keep<R: Runtime>(app: &AppHandle<R>, label: &str) {
    let Some(window) = app.get_webview_window(label) else { return };
    let Some(((x, y), (w, h))) = super::frame_of(&window) else { return };
    let unit = super::frame_scale(&window);
    let place = WindowPlace { x, y, w: (f64::from(w) / unit).round(), h: (f64::from(h) / unit).round() };
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    let saved = state.update_settings(|s| match label {
        OVERLAY => s.caption_place = Some(place),
        ASSIST => s.assist_card_place = Some(place),
        DICTATION => s.dictation_place = Some(place),
        _ => {}
    });
    if let Ok(settings) = saved {
        let _ = app.emit("settings:changed", &settings);
    }
    super::restack_later(app);
}

/// The person let go of `label` after dragging it from `from`: it stays where it was dropped (wholly on its display)
/// and that place is kept. A press that moved nothing (a click on the bar) keeps nothing.
pub fn dropped<R: Runtime>(app: &AppHandle<R>, label: &str, from: Option<(i32, i32)>) {
    let Some(window) = app.get_webview_window(label) else { return };
    let Some((at, size)) = super::frame_of(&window) else { return };
    if from == Some(at) {
        return;
    }
    if let Some(desk) = super::Desk::read(&window) {
        let kept = dropped_at(&desk.rects(), at, size);
        if kept != at {
            super::put(&window, kept);
        }
    }
    keep(app, label);
}

/// A press on an edge or a corner of `window` (the page's handles): while the button is held the pulled sides follow
/// the pointer; let go, the size and place are kept. One drag or resize at a time, and only while the press is held.
pub fn start_resize<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>, edge: Edge) {
    let Some(label) = FREE.iter().copied().find(|l| *l == window.label()) else { return };
    if !super::drag::begin(label, super::pointer::button_held()) {
        return;
    }
    let pulling = Pulling::begin(edge);
    let (Some(((x, y), (w, h))), Some(desk), Some(pressed)) = (super::frame_of(window), super::Desk::read(window), pointer_now(app)) else {
        drop(pulling);
        super::drag::end();
        return;
    };
    let start = Frame { x, y, w, h };
    let (area, scale) = desk.holding((x + w as i32 / 2, y + h as i32 / 2));
    let unit = super::frame_scale(window);
    let least = min_size(label);
    let min = ((least.0 * unit).round() as u32, (least.1 * unit).round() as u32);
    let (app, window) = (app.clone(), window.clone());
    tauri::async_runtime::spawn(async move {
        let pulling = pulling;
        let began = std::time::Instant::now();
        let mut last = start;
        while super::pointer::button_held() && began.elapsed() < RESIZE_GIVE_UP {
            tokio::time::sleep(RESIZE_POLL).await;
            let Some(now) = pointer_now(&app) else { continue };
            let frame = resized(start, edge, (now.0 - pressed.0, now.1 - pressed.1), min, area);
            if frame != last {
                super::set_frame(&window, (frame.x, frame.y), (f64::from(frame.w) / unit, f64::from(frame.h) / unit), Some(scale));
                last = frame;
            }
        }
        drop(pulling);
        super::drag::end();
        if last != start {
            keep(&app, label);
        }
    });
}

/// Whether "Reset position" applies to `label` (pure): the captions, the card and the dictation capsule.
pub fn resets(label: &str) -> bool {
    is_free(label) || label == DICTATION
}

/// "Reset position": `label` forgets where the person left it and its size, and goes back to its own place and size
/// (in the pill's stack while the pill is on the screen; else the captions to their corner, the card top-centre). The
/// dictation capsule only forgets its place (it has one size). Any other window is left as it is.
pub fn reset<R: Runtime>(app: &AppHandle<R>, label: &str) {
    if !resets(label) {
        return;
    }
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    let saved = state.update_settings(|s| match label {
        OVERLAY => {
            s.caption_place = None;
            s.caption_offset = None;
        }
        ASSIST => {
            s.assist_card_place = None;
            s.assist_card_offset = None;
            s.assist_card_position = None;
        }
        DICTATION => s.dictation_place = None,
        _ => {}
    });
    let Ok(settings) = saved else { return };
    let _ = app.emit("settings:changed", &settings);
    let Some(window) = app.get_webview_window(label) else { return };
    if label == DICTATION {
        if crate::lifecycle::on_screen(app, super::PILL) {
            super::restack_later(app);
        } else {
            super::place_dictation_at(&window, None, settings.overlay_corner);
        }
        return;
    }
    let size = if label == OVERLAY { super::geometry::caption_overlay_size_for(settings.caption_lines, settings.caption_style.size, settings.caption_style.width) } else { super::ASSIST_SIZE };
    // `set_size` and the frame read back for placing go through the same event-loop queue, in order.
    let _ = window.set_size(tauri::LogicalSize::new(size.0, size.1));
    if crate::lifecycle::on_screen(app, super::PILL) {
        super::restack_later(app);
    } else if label == OVERLAY {
        super::redock(&window, settings.overlay_corner);
    } else {
        super::place_pill(&window, None);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A 1440×900 display less a 25 pt menu bar, as a Mac lays it out.
    const AREA: WorkArea = WorkArea { x: 0, y: 25, w: 1440, h: 875 };
    const START: Frame = Frame { x: 400, y: 300, w: 560, h: 360 };
    const MIN: (u32, u32) = (320, 160);

    #[test]
    fn the_pulled_edge_follows_the_pointer_and_the_others_stay() {
        assert_eq!(resized(START, Edge::E, (100, 40), MIN, AREA), Frame { w: 660, ..START }, "the right edge: wider, the vertical move ignored");
        assert_eq!(resized(START, Edge::S, (30, 120), MIN, AREA), Frame { h: 480, ..START });
        assert_eq!(resized(START, Edge::W, (-50, 0), MIN, AREA), Frame { x: 350, w: 610, ..START }, "the left edge: the right one stays");
        assert_eq!(resized(START, Edge::N, (0, -100), MIN, AREA), Frame { y: 200, h: 460, ..START }, "the top: the bottom stays");
        assert_eq!(resized(START, Edge::Se, (100, 100), MIN, AREA), Frame { w: 660, h: 460, ..START });
        assert_eq!(resized(START, Edge::Nw, (-100, -100), MIN, AREA), Frame { x: 300, y: 200, w: 660, h: 460 });
        assert_eq!(resized(START, Edge::Ne, (100, -100), MIN, AREA), Frame { y: 200, w: 660, h: 460, ..START });
        assert_eq!(resized(START, Edge::Sw, (-100, 100), MIN, AREA), Frame { x: 300, w: 660, h: 460, ..START });
    }

    #[test]
    fn a_resize_goes_from_its_smallest_to_the_whole_display() {
        let tiny = resized(START, Edge::Se, (-2_000, -2_000), MIN, AREA);
        assert_eq!((tiny.x, tiny.y, tiny.w, tiny.h), (400, 300, 320, 160), "never smaller than its least size");
        let tiny = resized(START, Edge::Nw, (2_000, 2_000), MIN, AREA);
        assert_eq!((tiny.x, tiny.y, tiny.w, tiny.h), (640, 500, 320, 160), "pulled from the top-left, the bottom-right stays");
        let huge = resized(START, Edge::Se, (5_000, 5_000), MIN, AREA);
        assert_eq!((huge.right(), huge.bottom()), (1440, 900), "up to the display's edges");
        let whole = resized(resized(START, Edge::Nw, (-5_000, -5_000), MIN, AREA), Edge::Se, (5_000, 5_000), MIN, AREA);
        assert_eq!(whole, Frame { x: 0, y: 25, w: 1440, h: 875 }, "the whole display");
        // The captions go much smaller than the card.
        let captions = resized(START, Edge::Se, (-2_000, -2_000), (200, 64), AREA);
        assert_eq!((captions.w, captions.h), (200, 64));
    }

    #[test]
    fn a_window_partly_past_its_display_never_jumps_when_resized() {
        let hanging = Frame { x: -40, y: 300, w: 560, h: 360 };
        assert_eq!(resized(hanging, Edge::W, (10, 0), MIN, AREA), Frame { x: -30, w: 550, ..hanging });
        assert_eq!(resized(hanging, Edge::E, (10, 0), MIN, AREA), Frame { w: 570, ..hanging });
    }

    #[test]
    fn a_kept_place_opens_there_at_its_size_wholly_on_its_display() {
        let areas = [(AREA, 2.0), (WorkArea { x: 1440, y: 0, w: 1920, h: 1080 }, 1.0)];
        let place = WindowPlace { x: 900, y: 500, w: 420.0, h: 360.0 };
        assert_eq!(restored(place, &areas, true, CARD_MIN), Some(((900, 500), (420.0, 360.0), 2.0)), "points: as it was left");
        let low = WindowPlace { x: 1200, y: 800, w: 420.0, h: 360.0 };
        assert_eq!(restored(low, &areas, true, CARD_MIN), Some(((1020, 540), (420.0, 360.0), 2.0)), "kept wholly on its display");
        let tiny = WindowPlace { x: 100, y: 100, w: 10.0, h: 10.0 };
        assert_eq!(restored(tiny, &areas, true, CAPTIONS_MIN).map(|r| r.1), Some(CAPTIONS_MIN), "never smaller than its least size");
        let huge = WindowPlace { x: 100, y: 100, w: 9_000.0, h: 9_000.0 };
        assert_eq!(restored(huge, &areas, true, CARD_MIN), Some(((0, 25), (1440.0, 875.0), 2.0)), "never larger than its display");
        // Physical pixels (Windows): the size on the screen is the display's scale times the logical size.
        let on_hidpi = WindowPlace { x: 100, y: 100, w: 600.0, h: 400.0 };
        assert_eq!(restored(on_hidpi, &[(WorkArea { x: 0, y: 0, w: 2880, h: 1700 }, 2.0)], false, CARD_MIN), Some(((100, 100), (600.0, 400.0), 2.0)));
        assert_eq!(restored(on_hidpi, &[(WorkArea { x: 0, y: 0, w: 1000, h: 1000 }, 2.0)], false, CARD_MIN), Some(((0, 100), (500.0, 400.0), 2.0)), "no wider than the display's room in logical px");
        // Its display unplugged: it opens by its own rule.
        assert_eq!(restored(WindowPlace { x: -1_800, y: 100, w: 420.0, h: 240.0 }, &areas, true, CARD_MIN), None);
    }

    #[test]
    fn a_kept_place_on_another_display_is_sized_at_that_display_s_scale() {
        // Built on the main display (1x), it opens on the 2x one where it was left: its size there is that display's
        // scale times its logical size, never the scale of the display it was built on.
        let areas = [(WorkArea { x: 0, y: 0, w: 1920, h: 1040 }, 1.0), (WorkArea { x: 1920, y: 0, w: 2880, h: 1760 }, 2.0)];
        let place = WindowPlace { x: 2_200, y: 300, w: 600.0, h: 400.0 };
        assert_eq!(restored(place, &areas, false, CARD_MIN).map(|r| r.2), Some(2.0));
        assert_eq!(super::super::frame_px((600.0, 400.0), 2.0), (1200, 800), "Windows: physical pixels at the target's scale");
        assert_eq!(super::super::frame_px((600.0, 400.0), 1.0), (600, 400));
        let code = include_str!("place.rs");
        let restore = &code[code.find("pub fn restore<").unwrap()..];
        let restore = &restore[..restore.find("\n}\n").unwrap()];
        assert!(restore.contains("super::set_frame(window, at, size, Some(scale));"), "{restore}");
        let mod_rs = include_str!("mod.rs");
        let set_frame = &mod_rs[mod_rs.find("fn set_frame<").unwrap()..];
        let set_frame = &set_frame[..set_frame.find("\n}\n").unwrap()];
        assert!(set_frame.contains("let scale = scale.unwrap_or_else(|| scale_of(window));"), "{set_frame}");
    }

    #[test]
    fn a_dropped_window_stays_where_it_was_let_go() {
        let areas = [AREA];
        assert_eq!(dropped_at(&areas, (700, 500), (560, 360)), (700, 500), "no snapping to a corner or back");
        assert_eq!(dropped_at(&areas, (1200, 700), (560, 360)), (880, 540), "only as far as it takes to be wholly on its display");
    }

    #[test]
    fn a_mac_shows_the_resize_arrows_over_every_edge_and_corner_of_the_captions_and_the_card() {
        use super::super::geometry::{RectPx, edge_at, scale_regions};
        // As the page measures them (CSS px): the card's own regions, padded, and its handles on its edges, unpadded.
        let card = RectPx { x: 0.0, y: 0.0, w: 412.0, h: 212.0, edge: None };
        let n = RectPx { x: 22.0, y: 6.0, w: 368.0, h: 8.0, edge: Some(Edge::N) };
        let nw = RectPx { x: 6.0, y: 6.0, w: 16.0, h: 16.0, edge: Some(Edge::Nw) };
        let se = RectPx { x: 390.0, y: 190.0, w: 16.0, h: 16.0, edge: Some(Edge::Se) };
        let regions = [card, n, nw, se];
        assert_eq!(edge_at((130.0, 58.0), 1.0, (100, 50), 1.0, &regions), Some(Edge::N), "the top edge");
        assert_eq!(edge_at((110.0, 60.0), 1.0, (100, 50), 1.0, &regions), Some(Edge::Nw), "the top-left corner");
        assert_eq!(edge_at((500.0, 250.0), 1.0, (100, 50), 1.0, &regions), Some(Edge::Se), "the bottom-right corner");
        assert_eq!(edge_at((300.0, 150.0), 1.0, (100, 50), 1.0, &regions), None, "the middle of the card");
        assert_eq!(edge_at((103.0, 53.0), 1.0, (100, 50), 1.0, &regions), None, "the padding outside the card resizes nothing");
        // A Mac at 2x: the regions made physical at the window's scale keep their edges.
        let physical = scale_regions(&regions, 2.0);
        assert_eq!(physical[1].edge, Some(Edge::N));
        assert_eq!(edge_at((260.0, 116.0), 2.0, (200, 100), 2.0, &physical), Some(Edge::N));
        // The page names the edge; the other regions have none and are sent as before.
        let named: RectPx = serde_json::from_value(serde_json::json!({ "x": 1, "y": 2, "w": 3, "h": 4, "edge": "sw" })).unwrap();
        assert_eq!(named.edge, Some(Edge::Sw));
        let plain: RectPx = serde_json::from_value(serde_json::json!({ "x": 1, "y": 2, "w": 3, "h": 4 })).unwrap();
        assert_eq!(plain.edge, None);
        assert!(!serde_json::to_string(&plain).unwrap().contains("edge"));
        // The pulled edge is kept while the button is held, every one of them.
        for edge in Edge::ALL {
            assert_eq!(slot_edge(edge_slot(Some(edge))), Some(edge));
        }
        assert_eq!(slot_edge(edge_slot(None)), None);
    }

    #[test]
    fn the_pulled_edge_is_known_while_the_press_is_held_and_forgotten_when_it_ends() {
        fn goes_to_the_resize_task<T: Send + 'static>(_: &T) {}
        assert_eq!(resizing(), None);
        let pulling = Pulling::begin(Edge::Ne);
        goes_to_the_resize_task(&pulling);
        assert_eq!(resizing(), Some(Edge::Ne), "its arrows wherever the pointer goes");
        drop(pulling);
        assert_eq!(resizing(), None, "let go, or the resize could not start: no edge is pulled");
        let held = std::thread::spawn(|| {
            let _pulling = Pulling::begin(Edge::W);
            resizing()
        });
        assert_eq!(held.join().unwrap(), Some(Edge::W));
        assert_eq!(resizing(), None, "ended in the task it was moved to");
    }

    #[test]
    fn the_edges_are_read_as_the_page_names_them() {
        for (name, edge) in [("n", Edge::N), ("s", Edge::S), ("e", Edge::E), ("w", Edge::W), ("ne", Edge::Ne), ("nw", Edge::Nw), ("se", Edge::Se), ("sw", Edge::Sw)] {
            assert_eq!(serde_json::from_value::<Edge>(serde_json::json!(name)).unwrap(), edge);
        }
        let page = include_str!("../../../src/components/ResizeHandles.tsx");
        assert!(page.contains(r#"export const EDGES = ["n", "s", "e", "w", "ne", "nw", "se", "sw"] as const"#), "the page's handles");
    }

    #[test]
    fn the_card_at_its_smallest_keeps_its_bar_a_line_of_answer_its_actions_and_thinking() {
        // Measured at 320 px in Urdu, the widest words (scripts/urduD264.mjs --scenes=assist-card-min): 339 px for the
        // bar, the question's line and the answer's first, the actions and the Thinking row; the rest scrolls.
        const URDU_AT_320: f64 = 339.0;
        assert_eq!(CARD_MIN.0, 320.0);
        assert!(CARD_MIN.1 >= URDU_AT_320, "CARD_MIN {CARD_MIN:?} is shorter than the {URDU_AT_320} px the card needs");
        assert!(super::super::ASSIST_SIZE.0 >= CARD_MIN.0 && super::super::ASSIST_SIZE.1 >= CARD_MIN.1, "it opens at least that big");
        let areas = [(AREA, 2.0)];
        let short = WindowPlace { x: 100, y: 100, w: 320.0, h: 160.0 };
        assert_eq!(restored(short, &areas, true, CARD_MIN).map(|r| r.1), Some(CARD_MIN), "a card kept smaller opens at its least size");
    }

    #[test]
    fn only_the_captions_and_the_card_are_placed_freely() {
        assert!(is_free(OVERLAY) && is_free(ASSIST));
        assert!(!is_free(super::super::PILL) && !is_free(super::super::REVIEW) && !is_free(super::super::DICTATION), "the capsule is moved, never resized");
        assert_eq!(min_size(ASSIST), CARD_MIN);
        assert_eq!(min_size(OVERLAY), CAPTIONS_MIN);
    }

    #[test]
    fn a_dropped_dictation_capsule_stays_where_it_was_left() {
        use super::super::DICTATION;
        let kept = WindowPlace { x: 600, y: 32, w: 320.0, h: 52.0 };
        let settings = crate::settings::Settings { dictation_place: Some(kept), ..Default::default() };
        assert_eq!(saved(&settings, DICTATION), Some(kept), "kept where it was dropped, not relative to the pill");
        assert_eq!(saved(&crate::settings::Settings::default(), DICTATION), None, "none: beside the pill");
        let code = include_str!("place.rs");
        let keep = &code[code.find("pub fn keep<").unwrap()..];
        assert!(keep[..keep.find("\n}\n").unwrap()].contains("DICTATION => s.dictation_place = Some(place),"));
    }

    #[test]
    fn reset_position_touches_only_the_captions_the_card_and_the_dictation_capsule() {
        use super::super::{DICTATION, PILL, REVIEW};
        assert!(resets(OVERLAY) && resets(ASSIST) && resets(DICTATION));
        assert!(!resets(PILL) && !resets(REVIEW), "any other window is left as it is (it was sized as the card)");
        let code = include_str!("place.rs");
        let reset = &code[code.find("pub fn reset<").unwrap()..];
        let reset = &reset[..reset.find("\n}\n").unwrap()];
        assert!(reset.contains("if !resets(label) {\n        return;"), "{reset}");
        assert!(reset.contains("DICTATION => s.dictation_place = None,"), "{reset}");
        // The capsule is never resized: back beside the pill (its stack), or top-centre with no pill.
        let capsule = &reset[reset.find("if label == DICTATION {").expect("the capsule's own way")..];
        let capsule = &capsule[..capsule.find("return;").unwrap()];
        assert!(!capsule.contains("set_size") && capsule.contains("super::restack_later(app);") && capsule.contains("super::place_dictation_at(&window, None, settings.overlay_corner);"), "{capsule}");
        assert!(reset.find("if label == DICTATION {").unwrap() < reset.find("set_size").unwrap(), "{reset}");
    }
}
