//! A Call Assistant session's names on the recording's captions (V23-32, docs/API_ASSIST.md 1.9.0-w "Captions that
//! hear the prep's names"): the session's start and each token refresh carry `captions.assemblyai`, an `update` for the
//! recording's open AssemblyAI captions streams (the prep's key terms, and a line ends after at least 128 ms of silence)
//! and a `restore` for when the session ends. [`AssistTerms`] keeps them and hands the frame to send to every captions
//! socket that listens ([`AssistTerms::listen`], before its token is asked for); only a socket that runs on AssemblyAI
//! sends it. A socket whose token was made while a session ran, which begins after its end, gets the restore at its
//! start (the server built the names into that token); so does one asked for after the end until the server has
//! answered that end (one it never answers is noted until the recording ends, as on the phone). A socket that begins while a session runs that brought no names yet asks the session for them
//! ([`AskNames`]), so its restore is known however soon the session ends. Dictation and practice never listen, and a
//! reply with no such block changes nothing.

use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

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

/// Asks the server for the running session's names: a fresh session token (`POST …/token`), whose `captions` block goes
/// to [`AssistTerms::session_refreshed`].
pub type AskNames = Arc<dyn Fn() + Send + Sync>;

/// A socket that begins this long after the session was last asked for its names asks again (the answer never came,
/// or it had none for this engine): the server's own 30 s for captions that are down.
pub const ASK_AGAIN_AFTER: Duration = Duration::from_secs(30);

/// What a captions socket listens to ([`AssistTerms::listen`], taken before its token is asked for): the frames as they
/// come, and whether a session's names may be built into its token.
#[derive(Clone, Debug)]
pub struct TermsListener {
    frames: watch::Receiver<Option<TermsFrame>>,
    /// A session's names were on when the socket's token was asked for (its update out, or its end not yet answered by
    /// the server): the server may have built them into the token, so the socket still gets the restore at its start.
    named: bool,
    /// The session as it is now: one that brought no names yet is asked for them when the socket begins.
    kept: Arc<Mutex<Kept>>,
}

impl TermsListener {
    /// Whether `other` listens to the same terms (two sockets of one run).
    pub fn same_channel(&self, other: &Self) -> bool {
        self.frames.same_channel(&other.frames)
    }

    /// What the socket sends once it begins: a running session's update (a stream that opens while it runs), or the
    /// restore of one that ran while its token was made (on when it was asked for, or come since) and ended before the
    /// socket began. None when its token has the plain terms. A session that runs with no names yet is asked for them
    /// ([`Self::ask_for_names`]).
    pub fn at_begin(&mut self) -> Option<TermsFrame> {
        self.ask_for_names();
        let came = self.frames.has_changed().unwrap_or(false);
        let frame = self.frames.borrow_and_update().clone()?;
        (frame.on_begin || self.named || came).then_some(frame)
    }

    /// The socket begins on AssemblyAI while a session runs that brought no names yet (it started with no recording
    /// beside it, or before the server sent them): the socket's token may have them all the same, so the session is
    /// asked for them now, and their restore puts the plain terms back at its end however soon it comes. Once per
    /// [`ASK_AGAIN_AFTER`], outside the guard.
    fn ask_for_names(&self) {
        let ask = {
            let mut kept = lock(&self.kept);
            if kept.session.is_none() || kept.restore.is_some() || kept.asked.is_some_and(|at| at.elapsed() < ASK_AGAIN_AFTER) {
                return;
            }
            kept.asked = Some(Instant::now());
            kept.ask.clone()
        };
        if let Some(ask) = ask {
            ask();
        }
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
    /// How to ask the running session for its names, and when it last was.
    ask: Option<AskNames>,
    asked: Option<Instant>,
    /// A session that ended here whose end the server hasn't answered yet (or never could be told): until it has, it
    /// may build the names into a captions token.
    ending: Option<Ending>,
}

/// A session that ended here before the server answered its end: its id, and whether its restore went out.
#[derive(Debug)]
struct Ending {
    id: String,
    restored: bool,
}

impl std::fmt::Debug for Kept {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("Kept")
            .field("session", &self.session)
            .field("restore", &self.restore.is_some())
            .field("ask", &self.ask.is_some())
            .field("asked", &self.asked)
            .field("ending", &self.ending)
            .finish()
    }
}

fn lock(kept: &Mutex<Kept>) -> std::sync::MutexGuard<'_, Kept> {
    kept.lock().unwrap_or_else(|p| p.into_inner())
}

/// The recording's captions sockets and the Call Assistant session's names ([`assemblyai_frames`]). Every change is
/// checked and sent under the one `kept` guard, so an end's restore is always the last frame its session sends.
pub struct AssistTerms {
    frame: watch::Sender<Option<TermsFrame>>,
    kept: Arc<Mutex<Kept>>,
    /// Tests: runs once between a refresh's check and its send (where an end once could land).
    #[cfg(test)]
    gap: Mutex<Option<Box<dyn FnOnce() + Send>>>,
}

impl Default for AssistTerms {
    fn default() -> Self {
        Self {
            frame: watch::channel(None).0,
            kept: Arc::default(),
            #[cfg(test)]
            gap: Mutex::default(),
        }
    }
}

impl AssistTerms {
    /// A captions socket's view of the frames, taken before its token is asked for: the newest one, each new one as it
    /// comes, and whether a session's names were on then (its update out, or its restore out but its end not yet
    /// answered by the server).
    pub fn listen(&self) -> TermsListener {
        let kept = self.kept();
        let frames = self.frame.subscribe();
        let named = frames.borrow().as_ref().is_some_and(|f| f.on_begin) || kept.ending.as_ref().is_some_and(|e| e.restored);
        drop(kept);
        TermsListener { frames, named, kept: self.kept.clone() }
    }

    /// The frame the sockets have now.
    pub fn frame(&self) -> Option<TermsFrame> {
        self.frame.borrow().clone()
    }

    /// Call Assistant session `id` started beside the recording, its reply's `captions` block with it: the open
    /// AssemblyAI streams hear its names now. An earlier session's names never outlive it here: with no block, its
    /// restore goes instead. `ask` asks the session for its names when a socket begins before any came. True when a
    /// frame went out.
    pub fn session_started(&self, id: &str, captions: Option<&serde_json::Value>, ask: Option<AskNames>) -> bool {
        let mut kept = self.kept();
        let earlier = std::mem::replace(&mut *kept, Kept { session: Some(id.to_string()), ask, ..Kept::default() }).restore;
        match assemblyai_frames(captions) {
            Some(frames) => self.apply(&mut kept, frames),
            None => earlier.is_some_and(|restore| self.put_back(&kept, restore)),
        }
    }

    /// A token refresh of session `id`, its reply's `captions` block with it: the newest names, only while that session
    /// runs. Answered after its end, it changes nothing, but for a session that ended with no names to put back: their
    /// restore goes then ([`Self::restore_late`]). True when a frame went out.
    pub fn session_refreshed(&self, id: &str, captions: Option<&serde_json::Value>) -> bool {
        // One guard from the check to the send: the session's end waits for it, so its restore comes after.
        let mut kept = self.kept();
        if kept.session.as_deref() != Some(id) {
            return self.restore_late(&mut kept, id, captions);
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

    /// Session `id` ended: the streams get the `restore` its replies brought (their plain terms and turn silence again),
    /// and so does every socket asked for until the server has answered the end ([`Self::end_answered`]). Another
    /// session's end, or one that brought none, sends nothing. True when a frame went out.
    pub fn session_ended(&self, id: &str) -> bool {
        let mut kept = self.kept();
        if kept.session.as_deref() != Some(id) {
            return false;
        }
        let restore = kept.restore.take();
        *kept = Kept { ending: Some(Ending { id: id.to_string(), restored: restore.is_some() }), ..Kept::default() };
        let Some(restore) = restore else { return false };
        self.put_back(&kept, restore)
    }

    /// The server answered session `id`'s end (or had ended it already): from now on it builds no names into a captions
    /// token, so a socket asked for later has nothing to put back. An end it never answered (no connection, a session
    /// taken over elsewhere) keeps the restore for every new socket until the recording ends or the next session starts.
    pub fn end_answered(&self, id: &str) {
        let mut kept = self.kept();
        if kept.ending.as_ref().is_some_and(|e| e.id == id) {
            kept.ending = None;
        }
    }

    /// The recording ended: a session end the server never answered is noted no more. The next recording's captions
    /// tokens are its own, never built with that session's names, and its restore (that recording's terms) isn't theirs.
    pub fn recording_ended(&self) {
        self.kept().ending = None;
    }

    /// Names a socket asked for ([`TermsListener::at_begin`]) that came after session `id` ended here with none to put
    /// back, its end not yet answered by the server: that socket may have them in its token, so their restore goes now.
    /// Under the `kept` guard.
    fn restore_late(&self, kept: &mut Kept, id: &str, captions: Option<&serde_json::Value>) -> bool {
        if !kept.ending.as_ref().is_some_and(|e| e.id == id && !e.restored) {
            return false;
        }
        let Some((_, restore)) = assemblyai_frames(captions) else { return false };
        if let Some(ending) = kept.ending.as_mut() {
            ending.restored = true;
        }
        self.put_back(kept, restore)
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
        lock(&self.kept)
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
        assert!(!terms.session_started("s0", None, None));
        assert!(!terms.session_ended("s0"));
        assert!(!socket.frames.has_changed().unwrap());
        assert!(terms.session_started("s1", Some(&captions()), None));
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
        assert!(terms.session_started("s3", Some(&more), None));
        assert!(terms.session_started("s4", None, None));
        assert_eq!(terms.frame().unwrap(), TermsFrame { text: assemblyai_frames(Some(&more)).unwrap().1.into(), on_begin: false });
        assert!(!terms.session_ended("s3"), "s3 is over");
        assert!(!terms.session_ended("s4"), "s4 brought no names to put back");
    }

    #[test]
    fn an_end_that_lands_while_a_refresh_sends_still_puts_the_terms_back_last() {
        let terms = Arc::new(AssistTerms::default());
        assert!(terms.session_started("s1", Some(&captions()), None));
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
        assert!(terms.session_started("s1", Some(&captions()), None));
        let mut during = terms.listen();
        assert!(terms.session_ended("s1"));
        let restore = during.at_begin().expect("the restore");
        assert!(!restore.on_begin && sent(&restore.text)["min_turn_silence"] == 80);
        // Asked for after the end, before the server answered it: the server may still have built the names in.
        assert_eq!(terms.listen().at_begin(), Some(restore.clone()));
        terms.end_answered("s0");
        assert_eq!(terms.listen().at_begin(), Some(restore), "another session's answer");
        // Asked for once the server answered the end: its token has the plain terms, nothing to send.
        terms.end_answered("s1");
        assert_eq!(terms.listen().at_begin(), None);
        // Asked for with no session, one that started and ended before it began: maybe in its token, so the restore.
        let mut between = terms.listen();
        assert!(terms.session_started("s2", Some(&captions()), None));
        assert!(terms.session_ended("s2"));
        assert!(between.at_begin().is_some_and(|f| !f.on_begin));
        // Begun while a session runs: its update, whenever it was asked for.
        let mut before = terms.listen();
        assert!(terms.session_started("s3", Some(&captions()), None));
        assert!(before.at_begin().is_some_and(|f| f.on_begin));
        assert!(terms.listen().at_begin().is_some_and(|f| f.on_begin));
    }

    #[test]
    fn an_end_the_server_never_answered_keeps_the_restore_for_new_sockets_until_the_recording_ends_or_a_session_starts() {
        let terms = AssistTerms::default();
        assert!(terms.session_started("s1", Some(&captions()), None));
        assert!(terms.session_ended("s1"));
        // No connection: the server ends it by its own time, building the names in until then.
        for _ in 0..3 {
            assert!(terms.listen().at_begin().is_some_and(|f| !f.on_begin && sent(&f.text)["min_turn_silence"] == 80));
        }
        // The recording ends: the next one's sockets never get this recording's terms.
        terms.recording_ended();
        assert_eq!(terms.listen().at_begin(), None);
        assert!(terms.session_started("s1", Some(&captions()), None));
        assert!(terms.session_ended("s1"));
        // The next session's start is the server's word that s1 is over: its names, or nothing to put back.
        assert!(!terms.session_started("s2", None, None));
        assert_eq!(terms.listen().at_begin(), None);
        // A session that ended with no names to put back keeps nothing for new sockets either.
        assert!(!terms.session_ended("s2"));
        assert_eq!(terms.listen().at_begin(), None);
    }

    /// An [`AskNames`] that counts how often it was asked.
    fn counting() -> (AskNames, Arc<std::sync::atomic::AtomicUsize>) {
        let asked = Arc::new(std::sync::atomic::AtomicUsize::new(0));
        let count = asked.clone();
        (Arc::new(move || {
            count.fetch_add(1, std::sync::atomic::Ordering::SeqCst);
        }), asked)
    }

    #[test]
    fn a_socket_that_begins_before_the_session_brought_names_asks_for_them_once_and_its_end_puts_them_back() {
        use std::sync::atomic::Ordering::SeqCst;
        let terms = AssistTerms::default();
        // No session, or one that brought its names: nothing to ask.
        let (ask, asked) = counting();
        assert_eq!(terms.listen().at_begin(), None);
        assert!(terms.session_started("s0", Some(&captions()), Some(ask)));
        assert!(terms.listen().at_begin().is_some());
        assert_eq!(asked.load(SeqCst), 0);
        // A session with none yet (it started with no recording beside it): the first socket to begin asks.
        let (ask, asked) = counting();
        assert!(terms.session_started("s1", None, Some(ask)), "s0's restore");
        let mut first = terms.listen();
        assert_eq!(first.at_begin(), None);
        assert_eq!(asked.load(SeqCst), 1);
        // The other channel's socket, a moment later: the question is already out.
        assert_eq!(terms.listen().at_begin(), None);
        assert_eq!(asked.load(SeqCst), 1);
        // Asked again once the wait has passed with no answer.
        lock(&terms.kept).asked = Some(Instant::now() - ASK_AGAIN_AFTER);
        terms.listen().at_begin();
        assert_eq!(asked.load(SeqCst), 2);
        // The answer: the names go to the open sockets, a socket that begins now sends them, and asks nothing.
        assert!(terms.session_refreshed("s1", Some(&captions())));
        assert!(first.frames.has_changed().unwrap());
        assert!(terms.listen().at_begin().is_some_and(|f| f.on_begin));
        assert_eq!(asked.load(SeqCst), 2);
        // However soon it ends, its restore is known.
        assert!(terms.session_ended("s1"));
        assert!(terms.frame().is_some_and(|f| !f.on_begin && sent(&f.text)["min_turn_silence"] == 80));
        // After the end nothing asks.
        terms.listen().at_begin();
        assert_eq!(asked.load(SeqCst), 2);
    }

    #[test]
    fn names_that_come_after_the_session_ended_with_none_still_put_the_plain_terms_back() {
        let terms = AssistTerms::default();
        let (ask, _) = counting();
        assert!(!terms.session_started("s1", None, Some(ask)));
        let mut socket = terms.listen();
        assert_eq!(socket.at_begin(), None);
        // It ends before the answer: nothing to put back yet.
        assert!(!terms.session_ended("s1"));
        assert_eq!(terms.listen().at_begin(), None);
        // The answer that was on its way: only the restore goes (the session is over), once.
        assert!(!terms.session_refreshed("s2", Some(&captions())), "another session's");
        assert!(terms.session_refreshed("s1", Some(&captions())));
        let restore = terms.frame().unwrap();
        assert!(!restore.on_begin && sent(&restore.text)["min_turn_silence"] == 80);
        assert_eq!(socket.at_begin(), Some(restore.clone()), "the socket that began with the names");
        assert!(!terms.session_refreshed("s1", Some(&captions())), "once");
        // Until the server answers the end, a new socket gets it too.
        assert_eq!(terms.listen().at_begin(), Some(restore));
        terms.end_answered("s1");
        assert_eq!(terms.listen().at_begin(), None);
        // An answer after the server answered the end changes nothing.
        assert!(!terms.session_refreshed("s1", Some(&captions())));
    }
}
