//! Why each recording started, kept in a small file in the app's data folder (`recording-starts.log`, the last
//! [`KEEP_LINES`] lines) and written to the app's output, so a recording nobody remembers starting can be explained.
//! Every start says what asked for it ([`StartedBy`]); a start nobody pressed (auto mode, the backup start) first says
//! which app set it off, its process id, why, and for a browser whether it showed a meeting site.
//!
//! Names only: app identities (bundle id or image name), process ids, a meeting site's host (never a tab's address or a
//! window title), the recording's kind and source, and its id. Never sound or words.

use std::future::Future;
use std::path::Path;
use std::sync::Mutex;

use chrono::{DateTime, SecondsFormat, Utc};

/// The file in the data folder.
pub const FILE: &str = "recording-starts.log";
/// How many lines the file keeps, the newest.
pub const KEEP_LINES: usize = 400;

/// What asked for a recording.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum StartedBy {
    /// A button in one of EchoLedger's windows (the Record page, the pill, the command palette).
    Press,
    /// The menu bar icon's menu, the app menu or the Dock's menu.
    Menu,
    /// A global shortcut.
    Shortcut,
    /// A Windows Jump List task.
    JumpList,
    /// Record on the "Record?" chip.
    Chip,
    /// Auto mode: a call app or meeting site held the microphone and played sound.
    Auto,
    /// The backup start: a meeting auto mode detected had not started recording after 5 seconds.
    Backup,
    /// Live Assist starting beside a call.
    LiveAssist,
    /// A recording that a log-out stopped, once the log-out was called off (`app_life::goes_on`).
    CalledOff,
    /// Nothing named it (a path this log does not know yet).
    Unnamed,
}

impl StartedBy {
    pub fn as_str(self) -> &'static str {
        match self {
            StartedBy::Press => "press",
            StartedBy::Menu => "menu",
            StartedBy::Shortcut => "shortcut",
            StartedBy::JumpList => "jump list",
            StartedBy::Chip => "chip",
            StartedBy::Auto => "auto",
            StartedBy::Backup => "backup",
            StartedBy::LiveAssist => "live assist",
            StartedBy::CalledOff => "log-out called off",
            StartedBy::Unnamed => "unnamed",
        }
    }
}

tokio::task_local! {
    static STARTED_BY: StartedBy;
}

/// Runs `work` as asked for by `by`: a recording it starts is logged as such.
pub async fn by<F: Future>(by: StartedBy, work: F) -> F::Output {
    STARTED_BY.scope(by, work).await
}

/// The same, unless something outside already named it (a Jump List task runs the menu's command).
pub async fn by_unless_named<F: Future>(by: StartedBy, work: F) -> F::Output {
    let by = STARTED_BY.try_with(|b| *b).unwrap_or(by);
    STARTED_BY.scope(by, work).await
}

/// What asked for the recording starting now.
pub fn current() -> StartedBy {
    STARTED_BY.try_with(|b| *b).unwrap_or(StartedBy::Unnamed)
}

/// "recording started: by auto, kind call, source whatsapp, by itself yes, recording <id>" (pure).
pub fn start_line(by: StartedBy, kind: &str, source_app: &str, by_itself: bool, client_ref: &str) -> String {
    let itself = if by_itself { "yes" } else { "no" };
    format!("recording started: by {}, kind {kind}, source {source_app}, by itself {itself}, recording {client_ref}", by.as_str())
}

/// "recording resumed: by press, recording <id>" (pure).
pub fn resume_line(by: StartedBy, client_ref: &str) -> String {
    format!("recording resumed: by {}, recording {client_ref}", by.as_str())
}

/// "recording stopped by itself: no sound came in for 120 s, recording <id>" (pure): the no-sound stop.
pub fn stop_line(silent_ms: u64, client_ref: &str) -> String {
    format!("recording stopped by itself: no sound came in for {} s, recording {client_ref}", silent_ms / 1_000)
}

/// Signing out: the file goes with the account's other traces.
pub fn forget(data_dir: &Path) {
    let _ = std::fs::remove_file(data_dir.join(FILE));
}

/// The app that set off a start nobody pressed, as the log says it.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Trigger<'a> {
    /// Bundle id (macOS) or image name (Windows).
    pub app: &'a str,
    pub pid: u32,
    /// The `source_app` the recording is labelled with.
    pub label: &'a str,
    pub holds_mic: bool,
    pub plays_sound: bool,
    /// A browser: the meeting site it showed (a host, or a site rule's id), none when it showed none known.
    pub browser: bool,
    pub site: Option<&'a str>,
}

/// "auto start: app net.whatsapp.WhatsApp (pid 25748) as whatsapp; microphone yes, sound out yes; why: ...; meeting site
/// no (not a browser)" (pure). `why` is the rule that started it in plain words.
pub fn trigger_line(by: StartedBy, t: &Trigger<'_>, why: &str) -> String {
    let yes = |b: bool| if b { "yes" } else { "no" };
    let site = match (t.browser, t.site) {
        (false, _) => "no (not a browser)".to_string(),
        (true, Some(site)) => format!("yes ({site})"),
        (true, None) => "no".to_string(),
    };
    format!(
        "{} start: app {} (pid {}) as {}; microphone {}, sound out {}; why: {why}; meeting site {site}",
        by.as_str(),
        t.app,
        t.pid,
        t.label,
        yes(t.holds_mic),
        yes(t.plays_sound)
    )
}

/// The file's text with `line` added at `at`, keeping the newest `keep` lines (pure).
pub fn appended(previous: &str, at: DateTime<Utc>, line: &str, keep: usize) -> String {
    let stamped = format!("{} {}", at.to_rfc3339_opts(SecondsFormat::Secs, true), line.replace(['\n', '\r'], " "));
    let mut lines: Vec<&str> = previous.lines().filter(|l| !l.trim().is_empty()).collect();
    lines.push(&stamped);
    let from = lines.len().saturating_sub(keep);
    let mut text = lines[from..].join("\n");
    text.push('\n');
    text
}

/// Writes `line` to the app's output and to the file in `data_dir`. A file that can't be written is no reason to stop.
pub fn note(data_dir: &Path, line: &str) {
    static WRITING: Mutex<()> = Mutex::new(());
    eprintln!("[echoledger] {line}");
    let _held = WRITING.lock().unwrap_or_else(|p| p.into_inner());
    let path = data_dir.join(FILE);
    let previous = std::fs::read_to_string(&path).unwrap_or_default();
    if let Err(e) = std::fs::write(&path, appended(&previous, Utc::now(), line, KEEP_LINES)) {
        eprintln!("[echoledger] the recording starts log could not be written: {e}");
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_start_says_what_asked_for_it() {
        assert_eq!(
            start_line(StartedBy::Auto, "call", "whatsapp", true, "fd772de9"),
            "recording started: by auto, kind call, source whatsapp, by itself yes, recording fd772de9"
        );
        assert_eq!(start_line(StartedBy::Shortcut, "mic_note", "other", false, "r1"), "recording started: by shortcut, kind mic_note, source other, by itself no, recording r1");
        assert_eq!(resume_line(StartedBy::Press, "r1"), "recording resumed: by press, recording r1");
        assert_eq!(stop_line(120_400, "r1"), "recording stopped by itself: no sound came in for 120 s, recording r1");
    }

    #[tokio::test]
    async fn what_asked_for_it_follows_the_work_it_runs_and_the_outer_name_wins() {
        assert_eq!(current(), StartedBy::Unnamed, "a path nobody named says so");
        assert_eq!(by(StartedBy::Shortcut, async { current() }).await, StartedBy::Shortcut);
        let nested = by(StartedBy::JumpList, by_unless_named(StartedBy::Menu, async { current() })).await;
        assert_eq!(nested, StartedBy::JumpList, "a Jump List task runs the menu's command");
        assert_eq!(by_unless_named(StartedBy::Menu, async { current() }).await, StartedBy::Menu);
        assert_eq!(current(), StartedBy::Unnamed, "nothing is left behind");
    }

    #[test]
    fn a_trigger_names_the_app_its_pid_why_and_a_meeting_site_by_its_host_only() {
        let whatsapp = Trigger { app: "net.whatsapp.WhatsApp", pid: 25_748, label: "whatsapp", holds_mic: true, plays_sound: true, browser: false, site: None };
        assert_eq!(
            trigger_line(StartedBy::Auto, &whatsapp, "held the microphone and played sound for 3 s"),
            "auto start: app net.whatsapp.WhatsApp (pid 25748) as whatsapp; microphone yes, sound out yes; why: held the microphone and played sound for 3 s; meeting site no (not a browser)"
        );
        let meet = Trigger { app: "com.google.Chrome", pid: 39_684, label: "google_meet", holds_mic: true, plays_sound: true, browser: true, site: Some("meet.google.com") };
        assert!(trigger_line(StartedBy::Backup, &meet, "w").ends_with("meeting site yes (meet.google.com)"));
        let unknown = Trigger { site: None, ..meet.clone() };
        assert!(trigger_line(StartedBy::Chip, &unknown, "w").ends_with("meeting site no"));
    }

    #[test]
    fn the_file_keeps_the_newest_lines_one_per_start() {
        let at = DateTime::from_timestamp(1_797_000_000, 0).unwrap();
        let one = appended("", at, "recording started: by press", 3);
        assert_eq!(one, "2026-12-11T14:40:00Z recording started: by press\n");
        let mut text = one;
        for n in 0..5 {
            text = appended(&text, at, &format!("line {n}\nwith a break"), 3);
        }
        let lines: Vec<&str> = text.lines().collect();
        assert_eq!(lines.len(), 3);
        assert!(lines[2].ends_with("line 4 with a break"), "one line per start: {text}");
        assert!(lines[0].ends_with("line 2 with a break"));
    }
}
