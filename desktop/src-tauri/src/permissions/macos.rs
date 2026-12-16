//! What macOS allows, read without showing anything. The microphone through AVFoundation; Screen Recording through
//! CoreGraphics, its answer kept a few seconds for every part of the app ([`screen`], `screen_answer`). System audio has no public way to ask (`NSAudioCaptureUsageDescription`
//! only names the prompt), and CoreGraphics cannot tell "not asked yet" from "told no", so both read the private TCC call
//! that AudioCap uses, looked up at run time: if it ever goes, the answer is "unknown" and the recording's far-side
//! warning and the screens chip still say when something is missing.

use std::ffi::{CStr, c_char, c_int, c_void};
use std::ptr::NonNull;
use std::sync::atomic::{AtomicBool, AtomicU8, Ordering};
use std::sync::{Mutex, OnceLock, TryLockError};
use std::time::Instant;

use block2::RcBlock;
use objc2::msg_send;
use objc2::rc::autoreleasepool;
use objc2::runtime::{AnyClass, Bool};
use objc2_app_kit::NSApplicationDidBecomeActiveNotification;
use objc2_core_foundation::CFString;
use objc2_core_graphics::CGPreflightScreenCaptureAccess;
use objc2_foundation::{NSNotification, NSNotificationCenter, NSString};

use super::screen_answer::{Answer, Kept};
use super::{Access, Kind, Permissions};

#[link(name = "AVFoundation", kind = "framework")]
unsafe extern "C" {
    static AVMediaTypeAudio: &'static NSString;
}

unsafe extern "C" {
    fn dlopen(path: *const c_char, mode: c_int) -> *mut c_void;
    fn dlsym(handle: *mut c_void, symbol: *const c_char) -> *mut c_void;
}

const RTLD_LAZY: c_int = 1;
const TCC: &CStr = c"/System/Library/PrivateFrameworks/TCC.framework/Versions/A/TCC";

/// `AVAuthorizationStatus` as the app reads it: 3 authorized, 1 restricted, 2 denied, 0 not asked yet.
pub fn access_of_av_status(status: isize) -> Access {
    match status {
        3 => Access::Allowed,
        1 | 2 => Access::Denied,
        _ => Access::Unknown,
    }
}

/// `TCCAccessPreflight`'s answer: 0 granted, 1 denied, anything else not asked yet.
pub fn access_of_tcc_answer(answer: c_int) -> Access {
    match answer {
        0 => Access::Allowed,
        1 => Access::Denied,
        _ => Access::Unknown,
    }
}

fn microphone() -> Access {
    let Some(class) = AnyClass::get(c"AVCaptureDevice") else { return Access::Unknown };
    // SAFETY: a class method taking the media type and returning `AVAuthorizationStatus` (NSInteger); it shows nothing.
    let status: isize = unsafe { msg_send![class, authorizationStatusForMediaType: AVMediaTypeAudio] };
    access_of_av_status(status)
}

type Preflight = unsafe extern "C" fn(*const CFString, *const c_void) -> c_int;

/// `TCCAccessPreflight`, looked up once; none when this macOS has no such call.
fn preflight() -> Option<Preflight> {
    static CALL: OnceLock<Option<usize>> = OnceLock::new();
    let address = *CALL.get_or_init(|| {
        // SAFETY: looks up a symbol by name in a system framework; a missing one is a null pointer.
        unsafe {
            let handle = dlopen(TCC.as_ptr(), RTLD_LAZY);
            if handle.is_null() {
                return None;
            }
            let symbol = dlsym(handle, c"TCCAccessPreflight".as_ptr());
            (!symbol.is_null()).then_some(symbol as usize)
        }
    });
    // SAFETY: the symbol has this signature (service, options) → status.
    address.map(|a| unsafe { std::mem::transmute::<usize, Preflight>(a) })
}

fn tcc(service: &str) -> Access {
    let Some(call) = preflight() else { return Access::Unknown };
    let service = CFString::from_str(service);
    let service: &CFString = &service;
    // SAFETY: the service name lives for the call; no options; this only reads the answer, it never prompts.
    access_of_tcc_answer(unsafe { call(service, std::ptr::null()) })
}

/// Screen Recording: CoreGraphics' yes is final; its no is told apart by TCC: told no, not asked yet, or allowed in
/// System Settings while EchoLedger ran (CoreGraphics keeps its first answer until the app opens again).
pub fn access_of_screen(preflight: bool, tcc: Access) -> Access {
    match (preflight, tcc) {
        (true, _) => Access::Allowed,
        (false, Access::Denied) => Access::Denied,
        (false, Access::Allowed) => Access::Reopen,
        (false, _) => Access::Unknown,
    }
}

#[link(name = "Security", kind = "framework")]
unsafe extern "C" {
    fn SecCodeCopySelf(flags: u32, code: *mut *const c_void) -> i32;
    fn SecCodeCopySigningInformation(code: *const c_void, flags: u32, information: *mut *const c_void) -> i32;
    static kSecCodeInfoUnique: *const c_void;
}

#[link(name = "CoreFoundation", kind = "framework")]
unsafe extern "C" {
    fn CFDictionaryGetValue(dictionary: *const c_void, key: *const c_void) -> *const c_void;
    fn CFDataGetLength(data: *const c_void) -> isize;
    fn CFDataGetBytePtr(data: *const c_void) -> *const u8;
    fn CFRelease(object: *const c_void);
}

/// `kSecCSSigningInformation`: ask for the signature's details.
const SIGNING_INFORMATION: u32 = 1 << 1;

/// The hash of this copy's code signature (its CDHash, hex), which macOS's privacy settings tell copies apart by: another
/// build or signing identity has another. None when it cannot be read.
pub fn code_hash() -> Option<String> {
    // SAFETY: Security's public calls on this process's own code; every object copied here is released here, and the
    // hash is read before its dictionary goes.
    unsafe {
        let mut code: *const c_void = std::ptr::null();
        if SecCodeCopySelf(0, &mut code) != 0 || code.is_null() {
            return None;
        }
        let mut information: *const c_void = std::ptr::null();
        let status = SecCodeCopySigningInformation(code, SIGNING_INFORMATION, &mut information);
        CFRelease(code);
        if status != 0 || information.is_null() {
            return None;
        }
        let unique = CFDictionaryGetValue(information, kSecCodeInfoUnique);
        let hash = (!unique.is_null()).then(|| {
            let bytes = std::slice::from_raw_parts(CFDataGetBytePtr(unique), CFDataGetLength(unique).max(0) as usize);
            bytes.iter().map(|b| format!("{b:02x}")).collect::<String>()
        });
        CFRelease(information);
        hash.filter(|h| !h.is_empty())
    }
}

/// Whether this macOS answers the private TCC call that tells "not asked" apart (system audio, Screen Recording).
pub fn reads_privacy_answers() -> bool {
    preflight().is_some()
}

/// Read every few seconds during a recording too, so what the system autoreleases does not build up on a worker thread.
pub fn read() -> Permissions {
    autoreleasepool(|_| {
        let screen = screen();
        Permissions { microphone: microphone(), system_audio: tcc("kTCCServiceAudioCapture"), screen: access_of_screen(screen.allowed, screen.privacy) }
    })
}

/// Screen Recording's answer, kept for the whole app (`screen_answer`).
static SCREEN: Mutex<Kept> = Mutex::new(Kept::new());
/// A sooner ask is wanted: set from the main thread without waiting for an ask under way.
static SCREEN_SOONER: AtomicBool = AtomicBool::new(false);

/// The last answer [`screen`] gave: 0 none yet, 1 allowed, 2 not.
static SCREEN_LAST: AtomicU8 = AtomicU8::new(0);

/// What macOS says of Screen Recording, asked at most once every few seconds for every caller.
pub fn screen() -> Answer {
    ask_kept(&mut SCREEN.lock().unwrap_or_else(|p| p.into_inner()))
}

fn ask_kept(kept: &mut Kept) -> Answer {
    if SCREEN_SOONER.swap(false, Ordering::SeqCst) {
        kept.ask_sooner();
    }
    let answer = kept.get(Instant::now(), || CGPreflightScreenCaptureAccess(), || tcc("kTCCServiceScreenCapture"));
    SCREEN_LAST.store(if answer.allowed { 1 } else { 2 }, Ordering::SeqCst);
    answer
}

/// Screen Recording is allowed, for a loop that must never wait: while another thread is asking macOS (the answer is
/// kept under a lock), the last answer given.
pub fn screen_allowed_unless_busy() -> bool {
    match SCREEN.try_lock() {
        Ok(mut kept) => ask_kept(&mut kept).allowed,
        Err(TryLockError::Poisoned(p)) => ask_kept(&mut p.into_inner()).allowed,
        Err(TryLockError::WouldBlock) => match SCREEN_LAST.load(Ordering::SeqCst) {
            1 => true,
            2 => false,
            _ => screen().allowed,
        },
    }
}

/// Screen Recording may have changed (EchoLedger came to the front, a read that needs it failed, the prompt was shown):
/// the next [`screen`] asks again.
pub fn screen_ask_sooner() {
    SCREEN_SOONER.store(true, Ordering::SeqCst);
}

/// Asks again when EchoLedger comes to the front: the person may be back from System Settings. Once, at launch.
pub fn watch_activation() {
    let block = RcBlock::new(|_: NonNull<NSNotification>| screen_ask_sooner());
    // SAFETY: AppKit's constant; no object filter; the block only sets a flag and lives as long as the observation, which
    // is the app's run.
    let observing = unsafe { NSNotificationCenter::defaultCenter().addObserverForName_object_queue_usingBlock(Some(NSApplicationDidBecomeActiveNotification), None, None, &block) };
    std::mem::forget(observing);
}

/// Shows the system's prompt for a permission it has not asked about yet.
pub fn request(kind: Kind) {
    match kind {
        Kind::Microphone => {
            let Some(class) = AnyClass::get(c"AVCaptureDevice") else { return };
            let done = RcBlock::new(|_granted: Bool| {});
            // SAFETY: a class method that keeps the handler until it has answered.
            let () = unsafe { msg_send![class, requestAccessForMediaType: AVMediaTypeAudio, completionHandler: &*done] };
        }
        Kind::SystemAudio => {
            // There is no asking without doing: the first tap to start shows the prompt.
            let (tx, rx) = std::sync::mpsc::channel();
            if let Ok(mut backend) = crate::audio::platform::start(crate::audio::platform::Streams { mic: false, system: true }, tx) {
                std::thread::sleep(std::time::Duration::from_millis(500));
                backend.stop();
            }
            drop(rx);
        }
        Kind::Screen => {
            crate::screens::platform::macos::request_permission();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_share_safety_net_never_waits_for_another_threads_ask() {
        // Another thread holds the kept answer while it asks macOS: the safety net goes on with the last answer.
        let held = SCREEN.lock().unwrap_or_else(|p| p.into_inner());
        SCREEN_LAST.store(1, Ordering::SeqCst);
        let (tx, rx) = std::sync::mpsc::channel();
        std::thread::spawn(move || tx.send(screen_allowed_unless_busy()).ok());
        assert_eq!(rx.recv_timeout(std::time::Duration::from_secs(2)), Ok(true), "answered at once with the last answer");
        drop(held);
        let watch = include_str!("../privacy/watch.rs");
        let spawn = &watch[watch.find("pub fn spawn(app: tauri::AppHandle)").unwrap()..];
        assert!(spawn.contains("screen_allowed_unless_busy()") && !spawn.contains("platform::macos::permission()"));
    }

    #[test]
    fn what_the_system_answers_becomes_the_three_states() {
        assert_eq!(access_of_av_status(3), Access::Allowed);
        assert_eq!(access_of_av_status(2), Access::Denied);
        assert_eq!(access_of_av_status(1), Access::Denied, "restricted by a profile: still off");
        assert_eq!(access_of_av_status(0), Access::Unknown);
        assert_eq!(access_of_tcc_answer(0), Access::Allowed);
        assert_eq!(access_of_tcc_answer(1), Access::Denied);
        assert_eq!(access_of_tcc_answer(2), Access::Unknown);
    }

    #[test]
    fn screen_recording_not_asked_yet_is_not_told_no() {
        assert_eq!(access_of_screen(true, Access::Unknown), Access::Allowed);
        assert_eq!(access_of_screen(true, Access::Denied), Access::Allowed, "CoreGraphics' yes is what the capture uses");
        assert_eq!(access_of_screen(false, Access::Denied), Access::Denied);
        assert_eq!(access_of_screen(false, Access::Unknown), Access::Unknown, "so Allow can put EchoLedger on System Settings' list");
        assert_eq!(access_of_screen(false, Access::Allowed), Access::Reopen, "TCC says yes, the capture says no: allowed while EchoLedger ran, used once it reopens");
    }
}
