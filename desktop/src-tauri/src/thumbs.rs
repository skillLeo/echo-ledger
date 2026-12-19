//! FIX-12 S4 (PLAN_V2_1_POLISH): the main window's thumbnail toolbar on Windows, the buttons under its taskbar preview.
//! Record now ↔ Stop recording, Pause ↔ Resume recording while one runs, and New voice note while none does; each runs
//! the menu bar's command (`native_menu::picked`), as the Jump List's tasks do. A viewer's computer shows none. Words in
//! the window's language (core words, `words::tr`); still glyphs, never animated.
//!
//! Windows adds the buttons once the window's taskbar button exists ("TaskbarButtonCreated", sent again when Explorer
//! restarts), and a press comes back as WM_COMMAND with THBN_CLICKED: the main window is subclassed for both.

use tauri::AppHandle;

/// What the buttons follow (the tray's state: [`crate::tray`] calls [`follow`]).
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct ThumbState {
    pub recording: bool,
    pub paused: bool,
    pub can_record: bool,
}

/// A button's picture.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Glyph {
    Record,
    Stop,
    Pause,
    Resume,
    VoiceNote,
}

/// One button: its id (WM_COMMAND's), picture, words (English: the core word put through `tr`), command, and whether it
/// shows now.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Thumb {
    pub id: u32,
    pub glyph: Glyph,
    pub words: &'static str,
    pub action: &'static str,
    pub shown: bool,
}

/// The ids of the three buttons (Windows keeps them for the window's life; only their look changes).
pub const RECORD_ID: u32 = 1;
pub const PAUSE_ID: u32 = 2;
pub const VOICE_NOTE_ID: u32 = 3;

/// The buttons for the moment (pure): Record now (or Stop recording while one runs), Pause (or Resume) while one runs,
/// New voice note while none does. A viewer's computer records nothing: none shows.
pub fn thumbs(s: ThumbState) -> [Thumb; 3] {
    let record = if s.recording {
        Thumb { id: RECORD_ID, glyph: Glyph::Stop, words: "Stop recording", action: "live.stopRecording", shown: s.can_record }
    } else {
        Thumb { id: RECORD_ID, glyph: Glyph::Record, words: "Record now", action: "file.newRecording", shown: s.can_record }
    };
    let pause = if s.paused {
        Thumb { id: PAUSE_ID, glyph: Glyph::Resume, words: "Resume recording", action: "live.pauseRecording", shown: s.can_record && s.recording }
    } else {
        Thumb { id: PAUSE_ID, glyph: Glyph::Pause, words: "Pause recording", action: "live.pauseRecording", shown: s.can_record && s.recording }
    };
    let note = Thumb { id: VOICE_NOTE_ID, glyph: Glyph::VoiceNote, words: "New voice note", action: "file.newVoiceNote", shown: s.can_record && !s.recording };
    [record, pause, note]
}

/// The command a press of button `id` runs now (pure): only a button that shows.
pub fn clicked(id: u32, s: ThumbState) -> Option<&'static str> {
    thumbs(s).into_iter().find(|t| t.id == id && t.shown).map(|t| t.action)
}

/// A button's picture (pure): `size` × `size` RGBA (the system's small icon size, SM_CXSMICON: 16 at 100 %, 24 at
/// 150 %), drawn from a 16-unit design with smoothed edges (each pixel's cover sampled 4 × 4 times); the recording red
/// for Record and Stop (as Record in the rail), a mid grey that reads on a light and a dark preview for the others.
pub fn glyph_rgba(glyph: Glyph, size: usize) -> Vec<u8> {
    const SAMPLES: usize = 4;
    let red = crate::tray::dot_colour(crate::tray::TrayState::Recording).unwrap_or([229, 72, 77, 255]);
    let grey = [138, 138, 138, 255];
    let [r, g, b, _] = if matches!(glyph, Glyph::Record | Glyph::Stop) { red } else { grey };
    let scale = 16.0 / size.max(1) as f32;
    let mut rgba = vec![0u8; size * size * 4];
    for y in 0..size {
        for x in 0..size {
            let mut hits = 0;
            for sy in 0..SAMPLES {
                for sx in 0..SAMPLES {
                    let ux = (x as f32 + (sx as f32 + 0.5) / SAMPLES as f32) * scale;
                    let uy = (y as f32 + (sy as f32 + 0.5) / SAMPLES as f32) * scale;
                    hits += usize::from(covers(glyph, ux, uy));
                }
            }
            if hits > 0 {
                let at = (y * size + x) * 4;
                let alpha = (hits * 255 / (SAMPLES * SAMPLES)) as u8;
                rgba[at..at + 4].copy_from_slice(&[r, g, b, alpha]);
            }
        }
    }
    rgba
}

/// Whether a point of the picture's 16-unit design is drawn (pure; 0–16 on each side, the centre at 8, 8).
fn covers(glyph: Glyph, x: f32, y: f32) -> bool {
    match glyph {
        // A dot, as Record's.
        Glyph::Record => ((x - 8.0).powi(2) + (y - 8.0).powi(2)).sqrt() <= 6.0,
        // A square, as Stop's.
        Glyph::Stop => (3.5..=12.5).contains(&x) && (3.5..=12.5).contains(&y),
        // Two bars.
        Glyph::Pause => (3.5..=12.5).contains(&y) && ((4.0..=6.75).contains(&x) || (9.25..=12.0).contains(&x)),
        // A triangle pointing at the end (play).
        Glyph::Resume => (4.5..=12.5).contains(&x) && (y - 8.0).abs() <= (12.5 - x) * 0.6,
        // A microphone: its head, the stand and the foot.
        Glyph::VoiceNote => {
            let head = ((x - 8.0) / 2.75).powi(2) + ((y - 6.0) / 4.25).powi(2) <= 1.0;
            let stand = (7.25..=8.75).contains(&x) && (10.0..=13.5).contains(&y);
            let foot = (5.0..=11.0).contains(&x) && (13.0..=14.5).contains(&y);
            head || stand || foot
        }
    }
}

/// The moment last followed, for a main window built later (it has no buttons until it is told).
static LAST: std::sync::Mutex<ThumbState> = std::sync::Mutex::new(ThumbState { recording: false, paused: false, can_record: false });

/// The buttons follow the moment (Windows; the tray's state calls it on the main thread as it changes).
pub fn follow(app: &AppHandle, s: ThumbState) {
    *LAST.lock().unwrap_or_else(|p| p.into_inner()) = s;
    #[cfg(windows)]
    win::follow(app, s);
    #[cfg(not(windows))]
    let _ = app;
}

/// The main window is ready (built now): its buttons, as the moment is, on the main thread (Windows).
pub fn window_ready(app: &AppHandle) {
    let s = *LAST.lock().unwrap_or_else(|p| p.into_inner());
    let handle = app.clone();
    let _ = app.run_on_main_thread(move || follow(&handle, s));
}

/// A press of a button: its command, as the menu bar's (the core's commands with the window closed too).
#[cfg_attr(not(windows), allow(dead_code))]
fn pressed(app: &AppHandle, id: u32, s: ThumbState) {
    let Some(action) = clicked(id, s) else { return };
    let Some(item) = crate::native_menu::item_id(&crate::native_menu::Pick::of(action)) else { return };
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        if let Err(e) = crate::start_log::by(crate::start_log::StartedBy::Press, crate::native_menu::picked(&app, &item)).await {
            crate::refusal::say(&app, &e.to_string(), crate::refusal::Asked::Other);
        }
    });
}

#[cfg(windows)]
mod win {
    use std::sync::Mutex;
    use std::sync::OnceLock;

    use tauri::{AppHandle, Manager};
    use windows::Win32::Foundation::{HWND, LPARAM, LRESULT, WPARAM};
    use windows::Win32::Graphics::Gdi::{CreateBitmap, DeleteObject, HGDIOBJ};
    use windows::Win32::System::Com::{CLSCTX_INPROC_SERVER, COINIT_APARTMENTTHREADED, CoCreateInstance, CoInitializeEx};
    use windows::Win32::UI::Shell::{
        DefSubclassProc, ITaskbarList3, RemoveWindowSubclass, SetWindowSubclass, TaskbarList, THB_FLAGS, THB_ICON, THB_TOOLTIP, THBF_DISMISSONCLICK, THBF_ENABLED, THBF_HIDDEN,
        THBN_CLICKED, THUMBBUTTON,
    };
    use windows::Win32::UI::WindowsAndMessaging::{CreateIconIndirect, GetSystemMetrics, HICON, ICONINFO, RegisterWindowMessageW, SM_CXSMICON, WM_COMMAND, WM_NCDESTROY};
    use windows::core::w;

    use super::{Glyph, ThumbState, glyph_rgba, pressed, thumbs};

    /// The app, for a press that comes back through the window's messages.
    static APP: OnceLock<AppHandle> = OnceLock::new();
    /// The moment the buttons show, and the window (its HWND as a number) they were added to.
    static NOW: Mutex<(ThumbState, isize)> = Mutex::new((ThumbState { recording: false, paused: false, can_record: false }, 0));
    /// The window subclassed (one main window at a time; a new one is subclassed again).
    static SUBCLASSED: Mutex<isize> = Mutex::new(0);
    const SUBCLASS_ID: usize = 0x454c_5448; // "ELTH"

    fn taskbar_created() -> u32 {
        static ID: OnceLock<u32> = OnceLock::new();
        // SAFETY: a registered message's id, the same for every caller in this session.
        *ID.get_or_init(|| unsafe { RegisterWindowMessageW(w!("TaskbarButtonCreated")) })
    }

    fn main_hwnd(app: &AppHandle) -> Option<HWND> {
        let raw = app.get_webview_window(crate::lifecycle::MAIN).and_then(|w| w.hwnd().ok()).map(|h| h.0 as isize)?;
        Some(HWND(raw as *mut core::ffi::c_void))
    }

    /// The buttons' pictures at the system's small icon size, made once (icons live as long as the app).
    fn icon(glyph: Glyph) -> HICON {
        static ICONS: OnceLock<[isize; 5]> = OnceLock::new();
        let all = ICONS.get_or_init(|| {
            // SAFETY: reads a system metric; 16 when it can't be read.
            let size = usize::try_from(unsafe { GetSystemMetrics(SM_CXSMICON) }).ok().filter(|s| (16..=64).contains(s)).unwrap_or(16);
            [Glyph::Record, Glyph::Stop, Glyph::Pause, Glyph::Resume, Glyph::VoiceNote].map(|g| make_icon(&glyph_rgba(g, size), size) as isize)
        });
        let at = match glyph {
            Glyph::Record => 0,
            Glyph::Stop => 1,
            Glyph::Pause => 2,
            Glyph::Resume => 3,
            Glyph::VoiceNote => 4,
        };
        HICON(all[at] as *mut core::ffi::c_void)
    }

    /// A `size` × `size` icon from RGBA (its colour bitmap BGRA with alpha, its mask all shown).
    fn make_icon(rgba: &[u8], size: usize) -> *mut core::ffi::c_void {
        let bgra: Vec<u8> = rgba.chunks(4).flat_map(|p| [p[2], p[1], p[0], p[3]]).collect();
        // A monochrome bitmap's rows are padded to 16 bits.
        let mask = vec![0u8; size.div_ceil(16) * 2 * size];
        let side = size as i32;
        // SAFETY: both bitmaps are made from buffers that outlive the calls, the icon copies them, and they are deleted
        // once it is made.
        unsafe {
            let colour = CreateBitmap(side, side, 1, 32, Some(bgra.as_ptr().cast()));
            let mono = CreateBitmap(side, side, 1, 1, Some(mask.as_ptr().cast()));
            let info = ICONINFO { fIcon: true.into(), xHotspot: 0, yHotspot: 0, hbmMask: mono, hbmColor: colour };
            let made = CreateIconIndirect(&info).map(|h| h.0).unwrap_or(core::ptr::null_mut());
            let _ = DeleteObject(HGDIOBJ(colour.0));
            let _ = DeleteObject(HGDIOBJ(mono.0));
            made
        }
    }

    /// The taskbar's interface on this (the main) thread, made once.
    fn taskbar() -> Option<ITaskbarList3> {
        thread_local! {
            static LIST: Option<ITaskbarList3> = {
                // SAFETY: COM on the main thread (already initialised there by the window's libraries: S_FALSE or
                // RPC_E_CHANGED_MODE are fine, it stays initialised for the app's life); the interface is released by its
                // owned wrapper.
                unsafe {
                    let _ = CoInitializeEx(None, COINIT_APARTMENTTHREADED);
                    let list: windows::core::Result<ITaskbarList3> = CoCreateInstance(&TaskbarList, None, CLSCTX_INPROC_SERVER);
                    list.ok().filter(|list| list.HrInit().is_ok())
                }
            };
        }
        LIST.with(|list| list.clone())
    }

    fn buttons(s: ThumbState) -> Vec<THUMBBUTTON> {
        thumbs(s)
            .iter()
            .map(|t| {
                let mut tip = [0u16; 260];
                for (at, unit) in crate::words::tr(t.words).encode_utf16().take(259).enumerate() {
                    tip[at] = unit;
                }
                THUMBBUTTON {
                    dwMask: THB_ICON | THB_TOOLTIP | THB_FLAGS,
                    iId: t.id,
                    iBitmap: 0,
                    hIcon: icon(t.glyph),
                    szTip: tip,
                    dwFlags: if t.shown { THBF_ENABLED | THBF_DISMISSONCLICK } else { THBF_HIDDEN },
                }
            })
            .collect()
    }

    /// Adds the buttons to the window (once its taskbar button exists), or changes them.
    fn show(hwnd: HWND, s: ThumbState, add: bool) {
        let Some(list) = taskbar() else { return };
        let all = buttons(s);
        // SAFETY: the window is ours and alive (on its own thread); the buttons are copied by the call.
        let done = unsafe { if add { list.ThumbBarAddButtons(hwnd, &all) } else { list.ThumbBarUpdateButtons(hwnd, &all) } };
        if done.is_ok() {
            let mut now = NOW.lock().unwrap_or_else(|p| p.into_inner());
            *now = (s, hwnd.0 as isize);
        }
    }

    pub fn follow(app: &AppHandle, s: ThumbState) {
        let _ = APP.set(app.clone());
        let Some(hwnd) = main_hwnd(app) else { return };
        subclass(hwnd);
        let added = NOW.lock().unwrap_or_else(|p| p.into_inner()).1 == hwnd.0 as isize;
        {
            let mut now = NOW.lock().unwrap_or_else(|p| p.into_inner());
            now.0 = s;
        }
        // Not yet added to this window: tried now (its taskbar button may be there already), else when it comes.
        show(hwnd, s, !added);
    }

    fn subclass(hwnd: HWND) {
        let mut done = SUBCLASSED.lock().unwrap_or_else(|p| p.into_inner());
        if *done == hwnd.0 as isize {
            return;
        }
        // SAFETY: the main window, on its own thread; the procedure only reads its messages and passes them on.
        if unsafe { SetWindowSubclass(hwnd, Some(on_message), SUBCLASS_ID, 0) }.as_bool() {
            *done = hwnd.0 as isize;
        }
    }

    unsafe extern "system" fn on_message(hwnd: HWND, msg: u32, wparam: WPARAM, lparam: LPARAM, _id: usize, _data: usize) -> LRESULT {
        if msg == WM_NCDESTROY {
            // The window goes: its subclass with it, and its buttons are forgotten (a new main window gets its own).
            // SAFETY: removing this procedure from the window that is being destroyed, on its own thread.
            let _ = unsafe { RemoveWindowSubclass(hwnd, Some(on_message), SUBCLASS_ID) };
            let mut done = SUBCLASSED.lock().unwrap_or_else(|p| p.into_inner());
            if *done == hwnd.0 as isize {
                *done = 0;
            }
            let mut now = NOW.lock().unwrap_or_else(|p| p.into_inner());
            if now.1 == hwnd.0 as isize {
                now.1 = 0;
            }
        } else if msg == taskbar_created() {
            // The taskbar button is (again) there: the buttons, as the moment is.
            let s = NOW.lock().unwrap_or_else(|p| p.into_inner()).0;
            show(hwnd, s, true);
        } else if msg == WM_COMMAND && ((wparam.0 >> 16) & 0xffff) as u32 == THBN_CLICKED {
            let id = (wparam.0 & 0xffff) as u32;
            let s = NOW.lock().unwrap_or_else(|p| p.into_inner()).0;
            if let Some(app) = APP.get() {
                pressed(app, id, s);
            }
            return LRESULT(0);
        }
        // SAFETY: every other message goes on to the window's own procedure.
        unsafe { DefSubclassProc(hwnd, msg, wparam, lparam) }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const IDLE: ThumbState = ThumbState { recording: false, paused: false, can_record: true };

    #[test]
    fn not_recording_record_now_and_a_voice_note_while_recording_stop_and_pause_or_resume() {
        let shown = |s: ThumbState| thumbs(s).into_iter().filter(|t| t.shown).map(|t| (t.words, t.action)).collect::<Vec<_>>();
        assert_eq!(shown(IDLE), [("Record now", "file.newRecording"), ("New voice note", "file.newVoiceNote")]);
        let recording = ThumbState { recording: true, ..IDLE };
        assert_eq!(shown(recording), [("Stop recording", "live.stopRecording"), ("Pause recording", "live.pauseRecording")]);
        assert_eq!(shown(ThumbState { paused: true, ..recording }), [("Stop recording", "live.stopRecording"), ("Resume recording", "live.pauseRecording")]);
        // A viewer's computer records nothing: no button.
        assert!(thumbs(ThumbState { can_record: false, ..IDLE }).iter().all(|t| !t.shown));
        assert!(thumbs(ThumbState { can_record: false, recording: true, ..IDLE }).iter().all(|t| !t.shown));
        // The same three ids always (Windows keeps them for the window's life).
        assert_eq!(thumbs(IDLE).map(|t| t.id), [RECORD_ID, PAUSE_ID, VOICE_NOTE_ID]);
        assert_eq!(thumbs(recording).map(|t| t.id), [RECORD_ID, PAUSE_ID, VOICE_NOTE_ID]);
    }

    #[test]
    fn a_press_runs_the_command_of_a_button_that_shows_only() {
        assert_eq!(clicked(RECORD_ID, IDLE), Some("file.newRecording"));
        assert_eq!(clicked(RECORD_ID, ThumbState { recording: true, ..IDLE }), Some("live.stopRecording"));
        assert_eq!(clicked(PAUSE_ID, IDLE), None, "hidden: nothing records");
        assert_eq!(clicked(VOICE_NOTE_ID, ThumbState { recording: true, ..IDLE }), None, "hidden while recording");
        assert_eq!(clicked(9, IDLE), None);
        // Each is a command of the action list the core runs (the window closed too), and its words are core words.
        let known = crate::words::known();
        for s in [IDLE, ThumbState { recording: true, ..IDLE }, ThumbState { recording: true, paused: true, ..IDLE }] {
            for t in thumbs(s) {
                assert!(crate::native_menu::item_id(&crate::native_menu::Pick::of(t.action)).is_some(), "{}", t.action);
                assert_eq!(crate::native_menu::route(t.action, crate::lifecycle::Phase::Absent), crate::native_menu::Route::Core, "{}", t.action);
                assert!(known.iter().any(|k| k == t.words), "{}", t.words);
            }
        }
    }

    #[test]
    fn its_pictures_are_still_at_the_system_s_small_icon_size_with_smoothed_edges_red_to_record_and_stop() {
        let red = &crate::tray::dot_colour(crate::tray::TrayState::Recording).unwrap()[..3];
        for size in [16, 20, 24, 32] {
            for glyph in [Glyph::Record, Glyph::Stop, Glyph::Pause, Glyph::Resume, Glyph::VoiceNote] {
                let rgba = glyph_rgba(glyph, size);
                assert_eq!(rgba.len(), size * size * 4, "{glyph:?} at {size}");
                assert_eq!(rgba[3], 0, "{glyph:?} at {size}: a clear corner");
                assert!(rgba.chunks(4).filter(|p| p[3] == 255).count() > size, "{glyph:?} at {size}: something solid");
            }
            let centre = |g: Glyph| {
                let at = ((size / 2) * size + size / 2) * 4;
                glyph_rgba(g, size)[at..at + 4].to_vec()
            };
            assert_eq!(&centre(Glyph::Record)[..3], red, "at {size}");
            assert_eq!(centre(Glyph::Record)[3], 255);
            assert_eq!(&centre(Glyph::Stop)[..3], red, "at {size}");
        }
        // Smoothed: a round edge has pixels part covered (neither clear nor solid).
        for glyph in [Glyph::Record, Glyph::Resume, Glyph::VoiceNote] {
            assert!(glyph_rgba(glyph, 24).chunks(4).any(|p| p[3] > 0 && p[3] < 255), "{glyph:?}");
        }
        assert_ne!(glyph_rgba(Glyph::Pause, 16), glyph_rgba(Glyph::Resume, 16));
        assert_ne!(glyph_rgba(Glyph::Record, 16), glyph_rgba(Glyph::Stop, 16));
        // Drawn at the system's small icon size.
        let code = include_str!("thumbs.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        assert!(code.contains("GetSystemMetrics(SM_CXSMICON)") && code.contains("make_icon(&glyph_rgba(g, size), size)"));
    }

    #[test]
    fn they_follow_the_tray_and_a_press_comes_back_through_the_window_s_messages() {
        let tray = include_str!("tray.rs");
        assert!(tray.contains("crate::thumbs::follow(app, thumb_state(&shape));"));
        // A main window built later gets them too, as the taskbar's red dot does.
        let lifecycle = include_str!("lifecycle.rs");
        let ready = &lifecycle[lifecycle.find("if label == MAIN && phase == Phase::Ready {").unwrap()..];
        assert!(ready[..ready.find("\n    }\n").unwrap()].contains("crate::thumbs::window_ready(app);"));
        let code = include_str!("thumbs.rs").split("#[cfg(test)]\nmod tests").next().unwrap();
        assert!(code.contains("RegisterWindowMessageW(w!(\"TaskbarButtonCreated\"))"), "added once the taskbar button exists");
        assert!(code.contains("msg == WM_COMMAND && ((wparam.0 >> 16) & 0xffff) as u32 == THBN_CLICKED"));
        assert!(code.contains("DefSubclassProc(hwnd, msg, wparam, lparam)"), "every other message passes on");
        // The window going takes its subclass with it, and a new main window is subclassed and given its buttons again.
        let gone = &code[code.find("if msg == WM_NCDESTROY {").unwrap()..];
        let gone = &gone[..gone.find("} else if").unwrap()];
        assert!(gone.contains("RemoveWindowSubclass(hwnd, Some(on_message), SUBCLASS_ID)") && gone.contains("*done = 0;") && gone.contains("now.1 = 0;"));
        assert!(code.contains("crate::words::tr(t.words)"), "the window's language");
    }
}
