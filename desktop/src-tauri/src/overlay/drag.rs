//! The pill moves like a native window. A press on its body that moves 4 px (the page decides: buttons stay buttons)
//! asks for the system's own drag; the core starts it only while that press is still held, because a drag started after
//! the release leaves Windows' move loop waiting for a release that already came (the window sticks to the pointer),
//! and macOS' drag needs the press's own event, which a request that went through the page no longer has (it silently
//! did nothing). On Windows the drag is Tauri's `start_dragging`; on a Mac the panel starts it itself at the press's next
//! move (`macos::arm_drag`). While it is held the click-through poll leaves the pill clickable. Once the button is up,
//! a pill dropped near an edge or corner glides onto it, anything off its display comes back, it is drawn against the
//! side it is near (so it opens towards the middle) with its window wholly on the display, and that place is kept, for
//! that display too. The window's position is never set while the pointer moves.

use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use tauri::{AppHandle, Manager, Runtime, WebviewWindow};

use super::{DICTATION, PILL};

/// A drag of the pill is under way (asked for and its button still held).
static DRAGGING: AtomicBool = AtomicBool::new(false);
/// The drag under way is the dictation capsule's, not the pill's (one drag at a time: [`DRAGGING`]).
static DRAGGING_CAPSULE: AtomicBool = AtomicBool::new(false);

/// The windows the person drags this way (pure): the pill, and the dictation capsule, which moves like it.
pub fn draggable(label: &str) -> bool {
    label == PILL || label == DICTATION
}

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

/// A drag begins: only while its press is held, and only one (taken in one step, so two asks at once start one drag).
fn begin(button_held: bool) -> bool {
    button_held && DRAGGING.compare_exchange(false, true, Ordering::SeqCst, Ordering::SeqCst).is_ok()
}

/// How far in from its window's edges the page draws the pill (pure): the room above it in a window that draws it at
/// the top, under it in one that draws it at the bottom (`up`). `window` (y, h) and `pill` (y, h) in the same units.
pub fn inset_of(window: (i32, u32), pill: (i32, u32), up: bool) -> i32 {
    let gap = if up { (window.0 + window.1 as i32) - (pill.0 + pill.1 as i32) } else { pill.0 - window.0 };
    gap.max(0)
}

/// Whether the click-through poll leaves `label` clickable whatever the pointer is over: the pill while it is dragged.
pub fn holds(label: &str) -> bool {
    held_by_drag(label, DRAGGING.load(Ordering::SeqCst), DRAGGING_CAPSULE.load(Ordering::SeqCst))
}

/// [`holds`] (pure): only the window being dragged, the capsule's or the pill's.
pub fn held_by_drag(label: &str, dragging: bool, capsule: bool) -> bool {
    dragging && label == if capsule { DICTATION } else { PILL }
}

/// The page asks for the system's drag of its window (a press on the pill's body moved 4 px). Call from an async
/// command: the drop is watched on a task of its own.
pub fn start<R: Runtime>(app: &AppHandle<R>, window: &WebviewWindow<R>) {
    if !draggable(window.label()) || !begin(super::pointer::button_held()) {
        return;
    }
    let capsule = window.label() == DICTATION;
    DRAGGING_CAPSULE.store(capsule, Ordering::SeqCst);
    #[cfg(target_os = "macos")]
    super::macos::arm_drag(window);
    #[cfg(not(target_os = "macos"))]
    {
        if let Err(e) = window.start_dragging() {
            eprintln!("[echoledger] the {} window could not be dragged: {e}", window.label());
        }
    }
    let app = app.clone();
    #[cfg(windows)]
    let dragged = window.clone();
    tauri::async_runtime::spawn(async move {
        let started = std::time::Instant::now();
        let mut held_rounds = 0_u32;
        while super::pointer::button_held() && started.elapsed() < DROP_GIVE_UP {
            held_rounds += 1;
            tokio::time::sleep(DROP_POLL).await;
        }
        // Let go before Windows' move loop began (it starts from a posted message): the loop would wait for a release
        // that already came and the window would stick to the pointer, so it is called off.
        #[cfg(windows)]
        if held_rounds == 0 {
            cancel_move_loop(&dragged);
        }
        #[cfg(not(windows))]
        let _ = held_rounds;
        #[cfg(target_os = "macos")]
        super::macos::disarm_drag();
        // The window server's last move lands first.
        tokio::time::sleep(DROP_POLL).await;
        DRAGGING.store(false, Ordering::SeqCst);
        if capsule { dropped_capsule(&app) } else { dropped(&app).await }
    });
}

/// The pill was let go: onto a near edge or corner (a 150 ms glide), back on its display if any of it is off, drawn
/// against the side it is near with its window wholly on the display, and that place kept, for that display too.
async fn dropped<R: Runtime>(app: &AppHandle<R>) {
    let Some(window) = app.get_webview_window(PILL) else { return };
    let Some(((x, y), size)) = super::frame_of(&window) else { return };
    let Some(desk) = super::Desk::read(&window) else { return };
    let anchor = super::pill_anchor_now(app).unwrap_or(super::geometry::PillAnchor { up: false, side: super::geometry::PillSide::Centre });
    // The pill itself: the first region its page reported (in CSS px, padded), in the frame's units.
    let unit = super::frame_scale(&window);
    let first = app.state::<super::HitRegions>().0.lock().ok().and_then(|map| map.get(PILL).and_then(|r| r.first().copied()));
    let at = |v: f64| (v * unit).round() as i32;
    let len = |v: f64| ((v - 2.0 * HIT_PADDING_CSS).max(1.0) * unit).round() as u32;
    let visible = match first {
        Some(r) => (x + at(r.x + HIT_PADDING_CSS), y + at(r.y + HIT_PADDING_CSS), len(r.w), len(r.h)),
        None => (x, y, size.0, size.1),
    };
    let inset = inset_of((y, size.1), (visible.1, visible.3), anchor.up);
    let (area, scale) = desk.holding((visible.0 + visible.2 as i32 / 2, visible.1 + visible.3 as i32 / 2));
    let threshold = super::margin_units(scale, super::geometry::SNAP_LOGICAL);
    let margin = super::margin_units(scale, super::PILL_MARGIN_LOGICAL);
    let settled = super::geometry::settle_pill(area, (x, y), size, visible, inset, threshold, margin);
    if settled.glide_to != (x, y) {
        let pause = Duration::from_millis(super::geometry::GLIDE_MS / GLIDE_STEPS as u64);
        for step in super::geometry::glide_path((x, y), settled.glide_to, GLIDE_STEPS) {
            super::put(&window, step);
            tokio::time::sleep(pause).await;
        }
    }
    // Drawn against the side it is near now: the page is told and the window takes its place for that in one step.
    super::latch_anchor(app, settled.anchor);
    if settled.at != settled.glide_to {
        super::put(&window, settled.at);
    }
    keep_place(app, area, super::geometry::PillPosition { x: settled.at.0, y: settled.at.1 });
    // The windows attached to it follow it to its new place (PILL-06).
    super::restack_later(app);
}

/// The dictation capsule was let go: back wholly on the display it is over, and that place kept (beside the pill while
/// the pill is on the screen, else on the screen), so nothing moves it again until the next drag.
fn dropped_capsule<R: Runtime>(app: &AppHandle<R>) {
    let Some(window) = app.get_webview_window(DICTATION) else { return };
    let (Some((at, size)), Some(desk)) = (super::frame_of(&window), super::Desk::read(&window)) else { return };
    let (area, _) = desk.holding(super::centre(at, size));
    let on_screen = super::geometry::clamp_into(area, at, size);
    if on_screen != at {
        super::put(&window, on_screen);
    }
    if super::remember_beside_pill(app, DICTATION) {
        return;
    }
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    let position = super::geometry::PillPosition { x: on_screen.0, y: on_screen.1 };
    if let Ok(settings) = state.update_settings(|s| s.dictation_position = Some(position)) {
        use tauri::Emitter;
        let _ = app.emit("settings:changed", &settings);
    }
}

/// Where the pill was left is kept: for the next start, and for this display.
fn keep_place<R: Runtime>(app: &AppHandle<R>, area: super::geometry::WorkArea, position: super::geometry::PillPosition) {
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    let saved = state.update_settings(|s| {
        s.pill_position = Some(position);
        s.pill_displays = super::geometry::remember_spot(&s.pill_displays, area, position);
    });
    if let Ok(settings) = saved {
        use tauri::Emitter;
        let _ = app.emit("settings:changed", &settings);
    }
}

/// Calls off Windows' move loop for `window` (WM_CANCELMODE, queued after the press that starts it).
#[cfg(windows)]
fn cancel_move_loop<R: Runtime>(window: &WebviewWindow<R>) {
    use windows::Win32::Foundation::{HWND, LPARAM, WPARAM};
    use windows::Win32::UI::WindowsAndMessaging::{PostMessageW, WM_CANCELMODE};
    if let Ok(hwnd) = window.hwnd() {
        let hwnd = HWND(hwnd.0 as isize as *mut _);
        // SAFETY: a message posted to our own live window; nothing is passed by pointer.
        let _ = unsafe { PostMessageW(Some(hwnd), WM_CANCELMODE, WPARAM(0), LPARAM(0)) };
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
    fn the_dictation_capsule_is_dragged_like_the_pill_and_kept_where_it_was_left() {
        assert!(draggable(PILL) && draggable(DICTATION));
        assert!(!draggable(super::super::OVERLAY) && !draggable(super::super::REVIEW));
        assert!(held_by_drag(DICTATION, true, true), "clickable until it is dropped");
        assert!(!held_by_drag(PILL, true, true), "only the window being dragged");
        assert!(held_by_drag(PILL, true, false) && !held_by_drag(DICTATION, true, false));
        assert!(!held_by_drag(DICTATION, false, true), "no drag");
        let code = include_str!("drag.rs");
        let drop = &code[code.find("fn dropped_capsule<").unwrap()..];
        let drop = &drop[..drop.find("\n}\n").unwrap()];
        assert!(drop.contains("super::geometry::clamp_into(area, at, size)"), "wholly on its display");
        assert!(drop.contains("if super::remember_beside_pill(app, DICTATION) {\n        return;"), "beside the pill: kept relative to it");
        assert!(drop.contains("s.dictation_position = Some(position)"), "else kept on the screen");
        let lib = include_str!("../lib.rs");
        assert!(lib.contains("commands::dictation_drag,"), "the page can ask for it");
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
    fn a_drag_is_taken_in_one_step_and_a_drop_keeps_where_the_pill_was_left() {
        let code = include_str!("drag.rs");
        let body = |name: &str| {
            let at = &code[code.find(name).unwrap()..];
            at[..at.find("\n}\n").unwrap()].to_string()
        };
        assert!(body("fn begin(").contains("DRAGGING.compare_exchange(false, true"), "two asks at once start one drag");
        let start = body("pub fn start<");
        assert!(start.contains("!begin(super::pointer::button_held())") && !start.contains("DRAGGING.store(true"));
        assert!(start.contains("if held_rounds == 0 {\n            cancel_move_loop(&dragged);"), "a release before Windows' move loop calls it off");
        let drop = body("async fn dropped<");
        assert!(drop.contains("settle_pill(area, (x, y), size, visible, inset, threshold, margin)"));
        assert!(drop.contains("keep_place(app, area, super::geometry::PillPosition { x: settled.at.0, y: settled.at.1 })"), "the place kept is the window that shows the pill where it was left");
        let keep = body("fn keep_place<");
        assert!(keep.contains("s.pill_position = Some(position);") && keep.contains("remember_spot(&s.pill_displays, area, position)"));
    }

    #[test]
    fn the_room_around_the_pill_is_read_from_where_its_page_draws_it() {
        assert_eq!(inset_of((100, 84), (104, 36), false), 4, "at the top of its window");
        assert_eq!(inset_of((100, 84), (144, 36), true), 4, "at the bottom of it");
        assert_eq!(inset_of((100, 84), (98, 36), false), 0, "never less than none");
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
