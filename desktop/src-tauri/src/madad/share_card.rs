//! The card of an agreement on its way to the other side: which saved agreement is the one of this call, its link, what
//! came back from the client's page, and the picture with its text into WhatsApp (docs/MADAD_API.md, MM-12b and MM-13b).
//!
//! - Nothing goes out by itself. A press makes the link and opens WhatsApp or the system's share, with the text ready; the
//!   person picks the chat and presses send there.
//! - The picture's file is made here from its pixels alone ([`only_pixels`]) and named here ([`file_name`]): no name of a
//!   person, no price and nothing a drawing program writes beside the pixels goes with it.
//! - The link is never cut: a text that does not fit WhatsApp's address is refused, not shortened.
//! - Nothing here writes an address, an id or a word of the agreement into a log.

use std::path::{Path, PathBuf};
use std::sync::{Mutex, MutexGuard};

use base64::Engine as _;
use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Manager, WebviewWindow};

use crate::AppState;
use crate::error::{AppError, AppResult};
use crate::madad::after::asks;
use crate::madad::hear;
use crate::share_sheet::{self, Native};

/// A card of a dozen points in two languages weighs about 200 KB.
pub const MOST_BYTES: usize = 4 * 1024 * 1024;
/// Nothing the window draws is wider or higher.
const MOST_PIXELS: u32 = 8_000;

// ---- What the server says ----------------------------------------------------------------------------------------

/// The saved agreement of a call. Its words are not in it: the window has them from the call itself.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize, Serialize)]
pub struct Saved {
    pub agreement: String,
    pub version: u32,
    /// The languages of the client's page.
    pub langs: Vec<String>,
    /// The moment of the yes, as the relay told it to the server.
    pub agreed_at: Option<String>,
    pub taken_back: bool,
}

/// A version and when something happened to it.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize, Serialize)]
pub struct Moment {
    pub version: u32,
    pub at: Option<String>,
}

/// What somebody with the link answered. `words` are a stranger's: the window shows them as text and nothing else.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize, Serialize)]
pub struct Answer {
    pub version: u32,
    pub answer: String,
    pub words: Option<String>,
    pub at: String,
}

/// The client's page of an agreement: whether a link opens, and what came back. Never an address.
#[derive(Clone, Debug, Default, PartialEq, Eq, Deserialize, Serialize)]
pub struct Page {
    /// None: no link was ever made. Else `open`, `taken_back` or `ended`.
    pub state: Option<String>,
    pub sent: Option<Moment>,
    pub first_yes: Option<Moment>,
    /// The newest first.
    #[serde(default)]
    pub answers: Vec<Answer>,
}

#[derive(Clone, Debug, PartialEq, Eq, Deserialize)]
pub struct Link {
    pub url: String,
}

/// What the window asks for: the agreement of its call and what is known of the client's page.
#[derive(Debug, PartialEq, Eq, Serialize)]
pub struct Card {
    #[serde(flatten)]
    saved: Saved,
    page: Page,
}

/// The ids of the server are 26 letters and digits. The window sends one back, so it never names another address.
pub fn is_id(id: &str) -> bool {
    id.len() == 26 && id.bytes().all(|b| b.is_ascii_alphanumeric())
}

// ---- The picture -------------------------------------------------------------------------------------------------

const SIGNATURE: [u8; 8] = *b"\x89PNG\r\n\x1a\n";
/// What a picture needs to be drawn. Everything else (texts, times, a camera's notes) stays here.
const NEEDED: [&[u8]; 5] = [b"IHDR", b"PLTE", b"tRNS", b"IDAT", b"IEND"];

/// The same picture with its pixels only. None: this is no whole PNG, or a bigger one than the window ever draws.
pub fn only_pixels(png: &[u8]) -> Option<Vec<u8>> {
    if png.len() > MOST_BYTES {
        return None;
    }
    let mut rest = png.strip_prefix(&SIGNATURE)?;
    let mut out = SIGNATURE.to_vec();
    let (mut first, mut drawn) = (true, false);
    loop {
        let length = u32::from_be_bytes(rest.get(..4)?.try_into().ok()?) as usize;
        // Length, name, content and check sum.
        let part = rest.get(..length.checked_add(12)?)?;
        let (name, content) = (&part[4..8], &part[8..8 + length]);
        if first != (name == b"IHDR") {
            return None;
        }
        if first {
            let side = |at: usize| {
                Some(u32::from_be_bytes(
                    content.get(at..at + 4)?.try_into().ok()?,
                ))
            };
            let fits = |side: u32| (1..=MOST_PIXELS).contains(&side);
            if !(fits(side(0)?) && fits(side(4)?)) {
                return None;
            }
            first = false;
        }
        drawn |= name == b"IDAT";
        if NEEDED.contains(&name) {
            out.extend_from_slice(part);
        }
        if name == b"IEND" {
            return drawn.then_some(out);
        }
        rest = &rest[part.len()..];
    }
}

/// `agreement-2026-12-25.png`: the day of the yes, or no day. Anything that is not a day is left out.
pub fn file_name(day: Option<&str>) -> String {
    let is_day = |day: &&str| {
        day.len() == 10
            && day.bytes().enumerate().all(|(at, b)| match at {
                4 | 7 => b == b'-',
                _ => b.is_ascii_digit(),
            })
    };
    day.filter(is_day).map_or_else(
        || "agreement.png".to_owned(),
        |day| format!("agreement-{day}.png"),
    )
}

/// The picture as a file in a folder of its own, with that folder's name. A share that is still open, or the clipboard, may
/// read an older card later: it finds its own picture or none, never another person's. None: there is no picture, and the
/// text goes alone.
pub fn keep(root: &Path, picture: Option<&str>, day: Option<&str>) -> Option<(String, PathBuf)> {
    let bytes = base64::engine::general_purpose::STANDARD
        .decode(picture?)
        .ok()?;
    let png = only_pixels(&bytes)?;
    let key = format!("agreement-{}", uuid::Uuid::new_v4().simple());
    let dir = root.join(&key);
    std::fs::create_dir_all(&dir).ok()?;
    let file = dir.join(file_name(day));
    std::fs::write(&file, png).ok().map(|()| (key, file))
}

// ---- Where it went -----------------------------------------------------------------------------------------------

/// What the window can say after a press. Whether the message was sent is only known when the system says so.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(tag = "kind", rename_all = "snake_case")]
pub enum Went {
    /// The person sent it from the system's share.
    Shared,
    /// The system's share is open, and nobody says how it ends.
    Open,
    /// WhatsApp is open with the text; the picture waits on the clipboard for these keys.
    Paste { keys: String },
    /// WhatsApp is open with the text, without a picture.
    Text,
    /// The person closed the share without sending.
    Cancelled,
}

/// The share's answer as the window's. None: it could not share, and WhatsApp opens with the text instead.
pub fn went(native: &Native) -> Option<Went> {
    match native {
        Native::Shared { .. } => Some(Went::Shared),
        Native::Opened => Some(Went::Open),
        Native::Cancelled => Some(Went::Cancelled),
        Native::Unavailable(_) => None,
    }
}

/// The text of the message, or why it cannot go: empty, or so long that the link at its end would be cut off.
pub fn whole(text: &str) -> AppResult<&str> {
    let text = text.trim();
    if text.is_empty() {
        return Err(AppError::msg("There is nothing to send yet."));
    }
    if crate::whatsapp::whatsapp_url(text).1 {
        return Err(AppError::msg("This message is too long for WhatsApp."));
    }
    Ok(text)
}

// ---- In the app --------------------------------------------------------------------------------------------------

/// The newest call that was asked about and its recording's id at the server. The app forgets which session a recording
/// has soon after its end, and the card is mostly sent then.
static KNOWN: Mutex<Option<(String, String)>> = Mutex::new(None);

fn known() -> MutexGuard<'static, Option<(String, String)>> {
    KNOWN.lock().unwrap_or_else(|p| p.into_inner())
}

/// A sign-in ends: its call is nobody's here any more.
pub fn forget() {
    *known() = None;
}

/// The id at the server of the recording of `call`. None: this computer does not record it, or it is not there yet.
fn session_of(app: &AppHandle, call: &str) -> Option<String> {
    let mut known = known();
    if let Some((of, session)) = &*known
        && of == call
    {
        return Some(session.clone());
    }
    let recording = hear::recording_of(call)?;
    let links = &app.state::<AppState>().session_link;
    let session = links
        .lock()
        .unwrap_or_else(|p| p.into_inner())
        .session_for(&recording)?;
    *known = Some((call.to_owned(), session.clone()));
    Some(session)
}

fn whose(agreement: &str) -> AppResult<&str> {
    is_id(agreement)
        .then_some(agreement)
        .ok_or_else(|| AppError::msg("There is no agreement to send."))
}

/// The saved agreement of `call` and its client's page. None while nothing is saved: the relay saves it ten seconds after
/// the yes, or when the call ends.
#[tauri::command]
pub async fn madad_card(app: AppHandle, window: WebviewWindow, call: String) -> AppResult<Option<Card>> {
    asks(&window)?;
    let Some(session) = session_of(&app, &call) else {
        return Ok(None);
    };
    let api = app.state::<AppState>().api()?;
    let Some(saved) = api.agreement_of_call(&session).await? else {
        return Ok(None);
    };
    let page = api.agreement_page(whose(&saved.agreement)?).await?;
    Ok(Some(Card { saved, page }))
}

/// A new link to this version. The same `press` asked again gets the same one, so an answer that was lost on the way makes
/// no second link.
#[tauri::command]
pub async fn madad_card_link(
    app: AppHandle,
    window: WebviewWindow,
    agreement: String,
    press: String,
) -> AppResult<String> {
    asks(&window)?;
    let api = app.state::<AppState>().api()?;
    let agreement = whose(&agreement)?;
    let link = match api.agreement_link(agreement, &press).await {
        // It never came to an answer: asked once more.
        Err(e) if e.status().is_none() && !matches!(e, AppError::NotPaired) => {
            api.agreement_link(agreement, &press).await?
        }
        answer => answer?,
    };
    Ok(link.url)
}

/// Takes every link to the agreement back, in all its versions.
#[tauri::command]
pub async fn madad_card_take_back(app: AppHandle, window: WebviewWindow, agreement: String) -> AppResult<()> {
    asks(&window)?;
    let api = app.state::<AppState>().api()?;
    api.agreement_take_back(whose(&agreement)?).await
}

/// Where the pictures of the cards live: beside the share copies of recordings and never among them, so neither share takes the
/// file of the other one away while WhatsApp still reads it. Emptied together with them at the end of a sign-in.
pub fn card_root(cache_dir: Option<PathBuf>, data_dir: &Path) -> PathBuf {
    share_sheet::share_root(cache_dir, data_dir).with_file_name("agreed-share")
}

/// Hands the card to WhatsApp: the picture with the text through the system's share, or WhatsApp with the text and the
/// picture on the clipboard. `picture` is a PNG in base64; none, or one that cannot be read, leaves the text alone.
#[tauri::command]
pub async fn madad_card_share(
    window: WebviewWindow,
    picture: Option<String>,
    day: Option<String>,
    text: String,
) -> AppResult<Went> {
    asks(&window)?;
    let app = window.app_handle().clone();
    let text = whole(&text)?.to_owned();
    let root = {
        let state = app.state::<AppState>();
        card_root(app.path().app_cache_dir().ok(), &state.data_dir)
    };
    let kept = {
        let root = root.clone();
        tokio::task::spawn_blocking(move || keep(&root, picture.as_deref(), day.as_deref()))
            .await
            .ok()
            .flatten()
    };
    let mut pasted = false;
    if let Some((key, file)) = kept {
        let file = file.to_string_lossy();
        let native = share_sheet::share_from(&app, window.label(), &text, &file).await;
        if let Some(went) = went(&native) {
            share_sheet::clear_other_shares(&root, &key);
            return Ok(went);
        }
        pasted = share_sheet::file_to_clipboard(&app, &file).await;
        share_sheet::clear_other_shares(&root, &key);
    }
    crate::commands::whatsapp_open(app, text)?;
    Ok(if pasted {
        Went::Paste {
            keys: share_sheet::paste_keys(std::env::consts::OS).into(),
        }
    } else {
        Went::Text
    })
}
