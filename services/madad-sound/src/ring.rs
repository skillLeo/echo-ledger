//! The last 90 seconds of a call, each side for itself, and the clips cut from them.

use std::collections::VecDeque;
use std::fmt;

use zeroize::Zeroize;

use crate::frame::{Format, Message, Side};
use crate::opus::{DELAY, Decoder, OpusError};
use crate::{Clip, PACKET_MS, PACKET_SAMPLES, SAMPLES_PER_MS};

/// How long sound is kept. Older sound cannot be read any more, and its memory is zero.
pub const KEEP_MS: u64 = 90_000;
/// A new decoder must hear this much before it says what one says that heard everything: so much more is decoded and thrown
/// away. Measured on two hours of speech in four languages, 71,000 beginnings: with 80 ms the first 200 ms were wrong by more
/// than half in one of 180, up to 14 times too loud; with 160 ms in one of 9,000; from 320 ms on in none, by 5 % at most.
const SETTLE_MS: u64 = 320;

/// The last [`KEEP_MS`] of both sides, in the packets they came in. Dropping it, or [`Ring::clear`], leaves zeros behind.
///
/// It has no clock. The newest sound of either side moves its time on, and [`Ring::tick`] does when no sound comes: a
/// side that is muted, a connection that is gone.
#[derive(Default)]
pub struct Ring {
    me: VecDeque<Message>,
    them: VecDeque<Message>,
    bytes: usize,
    now_ms: u64,
}

/// Why a message was not kept.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NotKept {
    /// Its sound is older than [`KEEP_MS`].
    TooOld,
    /// Sound of this side is already there for at least a part of its time. What came first stays.
    Twice,
}

/// Why there is no clip. Nothing is ever filled in, shortened or moved to make one.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum NoClip {
    /// It starts more than [`KEEP_MS`] ago. Sound is kept from `since_ms` on.
    TooOld { since_ms: u64 },
    /// A piece is missing from `from_ms` to `to_ms`. With several, the one nearest to the line, or in it.
    Gap { from_ms: u64, to_ms: u64 },
    /// The sound of this side is there up to `until_ms`. It stays so when the side is muted or its connection is gone.
    NotYet { until_ms: u64 },
    /// The line ends before it starts, or at once.
    Empty,
}

impl NoClip {
    /// The word the contract uses.
    pub fn code(&self) -> &'static str {
        match self {
            Self::TooOld { .. } => "too_old",
            Self::Gap { .. } => "gap",
            Self::NotYet { .. } => "not_yet",
            Self::Empty => "empty",
        }
    }
}

impl fmt::Display for NoClip {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::TooOld { since_ms } => write!(f, "too old: sound is kept from {since_ms} ms on"),
            Self::Gap { from_ms, to_ms } => write!(f, "a piece is missing from {from_ms} to {to_ms} ms"),
            Self::NotYet { until_ms } => write!(f, "not yet: the sound is there up to {until_ms} ms"),
            Self::Empty => f.write_str("the line has no length"),
        }
    }
}

impl std::error::Error for NoClip {}

/// Messages that follow each other without a break, by their places in the ring.
struct Run {
    first: usize,
    from_ms: u64,
    /// Up to where every sample can be had. The last packet of an Opus run does not hold its own last 6.5 ms: they are
    /// in the packet after it.
    to_ms: u64,
}

impl Ring {
    pub fn new() -> Self {
        Self::default()
    }

    /// Keeps a message in its place. One that comes late fills its own gap.
    pub fn push(&mut self, message: Message) -> Result<(), NotKept> {
        if message.end_ms() <= self.since_ms() {
            return Err(NotKept::TooOld);
        }
        let pieces = match message.side() {
            Side::Me => &mut self.me,
            Side::Them => &mut self.them,
        };
        let at = pieces.partition_point(|piece| piece.start_ms() < message.start_ms());
        let before = at.checked_sub(1).is_some_and(|before| pieces[before].end_ms() > message.start_ms());
        let after = pieces.get(at).is_some_and(|after| after.start_ms() < message.end_ms());
        if before || after {
            return Err(NotKept::Twice);
        }
        let end_ms = message.end_ms();
        self.bytes += message.bytes();
        pieces.insert(at, message);
        self.tick(end_ms);
        Ok(())
    }

    /// Moves the time on and forgets what is older than [`KEEP_MS`]. An earlier time than before changes nothing.
    pub fn tick(&mut self, now_ms: u64) {
        self.now_ms = self.now_ms.max(now_ms);
        let since_ms = self.since_ms();
        for pieces in [&mut self.me, &mut self.them] {
            while pieces.front().is_some_and(|piece| piece.end_ms() <= since_ms) {
                self.bytes -= pieces.pop_front().map_or(0, |old| old.bytes());
            }
        }
    }

    /// Forgets all sound at once: the call ended, or the checks were switched off.
    pub fn clear(&mut self) {
        self.me = VecDeque::new();
        self.them = VecDeque::new();
        self.bytes = 0;
    }

    /// The bytes of sound it holds.
    pub fn bytes(&self) -> usize {
        self.bytes
    }

    /// One side from `before_ms` before a line to `after_ms` after it. A line in the first moments of the recording has
    /// less before it: its clip starts at 0. Everywhere else there is either the whole clip or the reason why not.
    pub fn cut(&self, side: Side, from_ms: u64, to_ms: u64, before_ms: u64, after_ms: u64) -> Result<Clip, NoClip> {
        if from_ms >= to_ms {
            return Err(NoClip::Empty);
        }
        let (start, end) = (from_ms.saturating_sub(before_ms), to_ms.saturating_add(after_ms));
        if start < self.since_ms() {
            return Err(NoClip::TooOld { since_ms: self.since_ms() });
        }
        let pieces = match side {
            Side::Me => &self.me,
            Side::Them => &self.them,
        };
        let runs = runs(pieces);
        let Some(run) = runs.iter().find(|run| run.from_ms <= start && end <= run.to_ms) else {
            return Err(missing(&runs, start..end, from_ms..to_ms));
        };
        let samples = decode(pieces.range(run.first..), start, end)?;
        let line = (from_ms - start) as usize * SAMPLES_PER_MS..(to_ms - start) as usize * SAMPLES_PER_MS;
        Ok(Clip::new(samples, start, line))
    }

    /// The oldest moment that can still be read.
    fn since_ms(&self) -> u64 {
        self.now_ms.saturating_sub(KEEP_MS)
    }
}

fn delay(format: Format) -> usize {
    match format {
        Format::Opus => DELAY,
        Format::Plain => 0,
    }
}

fn runs(pieces: &VecDeque<Message>) -> Vec<Run> {
    let mut runs: Vec<Run> = Vec::new();
    let mut last: Option<&Message> = None;
    for (first, piece) in pieces.iter().enumerate() {
        let follows = last.is_some_and(|last| last.end_ms() == piece.start_ms() && last.format() == piece.format());
        if !follows {
            runs.push(Run { first, from_ms: piece.start_ms(), to_ms: 0 });
        }
        if let Some(run) = runs.last_mut() {
            run.to_ms = piece.end_ms() - delay(piece.format()).div_ceil(SAMPLES_PER_MS) as u64;
        }
        last = Some(piece);
    }
    runs
}

/// What is missing between `start` and `end`: a gap, the nearest one to the line, or else the end is still to come.
fn missing(runs: &[Run], clip: std::ops::Range<u64>, line: std::ops::Range<u64>) -> NoClip {
    let ends = std::iter::once(0).chain(runs.iter().map(|run| run.to_ms));
    let gap = ends
        .zip(runs.iter().map(|run| run.from_ms))
        .map(|(from_ms, to_ms)| (from_ms.max(clip.start), to_ms.min(clip.end)))
        .filter(|(from_ms, to_ms)| from_ms < to_ms)
        .min_by_key(|(from_ms, to_ms)| line.start.saturating_sub(*to_ms) + from_ms.saturating_sub(line.end));
    match gap {
        Some((from_ms, to_ms)) => NoClip::Gap { from_ms, to_ms },
        None => NoClip::NotYet { until_ms: runs.last().map_or(0, |run| run.to_ms) },
    }
}

/// The samples from `start` to `end` out of pieces that follow each other without a break and hold both.
fn decode<'a>(pieces: impl Iterator<Item = &'a Message>, start: u64, end: u64) -> Result<Box<[i16]>, NoClip> {
    let mut samples = vec![0i16; (end - start) as usize * SAMPLES_PER_MS].into_boxed_slice();
    let mut filled = 0;
    let mut decoder = None;
    let mut out = [0i16; PACKET_SAMPLES];
    let mut broken = None;
    'pieces: for piece in pieces {
        for (at_ms, packet) in (piece.start_ms()..).step_by(PACKET_MS as usize).zip(piece.packets()) {
            if at_ms + PACKET_MS + SETTLE_MS <= start {
                continue;
            }
            // How far the first sample of `out` lies before the start of the clip. It is less than one packet, or 0, from
            // the packet on that holds the start.
            let ahead = (start * SAMPLES_PER_MS as u64 + delay(piece.format()) as u64).saturating_sub(at_ms * SAMPLES_PER_MS as u64);
            if unpack(piece.format(), &mut decoder, packet, &mut out).is_err() {
                // Nothing of it is in the clip: a new decoder runs in on the packets behind it.
                if ahead >= PACKET_SAMPLES as u64 {
                    decoder = None;
                    continue;
                }
                broken = Some(NoClip::Gap { from_ms: at_ms, to_ms: at_ms + PACKET_MS });
                break 'pieces;
            }
            let Some(part) = out.get(ahead as usize..) else { continue };
            let len = part.len().min(samples.len() - filled);
            samples[filled..filled + len].copy_from_slice(&part[..len]);
            filled += len;
            if filled == samples.len() {
                break 'pieces;
            }
        }
    }
    out.zeroize();
    match broken {
        Some(gap) => {
            samples.zeroize();
            Err(gap)
        }
        None => Ok(samples),
    }
}

pub(crate) fn unpack(format: Format, decoder: &mut Option<Decoder>, packet: &[u8], out: &mut [i16; PACKET_SAMPLES]) -> Result<(), OpusError> {
    match format {
        Format::Opus => {
            let decoder = match decoder {
                Some(decoder) => decoder,
                None => decoder.insert(Decoder::new()?),
            };
            decoder.decode(packet, out)
        }
        Format::Plain => {
            for (sample, bytes) in out.iter_mut().zip(packet.as_chunks().0) {
                *sample = i16::from_le_bytes(*bytes);
            }
            Ok(())
        }
    }
}
