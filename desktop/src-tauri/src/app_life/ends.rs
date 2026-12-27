//! Windows ends the app: an installer through Restart Manager, a log-out, a shutdown. The real event loop in a process of
//! its own, sent what they send (`WM_QUERYENDSESSION` to every top-level window, then `WM_ENDSESSION`), above all in the
//! middle of a handler that runs messages itself, as a web view does while it is made or closed. tao ends the process at
//! `WM_ENDSESSION` at once, and there it panicked ("either event handler is re-entrant").

use std::io::{BufRead, BufReader, Read};
use std::process::{Child, ChildStdout, Command, Stdio};
use std::time::{Duration, Instant};

use tauri::RunEvent;
use windows::Win32::Foundation::{HWND, LPARAM, WPARAM};
use windows::Win32::UI::WindowsAndMessaging::{
    AppendMenuW, CreatePopupMenu, CreateWindowExW, DispatchMessageW, EnumWindows, GUI_INMENUMODE, GUITHREADINFO, GetGUIThreadInfo,
    GetWindowThreadProcessId, MF_STRING, MSG, PM_REMOVE, PeekMessageW, SMTO_NORMAL, SendMessageTimeoutW, TPM_RETURNCMD, TrackPopupMenu,
    TranslateMessage, WINDOW_EX_STYLE, WM_ENDSESSION, WM_QUERYENDSESSION, WS_POPUP,
};
use windows::Win32::System::Threading::GetCurrentThreadId;
use windows::core::{BOOL, w};

/// What the ended app does when the end comes.
const SCENE: &str = "ECHOLEDGER_ENDS_SCENE";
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
    app.run(move |handle, event| match event {
        RunEvent::Ready => {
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
                if scene == "idle" {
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
        RunEvent::Exit => println!("{ENDED}"),
        _ => {}
    });
}

struct App {
    child: Child,
    out: BufReader<ChildStdout>,
}

impl App {
    fn start(scene: &str) -> Self {
        let mut child = Command::new(std::env::current_exe().unwrap())
            .args(["app_life::ends::the_app_that_is_ended", "--exact", "--ignored", "--nocapture", "--test-threads=1"])
            .env(SCENE, scene)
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
        Self { child, out }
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
