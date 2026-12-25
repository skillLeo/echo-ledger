//! EchoLedger's own processes are never a call. Core Audio lists every process that uses the microphone or plays sound,
//! and some of them are EchoLedger's: its main process, its helpers (bundle ids under `com.echoledger`), processes it
//! started, and the processes macOS runs on its behalf (its web view's GPU, content and network processes, named
//! `com.apple.WebKit.*` and started by the system, so only "responsible for" ties them to EchoLedger). Its own sounds or
//! a microphone check in a window would otherwise look like an app holding the microphone and playing sound. Pure;
//! audio/platform/macos.rs reads the facts.

use super::classify::app_bundle_id;
use super::decide::TreeAudio;
use super::PROTECTED;

/// The bundle id of EchoLedger and the prefix of its helpers'.
pub const OWN_BUNDLE: &str = "com.echoledger";

/// The program files of EchoLedger and of EchoLedger Test on Windows (tauri.test.conf.json `mainBinaryName`).
const OWN_PROGRAMS: [&str; 2] = ["echoledger-desktop.exe", "echoledger-test.exe"];

/// Whether a program on Windows is EchoLedger or EchoLedger Test (pure), by its file's name: when both run, neither takes
/// the other's microphone for a call, as on a Mac, where [`OWN_BUNDLE`] covers both.
pub fn is_own_program(image: &str) -> bool {
    OWN_PROGRAMS.iter().any(|own| image.trim().eq_ignore_ascii_case(own))
}

/// One process Core Audio lists, as call detection reads it.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct AudioUse {
    pub pid: u32,
    /// Its bundle id; empty when Core Audio has none for it.
    pub bundle: String,
    /// It runs audio input (holds a microphone).
    pub input: bool,
    /// It runs audio output (plays sound).
    pub output: bool,
}

/// Whether a process is EchoLedger's own (pure): this process (`own_pid`), a bundle id of EchoLedger's, a process macOS
/// says EchoLedger is responsible for (`responsible`), or one started by EchoLedger (`ancestors`, its parent first).
pub fn is_own(pid: u32, bundle: &str, own_pid: u32, responsible: Option<u32>, ancestors: &[u32]) -> bool {
    let bundle = bundle.trim().to_ascii_lowercase();
    pid == own_pid
        || bundle == OWN_BUNDLE
        || bundle.strip_prefix(OWN_BUNDLE).is_some_and(|rest| rest.starts_with('.'))
        || responsible == Some(own_pid)
        || ancestors.contains(&own_pid)
}

/// The applications holding a microphone (pure), from the processes Core Audio lists that are not EchoLedger's own
/// (`own`): each process with its helpers, grouped by bundle id (`com.google.Chrome.helper` with `com.google.Chrome`),
/// with whether any of them plays sound. Ordered by root pid.
pub fn trees(processes: &[AudioUse], own: impl Fn(&AudioUse) -> bool) -> Vec<TreeAudio> {
    let others: Vec<&AudioUse> = processes.iter().filter(|p| !own(p)).collect();
    let key = |p: &AudioUse| if p.bundle.is_empty() { format!("pid:{}", p.pid) } else { app_bundle_id(&p.bundle).to_ascii_lowercase() };
    let mut grouped: Vec<(String, TreeAudio)> = Vec::new();
    for p in others.iter().filter(|p| p.input) {
        let k = key(p);
        match grouped.iter_mut().find(|(group, _)| *group == k) {
            Some((_, tree)) => tree.root_pid = tree.root_pid.min(p.pid),
            None => {
                let name = if p.bundle.is_empty() { PROTECTED.to_string() } else { app_bundle_id(&p.bundle).to_string() };
                grouped.push((k, TreeAudio { root_pid: p.pid, name, pfn: None, capture_active: true, render_active: false, titles: Vec::new(), urls: Vec::new(), test_page: false }));
            }
        }
    }
    for p in others.iter().filter(|p| p.output) {
        let k = key(p);
        if let Some((_, tree)) = grouped.iter_mut().find(|(group, _)| *group == k) {
            tree.render_active = true;
        }
    }
    let mut out: Vec<TreeAudio> = grouped.into_iter().map(|(_, t)| t).collect();
    out.sort_by_key(|t| t.root_pid);
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::detect::decide::{Verdict, decide};

    const OWN: u32 = 63_870;

    fn used(pid: u32, bundle: &str, input: bool, output: bool) -> AudioUse {
        AudioUse { pid, bundle: bundle.into(), input, output }
    }

    #[test]
    fn echoledger_and_a_test_build_beside_it_are_never_each_others_call() {
        // Windows, by the program's file name.
        assert!(["echoledger-desktop.exe", "EchoLedger-Desktop.EXE", "echoledger-test.exe"].iter().all(|own| is_own_program(own)));
        assert!(!["", "chrome.exe", "echoledger.exe.zoom.exe", "my-echoledger-test.exe"].iter().any(|other| is_own_program(other)));
        let test: serde_json::Value = serde_json::from_str(include_str!("../../tauri.test.conf.json")).unwrap();
        assert!(is_own_program(&format!("{}.exe", test["mainBinaryName"].as_str().unwrap())));
        assert!(is_own_program(&format!("{}.exe", env!("CARGO_PKG_NAME"))));
        // A Mac, by the bundle id.
        for identifier in ["com.echoledger.desktop", "com.echoledger.desktop.test"] {
            assert!(is_own(1, identifier, OWN, None, &[]), "{identifier}");
        }
    }

    #[test]
    fn echoledger_its_helpers_its_web_view_and_what_it_started_are_its_own() {
        assert!(is_own(OWN, "", OWN, None, &[]), "this process");
        assert!(is_own(5, "com.echoledger.desktop", OWN, None, &[]), "its bundle id, whoever started it");
        assert!(is_own(5, "com.echoledger.desktop.helper", OWN, None, &[]));
        assert!(is_own(5, "COM.EchoLedger", OWN, None, &[]));
        // Its web view's GPU process: started by the system (parent launchd), EchoLedger responsible for it.
        assert!(is_own(64_057, "com.apple.WebKit.GPU", OWN, Some(OWN), &[1]));
        assert!(is_own(64_100, "", OWN, Some(77), &[OWN, 1]), "a process it started");
        assert!(is_own(64_101, "", OWN, Some(77), &[64_100, OWN, 1]), "and that one's children");
        // Another app's are not, nor Safari's web view, nor a lookalike name.
        assert!(!is_own(25_748, "net.whatsapp.WhatsApp", OWN, Some(25_748), &[1]));
        assert!(!is_own(70_000, "com.apple.WebKit.GPU", OWN, Some(69_000), &[1]));
        assert!(!is_own(5, "com.echoledgerx.app", OWN, None, &[1]));
        assert!(!is_own(5, "", OWN, None, &[]), "unknown is not ours");
    }

    #[test]
    fn echoledger_s_own_web_view_playing_and_using_the_microphone_is_never_a_call_or_a_record_chip() {
        // A sound in a window and a microphone check: EchoLedger's web view holds the microphone and plays sound.
        let listed = [used(OWN, "com.echoledger.desktop", true, true), used(64_057, "com.apple.WebKit.GPU", true, true), used(25_748, "net.whatsapp.WhatsApp", false, false)];
        let own = |p: &AudioUse| is_own(p.pid, &p.bundle, OWN, (p.pid == 64_057).then_some(OWN), &[]);
        let seen = trees(&listed, own);
        assert!(seen.is_empty(), "nothing holds the microphone but EchoLedger: {seen:?}");
        // Without the rule its web view would be an unknown app with both signals: the "Record?" chip after 3 s.
        let unfiltered = trees(&listed, |p| p.pid == OWN);
        assert_eq!(unfiltered.len(), 1);
        assert_eq!(decide(&unfiltered[0], &[], true, true), Verdict::Ask);
    }

    #[test]
    fn a_real_call_beside_echoledger_s_own_sound_is_still_seen() {
        let listed = [
            used(64_057, "com.apple.WebKit.GPU", true, true),
            used(25_748, "net.whatsapp.WhatsApp", true, false),
            used(25_800, "net.whatsapp.WhatsApp.helper", false, true),
            used(70_000, "com.apple.WebKit.GPU", false, false),
        ];
        let seen = trees(&listed, |p| p.pid == 64_057);
        assert_eq!(seen.len(), 1);
        assert_eq!((seen[0].root_pid, seen[0].name.as_str(), seen[0].render_active), (25_748, "net.whatsapp.WhatsApp", true));
        // EchoLedger's sound is never another app's: an own process that plays doesn't make a call two-way.
        let silent_call = [used(25_748, "net.whatsapp.WhatsApp", true, false), used(OWN, "com.echoledger.desktop", false, true)];
        let seen = trees(&silent_call, |p| p.pid == OWN);
        assert!(!seen[0].render_active);
    }
}
