//! What a run gets of the capture's sound (MA-06), when the words behind the captions are kept.
//!
//! Whether a piece may go to the engine is asked when it comes, not when it is sent: while a dropped stream is taken up
//! again the sound waits, up to 20 seconds, and captions can go off and on in that time. What is said while no feature
//! listens never leaves this computer.
//!
//! An engine counts only the sound it got. [`EngineClock`] adds to the times of its words what was left out before them.

use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, PoisonError};

use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender, unbounded_channel};
use tokio::sync::oneshot;

use super::handover::BYTES_PER_MS;
use super::protocol::SttEvent;

/// An engine puts the edge of a word this far beside where it is, at most.
const EDGE_MS: u64 = 100;

type Gate = Option<Arc<AtomicBool>>;

enum Piece {
    Said(Vec<u8>),
    /// So many bytes while no feature listened.
    LeftOut(usize),
}

impl Piece {
    fn of(bytes: Vec<u8>, gate: &Gate) -> Self {
        if gate.as_ref().is_none_or(|gate| gate.load(Ordering::SeqCst)) { Self::Said(bytes) } else { Self::LeftOut(bytes.len()) }
    }
}

enum Source {
    /// As it always was: the gate is asked when the run takes a piece.
    Capture(UnboundedReceiver<Vec<u8>>, Gate),
    /// The gate was asked when the piece came. `all` brings what has come up to now.
    Marked { pieces: UnboundedReceiver<Piece>, all: UnboundedSender<oneshot::Sender<()>> },
}

pub struct Sounds {
    from: Source,
    clock: Arc<Mutex<EngineClock>>,
}

impl Sounds {
    /// `marks`: the gate is asked when a piece comes.
    pub fn new(pcm: UnboundedReceiver<Vec<u8>>, gate: Gate, marks: bool) -> Self {
        let from = if marks { mark(pcm, gate) } else { Source::Capture(pcm, gate) };
        Self { from, clock: Arc::default() }
    }

    pub fn clock(&self) -> Arc<Mutex<EngineClock>> {
        self.clock.clone()
    }

    /// Another stream begins, which counts from its own start.
    pub fn begin(&self) {
        lock(&self.clock).begin();
    }

    /// The first `bytes` of the sound waited too long for the engine to start and never go to it.
    pub fn skip(&self, bytes: usize) {
        lock(&self.clock).skip(bytes);
    }

    /// The next sound for the engine. `None`: there is no more.
    pub async fn recv(&mut self) -> Option<Vec<u8>> {
        loop {
            let piece = match &mut self.from {
                Source::Capture(pcm, gate) => Piece::of(pcm.recv().await?, gate),
                Source::Marked { pieces, .. } => pieces.recv().await?,
            };
            if let Some(bytes) = self.take(piece) {
                return Some(bytes);
            }
        }
    }

    /// All of it that has come already.
    pub async fn waiting(&mut self) -> Vec<Vec<u8>> {
        if let Source::Marked { all, .. } = &self.from {
            let (done, is_done) = oneshot::channel();
            if all.send(done).is_ok() {
                let _ = is_done.await;
            }
        }
        let mut sound = Vec::new();
        loop {
            let piece = match &mut self.from {
                Source::Capture(pcm, gate) => pcm.try_recv().ok().map(|bytes| Piece::of(bytes, gate)),
                Source::Marked { pieces, .. } => pieces.try_recv().ok(),
            };
            let Some(piece) = piece else { return sound };
            sound.extend(self.take(piece));
        }
    }

    fn take(&self, piece: Piece) -> Option<Vec<u8>> {
        let mut clock = lock(&self.clock);
        match piece {
            Piece::Said(bytes) => {
                clock.sent += bytes.len();
                Some(bytes)
            }
            Piece::LeftOut(bytes) => {
                clock.leave_out(bytes);
                None
            }
        }
    }
}

fn mark(mut pcm: UnboundedReceiver<Vec<u8>>, gate: Gate) -> Source {
    let (to, pieces) = unbounded_channel();
    let (all, mut asked) = unbounded_channel::<oneshot::Sender<()>>();
    tokio::spawn(async move {
        loop {
            tokio::select! {
                biased;
                // The run is over: what comes from now on is for the next one.
                () = to.closed() => return,
                bytes = pcm.recv() => {
                    let Some(bytes) = bytes else { return };
                    let _ = to.send(Piece::of(bytes, &gate));
                }
                Some(done) = asked.recv() => {
                    while let Ok(bytes) = pcm.try_recv() {
                        let _ = to.send(Piece::of(bytes, &gate));
                    }
                    let _ = done.send(());
                }
            }
        }
    });
    Source::Marked { pieces, all }
}

/// The times an engine gave become times of the sound the run was given.
pub fn place(clock: &Mutex<EngineClock>, event: &mut SttEvent) {
    lock(clock).place(event);
}

fn lock(clock: &Mutex<EngineClock>) -> std::sync::MutexGuard<'_, EngineClock> {
    clock.lock().unwrap_or_else(PoisonError::into_inner)
}

/// How the engine's own time lies on the time of the sound that was given to its run. In bytes, so that nothing is lost by
/// rounding.
#[derive(Default)]
pub struct EngineClock {
    sent: usize,
    /// After so much sound of the engine's, so much was left out.
    left_out: Vec<(usize, usize)>,
}

impl EngineClock {
    fn leave_out(&mut self, bytes: usize) {
        match self.left_out.last_mut() {
            Some((at, more)) if *at == self.sent => *more += bytes,
            _ => self.left_out.push((self.sent, bytes)),
        }
    }

    fn begin(&mut self) {
        let before = self.sent + self.left_out.iter().map(|(_, bytes)| bytes).sum::<usize>();
        *self = Self { sent: 0, left_out: (before > 0).then_some((0, before)).into_iter().collect() };
    }

    fn skip(&mut self, bytes: usize) {
        self.left_out.iter_mut().for_each(|(at, _)| *at = at.saturating_sub(bytes));
        self.sent = self.sent.saturating_sub(bytes);
        self.left_out.insert(0, (0, bytes));
        self.left_out.dedup_by(|next, first| next.0 == first.0 && { first.1 += next.1; true });
    }

    fn place(&self, event: &mut SttEvent) {
        match event {
            SttEvent::Line(line) => line.words.iter_mut().for_each(|word| self.place_one(&mut word.start_ms, &mut word.end_ms)),
            SttEvent::Final { start_ms, end_ms, .. } => self.place_one(start_ms, end_ms),
            _ => {}
        }
    }

    /// A word that begins or ends right beside a gap is on the side where most of it is.
    fn place_one(&self, start: &mut Option<u64>, end: &mut Option<u64>) {
        let half = start.zip(*end).map_or(EDGE_MS, |(start, end)| end.saturating_sub(start) / 2);
        let edge = half.min(EDGE_MS);
        if let Some(ms) = start {
            *ms += self.left_out_before(*ms + edge);
        }
        if let Some(ms) = end {
            *ms += self.left_out_before(ms.saturating_sub(edge));
        }
    }

    fn left_out_before(&self, ms: u64) -> u64 {
        let before = self.left_out.iter().take_while(|(at, _)| *at as u64 <= ms * BYTES_PER_MS);
        before.map(|(_, bytes)| *bytes as u64).sum::<u64>() / BYTES_PER_MS
    }
}

#[cfg(test)]
mod tests {
    use super::super::protocol::{HeardLine, HeardWord};
    use super::*;

    const SECOND: usize = 1_000 * BYTES_PER_MS as usize;

    fn placed(clock: &EngineClock, start: u64, end: u64) -> (u64, u64) {
        let words = vec![HeardWord { start_ms: Some(start), end_ms: Some(end), ..HeardWord::default() }];
        let mut line = SttEvent::Line(Box::new(HeardLine { words, ..HeardLine::default() }));
        let mut last = SttEvent::Final { text: String::new(), start_ms: Some(start), end_ms: Some(end) };
        clock.place(&mut line);
        clock.place(&mut last);
        let (SttEvent::Line(line), SttEvent::Final { start_ms, end_ms, .. }) = (line, last) else { unreachable!() };
        assert_eq!((line.words[0].start_ms, line.words[0].end_ms), (start_ms, end_ms));
        (start_ms.unwrap(), end_ms.unwrap())
    }

    #[test]
    fn a_word_stands_where_it_was_said_whatever_was_left_out() {
        let mut clock = EngineClock { sent: 10 * SECOND, ..EngineClock::default() };
        clock.leave_out(5 * SECOND);
        clock.leave_out(7 * SECOND);
        clock.sent += 3 * SECOND;
        clock.leave_out(SECOND);
        assert_eq!(placed(&clock, 9_000, 9_400), (9_000, 9_400), "said before it, told after it");
        assert_eq!(placed(&clock, 9_700, 10_020), (9_700, 10_020), "the last word before it");
        assert_eq!(placed(&clock, 9_970, 10_300), (21_970, 22_300), "the first word after it");
        assert_eq!(placed(&clock, 9_990, 10_050), (21_990, 22_050), "a short one");
        assert_eq!(placed(&clock, 9_000, 11_000), (9_000, 23_000), "a line over it");
        assert_eq!(placed(&clock, 13_500, 13_900), (26_500, 26_900), "after both");
    }

    #[test]
    fn a_new_stream_and_sound_that_never_went_to_the_engine_move_the_start() {
        let mut clock = EngineClock { sent: 2 * SECOND, ..EngineClock::default() };
        clock.leave_out(SECOND);
        clock.begin();
        clock.sent = 4 * SECOND;
        clock.leave_out(10 * SECOND);
        clock.skip(SECOND);
        clock.skip(SECOND);
        assert_eq!(placed(&clock, 500, 900), (5_500, 5_900), "3 s before it, 2 s skipped");
        assert_eq!(placed(&clock, 2_500, 2_900), (17_500, 17_900));
    }

    #[tokio::test]
    async fn the_gate_is_asked_when_a_piece_comes_and_a_stop_gets_all_of_it() {
        let gate = Arc::new(AtomicBool::new(true));
        let (capture, pcm) = unbounded_channel();
        let mut sounds = Sounds::new(pcm, Some(gate.clone()), true);
        for (piece, open) in [(1, true), (2, false), (3, true)] {
            gate.store(open, Ordering::SeqCst);
            capture.send(vec![piece; 320]).unwrap();
            while !capture.is_closed() && !matches!(&sounds.from, Source::Marked { pieces, .. } if pieces.len() == usize::from(piece)) {
                tokio::task::yield_now().await;
            }
        }
        capture.send(vec![4; 320]).unwrap();
        assert_eq!(sounds.waiting().await, [vec![1; 320], vec![3; 320], vec![4; 320]]);
        assert_eq!(lock(&sounds.clock).left_out, [(320, 320)]);
        drop(sounds);
        tokio::time::timeout(std::time::Duration::from_secs(5), capture.closed()).await.expect("the capture hears that the run is over");
    }
}
