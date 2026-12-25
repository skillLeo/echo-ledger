//! Error reports (LAUNCH_CHECKLIST row 1, the owner's decision of 23 Dec §7): the app's panics and its windows' uncaught
//! errors go to the desktop's Sentry project, with the relay's rules (services/assist-relay/src/error_reports.rs).
//!
//! Off unless the build was given a DSN (`SENTRY_DSN_DESKTOP`, a repository variable read when the app is built), off
//! while Settings › Privacy › Send error reports is off (on by default; until the settings are read nothing goes), and
//! never in the smoke test.
//!
//! A report carries the kind of error, its stack and place in the code (a home folder as `~`), the app's version, the OS
//! and the Rust version, and for a window's error which window it was and a fixed label. Never the text of a panic or an
//! error (it can quote a transcript, a name or a path), breadcrumbs, a user, a request, extra data, the host name or the
//! computer's name. A crash that is not a panic (the system ending the app) is not reported here.

use std::borrow::Cow;
use std::collections::HashSet;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, LazyLock, Mutex};

use regex::Regex;
use sentry::protocol::{Context, DeviceContext, Event, Exception, Frame, Level, Mechanism, Stacktrace};
use sentry::{ClientInitGuard, ClientOptions};

/// The desktop project's DSN, given to the build by `.github/workflows/desktop-*.yml`; none: no reports.
pub const BUILT_DSN: Option<&str> = option_env!("SENTRY_DSN_DESKTOP");
/// `production` for a v* tag's build, `staging` for the other CI builds (the workflows say which).
pub const BUILT_ENVIRONMENT: Option<&str> = option_env!("SENTRY_ENVIRONMENT_DESKTOP");
/// For a local test of a debug build: a DSN in place of the built one (empty: none). A release build never reads it.
pub const DSN_ENV: &str = "ECHOLEDGER_SENTRY_DSN";
/// The name a report gives in place of the computer's: the contexts integration would read the host name.
pub const SERVER_NAME: &str = "desktop";

/// Settings › Privacy › Send error reports, as the core last read it: off until the settings are read.
static ALLOWED: AtomicBool = AtomicBool::new(false);

/// Follows the setting (`AppState::load` and `AppState::update_settings`).
pub fn set_allowed(on: bool) {
    ALLOWED.store(on, Ordering::SeqCst);
}

pub fn allowed() -> bool {
    ALLOWED.load(Ordering::SeqCst)
}

/// The DSN to use (pure): a local one in place of the built one; blank is none.
pub fn dsn(built: Option<&str>, local: Option<&str>) -> Option<String> {
    local.or(built).map(str::trim).filter(|dsn| !dsn.is_empty()).map(str::to_owned)
}

/// Starts error reports in a build with a DSN; `None` (nothing is sent, nothing listens) without one, with a wrong one,
/// or in the smoke test. Keep the guard while the app runs.
pub fn init(smoke: bool) -> Option<ClientInitGuard> {
    if smoke {
        return None;
    }
    let local = if cfg!(debug_assertions) { std::env::var(DSN_ENV).ok() } else { None };
    let dsn = dsn(BUILT_DSN, local.as_deref())?;
    Some(sentry::init(options(Some(&dsn), BUILT_ENVIRONMENT, &ALLOWED)?))
}

/// Sends what is still queued, for at most 2 s (the app is quitting).
pub fn flush() {
    if let Some(client) = sentry::Hub::current().client() {
        client.flush(Some(std::time::Duration::from_secs(2)));
    }
}

/// The client's settings, `None` without a usable DSN. `allowed` is the switch a report is sent under.
pub fn options(dsn: Option<&str>, environment: Option<&str>, allowed: &'static AtomicBool) -> Option<ClientOptions> {
    let dsn = dsn.map(str::trim).filter(|dsn| !dsn.is_empty())?.parse().ok()?;
    let mut options = ClientOptions::default();
    options.dsn = Some(dsn);
    options.release = sentry::release_name!();
    let fallback = if cfg!(debug_assertions) { "development" } else { "production" };
    let environment = environment.map(str::trim).filter(|name| !name.is_empty()).unwrap_or(fallback);
    options.environment = Some(Cow::Owned(environment.to_owned()));
    options.server_name = Some(Cow::Borrowed(SERVER_NAME));
    options.send_default_pii = false;
    options.max_breadcrumbs = 0;
    options.attach_stacktrace = false;
    options.auto_session_tracking = false;
    options.in_app_include = vec!["desktop_lib", "echoledger_desktop"];
    options.before_send = Some(Arc::new(move |event| allowed.load(Ordering::SeqCst).then(|| scrub(event))));
    Some(options)
}

/// A window's error, by kind: the kind the page names, and the fixed label its report goes out with as its message.
pub const KINDS: [(&str, &str); 3] =
    [("error", "A window's script failed"), ("rejection", "A window's promise failed and nothing caught it"), ("render", "A window could not draw")];

/// The windows a report may name (main.tsx's views); any other is sent as `other`.
pub const WINDOWS: [&str; 11] =
    ["main", "overlay", "dictation", "pill", "review", "mic-prompt", "translate", "share-check-test", "share-check-control", "share-check-card", "assist"];

/// The contexts that go out: the OS, the Rust version and the device's kind (its model and chip, never its name).
const KEPT_CONTEXTS: [&str; 3] = ["os", "rust", "device"];

/// A home folder at the start of a path, its user name with spaces and all: `/Users/<name>`, `/home/<name>`,
/// `C:\Users\<name>` (also `C:/Users/<name>` and `\\?\C:\Users\<name>`).
static HOME_AT_START: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?i)^(?:\\\\\?\\)?(?:[a-z]:)?[\\/](?:users|home)[\\/][^\\/]+").expect("home pattern"));
/// The same inside a text, where a name ends at a space or a quote.
static HOME_IN_TEXT: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r#"(?i)(^|[^a-z0-9_.~-])(?:[a-z]:)?[\\/](?:users|home)[\\/][^\\/\s"']+"#).expect("home pattern"));
static EMAIL: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}").expect("email pattern"));
static IPV4: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\b(?:\d{1,3}\.){3}\d{1,3}\b").expect("ip pattern"));
static IPV6: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?i)\b(?:[0-9a-f]{1,4}:){2,7}[0-9a-f]{1,4}\b").expect("ip pattern"));

/// A path or a name from a stack (pure): a home folder as `~`, an email address as `[email]`, an IP address as `[ip]`.
pub fn clean(text: &str) -> String {
    let text = HOME_AT_START.replace(text, "~");
    let text = HOME_IN_TEXT.replace_all(&text, "${1}~");
    let text = EMAIL.replace_all(&text, "[email]");
    let text = IPV4.replace_all(&text, "[ip]");
    IPV6.replace_all(&text, "[ip]").into_owned()
}

fn clean_frames(trace: &mut Option<Stacktrace>) {
    let Some(trace) = trace else { return };
    for frame in &mut trace.frames {
        for field in [&mut frame.function, &mut frame.symbol, &mut frame.module, &mut frame.package, &mut frame.filename, &mut frame.abs_path] {
            *field = field.as_deref().map(clean);
        }
        frame.pre_context.clear();
        frame.context_line = None;
        frame.post_context.clear();
        frame.vars.clear();
    }
    trace.registers.clear();
}

/// What leaves the app (pure): the error's kind, its stack (cleaned), a window's label and name, the release, the OS,
/// the Rust version and the device's kind. Everything else goes.
pub fn scrub(mut event: Event<'static>) -> Event<'static> {
    // A panic's text can quote its data (slicing a string prints the string), and so can an error's Display.
    for exception in &mut event.exception.values {
        exception.value = None;
        exception.ty = clean(&exception.ty);
        exception.module = exception.module.as_deref().map(clean);
        if let Some(mechanism) = &mut exception.mechanism {
            mechanism.description = None;
            mechanism.help_link = None;
            mechanism.data.clear();
        }
        clean_frames(&mut exception.stacktrace);
        clean_frames(&mut exception.raw_stacktrace);
    }
    for thread in &mut event.threads.values {
        thread.name = thread.name.as_deref().map(clean);
        clean_frames(&mut thread.stacktrace);
        clean_frames(&mut thread.raw_stacktrace);
    }
    clean_frames(&mut event.stacktrace);
    // Only a window's fixed label is ever a message.
    event.message = event.message.filter(|message| KINDS.iter().any(|(_, label)| label == message));
    event.logentry = None;
    event.culprit = None;
    event.transaction = None;
    event.modules.clear();
    event.contexts.retain(|name, _| KEPT_CONTEXTS.contains(&name.as_str()));
    if let Some(Context::Os(os)) = event.contexts.get_mut("os") {
        os.kernel_version = None;
        os.rooted = None;
        os.other.clear();
    }
    if let Some(Context::Device(device)) = event.contexts.get_mut("device") {
        let kind = DeviceContext { family: device.family.take(), model: device.model.take(), arch: device.arch.take(), ..DeviceContext::default() };
        **device = kind;
    }
    event.user = None;
    event.request = None;
    event.server_name = None;
    event.breadcrumbs = Default::default();
    event.extra.clear();
    event.tags.retain(|name, value| name == "window" && WINDOWS.contains(&value.as_str()));
    event.debug_meta = Default::default();
    event
}

/// A window's uncaught error, as `error_report` hears it: `window` is the label Tauri gives, never the page's word.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct WindowError {
    pub kind: String,
    pub name: String,
    pub stack: String,
    pub window: String,
}

/// The most lines of a stack read, and the most frames sent.
const STACK_LINES: usize = 100;
const STACK_FRAMES: usize = 50;
/// A stack line longer than this is not a frame.
const LINE_MAX: usize = 600;

/// Where a window's script can come from: the app's own pages (Tauri's on a Mac, on Windows, and Vite's in development).
const APP_ORIGINS: [&str; 5] = ["tauri://localhost/", "http://tauri.localhost/", "https://tauri.localhost/", "asset://localhost/", "http://localhost:1420/"];

static V8_AT: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^at (?:(.+?) \()?(.+?):(\d+):(\d+)\)?$").expect("frame pattern"));
static V8_NATIVE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^at (.+?) \((?:<anonymous>|native)\)$").expect("frame pattern"));
static WEBKIT_AT: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^(?:(.*?)@)?(.+?):(\d+):(\d+)$").expect("frame pattern"));
static WEBKIT_NATIVE: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^(.+?)@\[native code\]$").expect("frame pattern"));
/// A function's name as an engine writes it: `name`, `Class.method`, `async name`, `new Class`, `Object.<anonymous>`.
static FUNCTION: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^(?:async |new )?[A-Za-z0-9_$.<>\[\]]{1,120}$").expect("function pattern"));
/// WebKit's names for code outside a function.
const WEBKIT_CODE: [&str; 4] = ["global code", "module code", "eval code", "anonymous"];

fn function_name(name: Option<&str>) -> Option<String> {
    let name = name?.trim();
    (FUNCTION.is_match(name) || WEBKIT_CODE.contains(&name)).then(|| name.to_owned())
}

/// The address of one of the app's own scripts without its query or fragment; none for anything else (a frame from
/// elsewhere, a `data:` or `blob:` address, could carry anything).
fn app_address(url: &str) -> Option<String> {
    let url = url.split(['?', '#']).next().unwrap_or_default();
    APP_ORIGINS.iter().find(|origin| url.starts_with(**origin)).map(|_| url.to_owned())
}

fn located(function: Option<&str>, url: &str, line: &str, column: &str) -> Option<Frame> {
    let address = app_address(url)?;
    let filename = APP_ORIGINS.iter().find_map(|origin| address.strip_prefix(origin)).map(|path| format!("/{path}"));
    Some(Frame {
        function: function_name(function),
        abs_path: Some(address),
        filename,
        lineno: line.parse().ok(),
        colno: column.parse().ok(),
        in_app: Some(true),
        ..Frame::default()
    })
}

/// One stack line as a frame (pure), in V8's form (WebView2: `at name (url:line:column)`) or WebKit's (a Mac:
/// `name@url:line:column`); none for any other line (the message, or text in it) or a place outside the app.
pub fn frame_of(line: &str) -> Option<Frame> {
    let line = line.trim();
    if line.len() > LINE_MAX {
        return None;
    }
    if let Some(at) = V8_NATIVE.captures(line) {
        return function_name(Some(&at[1])).map(|function| Frame { function: Some(function), in_app: Some(false), ..Frame::default() });
    }
    if let Some(at) = V8_AT.captures(line) {
        return located(at.get(1).map(|name| name.as_str()), &at[2], &at[3], &at[4]);
    }
    if let Some(at) = WEBKIT_NATIVE.captures(line) {
        return function_name(Some(&at[1])).map(|function| Frame { function: Some(function), in_app: Some(false), ..Frame::default() });
    }
    let at = WEBKIT_AT.captures(line)?;
    located(at.get(1).map(|name| name.as_str()), &at[2], &at[3], &at[4])
}

/// A JavaScript error's name as a report's type (pure): `TypeError`, `DOMException`; anything else is `Error`.
pub fn error_name(name: &str) -> String {
    static NAME: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^[A-Za-z_$][A-Za-z0-9_$.]{0,63}$").expect("name pattern"));
    if NAME.is_match(name) { name.to_owned() } else { "Error".to_owned() }
}

/// A window's error as a report (pure), or none for a kind the app does not send.
pub fn window_event(error: &WindowError) -> Option<Event<'static>> {
    let (kind, label) = KINDS.iter().find(|(kind, _)| *kind == error.kind)?;
    let mut frames: Vec<Frame> = error.stack.lines().take(STACK_LINES).filter_map(frame_of).take(STACK_FRAMES).collect();
    // Sentry lists a stack's frames oldest first; an engine writes the newest first.
    frames.reverse();
    let exception = Exception {
        ty: error_name(&error.name),
        value: None,
        stacktrace: (!frames.is_empty()).then(|| Stacktrace { frames, ..Stacktrace::default() }),
        mechanism: Some(Mechanism { ty: format!("webview.{kind}"), handled: Some(false), ..Mechanism::default() }),
        ..Exception::default()
    };
    let window = if WINDOWS.contains(&error.window.as_str()) { error.window.clone() } else { "other".to_owned() };
    let mut event = Event { level: Level::Error, message: Some((*label).to_owned()), ..Event::default() };
    event.exception.values.push(exception);
    event.tags.insert("window".to_owned(), window);
    Some(event)
}

/// The most window reports in one run of the app, and each kind of error once: a window that fails in a loop sends one.
pub const MOST_PER_RUN: usize = 25;

/// What the windows' errors have sent in this run.
#[derive(Debug, Default)]
pub struct Sent {
    seen: HashSet<String>,
    count: usize,
}

impl Sent {
    /// True when this report may go: under the run's limit, and nothing alike went before (its kind, window, error
    /// name and newest three places).
    pub fn admit(&mut self, event: &Event<'_>) -> bool {
        let exception = event.exception.values.first();
        let places = exception.and_then(|e| e.stacktrace.as_ref()).map(|trace| {
            let newest = trace.frames.iter().rev().take(3);
            newest.map(|f| format!("{}:{}:{}", f.abs_path.as_deref().unwrap_or_default(), f.lineno.unwrap_or_default(), f.colno.unwrap_or_default())).collect::<Vec<_>>().join(",")
        });
        let signature = format!(
            "{}|{}|{}|{}",
            event.message.as_deref().unwrap_or_default(),
            event.tags.get("window").map(String::as_str).unwrap_or_default(),
            exception.map(|e| e.ty.as_str()).unwrap_or_default(),
            places.unwrap_or_default()
        );
        if self.count >= MOST_PER_RUN || !self.seen.insert(signature) {
            return false;
        }
        self.count += 1;
        true
    }
}

static SENT: LazyLock<Mutex<Sent>> = LazyLock::new(|| Mutex::new(Sent::default()));

/// `error_report`: a window's error goes as a report while reports are on and the build has a DSN.
pub fn report_window_error(error: &WindowError) {
    if !allowed() || sentry::Hub::current().client().is_none() {
        return;
    }
    let Some(event) = window_event(error) else { return };
    if SENT.lock().unwrap_or_else(|p| p.into_inner()).admit(&event) {
        sentry::capture_event(event);
    }
}

#[cfg(test)]
mod tests;
