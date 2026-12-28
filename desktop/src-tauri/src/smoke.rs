//! The smoke test (v1.5, Phase 1B): `EchoLedger --smoke-test` (or `ECHOLEDGER_SMOKE_TEST=1`) starts the real app against
//! a temporary folder with no account, opens its windows, waits until every page says it is ready, quits and exits 0.
//! A window that does not come up, or a hang past [`TIMEOUT`], exits non-zero. The CI workflows run it on the built app
//! (`desktop/scripts/smoke-mac.sh`, `smoke-windows.ps1`).
//!
//! It ends its pages' processes while it records a made-up tone, too: the recording must go on and the pages come back.
//! It does nothing else, and it is harmless if a person runs it: no network, no device opened, no permission asked, no
//! shortcut taken, no keychain read, nothing written to the real data folder, and a running EchoLedger is left alone
//! (the single-instance hand-over is not installed, so the test is its own process). `run()` in lib.rs returns from
//! its setup before anything that records, uploads or polls starts; `tests/app_config.rs` holds it to that.

pub mod changes;
pub mod freezes;
#[cfg(target_os = "macos")]
pub mod keyboard;
pub mod stands;
pub mod words;

use std::path::{Path, PathBuf};
use std::sync::OnceLock;
use std::time::{Duration, Instant};

use crate::lifecycle::{self, MAIN, Phase};
use crate::overlay;
use crate::screens::store::KeySource;

pub const ARG: &str = "--smoke-test";
pub const ENV: &str = "ECHOLEDGER_SMOKE_TEST";
/// The whole test, from the first window asked for to the last one ready (a first WebView2 start on a runner is slow).
pub const TIMEOUT: Duration = Duration::from_secs(170);
/// How often the windows are looked at.
const POLL: Duration = Duration::from_millis(200);
/// What `lifecycle` calls the test's use of a window.
const USE: &str = "smoke";

/// Exit codes other than 0: something failed to open, or the test ran out of time.
pub const EXIT_WINDOW_FAILED: i32 = 2;
pub const EXIT_TIMED_OUT: i32 = 3;
/// A Mac only: the app is not set up as a normal app must be (`mac_app_problem`). Not 4, 5 or 6, the Share Check's.
pub const EXIT_MAC_APP: i32 = 7;
/// Windows: a window's display affinity is not the capture policy's (`windows_capture_problem`).
pub const EXIT_CAPTURE_POLICY: i32 = 10;
/// Two floating windows cover each other with room for them all on the display (`stack_problem`, PILL-06), or they did
/// not stand still within [`STACK_SETTLE_WITHIN`].
pub const EXIT_STACK: i32 = 11;
/// Windows does not have a window on the screen that EchoLedger shows, or has one there that it put away
/// ([`on_screen_problem`]).
pub const EXIT_ON_SCREEN: i32 = 13;
/// The windows' pages were ended while a recording ran, and a page did not come back or the recording lost sound
/// ([`recording_outlives_its_pages`]).
pub const EXIT_PAGE_LOST: i32 = 14;
/// How long the pages may take to come back.
pub const BACK_WITHIN: Duration = Duration::from_secs(30);
/// What a recording may miss of the time it ran, and each side of its length: its start and its end.
pub const SOUND_SLACK: Duration = Duration::from_millis(500);
/// The recording runs at least this long, however fast the pages are back.
pub const RECORD_AT_LEAST: Duration = Duration::from_secs(6);
/// How long after a window was shown, put away or changed Windows is asked whether it is on the screen.
pub const ON_SCREEN_AFTER: Duration = Duration::from_secs(1);
/// How long the floating windows may take to stand still once the rest has passed ([`stood_still`]).
pub const STACK_SETTLE_WITHIN: Duration = Duration::from_secs(10);
/// The async runtime (where windows are built and the pages' commands run) made no progress for [`STALL`].
pub const EXIT_STALLED: i32 = 8;
/// How long the async runtime may make no progress before the test says it stalled.
pub const STALL: Duration = Duration::from_secs(20);
/// How often a heartbeat on the async runtime counts, and how often a waiting test says so again.
const HEARTBEAT: Duration = Duration::from_millis(250);
const SAY_AGAIN: Duration = Duration::from_secs(10);
/// The runtime is alive when its heartbeat moved within this long.
pub const ALIVE: Duration = Duration::from_millis(4 * 250);
/// Once every window is ready, the runtime must stay alive this long before the test passes.
pub const SETTLE: Duration = Duration::from_secs(5);
/// Asking what the permissions are (`permissions_status`, as every page that shows them does) got no answer within
/// [`PERMISSIONS_WITHIN`]: a lock waited on itself.
pub const EXIT_PERMISSIONS_HUNG: i32 = 9;
/// How long the permissions may take to answer: they read the system once, never a prompt.
pub const PERMISSIONS_WITHIN: Duration = Duration::from_secs(10);

/// What is wrong with the Mac app's set-up, if anything (pure): the Dock's Quit must keep a recording first, the main
/// window must be an ordinary titled window ([`main_window_problem`]), every floating window must be a non-activating
/// panel (it floats over a full-screen meeting without taking the focus), and every window's sharing type, the main one
/// included, must be the capture policy's under the default setting after the floating windows' class changed
/// ([`crate::privacy::policy_problem`]: the windows with live words hidden, the others shown).
pub fn mac_app_problem(answers_quits: bool, main: &crate::mac_check::WindowFacts, windows: &[crate::mac_check::WindowFacts]) -> Option<String> {
    if !answers_quits {
        return Some("the application delegate does not answer applicationShouldTerminate:".into());
    }
    if let Some(problem) = main_window_problem(main) {
        return Some(problem);
    }
    if let Some(w) = windows.iter().find(|w| !w.panel) {
        return Some(format!("the {} window is not a non-activating panel ({})", w.label, w.line()));
    }
    // Never a box before the page draws (a flat grey one on a busy Mac): clear, see-through from the build until the
    // page drew, then shown.
    if let Some(w) = windows.iter().find(|w| !w.clear) {
        return Some(format!("the {} window is not clear: it paints a box behind its page ({})", w.label, w.line()));
    }
    if let Some(w) = windows.iter().find(|w| w.seen_before_drawn) {
        return Some(format!("the {} window was on the screen before its page drew ({})", w.label, w.line()));
    }
    // The after-call window and the Record? prompt's come on only with something drawn in them (a card, a prompt:
    // overlay::regions_drawn), and a smoke run has neither: see-through is right for them, on the screen is wrong.
    let empty = |w: &crate::mac_check::WindowFacts| !overlay::comes_on_when_ready(w.label);
    if let Some(w) = windows.iter().find(|w| !w.shown && !empty(w)) {
        return Some(format!("the {} window is still see-through after its page drew ({})", w.label, w.line()));
    }
    if let Some(w) = windows.iter().find(|w| w.shown && empty(w)) {
        return Some(format!("the {} window is on the screen with nothing drawn in it ({})", w.label, w.line()));
    }
    // Nor see-through but still ordered in: nobody sees it, and it takes the clicks meant for the windows under it.
    if let Some(w) = windows.iter().find(|w| w.visible && empty(w)) {
        return Some(format!("the {} window has nothing drawn in it but never left the screen: see-through over the windows under it ({})", w.label, w.line()));
    }
    // A page that drew later than its window waits for (longer in a smoke test on an Intel Mac: `overlay::show_fallback`).
    if let Some(w) = windows.iter().find(|w| w.shown_by_fallback) {
        let wait = overlay::show_fallback(true, cfg!(target_arch = "x86_64")).as_secs();
        return Some(format!("the {} window came on by the {wait} s fallback, not when its page drew ({})", w.label, w.line()));
    }
    // A smoke run has no server (so no `ca_privacy_v2`) and no call: the policy as it is then.
    let defaults = crate::privacy::Choice::of(&crate::settings::Settings::default(), false, 0, false, true, [None; 4], false);
    std::iter::once(main).chain(windows).find_map(|w| {
        let read = w.exists.then(|| if w.hidden_from_capture() { crate::privacy::share::Read::Hidden } else { crate::privacy::share::Read::Shown });
        crate::privacy::policy_problem(w.label, read, &defaults).map(|problem| format!("{problem} ({})", w.line()))
    })
}

/// Two floating windows that cover each other, if any (pure; PILL-06): with room for them all on the display (`fits`),
/// the captions, the dictation box and the Live Assist card never cover the pill, the after-call card or each other.
/// The after-call card goes right under the pill's drawn shape, inside its window's clear lower part, by its own rule
/// (`after_call_card::card_spot`): that pair is not counted.
pub fn stack_problem(fits: bool, frames: &[(&str, overlay::stack::Frame)]) -> Option<String> {
    if !fits {
        return None;
    }
    let counted = |a: &str, b: &str| !matches!((a, b), (overlay::PILL, overlay::REVIEW) | (overlay::REVIEW, overlay::PILL));
    frames.iter().enumerate().find_map(|(i, (a, fa))| {
        frames[i + 1..].iter().find(|(b, fb)| counted(a, b) && fa.overlaps(fb)).map(|(b, fb)| format!("the {a} and {b} windows cover each other ({fa:?}, {fb:?})"))
    })
}

/// Whether the floating windows stand still (pure): every ask to put them in order has been done (`settled`), and their
/// frames read now are the ones read a poll before. Their order is checked only then, never in the middle of a move: a
/// slow Intel runner once read them while the stack was still moving them.
pub fn stood_still(settled: bool, now: &[(&str, overlay::stack::Frame)], before: Option<&[(&str, overlay::stack::Frame)]>) -> bool {
    settled && before == Some(now)
}

/// The floating windows' frames once they stand still ([`stood_still`]), none if they do not within
/// [`STACK_SETTLE_WITHIN`].
fn still_frames<R: tauri::Runtime>(app: &tauri::AppHandle<R>) -> Option<Vec<(&'static str, overlay::stack::Frame)>> {
    let asked = Instant::now();
    let mut before: Option<Vec<(&'static str, overlay::stack::Frame)>> = None;
    while asked.elapsed() < STACK_SETTLE_WITHIN {
        // Asked before the frames are read: a restack that ends between the two is seen at the next poll.
        let settled = overlay::stack_settled();
        let now = overlay::floating_frames(app);
        if stood_still(settled, &now, before.as_deref()) {
            return Some(now);
        }
        before = settled.then_some(now);
        std::thread::sleep(POLL);
    }
    None
}

/// The frames as the ok line says them (pure).
pub fn frames_words(frames: &[(&str, overlay::stack::Frame)]) -> String {
    frames.iter().map(|(label, f)| format!("{label} {}x{} at ({}, {})", f.w, f.h, f.x, f.y)).collect::<Vec<_>>().join(", ")
}

/// What is wrong with the windows' capture flags as Windows reads them back (pure): each against the capture policy
/// under the default setting. `reads`: the window and what `GetWindowDisplayAffinity` says. `supported`: this machine can
/// keep the flag ([`crate::privacy::win::flags_supported`]); where it cannot (before build 19041, session 0, or a desktop
/// the window manager does not compose) the windows
/// the policy hides are not checked, and the ones it shows still are. Anywhere else a flag that did not hold fails.
pub fn windows_capture_problem(reads: &[(&str, Option<crate::privacy::share::Read>)], supported: bool) -> Option<String> {
    let defaults = crate::privacy::Choice::of(&crate::settings::Settings::default(), false, 0, false, true, [None; 4], false);
    let hides = |label: &str| crate::privacy::protected(crate::privacy::kind_for(label), &defaults);
    let wrong: Vec<String> = reads.iter().filter(|(label, _)| supported || !hides(label)).filter_map(|(label, read)| crate::privacy::policy_problem(label, *read, &defaults)).collect();
    (!wrong.is_empty()).then(|| wrong.join("; "))
}

/// Which windows are not as EchoLedger wants them, all on the screen or (`wanted` false) all off it (pure): `reads` are
/// the window and what `IsWindowVisible` says, none for one that could not be asked. What EchoLedger noted itself is not
/// enough: the captions and the card were shown by it and hidden again by the window library, and every page still drew.
pub fn on_screen_problem(reads: &[(&str, Option<bool>)], wanted: bool, when: &str) -> Option<String> {
    let wrong: Vec<&str> = reads.iter().filter(|(_, on)| *on != Some(wanted)).map(|(label, _)| *label).collect();
    (!wrong.is_empty()).then(|| format!("{} {when}: {}", if wanted { "not on the screen" } else { "still on the screen" }, wrong.join(", ")))
}

/// What is wrong with the main window, if anything (pure). The floating windows are built as panels by swapping NSWindow's
/// allocator while they are built (`overlay::macos::build_as_panel`), and the smoke test opens them and the main window
/// at the same time: the main window must still come out an ordinary window (never an `NSPanel`) with its title bar and
/// its close, minimise and zoom buttons.
pub fn main_window_problem(main: &crate::mac_check::WindowFacts) -> Option<String> {
    if !main.exists {
        return Some("the main window could not be read".into());
    }
    if main.ns_panel {
        return Some(format!("the main window is a panel ({}, style 0x{:x})", main.class, main.style));
    }
    let missing = crate::overlay::geometry::mac_missing_buttons(main.style as usize);
    (!missing.is_empty()).then(|| format!("the main window has no {} ({}, style 0x{:x})", missing.join(", "), main.class, main.style))
}

/// The test's own folder while it runs; everything that would touch the real one asks here first.
static DIR: OnceLock<PathBuf> = OnceLock::new();

/// Whether this start is a smoke test: the argument, or the variable set to anything but empty or 0.
pub fn requested(args: impl IntoIterator<Item = String>, env: Option<String>) -> bool {
    args.into_iter().any(|a| a == ARG) || env.is_some_and(|v| !v.trim().is_empty() && v.trim() != "0")
}

/// A fresh folder of this process under the system's temporary folder.
pub fn temp_data_dir(temp: &Path, pid: u32) -> PathBuf {
    temp.join(format!("echoledger-smoke-{pid}"))
}

/// Starts the mode and returns the folder the app runs in (made empty).
pub fn begin() -> PathBuf {
    let dir = temp_data_dir(&std::env::temp_dir(), std::process::id());
    let _ = std::fs::remove_dir_all(&dir);
    DIR.set(dir.clone()).ok();
    // What ran, and on which thread, for a stall report (`stall`).
    crate::stall::start();
    say("started, with a temporary folder and no account");
    dir
}

pub fn active() -> bool {
    DIR.get().is_some()
}

/// A window of the smoke test keeps nothing: a private web view whose folder (WebView2's) is the test's own.
pub fn isolate<'a, R: tauri::Runtime, M: tauri::Manager<R>>(builder: tauri::WebviewWindowBuilder<'a, R, M>) -> tauri::WebviewWindowBuilder<'a, R, M> {
    match DIR.get() {
        Some(dir) => builder.incognito(true).data_directory(dir.join("webview")),
        None => builder,
    }
}

fn say(line: &str) {
    eprintln!("[echoledger] smoke test: {line}");
}

/// Where the windows stand.
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Verdict {
    /// These are still being built.
    Waiting(Vec<String>),
    AllReady,
    /// This one could not be built: it went back to absent after it was asked for.
    Failed(String),
}

pub fn verdict(phases: &[(&str, Phase)]) -> Verdict {
    if let Some((label, _)) = phases.iter().find(|(_, phase)| *phase == Phase::Absent) {
        return Verdict::Failed((*label).to_string());
    }
    let waiting: Vec<String> = phases.iter().filter(|(_, phase)| *phase != Phase::Ready).map(|(label, _)| (*label).to_string()).collect();
    if waiting.is_empty() { Verdict::AllReady } else { Verdict::Waiting(waiting) }
}

/// What the watcher does after one look (pure).
#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Step {
    /// Every window is ready.
    Done,
    /// This window could not be built.
    Failed(String),
    /// The async runtime made no progress for [`STALL`]: these were still waited for.
    Stalled(Vec<String>),
    /// Still waiting for these; `say` when the list changed or [`SAY_AGAIN`] went by since it was last said.
    Waiting { waiting: Vec<String>, say: bool },
}

/// One look of the watcher (pure). A window that could not be built fails the test. Every window ready is done only
/// while the async runtime is alive (`since_beat`, since its heartbeat last moved, within [`ALIVE`]): ready windows on a
/// stalled runtime are a freeze a person would see, and fail as a stall. A runtime that made no progress for [`STALL`]
/// fails the test whatever the windows say; between, the watcher waits.
pub fn step(phases: &[(&str, Phase)], since_beat: Duration, last_said: &[String], since_said: Duration) -> Step {
    match verdict(phases) {
        Verdict::Failed(label) => Step::Failed(label),
        Verdict::AllReady if since_beat <= ALIVE => Step::Done,
        Verdict::AllReady if since_beat >= STALL => Step::Stalled(Vec::new()),
        Verdict::AllReady => Step::Waiting { waiting: Vec::new(), say: false },
        Verdict::Waiting(waiting) if since_beat >= STALL => Step::Stalled(waiting),
        Verdict::Waiting(waiting) => {
            let say = waiting != last_said || since_said >= SAY_AGAIN;
            Step::Waiting { waiting, say }
        }
    }
}

/// A pause of the async runtime longer than this is warned about on a passing run, so a near-stall shows in CI history.
pub const PAUSE_WARN: Duration = Duration::from_secs(3);

/// The ok line's words for the runtime's longest pause, and the warning above [`PAUSE_WARN`] (pure).
pub fn pause_words(longest: Duration) -> (String, Option<String>) {
    let seconds = format!("{:.1} s", longest.as_secs_f64());
    let warning = (longest > PAUSE_WARN).then(|| format!("warning: the async runtime paused for {seconds} (a run fails at {} s)", STALL.as_secs()));
    (format!("longest pause {seconds}"), warning)
}

/// The settle period after every window is ready (pure): passed once the runtime stayed alive for [`SETTLE`] in a row
/// (`alive_for`); a [`STALL`]-length gap fails it; else it goes on.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Settle {
    Passed,
    Stalled,
    Going,
}

pub fn settle(since_beat: Duration, alive_for: Duration) -> Settle {
    if since_beat >= STALL {
        Settle::Stalled
    } else if alive_for >= SETTLE {
        Settle::Passed
    } else {
        Settle::Going
    }
}

/// A stall: says it with the stall report (the runtime, what the main thread is in, the last commands, every thread's
/// stack in a file), and ends the test with [`EXIT_STALLED`].
fn stalled(dir: &Path, what: &str) -> ! {
    say(&format!("failed: the async runtime made no progress for {} s ({what})", STALL.as_secs()));
    say(&crate::stall::report());
    finish(dir, EXIT_STALLED);
}

/// Ends a mode that started as the smoke test (the package check): its temporary folder goes and the process ends with
/// `code`.
pub fn end(code: i32) -> ! {
    match DIR.get() {
        Some(dir) => finish(dir, code),
        None => std::process::exit(code),
    }
}

/// Stops the test: the temporary folder goes and the process ends with `code`.
fn finish(dir: &Path, code: i32) -> ! {
    let _ = std::fs::remove_dir_all(dir);
    std::process::exit(code);
}

/// Opens every window and waits for their pages, then for a runtime that stays alive. The watcher is a thread of its
/// own, apart from the async runtime where the windows are built and the pages' commands run, and a heartbeat on that
/// runtime says whether it runs. A Server 2025 run (aab16d95) saw all six windows ready in 9 s while the runtime made no
/// progress for 111 s: the old watcher, a task on that runtime, never looked again and the run ended at the 120 s guard.
/// Here that run fails as a stall (exit 8) after 20 s, with a report of where it stalled; windows ready on a stalled
/// runtime never pass.
pub fn drive(app: tauri::AppHandle) {
    let Some(dir) = DIR.get().cloned() else { return };

    // The hang guard runs beside the event loop, so a frozen main thread is caught as well.
    let watched = dir.clone();
    std::thread::spawn(move || {
        std::thread::sleep(TIMEOUT);
        say(&format!("failed: not done after {} s", TIMEOUT.as_secs()));
        finish(&watched, EXIT_TIMED_OUT);
    });

    // The runtime's heartbeat: counts while the async runtime runs its tasks.
    let beats = std::sync::Arc::new(std::sync::atomic::AtomicU64::new(0));
    let beating = beats.clone();
    tauri::async_runtime::spawn(async move {
        loop {
            beating.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
            tokio::time::sleep(HEARTBEAT).await;
        }
    });

    let watcher = std::thread::Builder::new().name("el-smoke-watch".into()).spawn(move || {
        let started = Instant::now();
        lifecycle::show_main(&app);
        for label in overlay::WINDOWS {
            lifecycle::show(&app, label, USE);
        }
        let mut labels = vec![MAIN];
        labels.extend(overlay::WINDOWS);
        let (mut last_said, mut said_at) = (Vec::new(), Instant::now());
        let (mut beat, mut beat_at) = (beats.load(std::sync::atomic::Ordering::SeqCst), Instant::now());
        // The runtime's longest pause seen, said on the ok line (and warned about above PAUSE_WARN).
        let mut longest = Duration::ZERO;
        loop {
            let now_beat = beats.load(std::sync::atomic::Ordering::SeqCst);
            if now_beat != beat {
                (beat, beat_at) = (now_beat, Instant::now());
            }
            longest = longest.max(beat_at.elapsed());
            match step(&lifecycle::phases(&app, &labels), beat_at.elapsed(), &last_said, said_at.elapsed()) {
                Step::Done => break,
                Step::Failed(label) => {
                    say(&format!("failed: the {label} window could not be opened"));
                    finish(&dir, EXIT_WINDOW_FAILED);
                }
                Step::Stalled(waiting) if waiting.is_empty() => stalled(&dir, "every window was ready"),
                Step::Stalled(waiting) => stalled(&dir, &format!("still waiting for: {}", waiting.join(", "))),
                Step::Waiting { waiting, say: true } => {
                    say(&format!("waiting for: {} ({} ms)", waiting.join(", "), started.elapsed().as_millis()));
                    (last_said, said_at) = (waiting, Instant::now());
                }
                Step::Waiting { .. } => {}
            }
            std::thread::sleep(POLL);
        }
        // Then the runtime must stay alive for a while: a freeze right after the windows came up fails too.
        let mut alive_since = Instant::now();
        loop {
            let now_beat = beats.load(std::sync::atomic::Ordering::SeqCst);
            if now_beat != beat {
                (beat, beat_at) = (now_beat, Instant::now());
            }
            longest = longest.max(beat_at.elapsed());
            if beat_at.elapsed() > ALIVE {
                alive_since = Instant::now();
            }
            match settle(beat_at.elapsed(), alive_since.elapsed()) {
                Settle::Passed => break,
                Settle::Stalled => stalled(&dir, "after every window was ready"),
                Settle::Going => std::thread::sleep(POLL),
            }
        }
        let (pause, warning) = pause_words(longest);
        if let Some(warning) = warning {
            say(&warning);
        }
        say(&format!("ok: {} windows ready in {} ms, the async runtime alive {} s after; {pause}", labels.len(), started.elapsed().as_millis(), SETTLE.as_secs()));
        // The permissions, asked once as the pages ask them (read only: nothing is prompted, the memory is the test's).
        let asked = Instant::now();
        let (answered, answer) = std::sync::mpsc::channel();
        let reader = app.clone();
        std::thread::spawn(move || {
            use tauri::Manager;
            let _ = answered.send(crate::commands::permissions_status_of(&reader.state::<crate::AppState>()));
        });
        match answer.recv_timeout(PERMISSIONS_WITHIN) {
            Ok(status) => say(&format!(
                "ok: the permissions answered in {} ms (microphone {}, system audio {}, screen {})",
                asked.elapsed().as_millis(),
                status.microphone,
                status.system_audio,
                status.screen
            )),
            Err(_) => {
                say(&format!("failed: the permissions gave no answer within {} s", PERMISSIONS_WITHIN.as_secs()));
                finish(&dir, EXIT_PERMISSIONS_HUNG);
            }
        }
        // The floating windows stay in order around the pill (PILL-06): none covers another, where there is room. Read
        // once they stand still, so what is checked is where they stay.
        let waited = Instant::now();
        let Some(frames) = still_frames(&app) else {
            say(&format!("failed: the floating windows were still moving {} s after the rest passed", STACK_SETTLE_WITHIN.as_secs()));
            finish(&dir, EXIT_STACK);
        };
        if let Some(problem) = stack_problem(overlay::stack_fits(), &frames) {
            say(&format!("failed: {problem}"));
            finish(&dir, EXIT_STACK);
        }
        if overlay::stack_fits() {
            say(&format!(
                "ok: the floating windows are in order around the pill ({} on the screen, none covers another, still after {} ms: {})",
                frames.len(),
                waited.elapsed().as_millis(),
                frames_words(&frames)
            ));
        } else {
            say("ok: this display has no room for every floating window beside the pill; their order is checked on a larger one");
        }
        // The pages die while a recording runs: it goes on, and they come back. What is wrong is said now and ends the test
        // after the checks below, so one run says everything.
        let outlived = recording_outlives_its_pages(&app, &dir, &labels);
        // As the person opens it: for the checks below it is in front again.
        lifecycle::show_main(&app);
        match &outlived {
            Ok(told) => say(&format!("ok: {told}")),
            Err(problem) => say(&format!("failed: {problem}")),
        }
        // A Mac: the app runs as a normal one, its quit answer is in and the floating windows are panels.
        #[cfg(target_os = "macos")]
        {
            use tauri::Manager;
            let windows: Vec<crate::mac_check::WindowFacts> = overlay::WINDOWS
                .iter()
                .filter_map(|label| app.get_webview_window(label).and_then(|window| overlay::macos::window_facts(&window, label)))
                .collect();
            if windows.len() < overlay::WINDOWS.len() {
                say("failed: a floating window could not be read");
                finish(&dir, EXIT_MAC_APP);
            }
            if !catches_the_system() {
                say("failed: an exception of the system on a worker could not be caught");
                finish(&dir, EXIT_MAC_APP);
            }
            say("ok: an exception of the system on a worker is caught, and the app goes on");
            // Built at the same time as the floating panels: still an ordinary window with its buttons.
            let main = app.get_webview_window(MAIN).and_then(|window| overlay::macos::window_facts(&window, MAIN)).unwrap_or_else(|| crate::mac_check::WindowFacts::missing(MAIN));
            if let Some(problem) = mac_app_problem(crate::app_life::mac::answers_quits(), &main, &windows) {
                say(&format!("failed: {problem}"));
                finish(&dir, EXIT_MAC_APP);
            }
            for window in &windows {
                say(&format!("  {}: {}", window.label, window.line()));
            }
            say(&format!("ok: the main window is an ordinary window with its close, minimise and zoom buttons ({}, style 0x{:x})", main.class, main.style));
            let setter = windows.iter().filter(|w| w.activation_setter).count();
            say(&format!("ok: quits from the Dock keep a recording first; the floating windows are non-activating panels (activation setter applied to {setter} of {}), clear and see-through until their page said it drew; every window's sharing type is the capture policy's", windows.len()));
        }
        // Windows: every window is on the screen and stays there when clicks go to it and through it again; one that is put
        // away stays away; and each one's display affinity, read back, is the capture policy's.
        #[cfg(windows)]
        {
            let mut labels = vec![MAIN];
            labels.extend(overlay::WINDOWS);
            use tauri::Manager;
            use crate::privacy::win::Affinity;
            let (build, session, composed) = (crate::privacy::win::System.build(), crate::privacy::win::session_id(), crate::privacy::win::composition_enabled());
            let supported = crate::privacy::win::flags_supported(build, session, composed);
            if !supported {
                say(&format!("  this machine cannot keep a capture flag (build {build:?}, session {session:?}, composed {composed:?}): the hidden windows are not checked here"));
            }
            let check = |wanted: bool, when: &str| {
                std::thread::sleep(ON_SCREEN_AFTER);
                let on: Vec<(&str, Option<bool>)> = labels.iter().map(|label| (*label, app.get_webview_window(label).and_then(|w| w.is_visible().ok()))).collect();
                if let Some(problem) = on_screen_problem(&on, wanted, when) {
                    say(&format!("failed: {problem}"));
                    finish(&dir, EXIT_ON_SCREEN);
                }
                let reads: Vec<(&str, Option<crate::privacy::share::Read>)> = labels.iter().map(|label| (*label, crate::privacy::read_flag(&app, label))).collect();
                if let Some(problem) = windows_capture_problem(&reads, supported) {
                    say(&format!("failed: {when}: {problem}"));
                    finish(&dir, EXIT_CAPTURE_POLICY);
                }
                reads.iter().map(|(l, r)| format!("{l} {r:?}")).collect::<Vec<_>>().join(", ")
            };
            // As the pointer going over them and away does it, and a press in the card's field.
            let change = || {
                for on in [true, false, true, false] {
                    for window in overlay::WINDOWS.iter().filter_map(|label| app.get_webview_window(label)) {
                        let _ = overlay::styles::click_through(&window, !on);
                        let _ = overlay::styles::keyboard_by_press(&window, on);
                    }
                }
            };
            check(true, "after they were shown");
            change();
            check(true, "after clicks went to them and through them");
            match keyboard_of_the_card(&app) {
                Ok(told) => say(&told),
                Err(problem) => {
                    say(&format!("failed: {problem}"));
                    finish(&dir, EXIT_ON_SCREEN);
                }
            }
            crate::privacy::set_hidden(&app, crate::privacy::HideReason::Person, true);
            check(false, "after they were put away");
            change();
            check(false, "put away, after a change of clicks and keyboard");
            crate::privacy::set_hidden(&app, crate::privacy::HideReason::Person, false);
            let reads = check(true, "after they came back");
            say(&format!("ok: Windows has every window on the screen, off it once put away and on it again, whatever changed meanwhile; every window's display affinity is the capture policy's ({reads})"));
        }
        if outlived.is_err() {
            finish(&dir, EXIT_PAGE_LOST);
        }
        let _ = std::fs::remove_dir_all(&dir);
        app.exit(0);
    });
    if let Err(e) = watcher {
        say(&format!("failed: the watcher could not start: {e}"));
    }
}

/// What a recording that ran for `ran` lost, if anything (pure): its length, and how long each side was heard in it. A
/// second that was not recorded is missing from the length or is silence in it, and the tone it records has none.
pub fn recording_problem(ran: Duration, length_ms: u64, heard_ms: [u64; 2]) -> Option<String> {
    let slack = SOUND_SLACK.as_millis() as u64;
    let ran = ran.as_millis() as u64;
    if length_ms + slack < ran {
        return Some(format!("the recording is {length_ms} ms long and ran for {ran} ms"));
    }
    let short = heard_ms.iter().any(|heard| heard + slack < length_ms);
    short.then(|| format!("of a recording of {length_ms} ms only {} ms of the microphone and {} ms of this computer have sound", heard_ms[0], heard_ms[1]))
}

/// Records a tone while the processes of every window's page are ended as in a crash, once more while the new ones
/// start, and on Windows the browser's under them all. The recording must have every second, and each page must say
/// again that it listens, and still answer after that.
fn recording_outlives_its_pages(app: &tauri::AppHandle, dir: &Path, labels: &[&'static str]) -> Result<String, String> {
    use crate::page_life::{Under, end};
    use tauri::Manager;
    let state = app.state::<crate::AppState>();
    let capture = &state.capture;
    let heard = || -> Vec<u64> { labels.iter().map(|label| lifecycle::times_heard(app, label)).collect() };
    // Every page said it listens more often than `before`; each second they are `asked` to say it again.
    let wait_for = |before: &[u64], asked: bool, what: &str| -> Result<Duration, String> {
        let (started, mut last_asked) = (Instant::now(), None::<Instant>);
        loop {
            let missing: Vec<&str> = labels.iter().zip(heard()).zip(before).filter(|((_, now), before)| *now <= **before).map(|((label, _), _)| *label).collect();
            if missing.is_empty() {
                return Ok(started.elapsed());
            }
            if started.elapsed() > BACK_WITHIN {
                return Err(format!("{what}, and after {} s these pages did not come back: {}", BACK_WITHIN.as_secs(), missing.join(", ")));
            }
            if asked && last_asked.is_none_or(|at| at.elapsed() > Duration::from_secs(1)) {
                for window in missing.iter().filter_map(|label| app.get_webview_window(label)) {
                    let _ = window.eval("window.__TAURI_INTERNALS__.invoke('window_ready')");
                }
                last_asked = Some(Instant::now());
            }
            std::thread::sleep(POLL);
        }
    };
    let kill = |under: Under| -> Result<usize, String> {
        let windows: Vec<_> = labels.iter().filter_map(|label| app.get_webview_window(label)).collect();
        match end(&windows, under)? {
            0 => Err("no process of a page was found".into()),
            ended => Ok(ended),
        }
    };
    let started = Instant::now();
    capture.start_tone(&crate::paths::recordings(dir)).map_err(|e| format!("the tone could not be recorded: {e}"))?;
    let lived = (|| -> Result<Vec<String>, String> {
        let mut told = Vec::new();
        let before = heard();
        let ended = kill(Under::Pages)?;
        // Again while they load: a page is gone that something in the app is just answering.
        std::thread::sleep(Duration::from_millis(300));
        let windows: Vec<_> = labels.iter().filter_map(|label| app.get_webview_window(label)).collect();
        let again = end(&windows, Under::Pages)?;
        let back = wait_for(&before, false, "the pages' processes ended")?;
        told.push(format!("{ended} and then {again} page processes ended, every page back after {} ms", back.as_millis()));
        if cfg!(windows) {
            let main_in_front = || app.get_webview_window(MAIN).is_some_and(|main| main.is_focused().unwrap_or(false));
            let (before, was_in_front) = (heard(), main_in_front());
            kill(Under::Browser)?;
            let back = wait_for(&before, false, "the browser's process ended")?;
            std::thread::sleep(ON_SCREEN_AFTER);
            if !was_in_front && main_in_front() {
                return Err("the main window was behind another one, and came back in front of it".into());
            }
            told.push(format!("the browser's process ended, every window built again after {} ms, the main one {}", back.as_millis(), if was_in_front { "was in front" } else { "behind the others as before" }));
        }
        wait_for(&heard(), true, "the pages came back and were asked once more")?;
        Ok(told)
    })();
    std::thread::sleep(RECORD_AT_LEAST.saturating_sub(started.elapsed()).max(ON_SCREEN_AFTER));
    let stopped_early = !capture.is_recording() || capture.recorder_stopped();
    let ran = started.elapsed();
    let done = capture.stop().map_err(|e| format!("the recording could not be finished: {e}"))?;
    let told = lived?;
    if stopped_early {
        return Err("the recording stopped when the pages ended".into());
    }
    let output = done.ok_or("nothing was recorded")?.output;
    if let Some(problem) = recording_problem(ran, output.duration_ms, output.speech_ms) {
        return Err(problem);
    }
    let size = std::fs::metadata(&output.primary).map_err(|e| format!("the recording's file is not there: {e}"))?.len();
    Ok(format!("a recording went on while {} ({} ms of {} ms, both sides with sound throughout, {size} bytes)", told.join("; "), output.duration_ms, ran.as_millis()))
}

/// Windows: a press on the card's field brings the card in front, so that typing goes to it, and leaving the field brings
/// back the window that was there. Asked from EchoLedger's main window in front: Windows lets only the program in front
/// do it (a person's press counts as that, and there is none here), so with another program in front it is not measured.
#[cfg(windows)]
fn keyboard_of_the_card(app: &tauri::AppHandle) -> Result<String, String> {
    use tauri::Manager;
    let own = |label: &str| app.get_webview_window(label).and_then(|w| w.hwnd().ok()).map(|own| own.0 as isize);
    let (Some(main), Some(card)) = (own(crate::lifecycle::MAIN), own(overlay::ASSIST)) else { return Err("the main window or the card could not be read".into()) };
    let in_front = |window: isize| {
        let asked = Instant::now();
        loop {
            // SAFETY: it takes nothing and answers a handle, null for none.
            if unsafe { windows::Win32::UI::WindowsAndMessaging::GetForegroundWindow() }.0 as isize == window {
                return true;
            }
            if asked.elapsed() > 2 * ON_SCREEN_AFTER {
                return false;
            }
            std::thread::sleep(Duration::from_millis(20));
        }
    };
    let _ = app.get_webview_window(crate::lifecycle::MAIN).map(|window| window.set_focus());
    if !in_front(main) {
        return Ok("  the main window did not come in front here: the keyboard of the card is not measured".into());
    }
    overlay::keyboard::set(app, true);
    if !in_front(card) {
        return Err("a press on the card's field did not bring the card in front: typing would go to another window".into());
    }
    overlay::keyboard::set(app, false);
    if !in_front(main) {
        return Err("leaving the card's field did not bring back the window that was in front".into());
    }
    Ok("ok: a press on the card's field gives the card the keyboard, and leaving it gives it back".into())
}

/// `--smoke-test --call-window`: the call window (`overlay::call`) against the recorder's own code, in the smoke test's
/// isolation. A made-up two-sided tone is recorded in real time while the window is closed and opened
/// [`CALL_WINDOW_TIMES`] times and the process that draws its page is killed three times. Exits 0 when the recording has
/// no gap, each page came back within [`CALL_WINDOW_BACK`], the third loss in a minute left the small bar, both windows
/// are left out of screen shares, and the app in front stayed in front; else [`EXIT_CALL_WINDOW`].
pub const CALL_WINDOW_ARG: &str = "--call-window";
pub const EXIT_CALL_WINDOW: i32 = 12;
pub const CALL_WINDOW_TIMES: u32 = 20;
pub const CALL_WINDOW_BACK: Duration = Duration::from_secs(2);
/// What is over its limit has failed. It is watched for this long all the same, so that the failure says when it came, if it did.
const LOOKS_ON: Duration = Duration::from_secs(60);
/// A first page may take this long on a busy machine; the ones after it have [`CALL_WINDOW_BACK`].
const CALL_WINDOW_FIRST: Duration = Duration::from_secs(40);
/// The test's tone: the recorder's own rate, and one packet of 10 ms.
const TONE_RATE: u64 = crate::audio::types::TARGET_RATE as u64;
const TONE_PACKET: u64 = TONE_RATE / 100;

pub fn call_window_requested(args: impl IntoIterator<Item = String>) -> bool {
    args.into_iter().any(|a| a == CALL_WINDOW_ARG)
}

/// Whether this run is the call window's smoke test: only ever together with the smoke test itself.
pub fn tests_call_window() -> bool {
    active() && call_window_requested(std::env::args())
}

/// One look at a step that has to be done `within` its limit, `after` it began (pure). None: look again. What was not done at the
/// limit has failed, however soon it comes then; `late` keeps how it stood there.
fn looked(what: &str, within: Duration, after: Duration, is_done: bool, late: &mut Option<String>, state: impl Fn() -> String) -> Option<Result<Duration, String>> {
    if is_done && late.is_none() {
        return Some(Ok(after));
    }
    if after > within {
        late.get_or_insert_with(&state);
    }
    let at_the_limit = late.as_ref()?;
    let then = match is_done {
        true => format!("it came after {} ms", after.as_millis()),
        false if after > within.max(LOOKS_ON) => format!("it had not come after {} s ({})", after.as_secs(), state()),
        false => return None,
    };
    Some(Err(format!("{what} took longer than {} ms: {then}; at the limit: {at_the_limit}", within.as_millis())))
}

/// The longest silence in a recorded tone, in packets of 10 ms (pure): none may be silent.
pub fn longest_silence(samples: &[i16]) -> usize {
    let (mut longest, mut now) = (0, 0);
    for packet in samples.chunks(TONE_PACKET as usize) {
        let silent = packet.iter().all(|s| s.unsigned_abs() < 300);
        now = if silent { now + 1 } else { 0 };
        longest = longest.max(now);
    }
    longest
}

/// The app in front (its process; Windows: that of the window in front). None when it cannot be told.
fn front_app() -> Option<u32> {
    #[cfg(target_os = "macos")]
    return objc2_app_kit::NSWorkspace::sharedWorkspace().frontmostApplication().and_then(|app| {
        // SAFETY: `processIdentifier` takes nothing and returns the app's pid_t (an i32 on every Mac).
        let pid: i32 = unsafe { objc2::msg_send![&*app, processIdentifier] };
        u32::try_from(pid).ok()
    });
    #[cfg(windows)]
    {
        use windows::Win32::UI::WindowsAndMessaging::{GetForegroundWindow, GetWindowThreadProcessId};
        let mut process = 0u32;
        // SAFETY: both take any handle (none in front: 0) and only read.
        unsafe { GetWindowThreadProcessId(GetForegroundWindow(), Some(&mut process)) };
        (process != 0).then_some(process)
    }
    #[cfg(not(any(target_os = "macos", windows)))]
    None
}

/// The tone being recorded: the recorder's own loop on a thread, fed by another in real time.
struct Tone {
    stop: std::sync::Arc<std::sync::atomic::AtomicBool>,
    feeder: std::thread::JoinHandle<u64>,
    recorder: std::thread::JoinHandle<Result<crate::audio::recorder::RecordingOutput, String>>,
}

impl Tone {
    fn start(dir: &Path) -> Result<Self, String> {
        use crate::audio::types::{AudioChunk, Channel};
        let folder = dir.join("call-window");
        std::fs::create_dir_all(&folder).map_err(|e| e.to_string())?;
        let recorder = crate::audio::recorder::Recorder::create(&folder, false)?;
        let (tx, rx) = std::sync::mpsc::channel();
        let recorder = std::thread::spawn(move || crate::audio::recorder_loop(recorder, rx, &crate::audio::RecorderLink::default()));
        let stop = std::sync::Arc::new(std::sync::atomic::AtomicBool::new(false));
        let stopped = stop.clone();
        let feeder = std::thread::spawn(move || {
            let (started, mut packet) = (Instant::now(), 0u64);
            while !stopped.load(std::sync::atomic::Ordering::SeqCst) {
                let due = Duration::from_micros(packet * TONE_PACKET * 1_000_000 / TONE_RATE);
                std::thread::sleep(due.saturating_sub(started.elapsed()));
                let first = packet * TONE_PACKET;
                let samples: Vec<f32> = (first..first + TONE_PACKET).map(|n| 0.3 * (n as f32 * 440.0 * std::f32::consts::TAU / TONE_RATE as f32).sin()).collect();
                for channel in [Channel::Mic, Channel::System] {
                    let chunk = AudioChunk { channel, samples: samples.clone(), ts_ns: Some(1_000_000_000 + due.as_nanos() as u64), discontinuity: false };
                    if tx.send(chunk).is_err() {
                        return packet;
                    }
                }
                packet += 1;
            }
            packet
        });
        Ok(Self { stop, feeder, recorder })
    }

    /// Ends the recording and says what is wrong with it, if anything; else how long it is.
    fn end(self) -> Result<Duration, String> {
        self.stop.store(true, std::sync::atomic::Ordering::SeqCst);
        let packets = self.feeder.join().map_err(|_| "the tone's thread ended badly")?;
        let output = self.recorder.join().map_err(|_| "the recorder's thread ended badly")??;
        let sent = Duration::from_millis(packets * TONE_PACKET * 1000 / TONE_RATE);
        for (side, wav) in [("microphone", &output.mic_wav), ("computer", &output.system_wav)] {
            let samples = crate::audio::writer::read_mono_i16(wav)?;
            let longest = longest_silence(&samples);
            if longest > 0 {
                return Err(format!("the {side} side of the recording has a gap of {} ms", longest * 10));
            }
        }
        let kept = Duration::from_millis(output.duration_ms);
        if kept.abs_diff(sent) > Duration::from_millis(100) {
            return Err(format!("the recording is {} ms long, {} ms were played", kept.as_millis(), sent.as_millis()));
        }
        Ok(kept)
    }
}

pub fn drive_call_window(app: tauri::AppHandle) {
    let Some(dir) = DIR.get().cloned() else { return };
    let asked = match stands::asked(std::env::args(), crate::package::TEST_APP) {
        Ok(asked) => asked,
        Err(mistake) => {
            say(&format!("call window failed: {mistake}"));
            finish(&dir, EXIT_CALL_WINDOW);
        }
    };
    if asked.slow > 1 {
        say(&format!("  every limit is {} times as long: this computer is kept busy on purpose", asked.slow));
    }
    let watched = dir.clone();
    std::thread::spawn(move || {
        std::thread::sleep(TIMEOUT * asked.slow + asked.stands.unwrap_or_default() + Duration::from_millis(20) * asked.before as u32);
        say("call window failed: not done in time");
        finish(&watched, EXIT_TIMED_OUT);
    });
    std::thread::spawn(move || {
        let done = match asked.stands {
            Some(stands) => call_window_stands(&app, &dir, stands, asked),
            None if asked.changes => call_window_stands(&app, &dir, Duration::ZERO, asked),
            None => call_window_holds(&app, &dir, asked.slow),
        };
        let code = match done {
            Ok(()) => 0,
            Err(problem) => {
                say(&format!("call window failed: {problem}"));
                EXIT_CALL_WINDOW
            }
        };
        finish(&dir, code);
    });
}

/// Whether an exception that the system throws on a worker of the runtime can be caught, as the web view library does for
/// an answer to a page that is gone. A build that cannot do it ends here, and the smoke test with it (`crate::panics`).
#[cfg(target_os = "macos")]
fn catches_the_system() -> bool {
    tauri::async_runtime::block_on(tauri::async_runtime::spawn(async {
        let none = objc2_foundation::NSArray::<objc2_foundation::NSObject>::new();
        let asked = std::panic::AssertUnwindSafe(|| {
            // SAFETY: NSArray's own method. There is no sixth object, so it throws and gives nothing back.
            let _: *mut objc2::runtime::AnyObject = unsafe { objc2::msg_send![&*none, objectAtIndex: 5usize] };
        });
        objc2::exception::catch(asked).is_err()
    }))
    .unwrap_or(false)
}

/// What a recording tells the app, by the call window's test.
fn tell_recording(app: &tauri::AppHandle, active: bool) {
    use tauri::Emitter;
    let _ = app.emit("recording:state", serde_json::json!({ "active": active, "paused": false, "mode": crate::audio::RecordingMode::Call }));
}

/// `--stands`: the window stays open with a call of made-up lines ([`stands`]). What is done to the computer meanwhile, and
/// whether the window bore it, is judged from outside; the recording is judged here, as always. `--changes` has steps of its own
/// ([`changes`]) and ends with them.
fn call_window_stands(app: &tauri::AppHandle, dir: &Path, long: Duration, asked: stands::Asked) -> Result<(), String> {
    use crate::overlay::call::{self, state::Shows};
    let tone = Tone::start(dir)?;
    stands::begin_made_up_call(app);
    let from = Instant::now();
    while !matches!(call::standing(), call::Standing { shows: Shows::Window, drawn: (true, _), .. }) {
        if from.elapsed() > CALL_WINDOW_FIRST * asked.slow {
            return Err(format!("the window did not open in time ({:?})", call::standing()));
        }
        tell_recording(app, true);
        std::thread::sleep(Duration::from_millis(500));
    }
    say(&format!("call window: open {} ms after the recording started, it stands for {} s", from.elapsed().as_millis(), long.as_secs()));
    stands::dress(app, asked)?;
    match asked.words {
        _ if asked.changes => changes::measure(app, asked.slow, &|active| tell_recording(app, active))?,
        Some(lines) => words::measure(app, lines, long, asked.slow, &|active| tell_recording(app, active))?,
        None => stands::keep_standing(app, long, asked, &|active| tell_recording(app, active))?,
    }
    tell_recording(app, false);
    say(&format!("ok: the recording ran through it all, {:.1} s without a gap", tone.end()?.as_secs_f32()));
    Ok(())
}

fn call_window_holds(app: &tauri::AppHandle, dir: &Path, slow: u32) -> Result<(), String> {
    use tauri::Manager;
    use crate::overlay::call::{self, BAR, CALL, state::{Shows, Why}};
    let tell = |active: bool| tell_recording(app, active);
    let (first_within, back_within) = (CALL_WINDOW_FIRST * slow, CALL_WINDOW_BACK * slow);
    // Told every second, as a recording does; how long it took until `done`.
    let wait = |what: &str, within: Duration, done: &dyn Fn(call::Standing) -> bool| -> Result<Duration, String> {
        let (from, mut told, mut late) = (Instant::now(), Instant::now(), None);
        loop {
            let now = call::standing();
            if let Some(result) = looked(what, within, from.elapsed(), done(now), &mut late, || format!("{now:?}")) {
                return result;
            }
            if told.elapsed() >= Duration::from_secs(1) {
                tell(true);
                told = Instant::now();
            }
            std::thread::sleep(Duration::from_millis(10));
        }
    };
    let window = |s: call::Standing| s.shows == Shows::Window && s.drawn.0;
    let bar = |s: call::Standing| matches!(s.shows, Shows::Bar(_)) && s.drawn.1;

    let tone = Tone::start(dir)?;
    let front = front_app();
    tell(true);
    let first = wait("the first open", first_within, &|s| window(s) && s.drawn.1)?;
    say(&format!("call window: open {} ms after the recording started", first.as_millis()));
    // What is typed goes on to the app in front: no window of the two may take the keyboard by opening.
    let quiet = |when: &str| if call::has_keyboard(app) { Err(format!("the call window took the keyboard {when}")) } else { Ok(()) };
    quiet("as it opened for the first time")?;
    #[cfg(target_os = "macos")]
    let _keyboard = keyboard::Watch::begin(app);
    // Windows is asked itself: what was noted here says that the window shows and has drawn, also while it is hidden. Both
    // stand on the screen there, and the one that is closed draws nothing.
    let stands = |wanted: bool, when: &str| {
        if !cfg!(windows) {
            return Ok(());
        }
        tell(true);
        std::thread::sleep(ON_SCREEN_AFTER);
        let reads = [CALL, BAR].map(|label| (label, app.get_webview_window(label).and_then(|window| window.is_visible().ok())));
        on_screen_problem(&reads, wanted, when).map_or(Ok(()), Err)
    };
    stands(true, "after it opened for the first time")?;

    let mut slowest = Duration::ZERO;
    for _ in 0..CALL_WINDOW_TIMES {
        call::press(false);
        slowest = slowest.max(wait("closing", back_within, &bar)?);
        call::press(true);
        slowest = slowest.max(wait("opening again", back_within, &window)?);
        // Long enough for the window to really come and go on the screen.
        std::thread::sleep(Duration::from_millis(150));
        quiet("as it was opened again")?;
    }
    let pages = call::standing().pages;
    if pages != 1 {
        return Err(format!("its page was loaded {pages} times by closing and opening alone"));
    }
    say(&format!("ok: closed and opened {CALL_WINDOW_TIMES} times, {} ms at most, on one page, and it never took the keyboard", slowest.as_millis()));
    match (front, front_app()) {
        (Some(before), Some(now)) if before != now => return Err(format!("another app is in front now (process {before} before, {now} after)")),
        (Some(before), Some(_)) if before == std::process::id() => say("  EchoLedger itself was in front from the start: that the app in front stays there is not measured here"),
        (Some(_), Some(_)) => say("ok: the app that was in front is still in front"),
        _ => say("  the app in front could not be told: not measured here"),
    }
    // A press in it gives it the keyboard, the app in front stays in front, and closed it gives the keyboard back.
    #[cfg(target_os = "macos")]
    {
        let within = |what: &str, done: &dyn Fn() -> bool| {
            let from = Instant::now();
            while !done() {
                if from.elapsed() > back_within {
                    return Err(format!("{what} did not happen"));
                }
                std::thread::sleep(Duration::from_millis(10));
            }
            Ok(())
        };
        let pressed = keyboard::clock();
        call::press_in_page(app);
        within("the keyboard by a press in the window", &|| call::has_keyboard(app))?;
        if front_app() != front {
            return Err("a press in the call window brought another app to the front".into());
        }
        call::press(false);
        wait("closing after a press", back_within, &bar)?;
        within("the keyboard given back by closing", &|| !call::has_keyboard(app))?;
        // Somebody who types meanwhile in another program types here (scripts/madad-real-window, typing).
        say(&format!("  a press in the window had the keyboard from {pressed} to {}", keyboard::clock()));
        call::press(true);
        wait("opening after a press", back_within, &window)?;
        std::thread::sleep(Duration::from_millis(150));
        quiet("as it was opened after a press")?;
        say("ok: a press in it gives it the keyboard, the app in front stays in front, and closed it gives the keyboard back");
    }
    #[cfg(not(target_os = "macos"))]
    say("  a press in the window is not measured here");
    #[cfg(windows)]
    {
        use crate::privacy::{HideReason, set_hidden};
        stands(true, "after it was closed and opened")?;
        set_hidden(app, HideReason::Person, true);
        stands(false, "after it was put away")?;
        call::press(false);
        wait("closing, put away", back_within, &bar)?;
        call::press(true);
        wait("opening, put away", back_within, &window)?;
        stands(false, "put away, after it was closed and opened")?;
        set_hidden(app, HideReason::Person, false);
        stands(true, "after it came back")?;
        say("ok: Windows has it on the screen, off it once put away, whatever is pressed meanwhile, and on it again");
    }

    let reads: Vec<(&str, Option<crate::privacy::share::Read>)> = [CALL, BAR].map(|label| (label, crate::privacy::read_flag(app, label))).into();
    #[cfg(windows)]
    let supported = {
        use crate::privacy::win::{Affinity, System, composition_enabled, flags_supported, session_id};
        flags_supported(System.build(), session_id(), composition_enabled())
    };
    #[cfg(not(windows))]
    let supported = true;
    if let Some(problem) = windows_capture_problem(&reads, supported) {
        return Err(problem);
    }
    say(&format!("ok: both are left out of screen shares ({reads:?}{})", if supported { "" } else { "; this machine cannot keep the flag" }));

    call::side_and_top_hold(app)?;
    stands(true, "after keep on top went off and on")?;
    say("ok: the side view and back to the same place, and keep on top off and on");

    for time in 1..crate::overlay::call::crash::FAILURES as u64 {
        if !call::kill_page(app) {
            return Err("the page's process could not be found".into());
        }
        let back = wait("the page after its process was killed", back_within, &|s| window(s) && s.pages == pages + time)?;
        stands(true, "after its page's process was killed")?;
        say(&format!("ok: page process killed, the window was back after {} ms", back.as_millis()));
    }
    if !call::kill_page(app) {
        return Err("the page's process could not be found".into());
    }
    wait("the small bar after the third loss", back_within, &|s| s.shows == Shows::Bar(Why::Failed) && s.drawn.1)?;
    say("ok: the third loss in a minute leaves the small bar");
    // Windows keeps the window, so that nothing has to be built when it is opened again: nobody sees it, and it is back.
    #[cfg(windows)]
    {
        tell(true);
        std::thread::sleep(ON_SCREEN_AFTER);
        let on_screen = [CALL, BAR].map(|label| app.get_webview_window(label).and_then(|window| window.is_visible().ok()));
        if on_screen != [Some(false), Some(true)] {
            return Err(format!("given up, the window is to be there and off the screen, and the small bar on it; Windows says {on_screen:?}"));
        }
    }
    call::press(true);
    wait("opening it again after that", first_within, &window)?;
    stands(true, "after it was given up and opened again")?;

    #[cfg(target_os = "macos")]
    if catches_the_system() {
        say("ok: an exception of the system on a worker is caught while a call is recorded");
    } else {
        return Err("an exception of the system on a worker could not be caught".into());
    }

    tell(false);
    let long = tone.end()?;
    say(&format!("ok: the recording ran through it all, {:.1} s without a gap", long.as_secs_f32()));
    Ok(())
}

/// `--smoke-test --share-check`: the real Share Check in the smoke test's isolation (its own folder, no account, a
/// running EchoLedger left alone). Prints each method's counts; exits 0 on Pass, [`EXIT_CHECK_FAILED`] when the test
/// window showed in a capture, [`EXIT_CHECK_SKIPPED`] only when the machine has no capture session (no screen to
/// duplicate, Windows.Graphics.Capture unsupported or giving no frame, a blank capture, no Screen Recording permission),
/// and [`EXIT_CHECK_BROKEN`] for anything else that measured nothing (the windows did not open, draw or stay
/// uncovered, a real picture without the control): a regression fails CI, never a silent pass.
pub const SHARE_CHECK_ARG: &str = "--share-check";
pub const EXIT_CHECK_FAILED: i32 = 4;
pub const EXIT_CHECK_SKIPPED: i32 = 5;
pub const EXIT_CHECK_BROKEN: i32 = 6;

/// What the captures say when the machine has no screen session (`privacy::capture`, `screens::platform::windows`).
const NO_SESSION: [&str; 5] = [
    "No screen to duplicate",
    "Desktop Duplication could not start",
    "Desktop Duplication gave no",
    "Windows.Graphics.Capture is not supported",
    "The screen capture gave no frame",
];

/// Whether every capture failed for want of a capture session, which is not the check's fault (pure).
pub fn no_capture_session(methods: &[crate::privacy::check::MethodResult]) -> bool {
    let session_missing = |m: &crate::privacy::check::MethodResult| match m.reason.as_deref() {
        _ if m.method == "none" => false, // the check's own windows did not draw, or something covered them
        Some("permission_missing") => true,
        Some("capture_failed") => m.detail.as_deref().is_some_and(|d| NO_SESSION.iter().any(|s| d.contains(s))),
        Some("control_missing") => m.blank,
        _ => false,
    };
    !methods.is_empty() && methods.iter().all(|m| m.result == crate::privacy::pixels::Outcome::Error && session_missing(m))
}

pub fn share_check_requested(args: impl IntoIterator<Item = String>) -> bool {
    args.into_iter().any(|a| a == SHARE_CHECK_ARG)
}

/// The exit code of a Share Check run (pure).
pub fn share_check_exit(result: crate::privacy::pixels::Outcome, methods: &[crate::privacy::check::MethodResult]) -> i32 {
    match result {
        crate::privacy::pixels::Outcome::Pass => 0,
        crate::privacy::pixels::Outcome::Fail => EXIT_CHECK_FAILED,
        crate::privacy::pixels::Outcome::Error if no_capture_session(methods) => EXIT_CHECK_SKIPPED,
        crate::privacy::pixels::Outcome::Error => EXIT_CHECK_BROKEN,
    }
}

pub fn drive_share_check(app: tauri::AppHandle) {
    let Some(dir) = DIR.get().cloned() else { return };
    let watched = dir.clone();
    std::thread::spawn(move || {
        std::thread::sleep(TIMEOUT);
        say("share check failed: no result in time");
        finish(&watched, EXIT_TIMED_OUT);
    });
    tauri::async_runtime::spawn(async move {
        say("share check: a protected magenta window and an unprotected green control, the screen captured with nothing left out");
        match crate::privacy::check::run(&app, crate::privacy::check::Why::Asked).await {
            Ok(view) => {
                say(&format!("share check on {} ({})", view.system, crate::privacy::check::os_build()));
                for m in &view.methods {
                    let counts = m.counts.map(|c| format!("test {} px, control {} of {} px", c.test, c.control, c.control_area)).unwrap_or_else(|| "no picture".into());
                    let why = [m.reason.clone(), m.detail.clone()].into_iter().flatten().collect::<Vec<_>>().join(": ");
                    say(&format!("  {} {}: {counts}{}", m.method, crate::privacy::check::wire(m.result), if why.is_empty() { String::new() } else { format!(" ({why})") }));
                }
                let code = share_check_exit(view.result, &view.methods);
                match code {
                    0 => say("share check: pass"),
                    EXIT_CHECK_FAILED => say("share check: FAIL, the protected window was in the capture"),
                    EXIT_CHECK_SKIPPED => say(&format!("share check: SKIPPED, this machine has no capture session ({})", view.reason.unwrap_or_default())),
                    _ => say(&format!("share check: FAILED, nothing was measured on a working capture ({})", view.reason.unwrap_or_default())),
                }
                let _ = std::fs::remove_dir_all(&dir);
                app.exit(code);
            }
            Err(e) => {
                say(&format!("share check: FAILED, the check could not run: {e}"));
                let _ = std::fs::remove_dir_all(&dir);
                app.exit(EXIT_CHECK_BROKEN);
            }
        }
    });
}

/// The screens key of the test: never asks the keychain, and nothing is sealed with it.
pub struct NoKeys;

impl KeySource for NoKeys {
    fn load_or_create(&self) -> Result<[u8; 32], String> {
        Err("no keychain in the smoke test".into())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn the_smoke_test_fails_when_two_floating_windows_cover_each_other_with_room_for_all() {
        use overlay::stack::Frame;
        let pill = Frame::new((544, 37), (352, 84));
        // The after-call card right under the pill's drawn shape, inside its window's clear part: its own rule.
        let card = Frame::new((540, 89), (360, 168));
        let captions = Frame::new((400, 265), (640, 150));
        let ok = [("pill", pill), ("review", card), ("overlay", captions)];
        assert_eq!(stack_problem(true, &ok), None);
        let onto = [("pill", pill), ("overlay", Frame::new((400, 100), (640, 150)))];
        assert!(stack_problem(true, &onto).unwrap().starts_with("the pill and overlay windows cover each other"));
        let assist = [("review", card), ("assist", Frame::new((440, 200), (560, 440)))];
        assert!(stack_problem(true, &assist).unwrap().starts_with("the review and assist windows cover each other"));
        // A display too small for them all: said, not failed.
        assert_eq!(stack_problem(false, &onto), None);
        assert!(![EXIT_WINDOW_FAILED, EXIT_TIMED_OUT, EXIT_MAC_APP, EXIT_STALLED, EXIT_PERMISSIONS_HUNG, EXIT_CAPTURE_POLICY, EXIT_CHECK_FAILED, EXIT_CHECK_SKIPPED, EXIT_CHECK_BROKEN].contains(&EXIT_STACK));
        // Checked in every smoke run, on a Mac and on Windows, after the windows are ready.
        let code = include_str!("smoke.rs");
        let run = &code[..code.find("\n#[cfg(test)]\nmod tests").unwrap()];
        let check = run.find("stack_problem(overlay::stack_fits(), &frames)").expect("checked");
        assert!(run.find("ok: {} windows ready in").unwrap() < check && check < run.find("#[cfg(target_os = \"macos\")]\n        {").unwrap_or(run.len()));
        // On the frames once they stand still, never read in the middle of a move.
        let still = run.find("let Some(frames) = still_frames(&app) else {").expect("waited for");
        assert!(still < check && !run[still..check].contains("floating_frames("));
    }

    #[test]
    fn the_floating_windows_are_checked_only_once_they_stand_still() {
        use overlay::stack::Frame;
        let at = |y| [("overlay", Frame::new((730, y), (460, 146))), ("review", Frame::new((780, 299), (360, 168)))];
        let (moving, placed) = (at(462), at(475));
        assert!(!stood_still(true, &placed, None), "read once: not yet");
        assert!(!stood_still(true, &placed, Some(&moving[..])), "moved since the last read");
        assert!(!stood_still(false, &placed, Some(&placed[..])), "a restack asked for has not run yet");
        assert!(stood_still(true, &placed, Some(&placed[..])));
        assert!(stood_still(true, &[], Some(&[][..])), "no floating window on the screen");
        assert_eq!(frames_words(&placed), "overlay 460x146 at (730, 475), review 360x168 at (780, 299)");
        // The failed run's frames, still once settled, are still the failure they were.
        assert!(stack_problem(true, &moving).unwrap().starts_with("the overlay and review windows cover each other"));
        assert_eq!(stack_problem(true, &placed), None);
    }

    #[test]
    fn the_mac_smoke_test_fails_on_a_floating_window_that_shows_a_box_before_its_page_drew() {
        let main = main_window();
        let pill = crate::mac_check::WindowFacts { label: "pill", exists: true, visible: true, on_screen: true, level_ok: true, spaces_ok: true, class: "EchoLedgerFloatingPanel".into(), style: 0x80, panel: true, ns_panel: true, activation_setter: true, sharing: 1, server_sharing: Some(1), clear: true, shown: true, seen_before_drawn: false, shown_by_fallback: false };
        assert_eq!(mac_app_problem(true, &main, std::slice::from_ref(&pill)), None);
        // On the screen and not see-through when its build was done: the flat grey box of a busy Mac's smoke run.
        let seen = crate::mac_check::WindowFacts { seen_before_drawn: true, ..pill.clone() };
        assert!(mac_app_problem(true, &main, &[seen]).unwrap().starts_with("the pill window was on the screen before its page drew (EchoLedgerFloatingPanel"));
        let opaque = crate::mac_check::WindowFacts { clear: false, ..pill.clone() };
        assert!(mac_app_problem(true, &main, &[opaque]).unwrap().starts_with("the pill window is not clear: it paints a box behind its page"));
        // Its page drew and it never came on: worse than the box.
        let unseen = crate::mac_check::WindowFacts { shown: false, ..pill.clone() };
        assert!(mac_app_problem(true, &main, &[unseen]).unwrap().starts_with("the pill window is still see-through after its page drew"));
        // The after-call window has nothing to show in a smoke run: it stays off the screen and see-through, as it comes on
        // only with a card drawn in it (overlay::regions_drawn). On the screen with nothing in it fails: Stop and delete
        // left it so for 4 s.
        let review = crate::mac_check::WindowFacts { label: "review", visible: false, shown: false, ..pill.clone() };
        assert_eq!(mac_app_problem(true, &main, &[pill.clone(), review.clone()]), None);
        let empty = crate::mac_check::WindowFacts { visible: true, shown: true, ..review.clone() };
        assert!(mac_app_problem(true, &main, &[empty]).unwrap().starts_with("the review window is on the screen with nothing drawn in it (EchoLedgerFloatingPanel"));
        // See-through is not enough: ordered in, it stood over the main window's title row and took its clicks.
        let left = crate::mac_check::WindowFacts { visible: true, ..review };
        assert!(mac_app_problem(true, &main, &[pill.clone(), left]).unwrap().starts_with("the review window has nothing drawn in it but never left the screen"));
        // The Record? prompt's window the same: it comes on only with a prompt drawn in it, and a smoke run asks none
        // (the run on 6d7c9b6de failed here). On the screen with no prompt in it fails.
        // Hidden from screen shares, as the captions are.
        let prompt = crate::mac_check::WindowFacts { label: overlay::MIC_PROMPT, visible: false, shown: false, sharing: 0, server_sharing: None, ..pill.clone() };
        assert_eq!(mac_app_problem(true, &main, &[pill.clone(), prompt.clone()]), None);
        let empty = crate::mac_check::WindowFacts { visible: true, shown: true, ..prompt.clone() };
        assert!(mac_app_problem(true, &main, &[empty]).unwrap().starts_with("the mic-prompt window is on the screen with nothing drawn in it (EchoLedgerFloatingPanel"));
        let left = crate::mac_check::WindowFacts { visible: true, ..prompt };
        assert!(mac_app_problem(true, &main, &[pill.clone(), left]).unwrap().starts_with("the mic-prompt window has nothing drawn in it but never left the screen"));
        // Every window that comes on only with something drawn in it is one of these two.
        for label in overlay::WINDOWS {
            assert_eq!(!overlay::comes_on_when_ready(label), [overlay::REVIEW, overlay::MIC_PROMPT].contains(&label), "{label}");
        }
        // Shown by the fallback, not when its page said it drew: the page never said so in time. The wait it names is
        // this chip's in a smoke test (10 s, 40 s on an Intel Mac).
        let late = crate::mac_check::WindowFacts { shown_by_fallback: true, ..pill };
        let wait = if cfg!(target_arch = "x86_64") { 40 } else { 10 };
        assert!(mac_app_problem(true, &main, &[late]).unwrap().starts_with(&format!("the pill window came on by the {wait} s fallback, not when its page drew")));
    }

    #[test]
    fn the_mac_smoke_test_fails_without_the_quit_answer_the_panels_or_the_capture_flag() {
        let panel = |label: &'static str| crate::mac_check::WindowFacts { label, exists: true, visible: true, on_screen: true, level_ok: true, spaces_ok: true, class: "EchoLedgerFloatingPanel".into(), style: 0x80, panel: true, ns_panel: true, activation_setter: true, sharing: 0, server_sharing: Some(0), clear: true, shown: true, seen_before_drawn: false, shown_by_fallback: false };
        // The capture policy: the captions hidden (sharing 0), the recording controls shown (sharing 1).
        let shown_panel = |label: &'static str| crate::mac_check::WindowFacts { sharing: 1, server_sharing: Some(1), ..panel(label) };
        let main = main_window();
        let good = [panel("overlay"), shown_panel("pill")];
        assert_eq!(mac_app_problem(true, &main, &good), None);
        assert!(mac_app_problem(false, &main, &good).unwrap().contains("applicationShouldTerminate:"));
        let plain = crate::mac_check::WindowFacts { class: "TaoWindow".into(), style: 0, panel: false, ns_panel: false, ..shown_panel("pill") };
        assert!(mac_app_problem(true, &main, &[panel("overlay"), plain]).unwrap().starts_with("the pill window is not a non-activating panel (TaoWindow, style 0x0"));
        // The capture flag must survive the class change: captions shown in screen capture fail.
        let shown = crate::mac_check::WindowFacts { sharing: 1, server_sharing: Some(1), ..panel("overlay") };
        assert!(mac_app_problem(true, &main, &[shown, shown_panel("pill")]).unwrap().starts_with("captions: in screen shares and screenshots, but the capture policy hides it (EchoLedgerFloatingPanel, style 0x80, sharing 1 (window server 1)"));
        // The window server's word counts (kCGWindowSharingState): a window that says none but is listed shared fails.
        let listed_shared = crate::mac_check::WindowFacts { server_sharing: Some(1), ..panel("overlay") };
        assert!(mac_app_problem(true, &main, &[listed_shared, shown_panel("pill")]).unwrap().starts_with("captions: in screen shares and screenshots"));
        let not_listed = crate::mac_check::WindowFacts { server_sharing: None, ..panel("overlay") };
        assert_eq!(mac_app_problem(true, &main, &[not_listed, shown_panel("pill")]), None, "not in the window list yet: the window's own word");
        // I-02: the recording controls, the after-call card and the dictation box hidden from the person's screenshots fail.
        for label in ["pill", "review", "dictation"] {
            // The after-call window as a smoke run leaves it: off the screen and see-through, with no card in it.
            let window = crate::mac_check::WindowFacts { visible: label != "review", shown: label != "review", ..panel(label) };
            let problem = mac_app_problem(true, &main, &[panel("overlay"), window]).unwrap();
            assert!(problem.contains("hidden from screen shares and screenshots, but the capture policy shows it"), "{label}: {problem}");
        }
        assert!(mac_app_problem(true, &main, &[panel("overlay"), crate::mac_check::WindowFacts { visible: false, shown: false, ..shown_panel("review") }, shown_panel("dictation"), panel("assist")]).is_none(), "the Live Assist card hidden");
        // The main window too: shown by default.
        let hidden_main = crate::mac_check::WindowFacts { sharing: 0, server_sharing: Some(0), ..main.clone() };
        assert!(mac_app_problem(true, &hidden_main, &good).unwrap().starts_with("main window: hidden from screen shares"));
        // Without the activation setter it still passes (the output says how many got it).
        assert_eq!(mac_app_problem(true, &main, &[crate::mac_check::WindowFacts { activation_setter: false, ..shown_panel("pill") }]), None);
        // A main window built as a panel fails, before the floating windows are looked at.
        let as_panel = crate::mac_check::WindowFacts { class: "EchoLedgerFloatingPanel".into(), ns_panel: true, ..main.clone() };
        assert_eq!(mac_app_problem(true, &as_panel, &good).unwrap(), "the main window is a panel (EchoLedgerFloatingPanel, style 0x800f)");
        assert_eq!(EXIT_MAC_APP, 7);
        assert!(![EXIT_WINDOW_FAILED, EXIT_TIMED_OUT, EXIT_CHECK_FAILED, EXIT_CHECK_SKIPPED, EXIT_CHECK_BROKEN].contains(&EXIT_MAC_APP), "its own code");
    }

    #[test]
    fn the_windows_smoke_test_reads_every_window_s_affinity_against_the_capture_policy() {
        use crate::privacy::share::Read::*;
        let good = [(MAIN, Some(Shown)), ("overlay", Some(Hidden)), ("dictation", Some(Shown)), ("pill", Some(Shown)), ("review", Some(Shown)), ("assist", Some(Hidden))];
        assert_eq!(windows_capture_problem(&good, true), None);
        assert_eq!(windows_capture_problem(&[("pill", Some(Hidden))], true).unwrap(), "recording controls: hidden from screen shares and screenshots, but the capture policy shows it");
        assert_eq!(windows_capture_problem(&[("assist", Some(Shown))], true).unwrap(), "Live Assist card: in screen shares and screenshots, but the capture policy hides it");
        assert_eq!(windows_capture_problem(&[("overlay", Some(BlackBox))], true), None, "a black box (Windows before 2004) keeps the words out");
        assert!(windows_capture_problem(&[(MAIN, None)], true).unwrap().contains("could not be read"));
        // A machine that can keep the flag: a hidden window whose flag did not hold fails (a setter regression).
        assert!(windows_capture_problem(&[("overlay", Some(Shown))], true).is_some());
        // One that cannot (before 2004, or session 0): only the windows the policy hides are left out of the check.
        assert_eq!(windows_capture_problem(&[("overlay", Some(Shown)), ("assist", Some(Shown))], false), None);
        assert!(windows_capture_problem(&[("overlay", Some(Shown)), ("pill", Some(Hidden))], false).unwrap().starts_with("recording controls"), "the shown ones are still checked");
        // Every wrong one is named, not the first alone.
        let both = windows_capture_problem(&[("overlay", Some(Shown)), ("assist", Some(Shown))], true).unwrap();
        assert!(both.contains("captions: ") && both.contains("; Live Assist card: "), "{both}");
        assert!(![EXIT_WINDOW_FAILED, EXIT_TIMED_OUT, EXIT_MAC_APP, EXIT_STALLED, EXIT_PERMISSIONS_HUNG, EXIT_CHECK_FAILED, EXIT_CHECK_SKIPPED, EXIT_CHECK_BROKEN].contains(&EXIT_CAPTURE_POLICY), "its own code");
    }

    #[test]
    fn a_recording_that_lost_a_second_is_a_problem() {
        let ran = Duration::from_secs(20);
        assert_eq!(recording_problem(ran, 19_700, [19_600, 19_500]), None);
        assert!(recording_problem(ran, 18_000, [18_000, 18_000]).unwrap().contains("ran for 20000 ms"), "it ended before");
        assert!(recording_problem(ran, 19_900, [19_900, 17_000]).unwrap().contains("17000 ms of this computer"), "a hole on one side");
        assert!(recording_problem(ran, 0, [0, 0]).is_some());
        let others = [EXIT_WINDOW_FAILED, EXIT_TIMED_OUT, EXIT_MAC_APP, EXIT_STALLED, EXIT_PERMISSIONS_HUNG, EXIT_CAPTURE_POLICY, EXIT_STACK, EXIT_ON_SCREEN, crate::package_check::EXIT_FAILED];
        assert!(!others.contains(&EXIT_PAGE_LOST));
        // On both systems, before the checks of one of them, and never passed over at the end.
        let code = include_str!("smoke.rs");
        let drive = &code[code.find("pub fn drive(").unwrap()..code.find("pub fn recording_problem(").unwrap()];
        let asked = drive.find("let outlived = recording_outlives_its_pages(&app, &dir, &labels);").unwrap();
        assert!(asked < drive.find("overlay::macos::window_facts").unwrap());
        assert!(drive.find("if outlived.is_err() {\n            finish(&dir, EXIT_PAGE_LOST);").unwrap() < drive.find("app.exit(0)").unwrap());
    }

    /// The tone the smoke test records, for a moment: both sides, their whole length, in the files of every recording.
    #[test]
    fn the_smoke_test_s_recording_has_sound_on_both_sides_for_as_long_as_it_ran() {
        let dir = tempfile::tempdir().unwrap();
        let capture = crate::audio::CaptureController::default();
        let started = Instant::now();
        capture.start_tone(dir.path()).unwrap();
        std::thread::sleep(Duration::from_millis(2_500));
        let ran = started.elapsed();
        let output = capture.stop().unwrap().unwrap().output;
        assert_eq!(recording_problem(ran, output.duration_ms, output.speech_ms), None);
        assert!(output.speech_ms.iter().all(|ms| *ms >= 2_000) && output.primary.is_file(), "{output:?}");
    }

    #[test]
    fn the_windows_smoke_test_asks_windows_whether_each_window_is_on_the_screen() {
        assert_eq!(on_screen_problem(&[(MAIN, Some(true)), ("overlay", Some(true))], true, "after they were shown"), None);
        // The captions and the card as they were from November to December 2026: built, drawn, and hidden.
        let gone = on_screen_problem(&[(MAIN, Some(true)), ("overlay", Some(false)), ("assist", Some(false)), ("pill", Some(true))], true, "after they were shown");
        assert_eq!(gone.unwrap(), "not on the screen after they were shown: overlay, assist");
        // The recording controls put away, then back by a change of their style.
        let back = on_screen_problem(&[("overlay", Some(false)), ("pill", Some(true))], false, "after they were put away");
        assert_eq!(back.unwrap(), "still on the screen after they were put away: pill");
        assert!(on_screen_problem(&[("overlay", None)], true, "").is_some() && on_screen_problem(&[("overlay", None)], false, "").is_some(), "one that could not be asked is no yes");
        let others = [EXIT_WINDOW_FAILED, EXIT_TIMED_OUT, EXIT_MAC_APP, EXIT_STALLED, EXIT_PERMISSIONS_HUNG, EXIT_CHECK_FAILED, EXIT_CHECK_SKIPPED, EXIT_CHECK_BROKEN, EXIT_CAPTURE_POLICY, EXIT_STACK];
        assert!(!others.contains(&EXIT_ON_SCREEN));
        // Asked on the built app, on the screen and put away, each time after the changes too.
        let code = include_str!("smoke.rs");
        let steps = [
            "check(true, \"after they were shown\");\n            change();\n            check(true,",
            "HideReason::Person, true);\n            check(false, \"after they were put away\");\n            change();\n            check(false,",
            "HideReason::Person, false);\n            let reads = check(true,",
        ];
        for step in steps {
            assert_eq!(code.matches(step).count(), 1, "{step}");
        }
        // The call window and its bar too: opened, put away and pressed meanwhile, back, and after every change of theirs.
        let call = &code[code.find("\nfn call_window_holds(").unwrap()..];
        let call = &call[..call.find("\n}\n").unwrap()];
        assert_eq!((call.matches("stands(true, \"").count(), call.matches("stands(false, \"").count()), (6, 2), "{call}");
        // Given up it is off the screen while the bar is on it, and opened again it is on it.
        let given_up = &call[call.find("ok: the third loss in a minute").unwrap()..];
        let (off, press, back) = (given_up.find("on_screen != [Some(false), Some(true)]"), given_up.find("call::press(true);"), given_up.find("stands(true, \"after it was given up and opened again\")?;"));
        assert!(off.is_some() && off < press && press < back, "{given_up}");
    }

    /// The main window as a Mac builds it: tao's class (KVO's once its content is in), titled, closable, miniaturizable,
    /// resizable and with its content under the title bar (`titleBarStyle: Overlay`).
    fn main_window() -> crate::mac_check::WindowFacts {
        crate::mac_check::WindowFacts { exists: true, visible: true, on_screen: true, class: "NSKVONotifying_TaoWindow".into(), style: 0x800f, sharing: 1, server_sharing: Some(1), ..crate::mac_check::WindowFacts::missing(lifecycle::MAIN) }
    }

    #[test]
    fn the_main_window_keeps_its_buttons_and_is_never_a_panel() {
        let main = main_window();
        assert_eq!(main_window_problem(&main), None);
        let as_panel = crate::mac_check::WindowFacts { class: "NSKVONotifying_EchoLedgerFloatingPanel".into(), ns_panel: true, ..main.clone() };
        assert_eq!(main_window_problem(&as_panel).unwrap(), "the main window is a panel (NSKVONotifying_EchoLedgerFloatingPanel, style 0x800f)");
        // A panel's style on the main window: no title bar, no buttons, non-activating.
        let borderless = crate::mac_check::WindowFacts { style: 0x80, ..main.clone() };
        assert_eq!(main_window_problem(&borderless).unwrap(), "the main window has no title bar, close, minimise, zoom (NSKVONotifying_TaoWindow, style 0x80)");
        let no_close = crate::mac_check::WindowFacts { style: 0x800d, ..main.clone() };
        assert_eq!(main_window_problem(&no_close).unwrap(), "the main window has no close (NSKVONotifying_TaoWindow, style 0x800d)");
        let no_zoom = crate::mac_check::WindowFacts { style: 0x8007, ..main.clone() };
        assert_eq!(main_window_problem(&no_zoom).unwrap(), "the main window has no zoom (NSKVONotifying_TaoWindow, style 0x8007)");
        assert_eq!(main_window_problem(&crate::mac_check::WindowFacts::missing(lifecycle::MAIN)).unwrap(), "the main window could not be read");
        assert_eq!(mac_app_problem(true, &no_close, &[]).unwrap(), "the main window has no close (NSKVONotifying_TaoWindow, style 0x800d)", "the smoke test fails on it");
    }

    #[test]
    fn ready_windows_pass_only_on_a_runtime_that_stays_alive_and_a_stall_says_where() {
        let all_ready = [("main", Phase::Ready), ("pill", Phase::Ready)];
        let one_left = [("main", Phase::Ready), ("pill", Phase::Creating)];
        let s = Duration::from_secs;
        // Every window ready on a stalled runtime is a freeze: the Server 2025 run (ready at 9 s, then 111 s of nothing)
        // fails as a stall. With a fresh heartbeat it is done; a short gap waits.
        assert_eq!(step(&all_ready, s(111), &[], s(0)), Step::Stalled(Vec::new()));
        assert_eq!(step(&all_ready, Duration::from_millis(250), &[], s(0)), Step::Done);
        assert_eq!(step(&all_ready, ALIVE, &[], s(0)), Step::Done);
        assert_eq!(step(&all_ready, s(3), &[], s(0)), Step::Waiting { waiting: Vec::new(), say: false });
        // Then the settle period: the runtime alive 5 s in a row passes; a stall there fails.
        assert_eq!(settle(Duration::from_millis(250), SETTLE), Settle::Passed);
        assert_eq!(settle(Duration::from_millis(250), s(2)), Settle::Going);
        assert_eq!(settle(STALL, s(4)), Settle::Stalled, "a stall during the settle period");
        assert!(ALIVE == HEARTBEAT * 4 && SETTLE < TIMEOUT - STALL);
        // The longest pause is said on the ok line, and warned about above 3 s without failing.
        assert_eq!(pause_words(Duration::from_millis(300)), ("longest pause 0.3 s".to_string(), None));
        assert_eq!(pause_words(PAUSE_WARN).1, None);
        assert_eq!(pause_words(Duration::from_millis(14_200)), ("longest pause 14.2 s".to_string(), Some("warning: the async runtime paused for 14.2 s (a run fails at 20 s)".to_string())));
        let source = include_str!("smoke.rs");
        let drive = &source[source.find("pub fn drive(").unwrap()..];
        let drive = &drive[..drive.find("\n}\n").unwrap()];
        assert_eq!(drive.matches("longest = longest.max(beat_at.elapsed());").count(), 2, "measured while waiting and while settling");
        assert_eq!(step(&[("main", Phase::Absent), ("pill", Phase::Ready)], s(0), &[], s(0)), Step::Failed("main".into()));
        // A stalled runtime while a window is still being built is its own failure, at once.
        assert_eq!(step(&one_left, STALL, &[], s(0)), Step::Stalled(vec!["pill".into()]));
        assert_eq!(step(&one_left, STALL - Duration::from_millis(1), &["pill".into()], s(1)), Step::Waiting { waiting: vec!["pill".into()], say: false });
        // Said when the list changed, and again every 10 s, so a log shows when a wait began.
        assert_eq!(step(&one_left, s(0), &["main".into(), "pill".into()], s(1)), Step::Waiting { waiting: vec!["pill".into()], say: true });
        assert_eq!(step(&one_left, s(0), &["pill".into()], SAY_AGAIN), Step::Waiting { waiting: vec!["pill".into()], say: true });
        assert!(STALL < TIMEOUT, "a stall is said before the hang guard");
        assert!(![EXIT_WINDOW_FAILED, EXIT_TIMED_OUT, EXIT_CHECK_FAILED, EXIT_CHECK_SKIPPED, EXIT_CHECK_BROKEN, EXIT_MAC_APP].contains(&EXIT_STALLED), "its own code");
        // The watcher is a thread of its own: it never sleeps on the async runtime.
        let source = include_str!("smoke.rs");
        let drive = &source[source.find("pub fn drive(").unwrap()..];
        let drive = &drive[..drive.find("\n}\n").unwrap()];
        assert!(drive.contains("std::thread::Builder::new().name(\"el-smoke-watch\""), "{drive}");
        assert!(drive.contains("std::thread::sleep(POLL)") && !drive.contains("tokio::time::sleep(POLL)"));
        // A stall says where: the stall report goes with exit 8.
        let stalled = &source[source.find("fn stalled(").unwrap()..];
        assert!(stalled[..stalled.find("\n}").unwrap()].contains("crate::stall::report()"));
    }

    fn args(list: &[&str]) -> Vec<String> {
        list.iter().map(|s| s.to_string()).collect()
    }

    #[test]
    fn the_mode_is_asked_for_by_the_argument_or_the_variable() {
        assert!(requested(args(&["EchoLedger", "--smoke-test"]), None));
        assert!(requested(args(&["EchoLedger"]), Some("1".into())));
        assert!(!requested(args(&["EchoLedger"]), None));
        assert!(!requested(args(&["EchoLedger", "--autostart"]), None));
        assert!(!requested(args(&["EchoLedger"]), Some("0".into())), "0 and empty mean off");
        assert!(!requested(args(&["EchoLedger"]), Some(" ".into())));
    }

    #[test]
    fn the_test_runs_in_a_folder_of_its_own() {
        let dir = temp_data_dir(Path::new("/tmp"), 42);
        assert_eq!(dir, Path::new("/tmp/echoledger-smoke-42"));
        assert!(!dir.to_string_lossy().contains("com.echoledger.desktop"), "never the real data folder");
    }

    #[test]
    fn it_waits_for_every_window_and_a_failed_build_ends_it() {
        let ready = [("main", Phase::Ready), ("pill", Phase::Ready)];
        assert_eq!(verdict(&ready), Verdict::AllReady);
        let building = [("main", Phase::Ready), ("pill", Phase::Creating), ("review", Phase::Creating)];
        assert_eq!(verdict(&building), Verdict::Waiting(vec!["pill".to_string(), "review".to_string()]));
        // `spawn_build` puts a window that failed back to absent.
        let failed = [("main", Phase::Ready), ("pill", Phase::Absent)];
        assert_eq!(verdict(&failed), Verdict::Failed("pill".to_string()));
    }

    #[test]
    fn the_timeout_leaves_room_for_a_slow_first_web_view_and_still_ends() {
        assert!(TIMEOUT >= Duration::from_secs(60) && TIMEOUT <= Duration::from_secs(180));
        assert_ne!(EXIT_WINDOW_FAILED, 0);
        assert_ne!(EXIT_TIMED_OUT, 0);
    }

    fn method(method: &str, reason: &str, detail: Option<&str>, blank: bool) -> crate::privacy::check::MethodResult {
        crate::privacy::check::MethodResult {
            method: method.into(),
            result: crate::privacy::pixels::Outcome::Error,
            reason: Some(reason.into()),
            counts: None,
            detail: detail.map(str::to_string),
            blank,
        }
    }

    #[test]
    fn the_share_check_mode_never_passes_without_a_measurement() {
        use crate::privacy::pixels::Outcome;
        assert!(share_check_requested(args(&["EchoLedger", "--smoke-test", "--share-check"])));
        assert!(!share_check_requested(args(&["EchoLedger", "--smoke-test"])));
        assert_eq!(share_check_exit(Outcome::Pass, &[]), 0);
        assert_eq!(share_check_exit(Outcome::Fail, &[]), EXIT_CHECK_FAILED);
        assert_ne!(EXIT_CHECK_SKIPPED, 0);
        assert_ne!(EXIT_CHECK_BROKEN, EXIT_CHECK_SKIPPED);
    }

    #[test]
    fn only_a_machine_without_a_capture_session_is_skipped() {
        use crate::privacy::pixels::Outcome::Error;
        let no_session = [
            method("wgc", "capture_failed", Some("Windows.Graphics.Capture is not supported here."), false),
            method("dxgi", "capture_failed", Some("No screen to duplicate (no desktop session)."), false),
        ];
        assert_eq!(share_check_exit(Error, &no_session), EXIT_CHECK_SKIPPED);
        let blank = [method("wgc", "control_missing", None, true), method("dxgi", "control_missing", None, true)];
        assert_eq!(share_check_exit(Error, &blank), EXIT_CHECK_SKIPPED, "both captures came back black");
        assert_eq!(share_check_exit(Error, &[method("sck", "permission_missing", None, false)]), EXIT_CHECK_SKIPPED);
        // Everything else that measured nothing is the check's own failure.
        assert_eq!(share_check_exit(Error, &[method("none", "capture_failed", Some("the check's windows did not draw"), false)]), EXIT_CHECK_BROKEN);
        assert_eq!(share_check_exit(Error, &[method("none", "covered", Some("another window covered the test window"), false)]), EXIT_CHECK_BROKEN);
        let missing = [method("wgc", "control_missing", None, false), method("dxgi", "control_missing", None, false)];
        assert_eq!(share_check_exit(Error, &missing), EXIT_CHECK_BROKEN, "a real picture without the control");
        let mixed = [method("wgc", "control_missing", None, false), method("dxgi", "capture_failed", Some("No screen to duplicate (no desktop session)."), false)];
        assert_eq!(share_check_exit(Error, &mixed), EXIT_CHECK_BROKEN, "one capture worked");
        assert_eq!(share_check_exit(Error, &[]), EXIT_CHECK_BROKEN);
    }

    #[test]
    fn the_test_never_reads_the_keychain() {
        assert!(NoKeys.load_or_create().is_err());
    }

    #[test]
    fn what_is_late_has_failed_and_the_failure_says_when_it_came() {
        let ms = Duration::from_millis;
        let (within, state) = (ms(2_000), |text: &'static str| move || text.to_owned());
        let mut late = None;
        assert_eq!(looked("the page", within, ms(900), false, &mut late, state("empty")), None);
        assert_eq!(looked("the page", within, ms(1_900), true, &mut late, state("back")), Some(Ok(ms(1_900))));
        assert_eq!(looked("the page", within, ms(2_010), false, &mut late, state("empty")), None, "it is watched on");
        assert_eq!(looked("the page", within, ms(9_000), false, &mut late, state("loading")), None);
        let came = "the page took longer than 2000 ms: it came after 9300 ms; at the limit: empty";
        assert_eq!(looked("the page", within, ms(9_300), true, &mut late, state("back")), Some(Err(came.into())), "late is late");
        let never = "the page took longer than 2000 ms: it had not come after 60 s (the small bar); at the limit: empty";
        assert_eq!(looked("the page", within, ms(60_010), false, &mut late, state("the small bar")), Some(Err(never.into())));
        // A limit that is longer than that ends it at once, as it always did.
        let long = looked("the first open", ms(160_000), ms(160_010), false, &mut None, state("nothing"));
        assert_eq!(long, Some(Err("the first open took longer than 160000 ms: it had not come after 160 s (nothing); at the limit: nothing".into())));
    }

    #[test]
    fn a_gap_in_the_recorded_tone_is_found_and_the_call_window_s_test_never_runs_alone() {
        let tone: Vec<i16> = (0..TONE_RATE).map(|n| (9_000.0 * (n as f32 * 440.0 * std::f32::consts::TAU / TONE_RATE as f32).sin()) as i16).collect();
        assert_eq!(longest_silence(&tone), 0);
        let mut cut = tone.clone();
        cut[1_600..2_080].fill(0);
        assert_eq!(longest_silence(&cut), 3, "30 ms");
        assert_eq!(longest_silence(&[]), 0);
        assert!(call_window_requested(["app".into(), ARG.into(), CALL_WINDOW_ARG.into()]));
        assert!(!call_window_requested(["app".into(), ARG.into()]));
        assert!(!tests_call_window(), "without the smoke test's own folder there is no such test");
    }
}
