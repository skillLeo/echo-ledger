//! The recording pill's material (PILL-07, docs/v2/pill.md). On a Mac the pill and its menus sit on the HUD material:
//! one `NSVisualEffectView` (material `hudWindow`, blending behind the window, always active) under the page for each
//! shape the page names, masked to that shape's rounded rectangle. The window itself stays transparent: it is bigger
//! than the pill while a menu or a notice shows, and only the named shapes get the material. With Reduce transparency
//! on, anywhere but a Mac, or for any window but the pill's (and the captions' and the card's small by default, RD-1),
//! the answer is "solid" and the page draws its own dark surface.
//! The views keep their distance from the edge the pill sits against (the window's top, or its bottom when the pill
//! opens upwards) while the window grows for a menu and shrinks back; they go when the pill hides ([`clear`]) and with the window when it closes. Turning Reduce transparency on or off tells the page
//! ([`CHANGED`]), which asks again.
//!
//! APIs checked against objc2-app-kit 0.3.2 (`NSVisualEffectView`, `NSImage::imageWithSize_flipped_drawingHandler`,
//! `NSView::setAutoresizingMask`, `NSWorkspace::accessibilityDisplayShouldReduceTransparency`,
//! `NSWorkspaceAccessibilityDisplayOptionsDidChangeNotification`).

use serde::Deserialize;

/// A shape the page wants on the material, in its CSS pixels from the viewport's top-left corner.
#[derive(Clone, Copy, Debug, Deserialize, PartialEq)]
pub struct Shape {
    pub x: f64,
    pub y: f64,
    pub width: f64,
    pub height: f64,
    pub radius: f64,
}

/// A shape in the content view's points (pure): `viewport` is the page's size in CSS pixels, `bounds` the content
/// view's size in points (they differ while the page is zoomed for the system's text size), `flipped` whether the
/// view counts y from the top, `up` whether the pill opens upwards. One scale, from the widths, for both directions: the
/// window's height can change between the page's measure and this (a menu opening or closing), its width never does;
/// and a shape is measured from the edge the window keeps (its top, or its bottom when the pill opens upwards), so a
/// window that grew or shrank meanwhile leaves it where the page drew it. Returns x, y, width, height and the corner
/// radius; a shape off the view or with no size gives `None`.
pub fn to_points(shape: Shape, viewport: (f64, f64), bounds: (f64, f64), flipped: bool, up: bool) -> Option<(f64, f64, f64, f64, f64)> {
    if viewport.0 <= 0.0 || viewport.1 <= 0.0 || shape.width <= 0.0 || shape.height <= 0.0 {
        return None;
    }
    let scale = bounds.0 / viewport.0;
    let (w, h) = (shape.width * scale, shape.height * scale);
    let x = shape.x * scale;
    let y = if up {
        let from_bottom = (viewport.1 - shape.y - shape.height) * scale;
        if flipped { bounds.1 - from_bottom - h } else { from_bottom }
    } else {
        let top = shape.y * scale;
        if flipped { top } else { bounds.1 - top - h }
    };
    if x + w <= 0.0 || y + h <= 0.0 || x >= bounds.0 || y >= bounds.1 {
        return None;
    }
    // Never more than half the shorter side: a fully round pill, never a lens.
    let radius = (shape.radius * scale).clamp(0.0, w.min(h) / 2.0);
    Some((x, y, w, h, radius))
}

/// Which of an effect view's margins stretches while the window grows or shrinks (pure): the one away from the edge the
/// window keeps. Opening downwards the window keeps its top; opening upwards (a pill low on the screen) its bottom. A
/// view that isn't flipped counts y from the bottom, so its top is the high-y side; a flipped view the other way round.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Stretch {
    /// The margin at the low y (`NSViewMinYMargin`).
    LowY,
    /// The margin at the high y (`NSViewMaxYMargin`).
    HighY,
}

pub fn stretching(up: bool, flipped: bool) -> Stretch {
    if up != flipped { Stretch::HighY } else { Stretch::LowY }
}

/// What the page should draw: `hud` (the material is under the named shapes) or `solid` (draw the dark surface).
pub const HUD: &str = "hud";
pub const SOLID: &str = "solid";
/// Sent to the pill's page when Reduce transparency is turned on or off: it sends its shapes again.
pub const CHANGED: &str = "pill:material";

/// The windows that get the material: the pill's, and the captions and the card small by default (RD-1, `floating`).
pub fn takes_material(label: &str) -> bool {
    label == super::PILL || super::floating::on(label)
}

/// Puts the material under `shapes` (none removes it) and says what the page should draw. Only the pill's window gets
/// it, and the captions' and the card's small by default ([`takes_material`]); any other window is told `solid`.
pub async fn apply(window: &tauri::WebviewWindow, shapes: Vec<Shape>, viewport: (f64, f64)) -> &'static str {
    if !takes_material(window.label()) {
        return SOLID;
    }
    #[cfg(target_os = "macos")]
    {
        mac::apply(window, shapes, viewport).await
    }
    #[cfg(not(target_os = "macos"))]
    {
        let _ = (shapes, viewport);
        SOLID
    }
}

/// The window `label` went (`WindowEvent::Destroyed`): its material views go with it, on the main thread where they live.
pub fn forget(app: &tauri::AppHandle, label: &str) {
    #[cfg(target_os = "macos")]
    {
        let label = label.to_owned();
        let _ = app.run_on_main_thread(move || mac::forget(&label));
    }
    #[cfg(not(target_os = "macos"))]
    let _ = (app, label);
}

/// The pill went off the screen (`set_pill_visible(false)`): its material views go at once, whatever its page still
/// names, so no material stays up in the window kept for `HIDE_GRACE`. Its page is then told to send its shapes again
/// ([`CHANGED`]), so a pill shown again meanwhile gets them back; an empty page sends none.
pub fn clear(app: &tauri::AppHandle) {
    #[cfg(target_os = "macos")]
    {
        use tauri::Emitter;
        let on_main = app.clone();
        let _ = app.run_on_main_thread(move || {
            mac::forget(super::PILL);
            let _ = on_main.emit_to(super::PILL, CHANGED, ());
        });
    }
    #[cfg(not(target_os = "macos"))]
    let _ = app;
}

/// The same for the captions or the card small by default (`label`) as they hide: their views go at once, and their page
/// is told to send its shapes again, so a window shown again meanwhile gets them back.
pub fn clear_window(app: &tauri::AppHandle, label: &str) {
    #[cfg(target_os = "macos")]
    {
        use tauri::Emitter;
        let (on_main, label) = (app.clone(), label.to_owned());
        let _ = app.run_on_main_thread(move || {
            mac::forget(&label);
            let _ = on_main.emit_to(label.as_str(), CHANGED, ());
        });
    }
    #[cfg(not(target_os = "macos"))]
    let _ = (app, label);
}

#[cfg(target_os = "macos")]
mod mac {
    use std::cell::{Cell, RefCell};
    use std::collections::HashMap;
    use std::ptr::NonNull;
    use std::time::Duration;

    use block2::RcBlock;
    use objc2::rc::Retained;
    use objc2::runtime::Bool;
    use objc2::MainThreadMarker;
    use objc2_app_kit::{
        NSAutoresizingMaskOptions, NSBezierPath, NSColor, NSImage, NSImageResizingMode, NSView, NSVisualEffectBlendingMode,
        NSVisualEffectMaterial, NSVisualEffectState, NSVisualEffectView, NSWindow, NSWindowOrderingMode, NSWorkspace,
        NSWorkspaceAccessibilityDisplayOptionsDidChangeNotification,
    };
    use objc2_foundation::{NSEdgeInsets, NSNotification, NSOperationQueue, NSPoint, NSRect, NSSize};
    use tauri::{AppHandle, Emitter, Manager, WebviewWindow};

    use super::{CHANGED, HUD, SOLID, Shape, Stretch, stretching, to_points};
    use crate::overlay::{ASSIST, OVERLAY, PILL, latched_anchor};

    thread_local! {
        /// Per window label: the effect views made for it, reused shape by shape. Main thread only.
        static VIEWS: RefCell<HashMap<String, Vec<Retained<NSVisualEffectView>>>> = RefCell::new(HashMap::new());
        /// Whether Reduce transparency is watched yet (once a run).
        static WATCHING: Cell<bool> = const { Cell::new(false) };
    }

    /// A black rounded rectangle that stretches from its middle: the effect view's mask at any width.
    fn mask(radius: f64) -> Retained<NSImage> {
        let side = radius * 2.0 + 1.0;
        let draw = RcBlock::new(move |rect: NSRect| -> Bool {
            NSColor::blackColor().set();
            NSBezierPath::bezierPathWithRoundedRect_xRadius_yRadius(rect, radius, radius).fill();
            Bool::YES
        });
        let image = NSImage::imageWithSize_flipped_drawingHandler(NSSize::new(side, side), false, &draw);
        image.setCapInsets(NSEdgeInsets { top: radius, left: radius, bottom: radius, right: radius });
        image.setResizingMode(NSImageResizingMode::Stretch);
        image
    }

    fn effect_view(mtm: MainThreadMarker) -> Retained<NSVisualEffectView> {
        let view = NSVisualEffectView::new(mtm);
        view.setMaterial(NSVisualEffectMaterial::HUDWindow);
        view.setBlendingMode(NSVisualEffectBlendingMode::BehindWindow);
        // A non-activating panel is never key: "follows window" would show the grey inactive look.
        view.setState(NSVisualEffectState::Active);
        view
    }

    fn sync(mtm: MainThreadMarker, ns_window: &NSWindow, label: &str, shapes: &[Shape], viewport: (f64, f64)) -> &'static str {
        let reduce = NSWorkspace::sharedWorkspace().accessibilityDisplayShouldReduceTransparency();
        let Some(content) = ns_window.contentView() else { return SOLID };
        let bounds = content.bounds().size;
        let flipped = content.isFlipped();
        // The window grows away from the edge the pill sits against: the views keep their distance from that edge.
        let up = label == PILL && latched_anchor().is_some_and(|a| a.up);
        let stretch = match stretching(up, flipped) {
            Stretch::LowY => NSAutoresizingMaskOptions::ViewMinYMargin,
            Stretch::HighY => NSAutoresizingMaskOptions::ViewMaxYMargin,
        };
        let placed: Vec<_> = if reduce {
            Vec::new()
        } else {
            shapes.iter().filter_map(|s| to_points(*s, viewport, (bounds.width, bounds.height), flipped, up)).collect()
        };
        VIEWS.with(|views| {
            let mut views = views.borrow_mut();
            let list = views.entry(label.to_owned()).or_default();
            while list.len() > placed.len() {
                if let Some(view) = list.pop() {
                    view.removeFromSuperview();
                }
            }
            for (i, (x, y, w, h, r)) in placed.iter().copied().enumerate() {
                if i == list.len() {
                    list.push(effect_view(mtm));
                }
                let view = &list[i];
                // Under every other subview, so the page draws on top of the material; a view left in a content view
                // that has since gone (the window built again) moves to this one.
                // SAFETY: the view is ours and alive; asked on the main thread.
                let parent = unsafe { view.superview() };
                if !parent.is_some_and(|parent| std::ptr::eq(&*parent, &*content)) {
                    view.removeFromSuperview();
                    content.addSubview_positioned_relativeTo(view, NSWindowOrderingMode::Below, None::<&NSView>);
                }
                view.setAutoresizingMask(stretch);
                view.setFrame(NSRect::new(NSPoint::new(x, y), NSSize::new(w, h)));
                view.setMaskImage(Some(&mask(r)));
            }
            if list.is_empty() {
                views.remove(label);
            }
        });
        if reduce || placed.is_empty() { SOLID } else { HUD }
    }

    /// Tells the pill's page when Reduce transparency is turned on or off, and the captions' and the card's when they
    /// take the material (main thread; once a run).
    fn watch_transparency(app: &AppHandle) {
        if WATCHING.replace(true) {
            return;
        }
        let app = app.clone();
        let block = RcBlock::new(move |_: NonNull<NSNotification>| {
            for label in [PILL, OVERLAY, ASSIST] {
                if super::takes_material(label) {
                    let _ = app.emit_to(label, CHANGED, ());
                }
            }
        });
        let centre = NSWorkspace::sharedWorkspace().notificationCenter();
        // SAFETY: AppKit's own notification name; no object filter; the main queue; the block lives as long as the
        // observation, which is the app's run.
        let observing = unsafe {
            centre.addObserverForName_object_queue_usingBlock(
                Some(NSWorkspaceAccessibilityDisplayOptionsDidChangeNotification),
                None,
                Some(&NSOperationQueue::mainQueue()),
                &block,
            )
        };
        std::mem::forget(observing);
    }

    /// The material under `shapes` on the pill's window. Waits for the main thread up to a second without holding a
    /// worker; no answer counts as `solid`, so the pill is never see-through.
    pub async fn apply(window: &WebviewWindow, shapes: Vec<Shape>, viewport: (f64, f64)) -> &'static str {
        let (tx, rx) = tokio::sync::oneshot::channel();
        let target = window.clone();
        let asked = window.run_on_main_thread(move || {
            let Some(mtm) = MainThreadMarker::new() else { return };
            watch_transparency(target.app_handle());
            let Ok(pointer) = target.ns_window() else { return };
            // SAFETY: Tauri hands out the window's own NSWindow, alive while `target` is, on the main thread here.
            let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
            let _ = tx.send(sync(mtm, ns_window, target.label(), &shapes, viewport));
        });
        if asked.is_err() {
            return SOLID;
        }
        tokio::time::timeout(Duration::from_secs(1), rx).await.ok().and_then(Result::ok).unwrap_or(SOLID)
    }

    /// Drops the window's views (main thread).
    pub fn forget(label: &str) {
        if let Some(list) = VIEWS.with(|views| views.borrow_mut().remove(label)) {
            for view in list {
                view.removeFromSuperview();
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const PILL: Shape = Shape { x: 8.0, y: 8.0, width: 180.0, height: 32.0, radius: 16.0 };

    #[test]
    fn a_shape_lands_where_the_page_drew_it_counted_from_the_bottom() {
        // A 352 × 84 window, the page at 100 %: the pill 8 px from the top is 44 pt from the bottom.
        assert_eq!(to_points(PILL, (352.0, 84.0), (352.0, 84.0), false, false), Some((8.0, 44.0, 180.0, 32.0, 16.0)));
        assert_eq!(to_points(PILL, (352.0, 84.0), (352.0, 84.0), true, false), Some((8.0, 8.0, 180.0, 32.0, 16.0)));
    }

    #[test]
    fn a_window_taller_than_the_page_measured_never_stretches_the_shape() {
        // The menu's window grew to 300 pt before the page measured again: the pill keeps its size and its place from the top.
        assert_eq!(to_points(PILL, (352.0, 84.0), (352.0, 300.0), false, false), Some((8.0, 260.0, 180.0, 32.0, 16.0)));
    }

    #[test]
    fn a_pill_that_opens_upwards_is_measured_from_the_bottom() {
        // Drawn 4 px from the bottom of an 84 px page: the window has grown to 300 pt (a menu opening), still 4 pt up.
        let low = Shape { y: 84.0 - 4.0 - 32.0, ..PILL };
        assert_eq!(to_points(low, (352.0, 84.0), (352.0, 300.0), false, true), Some((8.0, 4.0, 180.0, 32.0, 16.0)));
        // Drawn 4 px from the bottom of a 300 px page: the window has shrunk to 84 pt (a banner closing), still there.
        let open = Shape { y: 300.0 - 4.0 - 32.0, ..PILL };
        assert_eq!(to_points(open, (352.0, 300.0), (352.0, 84.0), false, true), Some((8.0, 4.0, 180.0, 32.0, 16.0)));
        // A view that counts from the top: the same place, from its top, the window shrunk or grown.
        assert_eq!(to_points(open, (352.0, 300.0), (352.0, 84.0), true, true), Some((8.0, 48.0, 180.0, 32.0, 16.0)));
        assert_eq!(to_points(low, (352.0, 84.0), (352.0, 300.0), true, true), Some((8.0, 264.0, 180.0, 32.0, 16.0)));
        // At 125 % text the page is 352 CSS px in a 440 pt window: 4 px from the bottom is 5 pt, and the shape scales.
        assert_eq!(to_points(low, (352.0, 84.0), (440.0, 105.0), false, true), Some((10.0, 5.0, 225.0, 40.0, 20.0)));
    }

    #[test]
    fn the_margin_away_from_the_kept_edge_stretches() {
        // Opening downwards the window keeps its top; upwards, its bottom. A view that isn't flipped has its top at high y.
        assert_eq!(stretching(false, false), Stretch::LowY);
        assert_eq!(stretching(true, false), Stretch::HighY);
        assert_eq!(stretching(false, true), Stretch::HighY);
        assert_eq!(stretching(true, true), Stretch::LowY);
    }

    #[test]
    fn a_zoomed_page_scales_the_shape_and_its_radius() {
        // The system's text size at 125 %: the page is 352 CSS px wide in a 440 pt window.
        let (x, y, w, h, r) = to_points(PILL, (352.0, 84.0), (440.0, 105.0), false, false).unwrap();
        assert_eq!((x, w, h, r), (10.0, 225.0, 40.0, 20.0));
        assert_eq!(y, 105.0 - 10.0 - 40.0);
    }

    #[test]
    fn the_radius_never_passes_half_the_shorter_side() {
        let lens = Shape { radius: 99.0, ..PILL };
        assert_eq!(to_points(lens, (352.0, 84.0), (352.0, 84.0), true, false).unwrap().4, 16.0);
    }

    #[test]
    fn hiding_the_pill_takes_its_material_away_at_once() {
        // The pill's window stays on the screen, see-through, for HIDE_GRACE after the pill hides: its views go now.
        let overlay = include_str!("mod.rs");
        let from = &overlay[overlay.find("pub fn set_pill_visible(").unwrap()..];
        let body = &from[..from.find("\n}\n").unwrap()];
        let hiding = &body[body.rfind("if !visible {").unwrap()..];
        assert!(hiding.contains("hud::clear(app);"), "{body}");
        let code = include_str!("hud.rs");
        let from = &code[code.find("pub fn clear(").unwrap()..];
        let clear = &from[..from.find("\n}\n").unwrap()];
        let (gone, asked) = (clear.find("mac::forget(super::PILL);").unwrap(), clear.find("emit_to(super::PILL, CHANGED, ())").unwrap());
        assert!(gone < asked, "the views go first, then the page sends what it still shows");
    }

    #[test]
    fn an_empty_or_offscreen_shape_gets_no_material() {
        assert_eq!(to_points(Shape { width: 0.0, ..PILL }, (352.0, 84.0), (352.0, 84.0), true, false), None);
        assert_eq!(to_points(Shape { x: 400.0, ..PILL }, (352.0, 84.0), (352.0, 84.0), true, false), None);
        assert_eq!(to_points(PILL, (0.0, 84.0), (352.0, 84.0), true, false), None);
    }
}
