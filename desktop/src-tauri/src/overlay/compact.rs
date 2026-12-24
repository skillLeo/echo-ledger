//! The in-call windows small by default (RD-1, flag `ui_compact_floating`): the captions window and the Call Assistant
//! card each come in three sizes, S, M and L, and grow only when the person asks. This is the core's copy of the
//! numbers and rules in desktop/src/v2/floating/compactFloating.ts, so the pages that draw the windows and the core
//! that sizes and places them agree; tests/compact_floating.rs reads that file and checks every number here matches.
//!
//! Pure, in CSS px (logical px: a Mac's points, Windows' physical px divided by the display's scale). A rect's x and y
//! are its body's top-left corner on the screen; the body is what people see, the window around it also holds the
//! toolbar tab above it and transparent room for its shadow ([`window_at`]).

use serde::{Deserialize, Serialize};

use super::geometry::{DISPLAYS_REMEMBERED, WorkArea};

/// The two windows that come in sizes.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum FloatKind {
    Captions,
    Assist,
}

impl FloatKind {
    /// The kind of the window with `label` (the captions are the `overlay` window); none for any other window.
    pub fn of_window(label: &str) -> Option<Self> {
        match label {
            super::OVERLAY => Some(Self::Captions),
            super::ASSIST => Some(Self::Assist),
            _ => None,
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize, Deserialize)]
pub enum FloatSize {
    S,
    M,
    L,
}

pub const FLOAT_SIZES: [FloatSize; 3] = [FloatSize::S, FloatSize::M, FloatSize::L];

/// A width and a height (the TS `Box`).
#[derive(Clone, Copy, Debug, PartialEq, Serialize, Deserialize)]
pub struct BoxSize {
    pub width: f64,
    pub height: f64,
}

#[derive(Clone, Copy, Debug, PartialEq, Serialize, Deserialize)]
pub struct Rect {
    pub x: f64,
    pub y: f64,
    pub width: f64,
    pub height: f64,
}

impl Rect {
    pub fn at(x: f64, y: f64, size: BoxSize) -> Self {
        Self { x, y, width: size.width, height: size.height }
    }

    pub fn size(&self) -> BoxSize {
        BoxSize { width: self.width, height: self.height }
    }

    fn right(&self) -> f64 {
        self.x + self.width
    }

    fn bottom(&self) -> f64 {
        self.y + self.height
    }
}

const fn sized(width: f64, height: f64) -> BoxSize {
    BoxSize { width, height }
}

/// The body of each window at S, M and L (`FLOAT_BOX`).
pub const CAPTIONS_BOX: [BoxSize; 3] = [sized(420.0, 76.0), sized(520.0, 120.0), sized(640.0, 260.0)];
pub const ASSIST_BOX: [BoxSize; 3] = [sized(320.0, 120.0), sized(380.0, 260.0), sized(440.0, 440.0)];
/// Urdu captions' height at S and M, tall enough for whole Nastaliq lines; the width stays, L is unchanged.
pub const URDU_CAPTIONS_HEIGHT: [f64; 2] = [92.0, 128.0];
/// The toolbar tab above each body, and the room between it and the body.
pub const TAB_HEIGHT: f64 = 26.0;
pub const TAB_GAP: f64 = 6.0;
/// How far the windows keep from the screen's edges, how close a drop snaps to that line, and the room between them.
pub const EDGE_MARGIN: f64 = 24.0;
pub const SNAP_DISTANCE: f64 = 16.0;
pub const STACK_GAP: f64 = 18.0;
/// The recording pill at rest, and its width with its buttons shown (the height never changes).
pub const PILL_REST: BoxSize = sized(168.0, 36.0);
pub const PILL_OPEN_WIDTH: f64 = 240.0;

/// The transparent room in the captions' and the card's windows for the body's shadow (0 12 32): each side, below.
pub const SHADOW_SIDE: f64 = 24.0;
pub const SHADOW_BELOW: f64 = 40.0;
/// The pill window's room for its shadow (0 8 24): each side, above and below.
pub const PILL_SHADOW_SIDE: f64 = 24.0;
pub const PILL_SHADOW_ABOVE: f64 = 16.0;
pub const PILL_SHADOW_BELOW: f64 = 32.0;

fn index(size: FloatSize) -> usize {
    match size {
        FloatSize::S => 0,
        FloatSize::M => 1,
        FloatSize::L => 2,
    }
}

/// JavaScript's `Math.round` (halves up), so a box the page and the core round agrees to the pixel.
fn js_round(v: f64) -> f64 {
    (v + 0.5).floor()
}

/// The TS `clamp`: `lo` wins when the range is empty.
fn clamp(v: f64, lo: f64, hi: f64) -> f64 {
    v.max(lo).min(lo.max(hi))
}

/// The body at a size, in the window's language (`floatBox`).
pub fn float_box(kind: FloatKind, size: FloatSize, urdu: bool) -> BoxSize {
    match kind {
        FloatKind::Captions if urdu && size != FloatSize::L => sized(CAPTIONS_BOX[index(size)].width, URDU_CAPTIONS_HEIGHT[index(size)]),
        FloatKind::Captions => CAPTIONS_BOX[index(size)],
        FloatKind::Assist => ASSIST_BOX[index(size)],
    }
}

/// The size a body has, or none when a dragged corner gave it a size of its own (`sizeOf`).
pub fn size_of(kind: FloatKind, body: BoxSize, urdu: bool) -> Option<FloatSize> {
    FLOAT_SIZES.into_iter().find(|s| {
        let b = float_box(kind, *s, urdu);
        b.width == js_round(body.width) && b.height == js_round(body.height)
    })
}

/// A double-click switches between S and M; from L or a dragged size it goes back to S (`toggledSize`).
pub fn toggled_size(size: Option<FloatSize>) -> FloatSize {
    if size == Some(FloatSize::S) { FloatSize::M } else { FloatSize::S }
}

/// The size a call-only shortcut's digit picks: 1, 2, 3 for S, M, L (`sizeForKey`).
pub fn size_for_key(key: &str) -> Option<FloatSize> {
    match key {
        "1" => Some(FloatSize::S),
        "2" => Some(FloatSize::M),
        "3" => Some(FloatSize::L),
        _ => None,
    }
}

/// The captions' and the card's places when a display has none saved.
#[derive(Clone, Copy, Debug, PartialEq)]
pub struct Places {
    pub captions: Rect,
    pub assist: Rect,
}

/// Where the two windows start on a display: top right, captions first, the card under them; with no room under them
/// (a short screen, both at L) the card goes to their left at the same height (`defaultPlaces`).
pub fn default_places(work: Rect, captions: BoxSize, assist: BoxSize) -> Places {
    let top = work.y + EDGE_MARGIN + TAB_HEIGHT + TAB_GAP;
    let c = Rect::at(work.right() - EDGE_MARGIN - captions.width, top, captions);
    let below = c.bottom() + STACK_GAP + TAB_HEIGHT + TAB_GAP;
    if below + assist.height <= work.bottom() - EDGE_MARGIN {
        return Places { captions: c, assist: Rect::at(work.right() - EDGE_MARGIN - assist.width, below, assist) };
    }
    let beside = c.x - STACK_GAP - assist.width;
    Places { captions: c, assist: Rect::at((work.x + EDGE_MARGIN).max(beside), top, assist) }
}

/// A dropped window: kept on the display, and each edge within [`SNAP_DISTANCE`] of the margin line (or closer to the
/// screen's edge than the margin) goes onto it; near a corner both do. The tab counts at the top, so it never goes
/// under the menu bar (`snapped`).
pub fn snapped(body: Rect, work: Rect) -> Rect {
    let reach = EDGE_MARGIN + SNAP_DISTANCE;
    let tab = TAB_HEIGHT + TAB_GAP;
    let mut x = clamp(body.x, work.x, work.right() - body.width);
    let mut y = clamp(body.y, work.y + tab, work.bottom() - body.height);
    if x - work.x <= reach {
        x = work.x + EDGE_MARGIN;
    } else if work.right() - (x + body.width) <= reach {
        x = work.right() - EDGE_MARGIN - body.width;
    }
    if y - tab - work.y <= reach {
        y = work.y + EDGE_MARGIN + tab;
    } else if work.bottom() - (y + body.height) <= reach {
        y = work.bottom() - EDGE_MARGIN - body.height;
    }
    Rect { x, y, width: body.width, height: body.height }
}

/// The window at a new size, grown from the corner it sits nearest to (top right grows left and down), then kept on
/// the display (`resized`).
pub fn resized(body: Rect, next: BoxSize, work: Rect) -> Rect {
    let keep_right = body.x + body.width / 2.0 > work.x + work.width / 2.0;
    let keep_bottom = body.y + body.height / 2.0 > work.y + work.height / 2.0;
    let x = if keep_right { body.right() - next.width } else { body.x };
    let y = if keep_bottom { body.bottom() - next.height } else { body.y };
    let tab = TAB_HEIGHT + TAB_GAP;
    Rect {
        x: clamp(x, work.x, work.right() - next.width),
        y: clamp(y, work.y + tab, work.bottom() - next.height),
        width: next.width,
        height: next.height,
    }
}

/// A body kept on the display as it is, its tab under the top (a saved place on a display whose work area moved).
pub fn kept_on(body: Rect, work: Rect) -> Rect {
    resized(body, body.size(), work)
}

/// A corner dragged: any size from S (in the window's language) up to the display less its margins (`draggedBox`).
pub fn dragged_box(kind: FloatKind, want: BoxSize, work: Rect, urdu: bool) -> BoxSize {
    let least = float_box(kind, FloatSize::S, urdu);
    let most = sized(work.width - 2.0 * EDGE_MARGIN, work.height - 2.0 * EDGE_MARGIN - TAB_HEIGHT - TAB_GAP);
    sized(js_round(clamp(want.width, least.width, most.width)), js_round(clamp(want.height, least.height, most.height)))
}

/// The captions' or the card's window for a body of `body`: the tab strip above it, shadow room each side and below.
pub fn window_size(body: BoxSize) -> BoxSize {
    sized(body.width + 2.0 * SHADOW_SIDE, TAB_HEIGHT + TAB_GAP + body.height + SHADOW_BELOW)
}

/// The window's frame for a body on screen: the body sits at ([`SHADOW_SIDE`], tab) inside it.
pub fn window_at(body: Rect) -> Rect {
    Rect::at(body.x - SHADOW_SIDE, body.y - TAB_HEIGHT - TAB_GAP, window_size(body.size()))
}

/// The body inside a window's frame ([`window_at`] the other way round).
pub fn body_in(window: Rect) -> Rect {
    let height = window.height - TAB_HEIGHT - TAB_GAP - SHADOW_BELOW;
    Rect { x: window.x + SHADOW_SIDE, y: window.y + TAB_HEIGHT + TAB_GAP, width: window.width - 2.0 * SHADOW_SIDE, height }
}

/// The pill's window: wide enough for the open pill, so hover never resizes it (the menu and the warning row add to
/// its height as they do today).
pub fn pill_window() -> BoxSize {
    sized(PILL_OPEN_WIDTH + 2.0 * PILL_SHADOW_SIDE, PILL_SHADOW_ABOVE + PILL_REST.height + PILL_SHADOW_BELOW)
}

/// A window's place and size on one display, known by the display's usable area as the pill's is.
#[derive(Clone, Copy, Debug, PartialEq, Serialize, Deserialize)]
pub struct FloatSpot {
    pub display: [i64; 4],
    pub body: Rect,
    /// S, M or L; none for a size a dragged corner gave it.
    pub size: Option<FloatSize>,
}

/// The key a display is remembered by: its usable area, as the pill's places use.
pub fn display_key(area: WorkArea) -> [i64; 4] {
    [i64::from(area.x), i64::from(area.y), i64::from(area.w), i64::from(area.h)]
}

/// The list with the window's place on `display` now `body` at `size`: one per display, the newest first, at most
/// [`DISPLAYS_REMEMBERED`].
pub fn remember(list: &[FloatSpot], display: [i64; 4], body: Rect, size: Option<FloatSize>) -> Vec<FloatSpot> {
    std::iter::once(FloatSpot { display, body, size })
        .chain(list.iter().copied().filter(|s| s.display != display))
        .take(DISPLAYS_REMEMBERED)
        .collect()
}

/// Where the window was left on `display`, kept on its work area `work`; none for a display it never was on (the
/// default places then).
pub fn spot_on(list: &[FloatSpot], display: [i64; 4], work: Rect) -> Option<FloatSpot> {
    list.iter().find(|s| s.display == display).map(|s| FloatSpot { body: kept_on(s.body, work), ..*s })
}

/// Where the captions and the card were left on each display (Settings' `floatingPlaces`), each list as [`remember`]
/// keeps it. A body is in the display's own CSS px, from its usable area's top-left corner ([`local_work`]), so a
/// display that moved in the arrangement keeps the places on it.
#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
#[serde(default)]
pub struct FloatPlaces {
    pub captions: Vec<FloatSpot>,
    pub assist: Vec<FloatSpot>,
}

impl FloatPlaces {
    pub fn of(&self, kind: FloatKind) -> &[FloatSpot] {
        match kind {
            FloatKind::Captions => &self.captions,
            FloatKind::Assist => &self.assist,
        }
    }

    pub fn of_mut(&mut self, kind: FloatKind) -> &mut Vec<FloatSpot> {
        match kind {
            FloatKind::Captions => &mut self.captions,
            FloatKind::Assist => &mut self.assist,
        }
    }
}

/// A display's usable area in its own CSS px, from its top-left corner: what the places on it are worked out in.
/// `unit`: the screen units in one CSS px there (1 on a Mac, whose screens are in points; the display's scale on Windows).
pub fn local_work(area: WorkArea, unit: f64) -> Rect {
    Rect { x: 0.0, y: 0.0, width: f64::from(area.w) / unit, height: f64::from(area.h) / unit }
}

/// The window's frame for `body` on the display `area` ([`local_work`]'s px): its top-left in screen units and its size
/// in CSS px.
pub fn frame_on(body: Rect, area: WorkArea, unit: f64) -> ((i32, i32), (f64, f64)) {
    let window = window_at(body);
    let at = |start: i32, v: f64| start + (v * unit).round() as i32;
    ((at(area.x, window.x), at(area.y, window.y)), (window.width, window.height))
}

/// The body of a window whose frame is at `at` with `size`, both in screen units, on the display `area` ([`frame_on`]
/// the other way round).
pub fn body_on(at: (i32, i32), size: (u32, u32), area: WorkArea, unit: f64) -> Rect {
    let window = Rect {
        x: f64::from(at.0 - area.x) / unit,
        y: f64::from(at.1 - area.y) / unit,
        width: f64::from(size.0) / unit,
        height: f64::from(size.1) / unit,
    };
    body_in(window)
}

/// Where a window opens on a display, and at which size: where it was left there (an S, M or L at that size in the
/// window's language now, grown from its corner; a dragged size kept within its limits), else the default places at S
/// ([`default_places`]; the card under where the captions open). `urdu`: whether each window's text is Urdu (the Urdu
/// captions are taller), the captions' first.
pub fn opening(kind: FloatKind, places: &FloatPlaces, display: [i64; 4], work: Rect, urdu: (bool, bool)) -> FloatSpot {
    let language = |k: FloatKind| if k == FloatKind::Captions { urdu.0 } else { urdu.1 };
    let at_size = |k: FloatKind, spot: FloatSpot| -> Rect {
        let size = match spot.size {
            Some(size) => float_box(k, size, language(k)),
            None => dragged_box(k, spot.body.size(), work, language(k)),
        };
        resized(spot.body, size, work)
    };
    if let Some(spot) = spot_on(places.of(kind), display, work) {
        return FloatSpot { body: at_size(kind, spot), ..spot };
    }
    let captions = spot_on(places.of(FloatKind::Captions), display, work)
        .map_or_else(|| float_box(FloatKind::Captions, FloatSize::S, urdu.0), |spot| at_size(FloatKind::Captions, spot).size());
    let defaults = default_places(work, captions, float_box(FloatKind::Assist, FloatSize::S, urdu.1));
    let body = match kind {
        FloatKind::Captions => defaults.captions,
        FloatKind::Assist => defaults.assist,
    };
    FloatSpot { display, body, size: Some(FloatSize::S) }
}

/// A body after its corner was let go: within the limits ([`dragged_box`]) and on the display, with the size it now
/// matches (none for a size of its own).
pub fn let_go(kind: FloatKind, body: Rect, work: Rect, urdu: bool) -> (Rect, Option<FloatSize>) {
    let size = dragged_box(kind, body.size(), work, urdu);
    (kept_on(Rect::at(body.x, body.y, size), work), size_of(kind, size, urdu))
}
