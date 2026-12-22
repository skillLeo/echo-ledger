//! A Call Assistant session's names on the recording's captions (V23-32, docs/API_ASSIST.md 1.9.0-w "Captions that
//! hear the prep's names"): the session's start and each token refresh carry `captions.assemblyai`, an `update` for the
//! recording's open AssemblyAI captions streams (the prep's key terms, and a line ends after at least 128 ms of silence)
//! and a `restore` for when the session ends. [`AssistTerms`] keeps them and hands the frame to send to every captions
//! socket that listens ([`AssistTerms::listen`]); only a socket that runs on AssemblyAI sends it. Dictation and practice
//! never listen, and a reply with no such block changes nothing.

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

/// What a captions socket listens to ([`AssistTerms::listen`]).
pub type TermsListener = watch::Receiver<Option<TermsFrame>>;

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

/// The recording's captions sockets and the Call Assistant session's names ([`assemblyai_frames`]).
pub struct AssistTerms {
    frame: watch::Sender<Option<TermsFrame>>,
    kept: Mutex<Kept>,
}

impl Default for AssistTerms {
    fn default() -> Self {
        Self { frame: watch::channel(None).0, kept: Mutex::default() }
    }
}

impl AssistTerms {
    /// A captions socket's view of the frames: the newest one, each new one as it comes.
    pub fn listen(&self) -> TermsListener {
        self.frame.subscribe()
    }

    /// The frame the sockets have now.
    pub fn frame(&self) -> Option<TermsFrame> {
        self.frame.borrow().clone()
    }

    /// Call Assistant session `id` started beside the recording, its reply's `captions` block with it: the open
    /// AssemblyAI streams hear its names now. An earlier session's names never outlive it here: with no block, its
    /// restore goes instead. True when a frame went out.
    pub fn session_started(&self, id: &str, captions: Option<&serde_json::Value>) -> bool {
        let earlier = std::mem::replace(&mut *self.kept(), Kept { session: Some(id.to_string()), restore: None }).restore;
        if assemblyai_frames(captions).is_some() {
            return self.apply(captions);
        }
        let Some(restore) = earlier else { return false };
        self.frame.send_replace(Some(TermsFrame { text: restore.into(), on_begin: false }));
        true
    }

    /// A token refresh of session `id`, its reply's `captions` block with it: the newest names, only while that session
    /// runs (a refresh answered after its end changes nothing). True when a frame went out.
    pub fn session_refreshed(&self, id: &str, captions: Option<&serde_json::Value>) -> bool {
        if self.kept().session.as_deref() != Some(id) {
            return false;
        }
        self.apply(captions)
    }

    /// Session `id` ended: the streams get the `restore` its replies brought (their plain terms and turn silence again).
    /// Another session's end, or one that brought none, sends nothing. True when a frame went out.
    pub fn session_ended(&self, id: &str) -> bool {
        let restore = {
            let mut kept = self.kept();
            if kept.session.as_deref() != Some(id) {
                return false;
            }
            kept.session = None;
            kept.restore.take()
        };
        let Some(restore) = restore else { return false };
        self.frame.send_replace(Some(TermsFrame { text: restore.into(), on_begin: false }));
        true
    }

    /// Sends a reply's `update` when it brings one that differs from what the sockets have, keeping its `restore`.
    fn apply(&self, captions: Option<&serde_json::Value>) -> bool {
        let Some((update, restore)) = assemblyai_frames(captions) else { return false };
        self.kept().restore = Some(restore);
        let next = TermsFrame { text: update.into(), on_begin: true };
        self.frame.send_if_modified(|now| {
            if now.as_ref() == Some(&next) {
                return false;
            }
            *now = Some(next);
            true
        })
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
        assert!(!socket.has_changed().unwrap());
        assert!(terms.session_started("s1", Some(&captions())));
        assert!(socket.has_changed().unwrap());
        let update = socket.borrow_and_update().clone().unwrap();
        assert!(update.on_begin, "a stream that opens during the session hears them too");
        assert_eq!(sent(&update.text)["keyterms_prompt"], json!(["Mehran Foods", "Sara Khan"]));
        // A refresh with the same names sends nothing again; new ones go; another session's changes nothing.
        assert!(!terms.session_refreshed("s1", Some(&captions())));
        assert!(!socket.has_changed().unwrap());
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
}
