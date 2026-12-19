//! The pointer as the system sees it, for the floating windows that never take focus (their pages do not see every
//! press): whether the primary button is held now; and whether Esc is (the key stays the app's in front).

/// The primary mouse button is held now, as the system says (from any thread).
pub fn button_held() -> bool {
    #[cfg(target_os = "macos")]
    {
        #[link(name = "CoreGraphics", kind = "framework")]
        unsafe extern "C" {
            fn CGEventSourceButtonState(state: i32, button: u32) -> bool;
        }
        /// `kCGEventSourceStateCombinedSessionState` and `kCGMouseButtonLeft`.
        const COMBINED_SESSION: i32 = 0;
        const LEFT: u32 = 0;
        // SAFETY: a plain query of the window server's button state, safe from any thread.
        unsafe { CGEventSourceButtonState(COMBINED_SESSION, LEFT) }
    }
    #[cfg(windows)]
    {
        use windows::Win32::UI::Input::KeyboardAndMouse::{GetAsyncKeyState, VK_LBUTTON, VK_RBUTTON};
        use windows::Win32::UI::WindowsAndMessaging::{GetSystemMetrics, SM_SWAPBUTTON};
        // The primary button is the right one when the person swapped them.
        // SAFETY: plain queries of the input state.
        let primary = if unsafe { GetSystemMetrics(SM_SWAPBUTTON) } != 0 { VK_RBUTTON } else { VK_LBUTTON };
        // SAFETY: as above.
        (unsafe { GetAsyncKeyState(i32::from(primary.0)) } as u16) & 0x8000 != 0
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        true
    }
}

/// Where the pointer is now on a Mac, as the window server says (from any thread): points, with y going down from the
/// primary display's top, the units windows are placed in, on every display whatever its scale.
#[cfg(target_os = "macos")]
pub fn location() -> Option<(f64, f64)> {
    #[repr(C)]
    struct CGPoint {
        x: f64,
        y: f64,
    }
    #[link(name = "CoreGraphics", kind = "framework")]
    unsafe extern "C" {
        fn CGEventCreate(source: *const std::ffi::c_void) -> *mut std::ffi::c_void;
        fn CGEventGetLocation(event: *mut std::ffi::c_void) -> CGPoint;
    }
    #[link(name = "CoreFoundation", kind = "framework")]
    unsafe extern "C" {
        fn CFRelease(object: *const std::ffi::c_void);
    }
    // SAFETY: an empty event made only to read where the pointer is, checked before use and released once.
    unsafe {
        let event = CGEventCreate(std::ptr::null());
        if event.is_null() {
            return None;
        }
        let at = CGEventGetLocation(event);
        CFRelease(event);
        (at.x.is_finite() && at.y.is_finite()).then_some((at.x, at.y))
    }
}

/// Return (Enter) is held now, as the system says (from any thread). Only read: the key still goes to the app in front.
pub fn return_held() -> bool {
    #[cfg(target_os = "macos")]
    {
        #[link(name = "CoreGraphics", kind = "framework")]
        unsafe extern "C" {
            fn CGEventSourceKeyState(state: i32, key: u16) -> bool;
        }
        /// `kCGEventSourceStateCombinedSessionState`, `kVK_Return` and `kVK_ANSI_KeypadEnter`.
        const COMBINED_SESSION: i32 = 0;
        const RETURN: u16 = 0x24;
        const KEYPAD_ENTER: u16 = 0x4C;
        // SAFETY: plain queries of the window server's key state, safe from any thread.
        unsafe { CGEventSourceKeyState(COMBINED_SESSION, RETURN) || CGEventSourceKeyState(COMBINED_SESSION, KEYPAD_ENTER) }
    }
    #[cfg(windows)]
    {
        use windows::Win32::UI::Input::KeyboardAndMouse::{GetAsyncKeyState, VK_RETURN};
        // SAFETY: a plain query of the input state.
        (unsafe { GetAsyncKeyState(i32::from(VK_RETURN.0)) } as u16) & 0x8000 != 0
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        false
    }
}

/// Esc is held now, as the system says (from any thread). Only read: the key still goes to the app in front.
pub fn escape_held() -> bool {
    #[cfg(target_os = "macos")]
    {
        #[link(name = "CoreGraphics", kind = "framework")]
        unsafe extern "C" {
            fn CGEventSourceKeyState(state: i32, key: u16) -> bool;
        }
        /// `kCGEventSourceStateCombinedSessionState` and `kVK_Escape`.
        const COMBINED_SESSION: i32 = 0;
        const ESCAPE: u16 = 0x35;
        // SAFETY: a plain query of the window server's key state, safe from any thread.
        unsafe { CGEventSourceKeyState(COMBINED_SESSION, ESCAPE) }
    }
    #[cfg(windows)]
    {
        use windows::Win32::UI::Input::KeyboardAndMouse::{GetAsyncKeyState, VK_ESCAPE};
        // SAFETY: a plain query of the input state.
        (unsafe { GetAsyncKeyState(i32::from(VK_ESCAPE.0)) } as u16) & 0x8000 != 0
    }
    #[cfg(not(any(windows, target_os = "macos")))]
    {
        false
    }
}
