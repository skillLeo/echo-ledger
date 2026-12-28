//! Another language in the middle of a call ([`change`]): the captions go on in it, and no line is lost, doubled or changed.
//!
//! - The ear that hears now goes on until a new one is open. Then the sound moves between two words: the old one ends its
//!   sentence as a line of its own, the new one gets everything since (`stt::handover::hand_over_now`). The recording knows
//!   nothing of it.
//! - Only when the new ear hears is the change written down ([`Around::keeps`]): in the recording's marks, and in the state of
//!   the call. From that the second ear, the translation and the live engine's next streams have it (`call::Calls`). What the
//!   new ear heard until then waits, so its first line never stands in a call that is still in the old language.
//! - A new ear that can't be opened changes nothing: the old one goes on, and whoever asked is told.
//! - One change at a time. The next one waits for it.
//!
//! What our user reads in this call ([`reads`]) belongs to the call. The language of the app stays as it is.

use std::any::Any;
use std::sync::{Arc, Mutex, MutexGuard};

use futures_util::future::BoxFuture;
use serde::Serialize;

/// What each side can be changed to: the languages the captions and their translation are in.
pub const CHOICES: [&str; 3] = ["ar", "ur", "en"];

/// The two languages of a call.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Pair {
    /// What our user reads.
    pub reads: String,
    /// What the call is in. `None`: nobody has said it.
    pub speaks: Option<String>,
}

impl Pair {
    /// Both sides as the record of the call shows them (`recorded::Recorded::state`).
    pub fn shown(&self) -> (&str, &str) {
        (&self.reads, self.speaks.as_ref().unwrap_or(&self.reads))
    }

    /// What our user is thought to speak: he may speak his own language and have it translated, so the language of the call says
    /// nothing about him unless it is the one he reads.
    pub fn ours(&self) -> Option<&str> {
        self.speaks.as_deref().filter(|speaks| *speaks == self.reads)
    }
}

/// Who says that a call goes on in other languages.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum By {
    /// Our user picked them: the engine keeps to them, and they count from where the new ear hears.
    Person,
    /// They were heard (`speaks::Watch`): only a hint for the engine, for nobody has said so, and they count from the first
    /// line in them (`from_ms`, on the recording's clock).
    Heard { from_ms: u64 },
}

/// What the ear of a call is asked for.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Asked {
    pub pair: Pair,
    /// Theirs was picked for this call, so the ear keeps to it.
    pub is_picked: bool,
    /// What our user was heard to speak, while that counts. No ear is asked for it, only the server.
    pub heard_of_us: Option<String>,
}

/// Why nothing was changed.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum No {
    /// This call does not run (any more).
    NoCall,
    /// Not one of [`CHOICES`].
    Unknown,
    /// The new ear could not be opened. The old one goes on.
    NotOpened,
}

/// The new ear hears.
#[derive(Default)]
pub struct Since {
    /// From where on, on the recording's clock. `None`: nothing hears the call in the new languages yet (captions are off, or
    /// their stream just broke), so it has to be opened with them.
    pub at_ms: Option<u64>,
    /// Its words wait until this is let go.
    pub waits: Option<Box<dyn Any + Send>>,
}

/// What a change needs of the app around it.
pub trait Around: Send + Sync {
    /// The languages of `recording` now. `None`: it is not the call that is recorded.
    fn pair(&self, recording: &str) -> Option<Pair>;
    /// Whether our user picked theirs for `recording` itself: not in the settings for all calls, and nobody only heard it.
    fn is_picked(&self, recording: &str) -> bool;
    /// The captions of `recording` go on in `pair`. Answers once they do and the old ear has said its last words; Err: there
    /// is no new ear, and nothing has changed.
    fn hears(&self, recording: String, pair: Pair, by: By) -> BoxFuture<'_, Result<Since, String>>;
    /// Our user was heard to speak `language` in `recording`. His ear hears any language and stays as it is; the server opens each
    /// language alone and has to know it (docs/MADAD_API.md, MX-42).
    fn hears_us(&self, _recording: &str, _language: &str) {}
    /// What our user was heard to speak in `recording` ([`Around::hears_us`]), while that counts.
    fn heard_of_us(&self, _recording: &str) -> Option<String> {
        None
    }
    /// Our user picked `pair` for `recording`, which is in it already: no ear is asked for, but what was heard of him may count
    /// no more ([`picked_now`]).
    fn picks_again(&self, _recording: &str, _pair: &Pair) {}
    /// `recording` is in `pair`, and its new ear hears from `at_ms` on: everything that asks for its languages gets these.
    fn keeps(&self, recording: &str, pair: &Pair, by: By, at_ms: Option<u64>);
}

/// The changes of this computer's calls, one after the other.
pub struct Changes {
    around: Arc<dyn Around>,
    turn: tokio::sync::Mutex<()>,
}

impl Changes {
    pub fn new(around: Arc<dyn Around>) -> Arc<Self> {
        Arc::new(Self { around, turn: tokio::sync::Mutex::new(()) })
    }

    pub fn pair(&self, recording: &str) -> Option<Pair> {
        self.around.pair(recording)
    }

    /// [`change`]
    pub async fn change(&self, recording: &str, pair: Pair, by: By) -> Result<(), No> {
        let _one = self.turn.lock().await;
        // Looked at only now: the change before this one is through, and the call may be over.
        let before = self.around.pair(recording).ok_or(No::NoCall)?;
        let known = |language: &str| CHOICES.contains(&language);
        // A side that stays may be in another one: the settings know more languages.
        if (pair.reads != before.reads && !known(&pair.reads)) || (pair.speaks != before.speaks && !pair.speaks.as_deref().is_none_or(known)) {
            return Err(No::Unknown);
        }
        if pair == before {
            if by == By::Person && recording.is_empty() {
                self.around.picks_again(recording, &pair);
            }
            return Ok(());
        }
        self.goes_on(recording, before, pair, by).await
    }

    /// What the ear of `recording` is asked for now. `None`: it is not the call that is recorded.
    pub fn asked(&self, recording: &str) -> Option<Asked> {
        Some(Asked { pair: self.around.pair(recording)?, is_picked: self.around.is_picked(recording), heard_of_us: self.around.heard_of_us(recording) })
    }

    /// Our user was heard to speak `language`. No ear is asked for because of it, so it waits for no other change.
    pub fn heard_us(&self, recording: &str, language: &str) {
        if self.around.pair(recording).is_some() {
            self.around.hears_us(recording, language);
        }
    }

    /// They were heard to speak `speaks` since `from_ms`. The same one as before: the ear shall not keep to it any more.
    /// `was`: what it was asked for when they were heard. What our user picked since then counts more.
    pub async fn heard(&self, recording: &str, was: &Asked, speaks: &str, from_ms: u64) -> Result<(), No> {
        let _one = self.turn.lock().await;
        let now = self.asked(recording).ok_or(No::NoCall)?;
        if (&now.pair.speaks, now.is_picked) != (&was.pair.speaks, was.is_picked) {
            return Ok(());
        }
        let pair = Pair { speaks: Some(speaks.to_string()), ..now.pair.clone() };
        self.goes_on(recording, now.pair, pair, By::Heard { from_ms }).await
    }

    /// The change itself. Its turn has come.
    async fn goes_on(&self, recording: &str, before: Pair, pair: Pair, by: By) -> Result<(), No> {
        let was_picked = self.around.is_picked(recording);
        let since = self.around.hears(recording.to_string(), pair.clone(), by).await.map_err(|why| {
            eprintln!("[echoledger] another language for a call: no new stream ({why}), the one before goes on");
            No::NotOpened
        })?;
        let now = self.around.pair(recording).ok_or(No::NoCall)?;
        // The language chip was pressed meanwhile: the last press counts, and it opens its own stream.
        let is_pressed = now.speaks != before.speaks || self.around.is_picked(recording) != was_picked;
        if is_pressed && (now.speaks != pair.speaks || by != By::Person) {
            return Ok(());
        }
        self.around.keeps(recording, &pair, by, since.at_ms);
        drop(since.waits);
        Ok(())
    }
}

/// The call `recording` goes on in the languages `pair`, because `by` says so. Answers when it does, or why it does not.
pub async fn change(recording: &str, pair: Pair, by: By) -> Result<(), No> {
    let changes = super::changes().ok_or(No::NoCall)?;
    changes.change(recording, pair, by).await
}

/// What our user reads in the call it was changed in.
static READS: Mutex<Option<(String, String)>> = Mutex::new(None);

/// Its name is its own: the check of the main thread's locks goes by names.
fn picked_to_read() -> MutexGuard<'static, Option<(String, String)>> {
    READS.lock().unwrap_or_else(|p| p.into_inner())
}

/// The language our user reads in `recording`: the app's, unless he picked another one for this call.
pub fn reads(recording: &str) -> String {
    let changed = picked_to_read().as_ref().filter(|(of, _)| of == recording).map(|(_, language)| language.clone());
    changed.unwrap_or_else(crate::words::language)
}

/// He picked `language` for `recording`.
pub fn reads_now(recording: &str, language: &str) {
    if reads(recording) != language {
        *picked_to_read() = Some((recording.to_string(), language.to_string()));
    }
}

/// What our user was heard to speak, in the call it was heard in.
static OURS: Mutex<Option<(String, String)>> = Mutex::new(None);

fn heard_ours() -> MutexGuard<'static, Option<(String, String)>> {
    OURS.lock().unwrap_or_else(|p| p.into_inner())
}

/// What our user was heard to speak in `recording`.
pub fn heard_of_us(recording: &str) -> Option<String> {
    heard_ours().as_ref().filter(|(of, _)| of == recording).map(|(_, language)| language.clone())
}

/// `recording` is in `pair` from now on, picked or heard. When it is in the language our user reads he is thought to speak that
/// one, and what was heard of him before counts no more. True: something had been heard.
pub fn picked_now(recording: &str, pair: &Pair) -> bool {
    let is_over = pair.ours().is_some() && heard_of_us(recording).is_some() && recording.is_empty();
    if is_over {
        heard_of_us_now(recording, None);
    }
    is_over
}

/// He was heard to speak `language` in `recording`; `None`: that counts no more.
pub fn heard_of_us_now(recording: &str, language: Option<&str>) {
    let mut heard = heard_ours();
    match language {
        Some(language) => *heard = Some((recording.to_string(), language.to_string())),
        None => drop(heard.take_if(|(of, _)| of == recording)),
    }
}

/// The two languages of a call as the window shows them.
#[derive(Serialize)]
pub struct InCall {
    me: String,
    them: Option<String>,
    choices: [&'static str; 3],
    /// Nobody has said what they speak: it was heard (`speaks::Watch`).
    heard: bool,
}

/// The languages of the call `call`. Null: it does not run.
#[tauri::command]
pub fn madad_languages(state: tauri::State<'_, crate::AppState>, call: String) -> Option<InCall> {
    let Pair { reads: me, speaks: them } = super::changes()?.pair(&call)?;
    Some(InCall { me, them, choices: CHOICES, heard: state.heard_language(&call).is_some() })
}

/// Other languages for it ([`change`]).
#[tauri::command]
pub async fn madad_languages_set(call: String, me: String, them: Option<String>) -> Result<(), No> {
    change(&call, Pair { reads: me, speaks: them }, By::Person).await
}

#[cfg(test)]
mod tests;
