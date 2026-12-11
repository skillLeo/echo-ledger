//! The pill moves like a native window. A press on its body that moves 4 px (the page decides: buttons stay buttons)
//! asks for the system's own drag; the core starts it only while that press is still held, because a drag started after
//! the release leaves Windows' move loop waiting for a release that already came (the window sticks to the pointer),
//! and macOS' drag needs the press's own event, which a request that went through the page no longer has (it silently
//! did nothing). On Windows the drag is Tauri's `start_dragging`; on a Mac the panel starts it itself at the press's next
//! move (`macos::arm_drag`). While it is held the click-through poll leaves the pill clickable. Once the button is up,
//! a pill dropped near an edge or corner glides onto it, anything off its display comes back, and its place is kept
//! for that display. The window's position is never set while the pointer moves.

use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use tauri::{AppHandle, Manager, Runtime, WebviewWindow};

use super::PILL;

/// A drag of the pill is under way (asked for and its button still held).
static DRAGGING: AtomicBool = AtomicBool::new(false);

/// How often the end of a drag is looked for.
const DROP_POLL: Duration = Duration::from_millis(30);
/// A press held longer than this is no longer a drag (the poll stops looking).
const DROP_GIVE_UP: Duration = Duration::from_secs(120);
/// The page's padding around each hit region (src/lib/hitRegions.ts `HIT_PADDING`), taken off to find the pill itself.
pub const HIT_PADDING_CSS: f64 = 6.0;
/// How many steps the glide onto an edge takes.
const GLIDE_STEPS: usize = 9;

/// Whether a drag asked for starts (pure): only while the press that asked for it is held, and one at a time.
pub fn starts(button_held: bool, dragging: bool) -> bool {
    button_held && !dragging
}

/// Whether the click-through poll leaves `label` clickable whatever the pointer is over: the pill while it is dragged.
pub fn holds(label: &str) -> bool {
    label == PILL && DRAGGING.load(Ordering::SeqCst)
}

/// The page asks for the system's drag of its window (a press on the pill's body moved 4 px). Call from an async
/// command: the drop is watched on a task of its own.
pub fn start<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>) {
    if window.label() != PILL || !starts(super::pointer::button_held(), DRAGGING.load(Ordering::SeqCst)) {
        return;
    }
    DRAGGING.store(true, Ordering::SeqCst);
    #[cfg(target_os = "macos")]
    super::macos::arm_drag(window);
    #[cfg(not(target_os = "macos"))]
    {
        if let Err(e) = window.start_dragging() {
            eprintln!("[echoledger] the recording controls could not be dragged: {e}");
        }
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let started = std::time::Instant::now();
        while super::pointer::button_held() && started.elapsed() < DROP_GIVE_UP {
            tokio::time::sleep(DROP_POLL).await;
        }
        #[cfg(target_os = "macos")]
        super::macos::disarm_drag();
        // The window server's last move lands first.
        tokio::time::sleep(DROP_POLL).await;
        DRAGGING.store(false, Ordering::SeqCst);
        dropped(&app).await;
    });
}

/// The pill was let go: onto a near edge or corner (a 150 ms glide), back on its display if any of it is off, and its
/// place kept, for that display too.
async fn dropped<R: Runtime>(app: &AppHandle<R>) {
    let Some(window) = app.get_webview_window(PILL) else { return };
    let Some(((x, y), size)) = super::frame_of(&window) else { return };
    let Some(desk) = super::Desk::read(&window) else { return };
    // The pill itself: the first region its page reported (in CSS px, padded), in the frame's units.
    let unit = super::frame_scale(&window);
    let first = app.state::<super::HitRegions>().0.lock().ok().and_then(|map| map.get(PILL).and_then(|r| r.first().copied()));
    let visible = match first {
        Some(r) => {
            let at = |v: f64| (v * unit).round() as i32;
            let len = |v: f64| ((v - 2.0 * HIT_PADDING_CSS).max(1.0) * unit).round() as u32;
            (x + at(r.x + HIT_PADDING_CSS), y + at(r.y + HIT_PADDING_CSS), len(r.w), len(r.h))
        }
        None => (x, y, size.0, size.1),
    };
    let (area, scale) = desk.holding((visible.0 + visible.2 as i32 / 2, visible.1 + visible.3 as i32 / 2));
    let threshold = super::margin_units(scale, super::geometry::SNAP_LOGICAL);
    let margin = super::margin_units(scale, super::PILL_MARGIN_LOGICAL);
    let mut at = (x, y);
    if let Some(to) = super::geometry::snap_pill(area, (x, y), visible, threshold, margin) {
        let pause = Duration::from_millis(super::geometry::GLIDE_MS / GLIDE_STEPS as u64);
        for step in super::geometry::glide_path((x, y), to, GLIDE_STEPS) {
            super::put(&window, step);
            tokio::time::sleep(pause).await;
        }
        at = to;
    }
    let position = super::geometry::PillPosition { x: at.0, y: at.1 };
    if let Some(state) = app.try_state::<crate::AppState>() {
        let saved = state.update_settings(|s| {
            s.pill_position = Some(position);
            s.pill_displays = super::geometry::remember_spot(&s.pill_displays, area, position);
        });
        if let Ok(settings) = saved {
            use tauri::Emitter;
            let _ = app.emit("settings:changed", &settings);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_drag_starts_only_while_its_press_is_held_and_one_at_a_time() {
        assert!(starts(true, false));
        assert!(!starts(false, false), "let go already: a drag now would stick to the pointer");
        assert!(!starts(true, true), "one drag at a time");
    }

    #[test]
    fn only_the_pill_being_dragged_stays_clickable_whatever_the_pointer_is_over() {
        assert!(!holds(PILL), "no drag");
        DRAGGING.store(true, Ordering::SeqCst);
        assert!(holds(PILL));
        assert!(!holds(super::super::OVERLAY), "the captions follow the pointer as before");
        DRAGGING.store(false, Ordering::SeqCst);
        assert!(!holds(PILL));
    }

    #[test]
    fn the_pill_is_found_inside_the_page_s_padded_hit_region() {
        let pad = include_str!("../../../src/lib/hitRegions.ts");
        assert!(pad.contains(&format!("export const HIT_PADDING = {HIT_PADDING_CSS};")), "the page pads its regions as the core takes it off");
    }

    #[test]
    fn the_window_is_never_moved_while_the_pointer_moves_and_the_click_through_poll_lets_a_drag_finish() {
        let code = include_str!("drag.rs");
        let start = &code[code.find("pub fn start<").unwrap()..];
        let start = &start[..start.find("\n}\n").unwrap()];
        assert!(!start.contains("put(") && !start.contains("set_position"), "the system moves the window while it is held");
        let overlay = include_str!("mod.rs");
        let poll = &overlay[overlay.find("pub fn spawn_clickthrough_poll<").unwrap()..];
        assert!(poll.contains("drag::holds(label)"), "a dragged pill is never made click-through mid-drag");
        let lib = include_str!("../lib.rs");
        assert!(lib.contains("commands::pill_drag,"), "the page can ask for it");
    }
}
