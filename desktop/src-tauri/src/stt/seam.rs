//! A turn the hand-over cuts stays one turn (`handover`). When a channel's audio moves to the next run while someone
//! speaks, the old run ends the turn where its audio ended (its last final: the cut half) and the next run hears the
//! rest. The caption windows show both as they come. Everything that keeps finished turns hears one turn: the
//! transcript (its segments and speakers, copy-last-minutes, the echo filter), Call Assistant (the relay, the card, the
//! session's turns), screen help, screen moments and a practice's answers. The cut half waits there, and the next run's
//! first final on the channel is joined to it. While it waits, the next run's in-progress words reach them with the
//! half's words in front, so Call Assistant's open turn keeps what was said before the switch. A half that nothing
//! follows is kept on its own once no new words came for [`QUIET`], or when the next run ends.
//!
//! A dictation joins its words itself and holds nothing. The decisions are the shared first ear's ([`Seam`]), the same on
//! the phone; [`Seams`] carries them out for a chain's channels.
//!
//! When the audio moves because another language was picked, both sides stay apart ([`Seams::moved_apart`]): the old run
//! ends its sentence as a turn of its own, and what the next run hears waits, in the order said, until the change is
//! known everywhere ([`Seams::release`]), so no line stands before the one that was said first or in the wrong language.

use std::sync::{Arc, Mutex, MutexGuard};
use std::time::{Duration, Instant};

pub use madad_ear::seam::{Said, Seam, Side, Treat, Words, join};

use super::ear_clock::EarClock;
use crate::audio::types::Channel;

/// A cut half that nothing follows is kept on its own once no new words came for this long.
pub const QUIET: Duration = Duration::from_millis(madad_ear::seam::QUIET);

/// The longest the next run's words wait at a seam that stays apart, should nobody release it.
pub const APART: Duration = Duration::from_millis(madad_ear::seam::APART);

fn lock<T>(mutex: &Mutex<T>) -> MutexGuard<'_, T> {
    mutex.lock().unwrap_or_else(|p| p.into_inner())
}

/// Keeps a final turn of `channel` that waited at a seam (it was shown when it came).
pub type Keep = Arc<dyn Fn(Channel, Words) + Send + Sync>;

/// The seams of one chain's channels ([`Seam`]), and how a waiting half is kept. A chain whose finals are kept (a
/// recording's captions, a practice) sets [`Seams::keep_with`]; one that holds nothing (a dictation) never does, and
/// everything passes as it comes.
#[derive(Default)]
pub struct Seams {
    state: Mutex<State>,
    clock: EarClock,
}

#[derive(Default)]
struct State {
    keep: Option<Keep>,
    seams: Vec<Entry>,
}

struct Entry {
    channel: Channel,
    seam: Seam,
    /// A timer keeps what waits once it is due.
    watched: bool,
}

impl State {
    fn entry(&mut self, channel: Channel) -> Option<&mut Entry> {
        self.seams.iter_mut().find(|entry| entry.channel == channel)
    }
}

impl Seams {
    /// Waiting halves are kept through `keep`: seams hold from here.
    pub fn keep_with(&self, keep: Keep) {
        lock(&self.state).keep = Some(keep);
    }

    /// `channel`'s audio moved from run `old` to run `new` at `at`. What still waited at its last seam is kept first.
    pub fn moved(&self, channel: Channel, old: u64, new: u64, at: Instant) {
        self.put(channel, Seam::moved(old, new, self.clock.ms(at)));
    }

    /// [`Self::moved`] to a run that hears another language: what it says waits for [`Self::release`].
    pub fn moved_apart(&self, channel: Channel, old: u64, new: u64, at: Instant) {
        self.put(channel, Seam::moved_apart(old, new, self.clock.ms(at)));
    }

    /// The change to run `new` is known everywhere: what it said since is kept, and all it says from here on as it comes.
    pub fn release(&self, new: u64) {
        let mut state = lock(&self.state);
        let Some(keep) = state.keep.clone() else { return };
        for entry in state.seams.iter_mut().filter(|entry| entry.seam.is_apart() && entry.seam.side(new) == Some(Side::New)) {
            for words in entry.seam.settle() {
                keep(entry.channel, words);
            }
        }
    }

    fn put(&self, channel: Channel, seam: Seam) {
        let mut state = lock(&self.state);
        let Some(keep) = state.keep.clone() else { return };
        match state.entry(channel) {
            Some(entry) => {
                for words in entry.seam.settle() {
                    keep(channel, words);
                }
                entry.seam = seam;
            }
            None => state.seams.push(Entry { channel, seam, watched: false }),
        }
    }

    /// Run `serial`'s `said` on `channel` at `now`, handed to `deliver` with what happens to it. Done under the seams'
    /// lock, so what waited is kept, and the words come, in the order decided.
    pub fn hear(self: &Arc<Self>, channel: Channel, serial: u64, said: Option<Said>, now: Instant, deliver: impl FnOnce(Treat)) {
        let mut state = lock(&self.state);
        let keep = state.keep.clone();
        let seam = state.entry(channel).and_then(|entry| entry.seam.side(serial).map(|side| (entry, side)));
        let (Some(keep), Some((entry, side)), Some(said)) = (keep, seam, said) else {
            drop(state);
            deliver(Treat::Whole);
            return;
        };
        let (before, treat) = entry.seam.said(side, &said, self.clock.ms(now));
        let watch = entry.seam.due().is_some() && !entry.watched;
        entry.watched |= watch;
        for words in before {
            keep(channel, words);
        }
        deliver(treat);
        drop(state);
        if watch {
            self.watch(channel);
        }
    }

    /// Run `serial`'s socket of `channel` ended: what waited for it is kept.
    pub fn ended(&self, channel: Channel, serial: u64) {
        let mut state = lock(&self.state);
        let Some(keep) = state.keep.clone() else { return };
        let Some(entry) = state.entry(channel) else { return };
        let Some(side) = entry.seam.side(serial) else { return };
        for words in entry.seam.ended(side) {
            keep(channel, words);
        }
    }

    /// Keeps what waits at `channel`'s seam once it is due, until nothing waits.
    fn watch(self: &Arc<Self>, channel: Channel) {
        let seams = self.clone();
        tokio::spawn(async move {
            loop {
                let due = {
                    let mut state = lock(&seams.state);
                    let Some(entry) = state.entry(channel) else { return };
                    match entry.seam.due() {
                        Some(due) => seams.clock.at(due),
                        None => {
                            entry.watched = false;
                            return;
                        }
                    }
                };
                tokio::time::sleep_until(tokio::time::Instant::from_std(due)).await;
                let mut state = lock(&seams.state);
                let Some(keep) = state.keep.clone() else { return };
                let Some(entry) = state.entry(channel) else { return };
                for words in entry.seam.tick(seams.clock.ms(Instant::now())) {
                    keep(channel, words);
                }
            }
        });
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::stt::captions::CaptionEvent;

    fn ms(n: u64) -> Duration {
        Duration::from_millis(n)
    }

    fn fin(text: &str, start_ms: u64, end_ms: u64) -> Said {
        Said::Final(Words { text: text.into(), start_ms, end_ms, parts: vec![] })
    }

    #[test]
    fn what_a_window_shows_is_a_caption_or_none() {
        let shown = CaptionEvent::Final { speaker: "Client".into(), channel: 2, text: "your notice?".into(), start_ms: 62_100, end_ms: 63_200 };
        assert_eq!(Said::of(&shown), Some(fin("your notice?", 62_100, 63_200)));
        assert_eq!(Said::of(&CaptionEvent::Partial { speaker: "Client".into(), channel: 2, text: "your".into() }), Some(Said::Partial("your".into())));
        assert_eq!((Said::of(&CaptionEvent::Clear), Treat::Whole.kept(&CaptionEvent::Clear)), (None, None));
    }

    /// Seams with every kept turn and every delivered caption written down.
    fn kept_seams() -> (Arc<Seams>, Arc<Mutex<Vec<String>>>) {
        let log = Arc::new(Mutex::new(Vec::new()));
        let seams = Arc::new(Seams::default());
        let kept = log.clone();
        seams.keep_with(Arc::new(move |channel: Channel, words: Words| lock(&kept).push(format!("kept {channel:?} {}", words.text))));
        (seams, log)
    }

    fn hear(seams: &Arc<Seams>, log: &Arc<Mutex<Vec<String>>>, channel: Channel, serial: u64, said: Said) {
        let log = log.clone();
        seams.hear(channel, serial, Some(said), Instant::now(), move |treat| lock(&log).push(format!("{treat:?}")));
    }

    #[tokio::test]
    async fn a_waiting_half_is_kept_by_itself_after_a_quiet_moment_and_each_channel_has_its_own_seam() {
        let (seams, log) = kept_seams();
        seams.moved(Channel::System, 0, 1, Instant::now());
        hear(&seams, &log, Channel::System, 0, fin("Thanks, that's all", 61_000, 62_000));
        // The microphone has no seam: its words go as they come.
        hear(&seams, &log, Channel::Mic, 1, fin("Sure", 61_200, 61_500));
        assert_eq!(*lock(&log), ["ShownOnly", "Whole"]);
        tokio::time::sleep(QUIET + ms(400)).await;
        assert_eq!(*lock(&log), ["ShownOnly", "Whole", "kept System Thanks, that's all"], "kept once, by itself");
        tokio::time::sleep(ms(100)).await;
        assert_eq!(lock(&log).len(), 3);
    }

    #[tokio::test]
    async fn a_chain_that_keeps_nothing_holds_nothing_and_a_new_switch_keeps_what_still_waited() {
        // A dictation's chain: no keeper, everything as it comes.
        let seams = Arc::new(Seams::default());
        let log = Arc::new(Mutex::new(Vec::new()));
        seams.moved(Channel::Mic, 0, 1, Instant::now());
        hear(&seams, &log, Channel::Mic, 0, fin("half", 1, 2));
        assert_eq!(*lock(&log), ["Whole"]);
        // A second switch on the channel while a half still waits: it is kept first.
        let (seams, log) = kept_seams();
        seams.moved(Channel::Mic, 0, 1, Instant::now());
        hear(&seams, &log, Channel::Mic, 0, fin("half", 1, 2));
        seams.moved(Channel::Mic, 1, 2, Instant::now());
        assert_eq!(*lock(&log), ["ShownOnly", "kept Mic half"]);
        // The next run's socket ends: what waited for it is kept.
        hear(&seams, &log, Channel::Mic, 1, fin("again", 3, 4));
        seams.ended(Channel::Mic, 2);
        assert_eq!(lock(&log)[2..], ["ShownOnly".to_string(), "kept Mic again".to_string()]);
    }

    #[tokio::test]
    async fn a_release_is_for_the_run_that_took_over_and_what_is_said_after_it_is_kept_as_it_comes() {
        let (seams, log) = kept_seams();
        let now = Instant::now();
        let hear = |serial: u64, said: Said| {
            let (log, name) = (log.clone(), said.text().to_string());
            seams.hear(Channel::System, serial, Some(said), now, move |treat| lock(&log).push(format!("{name}: {}", if treat == Treat::Whole { "as it came" } else { "waits" })));
        };
        seams.moved_apart(Channel::System, 0, 1, now);
        hear(1, fin("مرحبا.", 62_000, 62_400));
        hear(0, fin("We can start.", 60_000, 61_200));
        seams.release(7);
        seams.release(1);
        seams.release(1);
        hear(1, fin("نعم.", 63_000, 63_400));
        assert_eq!(*lock(&log), ["مرحبا.: waits", "We can start.: as it came", "kept System مرحبا.", "نعم.: as it came"]);
    }
}
