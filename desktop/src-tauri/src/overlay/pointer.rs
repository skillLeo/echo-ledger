//! The pointer as the system sees it, for the floating windows that never take focus (their pages do not see every
//! press): whether the primary button is held now.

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
