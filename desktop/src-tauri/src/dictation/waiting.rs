//! A dictation no speech engine has room for: its sound waits in memory while another engine is asked for, and its words
//! are typed a little later. Nothing of it is ever written to the disk.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, PoisonError};
use std::time::{Duration, Instant};

use tokio::sync::watch;

use crate::error::{AppError, AppResult};
use crate::stt::sounds::UNHEARD_MAX;

/// Words that come later than this after the person has finished are copied, never typed: another window may be in front
/// by then, and they would land in somebody else's chat.
pub const TYPED_WITHIN: Duration = Duration::from_secs(5);

/// The server is asked again at the soonest and at the latest after this long.
const ASK_AGAIN: (Duration, Duration) = (Duration::from_secs(1), Duration::from_secs(10));

/// One dictation's wait for an engine with room.
#[derive(Debug)]
pub struct Waiting {
    /// The person still wants its words. While true the sound may go to an engine (the stream's audio gate).
    wanted: Arc<AtomicBool>,
    cancelled: watch::Sender<bool>,
    /// When no engine had room for the first time.
    since: Mutex<Option<Instant>>,
    /// Should its engine refuse it, another one is asked for.
    moves_on: AtomicBool,
    /// The person has finished, and its last words are waited for.
    finishing: AtomicBool,
    /// An engine has heard all of its sound, up to its end.
    heard_out: AtomicBool,
    /// The refusal of the engine it is with has gone to the server.
    told: AtomicBool,
}

impl Default for Waiting {
    fn default() -> Self {
        Self { wanted: Arc::new(AtomicBool::new(true)), cancelled: watch::channel(false).0, since: Mutex::default(), moves_on: AtomicBool::new(false), finishing: AtomicBool::new(false), heard_out: AtomicBool::new(false), told: AtomicBool::new(false) }
    }
}

impl Waiting {
    /// The gate of its sound.
    pub fn gate(&self) -> Arc<AtomicBool> {
        self.wanted.clone()
    }

    pub fn wanted(&self) -> bool {
        self.wanted.load(Ordering::SeqCst)
    }

    /// Its stream asks for another engine should this one have no room.
    pub fn moves_on(&self) {
        self.moves_on.store(true, Ordering::SeqCst);
    }

    /// The person has finished. One whose stream may move on to another engine holds its place until its words are there.
    pub fn finish(&self) {
        self.finishing.store(self.moves_on.load(Ordering::SeqCst), Ordering::SeqCst);
    }

    /// Its words are still to come: no other dictation starts meanwhile, or the words of one would go where the other's
    /// belong.
    pub fn holds_its_place(&self) -> bool {
        self.wanted() && (self.waited() || self.finishing.load(Ordering::SeqCst))
    }

    /// The person has finished and no word has come: its engine may still refuse it, and its words come later then.
    pub fn may_still_wait(&self, heard: bool) -> bool {
        self.waited() || (!heard && self.moves_on.load(Ordering::SeqCst))
    }

    /// The person cancelled, or it is done: what waits goes to nobody, and no word of it is taken any more.
    pub fn cancel(&self) {
        self.wanted.store(false, Ordering::SeqCst);
        self.cancelled.send_replace(true);
    }

    /// No engine had room at `now`.
    pub fn no_room(&self, now: Instant) {
        self.since.lock().unwrap_or_else(PoisonError::into_inner).get_or_insert(now);
        self.told.store(true, Ordering::SeqCst);
    }

    /// Whether it ever had to wait: its words may then come late.
    pub fn waited(&self) -> bool {
        self.since.lock().unwrap_or_else(PoisonError::into_inner).is_some()
    }

    /// Its stream ended well.
    pub fn heard_out(&self) {
        self.heard_out.store(true, Ordering::SeqCst);
    }

    /// No engine heard it to its end, whether it waited for one or its only one was lost. Without a word of it the box then
    /// says why; one that was heard, and in which nobody spoke, closes as always.
    pub fn says_why(&self) -> bool {
        (self.waited() || self.moves_on.load(Ordering::SeqCst)) && !self.heard_out.load(Ordering::SeqCst)
    }

    /// Another engine takes it.
    pub fn moved(&self) {
        self.told.store(false, Ordering::SeqCst);
    }

    /// That its engine refused it was told to the server when another one was asked for: its end does not tell it again.
    pub fn refusal_told(&self) -> bool {
        self.told.load(Ordering::SeqCst)
    }

    /// How long until the server is asked again after it answered `error` at `now`. None: it is no use, or more sound
    /// than is kept would have to wait.
    pub fn ask_again(&self, error: &AppError, now: Instant) -> Option<Duration> {
        let may_pass = match error {
            AppError::Network(_) => true,
            AppError::Server { status, .. } => *status == 408 || *status == 429 || *status >= 500,
            _ => false,
        };
        let since = (*self.since.lock().unwrap_or_else(PoisonError::into_inner)).unwrap_or(now);
        let wait = Duration::from_secs(error.retry_after_secs().unwrap_or(2)).clamp(ASK_AGAIN.0, ASK_AGAIN.1);
        (may_pass && self.wanted() && now.duration_since(since) + wait < UNHEARD_MAX).then_some(wait)
    }

    /// `wait` has passed (true), or the person cancelled (false).
    pub async fn pause(&self, wait: Duration) -> bool {
        let mut cancelled = self.cancelled.subscribe();
        tokio::select! {
            _ = cancelled.wait_for(|cancelled| *cancelled) => false,
            () = tokio::time::sleep(wait) => true,
        }
    }
}

/// The server has heard what it was `asked`: without network it may know nothing of it.
pub fn server_heard<T>(asked: &AppResult<T>) -> bool {
    !matches!(asked, Err(AppError::Network(_)))
}

/// Whether words that came `after` the person had finished are typed where they are now, or copied for them.
pub fn typed_there(after: Duration) -> bool {
    after <= TYPED_WITHIN
}

#[cfg(test)]
mod tests {
    use super::*;

    fn full(retry_after_secs: Option<u64>) -> AppError {
        AppError::Server { status: 429, message: String::new(), code: Some("engines_full".into()), retry_after_secs }
    }

    #[test]
    fn the_server_is_asked_again_while_all_of_the_sound_is_still_kept_and_no_longer() {
        let (waiting, start) = (Waiting::default(), Instant::now());
        assert!(!waiting.waited());
        waiting.no_room(start);
        waiting.no_room(start + Duration::from_secs(9));
        assert!(waiting.waited());
        assert_eq!(waiting.ask_again(&full(Some(3)), start), Some(Duration::from_secs(3)));
        assert_eq!(waiting.ask_again(&full(None), start), Some(Duration::from_secs(2)));
        assert_eq!(waiting.ask_again(&full(Some(0)), start), Some(Duration::from_secs(1)), "never at once, again and again");
        assert_eq!(waiting.ask_again(&full(Some(600)), start), Some(Duration::from_secs(10)), "room may come sooner");
        assert!(waiting.ask_again(&full(Some(3)), start + Duration::from_secs(56)).is_some());
        assert_eq!(waiting.ask_again(&full(Some(3)), start + Duration::from_secs(57)), None, "counted from the first refusal");
    }

    #[test]
    fn an_answer_that_stays_the_same_is_not_asked_for_again() {
        let (waiting, now) = (Waiting::default(), Instant::now());
        waiting.no_room(now);
        let plan = AppError::Server { status: 403, message: String::new(), code: Some("feature_not_in_plan".into()), retry_after_secs: None };
        assert_eq!(waiting.ask_again(&plan, now), None);
        let down = AppError::Server { status: 503, message: String::new(), code: None, retry_after_secs: None };
        assert!(waiting.ask_again(&down, now).is_some());
    }

    #[tokio::test]
    async fn a_cancel_ends_the_wait_at_once_and_closes_the_gate_of_its_sound() {
        let waiting = Arc::new(Waiting::default());
        let gate = waiting.gate();
        waiting.no_room(Instant::now());
        let (other, started) = (waiting.clone(), Instant::now());
        tokio::spawn(async move {
            tokio::time::sleep(Duration::from_millis(20)).await;
            other.cancel();
        });
        assert!(!waiting.pause(Duration::from_secs(30)).await);
        assert!(started.elapsed() < Duration::from_secs(5));
        assert!(!gate.load(Ordering::SeqCst), "nothing more leaves this computer");
        assert_eq!(waiting.ask_again(&full(Some(1)), Instant::now()), None);
        assert!(!waiting.pause(Duration::from_secs(30)).await, "nor after it");
        assert!(Waiting::default().pause(Duration::from_millis(1)).await);
    }

    #[test]
    fn a_dictation_that_heard_nothing_yet_may_still_be_refused_after_it_was_finished() {
        let waiting = Waiting::default();
        assert!(!waiting.may_still_wait(false), "nobody asks another engine for it: done as always");
        waiting.moves_on();
        assert!(waiting.may_still_wait(false));
        assert!(!waiting.may_still_wait(true), "its engine took it");
        waiting.no_room(Instant::now());
        assert!(waiting.may_still_wait(true), "words of the wait may still follow");
    }

    #[test]
    fn a_wait_says_why_no_word_came_only_when_no_engine_heard_it_to_its_end() {
        let waiting = Waiting::default();
        assert!(!waiting.says_why(), "it never waited: as always");
        waiting.no_room(Instant::now());
        assert!(waiting.says_why(), "nobody heard it, or its engine was lost");
        waiting.heard_out();
        assert!(!waiting.says_why(), "heard, and nobody had spoken: \"did not start\" would not be true");
        // Its engine was not full, and was lost before it heard a word: the box says so too.
        let waiting = Waiting::default();
        waiting.moves_on();
        assert!(waiting.says_why());
        waiting.heard_out();
        assert!(!waiting.says_why());
    }

    #[test]
    fn an_engine_that_refused_is_reported_once_by_who_looks_for_another() {
        let waiting = Waiting::default();
        assert!(!waiting.refusal_told(), "nobody asked for another engine: its end tells it");
        waiting.no_room(Instant::now());
        assert!(waiting.refusal_told());
        waiting.moved();
        assert!(!waiting.refusal_told(), "the next engine's refusal is another one");
    }

    #[test]
    fn the_engine_that_refused_is_named_until_the_server_has_heard_it() {
        assert!(!server_heard::<()>(&Err(AppError::Network("no network".into()))), "it may know nothing of it");
        assert!(server_heard::<()>(&Err(full(None))));
        assert!(server_heard(&Ok(())));
    }

    #[test]
    fn words_that_come_long_after_the_person_finished_are_copied_never_typed_into_another_window() {
        assert!(typed_there(Duration::from_millis(900)), "one that had its engine is typed as always");
        assert!(typed_there(Duration::from_secs(5)));
        assert!(!typed_there(Duration::from_secs(6)));
    }

    #[test]
    fn a_finished_dictation_holds_its_place_until_it_is_done_so_no_other_one_gets_its_words() {
        let waiting = Waiting::default();
        waiting.finish();
        assert!(!waiting.holds_its_place(), "nobody asks another engine for it: as always");
        waiting.moves_on();
        assert!(!waiting.holds_its_place(), "it runs, and its microphone holds the place");
        waiting.finish();
        assert!(waiting.holds_its_place(), "refused or not: that is not known yet");
        waiting.cancel();
        assert!(!waiting.holds_its_place(), "done, or cancelled: the next one may start");
    }
}
