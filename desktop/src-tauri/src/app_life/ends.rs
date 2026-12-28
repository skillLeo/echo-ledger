//! Windows ends the app: an installer through Restart Manager, a log-out, a shutdown. The real event loop in a process of
//! its own, sent what they send (`WM_QUERYENDSESSION` to every top-level window, then `WM_ENDSESSION`), above all in the
//! middle of a handler that runs messages itself, as a web view does while it is made or closed. tao ends the process at
//! `WM_ENDSESSION` at once, and there it panicked ("either event handler is re-entrant").
//!
//! Restart Manager sends `WM_CLOSE` too, to whoever has not ended by then. It is asked for real as well: the app has to be gone
//! by itself within seconds, and not by force after thirty.

use std::io::{BufRead, BufReader, Read};
use std::os::windows::io::AsRawHandle;
use std::os::windows::process::CommandExt;
use std::path::{Path, PathBuf};
use std::process::{Child, ChildStdout, Command, Stdio};
use std::time::{Duration, Instant};

use tauri::{Manager, RunEvent};
use windows::Win32::Foundation::{FILETIME, HANDLE, HWND, LPARAM, WPARAM};
use windows::Win32::UI::WindowsAndMessaging::{
    AppendMenuW, CreatePopupMenu, CreateWindowExW, DispatchMessageW, EnumWindows, GUI_INMENUMODE, GUITHREADINFO, GetGUIThreadInfo,
    GetWindowThreadProcessId, MF_STRING, MSG, PM_REMOVE, PeekMessageW, SMTO_NORMAL, SendMessageTimeoutW, TPM_RETURNCMD, TrackPopupMenu,
    TranslateMessage, WINDOW_EX_STYLE, WM_CLOSE, WM_ENDSESSION, WM_QUERYENDSESSION, WS_OVERLAPPEDWINDOW, WS_POPUP, WS_VISIBLE,
};
use windows::Win32::System::Threading::{DETACHED_PROCESS, GetCurrentThreadId, GetProcessTimes};
use windows::core::{BOOL, w};

/// What the ended app does when the end comes.
const SCENE: &str = "ECHOLEDGER_ENDS_SCENE";
/// Its data folder.
const DATA: &str = "ECHOLEDGER_ENDS_DATA";
/// Its own words, one a line.
const READY: &str = "[ends] ready";
const KEPT: &str = "[ends] kept";
const ENDED: &str = "[ends] ended";
const AGAIN: &str = "[ends] ready to keep again";
const NEVER: &str = "[ends] never ready again";
/// `ENDSESSION_CLOSEAPP`: Restart Manager ends the app, not the session.
const CLOSE_APP: isize = 1;
/// How long its handler runs messages, and how long its keeping takes.
const BUSY: Duration = Duration::from_millis(700);
const KEEPING: Duration = Duration::from_millis(1500);
const PATIENCE: Duration = Duration::from_secs(60);
/// Restart Manager ends an app by force this long after it asked.
const BY_FORCE: Duration = Duration::from_secs(30);
/// So soon the app is gone once nothing has to be kept any more.
const SOON: Duration = Duration::from_secs(5);

/// Runs the messages waiting on this thread for `long`, as `wait_with_pump` of a web view does inside a handler.
fn run_messages(long: Duration) {
    let until = Instant::now() + long;
    let mut message = MSG::default();
    while Instant::now() < until {
        // SAFETY: the thread's own queue.
        unsafe {
            while PeekMessageW(&raw mut message, None, 0, 0, PM_REMOVE).as_bool() {
                let _ = TranslateMessage(&raw const message);
                DispatchMessageW(&raw const message);
            }
        }
        std::thread::sleep(Duration::from_millis(2));
    }
}

/// Opens a menu on this thread, as a click on the tray icon does, and says so once it is open. It holds the thread until
/// somebody chooses, and nobody does.
fn open_menu() {
    // SAFETY: a window and a menu of this thread's own; the thread's number is asked for while it lives.
    unsafe {
        let main = GetCurrentThreadId();
        std::thread::spawn(move || {
            let mut state = GUITHREADINFO { cbSize: size_of::<GUITHREADINFO>() as u32, ..Default::default() };
            while GetGUIThreadInfo(main, &raw mut state).is_err() || !state.flags.contains(GUI_INMENUMODE) {
                std::thread::sleep(Duration::from_millis(10));
            }
            println!("{READY}");
        });
        let owner = CreateWindowExW(WINDOW_EX_STYLE(0), w!("STATIC"), w!("menu"), WS_POPUP, 0, 0, 10, 10, None, None, None, None).expect("the menu's window");
        let menu = CreatePopupMenu().expect("a menu");
        AppendMenuW(menu, MF_STRING, 1, w!("Choose")).expect("a line in it");
        let _ = TrackPopupMenu(menu, TPM_RETURNCMD, 0, 0, None, owner, None);
    }
}

/// Quits again and again until one of them keeps, as the next quit has to after a log-out that was called off.
fn keeps_again() {
    let since = Instant::now();
    let mut kept = false;
    while !kept && since.elapsed() < PATIENCE / 3 {
        tauri::async_runtime::block_on(super::quit_save().run(|| async { kept = true }));
        std::thread::sleep(Duration::from_millis(20));
    }
    println!("{}", if kept { AGAIN } else { NEVER });
}

/// The app that is ended: started by the tests below as a process of its own, with a scene.
#[test]
#[ignore = "the process that the tests beside it start and end"]
fn the_app_that_is_ended() {
    let Ok(scene) = std::env::var(SCENE) else { return };
    let mut context: tauri::Context = tauri::generate_context!();
    context.config_mut().app.windows.clear();
    let app = tauri::Builder::default().any_thread().build(context).expect("the app");
    assert!(super::win::answer_session_end(app.handle()), "the end of the session is answered");
    if scene == "stopping" {
        app.manage(crate::AppState::load(std::env::var(DATA).unwrap().into(), None));
    }
    app.run(move |handle, event| match event {
        RunEvent::Ready => {
            // As the app has one: Restart Manager takes a program without a window for something else.
            // SAFETY: a window of this thread's own.
            let _ = unsafe { CreateWindowExW(WINDOW_EX_STYLE(0), w!("STATIC"), w!("EchoLedger"), WS_OVERLAPPEDWINDOW | WS_VISIBLE, 0, 0, 200, 100, None, None, None, None) };
            let (scene, handle) = (scene.clone(), handle.clone());
            std::thread::spawn(move || {
                if scene == "called off" {
                    tauri::async_runtime::block_on(super::quit_save().run(|| async { println!("{KEPT}") }));
                    println!("{READY}");
                    return keeps_again();
                }
                if scene == "called off late" {
                    tauri::async_runtime::spawn(super::quit_save().run(|| async {
                        tokio::time::sleep(KEEPING).await;
                        println!("{KEPT}");
                    }));
                    while !super::quit_save().saving() {
                        std::thread::sleep(Duration::from_millis(5));
                    }
                    println!("{READY}");
                    return keeps_again();
                }
                if scene == "stopping" {
                    // Stopped a moment ago: nothing records, and its files are still being finished.
                    let state = handle.state::<crate::AppState>();
                    state.recording_sign_ins.bind("rec-1", crate::owner::SignIn::default());
                    {
                        let mut link = state.session_link.lock().unwrap();
                        link.start("rec-1");
                        link.begin_stop();
                    }
                    println!("{READY}");
                    std::thread::sleep(KEEPING);
                    state.session_link.lock().unwrap().end_stop("rec-1");
                    // Its decision is stored a moment later, and only then it is kept.
                    std::thread::sleep(BUSY);
                    println!("{KEPT}");
                    state.recording_sign_ins.forget("rec-1");
                    return;
                }
                if scene == "keeping" || scene == "stuck" {
                    let takes = if scene == "stuck" { PATIENCE } else { KEEPING };
                    tauri::async_runtime::spawn(super::quit_save().run(move || async move {
                        tokio::time::sleep(takes).await;
                        println!("{KEPT}");
                    }));
                    while !super::quit_save().saving() {
                        std::thread::sleep(Duration::from_millis(5));
                    }
                }
                if scene == "idle" || scene == "hangs" {
                    println!("{READY}");
                    return;
                }
                let _ = handle.run_on_main_thread(move || {
                    if scene == "menu" {
                        return open_menu();
                    }
                    println!("{READY}");
                    run_messages(BUSY);
                });
            });
        }
        RunEvent::ExitRequested { code, .. } => assert_eq!(code, Some(0), "the end goes as Quit goes"),
        RunEvent::Exit => {
            println!("{ENDED}");
            if scene == "hangs" {
                std::thread::sleep(PATIENCE);
            }
        }
        _ => {}
    });
}

/// Restart Manager, which every installer asks (`rstrtmgr.h`).
mod restart_manager {
    use windows::Win32::Foundation::FILETIME;

    /// `RM_UNIQUE_PROCESS`.
    #[repr(C)]
    #[derive(Clone, Copy)]
    pub struct Process {
        pub id: u32,
        pub started: FILETIME,
    }

    /// `RM_PROCESS_INFO`.
    #[repr(C)]
    #[derive(Clone, Copy)]
    pub struct Found {
        pub process: Process,
        pub name: [u16; 256],
        pub service: [u16; 64],
        /// `RM_APP_TYPE`: 1 has a window that shows, 2 has another one.
        pub kind: i32,
        pub status: u32,
        pub session: u32,
        pub restartable: i32,
    }

    #[link(name = "rstrtmgr")]
    unsafe extern "system" {
        pub fn RmStartSession(session: *mut u32, flags: u32, key: *mut u16) -> u32;
        pub fn RmRegisterResources(session: u32, files: u32, names: *const *const u16, processes: u32, process: *const Process, services: u32, service: *const *const u16) -> u32;
        pub fn RmGetList(session: u32, needed: *mut u32, count: *mut u32, found: *mut Found, reasons: *mut u32) -> u32;
        pub fn RmShutdown(session: u32, flags: u32, progress: *const core::ffi::c_void) -> u32;
        pub fn RmEndSession(session: u32) -> u32;
    }
}

/// This program once more, as one with windows: the app is one, and the tests are built as a console program, which Restart
/// Manager ends another way. Beside the first, where it finds what it needs, until the test is over.
struct WithWindows(PathBuf);

impl WithWindows {
    fn new() -> Self {
        let own = std::env::current_exe().unwrap();
        let mut program = std::fs::read(&own).unwrap();
        // `IMAGE_NT_HEADERS`: the signature, the file header of 20 bytes, and 68 bytes into the optional one its `Subsystem`.
        let headers = u32::from_le_bytes(program[0x3c..0x40].try_into().unwrap()) as usize;
        assert_eq!(&program[headers..headers + 4], b"PE\0\0");
        let subsystem = headers + 4 + 20 + 68;
        assert_eq!(program[subsystem..subsystem + 2], [3, 0], "a console program");
        program[subsystem] = 2;
        let copy = own.with_file_name(format!("ends-with-windows-{}.exe", std::process::id()));
        std::fs::write(&copy, program).unwrap();
        Self(copy)
    }
}

impl Drop for WithWindows {
    fn drop(&mut self) {
        let _ = std::fs::remove_file(&self.0);
    }
}

/// A test that fails leaves no app behind.
impl Drop for App {
    fn drop(&mut self) {
        let _ = self.child.kill();
        let _ = self.child.wait();
    }
}

struct App {
    child: Child,
    out: BufReader<ChildStdout>,
    _data: tempfile::TempDir,
}

impl App {
    fn start(scene: &str) -> Self {
        Self::start_as(&std::env::current_exe().unwrap(), scene)
    }

    fn start_as(program: &Path, scene: &str) -> Self {
        let data = tempfile::tempdir().unwrap();
        let mut child = Command::new(program)
            .args(["app_life::ends::the_app_that_is_ended", "--exact", "--ignored", "--nocapture", "--test-threads=1"])
            .env(SCENE, scene)
            .env(DATA, data.path())
            // As the app, which has no console.
            .creation_flags(DETACHED_PROCESS.0)
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        let mut out = BufReader::new(child.stdout.take().unwrap());
        let mut line = String::new();
        while !line.contains(READY) {
            line.clear();
            assert!(out.read_line(&mut line).unwrap() > 0, "{scene}: the app ended before it was ready");
        }
        Self { child, out, _data: data }
    }

    /// `message` to every top-level window of the app, one after another, as Restart Manager and a log-out send it. How
    /// many there were.
    fn send(&self, message: u32, wparam: usize, lparam: isize) -> usize {
        unsafe extern "system" fn of_app(window: HWND, found: LPARAM) -> BOOL {
            // SAFETY: the pair below, alive while EnumWindows runs.
            let (app, windows) = unsafe { &mut *(found.0 as *mut (u32, Vec<isize>)) };
            let mut owner = 0;
            unsafe { GetWindowThreadProcessId(window, Some(&raw mut owner)) };
            if owner == *app {
                windows.push(window.0 as isize);
            }
            BOOL(1)
        }
        let mut found: (u32, Vec<isize>) = (self.child.id(), Vec::new());
        // SAFETY: `found` outlives the call.
        unsafe { EnumWindows(Some(of_app), LPARAM(&raw mut found as isize)) }.unwrap();
        for &window in &found.1 {
            // A window whose app is gone by now takes nothing any more.
            // SAFETY: plain messages without a pointer.
            unsafe { SendMessageTimeoutW(HWND(window as *mut _), message, WPARAM(wparam), LPARAM(lparam), SMTO_NORMAL, 30_000, None) };
        }
        found.1.len()
    }

    /// Restart Manager ends the app, as an installer has it done, by force if it has to be. How long that took.
    fn restart_manager(&self) -> Duration {
        use restart_manager::{Found, Process, RmEndSession, RmGetList, RmRegisterResources, RmShutdown, RmStartSession};
        const FORCE: u32 = 1;
        let mut process = Process { id: self.child.id(), started: FILETIME::default() };
        let (mut exit, mut kernel, mut user) = (FILETIME::default(), FILETIME::default(), FILETIME::default());
        let (mut session, mut key) = (0, [0u16; 33]);
        // SAFETY: every pointer is to a variable of this function, and the process's handle lives as long as `child`.
        unsafe {
            GetProcessTimes(HANDLE(self.child.as_raw_handle()), &raw mut process.started, &raw mut exit, &raw mut kernel, &raw mut user).unwrap();
            assert_eq!(RmStartSession(&raw mut session, 0, key.as_mut_ptr()), 0);
            assert_eq!(RmRegisterResources(session, 0, std::ptr::null(), 1, &raw const process, 0, std::ptr::null()), 0);
            let (mut needed, mut count, mut reasons) = (0, 1, 0);
            let mut found: Found = std::mem::zeroed();
            assert_eq!(RmGetList(session, &raw mut needed, &raw mut count, &raw mut found, &raw mut reasons), 0);
            assert!(count == 1 && matches!(found.kind, 1 | 2), "it takes it for a program with windows: {count}, {}", found.kind);
            let asked = Instant::now();
            let answer = RmShutdown(session, FORCE, std::ptr::null());
            let took = asked.elapsed();
            RmEndSession(session);
            assert_eq!(answer, 0);
            took
        }
    }

    /// Its next words up to `word`, or up to the end of what it says.
    fn says(&mut self, word: &str) -> String {
        let mut said = String::new();
        while !said.contains(word) && !said.contains(NEVER) {
            if self.out.read_line(&mut said).unwrap() == 0 {
                break;
            }
        }
        said
    }

    fn running(&mut self) -> bool {
        self.child.try_wait().unwrap().is_none()
    }

    /// The app ended as Quit ends it, without a panic: its last words, after [`READY`].
    fn ended_well(mut self, scene: &str) -> String {
        let since = Instant::now();
        while self.running() {
            if since.elapsed() > PATIENCE {
                let _ = self.child.kill();
                panic!("{scene}: the app still runs {PATIENCE:?} after its end was asked for");
            }
            std::thread::sleep(Duration::from_millis(10));
        }
        let status = self.child.wait().unwrap();
        let (mut out, mut problems) = (String::new(), String::new());
        self.out.read_to_string(&mut out).unwrap();
        self.child.stderr.take().unwrap().read_to_string(&mut problems).unwrap();
        assert!(!problems.contains("panicked"), "{scene}: {problems}");
        assert_eq!(status.code(), Some(0), "{scene}: {out}{problems}");
        assert_eq!(out.matches(ENDED).count(), 1, "{scene}: ended once, the way Quit ends it: {out}{problems}");
        out
    }
}

fn close(app: &App) {
    assert!(app.send(WM_QUERYENDSESSION, 0, CLOSE_APP) > 0, "the app has no window to tell");
    app.send(WM_ENDSESSION, 1, CLOSE_APP);
    // Whoever has not ended by then: the quit still waits in the queue of one of these windows.
    app.send(WM_CLOSE, 0, 0);
}

#[test]
fn restart_manager_ends_the_app_within_seconds_and_what_is_being_kept_is_kept_first() {
    let program = WithWindows::new();
    for scene in ["idle", "busy", "keeping", "stopping", "idle", "stopping"] {
        let app = App::start_as(&program.0, scene);
        let took = app.restart_manager();
        let said = app.ended_well(scene);
        let keeps = scene == "keeping" || scene == "stopping";
        assert!(took < SOON + if keeps { KEEPING + BUSY } else { BUSY }, "{scene}: by itself, not by force: {took:?}");
        assert!(!keeps || said.find(KEPT).is_some_and(|kept| Some(kept) < said.find(ENDED)), "{scene}: kept first: {said}");
    }
}

#[test]
fn nobody_closes_the_windows_that_hear_the_end() {
    let app = App::start("keeping");
    app.send(WM_CLOSE, 0, 0);
    let asked = Instant::now();
    app.send(WM_QUERYENDSESSION, 0, CLOSE_APP);
    assert!(asked.elapsed() > Duration::from_millis(300), "the question is heard, and waits for the keeping: {:?}", asked.elapsed());
    app.send(WM_ENDSESSION, 1, CLOSE_APP);
    app.ended_well("closed before");
}

#[test]
fn a_quit_that_hangs_holds_nobody_up() {
    let app = App::start("hangs");
    let asked = Instant::now();
    close(&app);
    app.ended_well("hangs");
    assert!(asked.elapsed() < SOON + SOON, "{:?}", asked.elapsed());
}

#[test]
fn an_installer_ends_the_app_in_the_middle_of_a_handler_without_a_panic() {
    for round in 0..20 {
        let app = App::start("busy");
        close(&app);
        app.ended_well(&format!("busy {round}"));
    }
}

#[test]
fn an_installer_or_a_log_out_ends_an_app_that_does_nothing() {
    for flags in [CLOSE_APP, 0] {
        let app = App::start("idle");
        app.send(WM_QUERYENDSESSION, 0, flags);
        app.send(WM_ENDSESSION, 1, flags);
        app.ended_well(&format!("idle {flags}"));
    }
}

#[test]
fn the_end_waits_for_a_keeping_that_still_runs_whatever_came_before_it() {
    // The question first, or the end alone: then nothing else has waited for the keeping.
    for asked in [true, false] {
        let app = App::start("keeping");
        if asked {
            app.send(WM_QUERYENDSESSION, 0, CLOSE_APP);
        }
        app.send(WM_ENDSESSION, 1, CLOSE_APP);
        let said = app.ended_well(&format!("keeping, asked {asked}"));
        let (kept, ended) = (said.find(KEPT), said.find(ENDED));
        assert!(kept.is_some() && kept < ended, "kept first, asked {asked}: {said}");
    }
}

#[test]
fn an_open_menu_does_not_hold_the_end_up() {
    let app = App::start("menu");
    close(&app);
    app.ended_well("menu");
}

#[test]
fn a_keeping_that_never_ends_is_given_up_before_the_app_is_ended_by_force() {
    let app = App::start("stuck");
    let asked = Instant::now();
    close(&app);
    let said = app.ended_well("stuck");
    assert!(!said.contains(KEPT) && asked.elapsed() >= super::SAVE_LIMIT, "waited for as long as every quit waits: {:?}", asked.elapsed());
    assert!(asked.elapsed() < BY_FORCE, "one limit for the question and the end: {:?}", asked.elapsed());
}

#[test]
fn an_end_said_twice_ends_once_and_a_log_out_that_was_called_off_ends_nothing() {
    let app = App::start("busy");
    close(&app);
    // It may be gone by now: then nobody hears this.
    app.send(WM_QUERYENDSESSION, 0, CLOSE_APP);
    app.send(WM_ENDSESSION, 1, CLOSE_APP);
    app.ended_well("twice");

    let mut app = App::start("idle");
    app.send(WM_QUERYENDSESSION, 0, 0);
    app.send(WM_ENDSESSION, 0, 0);
    std::thread::sleep(Duration::from_secs(2));
    assert!(app.running(), "someone called the log-out off: the app goes on");
    close(&app);
    app.ended_well("called off, then ended");
}

#[test]
fn after_a_log_out_that_was_called_off_the_next_quit_keeps_again() {
    let mut app = App::start("called off");
    app.send(WM_QUERYENDSESSION, 0, 0);
    app.send(WM_ENDSESSION, 0, 0);
    let said = app.says(AGAIN);
    assert!(said.contains(AGAIN), "{said}");
    close(&app);
    app.ended_well("called off, then ended");
}

#[test]
fn a_log_out_that_is_called_off_while_the_recording_is_still_being_kept_waits_for_it() {
    let mut app = App::start("called off late");
    std::thread::scope(|scope| {
        // The question waits for the keeping; Windows takes it back meanwhile.
        scope.spawn(|| app.send(WM_QUERYENDSESSION, 0, 0));
        std::thread::sleep(KEEPING / 4);
        app.send(WM_ENDSESSION, 0, 0);
    });
    let said = app.says(AGAIN);
    let (kept, again) = (said.find(KEPT), said.find(AGAIN));
    assert!(kept.is_some() && kept < again, "{said}");
    close(&app);
    app.ended_well("called off late, then ended");
}
