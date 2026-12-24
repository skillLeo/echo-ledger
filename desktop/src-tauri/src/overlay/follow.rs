//! The Live Assist card's window follows its card (card v2): the page says how tall the card needs to be (what it draws,
//! its scroll areas' hidden part added and their empty room taken off), and the window takes that height, then the
//! windows around the pill are put in order as after any resize, kept clear of it. During a call it only grows, never
//! shrinks, so the chips and Help me now never move up under the pointer; between calls it follows the card both ways,
//! back to the size of what it shows. The height the person drags it to is the most it grows to (kept with its place,
//! `place`; else the card's own [`super::ASSIST_SIZE`], or [`SCREEN_ANSWER_MOST`] while screen help shows an answer), and
//! the size they let go of stays until the next call. ⋯ open is a need of its own: the window grows for it only while it
//! is open, and is back to the card's height when it closes. While they drag or resize it, the page's reports wait (it
//! fills the window then, so the resize shows).
//!
//! Its top stays as it grows, unless it sits over the pill in the pill's stack: then its bottom does (the stack puts it
//! there), and either way it stays wholly on its display.

use std::sync::Mutex;

use tauri::{AppHandle, Manager, Runtime};

use super::geometry::{WorkArea, clamp_into, grown_origin};
use super::place::{Edge, WindowPlace};
use super::stack::Frame;
use super::{ASSIST, ASSIST_SIZE};

/// Under this (logical px) a report says nothing: the page has not laid the card out yet.
pub const LEAST: f64 = 48.0;

/// The most the card's window grows to while screen help shows an answer, unless the person set its height (logical
/// px): the answer and its chips above the fold (its tallest, a change's steps in Urdu, needs 607).
pub const SCREEN_ANSWER_MOST: f64 = 620.0;

/// How tall the card's window is to be, from the page's reports (pure but for what it keeps between them).
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Follow {
    /// The call the reports are about (none: no call: an offer, a card that ended).
    session: Option<String>,
    /// The window is never lower than this until the call changes: its tallest in this call, or the height the person
    /// let go of.
    floor: f64,
}

impl Follow {
    pub const fn new() -> Self {
        Self { session: None, floor: 0.0 }
    }

    /// The window's height for a card that needs `needed` logical px in `session`'s call (none: no call), at most `most`:
    /// during a call never lower than it has been in it; with no call what the card needs (or the height the person let
    /// go of). ⋯ open (`menu`, what it needs) makes it taller while it is open and never raises the call's least height.
    /// None for a report that says nothing.
    pub fn height(&mut self, needed: f64, menu: Option<f64>, session: Option<&str>, most: f64) -> Option<f64> {
        if !needed.is_finite() || needed < LEAST || !most.is_finite() {
            return None;
        }
        if self.session.as_deref() != session {
            self.session = session.map(str::to_string);
            self.floor = 0.0;
        }
        let most = most.max(LEAST);
        let height = needed.ceil().min(most).max(self.floor.min(most));
        if session.is_some() {
            self.floor = height;
        }
        let menu = menu.filter(|m| m.is_finite()).map_or(0.0, |m| m.ceil().min(most));
        Some(height.max(menu))
    }

    /// The person let go of a resize that moved the card's top or bottom at `height`: it stays that tall until the call
    /// changes (it is the most it grows to from now on too, `place`).
    pub fn dragged(&mut self, height: f64) {
        self.floor = height;
    }
}

static FOLLOW: Mutex<Follow> = Mutex::new(Follow::new());

/// The most the card's window grows to (pure): the height the person dragged it to (kept with its place), else the card's
/// own, or [`SCREEN_ANSWER_MOST`] while screen help shows an answer (`screen_answer`); never taller than its display's
/// `room` (logical px).
pub fn most(kept: Option<WindowPlace>, room: f64, screen_answer: bool) -> f64 {
    kept.map_or(if screen_answer { SCREEN_ANSWER_MOST } else { ASSIST_SIZE.1 }, |p| p.h).min(room)
}

/// The height kept with the card's place (pure): what the person dragged it to from an edge that moves its top or bottom
/// (`now`); else (it was moved, or only widened) the one kept before, or the card's own. Its height on the screen follows
/// the card, so it is never what is kept.
pub fn kept_height(edge: Option<Edge>, now: f64, before: Option<WindowPlace>) -> f64 {
    match edge {
        Some(edge) if edge.sides().1 != 0 => now,
        _ => before.map_or(ASSIST_SIZE.1, |p| p.h),
    }
}

/// Where the window goes at its new height `h` (pure, in the units windows are placed in): its top stays, or its bottom
/// when it sits over the pill in the pill's stack (`up`), and it stays wholly on its display.
pub fn grown_frame(area: WorkArea, now: Frame, h: u32, up: bool) -> Frame {
    let at = grown_origin((now.x, now.y), now.h, h, up);
    let (x, y) = clamp_into(area, at, (now.w, h));
    Frame { x, y, w: now.w, h }
}

/// The person let go of a resize of the card from `edge` at `height` (logical px).
pub fn dragged(edge: Edge, height: f64) {
    if edge.sides().1 != 0 {
        FOLLOW.lock().unwrap_or_else(|p| p.into_inner()).dragged(height);
    }
}

/// The card's page says how tall its card needs to be: `needed` CSS px (and `menu`, ⋯ open) in a view `view` CSS px tall,
/// in `session`'s call (none: no call), screen help showing an answer or not (`screen_answer`). The window takes the
/// height [`Follow`] gives, at most [`most`], placed by [`grown_frame`]; then the windows around the pill are put in
/// order. Nothing while the person drags or resizes it. Call from an async command (it waits for the main thread).
pub fn card_needs<R: Runtime>(app: &AppHandle<R>, needed: f64, menu: Option<f64>, view: f64, session: Option<&str>, screen_answer: bool) {
    // Small by default (RD-1), the card has S, M, L or a dragged size, and its content scrolls inside.
    if super::drag::holds(ASSIST) || super::floating::on(ASSIST) || view.is_nan() || view <= 0.0 {
        return;
    }
    let Some(window) = app.get_webview_window(ASSIST) else { return };
    let (Ok(scale), Ok(inner)) = (window.scale_factor(), window.inner_size()) else { return };
    let (Some(((x, y), (w, h))), Some(desk)) = (super::frame_of(&window), super::Desk::read(&window)) else { return };
    let logical = (f64::from(inner.width) / scale, f64::from(inner.height) / scale);
    let unit = super::frame_scale(&window);
    let (area, _) = desk.holding((x + w as i32 / 2, y));
    let settings = app.try_state::<crate::AppState>().map(|s| s.settings()).unwrap_or_default();
    let most = most(super::place::saved(&settings, ASSIST), f64::from(area.h) / unit, screen_answer);
    // CSS px to the window's logical px (a web view zoomed with the text size draws fewer CSS px to a point).
    let wanted = needed * logical.1 / view;
    let menu = menu.map(|m| m * logical.1 / view);
    let Some(height) = FOLLOW.lock().unwrap_or_else(|p| p.into_inner()).height(wanted, menu, session, most) else { return };
    if (height - logical.1).abs() <= 1.0 {
        return;
    }
    let now = Frame { x, y, w, h };
    // Over the pill in its stack: the stack keeps its bottom by the pill, so it grows upwards there.
    let placed = super::place::saved(&settings, ASSIST).is_some();
    let up = !placed && super::hub_now(app).is_some_and(|(hub, _, _)| now.bottom() <= hub.pill.y);
    let frame = grown_frame(area, now, (height * unit).round() as u32, up);
    super::set_frame(&window, (frame.x, frame.y), (logical.0, height), None);
    // Taller or back to its size: the windows attached to the pill keep clear of it (PILL-06).
    super::restack_later(app);
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::overlay::geometry::PillSide;
    use crate::overlay::stack::{Hub, Item, stack};

    const AREA: WorkArea = WorkArea { x: 0, y: 25, w: 1440, h: 875 };

    #[test]
    fn during_a_call_the_window_only_grows_and_between_calls_it_follows_the_card() {
        let mut follow = Follow::new();
        let call = Some("as-1");
        assert_eq!(follow.height(180.0, None, call, 360.0), Some(180.0), "Starting…: as tall as the card");
        assert_eq!(follow.height(262.4, None, call, 360.0), Some(263.0), "an answer: taller");
        assert_eq!(follow.height(200.0, None, call, 360.0), Some(263.0), "a shorter one: never shorter, the chips stay put");
        assert_eq!(follow.height(900.0, None, call, 360.0), Some(360.0), "never past the most");
        assert_eq!(follow.height(150.0, None, None, 360.0), Some(150.0), "the call ended: back to what it shows");
        assert_eq!(follow.height(120.0, None, None, 360.0), Some(120.0), "and it follows it both ways");
        assert_eq!(follow.height(170.0, None, Some("as-2"), 360.0), Some(170.0), "the next call starts from its own card");
        assert_eq!(follow.height(160.0, None, Some("as-2"), 360.0), Some(170.0));
        // A report that says nothing changes nothing.
        assert_eq!(follow.height(f64::NAN, None, Some("as-2"), 360.0), None);
        assert_eq!(follow.height(10.0, None, Some("as-2"), 360.0), None, "not laid out yet");
        assert_eq!(follow.height(160.0, None, Some("as-2"), 360.0), Some(170.0));
    }

    #[test]
    fn the_height_the_person_drags_it_to_is_the_most_it_grows_to() {
        let kept = |h: f64| Some(WindowPlace { x: 10, y: 40, w: 560.0, h });
        assert_eq!(most(None, 875.0, false), ASSIST_SIZE.1, "never dragged: the card's own size");
        assert_eq!(most(kept(300.0), 875.0, false), 300.0);
        assert_eq!(most(kept(700.0), 875.0, false), 700.0, "taller when they made it taller");
        assert_eq!(most(kept(1_200.0), 875.0, false), 875.0, "never past its display");
        let mut follow = Follow::new();
        assert_eq!(follow.height(500.0, None, Some("as-1"), most(kept(300.0), 875.0, false)), Some(300.0));
        // Let go of a pull at 420 during the call: it stays that tall, whatever the card needs, up to that.
        follow.dragged(420.0);
        assert_eq!(follow.height(200.0, None, Some("as-1"), most(kept(420.0), 875.0, false)), Some(420.0));
        assert_eq!(follow.height(900.0, None, Some("as-1"), most(kept(420.0), 875.0, false)), Some(420.0));
        // Dragged smaller than it had grown: the person's height wins.
        follow.dragged(250.0);
        assert_eq!(follow.height(400.0, None, Some("as-1"), most(kept(250.0), 875.0, false)), Some(250.0));
        // Between calls the height let go of stays too, until a call starts.
        let mut idle = Follow::new();
        idle.dragged(400.0);
        assert_eq!(idle.height(150.0, None, None, 400.0), Some(400.0));
        assert_eq!(idle.height(150.0, None, Some("as-3"), 400.0), Some(150.0));
    }

    #[test]
    fn menu_open_grows_the_window_only_while_it_is_open_and_never_raises_the_call_s_least_height() {
        let mut follow = Follow::new();
        let call = Some("as-1");
        assert_eq!(follow.height(200.0, None, call, 440.0), Some(200.0), "a short card");
        assert_eq!(follow.height(200.0, Some(392.4), call, 440.0), Some(393.0), "⋯ open: as tall as it needs");
        assert_eq!(follow.height(200.0, Some(900.0), call, 440.0), Some(440.0), "never past the most");
        assert_eq!(follow.height(200.0, None, call, 440.0), Some(200.0), "⋯ closed: back to the card's height, no empty band");
        // The card grows meanwhile: that is the call's least height; ⋯ adds nothing to it.
        assert_eq!(follow.height(260.0, Some(392.0), call, 440.0), Some(392.0));
        assert_eq!(follow.height(230.0, None, call, 440.0), Some(260.0));
        assert_eq!(follow.height(260.0, Some(f64::NAN), call, 440.0), Some(260.0), "a menu report that says nothing");
        // Between calls the same.
        assert_eq!(follow.height(150.0, Some(380.0), None, 440.0), Some(380.0));
        assert_eq!(follow.height(150.0, None, None, 440.0), Some(150.0));
    }

    #[test]
    fn while_screen_help_shows_an_answer_the_window_may_grow_taller_unless_the_person_set_its_height() {
        let kept = |h: f64| Some(WindowPlace { x: 10, y: 40, w: 560.0, h });
        assert_eq!(most(None, 875.0, true), SCREEN_ANSWER_MOST);
        assert!(SCREEN_ANSWER_MOST > ASSIST_SIZE.1);
        assert_eq!(most(None, 500.0, true), 500.0, "never past its display");
        assert_eq!(most(kept(420.0), 875.0, true), 420.0, "the height they dragged it to wins");
        let mut follow = Follow::new();
        assert_eq!(follow.height(547.0, None, Some("as-1"), most(None, 875.0, true)), Some(547.0), "the answer and its chips whole");
        assert_eq!(follow.height(547.0, None, Some("as-1"), most(None, 875.0, false)), Some(360.0));
    }

    #[test]
    fn only_a_pull_on_its_top_or_bottom_keeps_a_new_height() {
        let before = Some(WindowPlace { x: 10, y: 40, w: 560.0, h: 420.0 });
        assert_eq!(kept_height(Some(Edge::S), 300.0, before), 300.0);
        assert_eq!(kept_height(Some(Edge::Nw), 500.0, before), 500.0);
        assert_eq!(kept_height(Some(Edge::E), 230.0, before), 420.0, "widened: its height on the screen is the card's, never kept");
        assert_eq!(kept_height(None, 230.0, before), 420.0, "moved");
        assert_eq!(kept_height(None, 230.0, None), ASSIST_SIZE.1);
    }

    #[test]
    fn it_grows_from_its_top_or_over_the_pill_from_its_bottom_and_stays_on_its_display() {
        let card = Frame { x: 400, y: 100, w: 560, h: 200 };
        assert_eq!(grown_frame(AREA, card, 300, false), Frame { h: 300, ..card }, "its top stays");
        assert_eq!(grown_frame(AREA, card, 150, false), Frame { h: 150, ..card }, "between calls back to its card");
        let over = Frame { x: 400, y: 600, w: 560, h: 200 };
        assert_eq!(grown_frame(AREA, over, 300, true), Frame { y: 500, h: 300, ..over }, "over the pill its bottom stays");
        let low = Frame { x: 400, y: 700, w: 560, h: 150 };
        assert_eq!(grown_frame(AREA, low, 300, false), Frame { y: 600, h: 300, ..low }, "moved up only as far as the display's bottom");
    }

    #[test]
    fn the_windows_around_the_pill_keep_clear_of_the_grown_card() {
        let pill = Frame { x: 600, y: 40, w: 240, h: 48 };
        let hub = Hub { pill, side: PillSide::Centre, up: false };
        let captions = Item { size: (460, 146), offset: None };
        for card_h in [200, 360, 520] {
            let card = Item { size: (560, card_h), offset: None };
            let placed = stack(AREA, hub, &[], &[captions, card], 8, false);
            let frames: Vec<Frame> = placed.iter().zip([captions, card]).map(|(p, i)| Frame::new(p.at, i.size)).collect();
            assert!(placed.iter().all(|p| p.free), "{card_h}: {placed:?}");
            assert!(!frames[0].overlaps(&frames[1]) && frames.iter().all(|f| !f.overlaps(&pill)), "{card_h}: {frames:?}");
        }
        // Placed by the person and grown: the stack goes around it.
        let card = Frame { x: 560, y: 96, w: 560, h: 420 };
        let placed = stack(AREA, hub, &[card], &[captions], 8, false);
        assert!(!Frame::new(placed[0].at, captions.size).overlaps(&card), "{placed:?}");
    }

    #[test]
    fn a_report_waits_while_the_person_drags_and_every_change_puts_the_stack_in_order() {
        let code = include_str!("follow.rs");
        let body = &code[code.find("pub fn card_needs<").unwrap()..];
        let body = &body[..body.find("\n}\n").unwrap()];
        assert!(body.contains("if super::drag::holds(ASSIST)"), "{body}");
        let set = body.find("super::set_frame(&window").unwrap();
        assert!(body[set..].contains("super::restack_later(app);"), "a restack after the window changed size");
        let place = include_str!("place.rs");
        assert!(place.contains("super::follow::dragged(edge, f64::from(last.h) / unit);"), "a pull let go of is kept for the call");
        assert!(place.contains("keep(app, label, None);\n}"), "a move keeps the height the person dragged to");
        assert!(place.contains("keep(&app, label, Some(edge));"), "a pull keeps it from its edge");
    }
}
