//! Screen help (PROTOCOL.md "Screen help", plan CA-C1, CA-C2, CA-C4): while the person shares a screen with a boss, a
//! client or an interviewer (or the other side shares theirs), the assistant looks at **one window the person picked**
//! and explains it, answers questions about the codebase, or writes code.
//!
//! - Off by default, for each call; behind the server's `ca_screen_help` flag. The prep's switch turns it on as the
//!   call starts ([`session_started`]); the card's switch and chip turn it on or off during the call.
//! - The window: the system's picker where there is one (macOS 14 `SCContentSharingPicker`, the Windows.Graphics.Capture
//!   picker), else the app's own list ([`crate::screens::platform::pickable`]); never an app the person keeps out of
//!   screens. A smart default: the window in front when the person shares, the meeting window when someone else does.
//! - While on, the window is sampled once a second, small, in memory only ([`run`]), to know whether it changed. A frame
//!   goes to the relay only on Look at screen, its shortcut or Help me now, or when the other side's words point at
//!   the screen ([`refers_to_screen`]) and the window changed since the last frame sent ([`CHANGE_SHARE`]). It is
//!   cropped to its content, scaled to 1280 px wide at most and compressed ([`encode`]). Frames are never written to
//!   disk and never logged (`protocol`'s `Debug` prints none).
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
    /// The last look stopped to ask about a secret on the screen ([`SECRET_QUESTION`]).
    secret_pending: bool,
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
    /// The answers whose new files were applied (Undo shows for them).
    pub applied: Vec<String>,
    /// The answers whose new files can be applied to the connected folder.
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
    /// The last look stopped to ask: the screen seems to show a password or key (Send anyway sends it).
    pub secret_pending: bool,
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

/// What Apply writes for one answer, as the panel shows it before Apply.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct ApplyView {
    pub id: String,
    pub hash: String,
    pub files: Vec<NewFile>,
}

#[derive(Clone, PartialEq, Eq, Serialize)]
pub struct NewFile {
    pub path: String,
    pub text: String,
}

/// The path only: never the code.
impl std::fmt::Debug for NewFile {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "NewFile({})", self.path)
    }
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
        }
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
        self.secret_pending = false;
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

    /// An answer came: the new files it plans are kept for Apply, the looks left for the panel.
    pub fn answered(&mut self, answer: &ScreenAnswer) {
        self.finish(&answer.suggestion_id);
        if !self.ids.contains(&answer.suggestion_id) {
            self.ids.push_back(answer.suggestion_id.clone());
        }
        self.supported = Some(true);
        self.looks_left = answer.looks_left;
        // New files only, and only what the panel shows ([`ApplyView`]): the relay's new files when the request went with
        // the folder, else the new files the answer plans. An edit of an existing file is never applied (Copy only).
        let from_relay = self.with_folder_ids.contains(&answer.suggestion_id) && !answer.edits.is_empty();
        let files: Vec<Edit> = if from_relay { answer.edits.iter().filter(|e| e.find.is_empty()).cloned().collect() } else { new_files(answer) };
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
                self.edits.iter().map(|(id, e)| ApplyView { id: id.clone(), hash: edits_hash(e), files: e.iter().map(|e| NewFile { path: e.path.clone(), text: e.replace.clone() }).collect() }).collect()
            } else {
                Vec::new()
            },
            looks_left: self.looks_left.filter(|n| *n <= FEW_LOOKS),
            notice: self.notice.clone(),
            nudge: self.nudge_at.is_some_and(|at| at.elapsed() < NUDGE_FOR),
            system_picker: cfg!(target_os = "macos"),
            secret_pending: self.secret_pending,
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

/// The request for one look (pure): always a press of the person's (`tap`); a picture is never sent on its own. A typed
/// question carries the connected project's file names that may matter (names only) within the relay's 4,000
/// characters; `project` carries the files the person pinned.
pub fn request(question: &str, frame: Option<Encoded>, window: Option<&Picked>, names: &[String], project: Option<ScreenProject>) -> ScreenHelp {
    let typed: String = question.trim().chars().take(MAX_QUESTION).collect();
    let question = (!typed.is_empty()).then(|| {
        let mut out = typed;
        if !names.is_empty() {
            let note = format!("\n\nFiles in my project that may matter: {}.", names.join(", "));
            if out.chars().count() + note.chars().count() <= MAX_QUESTION {
                out.push_str(&note);
            }
        }
        out
    });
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

/// The pinned files as the relay takes them (pure): at most 8 and 48 KB of text in all, whole files only.
pub fn pinned_files(files: Vec<(String, String)>) -> Vec<ScreenFile> {
    const MOST_FILES: usize = 8;
    const MOST_BYTES: usize = 48 * 1024;
    let mut out = Vec::new();
    let mut bytes = 0;
    for (path, text) in files.into_iter().take(MOST_FILES) {
        if path.chars().count() > 300 || bytes + text.len() > MOST_BYTES {
            continue;
        }
        bytes += text.len();
        out.push(ScreenFile { path, text });
    }
    out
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

/// A session started: screen help comes on when the prep's switch asked for it (Settings `assist_screen_help`).
pub fn session_started(app: &AppHandle) {
    // Help me now from anywhere while the call runs (registered on a worker: it waits for the main thread).
    let keys = app.clone();
    tauri::async_runtime::spawn_blocking(move || {
        for action in live_keys(true, false) {
            let _ = crate::shortcuts::register_live_only(&keys, action);
        }
    });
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

/// Whether what a look would send shows a secret's strong shape ([`crate::screens::secrets`]): the text read on the
/// picture (on this computer, in memory), the question, the pinned files.
fn shows_secret(frame: Option<&Encoded>, question: &str, project: Option<&ScreenProject>) -> bool {
    use crate::screens::secrets::looks_secret;
    if looks_secret(question) || project.is_some_and(|p| p.files.iter().any(|f| looks_secret(&f.text))) {
        return true;
    }
    frame
        .and_then(|f| base64::engine::general_purpose::STANDARD.decode(&f.data).ok())
        .and_then(|jpeg| crate::screens::ocr::read_picture(&jpeg))
        .is_some_and(|text| looks_secret(&text))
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

/// [`look`] with its options.
pub fn look_with(app: &AppHandle, _trigger: Trigger, question: &str, how: Look) -> HelpState {
    let Some((_, handle)) = app.state::<crate::AppState>().assist.current() else { return note(app, NOT_RUNNING) };
    let (picked, folder, pinned) = {
        let h = current(app);
        if !h.is_on() {
            return state(app);
        }
        if h.window().is_none() && question.trim().is_empty() {
            drop(h);
            return note(app, PICK_FIRST);
        }
        (h.window().cloned(), h.folder.clone().filter(|_| flag_on(app, FOLDER_FLAG)), h.pinned.clone())
    };
    if let Err(why) = current(app).begin(Instant::now()) {
        return note(app, why);
    }
    emit_state(app);
    let fail = |why: &str| {
        current(app).abandon();
        note(app, why)
    };
    let mut luma = None;
    let mut seen = picked.clone();
    let frame = match &picked {
        None => None,
        Some(picked) => {
            if !permission(app) {
                return fail(ALLOW_CAPTURE);
            }
            let (target, now) = match resolve(app, picked) {
                Ok(found) => found,
                Err(why) => return fail(why),
            };
            // Test and exam pages: never looked at.
            if is_assessment(&now.title) {
                return fail(ASSESSMENT_REFUSED);
            }
            seen = Some(now);
            let app_state = app.state::<crate::AppState>();
            let system = app_state.screens.system();
            let frame = match capture(system, target, Duration::from_secs(3)) {
                Ok(frame) => frame,
                Err(_) => return fail(CAPTURE_FAILED),
            };
            luma = Luma::from_bgra(&frame.bgra, frame.width as usize, frame.height as usize, frame.stride);
            match encode_at(&frame, MAX_IMAGE, if how.closer { CLOSER_WIDTH } else { MAX_WIDTH }) {
                Ok(encoded) => Some(encoded),
                Err(why) => return fail(why),
            }
        }
    };
    let title = seen.as_ref().map(|p| p.title.clone()).unwrap_or_default();
    // Names only from the folder's list (no file is read for them); the pinned files go whole.
    let names = folder.as_ref().map(|f| f.names_for(question, &title, &pinned)).unwrap_or_default();
    let project = folder.as_ref().map(|f| ScreenProject { connected: true, files: pinned_files(f.read_all(&pinned)) });
    // A password or a key on the screen, in the question or in a pinned file: the card asks before anything goes.
    if !how.send_anyway && shows_secret(frame.as_ref(), question, project.as_ref()) {
        current(app).abandon();
        current(app).secret_pending = true;
        emit_state(app);
        return state(app);
    }
    if project.is_some() {
        current(app).with_folder();
    }
    let message = request(question, frame, seen.as_ref(), &names, project);
    // The connection may have dropped while the window was captured: nothing waits for the next one.
    if !current(app).connected {
        return fail(RECONNECTING);
    }
    if !handle.send(ClientMessage::ScreenHelp(Box::new(message))) {
        return fail(NOT_RUNNING);
    }
    current(app).sent(luma);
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

/// The shortcuts a call holds (pure): Help me now while a session runs, Look at screen too while screen help is on.
pub fn live_keys(session: bool, screen_help_on: bool) -> Vec<crate::shortcuts::Action> {
    use crate::shortcuts::Action;
    match (session, screen_help_on) {
        (false, _) => Vec::new(),
        (true, false) => vec![Action::HelpNow],
        (true, true) => vec![Action::HelpNow, Action::LookAtScreen],
    }
}

/// Session `id` ended: everything of its screen help is forgotten, and its shortcut let go (only when it holds it).
pub fn session_ended(app: &AppHandle, id: &str) {
    let owned = {
        let mut h = helper();
        if h.session() != Some(id) {
            return;
        }
        let owned = h.hotkey.is_some();
        h.follow(None);
        owned
    };
    // Let go on a worker: unregistering waits for the main thread, and the caller may hold the session's lock. Help
    // me now goes with the call; Look at screen only when this call's screen help held it.
    let app_for_keys = app.clone();
    tauri::async_runtime::spawn_blocking(move || {
        crate::shortcuts::unregister_live_only(&app_for_keys, crate::shortcuts::Action::HelpNow);
        if owned {
            crate::shortcuts::unregister_live_only(&app_for_keys, crate::shortcuts::Action::LookAtScreen);
        }
    });
    emit_state(app);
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
    let mut resolved: Option<(Picked, isize, Instant)> = None;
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
        let cached = resolved.as_ref().filter(|(p, _, at)| *p == picked && at.elapsed() < RELIST_EVERY).map(|(_, id, _)| *id);
        let target = match cached.map(Ok).unwrap_or_else(|| resolve(app, &picked).map(|(t, _)| t).and_then(|t| match t {
            Target::Window(id) => Ok(id),
            Target::Display(_) => Err(WINDOW_GONE),
        })) {
            Ok(id) => {
                if cached.is_none() {
                    resolved = Some((picked.clone(), id, Instant::now()));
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

/// Look at screen's shortcut, held only while screen help is on (a global key held all the time would take it from
/// every other app).
fn hold_hotkey(app: &AppHandle) {
    let label = crate::shortcuts::register_live_only(app, crate::shortcuts::Action::LookAtScreen);
    current(app).hotkey = label;
}

fn let_go_hotkey(app: &AppHandle) {
    crate::shortcuts::unregister_live_only(app, crate::shortcuts::Action::LookAtScreen);
    helper().hotkey = None;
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

/// The person's Apply: the answer's new files written to the connected folder, all or none, with an Undo snapshot.
pub fn apply(app: &AppHandle, request_id: &str, shown: &str, confirmed: bool) -> AppResult<Vec<String>> {
    if !valid_id(request_id) {
        return Err(AppError::msg(NOTHING_TO_APPLY));
    }
    folder_allowed(app)?;
    let (folder, _) = folder_and_edits(app, request_id)?;
    // Exactly the files the panel showed: their hash must match.
    let edits = current(app).to_apply(request_id, shown).map_err(AppError::msg)?;
    // A file tools run on their own, or a dot file: only after the person's second click.
    if !confirmed && super::project::edits_need_confirm(&edits) {
        return Err(AppError::msg(CONFIRM));
    }
    let applied = folder.apply(&edits, request_id).map_err(AppError::msg)?;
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
    }

    #[test]
    fn the_live_shortcuts_follow_the_call_and_the_switch() {
        use crate::shortcuts::Action;
        assert_eq!(live_keys(false, false), Vec::<Action>::new(), "no call: none held");
        assert_eq!(live_keys(true, false), [Action::HelpNow], "a call: Help me now only");
        assert_eq!(live_keys(true, true), [Action::HelpNow, Action::LookAtScreen], "screen help on: Look at screen too");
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
    fn only_the_new_files_shown_are_applied_and_only_from_a_request_with_the_folder() {
        // A request sent with the folder connected: its answer's new files are kept; an edit of an existing file never.
        let mut h = on_helper();
        h.begin(Instant::now()).unwrap();
        h.with_folder();
        h.route(&start("s9", SuggestionKind::ScreenHelp));
        h.route(&ServerMessage::ScreenAnswer(Box::new(connected_answer("s9"))));
        let kept = h.edits("s9").unwrap();
        assert_eq!(kept.iter().map(|e| e.path.as_str()).collect::<Vec<_>>(), ["app/Chat/ChatController.php"], "the hidden edit of routes/web.php is never kept");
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
        assert_eq!(h.to_apply("s9", &shown).unwrap().len(), 1);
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
        let tap = request("  what is this?  ", Some(frame.clone()), Some(&window), &["routes/web.php".into()], None);
        assert_eq!(tap.question.as_deref(), Some("what is this?\n\nFiles in my project that may matter: routes/web.php."));
        assert_eq!((tap.trigger.as_str(), tap.intent.as_str()), ("tap", "auto"));
        let f = tap.frame.unwrap();
        assert_eq!((f.media_type.as_str(), f.screen_of.as_str(), f.source.as_str(), f.width), ("image/jpeg", "other", "Zoom Meeting", 1280));
        let plain = request("", Some(frame), Some(&Picked { kind: Kind::Window, ..window.clone() }), &[], None);
        assert_eq!((plain.trigger.as_str(), plain.question, plain.frame.map(|f| f.screen_of)), ("tap", None, Some("me".into())), "no question: the relay reads their line");
        let write = request(&"x".repeat(MAX_QUESTION + 50), None, Some(&window), &["a.php".into()], None);
        assert!(write.frame.is_none());
        assert_eq!(write.question.map(|q| q.chars().count()), Some(MAX_QUESTION), "cut, and no room for the file names");
        for word in ["button", "hotkey", "help_now"] {
            assert_eq!(Trigger::parse(word).map(Trigger::as_str), Some(word));
        }
        assert_eq!(Trigger::parse("question"), None, "nothing is sent without a press");
        let files = pinned_files(vec![("a.php".into(), "x".repeat(40 * 1024)), ("b.php".into(), "y".repeat(10 * 1024)), ("c.php".into(), "z".into())]);
        assert_eq!(files.iter().map(|f| f.path.as_str()).collect::<Vec<_>>(), ["a.php", "c.php"], "48 KB in all");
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
    }
}
