//! Windows' own windows: a question, a password, a file to choose; and the desktop, the clipboard and the drives.

use std::ffi::{OsStr, OsString, c_void};
use std::mem::size_of;
use std::os::windows::ffi::{OsStrExt, OsStringExt};
use std::path::{Path, PathBuf};
use std::ptr::{null, null_mut};
use std::sync::atomic::{AtomicBool, Ordering::SeqCst};
use std::time::Duration;

use sign_laptop::words::Words;
use windows_sys::Win32::Foundation::{ERROR_ALREADY_EXISTS, GetLastError, GlobalFree, HINSTANCE, HWND, LPARAM, S_OK, WPARAM};
use windows_sys::Win32::Storage::FileSystem::{GetDriveTypeW, GetLogicalDrives};
use windows_sys::Win32::System::Com::{COINIT_APARTMENTTHREADED, CoInitializeEx, CoTaskMemFree};
use windows_sys::Win32::System::DataExchange::{CloseClipboard, EmptyClipboard, OpenClipboard, SetClipboardData};
use windows_sys::Win32::System::Diagnostics::Debug::{
    EXCEPTION_POINTERS, SEM_FAILCRITICALERRORS, SEM_NOGPFAULTERRORBOX, SEM_NOOPENFILEERRORBOX, SetErrorMode, SetUnhandledExceptionFilter,
};
use windows_sys::Win32::System::ErrorReporting::{WER_FAULT_REPORTING_FLAG_NOHEAP, WerSetFlags};
use windows_sys::Win32::System::LibraryLoader::{GetModuleHandleW, LOAD_LIBRARY_SEARCH_SYSTEM32, SetDefaultDllDirectories};
use windows_sys::Win32::System::Memory::{GMEM_MOVEABLE, GlobalAlloc, GlobalLock, GlobalUnlock};
use windows_sys::Win32::System::Ole::CF_UNICODETEXT;
use windows_sys::Win32::System::Threading::{CreateMutexW, GetCurrentProcess, TerminateProcess};
use windows_sys::Win32::UI::Controls::Dialogs::{
    GetOpenFileNameW, OFN_DONTADDTORECENT, OFN_EXPLORER, OFN_FILEMUSTEXIST, OFN_HIDEREADONLY, OFN_NOCHANGEDIR, OFN_PATHMUSTEXIST, OPENFILENAMEW,
};
use windows_sys::Win32::UI::Controls::{
    TASKDIALOG_BUTTON, TASKDIALOGCONFIG, TASKDIALOGCONFIG_0, TD_WARNING_ICON, TDF_ALLOW_DIALOG_CANCELLATION, TDF_CALLBACK_TIMER,
    TDF_SHOW_MARQUEE_PROGRESS_BAR, TDF_SIZE_TO_CONTENT, TDM_CLICK_BUTTON, TDM_SET_PROGRESS_BAR_MARQUEE, TDN_CREATED, TDN_TIMER, TaskDialogIndirect,
};
use windows_sys::Win32::UI::Shell::{FOLDERID_Desktop, FOLDERID_Documents, FOLDERID_Downloads, FOLDERID_Profile, SHGetKnownFolderPath, ShellExecuteW};
use windows_sys::Win32::UI::WindowsAndMessaging::{
    CreateWindowExW, DestroyWindow, DialogBoxParamW, EndDialog, FindWindowW, GWL_EXSTYLE, GetDlgItemTextW, GetWindowLongPtrW, HWND_MESSAGE, HWND_NOTOPMOST,
    HWND_TOPMOST, IDCANCEL, IDOK, MB_ICONWARNING, MB_OKCANCEL, MessageBoxW, PostMessageW, SW_SHOWNORMAL, SWP_ASYNCWINDOWPOS, SWP_NOMOVE, SWP_NOSIZE,
    SendMessageW, SetDlgItemTextW, SetForegroundWindow, SetWindowLongPtrW, SetWindowPos, SetWindowTextW, WM_COMMAND, WM_INITDIALOG, WS_EX_TOPMOST,
};
use windows_sys::core::{GUID, HRESULT, PCWSTR};
use zeroize::Zeroizing;

/// The button that Enter presses, and the one that also stands for Esc and the cross.
pub const FIRST: i32 = 101;
pub const CLOSE: i32 = IDCANCEL;

/// The numbers in resources/program.rc.
const ICON: u16 = 1;
const PASSWORD_WINDOW: u16 = 2;
const PASSWORD_WORDS: i32 = 10;
const PASSWORD_FIELD: i32 = 11;
/// Where a dialog keeps a pointer of its owner: behind two others.
const DWLP_USER: i32 = 2 * size_of::<usize>() as i32;

fn wide(text: impl AsRef<OsStr>) -> Vec<u16> {
    text.as_ref().encode_wide().chain([0]).collect()
}

fn number(resource: u16) -> PCWSTR {
    resource as usize as PCWSTR
}

fn instance() -> HINSTANCE {
    unsafe { GetModuleHandleW(null()) }
}

/// Before anything else. A program that stops half-way must leave no picture of its memory behind, neither on the disk nor on
/// its way to Microsoft; and Windows' parts are taken from Windows' own folder, never from the folder of the download.
pub fn protect() {
    unsafe extern "system" fn end(_: *const EXCEPTION_POINTERS) -> i32 {
        unsafe { TerminateProcess(GetCurrentProcess(), 3) };
        1
    }
    unsafe {
        SetErrorMode(SEM_FAILCRITICALERRORS | SEM_NOGPFAULTERRORBOX | SEM_NOOPENFILEERRORBOX);
        WerSetFlags(WER_FAULT_REPORTING_FLAG_NOHEAP);
        SetUnhandledExceptionFilter(Some(end));
        SetDefaultDllDirectories(LOAD_LIBRARY_SEARCH_SYSTEM32);
        CoInitializeEx(null(), COINIT_APARTMENTTHREADED as u32);
    }
}

/// `false`: the program for this version is already open. The mark stays until this program ends.
pub fn alone(title: &str) -> bool {
    let name = wide(format!("Local\\{title}"));
    unsafe { !CreateMutexW(null(), 0, name.as_ptr()).is_null() && GetLastError() != ERROR_ALREADY_EXISTS }
}

/// Puts a window above every other one and gives it the keyboard; without `stay` another window may lie over it later.
/// `false`: Windows allows neither. When it only keeps the keyboard back, the window can still be seen.
fn raise(window: HWND, stay: bool) -> bool {
    let place = |after| unsafe { SetWindowPos(window, after, 0, 0, 0, 0, SWP_ASYNCWINDOWPOS | SWP_NOMOVE | SWP_NOSIZE) != 0 };
    let above = place(HWND_TOPMOST) && (stay || place(HWND_NOTOPMOST));
    unsafe { SetForegroundWindow(window) != 0 || above }
}

/// Brings the window with this title to the front. After a quick second double-click it may not be on the screen yet, and a
/// slow computer needs some seconds for it.
pub fn to_front(title: &str) -> bool {
    let (class, title) = (wide("#32770"), wide(title));
    (0..300).any(|_| {
        let window = unsafe { FindWindowW(class.as_ptr(), title.as_ptr()) };
        if window.is_null() {
            std::thread::sleep(Duration::from_millis(50));
            return false;
        }
        raise(window, unsafe { GetWindowLongPtrW(window, GWL_EXSTYLE) } as u32 & WS_EX_TOPMOST != 0)
    })
}

pub struct Dialog<'a> {
    pub title: &'a str,
    pub words: &'a Words,
    /// The small line at the bottom.
    pub footer: &'a str,
    /// Enter presses the first one.
    pub buttons: &'a [(i32, &'a str)],
    pub warning: bool,
    /// Stays above the text's window, which opens at the same moment.
    pub on_top: bool,
}

/// What a window needs while it is open.
struct Open<'a> {
    on_top: bool,
    until: Option<&'a AtomicBool>,
}

/// Shows a window and waits for a button.
pub fn show(dialog: &Dialog) -> i32 {
    open_dialog(dialog, None)
}

fn open_dialog(dialog: &Dialog, until: Option<&AtomicBool>) -> i32 {
    let (title, main, text, footer) = (wide(dialog.title), wide(&dialog.words.main), wide(&dialog.words.text), wide(dialog.footer));
    let labels: Vec<_> = dialog.buttons.iter().map(|(_, label)| wide(label)).collect();
    let buttons: Vec<_> = dialog.buttons.iter().zip(&labels).map(|((id, _), label)| TASKDIALOG_BUTTON { nButtonID: *id, pszButtonText: label.as_ptr() }).collect();
    let open = Open { on_top: dialog.on_top, until };
    let config = TASKDIALOGCONFIG {
        cbSize: size_of::<TASKDIALOGCONFIG>() as u32,
        hInstance: instance(),
        dwFlags: TDF_ALLOW_DIALOG_CANCELLATION
            | TDF_SIZE_TO_CONTENT
            | if until.is_some() { TDF_CALLBACK_TIMER | TDF_SHOW_MARQUEE_PROGRESS_BAR } else { 0 },
        pszWindowTitle: title.as_ptr(),
        Anonymous1: TASKDIALOGCONFIG_0 { pszMainIcon: if dialog.warning { TD_WARNING_ICON } else { number(ICON) } },
        pszMainInstruction: main.as_ptr(),
        pszContent: text.as_ptr(),
        cButtons: buttons.len() as u32,
        pButtons: buttons.as_ptr(),
        nDefaultButton: dialog.buttons[0].0,
        pszFooter: if dialog.footer.is_empty() { null() } else { footer.as_ptr() },
        pfCallback: Some(notice),
        lpCallbackData: &raw const open as isize,
        ..Default::default()
    };
    let mut pressed = CLOSE;
    if unsafe { TaskDialogIndirect(&config, &mut pressed, null_mut(), null_mut()) } == S_OK {
        return pressed;
    }
    // Windows could not draw it: the same words in its oldest and simplest window. OK is the first button.
    let plain = wide(format!("{}\n\n{}\n\nOK: {}", dialog.words.main, dialog.words.text, dialog.buttons[0].1));
    match unsafe { MessageBoxW(null_mut(), plain.as_ptr(), title.as_ptr(), MB_OKCANCEL | MB_ICONWARNING) } {
        IDOK => dialog.buttons[0].0,
        _ => CLOSE,
    }
}

unsafe extern "system" fn notice(window: HWND, message: u32, _: WPARAM, _: LPARAM, open: isize) -> HRESULT {
    let open = unsafe { &*(open as *const Open) };
    match message as i32 {
        TDN_CREATED => {
            raise(window, open.on_top);
            if open.until.is_some() {
                unsafe { SendMessageW(window, TDM_SET_PROGRESS_BAR_MARQUEE as u32, 1, 0) };
            }
        }
        TDN_TIMER if open.until.is_some_and(|ready| ready.load(SeqCst)) => unsafe {
            PostMessageW(window, TDM_CLICK_BUTTON as u32, CLOSE as WPARAM, 0);
        },
        _ => {}
    }
    S_OK
}

/// Works beside a window that shows it. Its button ends the work early: `work` asks its argument now and then. Work that is
/// ready within a moment shows no window at all.
pub fn while_open<T: Send>(dialog: &Dialog, work: impl FnOnce(&dyn Fn() -> bool) -> T + Send) -> T {
    let (ready, stop) = (AtomicBool::new(false), AtomicBool::new(false));
    std::thread::scope(|threads| {
        let worker = threads.spawn(|| {
            let result = work(&|| stop.load(SeqCst));
            ready.store(true, SeqCst);
            result
        });
        for _ in 0..12 {
            if !ready.load(SeqCst) {
                std::thread::sleep(Duration::from_millis(50));
            }
        }
        if !ready.load(SeqCst) {
            open_dialog(dialog, Some(&ready));
            stop.store(true, SeqCst);
        }
        worker.join().expect("a panic ends the program before")
    })
}

struct Password {
    title: Vec<u16>,
    words: Vec<u16>,
    typed: Zeroizing<Vec<u16>>,
}

/// Asks for the password of a key file. `None`: the person does not want to go on.
pub fn password(title: &str, words: &str) -> Option<Zeroizing<String>> {
    let mut password = Password { title: wide(title), words: wide(words), typed: Zeroizing::new(vec![0; 1024]) };
    let pressed = unsafe { DialogBoxParamW(instance(), number(PASSWORD_WINDOW), null_mut(), Some(password_window), &raw mut password as LPARAM) };
    let end = password.typed.iter().position(|c| *c == 0).unwrap_or(0);
    (pressed == IDOK as isize).then(|| Zeroizing::new(String::from_utf16_lossy(&password.typed[..end])))
}

unsafe extern "system" fn password_window(window: HWND, message: u32, wparam: WPARAM, lparam: LPARAM) -> isize {
    match message {
        WM_INITDIALOG => unsafe {
            SetWindowLongPtrW(window, DWLP_USER, lparam);
            let password = &*(lparam as *const Password);
            SetWindowTextW(window, password.title.as_ptr());
            SetDlgItemTextW(window, PASSWORD_WORDS, password.words.as_ptr());
            raise(window, false);
            1
        },
        WM_COMMAND if wparam & 0xffff == IDOK as usize => unsafe {
            let password = &mut *(GetWindowLongPtrW(window, DWLP_USER) as *mut Password);
            GetDlgItemTextW(window, PASSWORD_FIELD, password.typed.as_mut_ptr(), password.typed.len() as i32);
            SetDlgItemTextW(window, PASSWORD_FIELD, wide("").as_ptr());
            EndDialog(window, IDOK as isize);
            1
        },
        WM_COMMAND if wparam & 0xffff == IDCANCEL as usize => unsafe {
            EndDialog(window, IDCANCEL as isize);
            1
        },
        _ => 0,
    }
}

/// Lets the person point at a file. It is not added to Windows' list of recent files.
pub fn choose_file(title: &str, begin: Option<&Path>) -> Option<PathBuf> {
    let (title, filter) = (wide(title), wide("All files\0*.*\0"));
    let begin = begin.map(wide);
    let mut file = vec![0; 32768];
    let mut open = OPENFILENAMEW {
        lStructSize: size_of::<OPENFILENAMEW>() as u32,
        lpstrFilter: filter.as_ptr(),
        lpstrFile: file.as_mut_ptr(),
        nMaxFile: file.len() as u32,
        lpstrInitialDir: begin.as_ref().map_or(null(), |folder| folder.as_ptr()),
        lpstrTitle: title.as_ptr(),
        Flags: OFN_DONTADDTORECENT | OFN_EXPLORER | OFN_FILEMUSTEXIST | OFN_HIDEREADONLY | OFN_NOCHANGEDIR | OFN_PATHMUSTEXIST,
        ..Default::default()
    };
    (unsafe { GetOpenFileNameW(&mut open) } != 0).then(|| {
        let end = file.iter().position(|c| *c == 0).unwrap_or(file.len());
        OsString::from_wide(&file[..end]).into()
    })
}

fn known_folder(id: &GUID) -> Option<PathBuf> {
    let mut found = null_mut();
    unsafe {
        let there = SHGetKnownFolderPath(id, 0, null_mut(), &mut found) == S_OK;
        let folder = there.then(|| {
            let length = (0..).take_while(|at| *found.add(*at) != 0).count();
            OsString::from_wide(std::slice::from_raw_parts(found, length)).into()
        });
        CoTaskMemFree(found as *const c_void);
        folder
    }
}

/// The desktop as the person sees it, also when OneDrive has moved it.
pub fn desktop() -> Option<PathBuf> {
    known_folder(&FOLDERID_Desktop)
}

/// Where a file that a person has put away can be, the likeliest places first.
pub fn places() -> Vec<PathBuf> {
    const REMOVABLE: u32 = 2;
    const FIXED: u32 = 3;
    let own = [&FOLDERID_Desktop, &FOLDERID_Documents, &FOLDERID_Downloads, &FOLDERID_Profile];
    let there = unsafe { GetLogicalDrives() };
    let drives = (b'A'..=b'Z').enumerate().filter(|(at, _)| there & (1 << at) != 0).map(|(_, letter)| format!("{}:\\", letter as char));
    let drives = drives.filter(|drive| matches!(unsafe { GetDriveTypeW(wide(drive).as_ptr()) }, REMOVABLE | FIXED));
    own.into_iter().filter_map(known_folder).chain(drives.map(PathBuf::from)).collect()
}

/// Copies a text. Another program may hold the clipboard for a moment, so it is tried for a second.
pub fn copy(text: &str) -> bool {
    let text = wide(text);
    unsafe {
        // The clipboard wants an owner: a window that nobody sees.
        let owner = CreateWindowExW(0, wide("STATIC").as_ptr(), null(), 0, 0, 0, 0, 0, HWND_MESSAGE, null_mut(), instance(), null());
        let open = (0..20).any(|_| OpenClipboard(owner) != 0 || {
            std::thread::sleep(Duration::from_millis(50));
            false
        });
        let copied = open && {
            EmptyClipboard();
            let memory = GlobalAlloc(GMEM_MOVEABLE, text.len() * 2);
            let place = GlobalLock(memory) as *mut u16;
            let copied = !place.is_null() && {
                place.copy_from_nonoverlapping(text.as_ptr(), text.len());
                GlobalUnlock(memory);
                !SetClipboardData(CF_UNICODETEXT.into(), memory).is_null()
            };
            if !copied {
                GlobalFree(memory);
            }
            CloseClipboard();
            copied
        };
        DestroyWindow(owner);
        copied
    }
}

/// Opens a text file as a double-click does.
pub fn open_text(file: &Path) {
    unsafe { ShellExecuteW(null_mut(), wide("open").as_ptr(), wide(file).as_ptr(), null(), null(), SW_SHOWNORMAL) };
}
