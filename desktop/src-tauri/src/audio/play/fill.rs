//! The samples of one turn of the device, whatever its layout (pure): the audio callback calls this, so nothing here
//! locks, allocates or logs.

use super::clip::FADE_MS;

/// How many of the device's channels play: the two ears. A mono piece on every channel of a surround headset would add
/// up to more than the piece's own loudness.
const EARS: usize = 2;

/// What the sound does in this turn.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Order {
    Play,
    /// Goes quiet within [`FADE_MS`] and keeps its place in the piece.
    Hush,
    /// Silence from the first sample on: the sound may be going to the room.
    Cut,
}

/// Where the player is in the piece, and how loud (0 to 1). It begins quiet.
#[derive(Clone, Copy, Debug)]
pub struct Voice {
    at: usize,
    gain: f32,
    step: f32,
}

impl Voice {
    pub fn new(rate: u32) -> Self {
        Self { at: 0, gain: 0.0, step: 1000.0 / (rate.max(1) as f32 * FADE_MS as f32) }
    }

    fn next(&mut self, piece: &[f32], order: Order) -> f32 {
        self.gain = match order {
            Order::Play => (self.gain + self.step).min(1.0),
            Order::Hush => (self.gain - self.step).max(0.0),
            Order::Cut => 0.0,
        };
        if self.gain == 0.0 {
            return 0.0;
        }
        let Some(sample) = piece.get(self.at) else { return 0.0 };
        self.at += 1;
        sample * self.gain
    }

    /// Whether the whole piece was handed over.
    pub fn over(&self, piece: &[f32]) -> bool {
        self.at >= piece.len()
    }

    pub fn is_quiet(&self) -> bool {
        self.gain == 0.0
    }
}

/// Fills the buffers of one turn, each with how many channels stand in it side by side: one buffer for all channels
/// (interleaved), one for each, or one for each of the device's streams. The first [`EARS`] channels get the piece, the
/// others silence; every buffer covers the same moment.
pub fn fill<'a>(voice: &mut Voice, piece: &[f32], order: Order, buffers: impl Iterator<Item = (&'a mut [f32], usize)>) {
    let start = *voice;
    let mut before = 0;
    for (samples, channels) in buffers {
        if channels == 0 {
            samples.fill(0.0);
            continue;
        }
        let mut now = start;
        for frame in samples.chunks_mut(channels) {
            let sample = now.next(piece, order);
            for (i, out) in frame.iter_mut().enumerate() {
                *out = if before + i < EARS { sample } else { 0.0 };
            }
        }
        if !samples.is_empty() {
            *voice = now;
        }
        before += channels;
    }
}
