//! What a run gets of the capture's sound (MA-06), and when each word in it was said.
//!
//! When the words behind the captions are kept, whether a piece may go to the engine is asked when it comes, not when it is sent: while a dropped stream is taken up
//! again the sound waits, up to 20 seconds, and captions can go off and on in that time. What is said while no feature
//! listens never leaves this computer.
//!
//! An engine counts only the sound it got. The socket leaves some out (nobody listens for a moment, a start that takes long)
//! and may add silence that keeps its session open. [`EngineClock`] turns the times of its words back into times of the sound
//! that was given.

use std::collections::VecDeque;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::{Arc, Mutex, PoisonError};

use tokio::sync::mpsc::{UnboundedReceiver, UnboundedSender, unbounded_channel};
use tokio::sync::{oneshot, watch};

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
    /// A dictation's: what was taken for an engine that has said no word yet. Should that engine have no room, the next
    /// one gets it first.
    unheard: Option<Unheard>,
}

/// The sound no engine has answered yet, in memory only and never more than [`UNHEARD_MAX`] of it.
struct Unheard {
    taken: VecDeque<Vec<u8>>,
    bytes: usize,
    /// Of `taken`, the pieces that go to the engine that is being opened.
    again: VecDeque<Vec<u8>>,
    /// An engine said a word: from now on nothing is kept.
    answered: Arc<AtomicBool>,
    /// The person has finished: what has come by [`LAST_PIECE`] after it is all there is.
    over: Option<watch::Receiver<bool>>,
    last_at: Option<tokio::time::Instant>,
}

/// The last piece of a microphone that closed is still on its way for a moment.
const LAST_PIECE: std::time::Duration = std::time::Duration::from_millis(250);

/// The most sound a dictation waits with; the newest is kept.
pub const UNHEARD_MAX: std::time::Duration = std::time::Duration::from_secs(60);

impl Sounds {
    /// `marks`: the gate is asked when a piece comes.
    pub fn new(pcm: UnboundedReceiver<Vec<u8>>, gate: Gate, marks: bool) -> Self {
        let from = if marks { mark(pcm, gate) } else { Source::Capture(pcm, gate) };
        Self { from, clock: Arc::default(), unheard: None }
    }

    /// Keeps what an engine gets until `answered`, for another engine should this one have no room.
    pub fn keep_until(&mut self, answered: Arc<AtomicBool>) {
        self.unheard = Some(Unheard { taken: VecDeque::new(), bytes: 0, again: VecDeque::new(), answered, over: None, last_at: None });
    }

    /// Another engine is opened: it gets what the last one got first. Once `over`, the sound that has come is the last.
    pub fn again(&mut self, over: watch::Receiver<bool>) {
        if let Some(unheard) = &mut self.unheard {
            let left = std::mem::take(&mut unheard.again);
            unheard.again = std::mem::take(&mut unheard.taken);
            unheard.again.extend(left);
            unheard.bytes = 0;
            unheard.over = Some(over);
        }
    }

    /// The person finished before the engine that is being opened has begun: once `over`, the sound that has come is the last.
    pub fn ends_with(&mut self, over: watch::Receiver<bool>) {
        if let Some(unheard) = &mut self.unheard {
            unheard.over = Some(over);
        }
    }

    pub fn clock(&self) -> Arc<Mutex<EngineClock>> {
        self.clock.clone()
    }

    /// Another stream begins, which counts from its own start.
    pub fn begin(&self) {
        lock(&self.clock).begin();
    }

    /// Of the `waiting` bytes that were taken and not sent yet the first `bytes` never go to the engine: they waited too
    /// long for its start, or are a silence nobody misses.
    pub fn skip(&self, waiting: usize, bytes: usize) {
        lock(&self.clock).skip(waiting, bytes);
    }

    /// Silence that nobody said went to the engine: it keeps the session open.
    pub fn added(&self, bytes: usize) {
        lock(&self.clock).add(bytes);
    }

    /// The next sound for the engine. `None`: there is no more.
    pub async fn recv(&mut self) -> Option<Vec<u8>> {
        loop {
            let piece = self.next().await?;
            if let Some(bytes) = self.take(piece) {
                return Some(bytes);
            }
        }
    }

    async fn next(&mut self) -> Option<Piece> {
        if let Some(piece) = self.unheard.as_mut().and_then(|unheard| unheard.again.pop_front()) {
            return Some(Piece::Said(piece));
        }
        let Self { from, unheard, .. } = self;
        let Some(Unheard { over: Some(over), last_at, .. }) = unheard else { return from.recv().await };
        if last_at.is_none() {
            tokio::select! {
                biased;
                piece = from.recv() => return piece,
                () = super::stream::stopped(over) => *last_at = Some(tokio::time::Instant::now() + LAST_PIECE),
            }
        }
        let until = last_at.unwrap_or_else(tokio::time::Instant::now);
        tokio::time::timeout_at(until, from.recv()).await.ok().flatten()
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
            let again = self.unheard.as_mut().and_then(|unheard| unheard.again.pop_front()).map(Piece::Said);
            let Some(piece) = again.or_else(|| self.from.come()) else { return sound };
            sound.extend(self.take(piece));
        }
    }

    fn take(&mut self, piece: Piece) -> Option<Vec<u8>> {
        if let (Some(unheard), Piece::Said(bytes)) = (&mut self.unheard, &piece) {
            unheard.took(bytes);
        }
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

impl Unheard {
    fn took(&mut self, bytes: &[u8]) {
        if self.answered.load(Ordering::SeqCst) {
            self.taken.clear();
            self.bytes = 0;
            return;
        }
        self.bytes += bytes.len();
        self.taken.push_back(bytes.to_vec());
        while self.bytes > UNHEARD_MAX.as_millis() as usize * BYTES_PER_MS as usize {
            self.bytes -= self.taken.pop_front().map_or(self.bytes, |oldest| oldest.len());
        }
    }
}

impl Source {
    async fn recv(&mut self) -> Option<Piece> {
        match self {
            Self::Capture(pcm, gate) => pcm.recv().await.map(|bytes| Piece::of(bytes, gate)),
            Self::Marked { pieces, .. } => pieces.recv().await,
        }
    }

    /// A piece that has come already.
    fn come(&mut self) -> Option<Piece> {
        match self {
            Self::Capture(pcm, gate) => pcm.try_recv().ok().map(|bytes| Piece::of(bytes, gate)),
            Self::Marked { pieces, .. } => pieces.try_recv().ok(),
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

/// Every time that `event` has, as pairs of a start and an end.
pub fn each_time(event: &mut SttEvent, mut place: impl FnMut(&mut Option<u64>, &mut Option<u64>)) {
    match event {
        SttEvent::Line(line) => line.words.iter_mut().for_each(|word| place(&mut word.start_ms, &mut word.end_ms)),
        SttEvent::Final { start_ms, end_ms, .. } => place(start_ms, end_ms),
        _ => {}
    }
}

fn lock(clock: &Mutex<EngineClock>) -> std::sync::MutexGuard<'_, EngineClock> {
    clock.lock().unwrap_or_else(PoisonError::into_inner)
}

/// How the engine's own time lies on the time of the sound that was given to its run. In bytes, so that nothing is lost by
/// rounding.
#[derive(Default)]
pub struct EngineClock {
    sent: usize,
    /// After so much sound of the engine's, so much was left out. Below zero: it was given to nobody but the engine.
    left_out: Vec<(usize, i64)>,
}

impl EngineClock {
    fn leave_out(&mut self, bytes: usize) {
        self.moves(bytes as i64);
    }

    fn add(&mut self, bytes: usize) {
        self.sent += bytes;
        self.moves(-(bytes as i64));
    }

    /// What was given is `by` further ahead of the engine from here on.
    fn moves(&mut self, by: i64) {
        match self.left_out.last_mut() {
            Some((at, more)) if *at == self.sent => *more += by,
            _ => self.left_out.push((self.sent, by)),
        }
    }

    fn begin(&mut self) {
        let before = self.sent as i64 + self.left_out.iter().map(|(_, bytes)| bytes).sum::<i64>();
        *self = Self { sent: 0, left_out: (before > 0).then_some((0, before)).into_iter().collect() };
    }

    fn skip(&mut self, waiting: usize, bytes: usize) {
        let place = self.sent.saturating_sub(waiting);
        let behind = self.left_out.partition_point(|(at, _)| *at < place);
        // Every gap in what waits comes nearer by as much.
        self.left_out[behind..].iter_mut().for_each(|(at, _)| *at = at.saturating_sub(bytes).max(place));
        self.sent = self.sent.saturating_sub(bytes);
        self.left_out.insert(behind, (place, bytes as i64));
        self.left_out.dedup_by(|next, first| next.0 == first.0 && { first.1 += next.1; true });
    }

    fn place(&self, event: &mut SttEvent) {
        each_time(event, |start, end| self.place_one(start, end));
    }

    /// A word that begins or ends right beside a gap is on the side where most of it is.
    fn place_one(&self, start: &mut Option<u64>, end: &mut Option<u64>) {
        let half = start.zip(*end).map_or(EDGE_MS, |(start, end)| end.saturating_sub(start) / 2);
        let edge = half.min(EDGE_MS);
        if let Some(ms) = start {
            *ms = ms.saturating_add_signed(self.left_out_before(*ms + edge));
        }
        if let Some(ms) = end {
            *ms = ms.saturating_add_signed(self.left_out_before(ms.saturating_sub(edge))).max(start.unwrap_or(0));
        }
    }

    fn left_out_before(&self, ms: u64) -> i64 {
        let before = self.left_out.iter().take_while(|(at, _)| *at as u64 <= ms * BYTES_PER_MS);
        before.map(|(_, bytes)| *bytes).sum::<i64>() / BYTES_PER_MS as i64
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
        clock.skip(clock.sent, SECOND);
        clock.skip(clock.sent, SECOND);
        assert_eq!(placed(&clock, 500, 900), (5_500, 5_900), "3 s before it, 2 s skipped");
        assert_eq!(placed(&clock, 2_500, 2_900), (17_500, 17_900));
    }

    /// Ten milliseconds.
    const PACKET: usize = SECOND / 100;

    #[test]
    fn a_word_after_captions_were_off_stands_where_it_was_said() {
        let mut clock = EngineClock { sent: 2 * SECOND, ..EngineClock::default() };
        for _ in 0..3_000 {
            clock.leave_out(PACKET); // thirty seconds, packet by packet
        }
        clock.sent += 5 * SECOND;
        assert_eq!(placed(&clock, 2_000, 2_400), (32_000, 32_400));
        assert_eq!(placed(&clock, 4_000, 4_500), (34_000, 34_500));
        assert_eq!(placed(&clock, 1_500, 1_900), (1_500, 1_900), "said before, though its text may come after");
        assert_eq!(placed(&clock, 1_500, 2_000), (1_500, 2_000), "it ends where the gap begins");
        assert_eq!(placed(&clock, 1_000, 3_000), (1_000, 33_000), "a turn with the gap in it");
        assert_eq!(placed(&clock, 1_960, 2_600), (31_960, 32_600), "the engine puts its beginning a little early");

        for _ in 0..1_000 {
            clock.leave_out(PACKET); // off a second time
        }
        clock.sent += SECOND;
        assert_eq!((placed(&clock, 6_000, 6_500), placed(&clock, 7_100, 7_300)), ((36_000, 36_500), (47_100, 47_300)));
    }

    #[test]
    fn what_waits_to_be_sent_stands_before_the_gap() {
        let mut clock = EngineClock { sent: SECOND + 4 * PACKET, ..EngineClock::default() };
        clock.leave_out(10 * SECOND);
        clock.sent += PACKET;
        assert_eq!(placed(&clock, 1_000, 1_030), (1_000, 1_030));
        assert_eq!(placed(&clock, 1_040, 1_050), (11_040, 11_050));
    }

    #[test]
    fn a_start_that_took_three_seconds_moves_every_word() {
        let mut clock = EngineClock { sent: 3 * SECOND, ..EngineClock::default() };
        for _ in 0..200 {
            clock.skip(clock.sent, PACKET); // of three seconds the last one is kept
        }
        assert_eq!((placed(&clock, 0, 200), placed(&clock, 700, 900)), ((2_000, 2_200), (2_700, 2_900)));
    }

    #[test]
    fn a_cut_from_the_front_brings_the_gap_behind_it_nearer() {
        // Captions off for ten seconds while the start takes long, and on again: only the last second is kept.
        let mut clock = EngineClock { sent: SECOND, ..EngineClock::default() };
        clock.leave_out(10 * SECOND);
        for _ in 0..50 {
            clock.sent += PACKET;
            clock.skip(clock.sent, PACKET);
        }
        clock.sent += SECOND;
        assert_eq!(placed(&clock, 100, 300), (600, 800), "said before the gap");
        assert_eq!(placed(&clock, 700, 900), (11_200, 11_400), "said after it");

        // The cut goes past the gap's place: everything kept was said after it.
        let mut clock = EngineClock { sent: SECOND, ..EngineClock::default() };
        clock.leave_out(10 * SECOND);
        for _ in 0..150 {
            clock.sent += PACKET;
            clock.skip(clock.sent, PACKET);
        }
        assert_eq!((placed(&clock, 0, 200), placed(&clock, 700, 900)), ((11_500, 11_700), (12_200, 12_400)));
    }

    #[test]
    fn a_silence_left_out_while_sound_waits_moves_only_what_comes_after_it() {
        // Three seconds went out, four wait; captions were off for ten seconds behind the second of these.
        let mut clock = EngineClock { sent: 5 * SECOND, ..EngineClock::default() };
        clock.leave_out(10 * SECOND);
        clock.sent += 2 * SECOND;
        // The first second of what waits is a silence nobody misses.
        for left in (0..100).rev() {
            clock.skip(3 * SECOND + (left + 1) * PACKET, PACKET);
        }
        assert_eq!(placed(&clock, 2_000, 2_400), (2_000, 2_400), "sent before it");
        assert_eq!(placed(&clock, 3_200, 3_700), (4_200, 4_700), "said after the silence");
        assert_eq!(placed(&clock, 4_200, 4_700), (15_200, 15_700), "said after both");
    }

    #[test]
    fn silence_that_keeps_the_session_open_is_no_time() {
        let mut clock = EngineClock::default();
        for _ in 0..12 {
            clock.sent += 5 * SECOND;
            clock.add(10 * PACKET);
        }
        clock.sent += SECOND;
        assert_eq!(placed(&clock, 61_300, 61_500), (60_100, 60_300), "a minute, and twelve times a tenth of a second");
        assert_eq!(placed(&clock, 1_000, 1_200), (1_000, 1_200));
        // The next stream begins where the sound that was given stands, not the engine's.
        clock.begin();
        assert_eq!(placed(&clock, 0, 200), (61_000, 61_200));
        // A word that the engine lays over the silence never ends before it begins.
        let mut clock = EngineClock { sent: SECOND, ..EngineClock::default() };
        clock.add(25 * PACKET);
        let (start, end) = placed(&clock, 1_140, 1_350);
        assert!(start <= end, "{start} {end}");
    }

    #[test]
    fn words_without_times_and_other_events_stay_as_they_are() {
        let mut clock = EngineClock::default();
        clock.leave_out(SECOND);
        for event in [SttEvent::Final { text: "yes".into(), start_ms: None, end_ms: None }, SttEvent::Partial { text: "ye".into() }, SttEvent::Started] {
            let mut after = event.clone();
            clock.place(&mut after);
            assert_eq!(after, event);
        }
        let mut only_start = SttEvent::Final { text: "yes".into(), start_ms: Some(10), end_ms: None };
        clock.place(&mut only_start);
        assert_eq!(only_start, SttEvent::Final { text: "yes".into(), start_ms: Some(1_010), end_ms: None });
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
