//! A Call Assistant session's names on the recording's captions (V23-32, docs/API_ASSIST.md 1.9.0-w "Captions that
//! hear the prep's names"): the session's start and each token refresh carry `captions.assemblyai`, an `update` for the
//! recording's open AssemblyAI captions streams (the prep's key terms, and a line ends after at least 128 ms of silence)
//! and a `restore` for when the session ends. [`AssistTerms`] keeps them and hands the frame to send to every captions
//! socket that listens ([`AssistTerms::listen`], before its token is asked for); only a socket that runs on AssemblyAI
//! sends it. A socket whose token was made while a session ran, which begins after its end, gets the restore at its
//! start (the server built the names into that token). Dictation and practice never listen, and a reply with no such
//! block changes nothing.

use std::sync::{Arc, Mutex};

use tokio::sync::watch;

/// The turn silence (ms) a Call Assistant's captions end a line after at least: fewer questions split in two.
pub const ASSIST_TURN_SILENCE_MS: u64 = 128;

/// A frame for the captions sockets: its text, and whether a socket that begins after it came sends it too (an
/// `update` does, so a stream that opens during the session hears the names from its first words; a `restore` doesn't,
/// a new socket's token having the plain terms already).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct TermsFrame {
    pub text: Arc<str>,
    pub on_begin: bool,
}

/// What a captions socket listens to ([`AssistTerms::listen`], taken before its token is asked for): the frames as they
/// come, and whether a session's names may be built into its token.
#[derive(Clone, Debug)]
pub struct TermsListener {
    frames: watch::Receiver<Option<TermsFrame>>,
    /// A session's names were on when the socket's token was asked for: the server built them into the token, so a
    /// session that ends before the socket begins still owes it the restore.
    named: bool,
}

impl TermsListener {
    /// Whether `other` listens to the same terms (two sockets of one run).
    pub fn same_channel(&self, other: &Self) -> bool {
        self.frames.same_channel(&other.frames)
    }

    /// What the socket sends once it begins: a running session's update (a stream that opens while it runs), or the
    /// restore of one that ran while its token was made (on when it was asked for, or come since) and ended before the
    /// socket began. None when its token has the plain terms.
    pub fn at_begin(&mut self) -> Option<TermsFrame> {
        let came = self.frames.has_changed().unwrap_or(false);
        let frame = self.frames.borrow_and_update().clone()?;
        (frame.on_begin || self.named || came).then_some(frame)
    }

    /// The next frame, as it changes: `Some` with it; `None` once nothing more can come.
    pub async fn next(&mut self) -> Option<Option<TermsFrame>> {
        self.frames.changed().await.ok()?;
        Some(self.frames.borrow_and_update().clone())
    }
}

/// The `update` and `restore` frames of a reply's `captions` block (pure): both objects of type
/// `UpdateConfiguration`, as text; the update's turn silence at least [`ASSIST_TURN_SILENCE_MS`] (a slower one the
/// server chose stays). None when the reply has no such block (`captions` or `assemblyai` null, another engine).
pub fn assemblyai_frames(captions: Option<&serde_json::Value>) -> Option<(String, String)> {
    let block = captions?.get("assemblyai")?;
    let frame = |name: &str| block.get(name).filter(|f| f.get("type").and_then(|t| t.as_str()) == Some("UpdateConfiguration")).cloned();
    let (mut update, restore) = (frame("update")?, frame("restore")?);
    let silence = update.get("min_turn_silence").and_then(|s| s.as_u64()).unwrap_or(0).max(ASSIST_TURN_SILENCE_MS);
    update["min_turn_silence"] = silence.into();
    Some((update.to_string(), restore.to_string()))
}

/// The session whose names the captions hear, and the frame that puts them back.
#[derive(Default)]
struct Kept {
    session: Option<String>,
    restore: Option<String>,
}

/// The recording's captions sockets and the Call Assistant session's names ([`assemblyai_frames`]). Every change is
/// checked and sent under the one `kept` guard, so an end's restore is always the last frame its session sends.
pub struct AssistTerms {
    frame: watch::Sender<Option<TermsFrame>>,
    kept: Mutex<Kept>,
    /// Tests: runs once between a refresh's check and its send (where an end once could land).
    #[cfg(test)]
    gap: Mutex<Option<Box<dyn FnOnce() + Send>>>,
}

impl Default for AssistTerms {
    fn default() -> Self {
        Self {
            frame: watch::channel(None).0,
            kept: Mutex::default(),
            #[cfg(test)]
            gap: Mutex::default(),
        }
    }
}

impl AssistTerms {
    /// A captions socket's view of the frames, taken before its token is asked for: the newest one, each new one as it
    /// comes, and whether a session's names were on then.
    pub fn listen(&self) -> TermsListener {
        let frames = self.frame.subscribe();
        let named = frames.borrow().as_ref().is_some_and(|f| f.on_begin);
        TermsListener { frames, named }
    }

    /// The frame the sockets have now.
    pub fn frame(&self) -> Option<TermsFrame> {
        self.frame.borrow().clone()
    }

    /// Call Assistant session `id` started beside the recording, its reply's `captions` block with it: the open
    /// AssemblyAI streams hear its names now. An earlier session's names never outlive it here: with no block, its
    /// restore goes instead. True when a frame went out.
    pub fn session_started(&self, id: &str, captions: Option<&serde_json::Value>) -> bool {
        let mut kept = self.kept();
        let earlier = std::mem::replace(&mut *kept, Kept { session: Some(id.to_string()), restore: None }).restore;
        match assemblyai_frames(captions) {
            Some(frames) => self.apply(&mut kept, frames),
            None => earlier.is_some_and(|restore| self.put_back(&kept, restore)),
        }
    }

    /// A token refresh of session `id`, its reply's `captions` block with it: the newest names, only while that session
    /// runs (a refresh answered after its end changes nothing). True when a frame went out.
    pub fn session_refreshed(&self, id: &str, captions: Option<&serde_json::Value>) -> bool {
        // One guard from the check to the send: the session's end waits for it, so its restore comes after.
        let mut kept = self.kept();
        if kept.session.as_deref() != Some(id) {
            return false;
        }
        #[cfg(test)]
        {
            let gap = self.gap.lock().unwrap_or_else(|p| p.into_inner()).take();
            if let Some(gap) = gap {
                gap();
            }
        }
        let Some(frames) = assemblyai_frames(captions) else { return false };
        self.apply(&mut kept, frames)
    }

    /// Session `id` ended: the streams get the `restore` its replies brought (their plain terms and turn silence again).
    /// Another session's end, or one that brought none, sends nothing. True when a frame went out.
    pub fn session_ended(&self, id: &str) -> bool {
        let mut kept = self.kept();
        if kept.session.as_deref() != Some(id) {
            return false;
        }
        kept.session = None;
        let Some(restore) = kept.restore.take() else { return false };
        self.put_back(&kept, restore)
    }

    /// Sends a reply's `update` (its `frames`) when it differs from what the sockets have, keeping its `restore`; under
    /// the `kept` guard.
    fn apply(&self, kept: &mut Kept, (update, restore): (String, String)) -> bool {
        kept.restore = Some(restore);
        let next = TermsFrame { text: update.into(), on_begin: true };
        self.frame.send_if_modified(|now| {
            if now.as_ref() == Some(&next) {
                return false;
            }
            *now = Some(next);
            true
        })
    }

    /// Sends `restore` to the sockets; under the `kept` guard (`_kept`), so no session's update can follow it unseen.
    fn put_back(&self, _kept: &Kept, restore: String) -> bool {
        self.frame.send_replace(Some(TermsFrame { text: restore.into(), on_begin: false }));
        true
    }

    fn kept(&self) -> std::sync::MutexGuard<'_, Kept> {
        self.kept.lock().unwrap_or_else(|p| p.into_inner())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::{Value, json};

    fn captions() -> Value {
        json!({"keyterms": ["Mehran Foods", "Sara Khan"],
               "assemblyai": {"update": {"type": "UpdateConfiguration", "keyterms_prompt": ["Mehran Foods", "Sara Khan"], "min_turn_silence": 128},
                              "restore": {"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"], "min_turn_silence": 80}}})
    }

    fn sent(text: &str) -> Value {
        serde_json::from_str(text).unwrap()
    }

    #[test]
    fn a_reply_s_assemblyai_block_gives_the_update_and_the_restore() {
        let (update, restore) = assemblyai_frames(Some(&captions())).unwrap();
        assert_eq!(sent(&update), json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Mehran Foods", "Sara Khan"], "min_turn_silence": 128}));
        assert_eq!(sent(&restore), json!({"type": "UpdateConfiguration", "keyterms_prompt": ["Acme Holdings"], "min_turn_silence": 80}));
        // A Call Assistant's captions end a line after 128 ms at least; a slower setting stays.
        let mut quick = captions();
        quick["assemblyai"]["update"]["min_turn_silence"] = json!(80);
        assert_eq!(sent(&assemblyai_frames(Some(&quick)).unwrap().0)["min_turn_silence"], 128);
        quick["assemblyai"]["update"].as_object_mut().unwrap().remove("min_turn_silence");
        assert_eq!(sent(&assemblyai_frames(Some(&quick)).unwrap().0)["min_turn_silence"], 128);
        let mut slow = captions();
        slow["assemblyai"]["update"]["min_turn_silence"] = json!(400);
        assert_eq!(sent(&assemblyai_frames(Some(&slow)).unwrap().0)["min_turn_silence"], 400);
        // No block, another engine, or something else: nothing.
        assert_eq!(assemblyai_frames(None), None);
        assert_eq!(assemblyai_frames(Some(&Value::Null)), None);
        assert_eq!(assemblyai_frames(Some(&json!({"keyterms": ["Mehran Foods"], "assemblyai": null}))), None);
        let mut odd = captions();
        odd["assemblyai"]["update"]["type"] = json!("Terminate");
        assert_eq!(assemblyai_frames(Some(&odd)), None, "only an UpdateConfiguration is ever sent");
        let mut half = captions();
        half["assemblyai"].as_object_mut().unwrap().remove("restore");
        assert_eq!(assemblyai_frames(Some(&half)), None, "never names it can't put back");
    }

    #[test]
    fn a_session_s_names_go_at_its_start_and_its_restore_at_its_end() {
        let terms = AssistTerms::default();
        let mut socket = terms.listen();
        // No captions block: nothing, and its end sends nothing either.
        assert!(!terms.session_started("s0", None));
        assert!(!terms.session_ended("s0"));
        assert!(!socket.frames.has_changed().unwrap());
        assert!(terms.session_started("s1", Some(&captions())));
        assert!(socket.frames.has_changed().unwrap());
        let update = socket.frames.borrow_and_update().clone().unwrap();
        assert!(update.on_begin, "a stream that opens during the session hears them too");
        assert_eq!(sent(&update.text)["keyterms_prompt"], json!(["Mehran Foods", "Sara Khan"]));
        // A refresh with the same names sends nothing again; new ones go; another session's changes nothing.
        assert!(!terms.session_refreshed("s1", Some(&captions())));
        assert!(!socket.frames.has_changed().unwrap());
        let mut more = captions();
        more["assemblyai"]["update"]["keyterms_prompt"] = json!(["Mehran Foods", "Sara Khan", "Laravel"]);
        assert!(terms.session_refreshed("s1", Some(&more)));
        assert!(!terms.session_refreshed("s2", Some(&captions())));
        assert!(!terms.session_ended("s2"), "another session's end");
        // The end: the restore, which a stream opening later doesn't send (its token has the plain terms).
        assert!(terms.session_ended("s1"));
        let restore = terms.frame().unwrap();
        assert_eq!((sent(&restore.text)["min_turn_silence"].clone(), restore.on_begin), (json!(80), false));
        assert!(!terms.session_ended("s1"), "once");
        assert!(!terms.session_refreshed("s1", Some(&more)), "a refresh answered after the end");
        // A session whose end never came here: the next one's names replace its own, or with none, its restore goes.
        assert!(terms.session_started("s3", Some(&more)));
        assert!(terms.session_started("s4", None));
        assert_eq!(terms.frame().unwrap(), TermsFrame { text: assemblyai_frames(Some(&more)).unwrap().1.into(), on_begin: false });
        assert!(!terms.session_ended("s3"), "s3 is over");
        assert!(!terms.session_ended("s4"), "s4 brought no names to put back");
    }

    #[test]
    fn an_end_that_lands_while_a_refresh_sends_still_puts_the_terms_back_last() {
        let terms = Arc::new(AssistTerms::default());
        assert!(terms.session_started("s1", Some(&captions())));
        // The session's end comes between the refresh's check and its send.
        let ending = Arc::new(Mutex::new(None));
        let (ends, handle) = (terms.clone(), ending.clone());
        *terms.gap.lock().unwrap() = Some(Box::new(move || {
            *handle.lock().unwrap() = Some(std::thread::spawn(move || ends.session_ended("s1")));
            std::thread::sleep(std::time::Duration::from_millis(150));
        }));
        let mut more = captions();
        more["assemblyai"]["update"]["keyterms_prompt"] = json!(["Mehran Foods", "Sara Khan", "Laravel"]);
        assert!(terms.session_refreshed("s1", Some(&more)), "the refresh it was already sending");
        let ended = ending.lock().unwrap().take().expect("the end came").join().unwrap();
        assert!(ended, "the end puts the terms back after it");
        let last = terms.frame().unwrap();
        assert_eq!((sent(&last.text)["min_turn_silence"].clone(), last.on_begin), (json!(80), false), "the restore is the last frame; a stream that opens later doesn't send it");
        assert!(!terms.session_refreshed("s1", Some(&more)), "and nothing of the session after it");
    }

    #[test]
    fn a_socket_whose_token_had_the_names_gets_the_restore_at_its_start_when_the_session_ended_before() {
        let terms = AssistTerms::default();
        // Asked for while the session ran, begun after its end: the restore.
        assert!(terms.session_started("s1", Some(&captions())));
        let mut during = terms.listen();
        assert!(terms.session_ended("s1"));
        let restore = during.at_begin().expect("the restore");
        assert!(!restore.on_begin && sent(&restore.text)["min_turn_silence"] == 80);
        // Asked for after the end: its token has the plain terms, nothing to send.
        assert_eq!(terms.listen().at_begin(), None);
        // Asked for with no session, one that started and ended before it began: maybe in its token, so the restore.
        let mut between = terms.listen();
        assert!(terms.session_started("s2", Some(&captions())));
        assert!(terms.session_ended("s2"));
        assert!(between.at_begin().is_some_and(|f| !f.on_begin));
        // Begun while a session runs: its update, whenever it was asked for.
        let mut before = terms.listen();
        assert!(terms.session_started("s3", Some(&captions())));
        assert!(before.at_begin().is_some_and(|f| f.on_begin));
        assert!(terms.listen().at_begin().is_some_and(|f| f.on_begin));
    }
}
