//! EchoLedger installed from a package: the Microsoft Store's MSIX on Windows (windows/msix/AppxManifest.xml). Windows
//! gives a package an identity and keeps what its manifest declares, while what the app writes in the registry at run
//! time stays inside the package, unseen by Explorer and by the login. So in a package:
//! - start at login is the manifest's StartupTask ([`STARTUP_TASK`]), not the autostart plugin's Run value;
//! - Open with, "Transcribe with EchoLedger" and echoledger:// links are the manifest's (the installed app writes them at
//!   start: `taskbar::register`, which a package never reaches, having no uninstall.exe beside it);
//! - the Store updates the app, so EchoLedger's own updater never runs (`updates::runs`).
//!
//! Outside a package (the installer's EchoLedger, a Mac, a development build) everything stays as it was.

use std::sync::atomic::AtomicBool;

use tauri::{AppHandle, Runtime};

/// Whether this is EchoLedger Test, a test build that is an app of its own beside EchoLedger (docs/DESKTOP_TEST_BUILDS.md):
/// as it was built (build.rs), always false in EchoLedger. tauri.test.conf.json gives it its name, its identifier and
/// its program's file, and most things follow from those: the data folder, the keychain items, the one running copy,
/// start at login, the installer's folder and entry. What does not follow asks here:
/// - its links have a scheme of their own (deep_link.rs), so signing in in the browser, which the server ends with
///   EchoLedger's link, is not offered (account.rs);
/// - it never updates itself, or it would become EchoLedger (updates.rs);
/// - Open with and "Transcribe with EchoLedger" on Windows stay EchoLedger's (taskbar.rs).
pub const TEST_APP: bool = match option_env!("ECHOLEDGER_TEST_APP") {
    Some(built) => matches!(built.as_bytes(), [b'1']),
    None => false,
};

// The library's test program on Windows gets the app's own resource file (build.rs), so its manifest too: without it
// Windows gives the program the old Common Controls, which lack functions Tauri calls by name, and it never starts. In a
// test build only: the app has the file from Tauri.
#[cfg(all(test, windows, target_env = "msvc"))]
#[link(name = "resource", kind = "dylib")]
unsafe extern "system" {}

/// Each Windows call of the StartupTask said on the error stream before it is made, in the package check only
/// (package_check.rs), so a call that ends the process is the last one said.
pub static TRACE: AtomicBool = AtomicBool::new(false);

#[cfg(windows)]
fn trace(step: &str) {
    if TRACE.load(std::sync::atomic::Ordering::Relaxed) {
        eprintln!("[echoledger] package check: step {step}");
    }
}

/// The manifest's StartupTask (its `TaskId`).
pub const STARTUP_TASK: &str = "EchoLedgerStartup";

/// How start at login is kept.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum LoginStart {
    /// The autostart plugin's value under the user's Run key (with `--autostart`), as the installer's app has.
    RunValue,
    /// The package's StartupTask, which Windows starts with no argument.
    StartupTask,
}

/// How start at login is kept (pure): the StartupTask in a package, the Run value outside one.
pub fn login_start(packaged: bool) -> LoginStart {
    if packaged { LoginStart::StartupTask } else { LoginStart::RunValue }
}

/// Whether this process runs from a package (read once). Never on a Mac.
pub fn packaged() -> bool {
    #[cfg(windows)]
    {
        static PACKAGED: std::sync::OnceLock<bool> = std::sync::OnceLock::new();
        *PACKAGED.get_or_init(win::packaged)
    }
    #[cfg(not(windows))]
    false
}

/// The package's family name, as Windows knows it (none outside a package).
pub fn family_name() -> Option<String> {
    #[cfg(windows)]
    return win::family_name();
    #[cfg(not(windows))]
    None
}

/// Turns start at login on or off where this EchoLedger keeps it ([`login_start`]); true when it is on afterwards.
/// A StartupTask the person turned off in Windows' Settings stays off: only they can turn it on again there.
pub fn set_start_at_login<R: Runtime>(app: &AppHandle<R>, on: bool) -> Result<bool, String> {
    match login_start(packaged()) {
        LoginStart::RunValue => {
            use tauri_plugin_autostart::ManagerExt;
            let manager = app.autolaunch();
            if on { manager.enable() } else { manager.disable() }.map_err(|e| e.to_string())?;
            manager.is_enabled().map_err(|e| e.to_string())
        }
        LoginStart::StartupTask => {
            #[cfg(windows)]
            return win::set_startup_task(app, on);
            #[cfg(not(windows))]
            Err("Start at login from a package is a Windows thing.".into())
        }
    }
}

/// Whether the StartupTask is on now (a package only; none outside one, or when Windows can't say).
pub fn startup_task_on() -> Option<bool> {
    #[cfg(windows)]
    if packaged() {
        return win::on_mta(win::startup_task_on).ok();
    }
    None
}

/// Whether Windows started this run at login. Outside a package the Run value says `--autostart`; a package's
/// StartupTask starts the app with no argument, so its activation says it.
pub fn started_at_login(args: &[String]) -> bool {
    args.iter().any(|a| a == "--autostart") || started_by_package_at_login()
}

/// A package's StartupTask started this run (Windows, in a package only).
#[cfg(windows)]
fn started_by_package_at_login() -> bool {
    packaged() && win::on_mta(|| Ok(win::activated_at_login())).unwrap_or(false)
}

#[cfg(not(windows))]
fn started_by_package_at_login() -> bool {
    false
}

#[cfg(windows)]
mod win {
    use windows::ApplicationModel::{StartupTask, StartupTaskState};
    use windows::Win32::Foundation::{ERROR_INSUFFICIENT_BUFFER, ERROR_SUCCESS};
    use windows::Win32::Storage::Packaging::Appx::GetCurrentPackageFamilyName;
    use windows::core::{HSTRING, PWSTR};

    /// A process with no package gets APPMODEL_ERROR_NO_PACKAGE; one with a package is asked for a longer buffer.
    pub fn packaged() -> bool {
        let mut length = 0u32;
        // SAFETY: asks only for the name's length (no buffer).
        unsafe { GetCurrentPackageFamilyName(&mut length, None) == ERROR_INSUFFICIENT_BUFFER }
    }

    pub fn family_name() -> Option<String> {
        let mut length = 0u32;
        // SAFETY: as in `packaged`, then into a buffer of the length Windows said, which outlives the call.
        unsafe {
            if GetCurrentPackageFamilyName(&mut length, None) != ERROR_INSUFFICIENT_BUFFER || length == 0 {
                return None;
            }
            let mut name = vec![0u16; length as usize];
            if GetCurrentPackageFamilyName(&mut length, Some(PWSTR(name.as_mut_ptr()))) != ERROR_SUCCESS {
                return None;
            }
            Some(String::from_utf16_lossy(&name[..(length as usize).saturating_sub(1)]))
        }
    }

    /// Runs `f` on a thread of its own in the multithreaded apartment and waits for it: the Windows Runtime calls below
    /// block on their answers, which must never happen on the main thread's single-threaded one. The apartment is kept
    /// for the whole run ([`keep_mta`]): what Windows hands back there (the StartupTask) is used after the thread ended.
    pub fn on_mta<T: Send + 'static>(f: impl FnOnce() -> Result<T, String> + Send + 'static) -> Result<T, String> {
        keep_mta();
        std::thread::Builder::new()
            .name("el-package".into())
            .spawn(move || {
                use windows::Win32::System::Com::{COINIT_MULTITHREADED, CoInitializeEx};
                // SAFETY: this thread's own apartment, entered once; a thread that ends leaves it.
                let entered = unsafe { CoInitializeEx(None, COINIT_MULTITHREADED) };
                super::trace(&format!("multithreaded apartment: {entered:?}"));
                f()
            })
            .map_err(|e| e.to_string())?
            .join()
            .map_err(|_| "The start at login check stopped.".to_string())?
    }

    /// Keeps the multithreaded apartment for the rest of the run, once, even with no thread in it. Without it the
    /// apartment ended with [`on_mta`]'s thread, taking the StartupTask Windows had handed back there with it, and the
    /// next call on the task ended the process (an access violation at `State`, CI run 51427179928).
    fn keep_mta() {
        static KEPT: std::sync::Once = std::sync::Once::new();
        KEPT.call_once(|| {
            // SAFETY: no arguments; the usage it takes is never given back, so the apartment lasts as long as the process.
            let kept = unsafe { windows::Win32::System::Com::CoIncrementMTAUsage() };
            super::trace(&format!("multithreaded apartment kept: {}", if kept.is_ok() { "yes" } else { "no" }));
        });
    }

    fn task() -> Result<StartupTask, String> {
        super::trace("StartupTask::GetAsync");
        let op = StartupTask::GetAsync(&HSTRING::from(super::STARTUP_TASK)).map_err(|e| e.message())?;
        super::trace("GetAsync join");
        let task = op.join().map_err(|e| e.message());
        super::trace(&format!("GetAsync answered: {}", if task.is_ok() { "a task" } else { "an error" }));
        task
    }

    pub fn is_on(state: StartupTaskState) -> bool {
        state == StartupTaskState::Enabled || state == StartupTaskState::EnabledByPolicy
    }

    pub fn startup_task_on() -> Result<bool, String> {
        task()?.State().map(is_on).map_err(|e| e.message())
    }

    /// How long Windows may take to answer turning the StartupTask on.
    pub const ENABLE_WAIT: std::time::Duration = std::time::Duration::from_secs(20);

    /// The StartupTask on or off; Windows' answer. The task is found on a thread of the multithreaded apartment (kept,
    /// [`keep_mta`]); turning it on is asked on the UI thread, as Microsoft's sample does, and never waited for there: its
    /// answer comes to whichever thread asked (the setting's command runs on the UI thread itself).
    pub fn set_startup_task<R: tauri::Runtime>(app: &tauri::AppHandle<R>, on: bool) -> Result<bool, String> {
        let task = on_mta(task)?;
        super::trace("State");
        let state = task.State().map_err(|e| e.message())?;
        super::trace(&format!("State: {}", state.0));
        if on == is_on(state) {
            return Ok(on);
        }
        if !on {
            super::trace("Disable");
            task.Disable().map_err(|e| e.message())?;
            return task.State().map(is_on).map_err(|e| e.message());
        }
        let (tx, rx) = std::sync::mpsc::channel();
        app.run_on_main_thread(move || {
            // Off by the person (or by policy): Windows answers with that and asks nothing.
            let answered = tx.clone();
            super::trace("RequestEnableAsync on the UI thread");
            let asked = task.RequestEnableAsync().and_then(|op| op.when(move |state| {
                super::trace("RequestEnableAsync answered");
                let _ = answered.send(state.map(is_on).map_err(|e| e.message()));
            }));
            if let Err(e) = asked {
                let _ = tx.send(Err(e.message()));
            }
        })
        .map_err(|e| e.to_string())?;
        rx.recv_timeout(ENABLE_WAIT).map_err(|_| format!("Windows did not answer within {} s.", ENABLE_WAIT.as_secs()))?
    }

    pub fn activated_at_login() -> bool {
        use windows::ApplicationModel::Activation::ActivationKind;
        windows::ApplicationModel::AppInstance::GetActivatedEventArgs().and_then(|args| args.Kind()).is_ok_and(|kind| kind == ActivationKind::StartupTask)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn code(path: &str) -> String {
        std::fs::read_to_string(std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join(path)).unwrap_or_else(|e| panic!("{path}: {e}"))
    }

    fn body<'a>(text: &'a str, head: &str) -> &'a str {
        let from = &text[text.find(head).unwrap_or_else(|| panic!("{head} not found"))..];
        &from[..from.find("\n}\n").unwrap_or(from.len())]
    }

    #[test]
    fn outside_a_package_start_at_login_stays_the_run_value_and_in_one_it_is_the_startup_task() {
        assert_eq!(login_start(false), LoginStart::RunValue, "the installer's app: as before");
        assert_eq!(login_start(true), LoginStart::StartupTask);
        if !cfg!(windows) {
            assert!(!packaged(), "a Mac is never a package");
            assert_eq!(family_name(), None);
        }
        // The setting goes through here, and the Run value keeps the plugin's `--autostart` launch.
        let commands = code("src/commands.rs");
        let update = body(&commands, "pub fn update_settings(");
        assert!(update.contains("crate::package::set_start_at_login(&app, enable)"), "{update}");
        assert!(!update.contains("app.autolaunch()"), "only package.rs picks the way");
        assert!(update.contains("Ok(now) if now != enable && crate::package::packaged() => {"), "outside a package the setting stays as asked, as before");
        let package = code("src/package.rs");
        let set = body(&package, "pub fn set_start_at_login<");
        assert!(set.contains("LoginStart::RunValue => {") && set.contains("app.autolaunch()"));
        // The task is found on a thread of the multithreaded apartment and used after that thread ended: the apartment is
        // kept for the whole run first, once, and never let go (without it the next call on the task, `State`, ended the
        // process in CI's package check, run 51427179928).
        let on_mta = body(&package, "pub fn on_mta<");
        assert!(on_mta.find("keep_mta();").expect("kept first") < on_mta.find("std::thread::Builder::new()").unwrap(), "{on_mta}");
        let kept = body(&package, "fn keep_mta(");
        assert!(kept.contains("static KEPT: std::sync::Once") && kept.contains("CoIncrementMTAUsage()"), "{kept}");
        assert!(!package.contains(&["CoDecrement", "MTAUsage"].concat()), "never let go");
        // Turning the StartupTask on is asked on the UI thread only, as Microsoft's sample does, never waited for there,
        // and the check asks it from the UI thread as the setting's command does.
        let enable = body(&package, "pub fn set_startup_task<");
        let main = enable.find("app.run_on_main_thread(move || {").expect("asked on the UI thread");
        assert!(main < enable.find("task.RequestEnableAsync()").unwrap(), "{enable}");
        assert!(enable.contains("op.when(") && !enable.contains("RequestEnableAsync().and_then(|op| op.join())"), "{enable}");
        let check = code("src/package_check.rs");
        let asked = body(&check, "fn start_at_login(");
        assert!(asked.find("app.run_on_main_thread(").unwrap() < asked.find("crate::package::set_start_at_login(&handle, on)").unwrap());
        let lib = code("src/lib.rs");
        assert!(lib.contains(".plugin(tauri_plugin_autostart::init(MacosLauncher::LaunchAgent, Some(vec![\"--autostart\"])))"));
        assert!(lib.contains("let autostart = package::started_at_login(&std::env::args().collect::<Vec<_>>());"));
    }

    #[test]
    fn a_start_with_autostart_is_a_start_at_login_and_any_other_is_not_outside_a_package() {
        let args = |list: &[&str]| list.iter().map(|a| a.to_string()).collect::<Vec<_>>();
        assert!(started_at_login(&args(&["EchoLedger.exe", "--autostart"])));
        if !packaged() {
            assert!(!started_at_login(&args(&["EchoLedger.exe"])));
            assert!(!started_at_login(&args(&["EchoLedger.exe", "echoledger://open?link=x"])));
        }
    }

    /// The manifest declares what the app counts on in a package: these names are the code's own.
    #[test]
    fn the_manifest_declares_what_the_app_counts_on() {
        let manifest = code("windows/msix/AppxManifest.xml");
        assert!(manifest.contains(&format!("TaskId=\"{STARTUP_TASK}\"")), "the StartupTask");
        assert!(manifest.contains(&format!("<uap3:Protocol Name=\"{}\" Parameters=\"&quot;%1&quot;\" />", crate::deep_link::SCHEME)), "links reach the app as its argument");
        for ext in crate::files::IMPORT_EXTENSIONS {
            assert!(manifest.contains(&format!("<uap:FileType>.{ext}</uap:FileType>")), "Open with and the right-click verb for .{ext}");
        }
        assert!(manifest.contains("<uap3:FileTypeAssociation Name=\"audio\" Parameters=\"&quot;%1&quot;\">"), "a file opened hands its path over as Open with does");
        assert!(manifest.contains(&format!(">{}</uap3:Verb>", crate::taskbar::TRANSCRIBE_WORDS)), "the right-click verb's words");
        assert!(manifest.contains("<rescap:Capability Name=\"runFullTrust\" />"));
        assert!(manifest.contains("<DeviceCapability Name=\"microphone\" />"));
        assert!(manifest.contains("<desktop:ExecutionAlias Alias=\"EchoLedger.exe\" />"), "the runner starts the packaged app with arguments");
        assert!(manifest.contains("Executable=\"EchoLedger.exe\" EntryPoint=\"Windows.FullTrustApplication\""));
        // Every namespace used is declared and ignorable, and the newest Windows it was tested on is Server 2025's.
        for (prefix, uri) in [
            ("uap", "http://schemas.microsoft.com/appx/manifest/uap/windows10"),
            ("uap2", "http://schemas.microsoft.com/appx/manifest/uap/windows10/2"),
            ("uap3", "http://schemas.microsoft.com/appx/manifest/uap/windows10/3"),
            ("desktop", "http://schemas.microsoft.com/appx/manifest/desktop/windows10"),
            ("rescap", "http://schemas.microsoft.com/appx/manifest/foundation/windows10/restrictedcapabilities"),
        ] {
            assert!(manifest.contains(&format!("xmlns:{prefix}=\"{uri}\"")), "{prefix} declared");
        }
        let ignorable = manifest.split("IgnorableNamespaces=\"").nth(1).and_then(|rest| rest.split('"').next()).unwrap_or_default();
        assert_eq!(ignorable.split_whitespace().collect::<Vec<_>>(), ["uap", "uap2", "uap3", "desktop", "rescap"]);
        assert!(manifest.contains("MinVersion=\"10.0.17763.0\" MaxVersionTested=\"10.0.26100.0\""));
        // CI's pack checks the manifest against the schema (no /nv), so a mistake fails the build with makeappx's words.
        let pack = code("../scripts/make-msix.ps1");
        let line = pack.lines().find(|l| l.contains("& $makeappx pack")).expect("the pack line");
        assert!(line.contains("pack /o /d") && !line.to_lowercase().contains("/nv"), "{line}");
    }
}
