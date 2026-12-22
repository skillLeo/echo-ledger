//! Where practice's microphone goes (V23-23): to its run's socket, and while the run reopens in another language (Say
//! it in Urdu first, and back) to a short buffer that the new run gets first, so nothing said in the gap is lost. Audio
//! while practice's microphone is held back (muted, paused, the question read aloud) is never kept.

use std::collections::VecDeque;
use std::sync::Mutex;

use tokio::sync::mpsc::UnboundedSender;

/// The most audio kept while the run reopens: 10 seconds of 16 kHz 16-bit mono (the newest is kept).
pub const GAP_MAX_BYTES: usize = 16_000 * 2 * 10;

/// Bytes of 16 kHz 16-bit mono in one millisecond.
const BYTES_PER_MS: usize = 32;

#[derive(Default)]
struct Parked {
    /// When the kept audio starts, in milliseconds since the practice started.
    from_ms: u64,
    audio: VecDeque<Vec<u8>>,
    bytes: usize,
}

#[derive(Default)]
struct State {
    target: Option<UnboundedSender<Vec<u8>>>,
    parked: Option<Parked>,
}

/// Practice's microphone's way to the speech engine.
#[derive(Default)]
pub struct PracticeRelay {
    state: Mutex<State>,
}

impl PracticeRelay {
    /// Into `target`, the run's socket.
    pub fn new(target: UnboundedSender<Vec<u8>>) -> Self {
        PracticeRelay { state: Mutex::new(State { target: Some(target), parked: None }) }
    }

    fn relay_state(&self) -> std::sync::MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(|p| p.into_inner())
    }

    /// A chunk from the microphone (`held`: practice's microphone is held back now): to the socket; while parked, kept
    /// (the newest [`GAP_MAX_BYTES`]) unless held.
    pub fn push(&self, chunk: Vec<u8>, held: bool) {
        let mut state = self.relay_state();
        if let Some(parked) = state.parked.as_mut() {
            if held {
                // Nothing kept yet: the kept audio starts later.
                if parked.audio.is_empty() {
                    parked.from_ms += (chunk.len() / BYTES_PER_MS) as u64;
                }
                return;
            }
            parked.bytes += chunk.len();
            parked.audio.push_back(chunk);
            while parked.bytes > GAP_MAX_BYTES {
                let Some(oldest) = parked.audio.pop_front() else { break };
                parked.bytes -= oldest.len();
                parked.from_ms += (oldest.len() / BYTES_PER_MS) as u64;
            }
            return;
        }
        // The run's socket decides what a held microphone sends (KeepAlive only); a closed one hears nothing more.
        if state.target.as_ref().is_some_and(|t| t.send(chunk).is_err()) {
            state.target = None;
        }
    }

    /// The run ends for a new one (`now_ms` since the practice started): the audio waits for it from now on (a second
    /// change before the new run opened keeps what the first kept).
    pub fn park(&self, now_ms: u64) {
        let mut state = self.relay_state();
        state.target = None;
        state.parked.get_or_insert_with(|| Parked { from_ms: now_ms, ..Parked::default() });
    }

    /// Where the kept audio starts (milliseconds since the practice started), while parked: the new run's words are
    /// timed from there.
    pub fn parked_since(&self) -> Option<u64> {
        self.relay_state().parked.as_ref().map(|p| p.from_ms)
    }

    /// The new run's socket: the kept audio first, in order, then the microphone as it comes. False when nothing was
    /// parked (this relay's run ended some other way: a new microphone opens), and when that socket has closed already:
    /// then what is left of the kept audio stays parked, and so does the microphone (its cap still covers it).
    pub fn resume(&self, target: UnboundedSender<Vec<u8>>) -> bool {
        let mut state = self.relay_state();
        if target.is_closed() {
            return false;
        }
        let Some(mut parked) = state.parked.take() else { return false };
        while let Some(chunk) = parked.audio.pop_front() {
            let len = chunk.len();
            if let Err(unsent) = target.send(chunk) {
                parked.audio.push_front(unsent.0);
                state.parked = Some(parked);
                return false;
            }
            parked.bytes -= len;
            parked.from_ms += (len / BYTES_PER_MS) as u64;
        }
        state.target = Some(target);
        true
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use tokio::sync::mpsc::unbounded_channel;

    fn drain(rx: &mut tokio::sync::mpsc::UnboundedReceiver<Vec<u8>>) -> Vec<Vec<u8>> {
        std::iter::from_fn(|| rx.try_recv().ok()).collect()
    }

    #[test]
    fn the_gap_s_audio_goes_to_the_new_run_first_in_order() {
        let (old, mut heard_old) = unbounded_channel();
        let relay = PracticeRelay::new(old);
        relay.push(vec![1; 32], false);
        assert_eq!(drain(&mut heard_old), [vec![1; 32]]);
        assert!(!relay.resume(unbounded_channel().0), "nothing parked: a new microphone opens");
        relay.park(5_000);
        assert_eq!(relay.parked_since(), Some(5_000));
        relay.push(vec![2; 32], false);
        relay.park(6_000);
        assert_eq!(relay.parked_since(), Some(5_000), "Urdu off again before the new run opened: the gap goes on");
        relay.push(vec![3; 32], false);
        assert!(drain(&mut heard_old).is_empty(), "the old run hears nothing more");
        let (new, mut heard) = unbounded_channel();
        assert!(relay.resume(new));
        relay.push(vec![4; 32], false);
        assert_eq!(drain(&mut heard), [vec![2; 32], vec![3; 32], vec![4; 32]]);
        assert_eq!(relay.parked_since(), None);
    }

    #[test]
    fn a_new_run_whose_socket_closed_already_leaves_the_audio_parked() {
        let relay = PracticeRelay::new(unbounded_channel().0);
        relay.park(2_000);
        let (closed, gone) = unbounded_channel();
        drop(gone);
        assert!(!relay.resume(closed.clone()), "nothing kept yet, and still not resumed");
        relay.push(vec![5; 32], false);
        assert!(!relay.resume(closed), "not resumed");
        assert_eq!(relay.parked_since(), Some(2_000), "still parked: the cap covers it");
        let (new, mut heard) = unbounded_channel();
        assert!(relay.resume(new));
        assert_eq!(drain(&mut heard), [vec![5; 32]], "nothing of it lost");
    }

    #[test]
    fn nothing_held_back_is_kept_and_only_the_newest_ten_seconds_are() {
        let relay = PracticeRelay::new(unbounded_channel().0);
        relay.park(1_000);
        // Held (the question read aloud, muted) before anything was kept: the kept audio starts after it.
        relay.push(vec![0; 3_200], true);
        assert_eq!(relay.parked_since(), Some(1_100));
        relay.push(vec![1; 3_200], false);
        relay.push(vec![9; 3_200], true);
        assert_eq!(relay.parked_since(), Some(1_100), "a hold after kept audio drops its chunk only");
        // Past ten seconds the oldest go, and the start moves with them.
        for _ in 0..100 {
            relay.push(vec![2; 3_200], false);
        }
        assert_eq!(relay.parked_since(), Some(1_200));
        let (new, mut heard) = unbounded_channel();
        assert!(relay.resume(new));
        let heard = drain(&mut heard);
        assert_eq!(heard.iter().map(Vec::len).sum::<usize>(), GAP_MAX_BYTES);
        assert!(heard.iter().all(|c| c[0] == 2), "neither held audio nor the oldest");
    }

    #[test]
    fn a_closed_socket_hears_nothing_more() {
        let (target, heard) = unbounded_channel();
        let relay = PracticeRelay::new(target);
        drop(heard);
        relay.push(vec![1; 32], false);
        relay.push(vec![1; 32], false);
        assert!(relay.relay_state().target.is_none());
    }
}
