//! Screen help (PROTOCOL.md "Screen help", plan CA-C1, CA-C2, CA-C4): while the person shares a screen with a boss, a
//! client or an interviewer (or the other side shares theirs), the assistant looks at **one window the person picked**
//! and explains it, answers questions about the codebase, or writes code.
//!
//! - Off by default, for each call; behind the server's `ca_screen_help` flag. The prep's switch turns it on as the
//!   call starts ([`session_started`]); the card's switch and chip turn it on or off during the call.
//! - The window: the system's picker where there is one (macOS 14 `SCContentSharingPicker`, the Windows.Graphics.Capture
//!   picker), else the app's own list ([`crate::screens::platform::pickable`]); never an app the person keeps out of
//!   screens. A smart default: the window in front when the person shares, the meeting window when someone else does.
//! - While on, the window is sampled once a second, small, in memory only ([`run`]), to know whether it changed (never a
//!   test or exam page). A frame goes to the relay only on a press: Look at screen, its shortcut or Help me now. The
//!   other side's words that point at the screen ([`refers_to_screen`]) only ask for a press. Before it goes, a test or
//!   exam page is refused and the whole text on it is checked for a secret ([`take_look`]); it is cropped to its
//!   content, scaled to 1280 px wide at most and compressed ([`encode`]). Frames are never written to disk and never
//!   logged (`protocol`'s `Debug` prints none).
//! - The relay keeps the call's screen memory (the files and functions seen) and forgets it when the call ends.
//! - The relay's answer is a suggestion of kind `screen_help` with one `screen_answer`: it never takes the place of the
//!   suggestion on the card ([`route`]).
//! - "Connect project folder" ([`super::project`], flag `ca_project_folder`): read-only; edits are written only by
//!   the person's Apply, with Undo.

use std::collections::VecDeque;
use std::sync::{Arc, LazyLock, Mutex, MutexGuard};
use std::time::{Duration, Instant};

use base64::Engine;
use serde::Serialize;
use tauri::{AppHandle, Emitter, Manager};

use super::project::{Applied, Folder, Hit};
use super::protocol::{ClientMessage, Edit, EndStatus, ScreenAnswer, ScreenFile, ScreenFrame, ScreenHelp, ScreenProject, ServerMessage, SuggestionKind};
use crate::error::{AppError, AppResult};
use crate::screens::detect::Luma;
use crate::screens::platform::{Frame, Pickable, ScreenSystem, SysWindow, Target};

/// The panel's state, sent to the card whenever it changes.
pub const EVENT: &str = "screen_help:state";
/// The server's flag for screen help, and for the project folder.
pub const FLAG: &str = "ca_screen_help";
pub const FOLDER_FLAG: &str = "ca_project_folder";
/// A frame goes out at most this wide (and this tall).
pub const MAX_WIDTH: u32 = 1280;
/// Look closer: the same window, this wide at most (a new picture: one more look).
pub const CLOSER_WIDTH: u32 = 1920;
pub const MAX_HEIGHT: u32 = 1600;
/// The other side's words send a frame only when this share of the window changed since the last frame sent.
pub const CHANGE_SHARE: f32 = 0.10;
/// The largest picture sent, in base64 characters (the relay takes 1.4 MB decoded).
pub const MAX_IMAGE: usize = 1_800_000;
/// Screen looks left is said on the panel from this many down.
pub const FEW_LOOKS: u32 = 5;
/// A request with no answer by then is given up.
pub const ANSWER_WAIT: Duration = Duration::from_secs(60);
/// The window is sampled this often while screen help is on.
pub const SAMPLE_EVERY: Duration = Duration::from_secs(1);
/// The picked window is found again among the system's windows this often while sampling.
pub const RELIST_EVERY: Duration = Duration::from_secs(5);
/// "They asked about the screen" shows this long.
pub const NUDGE_FOR: Duration = Duration::from_secs(20);
/// A question is cut here.
pub const MAX_QUESTION: usize = 4_000;
/// The edits of this many answers are kept for Apply.
const KEPT_ANSWERS: usize = 10;

pub const NOT_AVAILABLE: &str = "Screen help isn't available yet.";
pub const NOT_RUNNING: &str = "Live Assist isn't running.";
pub const PICK_FIRST: &str = "Pick a window first.";
pub const BUSY: &str = "Still looking at the last one.";
/// The card's question when the window seems to show a secret.
pub const SECRET_QUESTION: &str = "This screen seems to show a password or key. Send it anyway?";
/// The card's question when the window's text couldn't be read to check it.
pub const UNREAD_QUESTION: &str = "Couldn't check this screen for passwords or keys. Send it anyway?";
/// The panel's line when Help me now's keys couldn't be held.
pub const HELP_KEYS_TAKEN: &str = "Help me now keys are taken. Pick others in Settings.";
pub const RECONNECTING: &str = "Live Assist is reconnecting. Try again in a moment.";
pub const WINDOW_GONE: &str = "That window closed. Pick it again.";
pub const CAPTURE_FAILED: &str = "Couldn't capture that window. Try again.";
pub const NO_ANSWER: &str = "Screen help didn't answer. Try again.";
/// Apply of a file tools can run on their own (or a dot file) asks for a second click with this line.
pub const CONFIRM: &str = "This adds a file other tools can run on their own. Check the code, then press Apply anyway.";
pub const ALLOW_CAPTURE: &str = crate::screens::ALLOW_SCREEN_CAPTURE;

// ---- Test and exam pages -------------------------------------------------------------------------------------

/// The assessment group (plan V23-13's list, until it arrives through the call sites): screen help never looks at them.
pub const ASSESSMENT_SITES: [&str; 14] = [
    "hackerrank.com", "codility.com", "coderpad.io", "codesignal.com", "testgorilla.com", "hirevue.com", "leetcode.com/assessment", "hackerearth.com",
    "mettl.com", "karat.com", "imocha.io", "examity.com", "proctoru.com", "honorlock.com",
];
pub const ASSESSMENT_REFUSED: &str = "Screen help is off on test and exam pages.";

/// Whether a window's title names a test or exam site (pure): its address, or the site's name as a whole word
/// ("HackerRank", "CoderPad"); LeetCode only with "assessment".
pub fn is_assessment(title: &str) -> bool {
    let lower = title.to_lowercase();
    let words: Vec<&str> = lower.split(|c: char| !c.is_alphanumeric()).filter(|w| !w.is_empty()).collect();
    ASSESSMENT_SITES.iter().any(|site| {
        let (host, path) = site.split_once('/').unwrap_or((site, ""));
        let name = host.split('.').next().unwrap_or(host);
        let named = lower.contains(host) || words.contains(&name);
        named && (path.is_empty() || words.contains(&path))
    })
}

/// Lockdown browsers and proctoring apps, by their names (whole words): screen help never looks at them.
pub const PROCTORING_APPS: [&str; 16] = [
    "lockdown browser", "respondus", "safe exam browser", "safeexambrowser", "examplify", "examsoft", "proctorio", "proctoru", "proctortrack",
    "honorlock", "examity", "talview", "inspera", "onvue", "guardian browser", "proctorexam",
];

/// Whether an app's name (or a window's title) names a lockdown browser or a proctoring app, as whole words (pure).
pub fn is_proctoring(name: &str) -> bool {
    let lower = name.to_lowercase();
    let words: Vec<&str> = lower.split(|c: char| !c.is_alphanumeric()).filter(|w| !w.is_empty()).collect();
    PROCTORING_APPS.iter().any(|app| {
        let wanted: Vec<&str> = app.split(' ').collect();
        words.windows(wanted.len()).any(|w| w == wanted.as_slice())
    })
}

/// Whether a text names a test site's host (pure): an address, or a host read on the screen ("www.hackerrank.com/tests"),
/// never the site's name alone, so code that mentions "HackerRank" never trips it. LeetCode only at /assessment.
pub fn names_assessment_host(text: &str) -> bool {
    let lower = text.to_lowercase();
    let part = |c: char| c.is_alphanumeric() || c == '-' || c == '_';
    ASSESSMENT_SITES.iter().any(|site| {
        let (host, path) = site.split_once('/').unwrap_or((site, ""));
        lower.match_indices(host).any(|(at, _)| {
            let after = &lower[at + host.len()..];
            lower[..at].chars().next_back().is_none_or(|c| !part(c))
                && after.chars().next().is_none_or(|c| !part(c))
                && (path.is_empty() || after.strip_prefix('/').is_some_and(|rest| rest.starts_with(path)))
        })
    })
}

/// Whether a look would be at a test or exam (pure): the window's title ([`is_assessment`]), its app or title naming a
/// lockdown browser or a proctoring app ([`is_proctoring`]), the picked browser window's tab on a test site
/// (`tab_on_test`, [`test_tab_script`]), or a test site's host in the text read on the picture.
pub fn at_assessment(title: &str, app: &str, tab_on_test: bool, text: Option<&str>) -> bool {
    is_assessment(title) || is_proctoring(app) || is_proctoring(title) || tab_on_test || text.is_some_and(names_assessment_host)
}

/// The browsers whose windows say whether they are private (`mode` "incognito"): only their normal windows are asked
/// about. Safari and Arc can't tell, so none of their addresses is ever read.
pub const MODE_BROWSERS: [&str; 3] = ["Google Chrome", "Microsoft Edge", "Brave Browser"];

/// Text as an AppleScript string (pure): quotes and backslashes escaped, line breaks made spaces.
fn applescript_text(text: &str) -> String {
    let flat: String = text.chars().map(|c| if c.is_control() { ' ' } else { c }).collect();
    format!("\"{}\"", flat.replace('\\', "\\\\").replace('"', "\\\""))
}

/// The script that asks a browser whether the picked window's tab is on a test site (pure). Only a normal window (never
/// a private one), and only the first whose active tab's title the picked window's title starts with; its address is
/// looked at inside the browser's script, which answers "yes" or "no", so no address ever reaches the app. None for a
/// browser that can't tell its private windows apart (Safari, Arc) or a window without a title: no address is read
/// then, and the title and the picture's text decide.
pub fn test_tab_script(application: &str, window_title: &str) -> Option<String> {
    let title = window_title.trim();
    if !MODE_BROWSERS.contains(&application) || title.is_empty() {
        return None;
    }
    let tests: Vec<String> = ASSESSMENT_SITES
        .iter()
        .map(|site| {
            let (host, path) = site.split_once('/').unwrap_or((site, ""));
            let on_host = format!("(h is \"{host}\" or h ends with \".{host}\")");
            if path.is_empty() { on_host } else { format!("({on_host} and (count of parts) > 3 and item 4 of parts is \"{path}\")") }
        })
        .collect();
    let lines = [
        format!("tell application \"{application}\""),
        "repeat with w in (every window whose mode is \"normal\")".into(),
        "set t to title of active tab of w".into(),
        format!("if t is not \"\" and {} starts with t then", applescript_text(title)),
        "set AppleScript's text item delimiters to \"/\"".into(),
        "set parts to text items of (URL of active tab of w)".into(),
        "set AppleScript's text item delimiters to \"\"".into(),
        "if (count of parts) < 3 then return \"no\"".into(),
        "set h to item 3 of parts".into(),
        format!("if {} then return \"yes\"", tests.join(" or ")),
        "return \"no\"".into(),
        "end if".into(),
        "end repeat".into(),
        "end tell".into(),
        "return \"no\"".into(),
    ];
    Some(lines.join("\n"))
}

/// The browser's answer (pure): only "yes" is a test page; anything else (an error, nothing) is not.
pub fn tab_answer(output: &str) -> bool {
    output.trim() == "yes"
}

// ---- What the other side's words point at --------------------------------------------------------------------

/// Phrases (whole words, lower case) that point at the screen, in English, Roman Urdu and Urdu script (CA-C1).
const SCREEN_PHRASES: [&str; 57] = [
    "this code", "this page", "this file", "this screen", "this repo", "this repository", "this function", "this method", "this class",
    "this query", "this table", "this error", "this component", "this project", "this codebase", "this line", "these lines", "this part",
    "explain this", "on the screen", "on my screen", "on your screen", "on screen", "you can see", "can you see", "i'm sharing", "i am sharing",
    "im sharing", "i'm showing", "i am showing", "what you see", "yeh code", "ye code", "is code", "iss code", "yeh file", "ye file", "is file",
    "yeh page", "ye page", "is page", "screen pe", "screen par", "screen mein", "yeh function", "is function", "yeh error", "ye dekho code",
    "یہ کوڈ", "اس کوڈ", "یہ فائل", "اس فائل", "اسکرین پر", "سکرین پر", "یہ پیج", "اس پیج", "یہ دیکھیں",
];

/// Whether a line the other side said clearly points at the screen ("explain this code", "is page mein kya hai").
pub fn refers_to_screen(text: &str) -> bool {
    let heard = crate::screens::words::words(text);
    !heard.is_empty()
        && SCREEN_PHRASES.iter().any(|phrase| {
            let wanted: Vec<String> = crate::screens::words::words(phrase);
            !wanted.is_empty() && heard.windows(wanted.len()).any(|w| w == wanted.as_slice())
        })
}

// ---- The frame -------------------------------------------------------------------------------------------------

/// The part of a frame that shows something (pure): the edges whose every pixel is one colour (an empty margin, a
/// blank area beside a narrow page) cut off, never more than a quarter from each side. `(x, y, width, height)`.
pub fn content_area(frame: &Frame) -> (u32, u32, u32, u32) {
    let (w, h) = (frame.width as usize, frame.height as usize);
    if w < 8 || h < 8 || frame.bgra.len() < frame.stride * (h - 1) + w * 4 {
        return (0, 0, frame.width, frame.height);
    }
    let px = |x: usize, y: usize| {
        let p = y * frame.stride + x * 4;
        [frame.bgra[p], frame.bgra[p + 1], frame.bgra[p + 2]]
    };
    let near = |a: [u8; 3], b: [u8; 3]| a.iter().zip(b).all(|(x, y)| x.abs_diff(y) <= 6);
    let flat_row = |y: usize| (0..w).step_by(2).all(|x| near(px(x, y), px(0, y)));
    let flat_col = |x: usize, top: usize, bottom: usize| (top..bottom).step_by(2).all(|y| near(px(x, y), px(x, top)));
    let (mut top, mut bottom) = (0, h);
    while top < h / 4 && flat_row(top) {
        top += 1;
    }
    while bottom > h - h / 4 && flat_row(bottom - 1) {
        bottom -= 1;
    }
    let (mut left, mut right) = (0, w);
    while left < w / 4 && flat_col(left, top, bottom) {
        left += 1;
    }
    while right > w - w / 4 && flat_col(right - 1, top, bottom) {
        right -= 1;
    }
    (left as u32, top as u32, (right - left) as u32, (bottom - top) as u32)
}

/// The size a `width` × `height` area goes out at (pure): 1280 px wide and 1600 px tall at most, its shape kept.
pub fn send_size(width: u32, height: u32) -> (u32, u32) {
    send_size_at(width, height, MAX_WIDTH)
}

/// [`send_size`] at `max_width` (Look closer's [`CLOSER_WIDTH`]).
pub fn send_size_at(width: u32, height: u32, max_width: u32) -> (u32, u32) {
    let scale = (f64::from(max_width) / f64::from(width.max(1))).min(f64::from(MAX_HEIGHT) / f64::from(height.max(1))).min(1.0);
    (((f64::from(width) * scale).round() as u32).max(1), ((f64::from(height) * scale).round() as u32).max(1))
}

/// A frame as a JPEG in base64.
#[derive(Clone, PartialEq, Eq)]
pub struct Encoded {
    pub data: String,
    pub width: u32,
    pub height: u32,
}

/// The size only: never the picture.
impl std::fmt::Debug for Encoded {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "Encoded({}x{}, <{} chars>)", self.width, self.height, self.data.len())
    }
}

/// The frame as the relay gets it: its content area, scaled down ([`send_size`]), a JPEG within `max_chars` of base64
/// (less quality, then smaller, until it fits).
pub fn encode(frame: &Frame, max_chars: usize) -> Result<Encoded, &'static str> {
    encode_at(frame, max_chars, MAX_WIDTH)
}

/// [`encode`] at `max_width` wide at most.
pub fn encode_at(frame: &Frame, max_chars: usize, max_width: u32) -> Result<Encoded, &'static str> {
    let (x, y, w, h) = content_area(frame);
    let offset = y as usize * frame.stride + x as usize * 4;
    let area = &frame.bgra[offset..];
    let (base_w, base_h) = send_size_at(w, h, max_width);
    for (shrink, quality) in [(1.0, 80u8), (1.0, 65), (0.8, 60), (0.64, 50)] {
        let (ow, oh) = (((f64::from(base_w) * shrink) as u32).max(1), ((f64::from(base_h) * shrink) as u32).max(1));
        let rgb = crate::screens::encode::bgra_to_rgb(area, w, h, frame.stride, ow, oh);
        let mut jpeg = Vec::new();
        let encoder = image::codecs::jpeg::JpegEncoder::new_with_quality(&mut jpeg, quality);
        if image::ImageEncoder::write_image(encoder, &rgb, ow, oh, image::ExtendedColorType::Rgb8).is_err() {
            return Err(CAPTURE_FAILED);
        }
        let data = base64::engine::general_purpose::STANDARD.encode(&jpeg);
        if data.len() <= max_chars {
            return Ok(Encoded { data, width: ow, height: oh });
        }
    }
    Err("That window was too large to send. Try again.")
}

/// One frame of `target`: the full-size picture where the system takes one (macOS), else the newest sample (Windows'
/// capture hands over its first frame within a moment).
pub fn capture(system: &dyn ScreenSystem, target: Target, wait: Duration) -> Result<Frame, String> {
    system.thread_init();
    let mut grab = system.open(target)?;
    let until = Instant::now() + wait;
    loop {
        if let Some(frame) = grab.grab_full()? {
            return Ok(frame);
        }
        if let Some(frame) = grab.grab()? {
            return Ok(frame);
        }
        if Instant::now() >= until {
            return Err("The window gave no picture.".into());
        }
        std::thread::sleep(Duration::from_millis(50));
    }
}

// ---- The state of one call -------------------------------------------------------------------------------------

/// Which window screen help looks at: one the person picked, or the meeting app's window (found again at each look,
/// as the share moves between its windows).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Kind {
    Window,
    Meeting,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Picked {
    pub kind: Kind,
    pub id: isize,
    pub title: String,
    pub app: String,
}

/// What the person last applied, for Undo.
#[derive(Clone, Debug)]
struct Done {
    id: String,
    applied: Applied,
}

/// A request on its way: the relay's `suggestion_start` names it.
#[derive(Clone, Debug)]
struct Waiting {
    suggestion_id: Option<String>,
    /// Sent with the project folder (`project.connected`): only then are the answer's edits taken.
    with_folder: bool,
    /// The `seq` it left with (the client says it): the relay's errors about it name it in `in_reply_to`.
    seq: Option<u64>,
    at: Instant,
}

/// Screen help in this call. Everything here is forgotten when the call ends ([`Helper::follow`]).
#[derive(Default)]
pub struct Helper {
    session: Option<String>,
    on: bool,
    /// False once the relay said it has no screen help (`screen_help_unavailable`, or an older relay's `bad_message`).
    supported: Option<bool>,
    window: Option<Picked>,
    /// The latest sample and the last frame sent, both reduced to 64 × 36 brightness cells.
    latest: Option<Luma>,
    last_sent: Option<Luma>,
    busy: Option<Waiting>,
    /// The relay's screen help suggestions of this call: never the card's suggestion.
    ids: VecDeque<String>,
    folder: Option<Arc<Folder>>,
    pinned: Vec<String>,
    edits: VecDeque<(String, Vec<Edit>)>,
    done: Vec<Done>,
    looks_left: Option<u32>,
    notice: Option<String>,
    /// The other side asked about the screen and the window changed: the panel asks the person to press Look at screen,
    /// for [`NUDGE_FOR`] or until another window is picked.
    nudge_at: Option<Instant>,
    hotkey: Option<String>,
    /// The sampling thread runs for this call.
    running: bool,
    /// The screen help suggestions whose request went with the project folder.
    with_folder_ids: Vec<String>,
    /// The relay connection is up (its `ready`, until it drops): only then does a request go.
    connected: bool,
    /// Numbers the Say's sentences in arrival order ([`Route::Numbered`]).
    deltas: u64,
    /// The last look stopped to ask about a secret on the screen ([`SECRET_QUESTION`]), or because its text couldn't
    /// be read to check it ([`UNREAD_QUESTION`]): exactly that look, held in memory until Send anyway sends it, the
    /// person drops it, another look starts or the call ends.
    held: Option<Held>,
    /// Help me now's keys couldn't be held ([`HELP_KEYS_TAKEN`]).
    help_keys_taken: bool,
    /// No Go deeper is left for a look with the folder's files (`deeper_used_up`, or none during the grace after the
    /// month's minutes): from then on this call's looks go without them, as plain looks.
    files_off: bool,
}

/// A look ready to go: its message (the picture in it), the window's sample and whether the folder went with it.
pub struct Ready {
    pub message: ScreenHelp,
    pub luma: Option<Luma>,
    pub with_folder: bool,
}

/// The size only: never the picture or the question.
impl std::fmt::Debug for Ready {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "Ready(picture: {}, folder: {})", self.message.frame.is_some(), self.with_folder)
    }
}

/// Why a look waits for the person's Send anyway.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Ask {
    /// The screen, the question or a pinned file seems to show a password or a key.
    Secret,
    /// The picture's text couldn't be read, so it couldn't be checked.
    Unread,
}

/// A look held for Send anyway.
#[derive(Debug)]
pub struct Held {
    pub ask: Ask,
    pub ready: Ready,
}

/// What came of a look before anything goes ([`take_look`]).
#[derive(Debug)]
pub enum Looked {
    Ready(Box<Ready>),
    /// Nothing goes: the reason, said on the panel.
    Refused(&'static str),
    /// It waits for Send anyway.
    AskFirst(Ask, Box<Ready>),
}

/// The panel's state for the card.
#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize)]
pub struct HelpState {
    pub session_id: Option<String>,
    pub on: bool,
    pub supported: Option<bool>,
    pub window: Option<WindowView>,
    pub busy: bool,
    pub folder: Option<FolderView>,
    pub pinned: Vec<String>,
    /// The answers applied (Undo shows for them).
    pub applied: Vec<String>,
    /// The answers whose edits can be applied to the connected folder.
    pub appliable: Vec<String>,
    /// Exactly what Apply writes for each answer (shown before Apply), with its hash, which Apply must name.
    pub apply_files: Vec<ApplyView>,
    /// Screen looks left, said only when few ([`FEW_LOOKS`]).
    pub looks_left: Option<u32>,
    pub notice: Option<String>,
    /// They asked about the screen: the panel asks for a press of Look at screen (never sent on its own).
    pub nudge: bool,
    /// The system's own window picker is offered (macOS); Windows offers the app's list only.
    pub system_picker: bool,
    /// The last look stopped to ask before it goes (Send anyway sends exactly that look): a password or key on the
    /// screen, or ([`Self::unread`]) text that couldn't be read to check.
    pub secret_pending: bool,
    pub unread: bool,
    /// Looks go without the connected folder's files: no Go deeper is left for them this call.
    pub files_off: bool,
    /// Help me now's keys couldn't be held: another app or action has them ([`HELP_KEYS_TAKEN`]).
    pub help_keys_taken: bool,
    /// The Look at screen shortcut as people read it, while it is held.
    pub hotkey: Option<String>,
    /// macOS lets EchoLedger capture the screen.
    pub permission: bool,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct WindowView {
    pub kind: Kind,
    pub title: String,
    pub app: String,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct FolderView {
    pub name: String,
    pub files: usize,
    pub capped: bool,
}

/// What Apply writes for one answer: the files (each new or changed) and the hash Apply must name. The panel shows the
/// change itself from [`preview`].
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ApplyView {
    pub id: String,
    pub hash: String,
    pub files: Vec<ApplyFile>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ApplyFile {
    pub path: String,
    /// A new file (`find` empty), else a change to a file the folder has.
    pub new: bool,
}

/// Each file the edits touch, once, in order (pure): new when its first edit makes it.
pub fn apply_files(edits: &[Edit]) -> Vec<ApplyFile> {
    let mut out: Vec<ApplyFile> = Vec::new();
    for e in edits {
        if !out.iter().any(|f| f.path == e.path) {
            out.push(ApplyFile { path: e.path.clone(), new: e.find.is_empty() });
        }
    }
    out
}

/// A short hash of exactly these edits (pure): each path, find and replace with their lengths, SHA-256.
pub fn edits_hash(edits: &[Edit]) -> String {
    let mut ctx = ring::digest::Context::new(&ring::digest::SHA256);
    for e in edits {
        for part in [&e.path, &e.find, &e.replace] {
            ctx.update(&(part.len() as u64).to_le_bytes());
            ctx.update(part.as_bytes());
        }
    }
    ctx.finish().as_ref().iter().take(16).map(|b| format!("{b:02x}")).collect()
}

pub const NOTHING_TO_APPLY: &str = "There's nothing to apply.";
/// Apply named other edits than the ones kept: the panel shows them again first.
pub const CHANGED_SINCE_SHOWN: &str = "The change differs from the one shown. Look at it again, then apply.";

/// Suggestion ids are the relay's; one used as a folder name for Undo is checked first.
pub fn valid_id(id: &str) -> bool {
    !id.is_empty() && id.len() <= 64 && id.chars().all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_')
}

/// The new files an answer plans, with their code (pure): what Apply can write without touching an existing file. An
/// edit of a file that exists is shown with Copy only (the relay sends the change, not the text it replaces).
pub fn new_files(answer: &ScreenAnswer) -> Vec<Edit> {
    answer
        .plan
        .iter()
        .filter(|p| p.change.trim().eq_ignore_ascii_case("new"))
        .filter_map(|p| answer.code.iter().find(|c| c.file_hint.as_deref() == Some(p.file.as_str())).map(|c| Edit { path: p.file.clone(), find: String::new(), replace: c.code.clone() }))
        .collect()
}

/// The screen help errors the relay sends before its `suggestion_start` (about the request itself).
const REQUEST_ERRORS: [&str; 10] = ["deeper_used_up", "project_too_large", "frame_invalid", "frame_skipped", "screen_help_limit", "screen_help_unavailable", "nothing_to_answer", "rate_limited", "budget_exhausted", "bad_message"];

/// Where a relay message goes.
#[derive(Debug, PartialEq)]
pub enum Route {
    /// The card's, as before.
    Card,
    /// Screen help's own, never the card's suggestion: nothing for the card.
    Swallow,
    /// Screen help's error, for its panel.
    Screen(serde_json::Value),
    /// A Say's next sentence for the card, numbered in arrival order.
    Numbered(u64),
}

impl Helper {
    /// Follows the running session: another one (or none) starts from nothing, so a call's window, frames, folder and
    /// answers never reach the next call.
    pub fn follow(&mut self, session: Option<&str>) {
        if self.session.as_deref() != session {
            *self = Helper { session: session.map(str::to_string), ..Helper::default() };
        }
    }

    pub fn session(&self) -> Option<&str> {
        self.session.as_deref()
    }

    pub fn is_on(&self) -> bool {
        self.on
    }

    pub fn set_on(&mut self, on: bool) {
        self.on = on;
        self.notice = None;
        if !on {
            self.latest = None;
            self.busy = None;
            self.held = None;
        }
    }

    /// A look waits for Send anyway.
    pub fn hold(&mut self, ask: Ask, ready: Ready) {
        self.held = Some(Held { ask, ready });
    }

    /// The look held for Send anyway, taken (none when the person dropped it or another one started).
    pub fn take_held(&mut self) -> Option<Held> {
        self.held.take()
    }

    /// The person dropped the look held for Send anyway.
    pub fn drop_held(&mut self) {
        self.held = None;
    }

    /// The relay's `ready`: a request in flight on a dropped connection gets no answer.
    pub fn ready(&mut self) {
        self.busy = None;
        self.connected = true;
    }

    /// The connection dropped: nothing goes until the next `ready`.
    pub fn disconnected(&mut self) {
        self.connected = false;
        self.busy = None;
    }

    /// The client's `seq` for the request that just left.
    pub fn sent_as(&mut self, seq: u64) {
        if let Some(waiting) = self.busy.as_mut().filter(|w| w.seq.is_none()) {
            waiting.seq = Some(seq);
        }
    }

    pub fn available(&self) -> bool {
        self.supported != Some(false)
    }

    pub fn pick(&mut self, picked: Picked) {
        self.held = None;
        self.window = Some(picked);
        self.nudge_at = None;
        self.latest = None;
        self.last_sent = None;
        self.notice = None;
    }

    pub fn window(&self) -> Option<&Picked> {
        self.window.as_ref()
    }

    /// A request starts now (one at a time; one with no answer for [`ANSWER_WAIT`] no longer counts), or why none can.
    pub fn begin(&mut self, now: Instant) -> Result<(), &'static str> {
        if !self.on || !self.available() {
            return Err(NOT_AVAILABLE);
        }
        if !self.connected {
            return Err(RECONNECTING);
        }
        if self.busy.as_ref().is_some_and(|w| now.duration_since(w.at) < ANSWER_WAIT) {
            return Err(BUSY);
        }
        self.busy = Some(Waiting { suggestion_id: None, with_folder: false, seq: None, at: now });
        self.held = None;
        self.notice = None;
        self.nudge_at = None;
        Ok(())
    }

    /// The request in flight goes with the project folder.
    pub fn with_folder(&mut self) {
        if let Some(waiting) = self.busy.as_mut() {
            waiting.with_folder = true;
        }
    }

    /// The edits kept for answer `id`, only when they are exactly the ones shown (their hash, [`edits_hash`]).
    pub fn to_apply(&self, id: &str, shown: &str) -> Result<Vec<Edit>, &'static str> {
        let edits = self.edits(id).ok_or(NOTHING_TO_APPLY)?;
        if edits_hash(edits) != shown {
            return Err(CHANGED_SINCE_SHOWN);
        }
        Ok(edits.to_vec())
    }

    /// The request ended before it was sent.
    pub fn abandon(&mut self) {
        self.busy = None;
    }

    pub fn is_busy(&self) -> bool {
        self.busy.is_some()
    }

    pub fn note(&mut self, notice: impl Into<String>) {
        self.notice = Some(notice.into());
    }

    /// What the relay said, for screen help ([`Route`]): its suggestions start, answer and end here, never on the
    /// card; an error about the request or its suggestion goes to the panel with the app's line.
    pub fn route(&mut self, message: &ServerMessage) -> Route {
        match message {
            ServerMessage::Ready(_) => {
                self.ready();
                Route::Card
            }
            ServerMessage::SuggestionStart(start) if start.kind == SuggestionKind::ScreenHelp => {
                self.ids.push_back(start.suggestion_id.clone());
                while self.ids.len() > 20 {
                    self.ids.pop_front();
                }
                if let Some(waiting) = self.busy.as_mut() {
                    waiting.suggestion_id = Some(start.suggestion_id.clone());
                    if waiting.with_folder {
                        self.with_folder_ids.push(start.suggestion_id.clone());
                    }
                }
                Route::Swallow
            }
            ServerMessage::ScreenAnswer(answer) => {
                self.answered(answer);
                Route::Card
            }
            ServerMessage::SuggestionEnd(end) if self.ids.contains(&end.suggestion_id) => {
                if end.status != EndStatus::Done || self.waits_for(&end.suggestion_id) {
                    self.finish(&end.suggestion_id);
                }
                Route::Swallow
            }
            ServerMessage::SayDelta(_) => {
                self.deltas += 1;
                Route::Numbered(self.deltas)
            }
            ServerMessage::Skip(skip) if self.ids.contains(&skip.suggestion_id) => {
                self.finish(&skip.suggestion_id);
                Route::Swallow
            }
            ServerMessage::Error(error) => {
                let ours = error.suggestion_id.as_ref().is_some_and(|id| self.ids.contains(id));
                // About the request itself: its `in_reply_to` is the request's `seq`. A transport that can't say the
                // seq (no `Sent`) falls back to the error codes screen help's requests get.
                let about_request = error.suggestion_id.is_none()
                    && self.busy.as_ref().is_some_and(|w| match (w.seq, error.in_reply_to) {
                        (Some(seq), Some(reply)) => seq == reply,
                        (Some(_), None) => false,
                        (None, _) => w.suggestion_id.is_none() && REQUEST_ERRORS.contains(&error.code.as_str()),
                    });
                if !(ours || about_request) {
                    return Route::Card;
                }
                if matches!(error.code.as_str(), "screen_help_unavailable" | "bad_message") {
                    self.supported = Some(false);
                }
                // A look with the folder's files is a Go deeper: none left, and the next looks go without them.
                if matches!(error.code.as_str(), "deeper_used_up" | "deeper_unavailable_in_grace") && self.busy.as_ref().is_some_and(|w| w.with_folder) {
                    self.files_off = true;
                }
                self.busy = None;
                Route::Screen(super::card::screen_error_message(error))
            }
            _ => Route::Card,
        }
    }

    fn waits_for(&self, id: &str) -> bool {
        self.busy.as_ref().is_some_and(|w| w.suggestion_id.as_deref() == Some(id))
    }

    fn finish(&mut self, id: &str) {
        if self.waits_for(id) {
            self.busy = None;
        }
    }

    /// An answer came: its edits are kept for Apply, the looks left for the panel.
    pub fn answered(&mut self, answer: &ScreenAnswer) {
        self.finish(&answer.suggestion_id);
        if !self.ids.contains(&answer.suggestion_id) {
            self.ids.push_back(answer.suggestion_id.clone());
        }
        self.supported = Some(true);
        self.looks_left = answer.looks_left;
        // Only what the panel shows ([`ApplyView`], [`preview`]): the relay's edits (changes and new files) when the
        // request went with the folder, else the new files the answer plans.
        let from_relay = self.with_folder_ids.contains(&answer.suggestion_id) && !answer.edits.is_empty();
        let files: Vec<Edit> = if from_relay { answer.edits.clone() } else { new_files(answer) };
        if !files.is_empty() {
            self.edits.push_back((answer.suggestion_id.clone(), files));
            while self.edits.len() > KEPT_ANSWERS {
                self.edits.pop_front();
            }
        }
    }

    pub fn edits(&self, id: &str) -> Option<&[Edit]> {
        self.edits.iter().find(|(i, _)| i == id).map(|(_, e)| e.as_slice())
    }

    /// The latest sample of the window.
    pub fn sampled(&mut self, luma: Luma) {
        self.latest = Some(luma);
    }

    /// Whether the window changed enough since the last frame sent for the other side's words to send one: always for
    /// the first frame; never before the window was sampled.
    pub fn changed(&self) -> bool {
        match (&self.latest, &self.last_sent) {
            (Some(now), Some(sent)) => now.changed_share(sent) > CHANGE_SHARE,
            (Some(_), None) => true,
            (None, _) => false,
        }
    }

    pub fn sent(&mut self, luma: Option<Luma>) {
        if let Some(luma) = luma {
            self.latest = Some(luma.clone());
            self.last_sent = Some(luma);
        }
    }

    pub fn state(&self, permission: bool) -> HelpState {
        HelpState {
            session_id: self.session.clone(),
            on: self.on,
            supported: self.supported,
            window: self.window.as_ref().map(|w| WindowView { kind: w.kind, title: w.title.clone(), app: w.app.clone() }),
            busy: self.busy.is_some(),
            folder: self.folder.as_ref().map(|f| FolderView { name: f.name().to_string(), files: f.files().len(), capped: f.capped }),
            pinned: self.pinned.clone(),
            applied: self.done.iter().map(|d| d.id.clone()).collect(),
            appliable: if self.folder.is_some() { self.edits.iter().map(|(id, _)| id.clone()).collect() } else { Vec::new() },
            apply_files: if self.folder.is_some() {
                self.edits.iter().map(|(id, e)| ApplyView { id: id.clone(), hash: edits_hash(e), files: apply_files(e) }).collect()
            } else {
                Vec::new()
            },
            looks_left: self.looks_left.filter(|n| *n <= FEW_LOOKS),
            notice: self.notice.clone(),
            nudge: self.nudge_at.is_some_and(|at| at.elapsed() < NUDGE_FOR),
            system_picker: cfg!(target_os = "macos"),
            secret_pending: self.held.is_some(),
            unread: self.held.as_ref().is_some_and(|h| h.ask == Ask::Unread),
            help_keys_taken: self.on && self.help_keys_taken,
            files_off: self.files_off && self.folder.is_some(),
            hotkey: self.hotkey.clone(),
            permission,
        }
    }
}

/// The smart default window (pure): while the person shares, the window in front that isn't the meeting app's (what
/// they present); else the meeting window, which shows the other side's share; else none.
/// The window screen help starts with, by Settings' "Looks at" (pure): `meeting` the meeting window, `mine` the window
/// in front, `ask` none (the person picks), `auto` the smart default ([`default_window`]).
pub fn target_window(target: &str, listed: &[Pickable], person_shares: bool) -> Option<Picked> {
    let to = |p: &Pickable, kind| Picked { kind, id: p.id, title: p.title.clone(), app: p.app.clone() };
    match target {
        "meeting" => listed.iter().find(|p| p.meeting).map(|p| to(p, Kind::Meeting)),
        "mine" => listed.iter().find(|p| !p.meeting).map(|p| to(p, Kind::Window)),
        "ask" => None,
        _ => default_window(listed, person_shares),
    }
}

pub fn default_window(listed: &[Pickable], person_shares: bool) -> Option<Picked> {
    let to = |p: &Pickable, kind| Picked { kind, id: p.id, title: p.title.clone(), app: p.app.clone() };
    if person_shares && let Some(front) = listed.iter().find(|p| !p.meeting) {
        return Some(to(front, Kind::Window));
    }
    listed.iter().find(|p| p.meeting).map(|p| to(p, Kind::Meeting))
}

/// The request for one look (pure): always a press of the person's (`tap`); a picture is never sent on its own. The
/// question goes as typed; `project` carries the connected folder's files for this look ([`Folder::files_for`]).
pub fn request(question: &str, frame: Option<Encoded>, window: Option<&Picked>, project: Option<ScreenProject>) -> ScreenHelp {
    let typed: String = question.trim().chars().take(MAX_QUESTION).collect();
    let question = (!typed.is_empty()).then_some(typed);
    let frame = frame.zip(window).map(|(f, w)| ScreenFrame {
        media_type: "image/jpeg".into(),
        data: f.data,
        width: f.width,
        height: f.height,
        source: w.title.chars().take(200).collect(),
        screen_of: match w.kind {
            Kind::Window => "me".into(),
            Kind::Meeting => "other".into(),
        },
    });
    ScreenHelp { question, turn_id: None, intent: "auto".into(), trigger: "tap".into(), frame, project }
}

/// What a look takes from the connected folder (pure but for reading the files): the pinned files and the ones the
/// window and the question name, whole, never a secret's ([`Folder::files_for`]). None (a plain look, not a Go deeper)
/// without a folder, when no file is named, or when no Go deeper is left for them (`files_off`).
pub fn project_for(folder: Option<&Folder>, files_off: bool, question: &str, title: &str, pinned: &[String]) -> Option<ScreenProject> {
    let files = folder.filter(|_| !files_off).map(|f| f.files_for(question, title, pinned)).unwrap_or_default();
    (!files.is_empty()).then_some(ScreenProject { connected: true, files })
}

// ---- The app's side ----------------------------------------------------------------------------------------------

static HELPER: LazyLock<Mutex<Helper>> = LazyLock::new(Mutex::default);

fn helper() -> MutexGuard<'static, Helper> {
    HELPER.lock().unwrap_or_else(|p| p.into_inner())
}

/// The helper, following the session that runs now.
fn current(app: &AppHandle) -> MutexGuard<'static, Helper> {
    let session = app.state::<crate::AppState>().assist.session_id();
    let mut h = helper();
    h.follow(session.as_deref());
    h
}

fn flag_on(app: &AppHandle, name: &str) -> bool {
    crate::ui_flags::cached(&app.state::<crate::AppState>()).is_on(name)
}

fn permission(app: &AppHandle) -> bool {
    app.state::<crate::AppState>().screens.system().permission()
}

/// The panel's state now.
pub fn state(app: &AppHandle) -> HelpState {
    let permission = permission(app);
    current(app).state(permission)
}

fn emit_state(app: &AppHandle) {
    let _ = app.emit(EVENT, state(app));
}

fn note(app: &AppHandle, notice: &str) -> HelpState {
    current(app).note(notice);
    emit_state(app);
    state(app)
}

fn excluded(app: &AppHandle) -> Vec<String> {
    app.state::<crate::AppState>().settings().screen_excluded_apps
}

/// The person shares their screen now (the share-bar watcher saw a bar).
fn person_shares(app: &AppHandle) -> bool {
    app.try_state::<crate::privacy::Privacy>().is_some_and(|p| p.share_seen.lock().unwrap_or_else(|e| e.into_inner()).is_some())
}

fn listed(app: &AppHandle) -> (Vec<SysWindow>, Vec<Pickable>) {
    let state = app.state::<crate::AppState>();
    let meeting = state.detect.meeting();
    let windows = state.screens.system().windows(meeting.as_ref());
    let pickable = crate::screens::platform::pickable(&windows, &excluded(app));
    (windows, pickable)
}

/// The windows the person may pick now (blocking: the system lists them).
pub fn windows(app: &AppHandle) -> Vec<Pickable> {
    listed(app).1
}

/// Turns screen help on or off for this call (only while a session runs and the flag is on). On: asks macOS for
/// screen capture when it isn't allowed yet, picks the smart default window when none is picked, holds the shortcut and
/// starts sampling. Off: the sampling stops and the shortcut is let go.
pub fn set_on(app: &AppHandle, on: bool) -> AppResult<HelpState> {
    if on && !flag_on(app, FLAG) {
        return Err(AppError::msg(NOT_AVAILABLE));
    }
    if app.state::<crate::AppState>().assist.session_id().is_none() {
        return Err(AppError::msg(NOT_RUNNING));
    }
    current(app).set_on(on);
    if on {
        let app_state = app.state::<crate::AppState>();
        let system = app_state.screens.system();
        if !system.permission() {
            system.request_permission();
        }
        if current(app).window().is_none()
            && let Some(picked) = target_window(&app_state.settings().screen_help_target, &windows(app), person_shares(app))
        {
            current(app).pick(picked);
        }
        hold_hotkey(app);
        start_sampling(app);
    } else {
        let_go_hotkey(app);
    }
    emit_state(app);
    Ok(state(app))
}

/// A session started: screen help comes on when the prep's switch asked for it (Settings `assist_screen_help`), and with
/// it the call's keys ([`hold_hotkey`]); a call without screen help holds none.
pub fn session_started(app: &AppHandle) {
    if app.state::<crate::AppState>().settings().assist_screen_help && flag_on(app, FLAG) {
        let app = app.clone();
        tauri::async_runtime::spawn_blocking(move || {
            let _ = set_on(&app, true);
        });
    }
}

/// The person picked a window from the app's list: found again now, never an excluded app.
pub fn pick(app: &AppHandle, id: isize) -> AppResult<HelpState> {
    let listed = windows(app);
    let found = listed.iter().find(|p| p.id == id).ok_or_else(|| AppError::msg(WINDOW_GONE))?;
    let kind = if found.meeting { Kind::Meeting } else { Kind::Window };
    current(app).pick(Picked { kind, id: found.id, title: found.title.clone(), app: found.app.clone() });
    start_sampling(app);
    emit_state(app);
    Ok(state(app))
}

/// The system's own picker (blocking while it is open). Cancelled: nothing changes. No system picker, or it failed:
/// `Err`, and the card offers the app's list instead.
pub fn pick_with_system(app: &AppHandle) -> AppResult<HelpState> {
    let excluded = excluded(app);
    let app_state = app.state::<crate::AppState>();
    let system = app_state.screens.system();
    let Some(pick) = system.system_pick(&excluded).map_err(AppError::msg)? else { return Ok(state(app)) };
    let (windows, _) = listed(app);
    match crate::screens::platform::picked_window(&pick, &windows, &excluded) {
        Ok(found) => {
            let kind = if found.meeting { Kind::Meeting } else { Kind::Window };
            current(app).pick(Picked { kind, id: found.id, title: found.title, app: found.app });
            start_sampling(app);
            emit_state(app);
            Ok(state(app))
        }
        Err(why) => Ok(note(app, why)),
    }
}

/// The window to capture now: a picked window still there (with its title now), or the meeting window found again.
fn resolve(app: &AppHandle, picked: &Picked) -> Result<(Target, Picked), &'static str> {
    let state = app.state::<crate::AppState>();
    let excluded = excluded(app);
    let (windows, listed) = listed(app);
    match picked.kind {
        Kind::Window => {
            if windows.iter().any(|w| w.id == picked.id && crate::screens::privacy::is_excluded(&w.facts.process, &excluded)) {
                return Err(crate::screens::platform::KEPT_OUT);
            }
            let now = listed.iter().find(|p| p.id == picked.id).ok_or(WINDOW_GONE)?;
            Ok((Target::Window(now.id), Picked { title: now.title.clone(), ..picked.clone() }))
        }
        Kind::Meeting => {
            let settings = state.settings();
            let meeting = state.detect.meeting();
            let wanted = crate::screens::platform::Wanted { mode: crate::screens::privacy::MEETING_WINDOW, meeting: meeting.as_ref(), excluded: &excluded, site_rules: &settings.site_rules };
            match state.screens.system().find_target(&wanted) {
                Ok(Target::Window(id)) => {
                    let title = listed.iter().find(|p| p.id == id).map_or_else(|| picked.title.clone(), |p| p.title.clone());
                    Ok((Target::Window(id), Picked { id, title, ..picked.clone() }))
                }
                _ => {
                    // No meeting known any more: the window picked, if it is still there.
                    let now = listed.iter().find(|p| p.id == picked.id).ok_or(WINDOW_GONE)?;
                    Ok((Target::Window(now.id), Picked { title: now.title.clone(), ..picked.clone() }))
                }
            }
        }
    }
}

/// The content area of a frame at its full size as a JPEG (in memory), for the text on it to be read before the picture
/// is made smaller; none when it can't be encoded.
fn full_size_jpeg(frame: &Frame) -> Option<Vec<u8>> {
    let (x, y, w, h) = content_area(frame);
    let area = frame.bgra.get(y as usize * frame.stride + x as usize * 4..)?;
    let rgb = crate::screens::encode::bgra_to_rgb(area, w, h, frame.stride, w, h);
    let mut jpeg = Vec::new();
    let encoder = image::codecs::jpeg::JpegEncoder::new_with_quality(&mut jpeg, 90);
    image::ImageEncoder::write_image(encoder, &rgb, w, h, image::ExtendedColorType::Rgb8).ok()?;
    Some(jpeg)
}

/// One look up to the moment it would go (blocking: captures, reads and encodes; never writes anything anywhere):
/// a test or exam page is refused (the window's title and app, the picked browser window's tab, `tab_on_test`, then the
/// text read on the full-size picture); the text, the question and the pinned files are checked for a secret's strong shape; the picture
/// goes out at most 1,280 px wide (Look closer: 1,920). `window` is the window found again now with its target; none for
/// a question without a picture. `read_text` reads the whole text on a picture (none: it couldn't be read).
#[allow(clippy::too_many_arguments)]
pub fn take_look(
    system: &dyn ScreenSystem,
    window: Option<(Target, &Picked)>,
    tab_on_test: bool,
    question: &str,
    project: Option<ScreenProject>,
    closer: bool,
    read_text: &dyn Fn(&[u8]) -> Option<String>,
) -> Looked {
    use crate::screens::secrets::looks_secret;
    let mut luma = None;
    let mut text: Option<Option<String>> = None;
    let frame = match window {
        None => None,
        Some((target, picked)) => {
            if at_assessment(&picked.title, &picked.app, tab_on_test, None) {
                return Looked::Refused(ASSESSMENT_REFUSED);
            }
            let Ok(frame) = capture(system, target, Duration::from_secs(3)) else { return Looked::Refused(CAPTURE_FAILED) };
            luma = Luma::from_bgra(&frame.bgra, frame.width as usize, frame.height as usize, frame.stride);
            // Read from the full-size picture, before it is made smaller (small text stays readable).
            let read = full_size_jpeg(&frame).and_then(|jpeg| read_text(&jpeg));
            if at_assessment("", "", false, read.as_deref()) {
                return Looked::Refused(ASSESSMENT_REFUSED);
            }
            text = Some(read);
            match encode_at(&frame, MAX_IMAGE, if closer { CLOSER_WIDTH } else { MAX_WIDTH }) {
                Ok(encoded) => Some(encoded),
                Err(why) => return Looked::Refused(why),
            }
        }
    };
    let secret = looks_secret(question)
        || project.as_ref().is_some_and(|p| p.files.iter().any(|f| looks_secret(&f.text)))
        || text.as_ref().is_some_and(|t| t.as_deref().is_some_and(looks_secret));
    let unread = matches!(text, Some(None));
    let with_folder = project.is_some();
    let ready = Box::new(Ready { message: request(question, frame, window.map(|(_, p)| p), project), luma, with_folder });
    if secret {
        Looked::AskFirst(Ask::Secret, ready)
    } else if unread {
        Looked::AskFirst(Ask::Unread, ready)
    } else {
        Looked::Ready(ready)
    }
}

/// Whether the picked browser window's tab is on a test site (on a Mac, only once the person let EchoLedger read tabs):
/// asked of the browser with [`test_tab_script`], which answers yes or no; never a private window's, never Safari's
/// or Arc's. Windows has the title only.
fn tab_on_test_site(app: &AppHandle, windows: &[SysWindow], picked: &Picked) -> bool {
    #[cfg(target_os = "macos")]
    {
        if !app.state::<crate::AppState>().settings().browser_automation {
            return false;
        }
        windows
            .iter()
            .find(|w| w.id == picked.id)
            .and_then(|w| w.bundle.as_deref())
            .and_then(crate::detect::classify::browser_script)
            .and_then(|(application, _)| test_tab_script(application, &picked.title))
            .is_some_and(|script| ask_browser(&script))
    }
    #[cfg(not(target_os = "macos"))]
    {
        let _ = (app, windows, picked);
        false
    }
}

/// Runs a yes-or-no script through Apple Events (`osascript`, within a second): only its "yes" counts.
#[cfg(target_os = "macos")]
fn ask_browser(script: &str) -> bool {
    use std::io::Read;
    use std::process::{Command, Stdio};
    let Ok(mut child) = Command::new("/usr/bin/osascript").arg("-e").arg(script).stdout(Stdio::piped()).stderr(Stdio::null()).spawn() else { return false };
    let deadline = Instant::now() + Duration::from_secs(1);
    loop {
        match child.try_wait() {
            Ok(Some(_)) => break,
            Ok(None) if Instant::now() < deadline => std::thread::sleep(Duration::from_millis(20)),
            _ => {
                let _ = child.kill();
                let _ = child.wait();
                return false;
            }
        }
    }
    let mut out = String::new();
    if let Some(mut stdout) = child.stdout.take() {
        let _ = stdout.read_to_string(&mut out);
    }
    tab_answer(&out)
}

/// What starts a look: always one of the person's presses. The other side's words never send a picture ([`heard`]).
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Trigger {
    Button,
    Hotkey,
    HelpNow,
}

impl Trigger {
    pub fn as_str(self) -> &'static str {
        match self {
            Trigger::Button => "button",
            Trigger::Hotkey => "hotkey",
            Trigger::HelpNow => "help_now",
        }
    }

    pub fn parse(word: &str) -> Option<Self> {
        Some(match word {
            "button" => Trigger::Button,
            "hotkey" => Trigger::Hotkey,
            "help_now" => Trigger::HelpNow,
            _ => return None,
        })
    }
}

/// One look, at a press of the person's (blocking: captures and encodes): a frame of the window (none when no window
/// is picked and the person typed a question), the question with the project's file names that may matter, and the
/// files they pinned go to the relay. Every problem is said on the panel; nothing is sent then.
pub fn look(app: &AppHandle, trigger: Trigger, question: &str) -> HelpState {
    look_with(app, trigger, question, Look::default())
}

/// How a look goes: Look closer (a larger picture, one more look), and Send anyway after the secrets question.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Look {
    pub closer: bool,
    pub send_anyway: bool,
}

/// [`look`] with its options. Send anyway sends exactly the look held for it ([`send_held`]).
pub fn look_with(app: &AppHandle, _trigger: Trigger, question: &str, how: Look) -> HelpState {
    if how.send_anyway {
        return send_held(app);
    }
    let Some((_, handle)) = app.state::<crate::AppState>().assist.current() else { return note(app, NOT_RUNNING) };
    let (picked, folder, pinned, files_off) = {
        let h = current(app);
        if !h.is_on() {
            return state(app);
        }
        if h.window().is_none() && question.trim().is_empty() {
            drop(h);
            return note(app, PICK_FIRST);
        }
        (h.window().cloned(), h.folder.clone().filter(|_| flag_on(app, FOLDER_FLAG)), h.pinned.clone(), h.files_off)
    };
    if let Err(why) = current(app).begin(Instant::now()) {
        return note(app, why);
    }
    emit_state(app);
    let fail = |why: &str| {
        current(app).abandon();
        note(app, why)
    };
    let (found, tab_on_test) = match &picked {
        None => (None, false),
        Some(picked) => {
            if !permission(app) {
                return fail(ALLOW_CAPTURE);
            }
            let (target, now) = match resolve(app, picked) {
                Ok(found) => found,
                Err(why) => return fail(why),
            };
            let tab_on_test = tab_on_test_site(app, &listed(app).0, &now);
            (Some((target, now)), tab_on_test)
        }
    };
    let title = found.as_ref().map(|(_, p)| p.title.clone()).unwrap_or_default();
    let project = project_for(folder.as_deref(), files_off, question, &title, &pinned);
    let app_state = app.state::<crate::AppState>();
    let looked = take_look(app_state.screens.system(), found.as_ref().map(|(t, p)| (*t, p)), tab_on_test, question, project, how.closer, &crate::screens::ocr::read_picture_whole);
    match looked {
        Looked::Refused(why) => fail(why),
        // A password or a key, or text that couldn't be checked: the card asks before anything goes.
        Looked::AskFirst(ask, ready) => {
            {
                let mut h = current(app);
                h.abandon();
                h.hold(ask, *ready);
            }
            emit_state(app);
            state(app)
        }
        Looked::Ready(ready) => send_look(app, &handle, *ready),
    }
}

/// Sends a look that is ready (the request already begun), and gives it up when no answer comes in time.
fn send_look(app: &AppHandle, handle: &super::client::AssistHandle, ready: Ready) -> HelpState {
    let fail = |why: &str| {
        current(app).abandon();
        note(app, why)
    };
    if ready.with_folder {
        current(app).with_folder();
    }
    // The connection may have dropped while the window was captured: nothing waits for the next one.
    if !current(app).connected {
        return fail(RECONNECTING);
    }
    if !handle.send(ClientMessage::ScreenHelp(Box::new(ready.message))) {
        return fail(NOT_RUNNING);
    }
    current(app).sent(ready.luma);
    // Given up when no answer came in time.
    let waiting = app.clone();
    tauri::async_runtime::spawn(async move {
        tokio::time::sleep(ANSWER_WAIT).await;
        let given_up = {
            let mut h = current(&waiting);
            let late = h.busy.as_ref().is_some_and(|w| w.at.elapsed() >= ANSWER_WAIT);
            if late {
                h.abandon();
            }
            late
        };
        if given_up {
            note(&waiting, NO_ANSWER);
        }
    });
    state(app)
}

/// Send anyway: exactly the look held for it (its picture, question and size), never a new capture. Nothing held (it
/// was dropped, or the call ended): nothing goes.
pub fn send_held(app: &AppHandle) -> HelpState {
    let Some((_, handle)) = app.state::<crate::AppState>().assist.current() else { return note(app, NOT_RUNNING) };
    let Some(held) = current(app).take_held() else { return state(app) };
    if let Err(why) = current(app).begin(Instant::now()) {
        return note(app, why);
    }
    emit_state(app);
    send_look(app, &handle, held.ready)
}

/// The person dropped the look held for Send anyway: it is forgotten.
pub fn drop_held(app: &AppHandle) -> HelpState {
    current(app).drop_held();
    emit_state(app);
    state(app)
}

/// A final line of the call: the other side's words pointing at the screen, with the window changed since the last
/// look, ask the person to press Look at screen. Nothing is ever sent without a press.
pub fn heard(app: &AppHandle, channel: crate::audio::types::Channel, text: &str) {
    if channel == crate::audio::types::Channel::Mic || !refers_to_screen(text) {
        return;
    }
    let nudged = {
        let mut h = current(app);
        let nudge = h.is_on() && h.window().is_some() && !h.is_busy() && h.available() && h.changed();
        if nudge {
            h.nudge_at = Some(Instant::now());
        }
        nudge
    };
    if nudged {
        emit_state(app);
        // The line goes by itself after a while.
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            tokio::time::sleep(NUDGE_FOR + Duration::from_millis(100)).await;
            emit_state(&app);
        });
    }
}

/// The card's Help me now while screen help looks at a window: the look goes instead (it answers the question with the
/// screen). False when screen help can't take it, and Help me now goes as it is.
pub fn takes_help_now(app: &AppHandle) -> bool {
    let h = current(app);
    h.is_on() && h.window().is_some() && h.available() && !h.is_busy() && h.connected
}

/// The connection of session `id` dropped.
pub fn disconnected(app: &AppHandle, id: &str) {
    let mut h = helper();
    if h.session() == Some(id) {
        h.disconnected();
        drop(h);
        emit_state(app);
    }
}

/// A screen help request of session `id` left with `seq`.
pub fn sent_as(app: &AppHandle, id: &str, seq: u64) {
    let _ = app;
    let mut h = helper();
    if h.session() == Some(id) {
        h.sent_as(seq);
    }
}

/// The shortcuts a call holds (pure): Help me now and Look at screen while a session runs with screen help on; none
/// otherwise (a global key held all the time would take it from every other app).
pub fn live_keys(session: bool, screen_help_on: bool) -> Vec<crate::shortcuts::Action> {
    use crate::shortcuts::Action;
    if session && screen_help_on { vec![Action::HelpNow, Action::LookAtScreen] } else { Vec::new() }
}

/// What holds and lets go of the call's global keys: the app's shortcuts ([`AppKeys`]), a fake in the tests.
pub trait LiveKeys {
    fn register_key(&self, action: crate::shortcuts::Action) -> crate::shortcuts::Held;
    fn unregister_key(&self, action: crate::shortcuts::Action);
}

/// The app's global shortcuts.
pub struct AppKeys<'a>(pub &'a AppHandle);

impl LiveKeys for AppKeys<'_> {
    fn register_key(&self, action: crate::shortcuts::Action) -> crate::shortcuts::Held {
        crate::shortcuts::register_live_only(self.0, action)
    }
    fn unregister_key(&self, action: crate::shortcuts::Action) {
        crate::shortcuts::unregister_live_only(self.0, action);
    }
}

/// The call's keys as they were held: Look at screen's as people read them, and whether Help me now's are taken.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct HeldKeys {
    pub look: Option<String>,
    pub help_now_taken: bool,
}

/// Holds the call's keys while `running` says the call (with screen help on) goes on: checked before registering and
/// again right after, so a call that ended meanwhile leaves nothing held.
pub fn hold_keys(keys: &dyn LiveKeys, running: &dyn Fn() -> bool) -> HeldKeys {
    use crate::shortcuts::{Action, Held};
    let mut held = HeldKeys::default();
    if !running() {
        return held;
    }
    for action in live_keys(true, true) {
        match (action, keys.register_key(action)) {
            (Action::LookAtScreen, got) => held.look = got.label(),
            (Action::HelpNow, got) => held.help_now_taken = got == Held::Taken,
            _ => {}
        }
    }
    if !running() {
        let_go_keys(keys);
        return HeldKeys::default();
    }
    held
}

/// Lets go of the call's keys.
pub fn let_go_keys(keys: &dyn LiveKeys) {
    for action in live_keys(true, true) {
        keys.unregister_key(action);
    }
}

/// Whether the end of session `ended` lets go of the call's keys (pure): always, unless screen help now follows another
/// call that holds them (a newer session already took over).
pub fn lets_go_at_end(following: Option<&str>, ended: &str, held_by_following: bool) -> bool {
    following.is_none_or(|id| id == ended) || !held_by_following
}

/// Session `id` ended: everything of its screen help is forgotten (a look held for Send anyway too), and the call's keys
/// let go, also when screen help never followed this session.
pub fn session_ended(app: &AppHandle, id: &str) {
    let (followed, let_go) = {
        let mut h = helper();
        let let_go = lets_go_at_end(h.session(), id, h.hotkey.is_some() || h.is_on());
        let followed = h.session() == Some(id);
        if followed {
            h.follow(None);
        }
        (followed, let_go)
    };
    // Let go on a worker: unregistering waits for the main thread, and the caller may hold the session's lock.
    if let_go {
        let app_for_keys = app.clone();
        tauri::async_runtime::spawn_blocking(move || let_go_keys(&AppKeys(&app_for_keys)));
    }
    if followed {
        emit_state(app);
    }
}

/// What the relay of session `id` said, for screen help first ([`Helper::route`]); the panel hears its state when it
/// changed.
pub fn route(app: &AppHandle, id: &str, message: &ServerMessage) -> Route {
    let routed = {
        let mut h = helper();
        if h.session() != Some(id) {
            h.follow(Some(id));
        }
        h.route(message)
    };
    let screen = matches!(message, ServerMessage::Ready(_) | ServerMessage::ScreenAnswer(_)) || routed != Route::Card;
    if screen {
        emit_state(app);
    }
    routed
}

// ---- Sampling ------------------------------------------------------------------------------------------------------

fn start_sampling(app: &AppHandle) {
    let session = {
        let mut h = current(app);
        if h.running || !h.is_on() {
            return;
        }
        h.running = true;
        h.session().map(str::to_string)
    };
    let app = app.clone();
    std::thread::Builder::new()
        .name("screen-help".into())
        .spawn(move || {
            run(&app, session.as_deref());
            // The shortcut is let go only when this call's screen help still holds it.
            let owned = {
                let h = current(&app);
                h.session() == session.as_deref() && h.hotkey.is_some() && !h.is_on()
            };
            if owned {
                let_go_hotkey(&app);
            }
        })
        .ok();
}

/// Once a second while screen help is on in this call: a small sample of the window, kept only as brightness cells to
/// tell whether it changed. The window is found again among the windows every [`RELIST_EVERY`] (listing them costs
/// more than a sample). A window that closed is said once. Ends with the call, when screen help is turned off, or when
/// the server turns its flag off (screen help goes off then).
fn run(app: &AppHandle, session: Option<&str>) {
    let app_state = app.state::<crate::AppState>();
    let system = app_state.screens.system();
    system.thread_init();
    let mut open: Option<(isize, Box<dyn crate::screens::platform::Grab>)> = None;
    let mut resolved: Option<(Picked, isize, String, Instant)> = None;
    let mut misses = 0;
    loop {
        std::thread::sleep(SAMPLE_EVERY);
        let flag = flag_on(app, FLAG);
        let picked = {
            let mut h = current(app);
            if h.session() == session && h.is_on() && !flag {
                h.set_on(false);
            }
            if h.session() != session || !h.is_on() {
                if h.session() == session {
                    h.running = false;
                }
                drop(h);
                if !flag {
                    emit_state(app);
                }
                return;
            }
            h.window().cloned()
        };
        let Some(picked) = picked else { continue };
        let cached = resolved.as_ref().filter(|(p, _, _, at)| *p == picked && at.elapsed() < RELIST_EVERY).map(|(_, id, title, _)| (*id, title.clone()));
        let target = match cached.clone().map(Ok).unwrap_or_else(|| resolve(app, &picked).and_then(|(t, now)| match t {
            Target::Window(id) => Ok((id, now.title)),
            Target::Display(_) => Err(WINDOW_GONE),
        })) {
            Ok((id, title)) => {
                if cached.is_none() {
                    resolved = Some((picked.clone(), id, title.clone(), Instant::now()));
                }
                // A test or exam page (its title now) or a proctoring app: not even sampled.
                if at_assessment(&title, &picked.app, false, None) {
                    open = None;
                    continue;
                }
                id
            }
            Err(why) => {
                misses += 1;
                if misses == 3 {
                    note(app, why);
                }
                open = None;
                resolved = None;
                continue;
            }
        };
        misses = 0;
        if open.as_ref().map(|(id, _)| *id) != Some(target) {
            open = system.open(Target::Window(target)).ok().map(|g| (target, g));
        }
        let Some((_, grab)) = open.as_mut() else { continue };
        if let Ok(Some(frame)) = grab.grab()
            && let Some(luma) = Luma::from_bgra(&frame.bgra, frame.width as usize, frame.height as usize, frame.stride)
        {
            current(app).sampled(luma);
        }
    }
}

// ---- The shortcut ------------------------------------------------------------------------------------------------

/// The call's keys (Help me now and Look at screen), held only while screen help is on in this call: on a worker (it
/// waits for the main thread), the call checked before and right after registering ([`hold_keys`]).
fn hold_hotkey(app: &AppHandle) {
    let session = current(app).session().map(str::to_string);
    let app = app.clone();
    tauri::async_runtime::spawn_blocking(move || {
        let running = || {
            let now = app.state::<crate::AppState>().assist.session_id();
            let h = helper();
            now.is_some() && now == session && h.session() == session.as_deref() && h.is_on()
        };
        let held = hold_keys(&AppKeys(&app), &running);
        {
            let mut h = helper();
            if h.session() == session.as_deref() {
                h.hotkey = held.look;
                h.help_keys_taken = held.help_now_taken;
            }
        }
        emit_state(&app);
    });
}

fn let_go_hotkey(app: &AppHandle) {
    {
        let mut h = helper();
        h.hotkey = None;
        h.help_keys_taken = false;
    }
    let app = app.clone();
    tauri::async_runtime::spawn_blocking(move || let_go_keys(&AppKeys(&app)));
}

/// The keys changed in Settings (or were reset): a call with screen help on holds the new ones at once.
pub fn keys_changed(app: &AppHandle) {
    let running = app.state::<crate::AppState>().assist.session_id();
    let on = {
        let h = helper();
        h.is_on() && running.is_some() && h.session() == running.as_deref()
    };
    if on {
        hold_hotkey(app);
    }
}

/// The shortcut was pressed.
pub fn hotkey_pressed(app: &AppHandle) {
    look(app, Trigger::Hotkey, "");
}

// ---- The project folder ------------------------------------------------------------------------------------------

/// Connects the folder the person picked (listed on a worker thread); only while screen help is on and the
/// `ca_project_folder` flag is on.
pub fn connect_folder(app: &AppHandle, path: &std::path::Path) -> AppResult<HelpState> {
    folder_allowed(app)?;
    if !current(app).is_on() {
        return Err(AppError::msg(NOT_AVAILABLE));
    }
    let folder = Folder::index(path).map_err(AppError::msg)?;
    {
        let mut h = current(app);
        h.folder = Some(Arc::new(folder));
        h.pinned.clear();
        // Another folder: the edits and the undo of the last one are not for it.
        h.edits.clear();
        h.done.clear();
        h.notice = None;
    }
    emit_state(app);
    Ok(state(app))
}

pub fn forget_folder(app: &AppHandle) -> HelpState {
    {
        let mut h = current(app);
        h.folder = None;
        h.pinned.clear();
        h.done.clear();
    }
    emit_state(app);
    state(app)
}

/// The project folder may be used: both flags on.
fn folder_allowed(app: &AppHandle) -> AppResult<()> {
    if flag_on(app, FLAG) && flag_on(app, FOLDER_FLAG) {
        Ok(())
    } else {
        Err(AppError::msg("Connecting a project folder isn't available yet."))
    }
}

pub fn search(app: &AppHandle, query: &str) -> Vec<Hit> {
    if folder_allowed(app).is_err() {
        return Vec::new();
    }
    let folder = current(app).folder.clone();
    folder.map(|f| f.search(query, 30)).unwrap_or_default()
}

/// Pins a file to go with the next questions (at most 8), or unpins it.
pub fn pin(app: &AppHandle, path: &str, pinned: bool) -> HelpState {
    {
        let mut h = current(app);
        let listed = h.folder.as_ref().is_some_and(|f| f.files().iter().any(|p| p == path));
        h.pinned.retain(|p| p != path);
        if pinned && listed {
            h.pinned.push(path.to_string());
            if h.pinned.len() > super::project::FILES_PER_QUESTION {
                h.pinned.remove(0);
            }
        }
    }
    emit_state(app);
    state(app)
}

fn folder_and_edits(app: &AppHandle, request_id: &str) -> AppResult<(Arc<Folder>, Vec<Edit>)> {
    let h = current(app);
    let folder = h.folder.clone().ok_or_else(|| AppError::msg("Connect your project folder first."))?;
    let edits = h.edits(request_id).ok_or_else(|| AppError::msg(NOTHING_TO_APPLY))?.to_vec();
    Ok((folder, edits))
}

/// Whether an answer's edits can be applied as the files are now; the reason when not.
pub fn check(app: &AppHandle, request_id: &str) -> Option<String> {
    match folder_and_edits(app, request_id) {
        Ok((folder, edits)) => folder.check(&edits).err(),
        Err(e) => Some(e.to_string()),
    }
}

/// What Apply would write for an answer, before it is applied (the panel's diff), with the hash Apply names: the
/// edits' and every file's as shown ([`super::project::Folder::preview`]).
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Preview {
    pub hash: String,
    /// Each file as it is now and after the change; none when it can't be applied as the files are now.
    pub files: Vec<super::project::FileChange>,
    /// Why it can't be applied as the files are now (the panel shows the edits with Copy only then).
    pub reason: Option<String>,
}

/// The diff of an answer's edits against the connected folder as it is now (reads the files, writes nothing).
pub fn preview(app: &AppHandle, request_id: &str) -> AppResult<Preview> {
    folder_allowed(app)?;
    let (folder, edits) = folder_and_edits(app, request_id)?;
    Ok(match folder.preview(&edits) {
        Ok(shown) => Preview { hash: shown.hash, files: shown.files, reason: None },
        Err(reason) => Preview { hash: String::new(), files: Vec::new(), reason: Some(reason) },
    })
}

/// The person's Apply: the answer's edits written to the connected folder, all or none, after a copy of every file
/// they replace in `.echoledger/undo/` (Undo puts it back). `shown` is the hash of the diff the panel showed
/// ([`preview`]): a file saved since it was shown is never written over.
pub fn apply(app: &AppHandle, request_id: &str, shown: &str, confirmed: bool) -> AppResult<Vec<String>> {
    if !valid_id(request_id) {
        return Err(AppError::msg(NOTHING_TO_APPLY));
    }
    folder_allowed(app)?;
    let (folder, edits) = folder_and_edits(app, request_id)?;
    // A file tools run on their own, or a dot file: only after the person's second click.
    if !confirmed && super::project::edits_need_confirm(&edits) {
        return Err(AppError::msg(CONFIRM));
    }
    let applied = folder.apply_shown(&edits, request_id, shown).map_err(AppError::msg)?;
    let written = applied.written();
    {
        let mut h = current(app);
        h.done.retain(|d| d.id != request_id);
        h.done.push(Done { id: request_id.to_string(), applied });
    }
    emit_state(app);
    Ok(written)
}

/// Undo of an Apply: the files as they were before, unless they changed since.
pub fn undo(app: &AppHandle, request_id: &str) -> AppResult<()> {
    folder_allowed(app)?;
    let (folder, done) = {
        let h = current(app);
        let folder = h.folder.clone().ok_or_else(|| AppError::msg("Connect your project folder first."))?;
        let done = h.done.iter().find(|d| d.id == request_id).cloned().ok_or_else(|| AppError::msg("There's nothing to undo."))?;
        (folder, done)
    };
    folder.undo(&done.applied).map_err(AppError::msg)?;
    current(app).done.retain(|d| d.id != request_id);
    emit_state(app);
    Ok(())
}

/// The plans, in the main window (the card's upgrade line).
pub fn open_plans(app: &AppHandle) {
    crate::tray::show_main(app);
    let payload = crate::commands::NavigatePayload { view: "settings".into(), pending_id: None, rename: false, recording_id: None, link: None, section: Some("plan".into()) };
    crate::lifecycle::emit(app, crate::lifecycle::MAIN, "main:navigate", payload);
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::assist::protocol::{CodeBlock, PlanItem, RelayError, SuggestionEnd, SuggestionStart};
    use crate::screens::platform::{Grab, Wanted};
    use crate::screens::privacy::HoldReason;

    fn frame(width: u32, height: u32, paint: impl Fn(u32, u32) -> [u8; 3]) -> Frame {
        let mut bgra = Vec::with_capacity((width * height * 4) as usize);
        for y in 0..height {
            for x in 0..width {
                let [r, g, b] = paint(x, y);
                bgra.extend_from_slice(&[b, g, r, 255]);
            }
        }
        Frame { width, height, stride: width as usize * 4, bgra }
    }

    /// Dark "code" lines on a light page in the middle of a flat grey window.
    fn code_window(width: u32, height: u32) -> Frame {
        frame(width, height, |x, y| {
            let inside = x >= width / 8 && x < width - width / 8 && y >= height / 10 && y < height - height / 10;
            if !inside {
                [60, 60, 60]
            } else if (y / 12) % 2 == 0 && (x / 7) % 3 != 0 {
                [30, 30, 120]
            } else {
                [250, 250, 250]
            }
        })
    }

    #[test]
    fn the_other_side_s_words_count_only_when_they_clearly_point_at_the_screen() {
        for line in [
            "Can you explain this code?",
            "What does this function return?",
            "So what's on my screen right now",
            "Yeh code kya kar raha hai?",
            "is page mein login kahan hai",
            "screen pe dekho, yeh error kyun aa raha hai",
            "یہ کوڈ کیا کرتا ہے؟",
            "Explain this, please.",
        ] {
            assert!(refers_to_screen(line), "{line}");
        }
        for line in ["What is your notice period?", "This codec is old", "Tell me about yourself", "I'll share the code later", "", "screens are fine"] {
            assert!(!refers_to_screen(line), "{line}");
        }
    }

    #[test]
    fn test_and_exam_pages_are_never_looked_at() {
        for title in [
            "Question 3 - HackerRank - Google Chrome",
            "codility.com — Microsoft Edge",
            "CoderPad Interview",
            "CodeSignal Pre-Screen",
            "LeetCode Assessment - Arc",
            "HireVue | Interview",
            "Online test · hackerearth.com",
            "Karat Interview",
            "ProctorU",
        ] {
            assert!(is_assessment(title), "{title}");
        }
        for title in ["UserController.php - shop-admin - Visual Studio Code", "Zoom Meeting", "LeetCode - Two Sum", "Karate class schedule", "Google Meet"] {
            assert!(!is_assessment(title), "{title}");
        }
        // A plain title, with the test in the browser's active tab or read on the picture: still refused.
        let plain = "Untitled - Google Chrome";
        assert!(!at_assessment(plain, "Google Chrome", false, None));
        assert!(at_assessment(plain, "Google Chrome", true, None), "the picked window's tab is on a test site");
        assert!(at_assessment(plain, "Google Chrome", false, Some("Question 2 of 5\nhackerrank.com/tests/abc/questions\nTime left 42:10")), "the host on the picture");
        assert!(at_assessment(plain, "Safari", false, Some("https://leetcode.com/assessment/7f3/")), "LeetCode's assessments");
        // Hosts only on the picture and in tabs: code or a page that names a site is not a test.
        for text in [
            "// Solved on HackerRank, now in our codebase",
            "$client = new CoderPadClient();",
            "leetcode.com/problems/two-sum",
            "nothackerrank.com",
            "See the HireVue docs",
        ] {
            assert!(!at_assessment(plain, "Code", false, Some(text)), "{text}");
        }
        // Lockdown browsers and proctoring apps, by their names.
        for app in ["LockDown Browser", "Respondus LockDown Browser", "Safe Exam Browser", "SafeExamBrowser", "Examplify", "Proctorio", "Honorlock", "Pearson OnVUE"] {
            assert!(at_assessment("Exam", app, false, None), "{app}");
        }
        assert!(at_assessment("Safe Exam Browser - Quiz 3", "SEB", false, None), "or its window's title");
        for app in ["Visual Studio Code", "Google Chrome", "Exam Prep Notes", "Zoom"] {
            assert!(!is_proctoring(app), "{app}");
        }
    }

    #[test]
    fn the_tab_check_asks_one_normal_window_and_no_address_comes_back() {
        let script = test_tab_script("Google Chrome", "Question 3 - HackerRank").expect("Chrome tells its private windows apart");
        // Private windows filtered out; the picked window found by its active tab's title; one window only.
        assert!(script.contains(r#"repeat with w in (every window whose mode is "normal")"#), "{script}");
        assert!(!script.contains("incognito") && !script.contains("of every window\n"), "{script}");
        assert!(script.contains(r#"if t is not "" and "Question 3 - HackerRank" starts with t then"#), "{script}");
        // Every answer is yes or no: the address stays inside the browser's script, never returned or kept.
        for line in script.lines().filter(|l| l.contains("return")) {
            assert!(line.ends_with(r#"return "yes""#) || line.ends_with(r#"return "no""#), "{line}");
        }
        assert_eq!(script.matches("URL of").count(), 1, "one address read, the picked window's");
        // The hosts come from the test sites; LeetCode only at /assessment.
        for site in ASSESSMENT_SITES {
            let host = site.split('/').next().unwrap();
            assert!(script.contains(&format!(r#"h is "{host}" or h ends with ".{host}""#)), "{site}");
        }
        assert!(script.contains(r#"item 4 of parts is "assessment""#));
        for browser in ["Microsoft Edge", "Brave Browser"] {
            assert!(test_tab_script(browser, "Quiz").is_some(), "{browser}");
        }
        // Safari and Arc can't say which windows are private: no address is read; nor for a window without a title.
        assert_eq!(test_tab_script("Safari", "Quiz"), None);
        assert_eq!(test_tab_script("Arc", "Quiz"), None);
        assert_eq!(test_tab_script("Google Chrome", "  "), None);
        // A title is text in the script, never script.
        let odd = test_tab_script("Google Chrome", "Say \"hi\" \\ there\nend tell").unwrap();
        assert!(odd.contains(r#""Say \"hi\" \\ there end tell" starts with t"#), "{odd}");
        // Only "yes" is a test page.
        assert!(tab_answer("yes\n"));
        assert!(!tab_answer("no") && !tab_answer("") && !tab_answer("https://www.hackerrank.com/tests/x"));
    }

    /// A code window of this size, the same at every grab.
    struct Showing(u32, u32);
    impl Grab for Showing {
        fn target(&self) -> Target {
            Target::Window(1)
        }
        fn grab(&mut self) -> Result<Option<Frame>, String> {
            Ok(Some(code_window(self.0, self.1)))
        }
    }
    struct Shows(u32, u32);
    impl ScreenSystem for Shows {
        fn supported(&self) -> bool {
            true
        }
        fn borderless(&self) -> bool {
            true
        }
        fn permission(&self) -> bool {
            true
        }
        fn request_permission(&self) -> bool {
            true
        }
        fn find_target(&self, _: &Wanted<'_>) -> Result<Target, HoldReason> {
            Ok(Target::Window(1))
        }
        fn open(&self, _: Target) -> Result<Box<dyn Grab>, String> {
            Ok(Box::new(Showing(self.0, self.1)))
        }
    }

    fn editor_window() -> Picked {
        Picked { kind: Kind::Window, id: 1, title: "orders.php - shop - Visual Studio Code".into(), app: "Code".into() }
    }

    #[test]
    fn a_look_is_checked_on_the_whole_full_size_screen_before_anything_goes() {
        let system = Shows(2880, 1800);
        let window = editor_window();
        let look = |text: Option<&str>, question: &str, closer: bool| {
            let text = text.map(str::to_string);
            let sizes = std::cell::RefCell::new(Vec::new());
            let read = |jpeg: &[u8]| {
                let image = image::load_from_memory(jpeg).unwrap();
                sizes.borrow_mut().push(image.width());
                text.clone()
            };
            let looked = take_look(&system, Some((Target::Window(1), &window)), false, question, None, closer, &read);
            (looked, sizes.into_inner())
        };
        // Read from the full-size picture (the content area, 2,160 px wide), not the one that goes (1,280 px).
        let (looked, read_at) = look(Some("fn main() {}"), "What does this do?", false);
        assert!(read_at.iter().all(|w| *w > MAX_WIDTH), "{read_at:?}");
        let Looked::Ready(ready) = looked else { panic!("{looked:?}") };
        assert!(ready.message.frame.as_ref().is_some_and(|f| f.width <= MAX_WIDTH));
        let (looked, _) = look(Some("fn main() {}"), "", true);
        let Looked::Ready(ready) = looked else { panic!("{looked:?}") };
        assert!(ready.message.frame.as_ref().is_some_and(|f| f.width > MAX_WIDTH && f.width <= CLOSER_WIDTH), "Look closer");
        // A key far down the screen (past the 4,000 characters a kept screen's text stops at) asks first.
        let long = format!("{}\nDB_PASSWORD={}", "let x = 1;\n".repeat(600), "hunter2!");
        assert!(matches!(look(Some(&long), "", false).0, Looked::AskFirst(Ask::Secret, _)));
        // Text that couldn't be read is never sent unchecked.
        assert!(matches!(look(None, "", false).0, Looked::AskFirst(Ask::Unread, _)));
        // A test site's host on the picture: refused, nothing held.
        assert!(matches!(look(Some("www.hackerrank.com/tests/x"), "", false).0, Looked::Refused(ASSESSMENT_REFUSED)));
        // The window's title, before anything is captured.
        let exam = Picked { title: "CoderPad Interview".into(), ..editor_window() };
        let never = |_: &[u8]| -> Option<String> { panic!("never captured") };
        assert!(matches!(take_look(&system, Some((Target::Window(1), &exam)), false, "", None, false, &never), Looked::Refused(ASSESSMENT_REFUSED)));
        // A typed question alone: no picture, no text to read.
        assert!(matches!(take_look(&system, None, false, "Write a query for unpaid orders", None, false, &never), Looked::Ready(_)));
    }

    #[test]
    fn send_anyway_sends_exactly_the_held_look_and_nothing_once_it_is_dropped() {
        let system = Shows(640, 400);
        let window = editor_window();
        let read = |_: &[u8]| Some(format!("{}_{}_{}", "sk", "live", "0123456789abcdefghij"));
        let Looked::AskFirst(ask, ready) = take_look(&system, Some((Target::Window(1), &window)), false, "Why does this fail?", None, true, &read) else { panic!() };
        let sent = ClientMessage::ScreenHelp(Box::new(request("Why does this fail?", None, None, None))).frame(1);
        let mut h = on_helper();
        let picture = ready.message.frame.as_ref().map(|f| f.data.clone());
        h.hold(ask, *ready);
        assert!(h.state(true).secret_pending && !h.state(true).unread);
        let held = h.take_held().expect("held for Send anyway");
        assert_eq!(held.ready.message.frame.as_ref().map(|f| f.data.clone()), picture, "the same picture, not a new one");
        assert_eq!(held.ready.message.question.as_deref(), Some("Why does this fail?"));
        assert_ne!(ClientMessage::ScreenHelp(Box::new(held.ready.message)).frame(1), sent);
        assert!(h.take_held().is_none(), "sent once");
        // Dropped, another window picked, another look started or screen help off: nothing is held.
        let again = || match take_look(&system, Some((Target::Window(1), &window)), false, "", None, false, &read) {
            Looked::AskFirst(ask, ready) => (ask, *ready),
            other => panic!("{other:?}"),
        };
        for end in 0..4 {
            let (ask, ready) = again();
            h.hold(ask, ready);
            match end {
                0 => h.drop_held(),
                1 => h.pick(editor_window()),
                2 => h.begin(Instant::now()).map(|_| h.abandon()).unwrap(),
                _ => h.set_on(false),
            }
            assert!(h.take_held().is_none() && !h.state(true).secret_pending, "{end}");
            h.set_on(true);
        }
        // The call ends: forgotten with everything else.
        let (ask, ready) = again();
        h.hold(ask, ready);
        h.follow(Some("next"));
        assert!(h.take_held().is_none());
    }

    /// The keys a fake holds, in order: what was held and let go.
    #[derive(Default)]
    struct FakeKeys {
        calls: std::cell::RefCell<Vec<String>>,
        taken: Vec<crate::shortcuts::Action>,
    }
    impl LiveKeys for FakeKeys {
        fn register_key(&self, action: crate::shortcuts::Action) -> crate::shortcuts::Held {
            self.calls.borrow_mut().push(format!("hold {action:?}"));
            if self.taken.contains(&action) { crate::shortcuts::Held::Taken } else { crate::shortcuts::Held::Keys(format!("{action:?} keys")) }
        }
        fn unregister_key(&self, action: crate::shortcuts::Action) {
            self.calls.borrow_mut().push(format!("let go {action:?}"));
        }
    }

    #[test]
    fn the_call_s_keys_are_held_only_while_it_runs_and_let_go_when_it_ends() {
        use crate::shortcuts::Action;
        // The call runs with screen help on: both held, Look at screen's keys shown.
        let keys = FakeKeys::default();
        let held = hold_keys(&keys, &|| true);
        assert_eq!(keys.calls.borrow().as_slice(), ["hold HelpNow", "hold LookAtScreen"]);
        assert_eq!(held, HeldKeys { look: Some("LookAtScreen keys".into()), help_now_taken: false });
        // Ended before the worker ran: nothing held.
        let keys = FakeKeys::default();
        assert_eq!(hold_keys(&keys, &|| false), HeldKeys::default());
        assert!(keys.calls.borrow().is_empty());
        // Ended while the keys were registered: let go again at once.
        let keys = FakeKeys::default();
        let checks = std::cell::Cell::new(0);
        let running = || {
            checks.set(checks.get() + 1);
            checks.get() == 1
        };
        assert_eq!(hold_keys(&keys, &running), HeldKeys::default());
        assert_eq!(keys.calls.borrow().as_slice(), ["hold HelpNow", "hold LookAtScreen", "let go HelpNow", "let go LookAtScreen"]);
        // Help me now's keys taken by another app: said on the panel.
        let keys = FakeKeys { taken: vec![Action::HelpNow], ..FakeKeys::default() };
        assert!(hold_keys(&keys, &|| true).help_now_taken);
        let mut h = on_helper();
        h.help_keys_taken = true;
        assert!(h.state(true).help_keys_taken);
        h.set_on(false);
        assert!(!h.state(true).help_keys_taken, "only while screen help is on");
        // Let go: both.
        let keys = FakeKeys::default();
        let_go_keys(&keys);
        assert_eq!(keys.calls.borrow().as_slice(), ["let go HelpNow", "let go LookAtScreen"]);
        // A call's end lets them go, also when screen help never followed it; never a newer call's that holds them.
        assert!(lets_go_at_end(None, "a", false), "never followed");
        assert!(lets_go_at_end(Some("a"), "a", true));
        assert!(lets_go_at_end(Some("old"), "a", false));
        assert!(!lets_go_at_end(Some("b"), "a", true), "a newer call holds them");
    }

    #[test]
    fn the_live_shortcuts_follow_the_call_and_the_switch() {
        use crate::shortcuts::Action;
        assert_eq!(live_keys(false, false), Vec::<Action>::new(), "no call: none held");
        assert_eq!(live_keys(true, false), Vec::<Action>::new(), "a call without screen help: none held");
        assert_eq!(live_keys(true, true), [Action::HelpNow, Action::LookAtScreen], "screen help on: Help me now and Look at screen");
        assert_eq!(live_keys(false, true), Vec::<Action>::new(), "the switch alone holds nothing");
    }

    #[test]
    fn look_closer_goes_out_1920_px_wide_at_most() {
        let window = code_window(2880, 1800);
        let closer = encode_at(&window, MAX_IMAGE, CLOSER_WIDTH).unwrap();
        assert_eq!(closer.width, 1920);
        assert_eq!(encode(&window, MAX_IMAGE).unwrap().width, 1280);
        assert_eq!(send_size_at(4000, 1000, CLOSER_WIDTH), (1920, 480));
    }

    #[test]
    fn a_frame_is_cut_to_its_content_and_goes_out_1280_px_wide_at_most() {
        let window = code_window(2880, 1800);
        let (x, y, w, h) = content_area(&window);
        assert!((360..=367).contains(&x) && y == 180 && (2150..=2160).contains(&w) && h == 1440, "the flat margins are cut: {:?}", (x, y, w, h));
        assert_eq!(send_size(2160, 1440), (1280, 853));
        assert_eq!(send_size(800, 600), (800, 600), "never made larger");
        assert_eq!(send_size(1000, 4000), (400, 1600), "a tall window stays within 1600 px");
        let image = encode(&window, MAX_IMAGE).unwrap();
        assert_eq!(image.width, 1280);
        assert!((852..=856).contains(&image.height), "{}", image.height);
        let bytes = base64::engine::general_purpose::STANDARD.decode(&image.data).unwrap();
        let decoded = image::load_from_memory_with_format(&bytes, image::ImageFormat::Jpeg).unwrap();
        assert_eq!((decoded.width(), decoded.height()), (image.width, image.height));
    }

    #[test]
    fn a_frame_too_large_for_the_relay_is_sent_smaller_or_not_at_all() {
        let noisy = frame(1600, 1000, |x, y| [((x * 7919 + y * 104_729) % 251) as u8, ((x * 31 + y * 17) % 253) as u8, ((x ^ y) % 255) as u8]);
        let full = encode(&noisy, MAX_IMAGE).unwrap();
        let smaller = encode(&noisy, full.data.len() * 2 / 3).unwrap();
        assert!(smaller.data.len() <= full.data.len() * 2 / 3);
        assert_eq!(encode(&noisy, 1_000), Err("That window was too large to send. Try again."));
    }

    #[test]
    fn a_flat_frame_is_never_cut_away() {
        let flat = frame(400, 300, |_, _| [200, 200, 200]);
        let (_, _, w, h) = content_area(&flat);
        assert!(w >= 200 && h >= 150, "a quarter from each side at most");
    }

    fn luma(level: u8) -> Luma {
        Luma::from_fn(|x, _| if x < 32 { level } else { 255 - level })
    }

    fn on_helper() -> Helper {
        let mut h = Helper::default();
        h.follow(Some("as-1"));
        h.set_on(true);
        h.ready();
        h
    }

    fn start(id: &str, kind: SuggestionKind) -> ServerMessage {
        ServerMessage::SuggestionStart(SuggestionStart { suggestion_id: id.into(), turn_id: None, kind, mode: "balanced".into(), model: "m".into(), speculative: false, draft: false, replaces: None })
    }

    fn end(id: &str, status: EndStatus) -> ServerMessage {
        ServerMessage::SuggestionEnd(SuggestionEnd { suggestion_id: id.into(), status, model: "m".into(), latency: serde_json::Value::Null, usage: serde_json::Value::Null })
    }

    fn error(code: &str, suggestion_id: Option<&str>) -> ServerMessage {
        ServerMessage::Error(RelayError { code: code.into(), message: "RELAY".into(), retry: false, suggestion_id: suggestion_id.map(str::to_string), in_reply_to: Some(15), fatal: false })
    }

    fn change_answer(id: &str) -> ScreenAnswer {
        ScreenAnswer {
            suggestion_id: id.into(),
            intent: "change".into(),
            say: "I'd add a ⟦migration⟧.".into(),
            place: Some("In app/Http/Controllers/UserController.php, in the store method.".into()),
            plan: vec![PlanItem { file: "app/Http/Controllers/UserController.php".into(), change: "+2 lines".into() }, PlanItem { file: "database/migrations/add_phone.php".into(), change: "new".into() }],
            code: vec![
                CodeBlock { language: "php".into(), code: "'phone' => ['nullable'],".into(), file_hint: Some("app/Http/Controllers/UserController.php".into()), note: None },
                CodeBlock { language: "php".into(), code: "<?php // migration".into(), file_hint: Some("database/migrations/add_phone.php".into()), note: None },
            ],
            open_next: None,
            scroll_down: false,
            estimate: None,
            looks_left: Some(4),
            edits: vec![],
            truncated: false,
        }
    }

    #[test]
    fn one_request_at_a_time_and_none_after_the_relay_says_it_has_no_screen_help() {
        let mut h = Helper::default();
        h.follow(Some("as-1"));
        assert_eq!(h.begin(Instant::now()), Err(NOT_AVAILABLE), "off");
        h.set_on(true);
        h.ready();
        let now = Instant::now();
        assert_eq!(h.begin(now), Ok(()), "a relay is tried: it says when it has no screen help");
        assert_eq!(h.begin(now), Err(BUSY));
        assert_eq!(h.begin(now + ANSWER_WAIT), Ok(()), "a request with no answer in time no longer holds the next");
        // An older relay answers the unknown message with bad_message: no more requests this call.
        assert!(matches!(h.route(&error("bad_message", None)), Route::Screen(ref m) if m["message"] == "Screen help isn't available yet."));
        assert!(!h.available() && !h.is_busy());
        assert_eq!(h.begin(now), Err(NOT_AVAILABLE));
    }

    #[test]
    fn the_relay_s_screen_help_suggestion_never_reaches_the_card_s_suggestion() {
        let mut h = on_helper();
        h.begin(Instant::now()).unwrap();
        assert_eq!(h.route(&start("s9", SuggestionKind::ScreenHelp)), Route::Swallow);
        assert_eq!(h.route(&start("s10", SuggestionKind::Answer)), Route::Card, "a suggestion of the call");
        assert_eq!(h.route(&ServerMessage::ScreenAnswer(Box::new(change_answer("s9")))), Route::Card, "the card window keeps the answer for its panel");
        assert!(!h.is_busy(), "answered");
        assert_eq!(h.route(&end("s9", EndStatus::Done)), Route::Swallow);
        assert_eq!(h.route(&end("s10", EndStatus::Done)), Route::Card);
        assert_eq!(h.state(true).looks_left, Some(4), "few looks left: said");
        // A failure of its suggestion, and an error about the request before any start, go to the panel.
        h.begin(Instant::now()).unwrap();
        assert!(matches!(h.route(&error("screen_help_limit", None)), Route::Screen(ref m) if m["code"] == "screen_help_limit"));
        assert!(!h.is_busy());
        h.begin(Instant::now()).unwrap();
        h.route(&start("s11", SuggestionKind::ScreenHelp));
        assert!(matches!(h.route(&error("provider_timeout", Some("s11"))), Route::Screen(_)));
        assert_eq!(h.route(&error("provider_timeout", Some("s10"))), Route::Card, "the card's own suggestion's error");
        assert_eq!(h.route(&error("rate_limited", None)), Route::Card, "nothing of screen help waits");
        h.begin(Instant::now()).unwrap();
        h.route(&start("s12", SuggestionKind::ScreenHelp));
        h.route(&end("s12", EndStatus::Superseded));
        assert!(!h.is_busy(), "superseded or cancelled ends the wait");
    }

    #[test]
    fn apply_takes_only_the_new_files_an_answer_plans() {
        let answer = change_answer("s9");
        assert_eq!(new_files(&answer), vec![Edit { path: "database/migrations/add_phone.php".into(), find: String::new(), replace: "<?php // migration".into() }]);
        let mut h = on_helper();
        h.answered(&answer);
        assert_eq!(h.edits("s9").map(<[Edit]>::len), Some(1));
        assert!(h.state(true).appliable.is_empty(), "no folder: nothing to apply");
        assert!(valid_id("1f3a-9") && !valid_id("../x") && !valid_id(""));
    }

    fn connected_answer(id: &str) -> ScreenAnswer {
        ScreenAnswer {
            edits: vec![
                Edit { path: "routes/web.php".into(), find: "Route::get".into(), replace: "HIDDEN".into() },
                Edit { path: "app/Chat/ChatController.php".into(), find: String::new(), replace: "<?php\n".into() },
            ],
            ..change_answer(id)
        }
    }

    #[test]
    fn the_relay_s_edits_are_kept_only_from_a_request_with_the_folder() {
        // A request sent with the folder connected: its answer's edits are kept, changes and new files, to be shown and
        // applied.
        let mut h = on_helper();
        h.begin(Instant::now()).unwrap();
        h.with_folder();
        h.route(&start("s9", SuggestionKind::ScreenHelp));
        h.route(&ServerMessage::ScreenAnswer(Box::new(connected_answer("s9"))));
        assert_eq!(h.edits("s9").unwrap(), connected_answer("s9").edits.as_slice());
        let dir = tempfile::tempdir().unwrap();
        std::fs::create_dir(dir.path().join("shop")).unwrap();
        h.folder = Some(Arc::new(Folder::index(&dir.path().join("shop")).unwrap()));
        assert_eq!(
            h.state(true).apply_files[0].files,
            [ApplyFile { path: "routes/web.php".into(), new: false }, ApplyFile { path: "app/Chat/ChatController.php".into(), new: true }]
        );
        // A request sent without the folder: the relay's edits are never taken (the plan's new files only).
        let mut h = on_helper();
        h.begin(Instant::now()).unwrap();
        h.route(&start("s10", SuggestionKind::ScreenHelp));
        h.route(&ServerMessage::ScreenAnswer(Box::new(connected_answer("s10"))));
        assert_eq!(h.edits("s10").unwrap(), new_files(&change_answer("s10")).as_slice());
    }

    #[test]
    fn apply_takes_exactly_what_was_shown() {
        let mut h = on_helper();
        h.begin(Instant::now()).unwrap();
        h.with_folder();
        h.route(&start("s9", SuggestionKind::ScreenHelp));
        h.route(&ServerMessage::ScreenAnswer(Box::new(connected_answer("s9"))));
        let shown = edits_hash(h.edits("s9").unwrap());
        assert_eq!(h.to_apply("s9", &shown).unwrap().len(), 2);
        assert_eq!(h.to_apply("s9", "0000").unwrap_err(), CHANGED_SINCE_SHOWN, "a hash that isn't what was shown is refused");
        assert!(h.to_apply("s11", &shown).is_err(), "nothing kept for another answer");
        assert_ne!(edits_hash(&[Edit { path: "a".into(), find: String::new(), replace: "bc".into() }]), edits_hash(&[Edit { path: "ab".into(), find: String::new(), replace: "c".into() }]));
    }

    #[test]
    fn the_other_side_s_words_send_a_frame_only_when_the_window_changed() {
        let mut h = on_helper();
        assert!(!h.changed(), "not sampled yet");
        h.sampled(luma(10));
        assert!(h.changed(), "the first frame");
        h.sent(Some(luma(10)));
        assert!(!h.changed());
        h.sampled(luma(12));
        assert!(!h.changed(), "a cursor blink is no change");
        h.sampled(luma(200));
        assert!(h.changed());
    }

    #[test]
    fn a_call_s_window_folder_and_answers_never_reach_the_next_call() {
        let mut h = on_helper();
        h.pick(Picked { kind: Kind::Window, id: 7, title: "UserController.php".into(), app: "Code".into() });
        h.answered(&change_answer("s9"));
        h.follow(Some("as-1"));
        assert!(h.window().is_some(), "the same call keeps it");
        h.follow(Some("as-2"));
        assert!(!h.is_on() && h.window().is_none() && h.edits("s9").is_none() && h.supported.is_none() && h.state(true).looks_left.is_none());
    }

    #[test]
    fn the_smart_default_is_the_presented_window_when_i_share_else_the_meeting_window() {
        let listed = vec![
            Pickable { id: 3, app: "Zoom".into(), title: "Zoom Meeting".into(), meeting: true },
            Pickable { id: 1, app: "Code".into(), title: "UserController.php".into(), meeting: false },
        ];
        assert_eq!(default_window(&listed, true).map(|p| (p.kind, p.id)), Some((Kind::Window, 1)));
        assert_eq!(default_window(&listed, false).map(|p| (p.kind, p.id)), Some((Kind::Meeting, 3)));
        assert_eq!(default_window(&listed[1..], false), None, "no meeting and no share: the person picks");
    }

    #[test]
    fn a_request_is_always_a_press_and_has_the_relay_s_shape() {
        let window = Picked { kind: Kind::Meeting, id: 3, title: "Zoom Meeting".into(), app: "Zoom".into() };
        let frame = Encoded { data: "AA".into(), width: 1280, height: 800 };
        let files = vec![ScreenFile { path: "routes/web.php".into(), text: "<?php".into() }];
        let tap = request("  what is this?  ", Some(frame.clone()), Some(&window), Some(ScreenProject { connected: true, files }));
        assert_eq!(tap.question.as_deref(), Some("what is this?"), "the question as typed: the files go in `project`, never their names in the question");
        assert_eq!(tap.project.map(|p| (p.connected, p.files.len())), Some((true, 1)));
        assert_eq!((tap.trigger.as_str(), tap.intent.as_str()), ("tap", "auto"));
        let f = tap.frame.unwrap();
        assert_eq!((f.media_type.as_str(), f.screen_of.as_str(), f.source.as_str(), f.width), ("image/jpeg", "other", "Zoom Meeting", 1280));
        let plain = request("", Some(frame), Some(&Picked { kind: Kind::Window, ..window.clone() }), None);
        assert_eq!((plain.trigger.as_str(), plain.question, plain.frame.map(|f| f.screen_of)), ("tap", None, Some("me".into())), "no question: the relay reads their line");
        let write = request(&"x".repeat(MAX_QUESTION + 50), None, Some(&window), None);
        assert!(write.frame.is_none() && write.project.is_none());
        assert_eq!(write.question.map(|q| q.chars().count()), Some(MAX_QUESTION), "cut");
        for word in ["button", "hotkey", "help_now"] {
            assert_eq!(Trigger::parse(word).map(Trigger::as_str), Some(word));
        }
        assert_eq!(Trigger::parse("question"), None, "nothing is sent without a press");
    }

    #[test]
    fn their_words_about_the_screen_only_ask_for_a_press() {
        let source = include_str!("screen_help.rs");
        let heard = &source[source.find("pub fn heard(").unwrap()..];
        let heard = &heard[..heard.find("\n}\n").unwrap()];
        assert!(!heard.contains("look(") && heard.contains("h.nudge_at = Some(Instant::now())"), "{heard}");
        let mut h = on_helper();
        h.nudge_at = Some(Instant::now());
        assert!(h.state(true).nudge);
        h.nudge_at = Instant::now().checked_sub(NUDGE_FOR + Duration::from_secs(1));
        assert!(!h.state(true).nudge, "gone after about 20 s");
        h.nudge_at = Some(Instant::now());
        h.pick(Picked { kind: Kind::Window, id: 9, title: "x".into(), app: "Code".into() });
        assert!(!h.state(true).nudge, "another window: gone");
        h.nudge_at = Some(Instant::now());
        h.begin(Instant::now()).unwrap();
        assert!(!h.state(true).nudge, "a press answers the nudge");
    }

    #[test]
    fn nothing_goes_while_the_connection_is_down() {
        let mut h = on_helper();
        h.disconnected();
        assert_eq!(h.begin(Instant::now()), Err(RECONNECTING));
        h.ready();
        assert_eq!(h.begin(Instant::now()), Ok(()));
    }

    #[test]
    fn an_error_is_the_request_s_only_when_it_replies_to_its_seq() {
        let mut h = on_helper();
        h.begin(Instant::now()).unwrap();
        h.sent_as(15);
        let reply = |code: &str, to: Option<u64>| ServerMessage::Error(RelayError { code: code.into(), message: String::new(), retry: true, suggestion_id: None, in_reply_to: to, fatal: false });
        assert_eq!(h.route(&reply("rate_limited", Some(14))), Route::Card, "a reply to another message");
        assert_eq!(h.route(&reply("rate_limited", None)), Route::Card);
        assert!(h.is_busy());
        assert!(matches!(h.route(&reply("rate_limited", Some(15))), Route::Screen(_)));
        assert!(!h.is_busy());
    }

    #[test]
    fn with_no_go_deeper_left_the_looks_go_without_the_folder_s_files() {
        let dir = tempfile::tempdir().unwrap();
        std::fs::create_dir_all(dir.path().join("shop/routes")).unwrap();
        std::fs::write(dir.path().join("shop/routes/web.php"), "<?php\n").unwrap();
        let folder = Folder::index(&dir.path().join("shop")).unwrap();
        let pinned = ["routes/web.php".to_string()];
        assert_eq!(project_for(Some(&folder), false, "", "", &pinned).map(|p| (p.connected, p.files.len())), Some((true, 1)));
        assert!(project_for(Some(&folder), true, "", "", &pinned).is_none(), "no Go deeper left: a plain look");
        assert!(project_for(None, false, "", "", &pinned).is_none());
        // A plain look refused for Go deeper (a chip's) leaves the folder's files on; one that went with them turns them off.
        for (with_folder, code, off) in [(false, "deeper_used_up", false), (true, "frame_invalid", false), (true, "deeper_used_up", true), (true, "deeper_unavailable_in_grace", true)] {
            let mut h = on_helper();
            h.folder = Some(Arc::new(folder.clone()));
            h.begin(Instant::now()).unwrap();
            if with_folder {
                h.with_folder();
            }
            h.sent_as(15);
            assert!(matches!(h.route(&error(code, None)), Route::Screen(_)), "{code}");
            assert_eq!((h.files_off, h.state(true).files_off), (off, off), "{code} with the folder: {with_folder}");
        }
        // The next call starts with them on again.
        let mut h = on_helper();
        h.files_off = true;
        h.follow(Some("as-2"));
        assert!(!h.files_off);
    }

    #[test]
    fn the_say_s_sentences_are_numbered_in_arrival_order() {
        let mut h = on_helper();
        let delta = ServerMessage::SayDelta(crate::assist::protocol::SayDelta { suggestion_id: "s".into(), text: "A.".into(), reset: false });
        assert_eq!((h.route(&delta), h.route(&delta)), (Route::Numbered(1), Route::Numbered(2)));
    }

    /// A window that hands over its first frame after two tries.
    struct Slow(u32);
    impl Grab for Slow {
        fn target(&self) -> Target {
            Target::Window(1)
        }
        fn grab(&mut self) -> Result<Option<Frame>, String> {
            self.0 += 1;
            Ok((self.0 > 2).then(|| code_window(64, 48)))
        }
    }
    struct System;
    impl ScreenSystem for System {
        fn supported(&self) -> bool {
            true
        }
        fn borderless(&self) -> bool {
            true
        }
        fn permission(&self) -> bool {
            true
        }
        fn request_permission(&self) -> bool {
            true
        }
        fn find_target(&self, _: &Wanted<'_>) -> Result<Target, HoldReason> {
            Err(HoldReason::NoWindow)
        }
        fn open(&self, target: Target) -> Result<Box<dyn Grab>, String> {
            match target {
                Target::Window(1) => Ok(Box::new(Slow(0))),
                _ => Err("gone".into()),
            }
        }
    }

    #[test]
    fn a_capture_waits_for_the_window_s_first_frame_and_fails_plainly() {
        let frame = capture(&System, Target::Window(1), Duration::from_secs(2)).unwrap();
        assert_eq!((frame.width, frame.height), (64, 48));
        assert!(capture(&System, Target::Window(2), Duration::from_millis(10)).is_err());
    }

    #[test]
    fn frames_are_never_written_or_logged() {
        let source = include_str!("screen_help.rs");
        let code = &source[..source.find("#[cfg(test)]").unwrap()];
        for never in ["fs::write", "File::create", "eprintln!", "println!", "log::"] {
            assert!(!code.contains(never), "{never}");
        }
        // The checks read the whole text, never the 4,000 characters a kept screen's text is cut to.
        assert!(code.contains("ocr::read_picture_whole") && !code.contains("ocr::read_picture)") && !code.contains("ocr::read_picture("));
    }
}
