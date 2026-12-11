//! The recording pill's material (PILL-07, docs/v2/pill.md). On a Mac the pill and its menus sit on the HUD material:
//! one `NSVisualEffectView` (material `hudWindow`, blending behind the window, always active) under the page for each
//! shape the page names, masked to that shape's rounded rectangle. The window itself stays transparent: it is bigger
//! than the pill while a menu or a notice shows, and only the named shapes get the material. With Reduce transparency
//! on, or anywhere but a Mac, the answer is "solid" and the page draws its own dark surface.
//!
//! APIs checked against objc2-app-kit 0.3.2 (`NSVisualEffectView`, `NSImage::imageWithSize_flipped_drawingHandler`,
//! `NSWorkspace::accessibilityDisplayShouldReduceTransparency`).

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
/// view counts y from the top. Returns x, y, width, height and the corner radius; a shape off the view or with no size
/// gives `None`.
pub fn to_points(shape: Shape, viewport: (f64, f64), bounds: (f64, f64), flipped: bool) -> Option<(f64, f64, f64, f64, f64)> {
    if viewport.0 <= 0.0 || viewport.1 <= 0.0 || shape.width <= 0.0 || shape.height <= 0.0 {
        return None;
    }
    let (sx, sy) = (bounds.0 / viewport.0, bounds.1 / viewport.1);
    let (w, h) = (shape.width * sx, shape.height * sy);
    let x = shape.x * sx;
    let top = shape.y * sy;
    let y = if flipped { top } else { bounds.1 - top - h };
    if x + w <= 0.0 || y + h <= 0.0 || x >= bounds.0 || y >= bounds.1 {
        return None;
    }
    // Never more than half the shorter side: a fully round pill, never a lens.
    let radius = (shape.radius * sx.min(sy)).clamp(0.0, w.min(h) / 2.0);
    Some((x, y, w, h, radius))
}

/// What the page should draw: `hud` (the material is under the named shapes) or `solid` (draw the dark surface).
pub const HUD: &str = "hud";
pub const SOLID: &str = "solid";

#[cfg(target_os = "macos")]
pub use mac::apply;

#[cfg(not(target_os = "macos"))]
pub fn apply<R: tauri::Runtime>(_window: &tauri::WebviewWindow<R>, _shapes: Vec<Shape>, _viewport: (f64, f64)) -> &'static str {
    SOLID
}

#[cfg(target_os = "macos")]
mod mac {
    use std::cell::RefCell;
    use std::collections::HashMap;
    use std::sync::mpsc;
    use std::time::Duration;

    use block2::RcBlock;
    use objc2::rc::Retained;
    use objc2::runtime::Bool;
    use objc2::MainThreadMarker;
    use objc2_app_kit::{
        NSBezierPath, NSColor, NSImage, NSImageResizingMode, NSView, NSVisualEffectBlendingMode, NSVisualEffectMaterial,
        NSVisualEffectState, NSVisualEffectView, NSWindow, NSWindowOrderingMode, NSWorkspace,
    };
    use objc2_foundation::{NSEdgeInsets, NSPoint, NSRect, NSSize};
    use tauri::{Runtime, WebviewWindow};

    use super::{HUD, SOLID, Shape, to_points};

    thread_local! {
        /// Per window (its NSWindow's address): the effect views made for it, reused shape by shape. Main thread only.
        static VIEWS: RefCell<HashMap<usize, Vec<Retained<NSVisualEffectView>>>> = RefCell::new(HashMap::new());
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

    fn sync(mtm: MainThreadMarker, ns_window: &NSWindow, shapes: &[Shape], viewport: (f64, f64)) -> &'static str {
        let key = ns_window as *const NSWindow as usize;
        let reduce = NSWorkspace::sharedWorkspace().accessibilityDisplayShouldReduceTransparency();
        let Some(content) = ns_window.contentView() else { return SOLID };
        let bounds = content.bounds().size;
        let flipped = content.isFlipped();
        let placed: Vec<_> = if reduce {
            Vec::new()
        } else {
            shapes.iter().filter_map(|s| to_points(*s, viewport, (bounds.width, bounds.height), flipped)).collect()
        };
        VIEWS.with(|views| {
            let mut views = views.borrow_mut();
            let list = views.entry(key).or_default();
            while list.len() > placed.len() {
                if let Some(view) = list.pop() {
                    view.removeFromSuperview();
                }
            }
            for (i, (x, y, w, h, r)) in placed.iter().copied().enumerate() {
                if i == list.len() {
                    let view = effect_view(mtm);
                    // Under every other subview: the page draws on top of the material.
                    content.addSubview_positioned_relativeTo(&view, NSWindowOrderingMode::Below, None::<&NSView>);
                    list.push(view);
                }
                let view = &list[i];
                view.setFrame(NSRect::new(NSPoint::new(x, y), NSSize::new(w, h)));
                view.setMaskImage(Some(&mask(r)));
            }
            if list.is_empty() {
                views.remove(&key);
            }
        });
        if reduce || placed.is_empty() { SOLID } else { HUD }
    }

    /// Puts the material under `shapes` (none removes it) and says what the page should draw. Waits for the main
    /// thread up to a second; no answer counts as `solid`, so the pill is never see-through.
    pub fn apply<R: Runtime>(window: &WebviewWindow<R>, shapes: Vec<Shape>, viewport: (f64, f64)) -> &'static str {
        let (tx, rx) = mpsc::channel();
        let target = window.clone();
        let _ = window.run_on_main_thread(move || {
            let Some(mtm) = MainThreadMarker::new() else { return };
            let Ok(pointer) = target.ns_window() else { return };
            // SAFETY: Tauri hands out the window's own NSWindow, alive while `target` is, on the main thread here.
            let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
            let _ = tx.send(sync(mtm, ns_window, &shapes, viewport));
        });
        rx.recv_timeout(Duration::from_secs(1)).unwrap_or(SOLID)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const PILL: Shape = Shape { x: 8.0, y: 8.0, width: 180.0, height: 32.0, radius: 16.0 };

    #[test]
    fn a_shape_lands_where_the_page_drew_it_counted_from_the_bottom() {
        // A 352 × 84 window, the page at 100 %: the pill 8 px from the top is 44 pt from the bottom.
        assert_eq!(to_points(PILL, (352.0, 84.0), (352.0, 84.0), false), Some((8.0, 44.0, 180.0, 32.0, 16.0)));
        assert_eq!(to_points(PILL, (352.0, 84.0), (352.0, 84.0), true), Some((8.0, 8.0, 180.0, 32.0, 16.0)));
    }

    #[test]
    fn a_zoomed_page_scales_the_shape_and_its_radius() {
        // The system's text size at 125 %: the page is 352 CSS px wide in a 440 pt window.
        let (x, y, w, h, r) = to_points(PILL, (352.0, 84.0), (440.0, 105.0), false).unwrap();
        assert_eq!((x, w, h, r), (10.0, 225.0, 40.0, 20.0));
        assert_eq!(y, 105.0 - 10.0 - 40.0);
    }

    #[test]
    fn the_radius_never_passes_half_the_shorter_side() {
        let lens = Shape { radius: 99.0, ..PILL };
        assert_eq!(to_points(lens, (352.0, 84.0), (352.0, 84.0), true).unwrap().4, 16.0);
    }

    #[test]
    fn an_empty_or_offscreen_shape_gets_no_material() {
        assert_eq!(to_points(Shape { width: 0.0, ..PILL }, (352.0, 84.0), (352.0, 84.0), true), None);
        assert_eq!(to_points(Shape { x: 400.0, ..PILL }, (352.0, 84.0), (352.0, 84.0), true), None);
        assert_eq!(to_points(PILL, (0.0, 84.0), (352.0, 84.0), true), None);
    }
}
