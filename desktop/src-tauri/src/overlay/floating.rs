//! The captions window and the Call Assistant card small by default (RD-1, flag `ui_compact_floating`). A window built
//! while the flag is on keeps that until it closes, as its page does (a window reads the flags again only after a
//! recording). Such a window:
//! - is its body at S, M or L, or the size a dragged corner gave it, in a frame that also holds the toolbar tab above the
//!   body and room for the body's shadow ([`compact::window_at`]); the page draws the body there;
//! - opens where it was left on that display, else at the top right (the card under the captions), at S the first time;
//! - goes onto the margin line when dropped near an edge, in a short glide (none under Reduce Motion), grows from the
//!   corner it sits nearest to, and is kept between S and the display less its margins when a corner is dragged;
//! - stays out of the pill's stack, which keeps clear of it; the card's height no longer follows its content and the
//!   caption settings no longer size the captions.
//!
//! The page asks for a size with `floating_size`, reads the saved one with `floating_state`, and hears `floating:size`
//! when the size changed another way (a dragged corner, "Reset position"). The windows never take focus, so the core
//! watches the pointer: `floating:pointer` says when it comes over the body or the tab and when it leaves, the tab's
//! rect coming from the page (`floating_tab_rect`). Clicks pass through everything but the page's hit regions, as in
//! every floating window. Places are in each display's own CSS px ([`compact::local_work`]).
//!
//! While one of them is on the screen, "Small window", "Medium window" and "Large window" (Ctrl/⌘ + Alt + Shift + 1, 2,
//! 3 by default) size the one the pointer was last over, else the captions, else the card ([`key_target`]); the keys
//! are let go when neither shows. The pill built under the flag has a window wide enough for the open pill
//! ([`pill_frame`]), so hover never resizes it.

use std::sync::Mutex;
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::Duration;

use serde::Serialize;
use tauri::{AppHandle, Emitter, Manager, Runtime, WebviewWindow};

use super::compact::{self, FloatKind, FloatSize, Rect, TAB_GAP};
use super::geometry::{RectPx, WorkArea};
use super::{ASSIST, OVERLAY};
use crate::shortcuts::Action;

/// The interface flag (contract 2.0.0-bm), off unless the admin turns it on.
pub const FLAG: &str = "ui_compact_floating";
/// To the window, with [`SizeNews`]: its size changed.
pub const SIZE_EVENT: &str = "floating:size";
/// To the window, with [`PointerNews`]: the pointer came over its body or its tab, or left them.
pub const POINTER_EVENT: &str = "floating:pointer";

/// A window's size, and whether its text is Urdu (the size the page asked for, or the one it has now).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct SizeNews {
    /// S, M or L; none for a size a dragged corner gave it.
    pub size: Option<FloatSize>,
    pub urdu: bool,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
pub struct PointerNews {
    pub inside: bool,
}

/// What the core knows of each of the two windows while it is open.
#[derive(Clone, Copy, Debug, PartialEq)]
struct Life {
    /// Built while the flag was on.
    on: bool,
    size: Option<FloatSize>,
    /// The window's text is Urdu, as its page last said (kept when the window is built again).
    urdu: bool,
    /// The toolbar tab in the window, CSS px from its top-left, as the page last sent it.
    tab: Option<Rect>,
    /// The pointer was over the body or the tab at the poll's last look.
    inside: bool,
}

impl Life {
    const NEW: Self = Self { on: false, size: Some(FloatSize::S), urdu: false, tab: None, inside: false };
}

/// The captions' and the card's, in that order.
static LIVES: Mutex<[Life; 2]> = Mutex::new([Life::NEW; 2]);

fn with<T>(kind: FloatKind, f: impl FnOnce(&mut Life) -> T) -> T {
    let mut lives = LIVES.lock().unwrap_or_else(|p| p.into_inner());
    f(&mut lives[match kind {
        FloatKind::Captions => 0,
        FloatKind::Assist => 1,
    }])
}

/// Whether each window's text is Urdu, the captions' first.
fn languages() -> (bool, bool) {
    (with(FloatKind::Captions, |l| l.urdu), with(FloatKind::Assist, |l| l.urdu))
}

/// The label of each window that comes in sizes.
fn label_of(kind: FloatKind) -> &'static str {
    match kind {
        FloatKind::Captions => OVERLAY,
        FloatKind::Assist => ASSIST,
    }
}

/// Whether the window `label` was built small by default (the captions and the card only).
pub fn on(label: &str) -> bool {
    FloatKind::of_window(label).is_some_and(|kind| with(kind, |l| l.on))
}

/// The window `label` is being built: whether it is small by default, as the cached flags say now. It keeps that until
/// it closes; its page's language is kept from before.
pub fn latch<R: Runtime>(app: &AppHandle<R>, label: &str) -> bool {
    let Some(kind) = FloatKind::of_window(label) else { return false };
    let flag = app.try_state::<crate::AppState>().is_some_and(|state| crate::ui_flags::cached(&state).is_on(FLAG));
    with(kind, |l| *l = Life { on: flag, urdu: l.urdu, ..Life::NEW });
    flag
}

/// The size a window small by default is built at (CSS px), before [`open`] gives it its place and saved size.
pub fn build_size(label: &str) -> Option<(f64, f64)> {
    let kind = FloatKind::of_window(label).filter(|_| on(label))?;
    let body = compact::float_box(kind, FloatSize::S, with(kind, |l| l.urdu));
    let frame = compact::window_size(body);
    Some((frame.width, frame.height))
}

/// The least frame a dragged corner leaves a window small by default (CSS px): S in its language, with its tab and shadow
/// room. None for any other window.
pub fn least(label: &str) -> Option<(f64, f64)> {
    build_size(label)
}

/// Where a window is: its display, in screen units and CSS px, and its body there.
struct Placed {
    area: WorkArea,
    scale: f64,
    /// Screen units in one CSS px: 1 on a Mac (points), the display's scale on Windows.
    unit: f64,
    work: Rect,
    body: Rect,
}

fn unit_for(scale: f64) -> f64 {
    if cfg!(target_os = "macos") { 1.0 } else { scale }
}

fn placed<R: Runtime>(window: &WebviewWindow<R>) -> Option<Placed> {
    let desk = super::Desk::read(window)?;
    let (at, size) = super::frame_of(window)?;
    let (area, scale) = desk.holding(super::centre(at, size));
    let unit = unit_for(scale);
    Some(Placed { area, scale, unit, work: compact::local_work(area, unit), body: compact::body_on(at, size, area, unit) })
}

fn put_body<R: Runtime>(window: &WebviewWindow<R>, on: &Placed, body: Rect) {
    let (at, size) = compact::frame_on(body, on.area, on.unit);
    super::set_frame(window, at, size, Some(on.scale));
}

/// Keeps `body` at `size` as the window's place on that display, for the next time it opens there.
fn keep<R: Runtime>(app: &AppHandle<R>, kind: FloatKind, on: &Placed, body: Rect, size: Option<FloatSize>) {
    let Some(state) = app.try_state::<crate::AppState>() else { return };
    let display = compact::display_key(on.area);
    let saved = state.update_settings(|s| {
        let list = s.floating_places.of_mut(kind);
        *list = compact::remember(list, display, body, size);
    });
    if let Ok(settings) = saved {
        let _ = app.emit("settings:changed", &settings);
    }
}

fn tell_size<R: Runtime>(app: &AppHandle<R>, label: &str, news: SizeNews) {
    let _ = app.emit_to(label, SIZE_EVENT, news);
}

fn open_on<R: Runtime>(window: &WebviewWindow<R>, kind: FloatKind, on: &Placed) {
    let places = window.app_handle().try_state::<crate::AppState>().map(|s| s.settings().floating_places).unwrap_or_default();
    let spot = compact::opening(kind, &places, compact::display_key(on.area), on.work, languages());
    with(kind, |l| l.size = spot.size);
    put_body(window, on, spot.body);
}

/// A window built small by default goes where it was left on the display it was built on, at the size it had there;
/// else to its default place at S. False for any other window, or when its displays could not be read (its old rule
/// places it then, at the size it was built at).
pub fn open<R: Runtime>(window: &WebviewWindow<R>) -> bool {
    let Some(kind) = FloatKind::of_window(window.label()).filter(|_| on(window.label())) else { return false };
    let Some(placed) = placed(window) else { return false };
    open_on(window, kind, &placed);
    true
}

/// The same on the display `area` ("Move to the other display"). False for a window not small by default.
pub fn open_on_display<R: Runtime>(window: &WebviewWindow<R>, area: WorkArea, scale: f64) -> bool {
    let Some(kind) = FloatKind::of_window(window.label()).filter(|_| on(window.label())) else { return false };
    let unit = unit_for(scale);
    let work = compact::local_work(area, unit);
    open_on(window, kind, &Placed { area, scale, unit, work, body: work });
    true
}

/// "Reset position" for a window small by default (its places on every display are forgotten by then): back to its
/// default place at S, and its page told. False for any other window.
pub fn reopen<R: Runtime>(window: &WebviewWindow<R>) -> bool {
    let Some(kind) = FloatKind::of_window(window.label()).filter(|_| on(window.label())) else { return false };
    if let Some(placed) = placed(window) {
        open_on(window, kind, &placed);
    }
    let news = SizeNews { size: with(kind, |l| l.size), urdu: with(kind, |l| l.urdu) };
    tell_size(window.app_handle(), window.label(), news);
    true
}

fn small<R: Runtime>(window: &WebviewWindow<R>) -> Result<FloatKind, String> {
    FloatKind::of_window(window.label()).filter(|_| on(window.label())).ok_or_else(|| "This window has one size.".to_string())
}

/// `floating_size`: the window that asks goes to `size` in its language now (Urdu captions are taller at S and M), grown
/// from the corner it sits nearest to and kept on its display; that size and place are kept for the display, and its
/// page hears the size back. Refused for a window not small by default, or one whose place could not be read.
pub fn set_size<R: Runtime>(window: &WebviewWindow<R>, size: FloatSize, urdu: bool) -> Result<SizeNews, String> {
    let kind = small(window)?;
    with(kind, |l| l.urdu = urdu);
    let on = placed(window).ok_or("The window's place could not be read.")?;
    let body = compact::resized(on.body, compact::float_box(kind, size, urdu), on.work);
    put_body(window, &on, body);
    keep(window.app_handle(), kind, &on, body, Some(size));
    let news = SizeNews { size: Some(size), urdu };
    with(kind, |l| l.size = news.size);
    tell_size(window.app_handle(), window.label(), news);
    Ok(news)
}

/// `floating_state`: the window's size and language. `urdu`: its page's language now; when it differs from the one the
/// window was sized for, an S, M or L takes that language's height first.
pub fn state<R: Runtime>(window: &WebviewWindow<R>, urdu: Option<bool>) -> Result<SizeNews, String> {
    let kind = small(window)?;
    let (size, was) = with(kind, |l| (l.size, l.urdu));
    match (urdu, size) {
        (Some(now), Some(size)) if now != was => set_size(window, size, now),
        (Some(now), _) => {
            with(kind, |l| l.urdu = now);
            Ok(SizeNews { size, urdu: now })
        }
        (None, _) => Ok(SizeNews { size, urdu: was }),
    }
}

/// The tab's rect as the page sends it (pure): none when it has no size or a number isn't one.
pub fn tab_rect(x: f64, y: f64, w: f64, h: f64) -> Option<Rect> {
    [x, y, w, h].iter().all(|v| v.is_finite()).then_some(()).filter(|_| w > 0.0 && h > 0.0).map(|_| Rect { x, y, width: w, height: h })
}

/// `floating_tab_rect`: where the page draws the window's toolbar tab (CSS px in the window), for the pointer.
pub fn set_tab<R: Runtime>(window: &WebviewWindow<R>, tab: Option<Rect>) -> Result<(), String> {
    let kind = small(window)?;
    with(kind, |l| l.tab = tab);
    Ok(())
}

/// Where the pointer counts as over the tab (pure, CSS px in the window): the tab, and the gap down to the body, so going
/// from one to the other never leaves the window.
pub fn tab_band(tab: Rect) -> RectPx {
    RectPx { x: tab.x, y: tab.y, w: tab.width, h: tab.height + TAB_GAP, edge: None }
}

/// The band over the tab of the window `label`, when it is small by default and its page sent the tab.
pub fn tab_region(label: &str) -> Option<RectPx> {
    let kind = FloatKind::of_window(label).filter(|_| on(label))?;
    with(kind, |l| l.tab).map(tab_band)
}

/// The poll's look at the window `label`: whether the pointer is over its body (a hit region that takes it) or its tab.
/// Its page hears each change.
pub fn pointer<R: Runtime>(app: &AppHandle<R>, label: &str, inside: bool) {
    let Some(kind) = FloatKind::of_window(label).filter(|_| on(label)) else { return };
    if with(kind, |l| std::mem::replace(&mut l.inside, inside) != inside) {
        if inside {
            *LAST_OVER.lock().unwrap_or_else(|p| p.into_inner()) = Some(kind);
        }
        let _ = app.emit_to(label, POINTER_EVENT, PointerNews { inside });
    }
}

/// The person let go of `label` after dragging it from `from`: onto the margin line near an edge or a corner and back
/// onto its display, in a short glide (none under Reduce Motion), and that place kept for the display. A press that moved
/// nothing keeps nothing. False for a window not small by default (its old rule then).
pub fn dropped<R: Runtime>(app: &AppHandle<R>, label: &str, from: Option<(i32, i32)>) -> bool {
    let Some(kind) = FloatKind::of_window(label).filter(|_| on(label)) else { return false };
    let Some(window) = app.get_webview_window(label) else { return true };
    let Some((at, _)) = super::frame_of(&window) else { return true };
    if from == Some(at) {
        return true;
    }
    let Some(on) = placed(&window) else { return true };
    let body = compact::snapped(on.body, on.work);
    keep(app, kind, &on, body, with(kind, |l| l.size));
    let (to, _) = compact::frame_on(body, on.area, on.unit);
    if to != at {
        tauri::async_runtime::spawn(glide(window, at, to));
    }
    true
}

/// The steps of a glide from `from` to `to` (pure): eased over [`super::geometry::GLIDE_MS`] as the pill's, or one jump
/// under Reduce Motion.
pub fn glide_steps(from: (i32, i32), to: (i32, i32), reduce_motion: bool) -> Vec<(i32, i32)> {
    super::geometry::glide_path(from, to, if reduce_motion { 1 } else { GLIDE_STEPS })
}

const GLIDE_STEPS: usize = 9;

async fn glide<R: Runtime>(window: WebviewWindow<R>, from: (i32, i32), to: (i32, i32)) {
    let pause = Duration::from_millis(super::geometry::GLIDE_MS / GLIDE_STEPS as u64);
    for step in glide_steps(from, to, reduce_motion()) {
        super::put(&window, step);
        if step != to {
            tokio::time::sleep(pause).await;
        }
    }
}

/// A corner of `label` was let go: its size within the limits (S in its language up to the display less its margins)
/// and on its display, that size and place kept, and its page told the size it now matches (none for one of its own).
/// False for a window not small by default (its old rule then).
pub fn let_go<R: Runtime>(app: &AppHandle<R>, label: &str) -> bool {
    let Some(kind) = FloatKind::of_window(label).filter(|_| on(label)) else { return false };
    let Some(window) = app.get_webview_window(label) else { return true };
    let Some(on) = placed(&window) else { return true };
    let urdu = with(kind, |l| l.urdu);
    let (body, size) = compact::let_go(kind, on.body, on.work, urdu);
    if body != on.body {
        put_body(&window, &on, body);
    }
    keep(app, kind, &on, body, size);
    with(kind, |l| l.size = size);
    tell_size(app, label, SizeNews { size, urdu });
    true
}

// ---- The pill (N2) -------------------------------------------------------------------------------------------------

/// The pill was built while the flag was on.
static PILL_ON: AtomicBool = AtomicBool::new(false);

/// The pill is being built: whether its window is the one for the small windows' look, as the cached flags say now; it
/// keeps that until it closes.
pub fn latch_pill<R: Runtime>(app: &AppHandle<R>) -> bool {
    let flag = app.try_state::<crate::AppState>().is_some_and(|state| crate::ui_flags::cached(&state).is_on(FLAG));
    PILL_ON.store(flag, Ordering::SeqCst);
    flag
}

/// The pill's window at 100 % text for `base` (its old size for the state it is in): built under the flag, as wide as
/// the open pill and its shadow ([`compact::pill_window`]), so its buttons opening never resize it; its height as before
/// (the menu and the warning row add theirs).
pub fn pill_frame(base: (f64, f64)) -> (f64, f64) {
    pill_frame_for(PILL_ON.load(Ordering::SeqCst), base)
}

/// [`pill_frame`] (pure).
pub fn pill_frame_for(on: bool, base: (f64, f64)) -> (f64, f64) {
    if on { (compact::pill_window().width, base.1) } else { base }
}

// ---- The window sizes' keys (N5) -----------------------------------------------------------------------------------

/// The window the pointer was last over while the keys are held; none before it came over either.
static LAST_OVER: Mutex<Option<FloatKind>> = Mutex::new(None);

/// Whether the keys are held.
static KEYS_HELD: AtomicBool = AtomicBool::new(false);
/// A change of the keys runs now ([`follow_keys_now`]): one at a time, with no lock held while it waits for the main
/// thread (holding a key does).
static KEYS_RUNNING: AtomicBool = AtomicBool::new(false);
/// A change asked for while one runs, for the one running to do next: 1 look again, 2 hold them again (new keys).
static KEYS_ASKED: std::sync::atomic::AtomicU8 = std::sync::atomic::AtomicU8::new(0);

/// The size a key gives (pure).
pub fn key_size(action: Action) -> Option<FloatSize> {
    match action {
        Action::SmallWindow => Some(FloatSize::S),
        Action::MediumWindow => Some(FloatSize::M),
        Action::LargeWindow => Some(FloatSize::L),
        _ => None,
    }
}

/// The window a key sizes (pure): the one of the two the pointer was last over while it shows, else the captions when
/// they show, else the card when it shows; none when neither shows.
pub fn key_target(last: Option<FloatKind>, captions: bool, assist: bool) -> Option<FloatKind> {
    let shows = |kind: FloatKind| if kind == FloatKind::Captions { captions } else { assist };
    last.filter(|kind| shows(*kind))
        .or_else(|| [FloatKind::Captions, FloatKind::Assist].into_iter().find(|kind| shows(*kind)))
}

/// The window `kind` is small by default and on the screen.
fn shows<R: Runtime>(app: &AppHandle<R>, kind: FloatKind) -> bool {
    on(label_of(kind)) && crate::lifecycle::on_screen(app, label_of(kind))
}

/// A size key was pressed: the window it is for ([`key_target`]) takes that size, as from its tab.
pub fn size_key(app: &AppHandle, action: Action) {
    let Some(size) = key_size(action) else { return };
    let last = *LAST_OVER.lock().unwrap_or_else(|p| p.into_inner());
    let Some(kind) = key_target(last, shows(app, FloatKind::Captions), shows(app, FloatKind::Assist)) else { return };
    let Some(window) = app.get_webview_window(label_of(kind)) else { return };
    if let Err(e) = set_size(&window, size, with(kind, |l| l.urdu)) {
        eprintln!("[echoledger] {} not sized by its key: {e}", label_of(kind));
    }
}

/// The captions or the card was built, shown or hidden: the size keys are held while either of them small by default
/// is on the screen, and let go once neither is. On a blocking thread (holding a key waits for the main thread); each
/// change reads the windows then, so the last one wins whatever order they run in.
pub fn follow_keys<R: Runtime>(app: &AppHandle<R>, label: &str) {
    if FloatKind::of_window(label).is_none() {
        return;
    }
    let Some(app) = (app as &dyn std::any::Any).downcast_ref::<AppHandle>().cloned() else { return };
    tauri::async_runtime::spawn_blocking(move || follow_keys_now(&app, false));
}

/// Settings changed the size keys (one of them, or all back to their defaults): held again with the new ones while a
/// window small by default shows.
pub fn keys_changed(app: &AppHandle) {
    let app = app.clone();
    tauri::async_runtime::spawn_blocking(move || follow_keys_now(&app, true));
}

/// What to do with the keys (pure): `Some(true)` hold them, `Some(false)` let them go, none leave them. `again`: their
/// keys changed in Settings, so held ones are held again.
pub fn keys_news(wanted: bool, held: bool, again: bool) -> Option<bool> {
    match (wanted, held) {
        (true, false) => Some(true),
        (true, true) if again => Some(true),
        (false, true) => Some(false),
        _ => None,
    }
}

/// Asks for a look at the keys; the change running (if any) does it next, else it runs here until nothing more is asked.
fn follow_keys_now(app: &AppHandle, again: bool) {
    KEYS_ASKED.fetch_or(if again { 3 } else { 1 }, Ordering::SeqCst);
    while !KEYS_RUNNING.swap(true, Ordering::SeqCst) {
        loop {
            let asked = KEYS_ASKED.swap(0, Ordering::SeqCst);
            if asked == 0 {
                break;
            }
            change_keys(app, asked & 2 != 0);
        }
        KEYS_RUNNING.store(false, Ordering::SeqCst);
        // Asked for after the last look and before letting go: taken up here (the asker saw this one running).
        if KEYS_ASKED.load(Ordering::SeqCst) == 0 {
            break;
        }
    }
}

/// Holds or lets go of the keys as the windows on the screen now want (only ever one run at a time).
fn change_keys(app: &AppHandle, again: bool) {
    let held = KEYS_HELD.load(Ordering::SeqCst);
    let wanted = shows(app, FloatKind::Captions) || shows(app, FloatKind::Assist);
    match keys_news(wanted, held, again) {
        Some(true) => {
            if !held {
                // A new stretch on the screen: no window was pointed at yet.
                *LAST_OVER.lock().unwrap_or_else(|p| p.into_inner()) = None;
            }
            for action in Action::WINDOW_SIZES {
                if let crate::shortcuts::Held::Taken = crate::shortcuts::register_live_only(app, action) {
                    eprintln!("[echoledger] the keys of \"{}\" are taken", action.title());
                }
            }
            KEYS_HELD.store(true, Ordering::SeqCst);
        }
        Some(false) => {
            for action in Action::WINDOW_SIZES {
                crate::shortcuts::unregister_live_only(app, action);
            }
            KEYS_HELD.store(false, Ordering::SeqCst);
        }
        None => {}
    }
}

/// Whether the system asks for less motion: a Mac's Reduce Motion, or Windows' "Animation effects" turned off.
pub fn reduce_motion() -> bool {
    #[cfg(target_os = "macos")]
    {
        objc2_app_kit::NSWorkspace::sharedWorkspace().accessibilityDisplayShouldReduceMotion()
    }
    #[cfg(windows)]
    {
        use windows::Win32::UI::WindowsAndMessaging::{SPI_GETCLIENTAREAANIMATION, SYSTEM_PARAMETERS_INFO_UPDATE_FLAGS, SystemParametersInfoW};
        let mut animate = windows::core::BOOL(1);
        // SAFETY: SPI_GETCLIENTAREAANIMATION writes one BOOL into the variable it is given, which lives through the call.
        let read = unsafe {
            SystemParametersInfoW(SPI_GETCLIENTAREAANIMATION, 0, Some((&raw mut animate).cast()), SYSTEM_PARAMETERS_INFO_UPDATE_FLAGS(0))
        };
        read.is_ok() && !animate.as_bool()
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    {
        false
    }
}

#[cfg(test)]
mod tests;
