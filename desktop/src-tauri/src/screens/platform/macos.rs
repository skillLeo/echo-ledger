//! ScreenCaptureKit (macOS 14 and later) through `objc2-screen-capture-kit`. Once a second the shareable content is
//! read (every window with its app and title, the displays), [`super::choose`] picks the meeting window or the display it is
//! on, and one screenshot is taken of the window (`SCContentFilter::initWithDesktopIndependentWindow`) or of the display
//! without EchoLedger's own windows (`initWithDisplay_excludingWindows`), with `SCScreenshotManager` at 1920 px on the
//! long side at most (the size a screen is stored at), no cursor. It needs Screen Recording
//! (`CGPreflightScreenCaptureAccess`, asked with `CGRequestScreenCaptureAccess`); macOS 15 and later ask the person
//! again about once a month, and Settings says so. What ScreenCaptureKit says of a window becomes the window facts in
//! pure functions tested here; the capture itself is a manual check (docs/MANUAL_QA.md).

use std::ptr::NonNull;
use std::sync::mpsc;
use std::sync::{Mutex, MutexGuard};
use std::time::Duration;

use block2::RcBlock;
use objc2::AnyThread;
use objc2::runtime::{NSObject, NSObjectProtocol, ProtocolObject};
use objc2::{DefinedClass, define_class, msg_send, sel};
use objc2::rc::{Retained, autoreleasepool};
use objc2_core_foundation::{CFRetained, CGRect};
use objc2_core_graphics::{CGDataProvider, CGImage, CGMainDisplayID, CGRequestScreenCaptureAccess};
use objc2_foundation::{NSArray, NSError};
use objc2_screen_capture_kit::{
    SCContentFilter, SCContentSharingPicker, SCContentSharingPickerConfiguration, SCContentSharingPickerMode, SCContentSharingPickerObserver, SCScreenshotManager, SCShareableContent,
    SCStream, SCStreamConfiguration, SCWindow,
};

use super::{Frame, Grab, Snapshot, SysWindow, Target, Wanted, choose_noting, pixel_order, to_bgra};
use crate::detect::classify::app_bundle_id;
use crate::screens::privacy::{HoldReason, WindowFacts, is_excluded};

/// How long ScreenCaptureKit may take to answer.
const WAIT: Duration = Duration::from_secs(3);
/// The Share Check's picture is taken at most this large on the long side.
const MAX_LONG_SIDE: f64 = crate::screens::encode::MAX_LONG_SIDE as f64;
/// The window is looked at once a second this large on the long side at most (enough to tell a new slide); a screen
/// being kept is taken again at its real size (MOM-01).
const SAMPLE_LONG_SIDE: f64 = 960.0;
/// `kCVPixelFormatType_32BGRA`: the layout the detector and the encoder read.
const BGRA: u32 = u32::from_be_bytes(*b"BGRA");

/// ScreenCaptureKit answers on its own queue; its content objects are immutable and safe to hand to the capture thread.
struct Sendable<T>(T);
// SAFETY: only immutable ScreenCaptureKit and CoreGraphics objects are wrapped.
unsafe impl<T> Send for Sendable<T> {}

/// The content `find_target` read last, which `grab` takes the window or display from.
static LAST: Mutex<Option<Sendable<Retained<SCShareableContent>>>> = Mutex::new(None);

fn last() -> MutexGuard<'static, Option<Sendable<Retained<SCShareableContent>>>> {
    LAST.lock().unwrap_or_else(|p| p.into_inner())
}

/// The apps the person keeps out of screens, as `find_target` read them last: a screen's picture leaves their windows
/// out too, as it leaves out EchoLedger's own.
static EXCLUDED: Mutex<Vec<String>> = Mutex::new(Vec::new());

fn excluded_now() -> MutexGuard<'static, Vec<String>> {
    EXCLUDED.lock().unwrap_or_else(|p| p.into_inner())
}

/// A window a screen's picture leaves out (pure): EchoLedger's own (`own_pid`) and those of an app the person keeps out
/// of screens, by its name or its bundle id.
fn left_out(w: &MacWindow, own_pid: i32, excluded: &[String]) -> bool {
    w.pid == own_pid || is_excluded(&w.app_name, excluded) || is_excluded(&w.bundle, excluded)
}

/// macOS 14.4 is the app's minimum, which has everything used here.
pub fn supported() -> bool {
    true
}

/// Screen Recording is allowed, as macOS said at most a few seconds ago (the answer is kept for every part of the app:
/// `permissions::screen_answer`).
pub fn permission() -> bool {
    crate::permissions::macos::screen().allowed
}

pub fn request_permission() -> bool {
    let granted = CGRequestScreenCaptureAccess();
    crate::permissions::macos::screen_ask_sooner();
    granted
}

/// The windows and displays that can be captured now; `None` when ScreenCaptureKit refused or did not answer.
fn shareable() -> Option<Retained<SCShareableContent>> {
    let (tx, rx) = mpsc::channel::<Sendable<Option<Retained<SCShareableContent>>>>();
    let handler = RcBlock::new(move |content: *mut SCShareableContent, _error: *mut NSError| {
        // SAFETY: the content is valid for the call; retaining it keeps it past the call.
        let content = unsafe { Retained::retain(content) };
        let _ = tx.send(Sendable(content));
    });
    // Off-screen windows too: a minimised meeting window pauses the capture instead of looking closed.
    // SAFETY: ScreenCaptureKit keeps the handler until it was called once.
    unsafe { SCShareableContent::getShareableContentExcludingDesktopWindows_onScreenWindowsOnly_completionHandler(true, false, &handler) };
    rx.recv_timeout(WAIT).ok().and_then(|s| s.0)
}

/// What ScreenCaptureKit says of one window.
#[derive(Clone, Debug, Default)]
struct MacWindow {
    id: u32,
    pid: i32,
    title: String,
    app_name: String,
    bundle: String,
    on_screen: bool,
    layer: isize,
    frame: CGRect,
}

fn mac_window(window: &SCWindow) -> Option<MacWindow> {
    let app = unsafe { window.owningApplication() }?;
    Some(MacWindow {
        id: unsafe { window.windowID() },
        pid: unsafe { app.processID() },
        title: unsafe { window.title() }.map(|t| t.to_string()).unwrap_or_default(),
        app_name: unsafe { app.applicationName() }.to_string(),
        bundle: unsafe { app.bundleIdentifier() }.to_string(),
        on_screen: unsafe { window.isOnScreen() },
        layer: unsafe { window.windowLayer() },
        frame: unsafe { window.frame() },
    })
}

fn intersects(a: CGRect, b: CGRect) -> bool {
    a.origin.x < b.origin.x + b.size.width && b.origin.x < a.origin.x + a.size.width && a.origin.y < b.origin.y + b.size.height && b.origin.y < a.origin.y + a.size.height
}

/// The window as [`super::choose`] sees it. A window that is minimised, hidden (Cmd-H), on another Space or in Stage Manager's
/// strip is not on screen; floating panels sit above the normal layer and are never the meeting (Zoom's share bar).
/// The meeting app's windows are those of its bundle (a browser's helpers are grouped with it as auto mode does).
fn sys_window(w: MacWindow, displays: &[(isize, CGRect)], meeting_bundle: Option<&str>) -> SysWindow {
    let area = (w.frame.size.width.max(0.0) * w.frame.size.height.max(0.0)) as i64;
    SysWindow {
        id: w.id as isize,
        meeting: meeting_bundle.is_some_and(|m| !w.bundle.is_empty() && app_bundle_id(&w.bundle).eq_ignore_ascii_case(m)),
        displays: displays.iter().filter(|(_, d)| intersects(*d, w.frame)).map(|(id, _)| *id).collect(),
        bundle: Some(w.bundle.clone()).filter(|b| !b.is_empty()),
        size: Some((w.frame.size.width.round() as i32, w.frame.size.height.round() as i32)),
        facts: WindowFacts {
            title: w.title,
            process: if w.app_name.is_empty() { w.bundle } else { w.app_name },
            visible: true,
            minimised: !w.on_screen,
            cloaked: false,
            area,
            tool: w.layer != 0,
        },
    }
}

/// The windows of other apps and the displays (the main one, else the first) as [`super::choose`] reads them.
fn snapshot_of(windows: Vec<MacWindow>, displays: &[(isize, CGRect)], main: isize, own_pid: i32, meeting_bundle: Option<&str>) -> Snapshot {
    let windows = windows.into_iter().filter(|w| w.pid != own_pid).map(|w| sys_window(w, displays, meeting_bundle)).collect();
    let main = displays.iter().map(|(id, _)| *id).find(|id| *id == main).or_else(|| displays.first().map(|(id, _)| *id));
    Snapshot { windows, main }
}

pub fn find_target(wanted: &Wanted<'_>) -> Result<Target, HoldReason> {
    if !permission() {
        return Err(HoldReason::Permission);
    }
    if wanted.meeting.is_some_and(|m| is_excluded(&m.name, wanted.excluded)) {
        return Err(HoldReason::ExcludedApp);
    }
    autoreleasepool(|_| {
        let content = shareable().ok_or(HoldReason::NoWindow)?;
        let displays: Vec<(isize, CGRect)> = unsafe { content.displays() }.iter().map(|d| (unsafe { d.displayID() } as isize, unsafe { d.frame() })).collect();
        let windows: Vec<MacWindow> = unsafe { content.windows() }.iter().filter_map(|w| mac_window(&w)).collect();
        let snapshot = snapshot_of(windows, &displays, CGMainDisplayID() as isize, std::process::id() as i32, wanted.meeting.map(|m| m.name.as_str()));
        let target = choose_noting(wanted, &snapshot)?;
        *last() = Some(Sendable(content));
        *excluded_now() = wanted.excluded.to_vec();
        Ok(target)
    })
}

pub fn open(target: Target) -> Result<Box<dyn Grab>, String> {
    Ok(Box::new(Screenshots { target }))
}

/// The screenshot's size in pixels: the content's size in points at its scale, brought down to `max_long` on the long
/// side, 1 px at least.
fn capture_size(width_pt: f64, height_pt: f64, scale: f64, max_long: f64) -> (usize, usize) {
    let scale = if scale.is_finite() { scale.max(1.0) } else { 1.0 };
    let (mut w, mut h) = (width_pt.max(0.0) * scale, height_pt.max(0.0) * scale);
    let long = w.max(h);
    if long > max_long {
        w *= max_long / long;
        h *= max_long / long;
    }
    (w.round().max(1.0) as usize, h.round().max(1.0) as usize)
}

/// A kept screen's size: the window's real pixel size (points × backing scale), within what is kept without loss
/// (about 12 megapixels, 16384 px a side; `encode::LOSSLESS_MAX_PIXELS`), brought down evenly when it is more.
fn full_size(width_pt: f64, height_pt: f64, scale: f64) -> (usize, usize) {
    let (w, h) = capture_size(width_pt, height_pt, scale, crate::screens::encode::MAX_SIDE as f64);
    let pixels = (w * h) as f64;
    let most = crate::screens::encode::LOSSLESS_MAX_PIXELS as f64;
    if pixels <= most {
        return (w, h);
    }
    let shrink = (most / pixels).sqrt();
    (((w as f64) * shrink).floor().max(1.0) as usize, ((h as f64) * shrink).floor().max(1.0) as usize)
}

/// Screenshots of one window or display, one per `grab`.
struct Screenshots {
    target: Target,
}

impl Screenshots {
    fn filter(&self, content: &SCShareableContent) -> Result<Retained<SCContentFilter>, String> {
        match self.target {
            Target::Window(id) => {
                let window = unsafe { content.windows() }.iter().find(|w| unsafe { w.windowID() } as isize == id).ok_or("The meeting window closed.")?;
                Ok(unsafe { SCContentFilter::initWithDesktopIndependentWindow(SCContentFilter::alloc(), &window) })
            }
            Target::Display(id) => {
                let display = unsafe { content.displays() }.iter().find(|d| unsafe { d.displayID() } as isize == id).ok_or("The screen is gone.")?;
                // EchoLedger's own windows and those of the apps kept out of screens are left out of the picture.
                let (own, kept_out) = (std::process::id() as i32, excluded_now().clone());
                let ours: Vec<Retained<SCWindow>> =
                    unsafe { content.windows() }.iter().filter(|w| mac_window(w).is_some_and(|m| left_out(&m, own, &kept_out))).collect();
                let excluded = NSArray::from_retained_slice(&ours);
                Ok(unsafe { SCContentFilter::initWithDisplay_excludingWindows(SCContentFilter::alloc(), &display, &excluded) })
            }
        }
    }
}

/// One screenshot through `SCScreenshotManager`, waited for here.
fn screenshot(filter: &SCContentFilter, config: &SCStreamConfiguration) -> Result<CFRetained<CGImage>, String> {
    let (tx, rx) = mpsc::channel::<Sendable<Option<CFRetained<CGImage>>>>();
    let handler = RcBlock::new(move |image: *mut CGImage, _error: *mut NSError| {
        // SAFETY: the image is valid for the call; retaining it keeps it past the call.
        let image = NonNull::new(image).map(|p| unsafe { CFRetained::retain(p) });
        let _ = tx.send(Sendable(image));
    });
    // SAFETY: the manager keeps the handler until it was called once.
    unsafe { SCScreenshotManager::captureImageWithFilter_configuration_completionHandler(filter, config, Some(&*handler)) };
    rx.recv_timeout(WAIT).ok().and_then(|s| s.0).ok_or_else(|| "The screenshot did not arrive.".to_string())
}

/// The CoreGraphics image as BGRA rows.
fn frame_of(image: &CGImage) -> Result<Frame, String> {
    let (width, height, stride) = (CGImage::width(Some(image)), CGImage::height(Some(image)), CGImage::bytes_per_row(Some(image)));
    let eight_bit = CGImage::bits_per_pixel(Some(image)) == 32 && CGImage::bits_per_component(Some(image)) == 8;
    let order = pixel_order(CGImage::bitmap_info(Some(image)).0).filter(|_| eight_bit).ok_or("The screenshot has an unexpected pixel format.")?;
    let provider = CGImage::data_provider(Some(image)).ok_or("The screenshot has no pixels.")?;
    let data = CGDataProvider::data(Some(&*provider)).ok_or("The screenshot has no pixels.")?;
    let mut bgra = data.to_vec();
    if width == 0 || height == 0 || stride < width * 4 || bgra.len() < stride * height {
        return Err("The screenshot is empty.".into());
    }
    to_bgra(&mut bgra, order);
    Ok(Frame { width: width as u32, height: height as u32, stride, bgra })
}

impl Grab for Screenshots {
    fn target(&self) -> Target {
        self.target
    }

    fn grab(&mut self) -> Result<Option<Frame>, String> {
        self.shot(|w, h, scale| capture_size(w, h, scale, SAMPLE_LONG_SIDE)).map(Some)
    }

    fn grab_full(&mut self) -> Result<Option<Frame>, String> {
        self.shot(full_size).map(Some)
    }
}

impl Screenshots {
    /// One screenshot of the target at the size `size` gives for its points and backing scale.
    fn shot(&self, size: impl Fn(f64, f64, f64) -> (usize, usize)) -> Result<Frame, String> {
        autoreleasepool(|_| {
            let content = last().as_ref().map(|c| c.0.clone()).or_else(shareable).ok_or("ScreenCaptureKit did not answer.")?;
            let filter = self.filter(&content)?;
            let info = unsafe { SCShareableContent::infoForFilter(&filter) };
            let rect = unsafe { info.contentRect() };
            let (width, height) = size(rect.size.width, rect.size.height, f64::from(unsafe { info.pointPixelScale() }));
            let config = unsafe { SCStreamConfiguration::new() };
            unsafe {
                config.setWidth(width);
                config.setHeight(height);
                config.setPixelFormat(BGRA);
                config.setShowsCursor(false);
                config.setIgnoreShadowsSingleWindow(true);
                // The best the system has (Retina pixels, not points) for what is taken.
                config.setCaptureResolution(objc2_screen_capture_kit::SCCaptureResolutionType::Best);
            }
            let image = screenshot(&filter, &config)?;
            frame_of(&image)
        })
    }
}

/// The main display as a meeting app sees it, for the Share Check: one ScreenCaptureKit screenshot of the whole display
/// with no window excluded (EchoLedger's own included), with the display's frame in points.
pub fn main_display_unfiltered() -> Result<(Frame, CGRect), String> {
    autoreleasepool(|_| {
        let content = shareable().ok_or("ScreenCaptureKit did not answer.")?;
        let main = CGMainDisplayID();
        let display = unsafe { content.displays() }.iter().find(|d| unsafe { d.displayID() } == main).or_else(|| unsafe { content.displays() }.iter().next()).ok_or("No display to capture.")?;
        let frame_pt = unsafe { display.frame() };
        let nothing: Retained<NSArray<SCWindow>> = NSArray::new();
        let filter = unsafe { SCContentFilter::initWithDisplay_excludingWindows(SCContentFilter::alloc(), &display, &nothing) };
        let info = unsafe { SCShareableContent::infoForFilter(&filter) };
        let rect = unsafe { info.contentRect() };
        let (width, height) = capture_size(rect.size.width, rect.size.height, f64::from(unsafe { info.pointPixelScale() }), MAX_LONG_SIDE);
        let config = unsafe { SCStreamConfiguration::new() };
        unsafe {
            config.setWidth(width);
            config.setHeight(height);
            config.setPixelFormat(BGRA);
            config.setShowsCursor(false);
            // sRGB, the space the check's colours are drawn in: otherwise the display's own space (Display P3 on a
            // MacBook) turns the control's green into another green.
            config.setColorSpaceName(objc2_core_graphics::kCGColorSpaceSRGB);
        }
        let image = screenshot(&filter, &config)?;
        Ok((frame_of(&image)?, frame_pt))
    })
}

// ---- Screen help: the windows of the moment, and the system's own window picker ---------------------------------

/// Every window of other apps now, for screen help's picker; none without Screen Recording or when ScreenCaptureKit
/// did not answer. The content read is kept for the next screenshot, so a window picked from it is found there.
pub fn windows_list(meeting: Option<&super::MeetingTree>) -> Vec<SysWindow> {
    if !permission() {
        return Vec::new();
    }
    autoreleasepool(|_| {
        let Some(content) = shareable() else { return Vec::new() };
        let displays: Vec<(isize, CGRect)> = unsafe { content.displays() }.iter().map(|d| (unsafe { d.displayID() } as isize, unsafe { d.frame() })).collect();
        let windows: Vec<MacWindow> = unsafe { content.windows() }.iter().filter_map(|w| mac_window(&w)).collect();
        let snapshot = snapshot_of(windows, &displays, CGMainDisplayID() as isize, std::process::id() as i32, meeting.map(|m| m.name.as_str()));
        *last() = Some(Sendable(content));
        snapshot.windows
    })
}

/// How long the system picker may stay open.
const PICK_WAIT: Duration = Duration::from_secs(300);

enum PickOutcome {
    Picked(super::SystemPick),
    Cancelled,
    Failed,
}

struct PickerIvars {
    answer: Mutex<Option<mpsc::Sender<PickOutcome>>>,
}

define_class!(
    // SAFETY: NSObject has no subclassing requirements and the class has no Drop.
    #[unsafe(super(NSObject))]
    #[name = "EchoLedgerScreenHelpPicker"]
    #[ivars = PickerIvars]
    struct PickerObserver;

    unsafe impl NSObjectProtocol for PickerObserver {}

    unsafe impl SCContentSharingPickerObserver for PickerObserver {
        #[unsafe(method(contentSharingPicker:didCancelForStream:))]
        fn did_cancel(&self, _picker: &SCContentSharingPicker, _stream: Option<&SCStream>) {
            self.answer(PickOutcome::Cancelled);
        }

        #[unsafe(method(contentSharingPicker:didUpdateWithFilter:forStream:))]
        fn did_update(&self, _picker: &SCContentSharingPicker, filter: &SCContentFilter, _stream: Option<&SCStream>) {
            self.answer(PickOutcome::Picked(pick_of(filter)));
        }

        #[unsafe(method(contentSharingPickerStartDidFailWithError:))]
        fn did_fail(&self, _error: &NSError) {
            self.answer(PickOutcome::Failed);
        }
    }
);

impl PickerObserver {
    fn new(answer: mpsc::Sender<PickOutcome>) -> Retained<Self> {
        let this = Self::alloc().set_ivars(PickerIvars { answer: Mutex::new(Some(answer)) });
        // SAFETY: NSObject's init.
        unsafe { msg_send![super(this), init] }
    }

    /// The first answer goes to the waiting picker call; later ones are dropped.
    fn answer(&self, outcome: PickOutcome) {
        if let Some(tx) = self.ivars().answer.lock().unwrap_or_else(|p| p.into_inner()).take() {
            let _ = tx.send(outcome);
        }
    }
}

/// What a picked filter says of its window: its id where macOS tells it (`includedWindows`, macOS 15.2), else the
/// content's size in points.
fn pick_of(filter: &SCContentFilter) -> super::SystemPick {
    use NSObjectProtocol;
    let id = filter
        .respondsToSelector(sel!(includedWindows))
        .then(|| unsafe { filter.includedWindows() }.iter().next().map(|w| unsafe { w.windowID() } as isize))
        .flatten();
    let rect = unsafe { SCShareableContent::infoForFilter(filter).contentRect() };
    super::SystemPick { id, title: None, size: Some((rect.size.width, rect.size.height)) }
}

/// The observer of the picker that is open (the picker keeps its observers weakly).
static OBSERVER: Mutex<Option<Sendable<Retained<PickerObserver>>>> = Mutex::new(None);

/// `SCContentSharingPicker` for one window (macOS 14): shown on the main thread, waited for here. The bundle ids on
/// the excluded list are left out of the picker; an excluded app picked by its name is refused after
/// (`super::picked_window`).
pub fn system_pick(excluded: &[String]) -> Result<Option<super::SystemPick>, String> {
    let (tx, rx) = mpsc::channel();
    // The picker leaves apps out by bundle id only: each app kept out of screens (by its name or its bundle id) is
    // looked up among the running apps for its bundle id. One picked by a name missed here is still refused after
    // (`super::picked_window`).
    let mut bundles: Vec<String> = excluded.iter().filter(|e| e.contains('.')).cloned().collect();
    autoreleasepool(|_| {
        if let Some(content) = shareable() {
            for app in unsafe { content.applications() }.iter() {
                let (name, bundle) = (unsafe { app.applicationName() }.to_string(), unsafe { app.bundleIdentifier() }.to_string());
                if !bundle.is_empty() && (is_excluded(&name, excluded) || is_excluded(&bundle, excluded)) && !bundles.contains(&bundle) {
                    bundles.push(bundle);
                }
            }
        }
    });
    dispatch2::DispatchQueue::main().exec_async(move || {
        let observer = PickerObserver::new(tx);
        let names: Vec<Retained<objc2_foundation::NSString>> = bundles.iter().map(|b| objc2_foundation::NSString::from_str(b)).collect();
        // SAFETY: the shared picker and its configuration are used on the main thread, as AppKit asks.
        unsafe {
            let picker = SCContentSharingPicker::sharedPicker();
            let config = SCContentSharingPickerConfiguration::new();
            config.setAllowedPickerModes(SCContentSharingPickerMode::SingleWindow);
            config.setExcludedBundleIDs(&NSArray::from_retained_slice(&names));
            config.setAllowsChangingSelectedContent(false);
            picker.setDefaultConfiguration(&config);
            picker.addObserver(ProtocolObject::from_ref(&*observer));
            picker.setActive(true);
            picker.present();
        }
        *OBSERVER.lock().unwrap_or_else(|p| p.into_inner()) = Some(Sendable(observer));
    });
    let outcome = rx.recv_timeout(PICK_WAIT);
    dispatch2::DispatchQueue::main().exec_async(|| {
        if let Some(observer) = OBSERVER.lock().unwrap_or_else(|p| p.into_inner()).take() {
            // SAFETY: as above.
            unsafe {
                let picker = SCContentSharingPicker::sharedPicker();
                picker.removeObserver(ProtocolObject::from_ref(&*observer.0));
                picker.setActive(false);
            }
        }
    });
    match outcome {
        Ok(PickOutcome::Picked(pick)) => Ok(Some(pick)),
        Ok(PickOutcome::Cancelled) => Ok(None),
        Ok(PickOutcome::Failed) | Err(_) => Err("The system's window picker did not open.".into()),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::detect::classify::SourceApp;
    use crate::screens::platform::{MeetingTree, choose};
    use crate::screens::privacy::{DEFAULT_EXCLUDED, MEETING_WINDOW, WHOLE_SCREEN};
    use objc2_core_foundation::{CGPoint, CGSize};

    fn rect(x: f64, y: f64, w: f64, h: f64) -> CGRect {
        CGRect { origin: CGPoint { x, y }, size: CGSize { width: w, height: h } }
    }

    #[test]
    fn a_screens_picture_leaves_out_our_windows_and_those_of_apps_kept_out_of_screens() {
        let excluded: Vec<String> = DEFAULT_EXCLUDED.iter().map(|s| s.to_string()).collect();
        let window = |pid: i32, app: &str, bundle: &str| MacWindow { pid, app_name: app.into(), bundle: bundle.into(), ..MacWindow::default() };
        assert!(left_out(&window(42, "EchoLedger", "com.echoledger.desktop"), 42, &excluded), "our own");
        assert!(left_out(&window(7, "1Password", "com.1password.1password"), 42, &excluded), "by its name");
        assert!(left_out(&window(7, "", "com.bitwarden.desktop"), 42, &excluded), "by its bundle id");
        assert!(!left_out(&window(7, "zoom.us", "us.zoom.xos"), 42, &excluded), "the meeting stays in the picture");
        assert!(!left_out(&window(7, "1Password", "com.1password.1password"), 42, &[]), "nothing kept out");
    }

    /// The built-in display at the origin, an external one to its right.
    fn displays() -> Vec<(isize, CGRect)> {
        vec![(1, rect(0.0, 0.0, 1512.0, 982.0)), (2, rect(1512.0, 0.0, 2560.0, 1440.0))]
    }

    fn window(id: u32, app_name: &str, bundle: &str, title: &str, frame: CGRect) -> MacWindow {
        MacWindow { id, pid: 500 + id as i32, title: title.into(), app_name: app_name.into(), bundle: bundle.into(), on_screen: true, layer: 0, frame }
    }

    fn zoom() -> MeetingTree {
        MeetingTree { root_pid: 0, app: SourceApp::Zoom, name: "us.zoom.xos".into(), browser: false }
    }

    fn excluded() -> Vec<String> {
        DEFAULT_EXCLUDED.iter().map(|s| s.to_string()).collect()
    }

    fn desktop() -> Vec<MacWindow> {
        vec![
            window(10, "zoom.us", "us.zoom.xos", "Zoom Workplace", rect(100.0, 100.0, 900.0, 600.0)),
            window(11, "zoom.us", "us.zoom.xos", "Zoom Meeting", rect(1600.0, 50.0, 1800.0, 1100.0)),
            window(20, "1Password", "com.1password.1password", "1Password", rect(200.0, 200.0, 700.0, 500.0)),
            window(30, "EchoLedger", "com.echoledger.desktop", "EchoLedger", rect(0.0, 0.0, 400.0, 300.0)),
        ]
    }

    #[test]
    fn what_screencapturekit_says_becomes_the_window_facts() {
        let mut w = window(11, "zoom.us", "us.zoom.xos", "Zoom Meeting", rect(1400.0, 0.0, 400.0, 300.0));
        let sys = sys_window(w.clone(), &displays(), Some("us.zoom.xos"));
        assert!(sys.meeting && sys.facts.showing());
        assert_eq!(sys.displays, vec![1, 2], "a window across the edge is on both displays");
        assert_eq!((sys.facts.process.as_str(), sys.bundle.as_deref(), sys.facts.area), ("zoom.us", Some("us.zoom.xos"), 120_000));
        w.on_screen = false;
        assert!(sys_window(w.clone(), &displays(), Some("us.zoom.xos")).facts.minimised, "minimised, hidden or on another Space");
        w.layer = 3;
        assert!(sys_window(w, &displays(), None).facts.tool, "a floating panel is never the meeting");
        // A browser helper's window belongs to the browser; another bundle does not.
        let helper = window(40, "Google Chrome Helper", "com.google.Chrome.helper", "Meet - abc", rect(0.0, 0.0, 10.0, 10.0));
        assert!(sys_window(helper, &displays(), Some("com.google.Chrome")).meeting);
        let other = window(41, "Safari", "com.apple.Safari", "Meet - abc", rect(0.0, 0.0, 10.0, 10.0));
        assert!(!sys_window(other, &displays(), Some("com.google.Chrome")).meeting);
        let nameless = window(42, "", "", "", rect(0.0, 0.0, 10.0, 10.0));
        assert!(!sys_window(nameless, &displays(), Some("")).meeting, "a window without a bundle is never the meeting's");
    }

    #[test]
    fn the_meeting_window_is_found_and_our_own_windows_are_left_out() {
        let snapshot = snapshot_of(desktop(), &displays(), 1, 530, Some("us.zoom.xos"));
        assert!(snapshot.windows.iter().all(|w| w.id != 30), "EchoLedger's own window is not listed");
        assert_eq!(snapshot.main, Some(1));
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&zoom()), excluded: &excluded(), site_rules: &[] };
        assert_eq!(choose(&wanted, &snapshot), Ok(Target::Window(11)));
    }

    #[test]
    fn zoom_or_chrome_on_the_excluded_list_by_its_app_name_is_never_captured() {
        let snapshot = snapshot_of(desktop(), &displays(), 1, 530, Some("us.zoom.xos"));
        for mode in [MEETING_WINDOW, WHOLE_SCREEN] {
            let listed = vec!["zoom.us".to_string()];
            let wanted = Wanted { mode, meeting: Some(&zoom()), excluded: &listed, site_rules: &[] };
            assert_eq!(choose(&wanted, &snapshot), Err(HoldReason::ExcludedApp), "{mode}");
        }
        let chrome = vec![window(50, "Google Chrome", "com.google.Chrome", "Meet - abc-defg-hij", rect(100.0, 100.0, 1200.0, 800.0))];
        let meet = MeetingTree { root_pid: 0, app: SourceApp::GoogleMeet, name: "com.google.Chrome".into(), browser: true };
        let snapshot = snapshot_of(chrome, &displays(), 1, 530, Some("com.google.Chrome"));
        let wanted = Wanted { mode: MEETING_WINDOW, meeting: Some(&meet), excluded: &excluded(), site_rules: &[] };
        assert_eq!(choose(&wanted, &snapshot), Ok(Target::Window(50)));
        let listed = vec!["Google Chrome".to_string()];
        assert_eq!(choose(&Wanted { excluded: &listed, ..wanted }, &snapshot), Err(HoldReason::ExcludedApp));
    }

    #[test]
    fn a_minimised_zoom_meeting_pauses_the_capture() {
        let mut windows = desktop();
        windows.iter_mut().filter(|w| w.bundle == "us.zoom.xos").for_each(|w| w.on_screen = false);
        let snapshot = snapshot_of(windows, &displays(), 1, 530, Some("us.zoom.xos"));
        for mode in [MEETING_WINDOW, WHOLE_SCREEN] {
            let wanted = Wanted { mode, meeting: Some(&zoom()), excluded: &excluded(), site_rules: &[] };
            assert_eq!(choose(&wanted, &snapshot), Err(HoldReason::Minimised), "{mode}");
        }
    }

    #[test]
    fn the_whole_display_holds_while_1password_shows_on_it() {
        // The meeting is on the external display, 1Password on the built-in one: the external display is captured.
        let snapshot = snapshot_of(desktop(), &displays(), 1, 530, Some("us.zoom.xos"));
        let wanted = Wanted { mode: WHOLE_SCREEN, meeting: Some(&zoom()), excluded: &excluded(), site_rules: &[] };
        assert_eq!(choose(&wanted, &snapshot), Ok(Target::Display(2)));
        // Moved beside the meeting: held, whether it is known by its name or only by its bundle id.
        let mut windows = desktop();
        windows[2].frame = rect(2000.0, 300.0, 700.0, 500.0);
        assert_eq!(choose(&wanted, &snapshot_of(windows.clone(), &displays(), 1, 530, Some("us.zoom.xos"))), Err(HoldReason::ExcludedApp));
        windows[2].app_name = String::new();
        assert_eq!(choose(&wanted, &snapshot_of(windows.clone(), &displays(), 1, 530, Some("us.zoom.xos"))), Err(HoldReason::ExcludedApp));
        windows[2].on_screen = false;
        assert_eq!(choose(&wanted, &snapshot_of(windows, &displays(), 1, 530, Some("us.zoom.xos"))), Ok(Target::Display(2)));
        // 1Password 7, still a common install, is its own app.
        let mut seven = desktop();
        seven[2] = window(20, "1Password 7", "com.agilebits.onepassword7", "1Password 7", rect(2000.0, 300.0, 700.0, 500.0));
        assert_eq!(choose(&wanted, &snapshot_of(seven, &displays(), 1, 530, Some("us.zoom.xos"))), Err(HoldReason::ExcludedApp));
    }

    #[test]
    fn without_a_known_meeting_the_main_display_or_the_first_is_captured() {
        let wanted = Wanted { mode: WHOLE_SCREEN, meeting: None, excluded: &[], site_rules: &[] };
        assert_eq!(choose(&wanted, &snapshot_of(desktop(), &displays(), 2, 530, None)), Ok(Target::Display(2)));
        assert_eq!(choose(&wanted, &snapshot_of(desktop(), &displays(), 99, 530, None)), Ok(Target::Display(1)), "an unknown main display: the first");
        assert_eq!(choose(&wanted, &snapshot_of(Vec::new(), &[], 1, 530, None)), Err(HoldReason::NoWindow));
    }

    #[test]
    fn screenshots_are_taken_at_the_stored_size_at_most() {
        assert_eq!(capture_size(1512.0, 982.0, 2.0, MAX_LONG_SIDE), (1920, 1247), "a Retina display: 3024 px wide, brought down");
        assert_eq!(capture_size(800.0, 600.0, 2.0, MAX_LONG_SIDE), (1600, 1200));
        assert_eq!(capture_size(600.0, 1400.0, 2.0, MAX_LONG_SIDE), (823, 1920), "portrait: the long side is the height");
        assert_eq!(capture_size(0.0, 0.0, 2.0, MAX_LONG_SIDE), (1, 1));
        assert_eq!(capture_size(100.0, 50.0, f64::NAN, MAX_LONG_SIDE), (100, 50));
        assert_eq!(BGRA, 0x4247_5241);
    }

    #[test]
    fn the_window_is_looked_at_small_and_a_kept_screen_taken_at_its_real_pixel_size() {
        assert_eq!(capture_size(1512.0, 982.0, 2.0, SAMPLE_LONG_SIDE), (960, 623), "once a second, small");
        assert_eq!(full_size(1512.0, 982.0, 2.0), (3024, 1964), "points × the backing scale");
        assert_eq!(full_size(1280.0, 800.0, 1.0), (1280, 800));
        assert_eq!(full_size(1920.0, 1080.0, 2.0), (3840, 2160), "a 4K display in full: 8.3 megapixels");
        // A 6K display (20 megapixels) or 8000 × 6000: brought down evenly to about 12, where a screen is still kept
        // without loss (encode::LOSSLESS_MAX_PIXELS).
        for (wp, hp, ratio) in [(3008.0, 1692.0, 16.0 / 9.0), (4000.0, 3000.0, 4.0 / 3.0)] {
            let (w, h) = full_size(wp, hp, 2.0);
            assert!(w * h <= crate::screens::encode::LOSSLESS_MAX_PIXELS as usize && w * h > 11_900_000, "{w} × {h}");
            assert!((w as f64 / h as f64 - ratio).abs() < 0.01);
            assert!(crate::screens::encode::lossless_fits(w as u32, h as u32));
        }
        assert!(full_size(20_000.0, 100.0, 1.0).0 <= crate::screens::encode::MAX_SIDE as usize);
    }
}
