//! One side of a call as the app records it, cut into the messages the relay reads ([`crate::frame`]). No clock and no
//! connection here: the app hands over its pieces and takes the messages out.
//!
//! The place of every message is the place of its first sample in the side's own file, so what is sent and what is
//! recorded can never drift apart, however long the call is. Silence the recorder wrote for a small step of the device's
//! clock is sent as it stands in the file; anything longer, and any piece that got lost on the way, stays a gap.

use std::collections::VecDeque;

use zeroize::Zeroize;

use crate::frame::{self, PACKETS};
use crate::{Encoder, Format, PACKET_MS, PACKET_SAMPLES, SAMPLES_PER_MS, Side, Sound};

/// The most sound of a side that waits for the relay: 5 seconds. The oldest goes first.
pub const KEEP_PACKETS: usize = 5_000 / PACKET_MS as usize;
/// Silence shorter than this is the recorder's correction of the device's clock (it corrects by 5 ms at a time); from
/// here on, 10 ms, it is a packet that never came.
pub(crate) const CLOCK_STEP: u64 = 10 * SAMPLES_PER_MS as u64;

/// Sound of one side as the recorder just wrote it into the side's file. It has no `Debug`: one debug line would put pieces
/// of a call into a log.
pub struct Piece<'a> {
    /// Where it starts in the side's file, in samples: its place on the recording clock.
    pub start: u64,
    /// The silence the recorder wrote just before it, in samples: a small step of the device's clock, or a gap.
    pub silence: u64,
    /// The device itself said that something is missing before it.
    pub broken: bool,
    pub samples: &'a [i16],
}

/// The samples of one packet. They are overwritten with zeros when it is dropped.
struct Samples(Box<[i16; PACKET_SAMPLES]>);

impl Samples {
    fn new() -> Self {
        Self(Box::new([0; PACKET_SAMPLES]))
    }
}

impl Drop for Samples {
    fn drop(&mut self) {
        self.0.zeroize();
    }
}

/// 20 ms, cut but not packed: a packet is packed when it leaves, so that sound thrown away before it never leaves a
/// trace in the ones after it.
struct Cut {
    start_ms: u64,
    samples: Samples,
}

impl Cut {
    fn end_ms(&self) -> u64 {
        self.start_ms + PACKET_MS
    }
}

/// A message on its way, and the time it covers.
pub struct Ready {
    pub bytes: Sound,
    pub start_ms: u64,
    pub end_ms: u64,
}

pub struct Line {
    side: Side,
    format: Format,
    /// The packet that is not full yet, how many samples it has, and the place of the first one.
    rest: Samples,
    filled: usize,
    rest_at: u64,
    /// Where the last piece ended: the next one starts here, or something is missing. `None` before the first piece.
    heard_to: Option<u64>,
    waiting: VecDeque<Cut>,
    /// The packer, and up to where it has packed: after any gap a new one starts.
    packer: Option<(Encoder, u64)>,
    /// Samples that never came here: the way was full, or the side was muted.
    missed: u64,
}

impl Line {
    pub fn new(side: Side, format: Format) -> Self {
        Self { side, format, rest: Samples::new(), filled: 0, rest_at: 0, heard_to: None, waiting: VecDeque::new(), packer: None, missed: 0 }
    }

    /// Takes the next piece of this side.
    pub fn push<'a>(&mut self, piece: impl Into<Piece<'a>>) {
        let piece = piece.into();
        let sound_from = piece.start.saturating_sub(piece.silence);
        let follows = self.heard_to == Some(sound_from);
        if let Some(heard_to) = self.heard_to.filter(|_| !follows) {
            self.missed += sound_from.saturating_sub(heard_to);
        }
        if follows && !piece.broken && piece.silence < CLOCK_STEP {
            self.fill(&[0; CLOCK_STEP as usize][..piece.silence as usize]);
            self.fill(piece.samples);
        } else {
            // A gap: what does not fill a packet goes, and the next message starts at a whole millisecond.
            let skip = (piece.start.next_multiple_of(SAMPLES_PER_MS as u64) - piece.start) as usize;
            self.filled = 0;
            self.rest_at = piece.start + skip as u64;
            self.fill(piece.samples.get(skip..).unwrap_or_default());
        }
        self.heard_to = Some(piece.start + piece.samples.len() as u64);
    }

    /// Puts samples behind those that wait. Never in a list that grows: it would leave copies of them behind.
    fn fill(&mut self, mut samples: &[i16]) {
        while !samples.is_empty() {
            let (now, later) = samples.split_at(samples.len().min(PACKET_SAMPLES - self.filled));
            self.rest.0[self.filled..][..now.len()].copy_from_slice(now);
            self.filled += now.len();
            samples = later;
            if self.filled == PACKET_SAMPLES {
                let samples = std::mem::replace(&mut self.rest, Samples::new());
                self.waiting.push_back(Cut { start_ms: self.rest_at / SAMPLES_PER_MS as u64, samples });
                self.rest_at += PACKET_SAMPLES as u64;
                self.filled = 0;
            }
        }
    }

    /// Throws away the oldest sound past [`KEEP_PACKETS`]; how much, in milliseconds.
    pub fn trim(&mut self) -> u64 {
        let over = self.waiting.len().saturating_sub(KEEP_PACKETS);
        self.waiting.drain(..over);
        over as u64 * PACKET_MS
    }

    /// Nobody may have what waits here. The next piece starts a new message at its own place.
    pub fn forget(&mut self) {
        self.waiting.clear();
        self.rest = Samples::new();
        self.filled = 0;
        self.heard_to = None;
    }

    pub fn waiting_ms(&self) -> u64 {
        self.waiting.len() as u64 * PACKET_MS
    }

    /// Milliseconds of the recording that never came here: the way was full, or the side was muted.
    pub fn missed_ms(&self) -> u64 {
        self.missed / SAMPLES_PER_MS as u64
    }

    /// Where the oldest waiting sound starts.
    pub fn oldest_ms(&self) -> Option<u64> {
        self.waiting.front().map(|cut| cut.start_ms)
    }

    /// How many packets the next message has: they follow each other, and there are at most [`PACKETS`].
    fn next(&self) -> usize {
        let run = self.waiting.iter().zip(self.waiting.iter().skip(1)).take(PACKETS - 1).take_while(|(one, two)| one.end_ms() == two.start_ms).count();
        if self.waiting.is_empty() { 0 } else { run + 1 }
    }

    /// Whether a message can go: a full one, or a shorter one because a gap follows it or nothing more comes (`flush`).
    pub fn has_message(&self, flush: bool) -> bool {
        let next = self.next();
        next == PACKETS || next > 0 && (flush || next < self.waiting.len())
    }

    /// The next message, packed; `None` when there is none yet. A packet the packer refuses is lost and leaves a gap.
    pub fn take(&mut self, flush: bool) -> Option<Ready> {
        if !self.has_message(flush) {
            return None;
        }
        let count = self.next();
        let (start_ms, end_ms) = (self.waiting[0].start_ms, self.waiting[count - 1].end_ms());
        // Taken out first: whatever fails below, the next call finds the next message.
        let cuts: Vec<Cut> = self.waiting.drain(..count).collect();
        let mut packer = match self.packer.take() {
            Some((packer, packed_to)) if packed_to == start_ms => packer,
            _ => Encoder::new(self.format).ok()?,
        };
        let packets: Vec<_> = cuts.iter().map(|cut| packer.encode(&cut.samples.0)).collect::<Result<_, _>>().ok()?;
        let bytes = frame::write(self.side, start_ms, &packets).ok()?;
        self.packer = Some((packer, end_ms));
        Some(Ready { bytes, start_ms, end_ms })
    }
}
