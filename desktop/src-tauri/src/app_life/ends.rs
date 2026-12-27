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
    DispatchMessageW, EnumWindows, GetWindowThreadProcessId, MSG, PM_REMOVE, PeekMessageW, SMTO_NORMAL, SendMessageTimeoutW, TranslateMessage,
    WM_ENDSESSION, WM_QUERYENDSESSION,
};
use windows::core::BOOL;

/// What the ended app does when the end comes.
const SCENE: &str = "ECHOLEDGER_ENDS_SCENE";
/// Its own words, one a line.
const READY: &str = "[ends] ready";
const KEPT: &str = "[ends] kept";
const ENDED: &str = "[ends] ended";
/// `ENDSESSION_CLOSEAPP`: Restart Manager ends the app, not the session.
const CLOSE_APP: isize = 1;
/// How long its handler runs messages, and how long its keeping takes.
const BUSY: Duration = Duration::from_millis(700);
const KEEPING: Duration = Duration::from_millis(1500);
const PATIENCE: Duration = Duration::from_secs(60);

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
                if scene == "keeping" {
                    tauri::async_runtime::spawn(super::quit_save().run(|| async {
                        tokio::time::sleep(KEEPING).await;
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
                let _ = handle.run_on_main_thread(|| {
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

    /// `message` to every top-level window of the app, one after another, as Restart Manager and a log-out send it.
    fn send(&self, message: u32, wparam: usize, lparam: isize) {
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
        assert!(!found.1.is_empty(), "the app has no window to tell");
        for window in found.1 {
            // A window whose app is gone by now takes nothing any more.
            // SAFETY: plain messages without a pointer.
            unsafe { SendMessageTimeoutW(HWND(window as *mut _), message, WPARAM(wparam), LPARAM(lparam), SMTO_NORMAL, 30_000, None) };
        }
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
    app.send(WM_QUERYENDSESSION, 0, CLOSE_APP);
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
fn an_end_said_twice_ends_once_and_a_log_out_that_was_called_off_ends_nothing() {
    let app = App::start("busy");
    close(&app);
    close(&app);
    app.ended_well("twice");

    let mut app = App::start("idle");
    app.send(WM_QUERYENDSESSION, 0, 0);
    app.send(WM_ENDSESSION, 0, 0);
    std::thread::sleep(Duration::from_secs(2));
    assert!(app.running(), "someone called the log-out off: the app goes on");
    close(&app);
    app.ended_well("called off, then ended");
}
