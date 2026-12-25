use std::panic::PanicHookInfo;
use std::sync::Mutex;

use sentry::protocol::{Breadcrumb, Map, OsContext, Request, Thread, User};
use sentry::{Client, Envelope, Hub, Scope, Transport};

use super::*;

const DSN: &str = "https://public@sentry.invalid/1";

/// Keeps the reports instead of sending them.
#[derive(Default)]
struct Kept(Mutex<Vec<Envelope>>);

impl Transport for Kept {
    fn send_envelope(&self, envelope: Envelope) {
        self.0.lock().unwrap().push(envelope);
    }
}

impl Kept {
    fn events(&self) -> Vec<String> {
        let kept = self.0.lock().unwrap();
        let events = kept.iter().filter_map(|envelope| envelope.event());
        events.map(|event| serde_json::to_string(event).unwrap()).collect()
    }
}

/// A switch of the test's own: tests run side by side, and the app's switch is one for the whole process.
fn switch(on: bool) -> &'static AtomicBool {
    Box::leak(Box::new(AtomicBool::new(on)))
}

fn hub(kept: &Arc<Kept>, allowed: &'static AtomicBool) -> Arc<Hub> {
    let mut options = options(Some(DSN), Some("test"), allowed).unwrap();
    options.transport = Some(Arc::new(kept.clone()));
    Arc::new(Hub::new(Some(Arc::new(Client::from(options))), Arc::new(Scope::default())))
}

fn frame(function: &str, abs_path: &str) -> Frame {
    Frame { function: Some(function.to_owned()), abs_path: Some(abs_path.to_owned()), filename: Some(abs_path.to_owned()), lineno: Some(42), ..Frame::default() }
}

#[test]
fn off_without_a_dsn_and_in_the_smoke_test() {
    let on = switch(true);
    assert!(options(None, None, on).is_none());
    assert!(options(Some("  "), None, on).is_none());
    assert!(options(Some("not a dsn"), None, on).is_none());
    assert!(init(true).is_none(), "never in the smoke test");
    // The build's DSN, a local one in its place, and blank as none.
    assert_eq!(dsn(None, None), None);
    assert_eq!(dsn(Some(""), None), None);
    assert_eq!(dsn(Some(" https://a@sentry.invalid/1 "), None).as_deref(), Some("https://a@sentry.invalid/1"));
    assert_eq!(dsn(Some("https://a@sentry.invalid/1"), Some("https://b@sentry.invalid/2")).as_deref(), Some("https://b@sentry.invalid/2"));
    assert_eq!(dsn(Some("https://a@sentry.invalid/1"), Some(" ")), None, "an empty local DSN turns a built one off");
    // The sources never hold a DSN: the build reads it from the repository variable.
    let source = include_str!("../error_reports.rs");
    assert!(source.contains("option_env!(\"SENTRY_DSN_DESKTOP\")"));
    assert!(!source.contains("ingest.sentry.io") && !source.contains("ingest.de.sentry.io"));
    let workflows = [include_str!("../../../../.github/workflows/desktop-mac.yml"), include_str!("../../../../.github/workflows/desktop-windows.yml")];
    for workflow in workflows {
        let builds = workflow.matches("uses: tauri-apps/tauri-action@").count();
        assert!(builds > 0);
        // Every build step: the unsigned one with none for EchoLedger Test (package.rs), the one that signs as it is.
        let unsigned = "SENTRY_DSN_DESKTOP: ${{ !startsWith(github.ref, 'refs/heads/ci/madad-') && vars.SENTRY_DSN_DESKTOP || '' }}";
        assert_eq!(workflow.matches(unsigned).count(), 1, "none in a test build");
        assert_eq!(workflow.matches("SENTRY_DSN_DESKTOP: ${{ vars.SENTRY_DSN_DESKTOP }}").count(), builds - 1, "every other build step");
        assert!(!workflow.contains("secrets.SENTRY_DSN_DESKTOP"), "a variable, not a secret");
    }
}

#[test]
fn settings_send_no_personal_data() {
    let options = options(Some(DSN), None, switch(true)).unwrap();
    assert!(!options.send_default_pii);
    assert_eq!(options.max_breadcrumbs, 0);
    assert!(!options.attach_stacktrace);
    assert!(!options.auto_session_tracking);
    assert!(matches!(options.traces_sampling_strategy, sentry::TracesSamplingStrategy::Disabled), "no tracing");
    assert_eq!(options.server_name.as_deref(), Some(SERVER_NAME), "the host name is never read");
    assert!(options.before_send.is_some());
    assert_eq!(options.release.as_deref(), Some(concat!("echoledger-desktop@", env!("CARGO_PKG_VERSION"))));
    let named = |environment: Option<&str>| self::options(Some(DSN), environment, switch(true)).unwrap().environment.unwrap().into_owned();
    assert_eq!(named(Some("staging")), "staging");
    assert_eq!(named(Some(" ")), named(None));
}

#[test]
fn clean_takes_home_folders_emails_and_addresses_out_of_paths() {
    let cases = [
        ("/Users/ali.khan/.cargo/registry/src/serde-1.0/src/de.rs", "~/.cargo/registry/src/serde-1.0/src/de.rs"),
        ("C:\\Users\\Ali Khan\\AppData\\Local\\EchoLedger\\echoledger.exe", "~\\AppData\\Local\\EchoLedger\\echoledger.exe"),
        ("c:/users/Sana Malik/Desktop/notes.txt", "~/Desktop/notes.txt"),
        ("\\\\?\\C:\\Users\\Bilal\\AppData\\Roaming\\x.json", "~\\AppData\\Roaming\\x.json"),
        ("/home/runner/work/echo-ledger/desktop/src-tauri/src/lib.rs", "~/work/echo-ledger/desktop/src-tauri/src/lib.rs"),
        ("could not open /Users/usman/Documents/call.wav for ali@example.com", "could not open ~/Documents/call.wav for [email]"),
        ("from 192.168.1.20 and fe80:0:0:0:1:2:3:4", "from [ip] and [ip]"),
        // The app's own folders called home, and Rust paths, stay as they are.
        ("desktop/src/v2/home/HomeV2.tsx", "desktop/src/v2/home/HomeV2.tsx"),
        ("desktop_lib::commands::mac_check_run::{{closure}}", "desktop_lib::commands::mac_check_run::{{closure}}"),
    ];
    for (path, cleaned) in cases {
        assert_eq!(clean(path), cleaned, "{path}");
    }
}

#[test]
fn a_report_keeps_no_person_text_host_or_device_name() {
    let kept = Arc::new(Kept::default());
    let hub = hub(&kept, switch(true));
    let mut event = Event { message: Some("Transcript: Ali said the clinic opens at 9".to_owned()), ..Event::default() };
    let trace = Stacktrace {
        frames: vec![
            frame("desktop_lib::recorder::save", "/Users/ali.khan/src/echoledger/desktop/src-tauri/src/recorder.rs"),
            frame("std::fs::write", "C:\\Users\\Ali Khan\\.rustup\\toolchains\\stable\\lib\\rustlib\\src\\rust\\library\\std\\src\\fs.rs"),
        ],
        ..Stacktrace::default()
    };
    let mut with_context = frame("desktop_lib::x", "/Users/ali.khan/x.rs");
    with_context.context_line = Some("let note = \"meeting with Dr Sana\";".to_owned());
    with_context.vars.insert("email".to_owned(), "sana@clinic.example".into());
    let mut threaded = trace.clone();
    threaded.frames.push(with_context);
    event.exception.values.push(Exception {
        ty: "panic".to_owned(),
        value: Some("could not save /Users/ali.khan/Documents/EchoLedger/Ali Khan - call with Dr Sana.wav: Hello Ali, your test results are ready".to_owned()),
        stacktrace: Some(trace),
        mechanism: Some(Mechanism { ty: "panic".to_owned(), description: Some("mechanism words for ali@example.com".to_owned()), ..Mechanism::default() }),
        ..Exception::default()
    });
    event.threads.values.push(Thread { name: Some("worker of ali@example.com".to_owned()), stacktrace: Some(threaded), ..Thread::default() });
    event.user = Some(User { email: Some("ali.khan@example.com".to_owned()), ip_address: "203.0.113.7".parse().ok(), ..User::default() });
    event.request = Some(Request { url: "https://echoledger.app/s/token-secret?sig=query-secret".parse().ok(), data: Some("request body words".to_owned()), ..Request::default() });
    event.server_name = Some(Cow::Borrowed("Alis-MacBook-Pro.local"));
    event.breadcrumbs.values.push(Breadcrumb { message: Some("breadcrumb words".to_owned()), ..Breadcrumb::default() });
    event.extra.insert("transcript".to_owned(), "extra words".into());
    event.tags.insert("window_title".to_owned(), "Zoom Meeting with Sana".to_owned());
    event.tags.insert("window".to_owned(), "Ali's window".to_owned());
    let os = OsContext { name: Some("macOS".to_owned()), version: Some("15.2".to_owned()), kernel_version: Some("Darwin Kernel on Alis-MacBook-Pro".to_owned()), ..OsContext::default() };
    event.contexts.insert("os".to_owned(), Context::Os(Box::new(os)));
    let device = DeviceContext { name: Some("Ali's MacBook Pro".to_owned()), model: Some("Mac15,3".to_owned()), arch: Some("aarch64".to_owned()), timezone: Some("Asia/Karachi".to_owned()), ..DeviceContext::default() };
    event.contexts.insert("device".to_owned(), Context::Device(Box::new(device)));
    let mut app = Map::new();
    app.insert("device_name".to_owned(), "Ali's MacBook Pro".into());
    event.contexts.insert("app_extra".to_owned(), Context::Other(app));

    hub.capture_event(event);

    let events = kept.events();
    assert_eq!(events.len(), 1);
    let sent = &events[0];
    let secrets = [
        "ali.khan", "Ali Khan", "Ali said", "Hello Ali", "Dr Sana", "test results", "ali@example.com", "sana@clinic", "203.0.113.7", "token-secret", "query-secret",
        "request body", "MacBook", "breadcrumb words", "extra words", "Zoom Meeting", "Ali's window", "Asia/Karachi", "Darwin Kernel", "mechanism words",
    ];
    for secret in secrets {
        assert!(!sent.contains(secret), "{secret} was sent: {sent}");
    }
    // What helps: the kind, the places in the code (home folders as ~), the OS, the chip and the model.
    for kept in ["\"type\":\"panic\"", "desktop_lib::recorder::save", "~/src/echoledger/desktop/src-tauri/src/recorder.rs", "~\\\\.rustup", "\"version\":\"15.2\"", "aarch64", "Mac15,3"] {
        assert!(sent.contains(kept), "{kept} is missing: {sent}");
    }
}

/// The marker in the test's panic: the hook keeps only that one, and passes any other test's panic on.
const PANIC_WORDS: &str = "panic words: Hello Ali, your appointment is at 5";

#[test]
fn a_panic_is_sent_without_its_text() {
    let kept = Arc::new(Kept::default());
    let hub = hub(&kept, switch(true));
    let caught = Arc::new(Mutex::new(None));
    type Hook = Box<dyn Fn(&PanicHookInfo<'_>) + Send + Sync + 'static>;
    let previous: Arc<Hook> = Arc::new(std::panic::take_hook());
    let (into, others) = (caught.clone(), previous.clone());
    std::panic::set_hook(Box::new(move |info| {
        let ours = info.payload().downcast_ref::<String>().is_some_and(|text| text.contains(PANIC_WORDS));
        if ours {
            *into.lock().unwrap() = Some(sentry::integrations::panic::PanicIntegration::new().event_from_panic_info(info));
        } else {
            others(info);
        }
    }));
    // `expect` on an error that carries data: the panic's text quotes it.
    let failed: Result<(), String> = Err(PANIC_WORDS.to_owned());
    let _ = std::panic::catch_unwind(|| failed.clone().expect("saving the note"));
    std::panic::set_hook(Box::new(move |info| previous(info)));

    let event = caught.lock().unwrap().take().expect("the panic was seen");
    assert!(event.exception.values[0].value.as_deref().unwrap_or_default().contains("Hello Ali"));
    hub.capture_event(event);

    let events = kept.events();
    assert_eq!(events.len(), 1);
    assert!(!events[0].contains("Hello Ali") && !events[0].contains("saving the note"), "{}", events[0]);
    assert!(events[0].contains("\"type\":\"panic\""));
}

#[test]
fn nothing_is_sent_while_the_switch_is_off() {
    let kept = Arc::new(Kept::default());
    let allowed = switch(false);
    let hub = hub(&kept, allowed);
    let error = WindowError { kind: "error".into(), name: "TypeError".into(), stack: String::new(), window: "main".into() };
    hub.capture_event(window_event(&error).unwrap());
    hub.capture_event(Event { level: Level::Error, ..Event::default() });
    assert!(kept.events().is_empty(), "off: nothing goes");

    allowed.store(true, Ordering::SeqCst);
    hub.capture_event(window_event(&error).unwrap());
    assert_eq!(kept.events().len(), 1, "on again: the next one goes");

    // The app's own switch is off until the settings are read, and a window's error is not even made into a report
    // while it is off or without a DSN.
    let source = include_str!("../error_reports.rs");
    assert!(source.contains("static ALLOWED: AtomicBool = AtomicBool::new(false);"));
    assert!(source.contains("if !allowed() || sentry::Hub::current().client().is_none() {\n        return;\n    }"));
}

/// A WebView2 (V8) stack: the message's lines hold a transcript and an email, one frame comes from a `data:` address,
/// one from another site, and one address has a query.
const V8_STACK: &str = "TypeError: Cannot read properties of undefined (reading 'Hello Ali, see you at 5')\n    for ali@example.com:1:2\n    at renderLine (https://tauri.localhost/assets/index-Bf3k.js:12:3456)\n    at async Promise.all (index 0)\n    at Array.map (<anonymous>)\n    at evil (data:text/javascript,alert('Ali'):1:1)\n    at https://cdn.example.com/x.js?user=ali:3:4\n    at Object.<anonymous> (https://tauri.localhost/assets/vendor-9Qz.js?v=2:1:99)";

/// A Mac's (WebKit) stack: no message line, names before the @.
const WEBKIT_STACK: &str = "renderLine@tauri://localhost/assets/index-Bf3k.js:12:3456\nmap@[native code]\n@tauri://localhost/assets/index-Bf3k.js:20:7\nglobal code@tauri://localhost/assets/main.js:1:1\nHello Ali see you at 5@https://evil.example/x.js:1:1";

#[test]
fn a_window_error_sends_its_kind_name_and_places_in_the_app_only() {
    let error = WindowError { kind: "error".into(), name: "TypeError".into(), stack: V8_STACK.into(), window: "pill".into() };
    let event = window_event(&error).unwrap();
    let frames = &event.exception.values[0].stacktrace.as_ref().unwrap().frames;
    let places: Vec<_> = frames.iter().map(|f| (f.function.as_deref(), f.abs_path.as_deref(), f.lineno)).collect();
    // Oldest first; the data: and other site's frames are gone, the query too; `async Promise.all (index 0)` is no frame.
    assert_eq!(places, [(Some("Object.<anonymous>"), Some("https://tauri.localhost/assets/vendor-9Qz.js"), Some(1)), (Some("Array.map"), None, None), (Some("renderLine"), Some("https://tauri.localhost/assets/index-Bf3k.js"), Some(12))]);
    assert_eq!(frames[2].filename.as_deref(), Some("/assets/index-Bf3k.js"));
    assert_eq!(event.message.as_deref(), Some("A window's script failed"));
    assert_eq!(event.tags.get("window").map(String::as_str), Some("pill"));

    let kept = Arc::new(Kept::default());
    hub(&kept, switch(true)).capture_event(event);
    let sent = &kept.events()[0];
    for secret in ["Hello Ali", "ali@example.com", "Cannot read", "alert(", "cdn.example.com", "user=ali", "v=2"] {
        assert!(!sent.contains(secret), "{secret} was sent: {sent}");
    }
    assert!(sent.contains("\"type\":\"TypeError\"") && sent.contains("A window's script failed") && sent.contains("\"window\":\"pill\""), "{sent}");

    let mac = WindowError { kind: "rejection".into(), name: "Error".into(), stack: WEBKIT_STACK.into(), window: "main".into() };
    let event = window_event(&mac).unwrap();
    let frames = &event.exception.values[0].stacktrace.as_ref().unwrap().frames;
    let names: Vec<_> = frames.iter().map(|f| f.function.as_deref()).collect();
    assert_eq!(names, [Some("global code"), None, Some("map"), Some("renderLine")]);
    assert!(frames.iter().all(|f| f.abs_path.as_deref().is_none_or(|a| a.starts_with("tauri://localhost/assets/"))));
}

#[test]
fn a_window_error_of_another_kind_name_or_window_is_left_out_or_named_plainly() {
    let error = |kind: &str, name: &str, window: &str| WindowError { kind: kind.into(), name: name.into(), stack: String::new(), window: window.into() };
    assert!(window_event(&error("console", "Error", "main")).is_none(), "only the three kinds");
    let event = window_event(&error("render", "Ali Khan's error: see /Users/ali", "Zoom Meeting")).unwrap();
    assert_eq!(event.exception.values[0].ty, "Error");
    assert!(event.exception.values[0].stacktrace.is_none(), "no frames, no empty stack");
    assert_eq!(event.tags.get("window").map(String::as_str), Some("other"));
    assert_eq!(event.message.as_deref(), Some("A window could not draw"));
    assert_eq!(error_name("DOMException"), "DOMException");
    assert_eq!(error_name(""), "Error");
    // A frame line too long to be one is not read.
    assert!(frame_of(&format!("at f (https://tauri.localhost/assets/{}.js:1:1)", "a".repeat(700))).is_none());
}

#[test]
fn a_window_that_fails_in_a_loop_sends_each_error_once_and_at_most_the_limit() {
    let mut sent = Sent::default();
    let error = |line: u32| WindowError { kind: "error".into(), name: "TypeError".into(), stack: format!("at f (https://tauri.localhost/assets/a.js:{line}:1)"), window: "main".into() };
    let first = window_event(&error(1)).unwrap();
    assert!(sent.admit(&first));
    assert!(!sent.admit(&first), "the same error again");
    let other_window = window_event(&WindowError { window: "pill".into(), ..error(1) }).unwrap();
    assert!(sent.admit(&other_window), "the same error in another window");
    let admitted = (2..100).filter(|line| sent.admit(&window_event(&error(*line)).unwrap())).count();
    assert_eq!(admitted, MOST_PER_RUN - 2);
}

#[test]
fn the_app_starts_reports_follows_the_switch_and_sends_what_is_queued_when_it_quits() {
    let lib = include_str!("../lib.rs");
    let run = &lib[lib.find("pub fn run() {").unwrap()..];
    let started = run.find("let _reports = error_reports::init(smoke_dir.is_some());").expect("started in run, never in the smoke test");
    assert!(started < run.find("let mut builder = tauri::Builder::default();").unwrap(), "before anything can panic in the app");
    let load = &lib[lib.find("fn load(data_dir: PathBuf, keychain: Option<&str>) -> Self {").unwrap()..];
    assert!(load[..load.find("token_store").unwrap()].contains("error_reports::set_allowed(settings.error_reports);"));
    let update = &lib[lib.find("pub fn update_settings(").unwrap()..];
    assert!(update[..update.find("guard.save(").unwrap()].contains("error_reports::set_allowed(guard.error_reports);"), "every change, from any page or an import");
    let exit = &lib[lib.find("if let RunEvent::Exit = &event {").unwrap()..];
    assert!(exit[..exit.find('}').unwrap()].contains("error_reports::flush();"));
    assert!(crate::settings::Settings::default().error_reports, "on by default");
}
