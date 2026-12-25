//! The AppKit side of the overlays: what keeps them over full-screen meetings and in every Space, and the displays' usable
//! areas in points. AppKit answers only on the main thread, so each call goes there and waits for it (from the main
//! thread itself the task runs at once).
//!
//! Every floating window is a real non-activating panel (since v1.8.1). EchoLedger is a normal app with a Dock icon, and
//! since macOS 10.14 a plain window of such an app may not float over another app's full-screen window, while a
//! non-activating `NSPanel` may, and a click on it never makes EchoLedger the active app. tao builds every window as its
//! own `TaoWindow` (an `NSWindow` subclass), and once a window's content is in, AppKit's title bar and WebKit observe it
//! (KVO gives it a class of its own, `NSKVONotifying_TaoWindow`), after which its class must never change: KVO's records
//! are tied to it. So a floating window is a panel from its allocation on ([`build_as_panel`]): while it is built, on the
//! main thread, NSWindow's allocator hands tao an object of [`PANEL_CLASS`] (a subclass of `NSPanel` made once at
//! runtime) with TaoWindow's size. tao initialises it with NSWindow's own initialiser (a `super` call, so NSPanel's
//! initialiser overrides are skipped), and whatever observes it later observes a panel; what a floating panel needs is set
//! by [`make_panel`] (the non-activating style, the window server's activation setter, staying on screen when EchoLedger
//! is not active) and checked by tests/mac_appkit.rs and the smoke test. `NSPanel` adds no instance variables
//! to `NSWindow` and neither does the panel class, so tao's own state sits after NSWindow's part where tao puts it
//! (checked at runtime: a layout or a TaoWindow that ever differs leaves the window as it is, and the Mac check and the
//! smoke test say so). tao's window delegate and the capture flag (`sharingType`) are tao's and the privacy service's as
//! for any window.

use std::collections::{BTreeMap, BTreeSet};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Mutex, OnceLock, mpsc};
use std::time::Duration;

use objc2::runtime::{AnyClass, AnyObject, Bool, ClassBuilder, NSObjectProtocol, Sel};
use objc2::{MainThreadMarker, msg_send, sel};
use objc2_app_kit::{NSScreen, NSWindow, NSWindowCollectionBehavior, NSWindowStyleMask};
use tauri::{AppHandle, Runtime, WebviewWindow};

use super::geometry::{MAC_FLOATING_LEVEL, MAC_NONACTIVATING, MAC_OVERLAY_BEHAVIOUR, MAC_OVERLAY_LEVEL, MacRect, MacScreen, mac_follows_spaces, mac_on_screen, mac_overlay_style};
use crate::mac_check::WindowFacts;

/// The floating windows' class: a subclass of `NSPanel`, made once.
pub const PANEL_CLASS: &str = "EchoLedgerFloatingPanel";
/// The class tao builds every window with.
pub const TAO_WINDOW_CLASS: &str = "TaoWindow";

fn mac_rect(r: objc2_core_foundation::CGRect) -> MacRect {
    MacRect { x: r.origin.x, y: r.origin.y, w: r.size.width, h: r.size.height }
}

fn screens_now(mtm: MainThreadMarker) -> Vec<MacScreen> {
    NSScreen::screens(mtm).iter().map(|s| MacScreen { frame: mac_rect(s.frame()), visible: mac_rect(s.visibleFrame()), top_inset: s.safeAreaInsets().top }).collect()
}

/// The displays as AppKit reports them, the primary first (empty if the main thread did not answer in time).
pub fn screens<R: Runtime>(app: &AppHandle<R>) -> Vec<MacScreen> {
    let (tx, rx) = mpsc::channel();
    let _ = app.run_on_main_thread(move || {
        if let Some(mtm) = MainThreadMarker::new() {
            let _ = tx.send(screens_now(mtm));
        }
    });
    rx.recv_timeout(Duration::from_secs(2)).unwrap_or_default()
}

/// Whether `NSPanel` lays an object out as `NSWindow` does (pure over the runtime's answers): the same size and no
/// instance variables of its own, so an `NSWindow` (or `TaoWindow`) object can become a panel.
pub fn panel_layout_matches() -> bool {
    let (Some(panel), Some(window)) = (AnyClass::get(c"NSPanel"), AnyClass::get(c"NSWindow")) else { return false };
    panel.instance_size() == window.instance_size() && panel.instance_variables().is_empty()
}

/// Overlays never take the keyboard (`TaoWindow` answers what tao was told: never, for them).
extern "C-unwind" fn never(_panel: *mut AnyObject, _cmd: Sel) -> Bool {
    Bool::NO
}

/// The panel whose keyboard was asked for (its NSWindow's address; 0: none): the card while its Ask field is in use
/// (`overlay::keyboard`). Every other panel, and this one at any other time, never takes the keyboard.
static KEYBOARD: std::sync::atomic::AtomicUsize = std::sync::atomic::AtomicUsize::new(0);

/// The panel that takes the keyboard by a press in it, while it shows (its NSWindow's address; 0: none): the call
/// window. Nothing here ever makes it the key window; AppKit does, at the press.
static BY_CLICK: std::sync::atomic::AtomicUsize = std::sync::atomic::AtomicUsize::new(0);
/// The panel AppKit is handing a press to right now ([`send_event`]; 0: none).
static PRESSED: std::sync::atomic::AtomicUsize = std::sync::atomic::AtomicUsize::new(0);

/// Whether `panel` may take the keyboard (pure, the one rule): the card, whose keyboard was asked for (`asked`), and the
/// call window (`by_click`) at a press in it (`pressed`) and for as long as it then has the keyboard (`has_it`). Opening
/// a window, or a key window of ours that goes, never gives it to one; every other panel never takes it.
pub fn takes_keyboard(panel: usize, asked: usize, by_click: usize, pressed: usize, has_it: bool) -> bool {
    panel != 0 && (panel == asked || panel == by_click && (panel == pressed || has_it))
}

/// [`takes_keyboard`] as things stand now. On the main thread.
fn may_be_key(panel: &AnyObject) -> bool {
    // SAFETY: one of our panels, an NSWindow; asked on the main thread, it only answers.
    let has_it: bool = unsafe { msg_send![panel, isKeyWindow] };
    let [asked, by_click, pressed] = [&KEYBOARD, &BY_CLICK, &PRESSED].map(|address| address.load(Ordering::SeqCst));
    takes_keyboard(panel as *const AnyObject as usize, asked, by_click, pressed, has_it)
}

/// A press in `window` gives it the keyboard from now on (`on`), as a non-activating panel: the app in front stays the
/// active one. `off`: not any more, and if it has the keyboard it gives it back, as [`keyboard`] does.
pub fn keyboard_by_click<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        let address = pointer as usize;
        if on {
            BY_CLICK.store(address, Ordering::SeqCst);
            return;
        }
        let _ = BY_CLICK.compare_exchange(address, 0, Ordering::SeqCst, Ordering::SeqCst);
        // SAFETY: the window's own NSWindow (alive while `target` is), on the main thread.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        if ns_window.isKeyWindow() {
            ns_window.orderOut(None);
            ns_window.orderFrontRegardless();
        }
    });
}

/// The card is gone: no panel takes the keyboard (one made later at the same address never could).
pub fn forget_keyboard() {
    KEYBOARD.store(0, Ordering::SeqCst);
}

/// `canBecomeKeyWindow`: no, but for the panel whose keyboard was asked for, while it is, and the call window at a press.
extern "C-unwind" fn key_when_asked(panel: *mut AnyObject, _cmd: Sel) -> Bool {
    // SAFETY: AppKit asks one of our panels, alive for the call.
    Bool::new(unsafe { panel.as_ref() }.is_some_and(may_be_key))
}

/// The card's Ask field is in use (`on`): its panel becomes the key window, so the field takes typing. It stays a
/// non-activating panel, so the app in front stays the active app (its menu bar, its window in front of the others).
/// Done with (`off`): the panel never takes the keyboard again, and if it has it, it gives it back. AppKit has no call
/// for that (`resignKeyWindow` is only AppKit's own), so the panel leaves the screen and comes back at once, in the same
/// run of the main loop (never drawn without it), in front as it was: the window server gives the keyboard to the app in
/// front's own window as soon as the key window is gone.
pub fn keyboard<R: Runtime>(window: &WebviewWindow<R>, on: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        let address = pointer as usize;
        // SAFETY: the window's own NSWindow (alive while `target` is), on the main thread.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        if on {
            KEYBOARD.store(address, Ordering::SeqCst);
            ns_window.makeKeyWindow();
        } else if KEYBOARD.compare_exchange(address, 0, Ordering::SeqCst, Ordering::SeqCst).is_ok() && ns_window.isKeyWindow() {
            ns_window.orderOut(None);
            ns_window.orderFrontRegardless();
            // Back in front of the floating windows it was over: the stack puts them in order again.
            super::restack_later(tauri::Manager::app_handle(&target));
        }
    });
}

/// `NSEventTypeLeftMouseDown`, `NSEventTypeLeftMouseUp` and `NSEventTypeLeftMouseDragged`.
const LEFT_MOUSE_DOWN: usize = 1;
const LEFT_MOUSE_UP: usize = 2;
pub const LEFT_MOUSE_DRAGGED: usize = 6;

/// The panel the pill's drag was asked for (its NSWindow's address; 0: none). AppKit's drag needs the press's own event,
/// which a request that came through the page no longer has (`drag_window` then finds no current event and does
/// nothing), so the panel starts it itself at the held press's next move.
static DRAG_ARMED: std::sync::atomic::AtomicUsize = std::sync::atomic::AtomicUsize::new(0);

/// The next move of the press held on `window` starts the system's drag of it.
pub fn arm_drag<R: Runtime>(window: &WebviewWindow<R>) {
    if let Ok(pointer) = window.ns_window() {
        DRAG_ARMED.store(pointer as usize, Ordering::SeqCst);
    }
}

/// The press was let go: nothing starts a drag any more.
pub fn disarm_drag() {
    DRAG_ARMED.store(0, Ordering::SeqCst);
}

/// Whether `panel` starts the system's drag at an event of `kind` (pure): the drag was asked for this panel and the
/// held press moves.
pub fn drags_now(armed: usize, panel: usize, kind: usize) -> bool {
    armed != 0 && armed == panel && kind == LEFT_MOUSE_DRAGGED
}

/// `TaoWindow`'s own `sendEvent:`: a window moved by its background starts the drag on a left mouse down (a web view
/// would take it otherwise), and the pill whose drag was asked for starts it at the press's next move (`arm_drag`);
/// then the event goes on as usual.
extern "C-unwind" fn send_event(panel: *mut AnyObject, _cmd: Sel, event: *mut AnyObject) {
    let address = panel as usize;
    // SAFETY: AppKit sends `sendEvent:` to one of our panels with an NSEvent, on the main thread.
    let (Some(superclass), Some(panel), Some(event)) = (AnyClass::get(c"NSPanel"), unsafe { panel.as_ref() }, unsafe { event.as_ref() }) else { return };
    // SAFETY: as above.
    unsafe {
        let kind: usize = msg_send![event, type];
        let movable: bool = msg_send![panel, isMovableByWindowBackground];
        if kind == LEFT_MOUSE_DOWN && movable {
            let _: () = msg_send![panel, performWindowDragWithEvent: event];
        }
        if drags_now(DRAG_ARMED.load(Ordering::SeqCst), address, kind) && DRAG_ARMED.compare_exchange(address, 0, Ordering::SeqCst, Ordering::SeqCst).is_ok() {
            // The drag goes from where the pointer is now, as a press there: the pill does not jump.
            if let Some(class) = AnyClass::get(c"NSEvent") {
                let location: objc2_foundation::NSPoint = msg_send![event, locationInWindow];
                let flags: usize = msg_send![event, modifierFlags];
                let timestamp: f64 = msg_send![event, timestamp];
                let number: isize = msg_send![event, windowNumber];
                let press: *mut AnyObject = msg_send![class, mouseEventWithType: LEFT_MOUSE_DOWN, location: location, modifierFlags: flags, timestamp: timestamp, windowNumber: number, context: std::ptr::null_mut::<AnyObject>(), eventNumber: 0isize, clickCount: 1isize, pressure: 1.0f32];
                let start = if press.is_null() { event as *const AnyObject } else { press as *const AnyObject };
                let _: () = msg_send![panel, performWindowDragWithEvent: start];
            }
        }
        if kind == LEFT_MOUSE_UP {
            let _ = DRAG_ARMED.compare_exchange(address, 0, Ordering::SeqCst, Ordering::SeqCst);
        }
        // AppKit asks `canBecomeKeyWindow` inside this call: a press is known as one for just that long.
        PRESSED.store(if kind == LEFT_MOUSE_DOWN { address } else { 0 }, Ordering::SeqCst);
        let _: () = msg_send![super(panel, superclass), sendEvent: event];
        PRESSED.store(0, Ordering::SeqCst);
    }
}

/// AppKit's `NSCursorFrameResizePosition` of an edge or corner (pure): top 1, left 2, bottom 4, right 8, a corner both.
pub fn frame_resize_position(edge: super::place::Edge) -> usize {
    let (x, y) = edge.sides();
    let across = match x {
        -1 => 2,
        1 => 8,
        _ => 0,
    };
    let down = match y {
        -1 => 1,
        1 => 4,
        _ => 0,
    };
    across | down
}

/// The arrows a Mac before macOS 15 shows for an edge (pure): up-down on the top and the bottom, left-right on the sides;
/// a corner has no diagonal ones there, so it shows its nearer side's (`rows`: nearer the top or bottom).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum OlderArrows {
    UpDown,
    LeftRight,
}

pub fn older_arrows(edge: super::place::Edge, rows: bool) -> OlderArrows {
    match edge.sides() {
        (0, _) => OlderArrows::UpDown,
        (_, 0) => OlderArrows::LeftRight,
        _ if rows => OlderArrows::UpDown,
        _ => OlderArrows::LeftRight,
    }
}

/// Shows the system's resize arrows for `edge` (none: the usual arrow). The captions and the card are panels that are
/// never key, so their page's own cursors never show: the click-through poll sets these while the pointer is over one
/// of their edges or corners, or one is pulled.
pub fn show_resize_cursor<R: Runtime>(app: &AppHandle<R>, edge: Option<super::place::Edge>, rows: bool) {
    let _ = app.run_on_main_thread(move || {
        let Some(class) = AnyClass::get(c"NSCursor") else { return };
        // SAFETY: NSCursor's class methods, on the main thread; each answer is checked before it is used.
        unsafe {
            let cursor: *mut AnyObject = match edge {
                None => msg_send![class, arrowCursor],
                Some(edge) => {
                    let frame: bool = msg_send![class, respondsToSelector: sel!(frameResizeCursorFromPosition:inDirections:)];
                    if frame {
                        // Both ways (NSCursorFrameResizeDirectionsAll): the window grows and shrinks from there.
                        msg_send![class, frameResizeCursorFromPosition: frame_resize_position(edge), inDirections: 3usize]
                    } else {
                        match older_arrows(edge, rows) {
                            OlderArrows::UpDown => msg_send![class, resizeUpDownCursor],
                            OlderArrows::LeftRight => msg_send![class, resizeLeftRightCursor],
                        }
                    }
                }
            };
            if let Some(cursor) = cursor.as_ref() {
                let _: () = msg_send![cursor, set];
            }
        }
    });
}

/// The panel class, made the first time it is asked for; none when this macOS lays `NSPanel` out unlike `NSWindow`.
fn panel_class() -> Option<&'static AnyClass> {
    static CLASS: OnceLock<Option<&'static AnyClass>> = OnceLock::new();
    *CLASS.get_or_init(|| {
        if !panel_layout_matches() {
            return None;
        }
        let name = std::ffi::CString::new(PANEL_CLASS).ok()?;
        if let Some(made) = AnyClass::get(&name) {
            return Some(made);
        }
        let mut builder = ClassBuilder::new(&name, AnyClass::get(c"NSPanel")?)?;
        // SAFETY: each function has the signature of the method it answers (BOOL from self and _cmd; void from self,
        // _cmd and an NSEvent).
        unsafe {
            builder.add_method(sel!(canBecomeKeyWindow), key_when_asked as extern "C-unwind" fn(*mut AnyObject, Sel) -> Bool);
            builder.add_method(sel!(canBecomeMainWindow), never as extern "C-unwind" fn(*mut AnyObject, Sel) -> Bool);
            builder.add_method(sel!(sendEvent:), send_event as extern "C-unwind" fn(*mut AnyObject, Sel, *mut AnyObject));
        }
        Some(builder.register())
    })
}

/// The methods `TaoWindow` (tao 0.37) has of its own, and the panel class answers alike.
pub const TAO_WINDOW_METHODS: [&str; 3] = ["canBecomeKeyWindow", "canBecomeMainWindow", "sendEvent:"];

/// Whether a window of `class` may become a panel (pure over the runtime): its own methods are exactly
/// [`TAO_WINDOW_METHODS`] (so no `dealloc` and nothing else the panel class would skip), and its own state needs no
/// cleaning up. objc2 keeps such a class's Rust state in one instance variable, `ivars` (tao's: whether the window may
/// take the keyboard), and adds a `drop_flag` and a `dealloc` only for state that needs dropping. A tao update that
/// changes any of this leaves the window as it is, and the Mac check says so.
pub fn tao_window_shape(class: &AnyClass) -> Result<(), String> {
    let mut methods: Vec<String> = class.instance_methods().iter().map(|m| m.name().name().to_string_lossy().into_owned()).collect();
    methods.sort();
    if methods != TAO_WINDOW_METHODS {
        return Err(format!("its class has the methods {}", methods.join(", ")));
    }
    let state: Vec<String> = class.instance_variables().iter().map(|v| v.name().to_string_lossy().into_owned()).collect();
    if state.iter().any(|name| name != "ivars") {
        return Err(format!("its class keeps state that needs cleaning up ({})", state.join(", ")));
    }
    Ok(())
}

/// The window server is told a click on a panel must not activate EchoLedger through this setter (`make_panel`).
const PREVENTS_ACTIVATION: &str = "_setPreventsActivation:";

/// Makes an overlay a non-activating panel (main thread): its class becomes [`PANEL_CLASS`], its style gets
/// `NonactivatingPanel`, and it stays on screen when EchoLedger is not the active app. A window of any other class than
/// tao's, or of a tao class shaped otherwise than [`tao_window_shape`] expects, is left as it is and the reason returned.
pub fn make_panel(window: &NSWindow) -> Result<(), String> {
    let class = panel_class().ok_or("NSPanel is laid out unlike NSWindow on this macOS")?;
    let object: &AnyObject = window.as_ref();
    let isa = object.class();
    // What the object is to everyone else: KVO's own subclass answers `class` with the class it was made for.
    let base = class_of(object);
    if !std::ptr::eq(base, class) {
        let name = base.name().to_string_lossy().into_owned();
        if name != TAO_WINDOW_CLASS || base.instance_size() < class.instance_size() {
            return Err(format!("left as {name}"));
        }
        tao_window_shape(base).map_err(|why| format!("left as {name}: {why}"))?;
        if !std::ptr::eq(isa, base) {
            // Observed (AppKit's title bar and WebKit observe a window once its content is in): KVO's records are tied
            // to the class they were made under, so the class never changes now. A floating window is built as a panel
            // from the start instead (`build_as_panel`); one that was not is left as it is.
            return Err(format!("left as {}: observed, so it must be built as a panel from the start", isa.name().to_string_lossy()));
        }
        // SAFETY: on the main thread, a TaoWindow (an NSWindow whose own state comes after NSWindow's and needs no
        // cleaning up), observed by nothing, becomes a panel class whose objects are exactly NSWindow's layout
        // (`panel_layout_matches`), so every byte it reads is there.
        unsafe { objc2::ffi::object_setClass((object as *const AnyObject).cast_mut(), class) };
    }
    window.setStyleMask(NSWindowStyleMask(mac_overlay_style(window.styleMask().0)));
    // NSPanel's own initialiser never ran for this panel (its class changed after AppKit made it, or tao's `super` call to
    // NSWindow's initialiser skipped it), so the window server was never told that a click must not activate EchoLedger:
    // the setter NSPanel uses, when this macOS has it (tauri-nspanel does the same).
    if window.respondsToSelector(sel!(_setPreventsActivation:)) {
        // SAFETY: the selector exists on this window (asked just above) and takes a BOOL.
        unsafe {
            let _: () = msg_send![window, _setPreventsActivation: Bool::YES];
        }
    } else {
        static SAID: AtomicBool = AtomicBool::new(false);
        if !SAID.swap(true, Ordering::SeqCst) {
            eprintln!("[echoledger] this macOS has no {PREVENTS_ACTIVATION}: a click on the recording controls or the captions may bring EchoLedger to the front");
        }
    }
    window.setHidesOnDeactivate(false);
    Ok(())
}

/// The class an object says it is (`[object class]`): its own, or for one KVO observes, the class KVO made its class for.
pub fn class_of(object: &AnyObject) -> &'static AnyClass {
    // SAFETY: `class` is NSObject's, answered by every object here.
    let class: *const AnyClass = unsafe { msg_send![object, class] };
    // SAFETY: `class` never answers nil.
    unsafe { &*class }
}

/// The name KVO gives the class it makes for observed objects of `class`.
pub fn kvo_name(class: &AnyClass) -> String {
    format!("NSKVONotifying_{}", class.name().to_string_lossy())
}

thread_local! {
    /// [`build_as_panel`] runs on this (the main) thread, and the TaoWindow it asks for is still to come.
    static BUILDING: std::cell::Cell<bool> = const { std::cell::Cell::new(false) };
    static NEXT_IS_PANEL: std::cell::Cell<bool> = const { std::cell::Cell::new(false) };
}

/// NSWindow's own `allocWithZone:` implementation, kept for every thread (set before the first swap, never cleared): any
/// thread that allocates a window while [`allocate`] stands in reaches the real allocator.
static ORIGINAL: std::sync::atomic::AtomicUsize = std::sync::atomic::AtomicUsize::new(0);

type AllocWithZone = extern "C-unwind" fn(*const AnyClass, Sel, *mut std::ffi::c_void) -> *mut AnyObject;

/// `+[NSWindow allocWithZone:]` while [`build_as_panel`] runs: every window is allocated by NSWindow's own allocator as
/// before, except the one TaoWindow asked for on the main thread, which is allocated as the panel class with TaoWindow's
/// size (tao's own state goes after NSWindow's part), a panel before anything can observe it.
extern "C-unwind" fn allocate(class: *const AnyClass, cmd: Sel, zone: *mut std::ffi::c_void) -> *mut AnyObject {
    // SAFETY: the runtime passes the class being allocated.
    let asked = unsafe { class.as_ref() };
    let wanted = NEXT_IS_PANEL.with(|next| next.get()) && asked.is_some_and(|c| c.name().to_bytes() == TAO_WINDOW_CLASS.as_bytes() && tao_window_shape(c).is_ok());
    if wanted && let (Some(tao), Some(panel)) = (asked, panel_class()) && tao.instance_size() >= panel.instance_size() {
        NEXT_IS_PANEL.with(|next| next.set(false));
        // SAFETY: a zeroed object of the panel class with room for TaoWindow's own state after NSWindow's part, as
        // `alloc` returns it (+1, uninitialised).
        return unsafe { objc2::ffi::class_createInstance(panel, tao.instance_size() - panel.instance_size()) };
    }
    let original = ORIGINAL.load(Ordering::SeqCst);
    // SAFETY: NSWindow's own `allocWithZone:` (stored before `allocate` was ever swapped in, never cleared), called as the
    // runtime would.
    unsafe { std::mem::transmute::<usize, AllocWithZone>(original)(class, cmd, zone) }
}

/// NSWindow's own `allocWithZone:` (a method of NSWindow's metaclass itself, never the one it inherits from NSObject,
/// which every class uses); none when NSWindow has none of its own on this macOS.
pub fn nswindow_own_allocator() -> Option<&'static objc2::runtime::Method> {
    let window = AnyClass::get(c"NSWindow")?.metaclass();
    let own = window.instance_methods().iter().any(|m| m.name() == sel!(allocWithZone:));
    // The method found is NSWindow's own (asked just above), so its lookup lands on it.
    own.then(|| window.instance_method(sel!(allocWithZone:))).flatten()
}

/// Puts NSWindow's own allocator back when the build ends, also if it panics.
struct Restore(*const objc2::runtime::Method);

impl Drop for Restore {
    fn drop(&mut self) {
        // SAFETY: the method swapped in `build_as_panel`, given back its own implementation on the main thread.
        unsafe { objc2::ffi::method_setImplementation(self.0, std::mem::transmute::<usize, objc2::runtime::Imp>(ORIGINAL.load(Ordering::SeqCst))) };
        BUILDING.with(|b| b.set(false));
        NEXT_IS_PANEL.with(|next| next.set(false));
    }
}

/// Runs `build` on the main thread so the TaoWindow it builds is a floating panel from its allocation on: for the
/// length of the call NSWindow's own `allocWithZone:` is [`allocate`], then its own again. Only a method NSWindow owns is
/// swapped (never NSObject's, which every class allocates with); off the main thread, nested, or without that method it
/// runs as it is, and `make_panel`, the Mac check and the smoke test say what it got.
pub fn build_as_panel<T>(build: impl FnOnce() -> T) -> T {
    let (Some(method), false, Some(_)) = (nswindow_own_allocator(), BUILDING.with(|b| b.get()) || MainThreadMarker::new().is_none(), panel_class()) else {
        return build();
    };
    let ours: AllocWithZone = allocate;
    let original = method.implementation() as usize;
    // Kept for every thread before `allocate` can run anywhere.
    if original != ours as usize {
        ORIGINAL.store(original, Ordering::SeqCst);
    }
    let method = method as *const objc2::runtime::Method;
    // SAFETY: `ours` has `allocWithZone:`'s signature and calls the implementation it replaces for every other window.
    unsafe { objc2::ffi::method_setImplementation(method, std::mem::transmute::<AllocWithZone, objc2::runtime::Imp>(ours)) };
    let _restore = Restore(method);
    BUILDING.with(|b| b.set(true));
    NEXT_IS_PANEL.with(|next| next.set(true));
    build()
}

/// [`build_as_panel`] on the main thread, waited for (from the main thread itself it runs at once). None when the main
/// thread is gone.
pub fn build_on_main_as_panel<R: Runtime, T: Send + 'static>(app: &AppHandle<R>, build: impl FnOnce() -> T + Send + 'static) -> Option<T> {
    if MainThreadMarker::new().is_some() {
        return Some(build_as_panel(build));
    }
    let (tx, rx) = mpsc::channel();
    app.run_on_main_thread(move || {
        let _ = tx.send(build_as_panel(build));
    })
    .ok()?;
    rx.recv().ok()
}

/// Whether `make_panel` told the window server about this window (pure over the runtime): it is a panel of
/// [`PANEL_CLASS`] and the setter is there (`make_panel` always sends it then).
fn activation_setter_applied(window: &NSWindow) -> bool {
    panel_class().is_some_and(|class| std::ptr::eq(class_of(window.as_ref()), class)) && window.respondsToSelector(sel!(_setPreventsActivation:))
}

/// Above full-screen windows and in every Space. `always_on_top` and `visible_on_all_workspaces` alone give the floating
/// level and no full-screen behaviour, which a full-screen Zoom window covers. Hide Others leaves overlays alone too. A
/// non-activating panel ([`make_panel`]): a click never brings EchoLedger in front of the meeting, and a normal app's
/// window may float over another app's full-screen window. Out of the Window menu and the Dock icon's list of windows:
/// the main window is the one window people pick there (⌘Tab lists apps, and EchoLedger once). On screen already, it
/// is ordered in again as a panel, so the window server places it as one; one the privacy service took off stays off.
pub fn keep_above_everything<R: Runtime>(window: &WebviewWindow<R>) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        // SAFETY: Tauri hands out the window's own NSWindow, alive while `target` is, on the main thread here.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        if let Err(why) = make_panel(ns_window) {
            eprintln!("[echoledger] the {} is not a floating panel: {why}", crate::privacy::window_name(target.label()));
        }
        ns_window.setLevel(MAC_OVERLAY_LEVEL);
        ns_window.setCollectionBehavior(NSWindowCollectionBehavior(MAC_OVERLAY_BEHAVIOUR));
        ns_window.setCanHide(false);
        ns_window.setExcludedFromWindowsMenu(true);
        if ns_window.isVisible() {
            ns_window.orderOut(None);
            ns_window.orderFrontRegardless();
        }
    });
}

/// Each floating window as its build left it: on the screen and not see-through (label → true), for the smoke test.
static SEEN_AT_BUILD: Mutex<BTreeMap<String, bool>> = Mutex::new(BTreeMap::new());

/// How each floating window came on: by the fallback's time (label → true) or when its page said it drew (false).
static SHOWN_BY_FALLBACK: Mutex<BTreeMap<String, bool>> = Mutex::new(BTreeMap::new());

/// The floating windows that show only something drawn in them now (a dictation, an after-call card, a Record? prompt):
/// with nothing in them they are off the screen, not only see-through ([`LEFT`]). The pill, the captions and the card
/// keep their own way.
pub const OFF_WHEN_EMPTY: [&str; 3] = [super::DICTATION, super::REVIEW, super::MIC_PROMPT];

/// The windows of [`OFF_WHEN_EMPTY`] off the screen now with nothing in them: ordered out when built and when emptied
/// ([`see_through`]), ordered in only by [`show_drawn`]. A see-through window that stayed ordered in still stood in the
/// window list over the top right of the screen and took clicks meant for the windows under it (BA-12, BA-13).
static LEFT: Mutex<BTreeSet<String>> = Mutex::new(BTreeSet::new());

/// How long an emptied window stays ordered in, see-through, before it leaves the screen ([`see_through`]): long enough
/// for WebKit to draw it empty, so it never comes back showing what it showed last.
pub const LEAVE_AFTER: Duration = Duration::from_millis(300);

/// Whether `label` is off the screen now with nothing in it ([`LEFT`]).
pub fn left_empty(label: &str) -> bool {
    LEFT.lock().unwrap_or_else(|p| p.into_inner()).contains(label)
}

/// A floating window is see-through (alpha 0) from its build until its page has drawn ([`show_drawn`]). Ordered in
/// before WebKit drew its page, a window showed as a flat grey box (4 to 6 s on a busy Mac in a smoke run). Called on
/// the main thread right after the build, before the run loop draws a first frame; whether the window is ordered in or
/// out stays the builder's and the privacy service's, but for the windows of [`OFF_WHEN_EMPTY`]: built with nothing in
/// them, they start off the screen.
pub fn unseen_until_drawn<R: Runtime>(window: &WebviewWindow<R>) {
    let Ok(pointer) = window.ns_window() else { return };
    // SAFETY: Tauri hands out the window's own NSWindow, alive while `window` is; this runs on the main thread.
    let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
    ns_window.setAlphaValue(0.0);
    if OFF_WHEN_EMPTY.contains(&window.label()) {
        LEFT.lock().unwrap_or_else(|p| p.into_inner()).insert(window.label().to_string());
        ns_window.orderOut(None);
    }
}

/// Keeps how a floating window stands at the end of its build (on the main thread, before a first frame): seen when it
/// is on the screen and not see-through. The smoke test fails on one that was.
pub fn note_built<R: Runtime>(window: &WebviewWindow<R>) {
    let Ok(pointer) = window.ns_window() else { return };
    // SAFETY: as in `unseen_until_drawn`.
    let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
    let seen = ns_window.isVisible() && ns_window.alphaValue() > 0.0;
    SEEN_AT_BUILD.lock().unwrap_or_else(|p| p.into_inner()).insert(window.label().to_string(), seen);
    // A window built again under its label comes on again, its own way.
    SHOWN_BY_FALLBACK.lock().unwrap_or_else(|p| p.into_inner()).remove(window.label());
}

/// Its page has drawn (`lifecycle::ready`), or it waited long enough (`by_fallback`): the floating window shows. The
/// first of the two is kept for the smoke test, which fails on the fallback.
pub fn show_drawn<R: Runtime>(window: &WebviewWindow<R>, by_fallback: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        if ns_window.alphaValue() < 1.0 {
            ns_window.setAlphaValue(1.0);
            SHOWN_BY_FALLBACK.lock().unwrap_or_else(|p| p.into_inner()).insert(target.label().to_string(), by_fallback);
        }
        // Off the screen with nothing in it ([`LEFT`]): back on, in front of the other floating windows, unless the
        // privacy service keeps its kind off now (a whole-screen share, Hide EchoLedger windows); then it comes back with
        // the rest.
        let back = LEFT.lock().unwrap_or_else(|p| p.into_inner()).remove(target.label());
        if back && !crate::privacy::keeps_off(tauri::Manager::app_handle(&target), target.label()) {
            ns_window.orderFrontRegardless();
        }
    });
}

/// The after-call window or the Record? prompt's has nothing drawn in it any more (`overlay::regions_drawn`), or a
/// dictation ended (`overlay::set_overlay_visible`): see-through at once, and off the screen [`LEAVE_AFTER`] later
/// ([`LEFT`]) unless something was drawn in it meanwhile, so an empty frame never stands on the screen or takes a click.
/// It comes back only through [`show_drawn`].
pub fn see_through<R: Runtime>(window: &WebviewWindow<R>) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        if ns_window.alphaValue() > 0.0 {
            ns_window.setAlphaValue(0.0);
        }
        if OFF_WHEN_EMPTY.contains(&target.label()) {
            LEFT.lock().unwrap_or_else(|p| p.into_inner()).insert(target.label().to_string());
        }
    });
    if !OFF_WHEN_EMPTY.contains(&window.label()) {
        return;
    }
    let later = window.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(LEAVE_AFTER).await;
        let target = later.clone();
        let _ = later.run_on_main_thread(move || {
            let Ok(pointer) = target.ns_window() else { return };
            // SAFETY: as in `keep_above_everything`.
            let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
            if left_empty(target.label()) && ns_window.alphaValue() == 0.0 {
                ns_window.orderOut(None);
            }
        });
    });
}

/// How a window stands, for the Mac check, the smoke test and "Copy diagnostics": an overlay (a floating panel), or the
/// main window (a titled window with its buttons, never a panel: `smoke::main_window_problem`).
pub fn window_facts<R: Runtime>(window: &WebviewWindow<R>, label: &'static str) -> Option<WindowFacts> {
    let (tx, rx) = mpsc::channel();
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let (Some(mtm), Ok(pointer)) = (MainThreadMarker::new(), target.ns_window()) else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        let object: &AnyObject = ns_window.as_ref();
        let style = ns_window.styleMask().0 as u64;
        let is_panel = AnyClass::get(c"NSPanel").is_some_and(|panel| ns_window.isKindOfClass(panel));
        let _ = tx.send(WindowFacts {
            label,
            exists: true,
            visible: ns_window.isVisible(),
            on_screen: mac_on_screen(&mac_rect(ns_window.frame()), &screens_now(mtm)),
            level_ok: ns_window.level() >= MAC_FLOATING_LEVEL,
            spaces_ok: mac_follows_spaces(ns_window.collectionBehavior().0),
            class: object.class().name().to_string_lossy().into_owned(),
            style,
            // Never key, but for the card while its Ask field has the keyboard, and the call window ([`takes_keyboard`]).
            panel: is_panel && style & MAC_NONACTIVATING as u64 != 0 && (!ns_window.canBecomeKeyWindow() || may_be_key(object)),
            ns_panel: is_panel,
            activation_setter: activation_setter_applied(ns_window),
            sharing: ns_window.sharingType().0 as u64,
            server_sharing: crate::privacy::window_server_sharing(ns_window.windowNumber() as i64),
            clear: !ns_window.isOpaque() && ns_window.backgroundColor().alphaComponent() == 0.0,
            shown: ns_window.alphaValue() >= 1.0,
            seen_before_drawn: SEEN_AT_BUILD.lock().unwrap_or_else(|p| p.into_inner()).get(label).copied().unwrap_or(false),
            shown_by_fallback: SHOWN_BY_FALLBACK.lock().unwrap_or_else(|p| p.into_inner()).get(label).copied().unwrap_or(false),
        });
    });
    rx.recv_timeout(Duration::from_secs(2)).ok()
}

/// Whether a window's Space is the one in view (on the display it is on): a window can have the focus on another.
pub fn on_space_in_view<R: Runtime>(window: &WebviewWindow<R>) -> bool {
    let (tx, rx) = mpsc::channel();
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        let _ = tx.send(ns_window.isOnActiveSpace());
    });
    rx.recv_timeout(Duration::from_secs(2)).unwrap_or(false)
}

/// Puts a window's top-left at `at` (points, y going down from the primary display's top, as windows are placed) with the
/// inner `size` (points) in one step (`setFrame:display:`), so it is never drawn at its new size in its old place.
pub fn set_frame<R: Runtime>(window: &WebviewWindow<R>, at: (i32, i32), size: (f64, f64)) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let (Some(mtm), Ok(pointer)) = (MainThreadMarker::new(), target.ns_window()) else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        let Some(primary) = NSScreen::screens(mtm).iter().next().map(|s| s.frame()) else { return };
        let content = objc2_core_foundation::CGRect::new(objc2_core_foundation::CGPoint::new(0.0, 0.0), objc2_core_foundation::CGSize::new(size.0, size.1));
        let frame = ns_window.frameRectForContentRect(content);
        let top = primary.origin.y + primary.size.height - f64::from(at.1);
        let origin = objc2_core_foundation::CGPoint::new(f64::from(at.0), top - frame.size.height);
        ns_window.setFrame_display(objc2_core_foundation::CGRect::new(origin, frame.size), true);
    });
}

/// Puts a window's top-left at `at` (points, y going down from the primary display's top), as a task on the main thread
/// in the queue every frame read (`outer_position`, `outer_size`) goes through: a read asked for after it reads where
/// the window went. tao's own move (`set_position`) is handed on to the main dispatch queue and lands after the reads
/// already queued: on a busy Intel Mac the after-call window went beside the pill where the pill was built (the middle
/// of the screen) and a restack read windows before their moves landed, leaving the captions over the after-call
/// window (smoke runs 50427600186 and 51068797593) and the Live Assist card over the Record? prompt (51036953231).
pub fn set_top_left<R: Runtime>(window: &WebviewWindow<R>, at: (i32, i32)) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let (Some(mtm), Ok(pointer)) = (MainThreadMarker::new(), target.ns_window()) else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        let Some(primary) = NSScreen::screens(mtm).iter().next().map(|s| s.frame()) else { return };
        let top = primary.origin.y + primary.size.height - f64::from(at.1);
        ns_window.setFrameTopLeftPoint(objc2_core_foundation::CGPoint::new(f64::from(at.0), top));
    });
}

/// Gives a window the inner `size` (points), its top-left staying where it is (as on Windows), as a main-thread task in
/// order with the frame reads ([`set_top_left`]): tao's `set_size` is handed on to the main dispatch queue too, and
/// AppKit's `setContentSize:` keeps the bottom-left, so a window grown there moved up after its place was worked out.
pub fn set_inner_size<R: Runtime>(window: &WebviewWindow<R>, size: (f64, f64)) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        let before = ns_window.frame();
        let content = objc2_core_foundation::CGRect::new(objc2_core_foundation::CGPoint::new(0.0, 0.0), objc2_core_foundation::CGSize::new(size.0, size.1));
        let frame = ns_window.frameRectForContentRect(content);
        let top = before.origin.y + before.size.height;
        let origin = objc2_core_foundation::CGPoint::new(before.origin.x, top - frame.size.height);
        ns_window.setFrame_display(objc2_core_foundation::CGRect::new(origin, frame.size), true);
    });
}

/// Orders a window out (it stays open and keeps its page), or back in front without making it key or bringing
/// EchoLedger forward (`orderFrontRegardless`): the privacy service's hide and show, and the stack's order. One off the
/// screen with nothing in it ([`LEFT`]) stays off: only something drawn in it brings it back ([`show_drawn`]).
pub fn order<R: Runtime>(window: &WebviewWindow<R>, front: bool) {
    let target = window.clone();
    let _ = window.run_on_main_thread(move || {
        let Ok(pointer) = target.ns_window() else { return };
        // SAFETY: as in `keep_above_everything`.
        let ns_window: &NSWindow = unsafe { &*(pointer as *const NSWindow) };
        if front && left_empty(target.label()) {
            return;
        }
        if front {
            ns_window.orderFrontRegardless();
        } else {
            ns_window.orderOut(None);
        }
    });
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_main_window_s_buttons_are_appkit_s_style_bits() {
        let bits: Vec<usize> = super::super::geometry::MAC_MAIN_BUTTONS.iter().map(|(_, bit)| *bit).collect();
        let appkit = [NSWindowStyleMask::Titled, NSWindowStyleMask::Closable, NSWindowStyleMask::Miniaturizable, NSWindowStyleMask::Resizable].map(|m| m.0);
        assert_eq!(bits, appkit);
        assert_eq!(MAC_NONACTIVATING, NSWindowStyleMask::NonactivatingPanel.0);
    }

    extern "C-unwind" fn answer_no(_: *mut AnyObject, _: Sel) -> Bool {
        Bool::NO
    }

    extern "C-unwind" fn take_event(_: *mut AnyObject, _: Sel, _: *mut AnyObject) {}

    extern "C-unwind" fn release(_: *mut AnyObject, _: Sel) {}

    /// A window class shaped like tao's, with `extra` methods (by selector) and instance variables.
    fn shaped(name: &std::ffi::CStr, extra_methods: &[&str], ivars: &[&std::ffi::CStr]) -> &'static AnyClass {
        let mut builder = ClassBuilder::new(name, AnyClass::get(c"NSWindow").unwrap()).expect("a fresh class");
        // SAFETY: each function has the signature its selector expects.
        unsafe {
            builder.add_method(sel!(canBecomeKeyWindow), answer_no as extern "C-unwind" fn(*mut AnyObject, Sel) -> Bool);
            builder.add_method(sel!(canBecomeMainWindow), answer_no as extern "C-unwind" fn(*mut AnyObject, Sel) -> Bool);
            builder.add_method(sel!(sendEvent:), take_event as extern "C-unwind" fn(*mut AnyObject, Sel, *mut AnyObject));
            for method in extra_methods {
                match *method {
                    "dealloc" => builder.add_method(sel!(dealloc), release as extern "C-unwind" fn(*mut AnyObject, Sel)),
                    _ => builder.add_method(sel!(windowDidMove:), take_event as extern "C-unwind" fn(*mut AnyObject, Sel, *mut AnyObject)),
                }
            }
        }
        for ivar in ivars {
            builder.add_ivar::<u8>(ivar);
        }
        builder.register()
    }

    #[test]
    fn only_a_window_class_shaped_like_tao_s_becomes_a_panel() {
        assert_eq!(tao_window_shape(shaped(c"ShapedLikeTao", &[], &[c"ivars"])), Ok(()), "tao's own: three methods, its flag in `ivars`");
        assert_eq!(tao_window_shape(shaped(c"ShapedNoState", &[], &[])), Ok(()));
        assert_eq!(tao_window_shape(shaped(c"ShapedExtraMethod", &["windowDidMove:"], &[c"ivars"])).unwrap_err(), "its class has the methods canBecomeKeyWindow, canBecomeMainWindow, sendEvent:, windowDidMove:");
        assert!(tao_window_shape(shaped(c"ShapedDealloc", &["dealloc"], &[c"ivars"])).unwrap_err().contains("dealloc"), "a dealloc the panel would skip");
        assert_eq!(tao_window_shape(shaped(c"ShapedDropFlag", &[], &[c"ivars", c"drop_flag"])).unwrap_err(), "its class keeps state that needs cleaning up (ivars, drop_flag)");
        assert_eq!(TAO_WINDOW_METHODS, ["canBecomeKeyWindow", "canBecomeMainWindow", "sendEvent:"], "sorted, as compared");
    }

    #[test]
    fn each_edge_asks_appkit_for_its_own_resize_arrows() {
        use super::super::place::Edge;
        let want = [(Edge::N, 1), (Edge::W, 2), (Edge::S, 4), (Edge::E, 8), (Edge::Nw, 3), (Edge::Ne, 9), (Edge::Sw, 6), (Edge::Se, 12)];
        for (edge, position) in want {
            assert_eq!(frame_resize_position(edge), position, "{edge:?}");
        }
        use OlderArrows::{LeftRight, UpDown};
        for rows in [true, false] {
            let older = [(Edge::N, UpDown), (Edge::S, UpDown), (Edge::E, LeftRight), (Edge::W, LeftRight)];
            for (edge, arrows) in older {
                assert_eq!(older_arrows(edge, rows), arrows, "{edge:?}: an edge's own arrows wherever on it");
            }
        }
        for corner in [Edge::Ne, Edge::Nw, Edge::Se, Edge::Sw] {
            assert_eq!(older_arrows(corner, true), UpDown, "{corner:?}: nearer the top or bottom, before macOS 15");
            assert_eq!(older_arrows(corner, false), LeftRight, "{corner:?}: nearer the side");
        }
    }

    #[test]
    fn only_a_press_in_the_call_window_gives_it_the_keyboard_and_every_other_panel_is_as_before() {
        let (card, call, pill) = (0x1000, 0x2000, 0x3000);
        assert!(!takes_keyboard(call, 0, call, 0, false), "opened, shown or loaded again: never");
        assert!(takes_keyboard(call, 0, call, call, false), "a press in it");
        assert!(takes_keyboard(call, 0, call, 0, true), "it keeps it until another window is pressed");
        assert!(!takes_keyboard(call, 0, 0, call, true), "closed: not any more, whatever is pressed");
        assert!(!takes_keyboard(call, 0, call, pill, false), "a press in another window of ours");
        for other in [card, pill] {
            assert!(!takes_keyboard(other, 0, call, other, true), "only the call window takes it by a press");
        }
        assert!(takes_keyboard(card, card, call, 0, false) && !takes_keyboard(card, 0, 0, 0, false), "the card: asked for, and only then");
        assert!(!takes_keyboard(pill, card, call, 0, false) && !takes_keyboard(0, 0, 0, 0, true));
        // Only the card is ever made the key window from here.
        let code = include_str!("macos.rs").split("#[cfg(test)]").next().unwrap();
        assert_eq!(code.matches("makeKey").count(), 1);
        assert!(code.contains("KEYBOARD.store(address, Ordering::SeqCst);\n            ns_window.makeKeyWindow();"));
    }

    #[test]
    fn the_pill_whose_drag_was_asked_for_starts_it_at_the_held_press_s_next_move() {
        let (pill, other) = (0x1000, 0x2000);
        assert!(drags_now(pill, pill, LEFT_MOUSE_DRAGGED));
        assert!(!drags_now(0, pill, LEFT_MOUSE_DRAGGED), "no drag asked for: a move is a move");
        assert!(!drags_now(pill, other, LEFT_MOUSE_DRAGGED), "only the panel it was asked for");
        assert!(!drags_now(pill, pill, LEFT_MOUSE_DOWN) && !drags_now(pill, pill, LEFT_MOUSE_UP), "only a move of the held press");
        assert_eq!(objc2_app_kit::NSEventType::LeftMouseDragged.0, LEFT_MOUSE_DRAGGED);
        assert_eq!(objc2_app_kit::NSEventType::LeftMouseDown.0, LEFT_MOUSE_DOWN);
        assert_eq!(objc2_app_kit::NSEventType::LeftMouseUp.0, LEFT_MOUSE_UP);
    }

    #[test]
    fn a_floating_window_with_nothing_in_it_is_off_the_screen_and_takes_no_click() {
        // A see-through window left ordered in still stood in the window list at the top right (BA-13) and, while it did
        // not ignore the mouse, took the clicks meant for the main window's title row under it (BA-12): an ordered-in
        // panel at alpha 0 is the window a press there goes to; an ordered-out one never is.
        let code = include_str!("macos.rs");
        let body = |at: &str| {
            let from = &code[code.find(at).unwrap_or_else(|| panic!("{at}"))..];
            from[..from.find("\n}\n").unwrap()].to_string()
        };
        // The windows that show only something drawn in them now; the pill, the captions and the card keep their own way.
        assert_eq!(OFF_WHEN_EMPTY, [super::super::DICTATION, super::super::REVIEW, super::super::MIC_PROMPT]);
        for label in OFF_WHEN_EMPTY {
            assert!(!super::super::seen_now(label, false), "{label} shows only when something asks for it");
        }
        for label in [super::super::PILL, super::super::OVERLAY, super::super::ASSIST] {
            assert!(!OFF_WHEN_EMPTY.contains(&label), "{label}");
        }
        // Built with nothing in it: off the screen from the start.
        let built = body("pub fn unseen_until_drawn<");
        assert!(built.contains("if OFF_WHEN_EMPTY.contains(&window.label()) {\n        LEFT.lock().unwrap_or_else(|p| p.into_inner()).insert(window.label().to_string());\n        ns_window.orderOut(None);"), "{built}");
        // Emptied (the prompt answered or gone, the card closed, a dictation ended): see-through at once, off the screen
        // a moment later unless something was drawn in it meanwhile.
        let emptied = body("pub fn see_through<");
        let clear = emptied.find("ns_window.setAlphaValue(0.0);").expect("see-through at once");
        let listed = emptied.find("LEFT.lock().unwrap_or_else(|p| p.into_inner()).insert(target.label().to_string());").expect("listed as empty");
        let wait = emptied.find("tokio::time::sleep(LEAVE_AFTER).await;").expect("then a moment");
        let out = emptied.find("if left_empty(target.label()) && ns_window.alphaValue() == 0.0 {\n                ns_window.orderOut(None);").expect("then off the screen");
        assert!(clear < listed && listed < wait && wait < out, "{emptied}");
        assert!(LEAVE_AFTER >= Duration::from_millis(100) && LEAVE_AFTER <= Duration::from_millis(500), "a moment, not a stay");
        // Nothing but something drawn in it brings it back: the privacy service's show and the stack's order leave it off.
        let order = body("pub fn order<");
        assert!(order.find("if front && left_empty(target.label()) {\n            return;").expect("stays off") < order.find("ns_window.orderFrontRegardless();").unwrap(), "{order}");
        let shown = body("pub fn show_drawn<");
        let back = shown.find("let back = LEFT.lock().unwrap_or_else(|p| p.into_inner()).remove(target.label());").expect("out of the list");
        let asked = shown.find("if back && !crate::privacy::keeps_off(tauri::Manager::app_handle(&target), target.label()) {\n            ns_window.orderFrontRegardless();").expect("on, unless a reason keeps it off");
        assert!(back < asked, "{shown}");
        // Every way it empties goes through see_through: the regions its page reports, and a dictation's end.
        let overlay = include_str!("mod.rs");
        assert!(overlay.contains("if shown { macos::show_drawn(window, false) } else { macos::see_through(window) }"));
        let hide = &overlay[overlay.find("pub fn set_overlay_visible(").unwrap()..];
        assert!(hide[..hide.find("\n}\n").unwrap()].contains("macos::see_through(&window);"));
    }

    #[test]
    fn nspanel_is_laid_out_as_nswindow_on_this_mac() {
        // Class introspection needs no window and no main thread: the conversion is safe only while this holds.
        assert!(panel_layout_matches(), "NSPanel adds instance variables or size to NSWindow on this macOS");
        let class = panel_class().expect("the panel class is made");
        assert_eq!(class.name().to_str().unwrap(), PANEL_CLASS);
        assert_eq!(class.superclass().map(|c| c.name().to_str().unwrap().to_string()).as_deref(), Some("NSPanel"));
        assert_eq!(class.instance_size(), AnyClass::get(c"NSWindow").unwrap().instance_size(), "no instance variables of its own");
        assert!(class.instance_variables().is_empty());
        for answered in [sel!(canBecomeKeyWindow), sel!(canBecomeMainWindow), sel!(sendEvent:)] {
            assert!(class.instance_method(answered).is_some(), "{answered:?}");
        }
        assert!(std::ptr::eq(panel_class().unwrap(), class), "made once");
    }
}
